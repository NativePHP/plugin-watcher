import CoreServices
import Foundation

/// Why the registry refused a call, which PHP throws with this message.
enum WatcherError: Error, CustomStringConvertible {
    case notWatched(String)
    case missingPath(String)
    case notAbsolute(String)
    case streamRefused(String)

    var description: String {
        switch self {
        case .notWatched(let alias):
            return "No watch is named [\(alias)]."
        case .missingPath(let path):
            return "The path [\(path)] does not exist, so it cannot be watched."
        case .notAbsolute(let path):
            return "The path [\(path)] is not absolute. Give a path that starts with a slash."
        case .streamRefused(let alias):
            return "macOS would not start a stream for watch [\(alias)]."
        }
    }
}

/// A path a watch was given, with its real path, as FSEvents reports it,
/// and the event id its changes count from: a path added to a running
/// watch hears nothing from before it, which a new stream replays.
struct WatcherRoot {
    let given: String
    let real: String
    let isFile: Bool
    let since: UInt64

    /// The folder FSEvents watches for it: the path itself, or a file's folder.
    var folder: String {
        isFile ? (real as NSString).deletingLastPathComponent : real
    }

    /// The path as the app gave it, or nil for one outside this root.
    func given(for path: String, recursive: Bool) -> String? {
        if path == real {
            return given
        }

        guard !isFile, let relative = Self.relative(path, under: real), recursive || !relative.contains("/") else {
            return nil
        }

        return given == "/" ? "/" + relative : given + "/" + relative
    }

    /// The part of the path inside the folder, empty for the folder itself,
    /// or nil for a path outside of it. The root folder ends in a slash,
    /// so no second slash is put between it and the rest of the path.
    static func relative(_ path: String, under folder: String) -> String? {
        if path == folder {
            return ""
        }

        let prefix = folder == "/" ? "/" : folder + "/"

        return path.hasPrefix(prefix) ? String(path.dropFirst(prefix.count)) : nil
    }
}

/// One watch: its paths, its settings, what PHP keeps for a reload,
/// and its stream. A watch with no paths opens no stream at all,
/// until add() gives it a path again, and stays until stop().
final class WatcherEntry {
    let alias: String
    var roots: [WatcherRoot]
    let recursive: Bool
    let ignore: [String]
    var carried: Any
    var stream: WatcherStream?

    /// The highest event id a stream of this watch has handed over,
    /// where the following stream starts, so that no change made
    /// in between those two streams is ever lost for the app.
    var lastEventId: UInt64

    /// The paths reported as created, so a later batch whose flags say
    /// so still, since FSEvents keeps a file's flags a while, reads
    /// as a modify, so the file is never reported created twice.
    var created: Set<String> = []

    init(alias: String, roots: [WatcherRoot], recursive: Bool, ignore: [String], carried: Any, since: UInt64) {
        self.alias = alias
        self.roots = roots
        self.recursive = recursive
        self.ignore = ignore
        self.carried = carried
        self.lastEventId = since
    }
}

/// The watches of the app, by name, each with an FSEvents stream. Each
/// call and each batch runs on one serial queue, so a stream that's
/// replaced never hands over a batch as the next one is created.
final class WatcherRegistry {
    typealias Post = (_ alias: String, _ changes: [[String: String]], _ carried: Any) -> Void

    /// The most changes one event carries. A bigger batch goes out as several.
    static let changesPerEvent = 1000

    private let queue: DispatchQueue
    private let latency: TimeInterval
    private let post: Post
    private let log: (String) -> Void
    private var entries: [String: WatcherEntry] = [:]
    private var order: [String] = []

    /// Runs between the old stream's stop and the new one's start, for a test.
    var betweenStreams: (() -> Void)?

    init(latency: TimeInterval = 0.3, queue: DispatchQueue = DispatchQueue(label: "nativephp.watcher"),
         log: @escaping (String) -> Void = { NSLog("%@", $0) }, post: @escaping Post) {
        self.latency = latency
        self.queue = queue
        self.log = log
        self.post = post
    }

    deinit {
        entries.values.forEach { $0.stream?.stop() }
    }

    // MARK: Calls

    /// Watches the paths under the name, in place of the watch it had.
    /// Each path is checked first, and the old watch runs on, as it
    /// was when any one is refused, so a mistake breaks nothing.
    @discardableResult
    func watch(alias: String, paths: [String], recursive: Bool, ignore: [String], carried: Any) throws -> [String] {
        try queue.sync {
            let since = WatcherStream.currentEventId()
            let entry = WatcherEntry(alias: alias, roots: try roots(for: paths, since: since), recursive: recursive,
                                     ignore: ignore, carried: carried, since: since)

            try start(entry)

            if let old = entries[alias] {
                old.stream?.stop()
            } else {
                order.append(alias)
            }

            entries[alias] = entry

            return entry.roots.map(\.given)
        }
    }

