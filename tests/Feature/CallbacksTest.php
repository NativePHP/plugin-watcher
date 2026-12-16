<?php

use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use NativePHP\Watcher\Events\PathsChanged;
use NativePHP\Watcher\Facades\Watcher;
use NativePHP\Watcher\Tests\Support\CountsChanges;
use NativePHP\Watcher\Tests\Support\FakeWatcherShell;
use NativePHP\Watcher\Tests\Support\FilesArrived;
use NativePHP\Watcher\Tests\Support\InboxChanged;
use NativePHP\Watcher\Tests\Support\NeedsMore;
use NativePHP\Watcher\Tests\Support\NeitherKind;
use NativePHP\Watcher\Tests\Support\NotesChanges;
use NativePHP\Watcher\Tests\Support\StaticHandler;
use NativePHP\Watcher\Tests\Support\WatchLog;
use SuperNative\Desktop\Tests\Support\FakeRuntime;

beforeEach(function () {
    $this->folder = $this->scratchFolder('a', 'b');
    $this->coordinator = $this->bootApp();

    Event::listen(PathsChanged::class, fn (PathsChanged $event) => WatchLog::add("listener heard PathsChanged for {$event->alias}"));
    Event::listen(InboxChanged::class, fn (InboxChanged $event) => WatchLog::add("listener heard InboxChanged for {$event->alias}"));
    Event::listen(FilesArrived::class, fn (FilesArrived $event) => WatchLog::add('listener heard FilesArrived with '.count($event->changes)));

    $this->batch = fn (string $alias = 'inbox') => $this->coordinator->handle(FakeWatcherShell::batch($alias, [
        ['path' => $this->folder.'/a/scan.pdf', 'kind' => 'created'],
    ]));
});

it('runs a closure with PathsChanged before the event fires, with no window current', function () {
    Watcher::watch('inbox', $this->folder.'/a')->changed(function (PathsChanged $event) {
        WatchLog::add("closure heard {$event->changes[0]['kind']} in ".WatchLog::current());
    });

    ($this->batch)();

    expect(WatchLog::$lines)->toBe(['closure heard created in none', 'listener heard PathsChanged for inbox']);
});

it('calls an invokable object, and a callable array', function () {
    $counter = new CountsChanges;
    Watcher::watch('inbox', $this->folder.'/a')->changed($counter);
    Watcher::watch('other', $this->folder.'/b')->changed([StaticHandler::class, 'changed']);

    ($this->batch)();
    ($this->batch)('other');

    expect(WatchLog::$lines)->toBe([
        'invokable counted 1', 'listener heard PathsChanged for inbox',
        'static heard other', 'listener heard PathsChanged for other',
    ]);
});

it('builds a callback class with the container, and calls it with the event', function () {
    Watcher::watch('inbox', $this->folder.'/a')->changed(NotesChanges::class);

    ($this->batch)();

    expect(WatchLog::$lines)->toBe(['callback class heard '.PathsChanged::class.' for inbox in none', 'listener heard PathsChanged for inbox']);
});

it('dispatches an event class given as a callback beside PathsChanged, before it', function () {
    Watcher::watch('inbox', $this->folder.'/a')->changed(FilesArrived::class);

    ($this->batch)();

    expect(WatchLog::$lines)->toBe(['listener heard FilesArrived with 1', 'listener heard PathsChanged for inbox']);
});

it('fires the class of event() in place of PathsChanged, built from the values it names', function () {
    Event::fake([InboxChanged::class, PathsChanged::class]);
    Watcher::watch('inbox', $this->folder.'/a')->event(InboxChanged::class);

    ($this->batch)();

    Event::assertNotDispatched(PathsChanged::class);
    Event::assertDispatched(InboxChanged::class, fn (InboxChanged $event) => $event->alias === 'inbox'
        && $event->changes === [['path' => $this->folder.'/a/scan.pdf', 'kind' => 'created']]);
});

it('hands a callback the class of event(), and an event class built from its properties', function () {
    Watcher::watch('inbox', $this->folder.'/a')->event(InboxChanged::class)->changed(NotesChanges::class);
    Watcher::watch('other', $this->folder.'/b')->changed(FilesArrived::class)->event(InboxChanged::class);

    ($this->batch)();
    ($this->batch)('other');

    expect(WatchLog::$lines)->toBe([
        'callback class heard '.InboxChanged::class.' for inbox in none', 'listener heard InboxChanged for inbox',
        'listener heard FilesArrived with 1', 'listener heard InboxChanged for other',
    ]);
});

