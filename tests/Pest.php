<?php

use NativePHP\Watcher\Tests\FakeTestCase;
use NativePHP\Watcher\Tests\TestCase;

// Desktop's fake runtime and helpers, which its own tests run on,
// so a test of the plugin boots the app and its screens as the
// tests of desktop's facades do, with the bridge faked too.
// The suite in phpunit.fake.xml runs as an app's tests do, with
// no runtime at all, so only BridgeFake declares the bridge.
// Pest loads this before PHPUnit reads the config it has.
if (preg_grep('/phpunit\.fake\.xml$/', $_SERVER['argv'] ?? []) === []) {
    require_once __DIR__.'/../vendor/supernative/desktop/tests/Support/runtime.php';
    require_once __DIR__.'/../vendor/supernative/desktop/tests/Support/helpers.php';
}

uses(TestCase::class)->in('Feature');
uses(FakeTestCase::class)->in('Fake');
