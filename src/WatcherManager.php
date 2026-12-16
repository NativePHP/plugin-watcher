<?php

namespace NativePHP\Watcher;

use Illuminate\Support\Arr;
use NativePHP\Watcher\Internal\Watches;
use SuperNative\Desktop\Forwarding\Attributes\RunsInApp;

/**
 * The class behind the Watcher facade. Every call but watch() runs in the
 * app's PHP, so a job, an async task or a PHP child process alters the
 * same watches as a screen would, and its callbacks run in the app.
 */
class WatcherManager
{
    public function __construct(protected Watches $watches) {}

    /**
     * Start setting up a watch of one or more paths under a name. A path
     * may be a folder or a file, and the list may be empty, so that a
     * name can be set up first, and then given its paths later on.
     *
     * @param  string|list<string>  $paths
     */
    public function watch(string $alias, string|array $paths = []): PendingWatch
    {
        return new PendingWatch(Watches::checkedAlias($alias), Watches::checkedPaths($paths, 'watch()'));
    }

    /**
     * Start a watch that PendingWatch set up, in place of any watch with
     * the same name. A callback or event() that was not given is kept
     * from the watch the name held, as a shortcut keeps its event.
     *
     * @internal
     *
     * @param  list<string>  $paths
     * @param  array{recursive?: bool, ignore?: list<string>, changed?: object|array<array-key, mixed>|string|null, event?: string}  $settings
     */
    #[RunsInApp]
    public function begin(string $alias, array $paths, array $settings = []): Watch
    {
        if (isset($settings['changed'])) {
            Watches::ensureCallback($settings['changed'], 'changed()', $alias);
        }

        $this->watches->begin(Watches::checkedAlias($alias), Watches::checkedPaths($paths, 'watch()'), [
            ...$settings,
            'ignore' => Watches::checkedPatterns($settings['ignore'] ?? []),
        ]);

        return new Watch($alias);
    }

    /** Get the watch with the given name, or null when there is none. */
    #[RunsInApp]
    public function get(string $alias): ?Watch
    {
        return array_key_exists($alias, $this->watches->list()) ? new Watch($alias) : null;
    }

    /**
     * Get every watch, by name, in the order they were started.
     *
     * @return array<string, Watch>
     */
    #[RunsInApp]
    public function all(): array
    {
        return Arr::map($this->watches->list(), fn (array $watch, int|string $alias) => new Watch((string) $alias));
    }

    /** Stop the watch with the given name. False when there was none. */
    #[RunsInApp]
    public function stop(string $alias): bool
    {
        return $this->watches->stop($alias);
    }

    /**
     * @internal Call paths() on the watch's handle.
     *
     * @return list<string>
     */
    #[RunsInApp]
    public function paths(string $alias): array
    {
        return $this->watches->paths($alias);
    }

    /**
     * @internal Call add() on the watch's handle.
     *
     * @param  string|list<string>  $paths
     */
    #[RunsInApp]
    public function add(string $alias, string|array $paths): Watch
    {
        $this->watches->add($alias, Watches::checkedPaths($paths, 'add()'));

        return new Watch($alias);
    }

    /**
     * @internal Call remove() on the watch's handle.
     *
     * @param  string|list<string>  $paths
     */
    #[RunsInApp]
    public function remove(string $alias, string|array $paths): Watch
    {
        $this->watches->remove($alias, Watches::checkedPaths($paths, 'remove()'));

        return new Watch($alias);
    }

    /**
     * @internal Call changed() on the watch's handle.
     *
     * @param  object|array<array-key, mixed>|string|null  $callback
     */
    #[RunsInApp]
    public function changed(string $alias, object|array|string|null $callback): Watch
    {
        if ($callback !== null) {
            Watches::ensureCallback($callback, 'changed()', $alias);
        }

        $this->watches->changed($alias, $callback);

        return new Watch($alias);
    }
}
