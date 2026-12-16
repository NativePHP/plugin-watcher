<?php

namespace NativePHP\Watcher;

use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;
use NativePHP\Watcher\Internal\BatchArrived;
use NativePHP\Watcher\Internal\DeliverBatch;
use NativePHP\Watcher\Internal\Watches;

class WatcherServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(Watches::class);
        $this->app->singleton(WatcherManager::class);
    }

    public function boot(): void
    {
        Event::listen(BatchArrived::class, [DeliverBatch::class, 'handle']);
    }
}
