import Foundation

/// The bridge functions of the watcher, in mobile's shape: each a class
/// with `execute(parameters:)`, which answers with a dictionary. Any
/// refusal is thrown, and PHP throws it with the message it gave.
enum WatcherFunctions {
    /// The PHP class each batch reaches the app as, which runs the callback.
    static let batchClass = "NativePHP\\Watcher\\Internal\\BatchArrived"

    /// Watch paths under a name, in place of the watch it had.
    class Watch: BridgeFunction {
        func execute(parameters: [String: Any]) throws -> [String: Any] {
            let alias = try WatcherFunctions.alias(parameters)
            let paths = try WatcherFunctions.paths(parameters)

            let watched = try WatcherRegistry.shared.watch(
                alias: alias,
                paths: paths,
                recursive: parameters["recursive"] as? Bool ?? false,
                ignore: parameters["ignore"] as? [String] ?? [],
                carried: parameters["carried"] ?? NSNull()
            )

            return ["alias": alias, "paths": watched]
        }
    }

    /// Add paths to a watch.
    class Add: BridgeFunction {
        func execute(parameters: [String: Any]) throws -> [String: Any] {
            let alias = try WatcherFunctions.alias(parameters)

            return ["alias": alias, "paths": try WatcherRegistry.shared.add(alias: alias, paths: try WatcherFunctions.paths(parameters))]
        }
    }

    /// Take paths off a watch, which stays with none.
    class Remove: BridgeFunction {
        func execute(parameters: [String: Any]) throws -> [String: Any] {
            let alias = try WatcherFunctions.alias(parameters)

            return ["alias": alias, "paths": try WatcherRegistry.shared.remove(alias: alias, paths: try WatcherFunctions.paths(parameters))]
        }
    }

    /// Replace what PHP keeps with a watch for a reload: its callback and event.
    class Changed: BridgeFunction {
        func execute(parameters: [String: Any]) throws -> [String: Any] {
            let alias = try WatcherFunctions.alias(parameters)

            try WatcherRegistry.shared.setCarried(alias: alias, carried: parameters["carried"] ?? NSNull())

            return ["alias": alias]
        }
    }

    /// Stop a watch.
    class Stop: BridgeFunction {
        func execute(parameters: [String: Any]) throws -> [String: Any] {
            ["stopped": WatcherRegistry.shared.stop(alias: try WatcherFunctions.alias(parameters))]
        }
    }

    /// Every watch the app holds, in the order they were made.
    class All: BridgeFunction {
        func execute(parameters: [String: Any]) throws -> [String: Any] {
            ["watches": WatcherRegistry.shared.all()]
        }
    }

    private static func alias(_ parameters: [String: Any]) throws -> String {
        guard let alias = parameters["alias"] as? String, !alias.isEmpty else {
            throw WatcherError.notWatched("")
        }

        return alias
    }

    private static func paths(_ parameters: [String: Any]) throws -> [String] {
        guard let paths = parameters["paths"] as? [String] else {
            throw WatcherError.notAbsolute("\(parameters["paths"] ?? "nothing")")
        }

        return paths
    }
}

extension WatcherRegistry {
    /// The app's watches. Each batch goes to PHP for the app as a whole,
    /// as the shell's own app events do, so it arrives with no window
    /// current, and reaches the screens that listen for its event.
    static let shared = WatcherRegistry(log: { NativeLog.write($0) }, post: { alias, changes, carried in
        NativeElementBridge.sendAppEvent(WatcherFunctions.batchClass, payload: [
            "alias": alias,
            "changes": changes,
            "carried": carried,
        ])
    })
}
