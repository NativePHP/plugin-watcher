<?php

namespace NativePHP\Watcher\Internal;

use Closure;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use NativePHP\Watcher\Exceptions\WatcherNotAvailableException;
use NativePHP\Watcher\Exceptions\WatchFailedException;
use SuperNative\Core\Edge\NativeComponent;
use SuperNative\Desktop\Forwarding\Exceptions\ForwardingException;
use SuperNative\Desktop\Internal\Callback\CallbackClass;
use SuperNative\Desktop\Internal\Forwarding\TakenAlong;
use SuperNative\Desktop\Internal\Runtime\WorkerMode;

/**
 * The watches of the app's PHP, and every bridge call for them. The shell
 * holds each watch with its paths, its stream and what a reload keeps,
 * and this holds the callback and event() class of each as written.
 *
 * After a hot reload this PHP holds nothing yet, so the first batch of a
 * watch, or the first call that needs what it had, reads it back from
 * the shell. Once read, it is held here as one set in this PHP is.
 *
 * @phpstan-type Held array{
 *     event: ?string,
 *     callback: object|array<array-key, mixed>|string|null,
 *     lost: ?string,
 * }
 *
 * @internal
 */
final class Watches
{
    /** The docs on reacting to a watch from a component, which a refusal links to. */
    private const DOCS_FROM_A_COMPONENT = 'https://nativephp.com/docs/desktop/3/plugins/core/filesystem-watcher#from-a-component';

    /**
     * What this PHP holds of each watch, by name.
     *
     * @var array<string, Held>
     */
    private array $held = [];

    /**
     * The names whose lost callback the log has named, once each in a PHP.
     *
     * @var array<string, true>
     */
    private array $told = [];

    /**
     * The names stop() ended in this PHP, until they are watched again, so
     * a batch the shell sent just before a stop is dropped, and it does
     * not bring back the callback of a watch that was stopped since.
     *
     * @var array<string, true>
     */
    private array $stopped = [];

    // ── Checks ─────────────────────────────────────────

    /** A name for a watch: any string with something in it. */
    public static function checkedAlias(string $alias): string
    {
        if (trim($alias) === '') {
            throw new InvalidArgumentException('A watch needs a name. Give watch() a name such as \'inbox\'.');
        }

        return $alias;
    }

    /**
     * The paths as a list, each absolute, without a slash at its end and
     * once only. A relative path is refused, as it would be read from
     * wherever the app happens to run, which no one can rely upon.
     *
     * @param  string|array<array-key, mixed>  $paths
     * @return list<string>
     */
    public static function checkedPaths(string|array $paths, string $method): array
    {
        $list = [];

        foreach ((array) $paths as $path) {
            if (! is_string($path) || ! str_starts_with($path, '/')) {
                throw new InvalidArgumentException(sprintf(
                    '%s was given %s, which is not an absolute path. Give a path that starts with a slash, such as storage_path(\'app/inbox\').',
                    $method, is_string($path) ? "[{$path}]" : get_debug_type($path),
                ));
            }

            $path = $path === '/' ? $path : rtrim($path, '/');

            if (! in_array($path, $list, true)) {
                $list[] = $path;
            }
        }

        return $list;
    }

    /**
     * Patterns for ignore(): each a string with something in it.
     *
     * @param  string|array<array-key, mixed>  $patterns
     * @return list<string>
     */
    public static function checkedPatterns(string|array $patterns): array
    {
        foreach ((array) $patterns as $pattern) {
            if (! is_string($pattern) || trim($pattern) === '') {
                throw new InvalidArgumentException('ignore() takes patterns such as \'.git\', \'*.log\' or \'build/*.map\'. It was given '.(is_string($pattern) ? 'an empty one.' : get_debug_type($pattern).'.'));
            }
        }

        return array_values(array_unique((array) $patterns));
    }

    /**
     * Refuse a callback the line that gives it can never run, by the rule
     * of a menu item's clicked(). In workers an object goes no further
     * than the worker, so it is refused there, as forwarding would.
     *
     * A callback that uses $this of a screen is refused as well: the watch
     * runs on once the screen is gone, and a screen the user comes back
     * to is a new one, and the old callback never gets handed to it.
     *
     * @param  object|array<array-key, mixed>|string  $callback
     *
     * @throws InvalidArgumentException|ForwardingException
     */
    public static function ensureCallback(object|array|string $callback, string $method, string $alias): void
    {
        CallbackClass::ensureCallback($callback, $method);

        $screen = self::screenOf($callback);

        if ($screen !== null) {
            throw new InvalidArgumentException(sprintf(
                "%s was given a callback that uses \$this of the component [%s]. A watch outlives its component, and a component you come back to is a new one, which never reconnects to the old callback. Do the work in a Laravel listener for PathsChanged, and update the component with #[On(PathsChanged::class, when: ['alias' => '%s'])] on it. See %s",
                $method, $screen::class, $alias, self::DOCS_FROM_A_COMPONENT,
            ));
        }

        $object = self::objectOf($callback);

        if ($object !== null && WorkerMode::active()) {
            throw new ForwardingException(sprintf(
                'Cannot forward an object of type %s between a child process and the app. %s takes a closure, a class name or a callable array that names a class here.',
                $object::class, $method,
            ));
        }
    }

