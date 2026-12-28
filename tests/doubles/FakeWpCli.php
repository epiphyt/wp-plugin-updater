<?php

declare(strict_types=1);

namespace epiphyt\Plugin_Updater\Tests\Doubles;

/**
 * Records the hooks registered with WP-CLI and runs them like it does.
 *
 * Alias it to WP_CLI in a separate process only, since the package detects
 * WP-CLI by its class.
 */
final class FakeWpCli
{
    /** @var array<string, array<int, callable>> */
    private static array $hooks = [];

    public static function add_hook(string $when, callable $callback): void
    {
        self::$hooks[$when][] = $callback;
    }

    public static function do_hook(string $when, string $command): void
    {
        foreach (self::$hooks[$when] ?? [] as $callback) {
            $callback($command);
        }
    }
}
