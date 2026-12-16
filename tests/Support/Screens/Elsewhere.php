<?php

namespace NativePHP\Watcher\Tests\Support\Screens;

use SuperNative\Core\Edge\Element;
use SuperNative\Core\Edge\Elements\Text;
use SuperNative\Core\Edge\NativeComponent;

/** A screen that listens for nothing. */
class Elsewhere extends NativeComponent
{
    public function render(): Element
    {
        return Text::make('Elsewhere');
    }
}
