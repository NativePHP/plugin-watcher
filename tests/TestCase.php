<?php

namespace NativePHP\Watcher\Tests;

use Illuminate\Filesystem\Filesystem;
use NativePHP\Watcher\Internal\Carried;
use NativePHP\Watcher\Tests\Support\FakeWatcherShell;
use NativePHP\Watcher\Tests\Support\WatchLog;
use NativePHP\Watcher\WatcherServiceProvider;
use SuperNative\Desktop\Tests\TestCase as DesktopTestCase;

/**
 * Desktop's own test case, with this plugin registered, so a test boots
 * the app as desktop's tests do, and the shell's half of the watcher
 * is the fake one, and keeps its watches as the native code does.
 */
abstract class TestCase extends DesktopTestCase
{
    protected function getPackageProviders($app): array
    {
        return [...parent::getPackageProviders($app), WatcherServiceProvider::class];
    }

    /** An app key, as every app has one, which what a reload keeps is sealed with. */
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
    }

    protected function setUp(): void
    {
        parent::setUp();

        FakeWatcherShell::install();
        Carried::reset();
        WatchLog::$lines = [];
    }

    /**
     * A folder of the test's own in the temp folder, with the folders it
     * names made inside it. It is taken away, with all it holds, once
     * the test is over, so no test sees the files of another test.
     */
    protected function scratchFolder(string ...$folders): string
    {
        $base = sys_get_temp_dir().'/watcher-tests-'.uniqid();
        mkdir($base);

        foreach ($folders as $folder) {
            mkdir("{$base}/{$folder}");
        }

        $this->beforeApplicationDestroyed(fn () => (new Filesystem)->deleteDirectory($base));

        return $base;
    }
}
