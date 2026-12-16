<?php

namespace NativePHP\Watcher\Tests\Support\Screens;

use NativePHP\Watcher\Events\PathsChanged;
use NativePHP\Watcher\Facades\Watcher;
use NativePHP\Watcher\Tests\Support\WatchLog;
use SuperNative\Core\Attributes\On;
use SuperNative\Core\Edge\Element;
use SuperNative\Core\Edge\Elements\Button;
use SuperNative\Core\Edge\Elements\Column;
use SuperNative\Core\Edge\Elements\Text;
use SuperNative\Core\Edge\NativeComponent;

/** A screen that turns a watch on and off, and lists what it heard. */
class WatchesInbox extends NativeComponent
{
    public static string $folder = '';

    public bool $watching = false;

    /** @var list<string> */
    public array $files = [];

    public function toggle(): void
    {
        if (Watcher::get('inbox')) {
            Watcher::stop('inbox');
        } else {
            Watcher::watch('inbox', static::$folder);
        }

        $this->watching = Watcher::get('inbox') !== null;
    }

    public function watchWithThis(): void
    {
        Watcher::watch('screen', static::$folder)->changed(function (PathsChanged $event) {
            $this->files[] = 'closure '.$event->changes[0]['path'];
        });
    }

    public function changeWithThis(): void
    {
        Watcher::get('inbox')?->changed(function (PathsChanged $event) {
            $this->files[] = 'closure '.$event->changes[0]['path'];
        });
    }

    public function watchWithMethod(): void
    {
        Watcher::watch('screen', static::$folder)->changed([$this, 'refresh']);
    }

    public function watchWithoutThis(): void
    {
        Watcher::watch('screen', static::$folder)->changed(function (PathsChanged $event) {
            WatchLog::add('screen closure heard '.basename($event->changes[0]['path']));
        });
    }

    public function watchOnOneLine(): void
    {
        Watcher::watch('screen', static::$folder)->changed(fn (PathsChanged $event) => WatchLog::add('one line heard '.implode(',', array_map(fn ($change) => basename($change['path']), $event->changes))));
    }

    #[On(PathsChanged::class, when: ['alias' => 'inbox'])]
    public function refresh(array $changes): void
    {
        foreach ($changes as $change) {
            $this->files[] = $change['kind'].' '.basename($change['path']);
        }

        WatchLog::add('screen heard inbox in '.WatchLog::current());
    }

    public function render(): Element
    {
        return Column::make(
            Text::make($this->watching ? 'Watching' : 'Not watching'),
            Text::make(implode(', ', $this->files) ?: 'No files'),
            Button::make('Toggle')->onPress('toggle'),
            Button::make('With this')->onPress('watchWithThis'),
            Button::make('Change with this')->onPress('changeWithThis'),
            Button::make('With method')->onPress('watchWithMethod'),
            Button::make('Without this')->onPress('watchWithoutThis'),
            Button::make('On one line')->onPress('watchOnOneLine'),
        );
    }
}
