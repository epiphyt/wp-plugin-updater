<?php

declare(strict_types=1);

namespace epiphyt\Plugin_Updater\Tests\Unit;

use Brain\Monkey;
use Brain\Monkey\Functions;
use epiphyt\Plugin_Updater\Versions;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(Versions::class)]
final class VersionsTest extends TestCase
{
    private const ROOT = __DIR__ . '/../..';

    private string $directory = '';

    protected function setUp(): void
    {
        parent::setUp();
        Monkey\setUp();
        Versions::reset();
    }

    protected function tearDown(): void
    {
        foreach (['/*/inc/*.php', '/*/register.php'] as $pattern) {
            array_map('unlink', $this->directory !== '' ? (array) glob($this->directory . $pattern) : []);
        }

        foreach (['/*/inc', '/*', ''] as $pattern) {
            array_map('rmdir', $this->directory !== '' ? (array) glob($this->directory . $pattern) : []);
        }

        Versions::reset();
        Monkey\tearDown();
        parent::tearDown();
    }

    public function testElectsTheNewestVersionOnceAllPluginsAreLoaded(): void
    {
        $loaded = [];
        Functions\when('did_action')->justReturn(0);

        foreach (['1.2.0', '1.10.0', '1.9.0'] as $version) {
            Versions::register($version, static function () use (&$loaded, $version): void {
                $loaded[] = $version;
            });
        }

        self::assertSame(PHP_INT_MIN, has_action('plugins_loaded', [Versions::class, 'elect']));
        self::assertSame([], $loaded);
        self::assertSame('', Versions::get_elected());

        Versions::elect();
        Versions::elect();

        self::assertSame(['1.10.0'], $loaded);
        self::assertSame('1.10.0', Versions::get_elected());
    }

    /**
     * Classes of the elected copy may already be in use, so a plugin that is
     * just being activated must not replace it.
     */
    public function testPluginBeingActivatedDoesNotReplaceTheElectedVersion(): void
    {
        $loaded = [];
        $load = static function (string $version) use (&$loaded): void {
            Versions::register($version, static function () use (&$loaded, $version): void {
                $loaded[] = $version;
            });
        };
        Functions\when('did_action')->justReturn(1);

        $load('1.2.0');
        $load('1.3.0');

        self::assertSame(['1.2.0'], $loaded);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function loadOrders(): array
    {
        return [
            'outdated copy last' => ['new,old'],
            'outdated copy first' => ['old,new'],
            'several new copies' => ['new,old,newest'],
            'several new copies, newest first' => ['newest,old,new'],
        ];
    }

    /**
     * Runs in a separate process, since the classes of this package are already
     * loaded here. ‘old’ stands for version 1.1.0, which has no register.php.
     */
    #[DataProvider('loadOrders')]
    public function testEveryClassIsLoadedFromTheNewestCopy(string $order): void
    {
        $this->directory = sys_get_temp_dir() . '/' . uniqid('epiphyt-updater-', true);
        $register = (string) file_get_contents(self::ROOT . '/register.php');

        foreach (['old' => '', 'new' => '1.2.0', 'newest' => '1.10.0'] as $name => $version) {
            mkdir($this->directory . '/' . $name . '/inc', 0o777, true);

            foreach ((array) glob(self::ROOT . '/inc/*.php') as $file) {
                copy((string) $file, $this->directory . '/' . $name . '/inc/' . basename((string) $file));
            }

            if ($version !== '') {
                file_put_contents(
                    $this->directory . '/' . $name . '/register.php',
                    preg_replace("/register\( '[^']+'/", "register( '" . $version . "'", $register)
                );
            }
        }

        $output = (string) shell_exec(implode(' ', array_map('escapeshellarg', [
            PHP_BINARY,
            __DIR__ . '/../load-copies.php',
            $this->directory,
            $order,
        ])) . ' 2>&1');
        $expected = str_contains($order, 'newest') ? 'newest' : 'new';
        $sources = json_decode($output, true);

        self::assertIsArray($sources, $output);
        self::assertCount(count((array) glob(self::ROOT . '/inc/*.php')) - 1, $sources);
        self::assertSame([$expected], array_values(array_unique($sources)), $output);
    }
}
