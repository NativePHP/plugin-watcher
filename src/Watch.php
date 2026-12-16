<?php

namespace NativePHP\Watcher;

use InvalidArgumentException;
use NativePHP\Watcher\Facades\Watcher;
use NativePHP\Watcher\Internal\Watches;
use SuperNative\Desktop\Forwarding\Contracts\CrossesProcesses;

/**
 * A running watch, by its name, as Watcher::get() and start() return it.
 * Each call goes to the shell at once, so a mistake throws on its own
 * line, from a job, an async task or a PHP child process, as well.
 */
final class Watch implements CrossesProcesses
{
    public function __construct(public readonly string $alias) {}

    public function identity(): array
    {
        return ['alias' => $this->alias];
    }

    public static function fromIdentity(array $identity): static
    {
        return new self((string) $identity['alias']);
    }

    /**
     * Get the paths the watch has now, in the order they were added.
     *
     * @return list<string>
     */
    public function paths(): array
    {
        return Watcher::paths($this->alias);
    }

    /**
     * Watch one or more paths more under this name. Each must exist.
     *
     * @param  string|list<string>  $paths
     */
    public function add(string|array $paths): static
    {
        Watcher::add($this->alias, Watches::checkedPaths($paths, 'add()'));

        return $this;
    }

    /**
     * Stop watching one or more paths. The watch itself goes on, with
     * no path at all if none is left, until add() gives it another
     * path or stop() ends it, with its callback kept all along.
     *
     * @param  string|list<string>  $paths
     */
    public function remove(string|array $paths): static
    {
        Watcher::remove($this->alias, Watches::checkedPaths($paths, 'remove()'));

        return $this;
    }

    /**
     * Set what runs for each batch of changes, in place of what ran.
     *
     * @param  object|array<array-key, mixed>|string|null  $callback  a closure, an invokable object, a callable array, a callback class, or an event class
     *
     * @throws InvalidArgumentException for anything that cannot be called, a class name that is no callback, and a callback that uses a screen's $this
     */
    public function changed(object|array|string|null $callback): static
    {
        if ($callback !== null) {
            Watches::ensureCallback($callback, 'changed()', $this->alias);
        }

        Watcher::changed($this->alias, $callback);

        return $this;
    }

    /** Stop the watch. False when it had stopped already. */
    public function stop(): bool
    {
        return Watcher::stop($this->alias);
    }
}
