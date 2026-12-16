<?php

namespace NativePHP\Watcher\Internal;

use Closure;
use Illuminate\Container\Container;
use Illuminate\Support\Facades\Log;
use SuperNative\Desktop\Internal\Callback\CallbackClass;
use SuperNative\Desktop\Internal\Forwarding\Codec;
use SuperNative\Desktop\Internal\Menu\MenuCallback;
use Throwable;

/**
 * What the shell keeps with a watch for the PHP after a hot reload: the
 * event() class and the changed() callback, as a menu item keeps its
 * own. A class name goes as it is, and a closure as its own text.
 *
 * Both are sealed with an HMAC of the app key over the watch's name, and
 * are read back only when that seal checks out, so that the PHP after
 * a reload never builds a class or closure this app did not write.
 *
 * @internal
 */
final class Carried
{
    /** What the seal is for, so a value sealed for another feature never passes here. */
    public const PURPOSE = 'nativephp.watcher-callback:';

    /**
     * The names whose carried value the log has refused, once each.
     *
     * @var array<string, true>
     */
    private static array $refused = [];

    /**
     * The event() class and the callback, sealed for the watch's name, or null when the app has no key.
     *
     * @param  array{class: string}|array{closure: string}|array{stays: string}|null  $callback  as describe() wrote it
     * @return array{event: ?string, callback: ?array<string, string>, seal: string}|null
     */
    public static function seal(string $alias, ?string $event, ?array $callback): ?array
    {
        $key = self::key();

        if ($key === null) {
            return null;
        }

        return ['event' => $event, 'callback' => $callback, 'seal' => self::mac($key, $alias, $event, $callback)];
    }

    /**
     * The event() class and the callback the shell kept for this name, or
     * null when it kept none. Any value seal() did not write, for this
     * name, is dropped with one line in the log, and is never read.
     *
     * @return array{event: ?string, callback: ?array<array-key, mixed>}|null
     */
    public static function open(string $alias, mixed $carried): ?array
    {
        if ($carried === null) {
            return null;
        }

        $key = self::key();

        $wellFormed = is_array($carried)
            && is_string($carried['seal'] ?? null)
            && array_key_exists('event', $carried) && (is_string($carried['event']) || $carried['event'] === null)
            && array_key_exists('callback', $carried) && (is_array($carried['callback']) || $carried['callback'] === null);

        if (! $wellFormed || $key === null || ! hash_equals(self::mac($key, $alias, $carried['event'], $carried['callback']), $carried['seal'])) {
            if (! isset(self::$refused[$alias])) {
                self::$refused[$alias] = true;

                rescue(fn () => Log::warning("Watcher: what the shell kept of the callback and event() of watch [{$alias}] was dropped, as this app did not write it."), report: false);
            }

            return null;
        }

        return ['event' => $carried['event'], 'callback' => $carried['callback']];
    }

    /**
     * A callback as the shell keeps it: a class name always, a closure as
     * its text while hot reload is on, and a closure that is not text,
     * as `stays`, so the PHP after the reload can tell it was lost.
     *
     * @param  object|array<array-key, mixed>|string|null  $callback
     * @return array{class: string}|array{closure: string}|array{stays: string}|null
     */
    public static function describe(string $alias, object|array|string|null $callback): ?array
    {
        if ($callback === null) {
            return null;
        }

        if (is_string($callback)) {
            return ['class' => $callback];
        }

        if (! MenuCallback::travelsAsText()) {
            return null;
        }

        try {
            $closure = MenuCallback::asClosure($callback);

            if (MenuCallback::staysWithScreen($closure) !== null) {
                return ['stays' => 'screen'];
            }

            return ['closure' => MenuCallback::asText($closure)];
        } catch (Throwable $e) {
            rescue(fn () => Log::warning("Watcher: the changed() callback of watch [{$alias}] stays in this PHP, and a hot reload loses it. {$e->getMessage()}"), report: false);

            return ['stays' => 'text'];
        }
    }

    /**
     * The callback made again from what describe() wrote, with why it was
     * lost for one that could not come back: a class that's gone, text
     * that holds no closure, or a closure left in the previous PHP.
     *
     * @param  array<array-key, mixed>|null  $described
     * @return array{callback: Closure|string|null, lost: ?string}
     */
    public static function rebuild(?array $described): array
    {
        try {
            return match (true) {
                $described === null => ['callback' => null, 'lost' => null],
                is_string($described['class'] ?? null) => self::rebuildClass($described['class']),
                is_string($described['closure'] ?? null) => ['callback' => Container::getInstance()->make(Codec::class)->closureFromText($described['closure']), 'lost' => null],
                ($described['stays'] ?? null) === 'screen' => ['callback' => null, 'lost' => 'It was written in a screen on the line of another closure, so whether it used $this could not be told, and it stayed in the PHP before the hot reload. Write it on a line of its own.'],
                default => ['callback' => null, 'lost' => 'It could not become text, so it stayed in the PHP before the hot reload.'],
            };
        } catch (Throwable $e) {
            return ['callback' => null, 'lost' => "It could not be made again: {$e->getMessage()}"];
        }
    }

    /** Forget which names the log has refused, as a new PHP starts out. */
    public static function reset(): void
    {
        self::$refused = [];
    }

    /** @return array{callback: ?string, lost: ?string} */
    private static function rebuildClass(string $class): array
    {
        $problem = CallbackClass::problem($class);

        return $problem === null
            ? ['callback' => $class, 'lost' => null]
            : ['callback' => null, 'lost' => "Its class [{$class}] {$problem}."];
    }

    /** @param  array<array-key, mixed>|null  $callback */
    private static function mac(string $key, string $alias, ?string $event, ?array $callback): string
    {
        return hash_hmac('sha256', self::PURPOSE.json_encode([$alias, $event, $callback], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES), $key);
    }

    /** The key Laravel's encrypter holds, or null for an app without one. */
    private static function key(): ?string
    {
        try {
            $key = Container::getInstance()->make('encrypter')->getKey();
        } catch (Throwable) {
            return null;
        }

        return is_string($key) && $key !== '' ? $key : null;
    }
}
