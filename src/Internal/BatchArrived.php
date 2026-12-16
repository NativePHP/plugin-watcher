<?php

namespace NativePHP\Watcher\Internal;

/**
 * A batch of changes for one watch, as the native code sends it to the
 * app. DeliverBatch runs the watch's callback first, and only after
 * that fires PathsChanged, or the class which its event() names.
 *
 * @internal
 */
final class BatchArrived
{
    /**
     * @param  array<array-key, mixed>  $changes  each with a `path` and a `kind`, as the shell sent them
     * @param  mixed  $carried  what the shell keeps of the callback and event() for a reload, as Carried::seal() wrote it
     */
    public function __construct(
        public string $alias,
        public array $changes = [],
        public mixed $carried = null,
    ) {}
}