    /// Adds paths to a watch, each checked first, and starts its stream anew.
    @discardableResult
    func add(alias: String, paths: [String]) throws -> [String] {
        try queue.sync {
            let entry = try watched(alias)
            let since = WatcherStream.currentEventId()
            let known = Set(entry.roots.map(\.given))
            let added = try roots(for: paths.filter { !known.contains(normalized($0)) }, since: since)

            if !added.isEmpty {
                try replaceStream(of: entry, roots: entry.roots + added)
            }

            return entry.roots.map(\.given)
        }
    }

    /// Takes paths off a watch. One left with none keeps its name and settings.
    @discardableResult
    func remove(alias: String, paths: [String]) throws -> [String] {
        try queue.sync {
            let entry = try watched(alias)
            let gone = Set(paths.map(normalized))
            let kept = entry.roots.filter { !gone.contains($0.given) }

            if kept.count != entry.roots.count {
                try replaceStream(of: entry, roots: kept)
            }

            return entry.roots.map(\.given)
        }
    }

    /// Replaces what PHP keeps with a watch for a reload.
    func setCarried(alias: String, carried: Any) throws {
        try queue.sync {
            try watched(alias).carried = carried
        }
    }

    /// Stops a watch. False for a name with none.
    @discardableResult
    func stop(alias: String) -> Bool {
        queue.sync {
            guard let entry = entries.removeValue(forKey: alias) else {
                return false
            }

            entry.stream?.stop()
            order.removeAll { $0 == alias }

            return true
        }
    }

    /// Every watch, in the order they were made, as PHP reads them.
    func all() -> [[String: Any]] {
        queue.sync {
            order.compactMap { entries[$0] }.map { entry in
                [
                    "alias": entry.alias,
                    "paths": entry.roots.map(\.given),
                    "recursive": entry.recursive,
                    "ignore": entry.ignore,
                    "carried": entry.carried,
                ]
            }
        }
    }

    /// The watch with the name, or the refusal for a name with none.
    private func watched(_ alias: String) throws -> WatcherEntry {
        guard let entry = entries[alias] else {
            throw WatcherError.notWatched(alias)
        }

        return entry
    }

    // MARK: Streams

    /// The new roots, each made absolute and checked, or the first refusal.
    private func roots(for paths: [String], since: UInt64) throws -> [WatcherRoot] {
        var roots: [WatcherRoot] = []

        for path in paths.map(normalized) where !roots.contains(where: { $0.given == path }) {
            guard path.hasPrefix("/") else {
                throw WatcherError.notAbsolute(path)
            }

            var isFolder: ObjCBool = false

            guard FileManager.default.fileExists(atPath: path, isDirectory: &isFolder),
                  let real = realpath(path, nil) else {
                throw WatcherError.missingPath(path)
            }

            roots.append(WatcherRoot(given: path, real: String(cString: real), isFile: !isFolder.boolValue, since: since))
            free(real)
        }

        return roots
    }

    /// Starts the entry's stream from where its last one stopped, or
    /// none for a watch with no path. A stream that macOS refuses
    /// leaves the old one running, and its paths as they were.
    private func start(_ entry: WatcherEntry) throws {
        let folders = Set(entry.roots.map(\.folder)).sorted()

        guard !folders.isEmpty else {
            return
        }

        guard let stream = WatcherStream(paths: folders, since: entry.lastEventId, latency: latency, queue: queue,
                                         handler: { [weak self, weak entry] events in
                                             guard let self, let entry else {
                                                 return
                                             }

                                             self.handle(events, of: entry)
                                         }) else {
            throw WatcherError.streamRefused(entry.alias)
        }

        entry.stream = stream
    }

    /// FSEvents fixes a stream's paths when it is created, so a new set
    /// of paths needs another stream. It replays from the last event
    /// the old one handed over, so no change is lost in the swap.
    private func replaceStream(of entry: WatcherEntry, roots: [WatcherRoot]) throws {
        let previous = entry.roots

        entry.stream?.stop()
        entry.stream = nil
        entry.roots = roots

        // A watch that ran no stream has no changes to catch up on, so
        // its new stream starts from now, not from the final change
        // it had before its last path went. That may be a while.
        if previous.isEmpty {
            entry.lastEventId = WatcherStream.currentEventId()
        }

        betweenStreams?()

        do {
            try start(entry)
        } catch {
            entry.roots = previous
            try? start(entry)

            throw error
        }
    }

