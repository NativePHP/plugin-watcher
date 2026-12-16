<?php

use Illuminate\Support\Facades\Exceptions;
use NativePHP\Watcher\Events\PathsChanged;
use NativePHP\Watcher\Exceptions\WatcherNotAvailableException;
use NativePHP\Watcher\Exceptions\WatchFailedException;
use NativePHP\Watcher\Facades\Watcher;
use NativePHP\Watcher\Tests\Support\FakeWatcherShell;
use NativePHP\Watcher\Watch;
use SuperNative\Desktop\Tests\Support\FakeRuntime;

beforeEach(function () {
    $this->folder = $this->scratchFolder('a', 'b', 'c');
});

it('starts a watch as its builder goes out of scope, with what was set on it', function () {
    Watcher::watch('inbox', $this->folder.'/a/')->recursive()->ignore(['.git', '*.log']);

    expect(FakeRuntime::callsTo('Watcher.Watch'))->toHaveCount(1)
        ->and(FakeRuntime::callsTo('Watcher.Watch')[0])->toMatchArray([
            'alias' => 'inbox',
            'paths' => [$this->folder.'/a'],
            'recursive' => true,
            'ignore' => ['.git', '*.log'],
        ]);
});

it('starts a watch at start(), once, and hands back its handle', function () {
    $pending = Watcher::watch('inbox', $this->folder.'/a');

    $watch = $pending->start();
    unset($pending);

    expect($watch)->toBeInstanceOf(Watch::class)
        ->and($watch->alias)->toBe('inbox')
        ->and(FakeRuntime::callsTo('Watcher.Watch'))->toHaveCount(1);
});

it('watches no folders inside a path unless the watch is recursive', function () {
    Watcher::watch('inbox', $this->folder.'/a');

    expect(FakeRuntime::callsTo('Watcher.Watch')[0])->toMatchArray(['recursive' => false, 'ignore' => []]);
});

it('takes several paths under one name, each once', function () {
    $watch = Watcher::watch('projects', [$this->folder.'/a', $this->folder.'/b', $this->folder.'/a/'])->start();

    expect($watch->paths())->toBe([$this->folder.'/a', $this->folder.'/b']);
});

it('adds and removes paths through the handle, which the shell holds', function () {
    Watcher::watch('projects', [$this->folder.'/a', $this->folder.'/b']);

    Watcher::get('projects')->add($this->folder.'/c')->remove($this->folder.'/a');

    expect(Watcher::get('projects')->paths())->toBe([$this->folder.'/b', $this->folder.'/c'])
        ->and(FakeRuntime::callsTo('Watcher.Add'))->toBe([['alias' => 'projects', 'paths' => [$this->folder.'/c']]])
        ->and(FakeRuntime::callsTo('Watcher.Remove'))->toBe([['alias' => 'projects', 'paths' => [$this->folder.'/a']]]);
});

it('keeps a name whose last path was removed, until stop() ends it', function () {
    Watcher::watch('projects', $this->folder.'/a');

    Watcher::get('projects')->remove($this->folder.'/a');

    expect(Watcher::get('projects'))->toBeInstanceOf(Watch::class)
        ->and(Watcher::get('projects')->paths())->toBe([])
        ->and(array_keys(Watcher::all()))->toBe(['projects']);

    Watcher::get('projects')->add($this->folder.'/b');

    expect(Watcher::get('projects')->paths())->toBe([$this->folder.'/b']);
});

it('sets up a name with no paths, to be given them later', function () {
    Watcher::watch('projects')->recursive();

    expect(Watcher::get('projects')->paths())->toBe([])
        ->and(FakeRuntime::callsTo('Watcher.Watch')[0])->toMatchArray(['paths' => [], 'recursive' => true]);
});

it('lists every watch by name, and gets one, or null', function () {
    Watcher::watch('inbox', $this->folder.'/a');
    Watcher::watch('projects', $this->folder.'/b');

    expect(Watcher::all())->toEqual(['inbox' => new Watch('inbox'), 'projects' => new Watch('projects')])
        ->and(Watcher::get('inbox'))->toEqual(new Watch('inbox'))
        ->and(Watcher::get('missing'))->toBeNull();
});

it('stops a watch, and answers false for a name with none', function () {
    Watcher::watch('inbox', $this->folder.'/a');

    expect(Watcher::stop('inbox'))->toBeTrue()
        ->and(Watcher::get('inbox'))->toBeNull()
        ->and(Watcher::stop('inbox'))->toBeFalse();
});

it('stops a watch through its handle', function () {
    $watch = Watcher::watch('inbox', $this->folder.'/a')->start();

    expect($watch->stop())->toBeTrue()
        ->and(Watcher::all())->toBe([]);
});

