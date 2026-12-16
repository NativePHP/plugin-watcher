<?php

namespace NativePHP\Watcher\Tests;

use NativePHP\Watcher\WatcherServiceProvider;
use Orchestra\Testbench\TestCase as Orchestra;
use SuperNative\Desktop\Testing\BridgeFake;

/**
 * A plain Laravel app with the plugin, as an app's own tests run, with
 * no desktop runtime declared, so BridgeFake fills in for the shell
 * the way it does in the tests of any app that uses this plugin.
 */
class FakeTestCase extends Orchestra
{
    protected function getPackageProviders($app): array
    {
        return [WatcherServiceProvider::class];
    }

    protected function tearDown(): void
    {
        BridgeFake::disable();

        parent::tearDown();
    }
}
