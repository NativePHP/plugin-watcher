<?php

namespace NativePHP\Watcher\Facades;

use Illuminate\Support\Facades\Facade;
use NativePHP\Watcher\WatcherManager;
use SuperNative\Desktop\Forwarding\Concerns\ForwardsToApp;

/**
 * @method static \NativePHP\Watcher\PendingWatch watch(string $alias, string|array $paths = [])
 * @method static \NativePHP\Watcher\Watch|null get(string $alias)
 * @method static array<string, \NativePHP\Watcher\Watch> all()
 * @method static bool stop(string $alias)
 * @method static \NativePHP\Watcher\Watch begin(string $alias, array $paths, array $settings = []) Internal: PendingWatch calls it.
 * @method static array paths(string $alias) Internal: call paths() on the handle.
 * @method static \NativePHP\Watcher\Watch add(string $alias, string|array $paths) Internal: call add() on the handle.
 * @method static \NativePHP\Watcher\Watch remove(string $alias, string|array $paths) Internal: call remove() on the handle.
 * @method static \NativePHP\Watcher\Watch changed(string $alias, object|array|string|null $callback) Internal: call changed() on the handle.
 *
 * @see WatcherManager
 */
class Watcher extends Facade
{
    use ForwardsToApp;

    protected static function getFacadeAccessor(): string
    {
        return WatcherManager::class;
    }
}
