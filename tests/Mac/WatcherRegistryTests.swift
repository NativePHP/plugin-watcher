import CoreServices
import Foundation
import Testing
@testable import WatcherCore

/// What a registry posted, batch by batch, read from any thread.
final class PostedBatches: @unchecked Sendable {
    private let lock = NSLock()
    private var batches: [(alias: String, changes: [[String: String]], carried: Any)] = []

    func append(_ alias: String, _ changes: [[String: String]], _ carried: Any) {
        lock.lock()
        batches.append((alias, changes, carried))
        lock.unlock()
    }

    var all: [(alias: String, changes: [[String: String]], carried: Any)] {
        lock.lock()
        defer { lock.unlock() }

        return batches
    }

    /// Every change posted so far, as "kind path", with the path made relative to `base`.
    func changes(under base: String) -> [String] {
        all.flatMap { batch in
            batch.changes.map { "\($0["kind"] ?? "?") \(($0["path"] ?? "").replacingOccurrences(of: base + "/", with: ""))" }
        }
    }

    /// Waits until the changes hold `expected`, or the time is up.
    func wait(under base: String, for expected: String, seconds: Double = 5) -> Bool {
        let deadline = Date().addingTimeInterval(seconds)

        while Date() < deadline {
            if changes(under: base).contains(expected) {
                return true
            }

            Thread.sleep(forTimeInterval: 0.05)
        }

        return false
    }
}

/// A folder of its own for each test, given through the temp link, as
/// an app may give a path that is not its real one, and taken away
/// at the end of the test, with every file the test made in it.
final class Scratch {
    let base: String

    init() throws {
        base = NSTemporaryDirectory() + "watcher-tests/" + UUID().uuidString
        try FileManager.default.createDirectory(atPath: base, withIntermediateDirectories: true)
    }

    deinit {
        try? FileManager.default.removeItem(atPath: base)
    }

    func path(_ relative: String) -> String {
        base + "/" + relative
    }

    func folder(_ relative: String) throws {
        try FileManager.default.createDirectory(atPath: path(relative), withIntermediateDirectories: true)
    }

    func write(_ relative: String, _ text: String = "x") throws {
        try text.write(toFile: path(relative), atomically: false, encoding: .utf8)
    }
}

@Suite(.serialized)
struct WatcherRegistryTests {
    let scratch: Scratch
    let posted = PostedBatches()
    let registry: WatcherRegistry

    init() throws {
        scratch = try Scratch()
        let posted = posted

        registry = WatcherRegistry(latency: 0.05, queue: DispatchQueue(label: "watcher.tests." + UUID().uuidString)) {
            posted.append($0, $1, $2)
        }
    }

    /// FSEvents may hand over a change made the moment a stream starts, so a test waits a little first.
    private func settle() {
        Thread.sleep(forTimeInterval: 0.3)
    }

    @Test func aFileCreatedInAWatchedFolderIsReportedUnderThePathAsGiven() throws {
        try registry.watch(alias: "inbox", paths: [scratch.base], recursive: false, ignore: [], carried: ["kept": "yes"])
        settle()

        try scratch.write("a.txt")

        #expect(posted.wait(under: scratch.base, for: "created a.txt"))
        #expect(posted.all.first?.alias == "inbox")
        #expect(posted.all.first?.changes.first?["path"] == scratch.path("a.txt"))
        #expect((posted.all.first?.carried as? [String: String]) == ["kept": "yes"])
    }

    @Test func aModifyARemoveAndARenameEachHaveTheirKind() throws {
        try scratch.write("b.txt")
        try scratch.write("c.txt")
        try scratch.write("d.txt")
        try registry.watch(alias: "inbox", paths: [scratch.base], recursive: false, ignore: [], carried: NSNull())
        settle()

        let handle = try #require(FileHandle(forWritingAtPath: scratch.path("b.txt")))
        handle.seekToEndOfFile()
        handle.write(Data("more".utf8))
        try handle.close()
        try FileManager.default.removeItem(atPath: scratch.path("c.txt"))
        try FileManager.default.moveItem(atPath: scratch.path("d.txt"), toPath: scratch.path("e.txt"))

        #expect(posted.wait(under: scratch.base, for: "modified b.txt"))
        #expect(posted.wait(under: scratch.base, for: "removed c.txt"))
        #expect(posted.wait(under: scratch.base, for: "renamed d.txt"))
        #expect(posted.wait(under: scratch.base, for: "renamed e.txt"))
    }