it('replaces the watch a name had when the name is watched again', function () {
    Watcher::watch('inbox', $this->folder.'/a')->recursive();
    Watcher::watch('inbox', $this->folder.'/b');

    expect(Watcher::get('inbox')->paths())->toBe([$this->folder.'/b'])
        ->and(FakeWatcherShell::$watches['inbox']['recursive'])->toBeFalse()
        ->and(array_keys(Watcher::all()))->toBe(['inbox']);
});

it('throws for a path that does not exist, and the watch the name had runs on', function () {
    Watcher::watch('inbox', $this->folder.'/a');

    expect(fn () => Watcher::watch('inbox', $this->folder.'/missing')->start())
        ->toThrow(WatchFailedException::class, "The path [{$this->folder}/missing] does not exist")
        ->and(Watcher::get('inbox')->paths())->toBe([$this->folder.'/a'])
        ->and(fn () => Watcher::get('inbox')->add($this->folder.'/missing'))->toThrow(WatchFailedException::class);
});

it('reports a watch that a builder could not start as it went out of scope', function () {
    Exceptions::fake();

    Watcher::watch('inbox', $this->folder.'/missing');

    Exceptions::assertReportedCount(1);
    Exceptions::assertReported(fn (WatchFailedException $e) => str_contains($e->getMessage(), 'does not exist'));
});

it('refuses a relative path and an empty name on the line that gives them', function () {
    expect(fn () => Watcher::watch('inbox', 'storage/inbox'))->toThrow(InvalidArgumentException::class, 'not an absolute path')
        ->and(fn () => Watcher::watch(' ', $this->folder))->toThrow(InvalidArgumentException::class, 'A watch needs a name')
        ->and(fn () => Watcher::watch('inbox', $this->folder)->ignore(['']))->toThrow(InvalidArgumentException::class, 'ignore()')
        ->and(fn () => Watcher::watch('inbox', [$this->folder])->start()->add('relative'))->toThrow(InvalidArgumentException::class, 'add() was given [relative]');
});

it('starts nothing from a builder whose setting threw', function () {
    try {
        Watcher::watch('inbox', $this->folder)->ignore([42]);
    } catch (InvalidArgumentException) {
    }

    expect(FakeRuntime::callsTo('Watcher.Watch'))->toBe([]);
});

it('throws for a call on a name that is not watched', function () {
    expect(fn () => (new Watch('gone'))->paths())->toThrow(WatchFailedException::class, 'No watch is named [gone]')
        ->and(fn () => (new Watch('gone'))->add($this->folder))->toThrow(WatchFailedException::class, 'No watch is named [gone]')
        ->and(fn () => (new Watch('gone'))->changed(fn () => null))->toThrow(WatchFailedException::class, 'No watch is named [gone]');
});

it('tells a build without the plugin\'s native code that the watcher is not in it', function () {
    FakeRuntime::without('Watcher.Watch');

    expect(fn () => Watcher::watch('inbox', $this->folder)->start())
        ->toThrow(WatcherNotAvailableException::class, 'The filesystem watcher is not in this build');
});

it('fires PathsChanged with the name and the changes of a batch', function () {
    Event::fake([PathsChanged::class]);
    $coordinator = $this->bootApp();
    Watcher::watch('inbox', $this->folder.'/a');

    $coordinator->handle(FakeWatcherShell::batch('inbox', [
        ['path' => $this->folder.'/a/scan.pdf', 'kind' => 'created'],
        ['path' => $this->folder.'/a/old.pdf', 'kind' => 'removed'],
    ]));

    Event::assertDispatchedTimes(PathsChanged::class, 1);
    Event::assertDispatched(PathsChanged::class, fn (PathsChanged $event) => $event->alias === 'inbox' && $event->changes === [
        ['path' => $this->folder.'/a/scan.pdf', 'kind' => 'created'],
        ['path' => $this->folder.'/a/old.pdf', 'kind' => 'removed'],
    ]);
});

it('hands Laravel\'s listeners a batch with no window open', function () {
    $coordinator = $this->bootApp(fn () => null);
    Watcher::watch('inbox', $this->folder.'/a');
    $heard = [];
    Event::listen(PathsChanged::class, function (PathsChanged $event) use (&$heard) {
        $heard[] = $event->alias;
    });

    $coordinator->handle(FakeWatcherShell::batch('inbox', [['path' => $this->folder.'/a/x', 'kind' => 'created']]));

    expect($heard)->toBe(['inbox']);
});

it('runs nothing for a batch the shell sent just before the watch was stopped', function () {
    $coordinator = $this->bootApp();
    Watcher::watch('inbox', $this->folder.'/a');
    $batch = FakeWatcherShell::batch('inbox', [['path' => $this->folder.'/a/x', 'kind' => 'created']]);
    Watcher::stop('inbox');
    $heard = 0;
    Event::listen(PathsChanged::class, function () use (&$heard) {
        $heard++;
    });

    $coordinator->handle($batch);

    expect($heard)->toBe(0);
});
