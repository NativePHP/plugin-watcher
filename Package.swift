// swift-tools-version:5.9
import PackageDescription

// Only for the tests of the native code: the shell compiles the
// sources itself, with WatcherFunctions.swift, which needs the
// shell, so the stream and registry are tested on their own.
let package = Package(
    name: "Watcher",
    platforms: [.macOS(.v14)],
    targets: [
        .target(
            name: "WatcherCore",
            path: "resources/macos",
            exclude: ["WatcherFunctions.swift"]
        ),
        .testTarget(
            name: "WatcherTests",
            dependencies: ["WatcherCore"],
            path: "tests/macos"
        ),
    ]
)
