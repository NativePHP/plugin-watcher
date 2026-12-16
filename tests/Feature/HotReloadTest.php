<?php

use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use NativePHP\Watcher\Events\PathsChanged;
use NativePHP\Watcher\Facades\Watcher;
use NativePHP\Watcher\Internal\Carried;
use NativePHP\Watcher\Internal\Watches;
use NativePHP\Watcher\Tests\Support\FakeWatcherShell;
use NativePHP\Watcher\Tests\Support\InboxChanged;
use NativePHP\Watcher\Tests\Support\NotesChanges;
use NativePHP\Watcher\Tests\Support\Screens\Elsewhere;
use NativePHP\Watcher\Tests\Support\Screens\WatchesInbox;
use NativePHP\Watcher\Tests\Support\WakeProbe;
use NativePHP\Watcher\Tests\Support\WatchesOnBoot;
use NativePHP\Watcher\Tests\Support\WatchLog;
use NativePHP\Watcher\WatcherManager;
use SuperNative\Desktop\Facades\Window;
use SuperNative\Desktop\Internal\HotReload\HotReloader;
use SuperNative\Desktop\Internal\Surface\SurfaceId;

// The shell keeps each watch through a reload in place, and with it what
// PHP gave it to keep: the event() class, and the callback as a class
// name, or a closure's text. The PHP after a reload holds nothing.

/** The PHP after a reload: nothing held, the shell's watches as they were. */
function reloadPhp(): void
{
    app()->forgetInstance(Watches::class);
    app()->forgetInstance(WatcherManager::class);
    Watcher::clearResolvedInstances();
    Carried::reset();
}

beforeEach(function () {
    WakeProbe::$woke = false;
    WatchesInbox::$folder = $this->folder = $this->scratchFolder('a', 'b');

    Route::window('main', fn () => Route::native('/', Elsewhere::class));
    Route::window('helper', fn () => Route::native('/helper', WatchesInbox::class));

    armHotReload();
    $this->coordinator = $this->bootApp();

    Event::listen(PathsChanged::class, fn (PathsChanged $event) => WatchLog::add("listener heard PathsChanged for {$event->alias}"));
    Event::listen(InboxChanged::class, fn (InboxChanged $event) => WatchLog::add("listener heard InboxChanged for {$event->alias}"));

    $this->batch = fn (string $alias = 'inbox') => $this->coordinator->handle(FakeWatcherShell::batch($alias, [
        ['path' => $this->folder.'/a/scan.pdf', 'kind' => 'created'],
    ]));
});

it('runs a callback class and fires the event() class after a reload', function () {
    Watcher::watch('inbox', $this->folder.'/a')->changed(NotesChanges::class)->event(InboxChanged::class);

    reloadPhp();
    ($this->batch)();

    expect(WatchLog::$lines)->toBe(['callback class heard '.InboxChanged::class.' for inbox in none', 'listener heard InboxChanged for inbox']);
});

it('builds a closure again from its text after a reload, with what it captured', function () {
    $prefix = 'rebuilt';
    Watcher::watch('inbox', $this->folder.'/a')->changed(
        fn (PathsChanged $event) => WatchLog::add("{$prefix} closure heard {$event->alias}")
    );

    reloadPhp();
    ($this->batch)();
    ($this->batch)();

    expect(WatchLog::$lines)->toBe([
        'rebuilt closure heard inbox', 'listener heard PathsChanged for inbox',
        'rebuilt closure heard inbox', 'listener heard PathsChanged for inbox',
    ]);
});

it('builds a closure from the app provider\'s boot() again after a reload, with no window current', function () {
    WatchesOnBoot::$folder = $this->folder.'/a';
    $this->coordinator = $this->rebootApp(fn () => (new WatchesOnBoot)->boot());

    ($this->batch)();
    reloadPhp();
    ($this->batch)();

    expect(WatchLog::$lines)->toBe([
        'boot closure heard scan.pdf in none', 'listener heard PathsChanged for inbox',
        'boot closure heard scan.pdf in none', 'listener heard PathsChanged for inbox',
    ]);
});