    // ── Calls ──────────────────────────────────────────

    /**
     * Watch the paths under the name, in place of any watch it has. The
     * settings may hold `recursive`, `ignore`, `changed` and `event`
     * if they were given: a name watched again keeps what it had.
     *
     * @param  list<string>  $paths
     * @param  array{recursive?: bool, ignore?: list<string>, changed?: object|array<array-key, mixed>|string|null, event?: ?string}  $settings
     */
    public function begin(string $alias, array $paths, array $settings): void
    {
        $eventGiven = array_key_exists('event', $settings);
        $callbackGiven = array_key_exists('changed', $settings);

        $had = $eventGiven && $callbackGiven ? null : $this->held($alias);

        $held = [
            'event' => $eventGiven ? $settings['event'] : ($had['event'] ?? null),
            'callback' => $callbackGiven ? $settings['changed'] : ($had['callback'] ?? null),
            'lost' => $callbackGiven ? null : ($had['lost'] ?? null),
        ];

        $this->call('Watcher.Watch', [
            'alias' => $alias,
            'paths' => $paths,
            'recursive' => (bool) ($settings['recursive'] ?? false),
            'ignore' => $settings['ignore'] ?? [],
            'carried' => $this->carried($alias, $held),
        ]);

        $this->held[$alias] = $held;
        unset($this->told[$alias], $this->stopped[$alias]);
    }

    /** Stop the watch with the name. False for a name with no watch. */
    public function stop(string $alias): bool
    {
        $stopped = ($this->call('Watcher.Stop', ['alias' => $alias])['stopped'] ?? false) === true;

        unset($this->held[$alias], $this->told[$alias]);

        $this->stopped[$alias] = true;

        return $stopped;
    }

    /**
     * Every watch the shell holds, by name, in the order they were made.
     *
     * @return array<string, array{paths: list<string>, carried: mixed}>
     */
    public function list(): array
    {
        $watches = [];

        foreach ($this->call('Watcher.All')['watches'] ?? [] as $watch) {
            if (is_array($watch) && is_string($watch['alias'] ?? null)) {
                $watches[$watch['alias']] = [
                    'paths' => array_values(array_filter((array) ($watch['paths'] ?? []), is_string(...))),
                    'carried' => $watch['carried'] ?? null,
                ];
            }
        }

        return $watches;
    }

    /**
     * The paths of the watch with the name, as the shell holds them now.
     *
     * @return list<string>
     */
    public function paths(string $alias): array
    {
        return $this->list()[$alias]['paths'] ?? throw self::notWatched($alias);
    }

    /**
     * Watch more paths under the name. The shell starts a new stream from the
     * last event the old one gave, so a change in the paths it already had
     * is never lost; one in a new path counts from this moment onwards.
     *
     * @param  list<string>  $paths
     */
    public function add(string $alias, array $paths): void
    {
        $this->call('Watcher.Add', ['alias' => $alias, 'paths' => $paths]);
    }

    /**
     * Watch fewer paths under this name. A name left with none stays, with
     * its callback and its settings, and the shell has no stream for it
     * until add() gives it a path again. Only stop() ends the watch.
     *
     * @param  list<string>  $paths
     */
    public function remove(string $alias, array $paths): void
    {
        $this->call('Watcher.Remove', ['alias' => $alias, 'paths' => $paths]);
    }

    /**
     * Give the watch a new callback, or none with null, in place of the one
     * it had. It keeps its event() class, read back from the shell first
     * when the PHP has not held the watch since it was last reloaded.
     *
     * @param  object|array<array-key, mixed>|string|null  $callback
     */
    public function changed(string $alias, object|array|string|null $callback): void
    {
        $held = $this->held($alias) ?? throw self::notWatched($alias);

        $held = [...$held, 'callback' => $callback, 'lost' => null];

        $this->call('Watcher.Changed', ['alias' => $alias, 'carried' => $this->carried($alias, $held)]);

        $this->held[$alias] = $held;
        unset($this->told[$alias]);
    }

    // ── Batches ────────────────────────────────────────

