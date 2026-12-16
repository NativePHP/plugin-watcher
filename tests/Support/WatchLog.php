<?php

namespace NativePHP\Watcher\Tests\Support;

use SuperNative\Desktop\Facades\Window;
use Throwable;

/** What the callbacks, listeners and screens of a test heard, in order. */
class WatchLog
{
    /** @var list<string> */
    public static array $lines = [];

    public static function add(string $line): void
    {
        static::$lines[] = $line;
    }

    /** The key of the current window, or `none`. */
    public static function current(): string
    {
        try {
            return Window::current()->key();
        } catch (Throwable) {
            return 'none';
        }
    }
}