it('runs nothing for a screen\'s closure that shares its line after a reload, says so once, and fires the event', function () {
    Window::open('helper');
    $this->coordinator->press(SurfaceId::for('helper'), 'watchOnOneLine');

    ($this->batch)('screen');
    reloadPhp();
    $logged = laravelLogOf(function () {
        ($this->batch)('screen');
        ($this->batch)('screen');
    });

    expect(WatchLog::$lines)->toBe(['one line heard scan.pdf', 'listener heard PathsChanged for screen', 'listener heard PathsChanged for screen', 'listener heard PathsChanged for screen'])
        ->and(array_values(array_filter($logged, fn ($line) => str_contains($line, 'Watcher'))))->toBe([
            'Watcher: the changed() callback of watch [screen] was not run. It was written in a screen on the line of another closure, so whether it used $this could not be told, and it stayed in the PHP before the hot reload. Write it on a line of its own. The event still fires.',
        ]);
});

it('keeps the callback the shell held when a name is watched again after a reload', function () {
    Watcher::watch('inbox', $this->folder.'/a')->changed(NotesChanges::class);

    reloadPhp();
    Watcher::watch('inbox', $this->folder.'/b');
    reloadPhp();
    ($this->batch)();

    expect(WatchLog::$lines)->toBe(['callback class heard '.PathsChanged::class.' for inbox in none', 'listener heard PathsChanged for inbox']);
});

it('keeps the event() class the shell held when changed() is called after a reload', function () {
    Watcher::watch('inbox', $this->folder.'/a')->event(InboxChanged::class);

    reloadPhp();
    Watcher::get('inbox')->changed(NotesChanges::class);
    reloadPhp();
    ($this->batch)();

    expect(WatchLog::$lines)->toBe(['callback class heard '.InboxChanged::class.' for inbox in none', 'listener heard InboxChanged for inbox']);
});

it('keeps a class name, and no closure text, in an app without hot reload', function () {
    app()->instance(HotReloader::class, new HotReloader);

    Watcher::watch('inbox', $this->folder.'/a')->changed(fn () => null);
    Watcher::watch('other', $this->folder.'/b')->changed(NotesChanges::class);

    expect(FakeWatcherShell::$watches['inbox']['carried']['callback'])->toBeNull()
        ->and(FakeWatcherShell::$watches['other']['carried']['callback'])->toBe(['class' => NotesChanges::class]);
});

it('keeps nothing for a reload in an app without a key', function () {
    config()->set('app.key', '');
    app()->forgetInstance('encrypter');
    Watcher::watch('inbox', $this->folder.'/a')->changed(NotesChanges::class);

    expect(FakeWatcherShell::$watches['inbox']['carried'])->toBeNull();
});

describe('what the shell hands back', function () {
    beforeEach(function () {
        Watcher::watch('inbox', $this->folder.'/a')->changed(NotesChanges::class);

        $this->forged = ['event' => null, 'callback' => ['closure' => base64_encode(serialize(new WakeProbe))]];
    });

    it('is dropped without being read when its seal does not match', function (string $how) {
        FakeWatcherShell::$watches['inbox']['carried'] = match ($how) {
            'no seal' => $this->forged,
            'a forged seal' => [...$this->forged, 'seal' => str_repeat('0', 64)],
            'a seal for another watch' => Carried::seal('other', null, $this->forged['callback']),
            'a seal with another key' => [...$this->forged, 'seal' => hash_hmac('sha256', Carried::PURPOSE.json_encode(['inbox', null, $this->forged['callback']]), 'another-key')],
            'no envelope at all' => base64_encode(serialize(new WakeProbe)),
        };

        reloadPhp();
        $logged = laravelLogOf(fn () => ($this->batch)());

        expect(WakeProbe::$woke)->toBeFalse()
            ->and(WatchLog::$lines)->toBe(['listener heard PathsChanged for inbox'])
            ->and($logged)->toContain('Watcher: what the shell kept of the callback and event() of watch [inbox] was dropped, as this app did not write it.');
    })->with(['no seal', 'a forged seal', 'a seal for another watch', 'a seal with another key', 'no envelope at all']);

    it('is read once its seal matches, which is what the probe above leans on', function () {
        FakeWatcherShell::$watches['inbox']['carried'] = Carried::seal('inbox', null, ['closure' => base64_encode(serialize(new WakeProbe))]);

        reloadPhp();
        ($this->batch)();

        expect(WakeProbe::$woke)->toBeTrue();
    });

    it('swaps no class in for the one the app gave', function () {
        $carried = FakeWatcherShell::$watches['inbox']['carried'];
        FakeWatcherShell::$watches['inbox']['carried'] = [...$carried, 'event' => InboxChanged::class];

        reloadPhp();
        ($this->batch)();

        expect(WatchLog::$lines)->toBe(['listener heard PathsChanged for inbox']);
    });
});
