<?php

namespace NativePHP\Watcher\Tests\Support;

use NativePHP\Watcher\Internal\BatchArrived;
use SuperNative\Desktop\Tests\Support\FakeRuntime;

/**
 * The shell's half of the watcher, in PHP: the watches by name, each with
 * its paths, its settings and what the PHP keeps for a reload, which a
 * batch brings back as the Swift code sends it, as JSON throughout.
 */
class FakeWatcherShell
{
    /** @var array<string, array{paths: list<string>, recursive: bool, ignore: list<string>, carried: mixed}> */
    public static array $watches = [];

    public static function install(): void
    {
        static::$watches = [];

        FakeRuntime::respondVerbatimTo('Watcher.Watch', static::answer(function (array $params) {
            static::ensureExist($params['paths']);

            static::$watches[$params['alias']] = [
                'paths' => $params['paths'],
                'recursive' => $params['recursive'],
                'ignore' => $params['ignore'],
                'carried' => $params['carried'] ?? null,
            ];

            return ['alias' => $params['alias'], 'paths' => $params['paths']];
        }));

        FakeRuntime::respondVerbatimTo('Watcher.Add', static::answer(function (array $params) {
            static::ensureWatched($params['alias']);
            static::ensureExist($params['paths']);

            $paths = &static::$watches[$params['alias']]['paths'];
            $paths = array_values(array_unique([...$paths, ...$params['paths']]));

            return ['alias' => $params['alias'], 'paths' => $paths];
        }));

        FakeRuntime::respondVerbatimTo('Watcher.Remove', static::answer(function (array $params) {
            static::ensureWatched($params['alias']);

            $paths = &static::$watches[$params['alias']]['paths'];
            $paths = array_values(array_diff($paths, $params['paths']));

            return ['alias' => $params['alias'], 'paths' => $paths];
        }));

        FakeRuntime::respondVerbatimTo('Watcher.Changed', static::answer(function (array $params) {
            static::ensureWatched($params['alias']);

            static::$watches[$params['alias']]['carried'] = $params['carried'] ?? null;

            return ['alias' => $params['alias']];
        }));

        FakeRuntime::respondVerbatimTo('Watcher.Stop', static::answer(function (array $params) {
            $had = isset(static::$watches[$params['alias']]);

            unset(static::$watches[$params['alias']]);

            return ['stopped' => $had];
        }));

        FakeRuntime::respondVerbatimTo('Watcher.All', static::answer(fn () => [
            'watches' => array_map(
                fn (string $alias) => ['alias' => $alias, ...static::$watches[$alias]],
                array_keys(static::$watches),
            ),
        ]));
    }

    /**
     * A batch as the native code posts it for the watch: an app event
     * that names BatchArrived, with the changes, and with what PHP
     * kept for any later reload, as the shell holds it for PHP.
     *
     * @param  list<array{path: string, kind: string}>  $changes
     * @return array<string, mixed>
     */
    public static function batch(string $alias, array $changes): array
    {
        return nativeEvent('app.event', [
            'class' => BatchArrived::class,
            'payload' => ['alias' => $alias, 'changes' => $changes, 'carried' => static::$watches[$alias]['carried'] ?? null],
        ]);
    }

    /** @param  callable(array<string, mixed>): array<string, mixed>  $handler */
    protected static function answer(callable $handler): \Closure
    {
        return function (string $json) use ($handler) {
            try {
                return json_encode($handler(json_decode($json, true) ?: []), JSON_UNESCAPED_SLASHES);
            } catch (\RuntimeException $e) {
                return json_encode(['error' => $e->getMessage()]);
            }
        };
    }

    /** @param  list<string>  $paths */
    protected static function ensureExist(array $paths): void
    {
        foreach ($paths as $path) {
            if (! file_exists($path)) {
                throw new \RuntimeException("The path [{$path}] does not exist, so it cannot be watched.");
            }
        }
    }

    protected static function ensureWatched(string $alias): void
    {
        if (! isset(static::$watches[$alias])) {
            throw new \RuntimeException("No watch is named [{$alias}].");
        }
    }
}