    /**
     * What a batch for the name runs: the event() class, or null for
     * PathsChanged, and the callback, or null for none or for one
     * the PHP before a reload could not hand over to this one.
     *
     * Null for a batch of a watch this PHP stopped, which the shell
     * sent before it heard of that stop. Nothing at all runs for
     * that batch: not its callback, and not its event either.
     *
     * @return array{event: ?string, callback: object|array<array-key, mixed>|string|null}|null
     */
    public function forBatch(string $alias, mixed $carried): ?array
    {
        if (isset($this->stopped[$alias])) {
            return null;
        }

        $held = $this->held[$alias] ??= $this->fromCarried($alias, $carried);

        if ($held['lost'] !== null) {
            $this->tell($alias, "Watcher: the changed() callback of watch [{$alias}] was not run. {$held['lost']} The event still fires.");
        }

        return ['event' => $held['event'], 'callback' => $held['callback']];
    }

    // ── Helpers ────────────────────────────────────────

    /**
     * What this PHP holds of the watch, read back from the shell when
     * it holds nothing, as it does after a hot reload. Null if the
     * name is not watched, and so the caller can tell it apart.
     *
     * @return Held|null
     */
    private function held(string $alias): ?array
    {
        if (isset($this->held[$alias])) {
            return $this->held[$alias];
        }

        $watch = $this->list()[$alias] ?? null;

        if ($watch === null) {
            return null;
        }

        return $this->held[$alias] = $this->fromCarried($alias, $watch['carried']);
    }

    /** @return Held */
    private function fromCarried(string $alias, mixed $carried): array
    {
        $opened = Carried::open($alias, $carried);
        $rebuilt = Carried::rebuild(is_array($opened['callback'] ?? null) ? $opened['callback'] : null);

        return ['event' => $opened['event'] ?? null, 'callback' => $rebuilt['callback'], 'lost' => $rebuilt['lost']];
    }

    /**
     * @param  Held  $held
     * @return array<string, mixed>|null
     */
    private function carried(string $alias, array $held): ?array
    {
        return Carried::seal($alias, $held['event'], Carried::describe($alias, $held['callback']));
    }

    /**
     * The screen whose $this the callback uses: a closure that uses it in a
     * screen, as menus check after a reload, a callable array that names
     * a screen as its object, or a screen that's given as the object.
     *
     * @param  object|array<array-key, mixed>|string  $callback
     */
    private static function screenOf(object|array|string $callback): ?NativeComponent
    {
        $object = $callback instanceof Closure ? TakenAlong::takenThis($callback) : self::objectOf($callback);

        return $object instanceof NativeComponent ? $object : null;
    }

    /**
     * The object a callback is called on: the object itself, or the one
     * that a callable array names. Null for a closure, a class name,
     * or an array that names a class, since none of them has one.
     *
     * @param  object|array<array-key, mixed>|string  $callback
     */
    private static function objectOf(object|array|string $callback): ?object
    {
        return match (true) {
            $callback instanceof Closure, is_string($callback) => null,
            is_array($callback) => is_object($callback[0] ?? null) ? $callback[0] : null,
            default => $callback,
        };
    }

    private function tell(string $alias, string $line): void
    {
        if (isset($this->told[$alias])) {
            return;
        }

        $this->told[$alias] = true;

        rescue(fn () => Log::warning($line), report: false);
    }

    /**
     * Call the shell, and throw what it refuses. A build without this
     * plugin's native code has no such function and is told so, as
     * a call that does nothing would leave apps none the wiser.
     *
     * @param  array<string, mixed>  $parameters
     * @return array<array-key, mixed>
     *
     * @throws WatcherNotAvailableException|WatchFailedException
     */
    private function call(string $function, array $parameters = []): array
    {
        if (! function_exists('nativephp_call')) {
            throw WatcherNotAvailableException::make($function);
        }

        $answer = nativephp_call($function, $parameters === [] ? '{}' : json_encode($parameters, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));

        if (! is_string($answer)) {
            if (function_exists('nativephp_can') && nativephp_can($function)) {
                throw new WatchFailedException("The shell gave no answer to [{$function}].");
            }

            throw WatcherNotAvailableException::make($function);
        }

        $decoded = json_decode($answer, true);

        if (! is_array($decoded)) {
            throw new WatchFailedException("The shell answered [{$function}] with something that is not JSON.");
        }

        if (isset($decoded['error']) || ($decoded['status'] ?? null) === 'error') {
            throw new WatchFailedException((string) ($decoded['message'] ?? $decoded['error'] ?? "The shell refused [{$function}]."));
        }

        return $decoded;
    }

    private static function notWatched(string $alias): WatchFailedException
    {
        return new WatchFailedException("No watch is named [{$alias}]. Start one with Watcher::watch('{$alias}', \$paths).");
    }
}