    @Test func aWatchThatIsNotRecursiveHearsOnlyWhatIsInItsFolder() throws {
        try scratch.folder("nested")
        try registry.watch(alias: "inbox", paths: [scratch.base], recursive: false, ignore: [], carried: NSNull())
        settle()

        try scratch.write("nested/deep.txt")
        try scratch.write("top.txt")

        #expect(posted.wait(under: scratch.base, for: "created top.txt"))
        Thread.sleep(forTimeInterval: 0.3)
        #expect(!posted.changes(under: scratch.base).contains("created nested/deep.txt"))
    }

    @Test func aRecursiveWatchHearsFoldersInsideItsFolder() throws {
        try scratch.folder("nested")
        try registry.watch(alias: "inbox", paths: [scratch.base], recursive: true, ignore: [], carried: NSNull())
        settle()

        try scratch.write("nested/deep.txt")

        #expect(posted.wait(under: scratch.base, for: "created nested/deep.txt"))
    }

    @Test func ignoredPatternsMatchAnyPartOfThePathOrThePathAsAWhole() throws {
        try scratch.folder(".git")
        try scratch.folder("build")
        try registry.watch(alias: "site", paths: [scratch.base], recursive: true, ignore: [".git", "*.log", "build/*.map"],
                           carried: NSNull())
        settle()

        try scratch.write(".git/HEAD")
        try scratch.write("debug.log")
        try scratch.write("build/app.js.map")
        try scratch.write("build/app.js")

        #expect(posted.wait(under: scratch.base, for: "created build/app.js"))
        Thread.sleep(forTimeInterval: 0.3)
        #expect(posted.changes(under: scratch.base).filter { !$0.hasSuffix("build") } == ["created build/app.js"])
    }

    @Test func aWatchedFileHearsOnlyItself() throws {
        try scratch.write("notes.md")
        try registry.watch(alias: "notes", paths: [scratch.path("notes.md")], recursive: false, ignore: [], carried: NSNull())
        settle()

        try scratch.write("other.md")
        try scratch.write("notes.md", "changed")

        #expect(posted.wait(under: scratch.base, for: "modified notes.md") || posted.wait(under: scratch.base, for: "created notes.md"))
        Thread.sleep(forTimeInterval: 0.3)
        #expect(!posted.changes(under: scratch.base).contains { $0.hasSuffix("other.md") })
    }

    @Test func aFolderInsideAnotherOfTheSameNameReportsEachChangeOnce() throws {
        try scratch.folder("site/assets")
        try registry.watch(alias: "projects", paths: [scratch.path("site"), scratch.path("site/assets")], recursive: true,
                           ignore: [], carried: NSNull())
        settle()

        try scratch.write("site/assets/app.css")

        #expect(posted.wait(under: scratch.base, for: "created site/assets/app.css"))
        Thread.sleep(forTimeInterval: 0.3)
        #expect(posted.changes(under: scratch.base).filter { $0 == "created site/assets/app.css" }.count == 1)
    }

    @Test func anAddedPathIsHeardAndChangesFromBeforeItWasAddedAreNot() throws {
        try scratch.folder("a")
        try scratch.folder("b")
        try registry.watch(alias: "projects", paths: [scratch.path("a")], recursive: true, ignore: [], carried: NSNull())
        settle()

        try scratch.write("b/before.txt")
        settle()

        #expect(try registry.add(alias: "projects", paths: [scratch.path("b")]) == [scratch.path("a"), scratch.path("b")])
        settle()

        try scratch.write("b/after.txt")
        try scratch.write("a/still.txt")

        #expect(posted.wait(under: scratch.base, for: "created b/after.txt"))
        #expect(posted.wait(under: scratch.base, for: "created a/still.txt"))
        #expect(!posted.changes(under: scratch.base).contains("created b/before.txt"))
    }

    @Test func aChangeMadeWhileTheStreamIsReplacedIsNotLost() throws {
        try scratch.folder("a")
        try scratch.folder("b")
        try registry.watch(alias: "projects", paths: [scratch.path("a")], recursive: true, ignore: [], carried: NSNull())
        settle()

        // Something has to come through the first stream first, so it has
        // an event id of its own to hand over, as a watch that has run
        // a while has, before the test alters the paths it watches.
        try scratch.write("a/first.txt")
        #expect(posted.wait(under: scratch.base, for: "created a/first.txt"))

        let scratch = scratch
        registry.betweenStreams = {
            try? scratch.write("a/in-between.txt")
            Thread.sleep(forTimeInterval: 0.3)
        }

        try registry.add(alias: "projects", paths: [scratch.path("b")])

        #expect(posted.wait(under: scratch.base, for: "created a/in-between.txt"))
    }