it('reports a callback that throws, and fires the event still', function () {
    Exceptions::fake();
    Watcher::watch('inbox', $this->folder.'/a')->changed(fn () => throw new RuntimeException('scanner offline'));

    ($this->batch)();

    Exceptions::assertReportedCount(1);
    Exceptions::assertReported(fn (RuntimeException $e) => $e->getMessage() === 'scanner offline');
    expect(WatchLog::$lines)->toBe(['listener heard PathsChanged for inbox']);
});

it('reports an event() class that refuses the values, and runs nothing for that batch', function () {
    Exceptions::fake();
    Watcher::watch('inbox', $this->folder.'/a')->event(NeedsMore::class)->changed(fn () => WatchLog::add('ran'));

    ($this->batch)();

    expect(WatchLog::$lines)->toBe([]);
    Exceptions::assertReportedCount(1);
    Exceptions::assertReported(fn (RuntimeException $e) => str_contains($e->getMessage(), '['.NeedsMore::class.'] could not be built for watch [inbox]'));
});

it('refuses what no batch can run, on the line of changed() and event()', function () {
    $watch = fn () => Watcher::watch('inbox', $this->folder.'/a');

    expect(fn () => $watch()->changed('NoSuchClass'))->toThrow(InvalidArgumentException::class, 'changed() was given [NoSuchClass], which is not a class of this app')
        ->and(fn () => $watch()->changed(NeitherKind::class))->toThrow(InvalidArgumentException::class, 'has no public handle() or __invoke() method, and is no event class')
        ->and(fn () => $watch()->changed(new NeitherKind))->toThrow(InvalidArgumentException::class, 'which has no __invoke() method')
        ->and(fn () => $watch()->changed([NeitherKind::class, 'missing']))->toThrow(InvalidArgumentException::class, 'an array that cannot be called')
        ->and(fn () => $watch()->event('NoSuchClass'))->toThrow(InvalidArgumentException::class, 'in the place of PathsChanged')
        ->and(fn () => Watcher::watch('inbox', $this->folder.'/a')->start()->changed('NoSuchClass'))->toThrow(InvalidArgumentException::class);

    expect(Arr::pluck(FakeRuntime::callsTo('Watcher.Watch'), 'alias'))->toBe(['inbox']);
});

it('replaces a callback with a later changed(), and takes it away with null', function () {
    $watch = Watcher::watch('inbox', $this->folder.'/a')->changed(fn () => WatchLog::add('first'))->changed(fn () => WatchLog::add('second'))->start();

    ($this->batch)();
    $watch->changed(fn () => WatchLog::add('third'));
    ($this->batch)();
    $watch->changed(null);
    ($this->batch)();

    expect(WatchLog::$lines)->toBe([
        'second', 'listener heard PathsChanged for inbox',
        'third', 'listener heard PathsChanged for inbox',
        'listener heard PathsChanged for inbox',
    ]);
});

it('keeps the callback and the event() class when a name is watched again without them', function () {
    Watcher::watch('inbox', $this->folder.'/a')->changed(NotesChanges::class)->event(InboxChanged::class);
    Watcher::watch('inbox', $this->folder.'/b')->recursive();

    ($this->batch)();

    expect(WatchLog::$lines)->toBe(['callback class heard '.InboxChanged::class.' for inbox in none', 'listener heard InboxChanged for inbox']);
});

it('keeps the callback and the event() class across add() and remove()', function () {
    Watcher::watch('projects', $this->folder.'/a')->changed(fn () => WatchLog::add('kept'))->event(InboxChanged::class);

    Watcher::get('projects')->remove($this->folder.'/a');
    Watcher::get('projects')->add($this->folder.'/b');
    ($this->batch)('projects');

    expect(WatchLog::$lines)->toBe(['kept', 'listener heard InboxChanged for projects']);
});

it('fires the callback and PathsChanged for a path added after the last one was removed', function () {
    Watcher::watch('projects', $this->folder.'/a')->changed(fn (PathsChanged $event) => WatchLog::add('ran for '.basename($event->changes[0]['path'])));

    Watcher::get('projects')->remove($this->folder.'/a');
    Watcher::get('projects')->add($this->folder.'/b');
    $this->coordinator->handle(FakeWatcherShell::batch('projects', [['path' => $this->folder.'/b/new.txt', 'kind' => 'created']]));

    expect(WatchLog::$lines)->toBe(['ran for new.txt', 'listener heard PathsChanged for projects']);
});
