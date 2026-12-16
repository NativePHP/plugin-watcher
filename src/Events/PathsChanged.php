<?php

namespace NativePHP\Watcher\Events;

use Illuminate\Foundation\Events\Dispatchable;
use SuperNative\Core\Contracts\BroadcastsGlobally;

/**
 * The changes macOS gathered in one batch for a watch, under its name.
 * Each change carries its `path` and its `kind`: created, modified,
 * removed or renamed. A watch with event() set fires that class.
 *
 * It is dispatched in the app's PHP, so it is marked, and each open
 * screen which listens hears it once, after Laravel's listeners,
 * through core's dispatcher, with its own window set current.
 */
class PathsChanged implements BroadcastsGlobally
{
    use Dispatchable;

    /**
     * @param  list<array{path: string, kind: string}>  $changes
     */
    public function __construct(
        public string $alias,
        public array $changes,
    ) {}
}
