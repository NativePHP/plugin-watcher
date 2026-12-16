<?php

use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use NativePHP\Watcher\Facades\Watcher;
use NativePHP\Watcher\Tests\Support\FakeWatcherShell;
use NativePHP\Watcher\Tests\Support\InboxChanged;
use NativePHP\Watcher\Tests\Support\MarkedInboxChanged;
use NativePHP\Watcher\Tests\Support\Screens\Elsewhere;
use NativePHP\Watcher\Tests\Support\Screens\WatchesInbox;
use NativePHP\Watcher\Tests\Support\WatchLog;
use SuperNative\Core\Attributes\On;
use SuperNative\Core\Edge\Element;
use SuperNative\Core\Edge\Elements\Text;
use SuperNative\Core\Edge\NativeComponent;
use SuperNative\Desktop\Facades\Window;
use SuperNative\Desktop\Internal\Surface\SurfaceId;
use SuperNative\Desktop\Tests\Support\FakeRuntime;

beforeEach(function () {
    WatchesInbox::$folder = $this->folder = $this->scratchFolder();

    Route::window('main', fn () => Route::native('/', WatchesInbox::class));
    Route::window('helper', fn () => Route::native('/helper', WatchesInbox::class));
    Route::window('other', fn () => Route::native('/other', Elsewhere::class));

    $this->batch = fn (string $alias = 'inbox') => $this->coordinator->handle(FakeWatcherShell::batch($alias, [
        ['path' => $this->folder.'/scan.pdf', 'kind' => 'created'],
    ]));
});

it('turns a watch on and off from a screen action', function () {
    $this->coordinator = $this->bootApp();
    $screen = $this->coordinator->componentFor(SurfaceId::PRIMARY);

    $this->coordinator->press(SurfaceId::PRIMARY, 'toggle');

    expect($screen->watching)->toBeTrue()
        ->and(FakeRuntime::callsTo('Watcher.Watch')[0])->toMatchArray(['alias' => 'inbox', 'paths' => [$this->folder]]);

    $this->coordinator->press(SurfaceId::PRIMARY, 'toggle');

    expect($screen->watching)->toBeFalse()
        ->and(Watcher::all())->toBe([])
        ->and(FakeRuntime::callsTo('Watcher.Stop'))->toBe([['alias' => 'inbox']]);
});

it('hands PathsChanged to each screen that listens for its name, with its window current, and paints it', function () {
    $this->coordinator = $this->bootApp(function () {
        Window::open('main');
        Window::open('helper');
        Window::open('other');
    });
    Watcher::watch('inbox', $this->folder);
    $published = count(FakeRuntime::publishedSurfaces());

    ($this->batch)();

    expect(WatchLog::$lines)->toEqualCanonicalizing(['screen heard inbox in main', 'screen heard inbox in helper'])
        ->and($this->coordinator->componentFor(SurfaceId::PRIMARY)->files)->toBe(['created scan.pdf'])
        ->and(array_slice(FakeRuntime::publishedSurfaces(), $published))->toEqualCanonicalizing([SurfaceId::PRIMARY, SurfaceId::for('helper')]);
});

it('leaves a screen that listens for another name alone', function () {
    $this->coordinator = $this->bootApp();
    Watcher::watch('projects', $this->folder);

    ($this->batch)('projects');

    expect(WatchLog::$lines)->toBe([]);
});

it('hands screens the class of event() only when it is marked, as for any event of the app', function () {
    $this->coordinator = $this->bootApp();
    $heard = [];
    Event::listen(InboxChanged::class, function () use (&$heard) {
        $heard[] = 'plain';
    });
    Route::native('/plain', HearsPlainInbox::class);
    Window::open('plain', '/plain');
    Watcher::watch('inbox', $this->folder)->event(InboxChanged::class);

    ($this->batch)();

    expect($heard)->toBe(['plain'])
        ->and(WatchLog::$lines)->toBe([]);

    Watcher::watch('inbox', $this->folder)->event(MarkedInboxChanged::class);
    Route::native('/marked', HearsMarkedInbox::class);
    Window::open('marked', '/marked');

    ($this->batch)();

    expect(WatchLog::$lines)->toBe(['marked screen heard inbox']);
});

it('refuses a closure that uses the $this of a screen, on the line that gives it', function (string $action, string $alias) {
    $this->coordinator = $this->bootApp();
    Watcher::watch('inbox', $this->folder);
    $screen = $this->coordinator->componentFor(SurfaceId::PRIMARY);

    expect(fn () => $screen->{$action}())->toThrow(
        InvalidArgumentException::class,
        'changed() was given a callback that uses $this of the component ['.WatchesInbox::class."]. A watch outlives its component, and a component you come back to is a new one, which never reconnects to the old callback. Do the work in a Laravel listener for PathsChanged, and update the component with #[On(PathsChanged::class, when: ['alias' => '{$alias}'])] on it. See https://nativephp.com/docs/desktop/3/plugins/core/filesystem-watcher#from-a-component",
    );

    expect(array_column(FakeRuntime::callsTo('Watcher.Watch'), 'alias'))->toBe(['inbox'])
        ->and(FakeRuntime::callsTo('Watcher.Changed'))->toBe([]);
})->with([
    'on the builder' => ['watchWithThis', 'screen'],
    'on the handle' => ['changeWithThis', 'inbox'],
    'as a callable array' => ['watchWithMethod', 'screen'],
]);

it('runs a closure from a screen that does not use $this, after its window closes too', function () {
    $this->coordinator = $this->bootApp(function () {
        Window::open('main');
        Window::open('helper');
    });
    $this->coordinator->press(SurfaceId::for('helper'), 'watchWithoutThis');

    ($this->batch)('screen');
    Window::close('helper');
    ($this->batch)('screen');

    expect(WatchLog::$lines)->toBe(['screen closure heard scan.pdf', 'screen closure heard scan.pdf']);
});

class HearsPlainInbox extends NativeComponent
{
    #[On(InboxChanged::class)]
    public function heard(string $alias): void
    {
        WatchLog::add("plain screen heard {$alias}");
    }

    public function render(): Element
    {
        return Text::make('Plain');
    }
}

class HearsMarkedInbox extends NativeComponent
{
    #[On(MarkedInboxChanged::class)]
    public function heard(string $alias): void
    {
        WatchLog::add("marked screen heard {$alias}");
    }

    public function render(): Element
    {
        return Text::make('Marked');
    }
}
