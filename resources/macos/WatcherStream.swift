import CoreServices
import Foundation

/// One event as FSEvents reports it: the real path, its flags and its id.
struct WatcherRawEvent {
    let path: String
    let flags: UInt32
    let id: UInt64

    func has(_ flag: Int) -> Bool {
        flags & UInt32(flag) != 0
    }
}

/// An FSEvents stream over a fixed set of folders, with file events,
/// started on a serial queue. FSEvents fixes a stream's paths, as
/// it is created, so a watch that changes paths makes another.
final class WatcherStream {
    /// The id FSEvents has reached system-wide, where a new stream starts.
    static func currentEventId() -> UInt64 {
        FSEventsGetCurrentEventId()
    }

    private var stream: FSEventStreamRef?
    private let queue: DispatchQueue
    private let handler: ([WatcherRawEvent]) -> Void

    /// Marks the queue of each stream, so a stop knows whether it is on it.
    private static let onQueue = DispatchSpecificKey<ObjectIdentifier>()

    /// Creates and starts the stream, or answers nil when FSEvents won't.
    /// Events after `since` come first, then those as they happen, and
    /// every batch is collected over `latency` seconds, on `queue`.
    init?(paths: [String], since: UInt64, latency: TimeInterval, queue: DispatchQueue,
          handler: @escaping ([WatcherRawEvent]) -> Void) {
        self.handler = handler
        self.queue = queue
        queue.setSpecific(key: Self.onQueue, value: ObjectIdentifier(queue))

        var context = FSEventStreamContext(version: 0, info: Unmanaged.passUnretained(self).toOpaque(),
                                           retain: nil, release: nil, copyDescription: nil)

        let flags = FSEventStreamCreateFlags(
            kFSEventStreamCreateFlagUseCFTypes | kFSEventStreamCreateFlagFileEvents | kFSEventStreamCreateFlagWatchRoot
        )

        guard let created = FSEventStreamCreate(kCFAllocatorDefault, Self.callback, &context,
                                                paths as CFArray, since, latency, flags) else {
            return nil
        }

        FSEventStreamSetDispatchQueue(created, queue)

        guard FSEventStreamStart(created) else {
            FSEventStreamInvalidate(created)
            FSEventStreamRelease(created)

            return nil
        }

        stream = created
    }

    deinit {
        stop()
    }

    /// Stops the stream for good, on its queue, so no batch is being
    /// handed over as it stops, and none comes after: its batches
    /// reach this object only as long as this object is alive.
    func stop() {
        if DispatchQueue.getSpecific(key: Self.onQueue) == ObjectIdentifier(queue) {
            stopOnQueue()
        } else {
            queue.sync { stopOnQueue() }
        }
    }

    private func stopOnQueue() {
        guard let stream else {
            return
        }

        FSEventStreamStop(stream)
        FSEventStreamInvalidate(stream)
        FSEventStreamRelease(stream)

        self.stream = nil
    }

    private static let callback: FSEventStreamCallback = { _, info, count, paths, flags, ids in
        guard let info else {
            return
        }

        let stream = Unmanaged<WatcherStream>.fromOpaque(info).takeUnretainedValue()
        let list = Unmanaged<CFArray>.fromOpaque(paths).takeUnretainedValue() as? [String] ?? []

        stream.handler((0..<min(count, list.count)).map { index in
            WatcherRawEvent(path: list[index], flags: flags[index], id: ids[index])
        })
    }
}
