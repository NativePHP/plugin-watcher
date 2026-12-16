<?php

namespace NativePHP\Watcher\Exceptions;

use RuntimeException;

/**
 * The app runs without the plugin's native code: outside the app, or
 * in a build made before this plugin was registered. A call never
 * does nothing silently: it throws this, saying what to check.
 */
class WatcherNotAvailableException extends RuntimeException
{
    public static function make(string $function): self
    {
        return new self("The filesystem watcher is not in this build of the app, so [{$function}] cannot run. Register NativePHP\\Watcher\\WatcherServiceProvider in the plugins() of your NativeServiceProvider, and build the app again.");
    }
}
