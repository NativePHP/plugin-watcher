<?php

use Illuminate\Support\Facades\Event;
use NativePHP\Watcher\Events\PathsChanged;
use NativePHP\Watcher\Exceptions\WatcherNotAvailableException;
use NativePHP\Watcher\Exceptions\WatchFailedException;
use NativePHP\Watcher\Facades\Watcher;
use SuperNative\Desktop\Testing\BridgeFake;

// What an app's own tests do with the watcher, where no app is open:
// BridgeFake answers for the shell and a test of a listener fires
// PathsChanged itself, as no file system event reaches a test.

it('says the plugin is missing while no test has enabled the fake', function () {
    expect(fn () => Watcher::watch('inbox', '/tmp')->start())->toThrow(WatcherNotAvailableException::class);
});

it('sends a watch to the shell, which the fake records', function () {
    $bridge = BridgeFake::enable()
        ->respondTo('Watcher.All', ['watches' => []])
        ->respondTo('Watcher.Watch', []);

    Watcher::watch('inbox', '/tmp/inbox')->recursive()->ignore('*.tmp');

    $bridge->assertCalled('Watcher.Watch', fn (array $params) => $params['alias'] === 'inbox'
        && $params['paths'] === ['/tmp/inbox']
        && $params['recursive'] === true
        && $params['ignore'] === ['*.tmp']);
});

it('stops a watch through the shell, and answers what the shell says', function () {
    $bridge = BridgeFake::enable()->respondTo('Watcher.Stop', ['stopped' => true]);

    expect(Watcher::stop('inbox'))->toBeTrue();

    $bridge->assertCalled('Watcher.Stop', fn (array $params) => $params === ['alias' => 'inbox']);
});

it('throws a refusal of the shell, in the shape the shell gives it', function () {
    BridgeFake::enable()
        ->respondTo('Watcher.All', ['watches' => []])
        ->respondTo('Watcher.Watch', ['status' => 'error', 'code' => 'MISSING_PATH', 'message' => 'The path [/tmp/gone] does not exist, so it cannot be watched.', 'data' => []]);

    expect(fn () => Watcher::watch('inbox', '/tmp/gone')->start())
        ->toThrow(WatchFailedException::class, 'The path [/tmp/gone] does not exist, so it cannot be watched.');
});

it('says the plugin is missing when the shell has no such function', function () {
    BridgeFake::enable()->withoutCapability('Watcher.Stop');

    expect(fn () => Watcher::stop('inbox'))->toThrow(WatcherNotAvailableException::class);
});

it('reads the watches the shell holds', function () {
    BridgeFake::enable()->respondTo('Watcher.All', ['watches' => [
        ['alias' => 'inbox', 'paths' => ['/tmp/inbox'], 'recursive' => false, 'ignore' => [], 'carried' => null],
    ]]);

    expect(array_keys(Watcher::all()))->toBe(['inbox'])
        ->and(Watcher::get('inbox')->paths())->toBe(['/tmp/inbox'])
        ->and(Watcher::get('other'))->toBeNull();
});

it('lets a test of a listener fire the event itself', function () {
    $heard = [];
    Event::listen(PathsChanged::class, function (PathsChanged $event) use (&$heard) {
        $heard[] = $event->alias.' '.$event->changes[0]['kind'];
    });

    event(new PathsChanged('drop-folder', [['path' => '/tmp/drop/invoice.pdf', 'kind' => 'created']]));

    expect($heard)->toBe(['drop-folder created']);
});
