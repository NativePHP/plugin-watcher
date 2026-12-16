// swift-tools-version:5.9
import PackageDescription

// Warnings fail the build, as in desktop's shell, which this code
// compiles into. Tools 5.9 lack a setting of their own for it,
// and a package nobody depends on may pass the flag itself.
let warningsAsErrors: [SwiftSetting] = [.unsafeFlags(["-warnings-as-errors"])]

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
            exclude: ["WatcherFunctions.swift"],
            swiftSettings: warningsAsErrors
        ),
        .testTarget(
            name: "WatcherTests",
            dependencies: ["WatcherCore"],
            path: "tests/Mac",
            swiftSettings: warningsAsErrors
        ),
    ]
)
