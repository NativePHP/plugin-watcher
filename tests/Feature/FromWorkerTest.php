<?php

use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use NativePHP\Watcher\Events\PathsChanged;
use NativePHP\Watcher\Exceptions\WatchFailedException;
use NativePHP\Watcher\Facades\Watcher;
use NativePHP\Watcher\Tests\Support\CountsChanges;
use NativePHP\Watcher\Tests\Support\FakeWatcherShell;
use NativePHP\Watcher\Tests\Support\NotesChanges;
use NativePHP\Watcher\Tests\Support\Screens\Elsewhere;
use NativePHP\Watcher\Tests\Support\WatchLog;
use NativePHP\Watcher\Watch;
use NativePHP\Watcher\WatcherManager;
use SuperNative\Desktop\Forwarding\Attributes\RunsInApp;
use SuperNative\Desktop\Forwarding\Concerns\ForwardsToApp;
use SuperNative\Desktop\Forwarding\Exceptions\ForwardingException;
use SuperNative\Desktop\Tests\Support\Forwarding\TwoProcesses;

// Every call but watch() runs in the app's PHP, which holds the watches'
// callbacks, so a job, an async task, and a PHP child act on the same
// watches as a screen does, and the callbacks they give run there.

beforeEach(function () {
    $this->folder = $this->scratchFolder('a', 'b');

    Route::window('main', fn () => Route::native('/', Elsewhere::class));

    $this->coordinator = $this->bootApp();
    $this->processes = TwoProcesses::start($this, $this->app, $this->coordinator);

    Event::listen(PathsChanged::class, fn (PathsChanged $event) => WatchLog::add("app heard {$event->alias}"));
});

it('marks every public method of the facade\'s root to run in the app, but watch()', function () {
    $methods = array_map(
        fn (ReflectionMethod $method) => $method->getName(),
        array_filter((new ReflectionClass(WatcherManager::class))->getMethods(ReflectionMethod::IS_PUBLIC), fn ($method) => ! $method->isConstructor()),
    );

    expect(class_uses_recursive(Watcher::class))->toHaveKey(ForwardsToApp::class)
        ->and(array_values(array_filter($methods, fn (string $name) => ! RunsInApp::marks(WatcherManager::class, $name))))->toBe(['watch']);
});

it('watches, changes and stops a watch from a worker, through the app', function (string $worker) {
    $folder = $this->folder;
    $as = fn (TwoProcesses $processes, Closure $code) => match ($worker) {
        'a PHP child' => $processes->child($code),
        'a job' => $processes->child(fn () => asJobWorker($code)),
        'an async task' => $processes->asWorkerOf((string) Str::uuid(), $code),
    };

    $paths = $as($this->processes, function () use ($folder) {
        $watch = Watcher::watch('projects', "{$folder}/a")->changed(NotesChanges::class)->start();

        $watch->add("{$folder}/b")->remove("{$folder}/a");

        return [$watch instanceof Watch, Watcher::get('projects')->paths(), array_keys(Watcher::all())];
    });

    expect($paths)->toBe([true, ["{$folder}/b"], ['projects']])
        ->and($this->processes->forwarded)->toBeGreaterThanOrEqual(5);

    $this->coordinator->handle(FakeWatcherShell::batch('projects', [['path' => "{$folder}/b/x", 'kind' => 'created']]));

    expect(WatchLog::$lines)->toBe(['callback class heard '.PathsChanged::class.' for projects in none', 'app heard projects']);

    expect($as($this->processes, fn () => Watcher::stop('projects')))->toBeTrue()
        ->and(Watcher::all())->toBe([]);
})->with(['a PHP child', 'a job', 'an async task']);

it('runs a closure a child gave as a copy in the app', function () {
    $counter = (object) ['batches' => 0];
    $folder = $this->folder;

    $this->processes->child(function () use ($counter, $folder) {
        Watcher::watch('inbox', "{$folder}/a")->changed(function (PathsChanged $event) use ($counter) {
            $counter->batches++;

            WatchLog::add("copy ran {$counter->batches} for {$event->alias}");
        });
    });

    $this->coordinator->handle(FakeWatcherShell::batch('inbox', [['path' => "{$folder}/a/x", 'kind' => 'created']]));

    expect(WatchLog::$lines)->toBe(['copy ran 1 for inbox', 'app heard inbox'])
        ->and($counter->batches)->toBe(0);
});

it('refuses an invokable object in a child, on the line that gives it', function () {
    $folder = $this->folder;

    $thrown = $this->processes->child(fn () => thrownBy(fn () => Watcher::watch('inbox', "{$folder}/a")->changed(new CountsChanges)));
    $onHandle = $this->processes->child(function () use ($folder) {
        Watcher::watch('other', "{$folder}/b");

        return thrownBy(fn () => Watcher::get('other')->changed(new CountsChanges));
    });

    expect($thrown)->toBeInstanceOf(ForwardingException::class)
        ->and($thrown->getMessage())->toContain('Cannot forward an object of type '.CountsChanges::class)
        ->and($onHandle)->toBeInstanceOf(ForwardingException::class)
        ->and(array_keys(Watcher::all()))->toBe(['other']);
});

it('throws a refusal of the shell in the child, on the line that made the call', function () {
    $folder = $this->folder;

    $thrown = $this->processes->child(fn () => thrownBy(fn () => Watcher::watch('inbox', "{$folder}/missing")->start()));

    expect($thrown)->toBeInstanceOf(WatchFailedException::class)
        ->and($thrown->getMessage())->toContain('does not exist');
});
