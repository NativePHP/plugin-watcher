<?php

namespace NativePHP\Watcher;

use Closure;
use Illuminate\Support\Traits\Conditionable;
use InvalidArgumentException;
use NativePHP\Watcher\Facades\Watcher;
use NativePHP\Watcher\Internal\Watches;
use SuperNative\Desktop\Internal\Callback\CallbackClass;
use Throwable;

/**
 * A watch being set up. It starts once it goes out of scope, as a dialog
 * shows, or at start(), which returns a handle. A setting that throws
 * leaves it unstarted, so a mistake will never start half a watch.
 */
class PendingWatch
{
    use Conditionable;

    protected bool $recursive = false;

    /** @var list<string> */
    protected array $ignore = [];

    /**
     * The callback and the event() class, only once given, so a name watched again keeps the ones it had.
     *
     * @var array{changed?: object|array<array-key, mixed>|string|null, event?: string}
     */
    protected array $given = [];

    protected ?Watch $started = null;

    protected bool $discarded = false;

    /**
     * @param  list<string>  $paths
     */
    public function __construct(
        protected string $alias,
        protected array $paths,
    ) {}

    /** Watch every folder inside the paths too, and not only what is in each path itself. */
    public function recursive(bool $recursive = true): static
    {
        $this->recursive = $recursive;

        return $this;
    }

    /**
     * Ignore the paths that match a pattern. A pattern without a slash, such
     * as '.git' or '*.log', matches any part of a path; one with a slash,
     * such as 'build/*.map', is matched from the watched path onwards.
     *
     * @param  string|list<string>  $patterns
     *
     * @throws InvalidArgumentException for a pattern that is empty or no string
     */
    public function ignore(string|array $patterns): static
    {
        $this->ignore = $this->orDiscard(fn () => Watches::checkedPatterns([...$this->ignore, ...(array) $patterns]));

        return $this;
    }

    /**
     * Set what runs for each batch of changes, before its event fires. It
     * takes what menu items' clicked() takes, by the same rules, and a
     * later call replaces it. Null clears the callback that it had.
     *
     * @param  object|array<array-key, mixed>|string|null  $callback  a closure, an invokable object, a callable array, a callback class, or an event class
     *
     * @throws InvalidArgumentException for anything that cannot be called, a class name that is no callback, and a callback that uses a screen's $this
     */
    public function changed(object|array|string|null $callback): static
    {
        if ($callback !== null) {
            $this->orDiscard(fn () => Watches::ensureCallback($callback, 'changed()', $this->alias));
        }

        $this->given['changed'] = $callback;

        return $this;
    }

    /**
     * Set the event class a batch fires in place of PathsChanged. The class
     * must exist, and it is built from the values its constructor names,
     * `alias` and `changes`, as an event class given to changed() is.
     *
     * @param  class-string  $class
     *
     * @throws InvalidArgumentException for a name that is no class of the app
     */
    public function event(string $class): static
    {
        if (! CallbackClass::isClassName($class) || ! class_exists($class)) {
            $this->discarded = true;

            throw new InvalidArgumentException(
                "event() was given [{$class}], which is not a class of this app. It takes the class that a batch of changes fires in the place of PathsChanged."
            );
        }

        $this->given['event'] = $class;

        return $this;
    }

    /**
     * Start the watch now, in place of any watch with the same name, and
     * get its handle. A path which does not exist throws, and a watch
     * that the name had before keeps on running exactly as it was.
     */
    public function start(): Watch
    {
        return $this->started ??= Watcher::begin($this->alias, $this->paths, [
            'recursive' => $this->recursive,
            'ignore' => $this->ignore,
            ...$this->given,
        ]);
    }

    /** Start the watch as the builder goes out of scope, unless it started or a setting threw. */
    public function __destruct()
    {
        if ($this->started !== null || $this->discarded) {
            return;
        }

        try {
            $this->start();
        } catch (Throwable $e) {
            // A destructor that throws ends PHP with a fatal error, so the
            // failure is reported instead, and reporting may fail, too:
            // with no handler bound, it is written to the error log.
            try {
                report($e);
            } catch (Throwable) {
                error_log('Watcher: watch ['.$this->alias.'] did not start. '.$e->getMessage());
            }
        }
    }

    /**
     * @template T
     *
     * @param  Closure(): T  $step
     * @return T
     */
    protected function orDiscard(Closure $step): mixed
    {
        try {
            return $step();
        } catch (Throwable $e) {
            $this->discarded = true;

            throw $e;
        }
    }
}