    @Test func removingTheLastPathKeepsTheWatchAndAddingOneHearsItAgain() throws {
        try scratch.folder("a")
        try scratch.folder("c")
        try registry.watch(alias: "projects", paths: [scratch.path("a")], recursive: true, ignore: [], carried: ["kept": "yes"])
        settle()

        #expect(try registry.remove(alias: "projects", paths: [scratch.path("a") + "/"]) == [])
        #expect(registry.all().map { $0["alias"] as? String } == ["projects"])

        try scratch.write("a/unheard.txt")
        settle()

        try registry.add(alias: "projects", paths: [scratch.path("c")])
        settle()

        try scratch.write("c/heard.txt")

        #expect(posted.wait(under: scratch.base, for: "created c/heard.txt"))
        #expect(!posted.changes(under: scratch.base).contains("created a/unheard.txt"))
        #expect((posted.all.last?.carried as? [String: String]) == ["kept": "yes"])
    }

    @Test func aWatchWithNoPathsRunsNoStreamUntilItHasOne() throws {
        #expect(try registry.watch(alias: "later", paths: [], recursive: false, ignore: [], carried: NSNull()) == [])
        #expect(registry.all().first?["paths"] as? [String] == [])
    }

    @Test func aMissingPathIsRefusedAndTheWatchTheNameHadRunsOn() throws {
        try registry.watch(alias: "inbox", paths: [scratch.base], recursive: false, ignore: [], carried: NSNull())
        settle()

        #expect(throws: WatcherError.self) {
            try registry.watch(alias: "inbox", paths: [scratch.path("missing")], recursive: false, ignore: [], carried: NSNull())
        }
        #expect(throws: WatcherError.self) {
            try registry.add(alias: "inbox", paths: [scratch.path("missing")])
        }

        try scratch.write("still.txt")

        #expect(posted.wait(under: scratch.base, for: "created still.txt"))
        #expect(registry.all().first?["paths"] as? [String] == [scratch.base])
    }

    @Test func aStoppedWatchIsGoneAndHearsNothing() throws {
        try registry.watch(alias: "inbox", paths: [scratch.base], recursive: false, ignore: [], carried: NSNull())
        settle()

        #expect(registry.stop(alias: "inbox"))
        #expect(!registry.stop(alias: "inbox"))
        #expect(registry.all().isEmpty)

        try scratch.write("late.txt")
        Thread.sleep(forTimeInterval: 0.5)

        #expect(posted.all.isEmpty)
    }

    @Test func aWatchedFolderThatIsRemovedAndCreatedAgainIsHeardAgain() throws {
        try scratch.folder("box")
        try registry.watch(alias: "box", paths: [scratch.path("box")], recursive: false, ignore: [], carried: NSNull())
        settle()

        try FileManager.default.removeItem(atPath: scratch.path("box"))
        #expect(posted.wait(under: scratch.base, for: "removed box"))

        try scratch.folder("box")
        #expect(posted.wait(under: scratch.base, for: "created box"))

        settle()
        try scratch.write("box/back.txt")
        #expect(posted.wait(under: scratch.base, for: "created box/back.txt"))
        #expect(registry.all().map { $0["alias"] as? String } == ["box"])
    }

    @Test func aCallOnANameWithNoWatchIsRefused() {
        #expect(throws: WatcherError.self) { try registry.add(alias: "none", paths: [scratch.base]) }
        #expect(throws: WatcherError.self) { try registry.remove(alias: "none", paths: [scratch.base]) }
        #expect(throws: WatcherError.self) { try registry.setCarried(alias: "none", carried: NSNull()) }
    }
}

@Suite(.serialized)
struct WatcherStreamTests {
    /// What FSEvents itself delivers for a change in a folder inside another
    /// folder of one stream: the plugin folds them into one change a path
    /// either way, and this checks if FSEvents sends the change twice.
    @Test func fsEventsSendsAChangeInANestedFolderOfOneStreamOnce() throws {
        let scratch = try Scratch()
        try scratch.folder("site/assets")
        let real = try #require(realpath(scratch.path("site/assets"), nil))
        let folder = String(cString: real)
        free(real)

        let lock = NSLock()
        var seen: [String] = []
        let queue = DispatchQueue(label: "watcher.stream.tests")
        let stream = try #require(WatcherStream(paths: [scratch.path("site"), scratch.path("site/assets")],
                                                since: WatcherStream.currentEventId(), latency: 0.05,
                                                queue: queue) { events in
            lock.lock()
            seen += events.map(\.path)
            lock.unlock()
        })
        Thread.sleep(forTimeInterval: 0.3)

        try scratch.write("site/assets/app.css")
        Thread.sleep(forTimeInterval: 1)
        stream.stop()

        lock.lock()
        defer { lock.unlock() }
        #expect(seen.filter { $0 == folder + "/app.css" }.count == 1)
    }
}
