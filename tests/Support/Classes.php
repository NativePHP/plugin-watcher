<?php

namespace NativePHP\Watcher\Tests\Support;

use Illuminate\Foundation\Events\Dispatchable;
use NativePHP\Watcher\Events\PathsChanged;
use NativePHP\Watcher\Facades\Watcher;
use SuperNative\Core\Contracts\BroadcastsGlobally;
use SuperNative\Desktop\Facades\Window;

/** A callback class, which the container builds for each batch. */
class NotesChanges
{
    public function handle(object $event): void
    {
        WatchLog::add('callback class heard '.$event::class.' for '.$event->alias.' in '.WatchLog::current());
    }
}

/** An event class given to changed(), dispatched before the watch's own event. */
class FilesArrived
{
    use Dispatchable;

    public function __construct(public string $alias, public array $changes = []) {}
}

/** The class a watch fires in place of PathsChanged, with event(). */
class InboxChanged
{
    use Dispatchable;

    public function __construct(public array $changes, public string $alias = '') {}
}

/** The same, marked, so that screens hear it through core's dispatcher. */
class MarkedInboxChanged implements BroadcastsGlobally
{
    use Dispatchable;

    public function __construct(public string $alias, public array $changes) {}
}

/** An event() class whose constructor wants a value no batch has. */
class NeedsMore
{
    public function __construct(public string $alias, public int $count) {}
}

/** An invokable object, called with the event. */
class CountsChanges
{
    public int $count = 0;

    public function __invoke(object $event): void
    {
        $this->count += count($event->changes);

        WatchLog::add("invokable counted {$this->count}");
    }
}

/** A class with a static method, for a callable array. */
class StaticHandler
{
    public static function changed(PathsChanged $event): void
    {
        WatchLog::add('static heard '.$event->alias);
    }
}

/** A class that is neither a callback class nor an event class. */
class NeitherKind
{
    public function other(): void {}
}

/** Notes being woken by unserialize(), which no forged value may ever do. */
class WakeProbe
{
    public static bool $woke = false;

    public function __wakeup(): void
    {
        static::$woke = true;
    }
}

/** An app's NativeAppServiceProvider, which sets up a watch as the app starts. */
class WatchesOnBoot
{
    public static string $folder = '';

    public function boot(): void
    {
        Window::open('main');

        $prefix = 'boot';

        Watcher::watch('inbox', static::$folder)->changed(function (PathsChanged $event) use ($prefix) {
            WatchLog::add("{$prefix} closure heard ".basename($event->changes[0]['path']).' in '.WatchLog::current());
        });
    }
}
