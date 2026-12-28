<?php

declare(strict_types=1);

namespace epiphyt\Plugin_Updater\Tests\Unit;

use Brain\Monkey;
use Brain\Monkey\Functions;
use epiphyt\Plugin_Updater\Config;
use epiphyt\Plugin_Updater\License;
use epiphyt\Plugin_Updater\Storage;
use epiphyt\Plugin_Updater\Tests\Doubles\FakeLicenseClient;
use epiphyt\Plugin_Updater\Tests\Doubles\FakeWpCli;
use epiphyt\Plugin_Updater\Update_Checker;
use epiphyt\Plugin_Updater\Update_Client_Interface;
use epiphyt\Plugin_Updater\Update_Response;
use Mockery;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use WP_Error;

#[CoversClass(Update_Checker::class)]
final class UpdateCheckerTest extends TestCase
{
    use MockeryPHPUnitIntegration;

    private const CACHED = ['version' => '1.0.0'];

    private const FRESH = ['version' => '1.1.0'];

    private const METADATA = 'epiphyt_updater_my_plugin_update_check';

    /** @var array<string, mixed> */
    private array $siteTransients = [];

    /** @var array<string, mixed> */
    private array $transients = [];

    protected function setUp(): void
    {
        parent::setUp();
        Monkey\setUp();
        Functions\when('current_user_can')->justReturn(false);
        Functions\when('is_multisite')->justReturn(false);
        Functions\when('get_transient')->alias(fn (string $name): mixed => $this->transients[$name] ?? false);
        Functions\when('set_transient')->alias(function (string $name, mixed $value): bool {
            $this->transients[$name] = $value;

            return true;
        });
        Functions\when('delete_site_transient')->alias(function (string $name): bool {
            unset($this->siteTransients[$name]);

            return true;
        });

        $this->siteTransients = ['update_plugins' => new \stdClass()];
        $this->transients = [self::METADATA => self::CACHED];
    }

    protected function tearDown(): void
    {
        Monkey\tearDown();
        parent::tearDown();
    }

    /**
     * @param   array<string, mixed>|WP_Error   $metadata
     */
    private function makeChecker(array|WP_Error $metadata, int $requests): Update_Checker
    {
        $config = new Config(
            plugin_basename: 'my-plugin/my-plugin.php',
            plugin_key: 'my_plugin',
            product_id: 'My Plugin',
            update_slug: 'my-plugin',
            license_option_name: 'my_plugin_license_options',
            license_client: FakeLicenseClient::class
        );
        $storage = new Storage($config);
        $client = Mockery::mock(Update_Client_Interface::class);
        $client->shouldReceive('get_metadata')->times($requests)->andReturn($metadata);

        return new Update_Checker(
            $config,
            $storage,
            $client,
            new Update_Response($config, new License($config, $storage, $config->create_license_client()))
        );
    }

    public function testCachedMetadataIsUsedByDefault(): void
    {
        self::assertSame(self::CACHED, $this->makeChecker(self::FRESH, 0)->get_metadata());
    }

    /**
     * WordPress stores the transient twice per check, which must not result in
     * two requests.
     */
    public function testBypassingTheCacheAppliesToASingleRequest(): void
    {
        $checker = $this->makeChecker(self::FRESH, 1);
        $checker->bypass_cache();

        self::assertSame(self::FRESH, $checker->get_metadata());
        self::assertSame(self::FRESH, $checker->get_metadata());
        self::assertArrayHasKey('update_plugins', $this->siteTransients);
    }

    public function testBypassingTheCacheIgnoresTheThrottling(): void
    {
        $this->transients = ['epiphyt_updater_my_plugin_request_time' => time()];

        $checker = $this->makeChecker(self::FRESH, 1);

        self::assertNull($checker->get_metadata());

        $checker->bypass_cache();

        self::assertSame(self::FRESH, $checker->get_metadata());
    }

    public function testCachedMetadataSurvivesAFailedRequest(): void
    {
        $checker = $this->makeChecker(new WP_Error('failed', 'Failed'), 1);
        $checker->bypass_cache();

        self::assertNull($checker->get_metadata());
        self::assertSame(self::CACHED, $checker->get_metadata());
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testCheckUpdateCommandForcesAnUpdateCheck(): void
    {
        class_alias(FakeWpCli::class, 'WP_CLI');

        $checker = $this->makeChecker(self::FRESH, 1);
        $checker->register_hooks();
        FakeWpCli::do_hook('before_invoke:plugin check-update', 'plugin check-update');

        self::assertArrayNotHasKey('update_plugins', $this->siteTransients);
        self::assertSame(self::FRESH, $checker->get_metadata());
    }

    /**
     * WP-CLI discards the update data itself, but not with --skip-update-check.
     */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testListCommandOnlyBypassesTheOwnCache(): void
    {
        class_alias(FakeWpCli::class, 'WP_CLI');

        $checker = $this->makeChecker(self::FRESH, 1);
        $checker->register_hooks();
        FakeWpCli::do_hook('before_invoke:plugin list', 'plugin list');

        self::assertArrayHasKey('update_plugins', $this->siteTransients);
        self::assertSame(self::CACHED, $this->transients[self::METADATA]);
        self::assertSame(self::FRESH, $checker->get_metadata());
    }
}