    // MARK: Batches

    private func handle(_ events: [WatcherRawEvent], of entry: WatcherEntry) {
        guard entries[entry.alias] === entry else {
            return
        }

        var flagsByPath: [String: UInt32] = [:]
        var paths: [String] = []

        for event in events {
            entry.lastEventId = max(entry.lastEventId, event.id)

            if event.has(kFSEventStreamEventFlagHistoryDone) {
                continue
            }

            // A watched folder's own entry says nothing of what is in it,
            // and may be its creation, right before the watch started.
            // A root going or coming back is a root change instead.
            if !event.has(kFSEventStreamEventFlagRootChanged),
               entry.roots.contains(where: { !$0.isFile && $0.real == event.path }) {
                continue
            }

            if event.has(kFSEventStreamEventFlagMustScanSubDirs) {
                log("Watcher: macOS dropped some events of watch [\(entry.alias)], and reports [\(event.path)] as changed instead.")
            }

            guard let path = given(for: event, of: entry), !ignored(path, of: entry) else {
                continue
            }

            if flagsByPath[path] == nil {
                paths.append(path)
            }

            flagsByPath[path, default: 0] |= event.flags
        }

        let changes = paths.compactMap { path -> [String: String]? in
            guard let kind = kind(of: path, flags: flagsByPath[path] ?? 0, in: entry) else {
                return nil
            }

            return ["path": path, "kind": kind]
        }

        stride(from: 0, to: changes.count, by: Self.changesPerEvent).forEach { start in
            post(entry.alias, Array(changes[start..<min(start + Self.changesPerEvent, changes.count)]), entry.carried)
        }
    }

    /// The path as the app gave it, for an event in any root that counts
    /// it: a root change on the way to it always does, and each other
    /// event only if it happened after that root joined the watch.
    private func given(for event: WatcherRawEvent, of entry: WatcherEntry) -> String? {
        let rootChanged = event.has(kFSEventStreamEventFlagRootChanged)

        for root in entry.roots where rootChanged || event.id > root.since {
            if let path = root.given(for: event.path, recursive: entry.recursive) {
                return path
            }
        }

        return nil
    }

    /// Whether a pattern of ignore() matches the path. One without a
    /// slash matches any part of the path below its root, and one
    /// with a slash the whole of it, as a shell matches names.
    private func ignored(_ path: String, of entry: WatcherEntry) -> Bool {
        guard !entry.ignore.isEmpty,
              let below = entry.roots.lazy.compactMap({ WatcherRoot.relative(path, under: $0.given) }).first else {
            return false
        }

        let relative = below.isEmpty ? (path as NSString).lastPathComponent : below
        let parts = relative.split(separator: "/").map(String.init)

        return entry.ignore.contains { pattern in
            pattern.contains("/")
                ? fnmatch(pattern, relative, FNM_PATHNAME) == 0
                : parts.contains { fnmatch(pattern, $0, 0) == 0 }
        }
    }

    /// The kind of change, from each flag the batch has for the path,
    /// and whether it exists now, or nil for changes of no concern
    /// such as an attribute, or a file that came and then went.
    private func kind(of path: String, flags: UInt32, in entry: WatcherEntry) -> String? {
        let has = { (flag: Int) in flags & UInt32(flag) != 0 }
        lazy var exists = FileManager.default.fileExists(atPath: path)
        let kind: String?

        if has(kFSEventStreamEventFlagRootChanged) {
            kind = exists ? "created" : "removed"
        } else if has(kFSEventStreamEventFlagItemRenamed) {
            kind = "renamed"
        } else if has(kFSEventStreamEventFlagItemRemoved), !exists {
            kind = "removed"
        } else if has(kFSEventStreamEventFlagItemCreated), exists {
            kind = entry.created.contains(path) ? "modified" : "created"
        } else if has(kFSEventStreamEventFlagItemModified) || has(kFSEventStreamEventFlagItemInodeMetaMod)
                    || has(kFSEventStreamEventFlagItemChangeOwner) || has(kFSEventStreamEventFlagItemCloned)
                    || has(kFSEventStreamEventFlagMustScanSubDirs) {
            kind = exists ? "modified" : "removed"
        } else {
            kind = nil
        }

        if kind == "created" {
            entry.created.insert(path)
        } else if kind == "removed" || kind == "renamed" {
            entry.created.remove(path)
        }

        return kind
    }

    private func normalized(_ path: String) -> String {
        path == "/" ? path : String(path.reversed().drop { $0 == "/" }.reversed())
    }
}
