<?php

/**
 * Loads several copies of this package like plugins would do, and prints which
 * copy every class has been loaded from.
 *
 * Usage: php tests/load-copies.php <directory> <name,name,…>
 */

declare(strict_types=1);

/** @var array<int, callable> $callbacks */
$callbacks = [];

function did_action(string $hook): int
{
    return 0;
}

// has to accept the same arguments as in WordPress, since IDEs use this declaration
function add_action(string $hook, callable $callback, int $priority = 10, int $accepted_args = 1): void
{
    global $callbacks;

    $callbacks[] = $callback;
}

[, $directory, $order] = $argv;
$classes = [];

foreach (glob($directory . '/old/inc/*.php') ?: [] as $file) {
    preg_match('/^(?:final )?(?:class|interface) (\w+)/m', (string) file_get_contents($file), $matches);
    $classes['epiphyt\\Plugin_Updater\\' . $matches[1]] = basename($file);
}

foreach (explode(',', $order) as $name) {
    // Composer puts every class map in front of the previous ones
    spl_autoload_register(static function (string $class) use ($classes, $directory, $name): void {
        if (isset($classes[$class])) {
            require_once $directory . '/' . $name . '/inc/' . $classes[$class];
        }
    }, true, true);

    if (file_exists($directory . '/' . $name . '/register.php')) {
        require_once $directory . '/' . $name . '/register.php';
    }
}

foreach ($callbacks as $callback) {
    $callback();
}

$sources = [];

foreach (array_keys($classes) as $class) {
    // used from the first copy on purpose
    if ($class === 'epiphyt\\Plugin_Updater\\Versions') {
        continue;
    }

    $sources[$class] = basename(dirname((string) (new ReflectionClass($class))->getFileName(), 2));
}

echo json_encode($sources);
