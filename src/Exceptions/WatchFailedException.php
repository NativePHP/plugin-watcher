<?php

namespace NativePHP\Watcher\Exceptions;

use RuntimeException;

/**
 * A watch the shell refused: a path that does not exist, a name not
 * watched, or a stream which macOS would not create. Its message
 * says which, and the watch that the name had before runs on.
 */
class WatchFailedException extends RuntimeException
{
    //
}
