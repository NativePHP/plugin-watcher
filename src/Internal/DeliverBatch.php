<?php

namespace NativePHP\Watcher\Internal;

use Illuminate\Support\Facades\Log;
use NativePHP\Watcher\Events\PathsChanged;
use RuntimeException;
use SuperNative\Desktop\Internal\Callback\CallbackClass;
use Throwable;

/**
 * Hand out one batch of a watch, as a menu bar item hands out a click:
 * its callback first, then its event to Laravel's listeners, and on
 * to the screens. No window is current while that callback runs.
 *
 * The event is PathsChanged, or the class the watch's event() set, and
 * the callback gets that event. A callback that throws is reported,
 * and the event goes out still: the files did change, after all.
 *
 * @internal
 */
final class DeliverBatch
{
    public function __construct(private Watches $watches) {}

    public function handle(BatchArrived $batch): void
    {
        $watch = $this->watches->forBatch($batch->alias, $batch->carried);

        if ($watch === null) {
            return;
        }

        if ($watch['event'] !== null && ! class_exists($watch['event'])) {
            rescue(fn () => Log::warning("Watcher: a batch of watch [{$batch->alias}] was dropped, as its event() class [{$watch['event']}] does not exist."), report: false);

            return;
        }

        $values = ['alias' => $batch->alias, 'changes' => self::changes($batch->changes)];

        try {
            $event = $watch['event'] === null ? new PathsChanged(...$values) : CallbackClass::build($watch['event'], $values);
        } catch (Throwable $e) {
            report(new RuntimeException(sprintf(
                'Watcher: [%s] could not be built for watch [%s] from its alias and changes, so nothing ran for that batch. %s: %s',
                $watch['event'], $batch->alias, $e::class, $e->getMessage(),
            ), previous: $e));

            return;
        }

        $this->run($batch->alias, $watch['callback'], $event);

        event($event);
    }

    /**
     * Run the watch's callback by the rule of a menu item's clicked(): a
     * closure, object, or array is called with that event, a callback
     * class is built and called, and an event class is dispatched.
     *
     * @param  object|array<array-key, mixed>|string|null  $callback
     */
    private function run(string $alias, object|array|string|null $callback, object $event): void
    {
        if ($callback === null) {
            return;
        }

        if (is_string($callback) && ($problem = CallbackClass::problem($callback)) !== null) {
            rescue(fn () => Log::warning("Watcher: the changed() callback [{$callback}] of watch [{$alias}] was not run, as it {$problem}."), report: false);

            return;
        }

        rescue(fn () => is_string($callback)
            ? CallbackClass::run($callback, $event, get_object_vars($event), "watch [{$alias}]")
            : $callback($event));
    }

    /**
     * The changes as the shell sent them, each with a path and a kind
     * that are strings, so that every change the event cannot hold
     * is dropped here, but the others do still reach the event.
     *
     * @param  array<array-key, mixed>  $changes
     * @return list<array{path: string, kind: string}>
     */
    private static function changes(array $changes): array
    {
        $kept = [];

        foreach ($changes as $change) {
            if (is_array($change) && is_string($change['path'] ?? null) && is_string($change['kind'] ?? null)) {
                $kept[] = ['path' => $change['path'], 'kind' => $change['kind']];
            }
        }

        return $kept;
    }
}
