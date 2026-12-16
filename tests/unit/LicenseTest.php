<?php

declare(strict_types=1);

namespace epiphyt\Plugin_Updater\Tests\Unit;

use Brain\Monkey;
use Brain\Monkey\Functions;
use epiphyt\Plugin_Updater\Config;
use epiphyt\Plugin_Updater\License;
use epiphyt\Plugin_Updater\Storage;
use epiphyt\Plugin_Updater\License_Client_Interface;
use epiphyt\Plugin_Updater\Tests\Doubles\FakeLicenseClient;
use epiphyt\Plugin_Updater\Tests\Doubles\RecordingLicenseClient;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(License::class)]
final class LicenseTest extends TestCase
{
    use MockeryPHPUnitIntegration;

    private const SINCE_OPTION = 'epiphyt_updater_my_plugin_missing_credentials_since';

    protected function setUp(): void
    {
        parent::setUp();
        Monkey\setUp();
        FakeLicenseClient::$calls = [];
    }

    protected function tearDown(): void
    {
        Monkey\tearDown();
        parent::tearDown();
    }

    private function makeLicense(): License
    {
        $config = new Config(
            plugin_basename: 'my-plugin/my-plugin.php',
            plugin_key: 'my_plugin',
            product_id: 'My Plugin',
            update_slug: 'my-plugin',
            license_option_name: 'my_plugin_license_options',
            license_client: FakeLicenseClient::class
        );

        return new License($config, new Storage($config), $config->create_license_client());
    }

    private function makeLicenseWith(RecordingLicenseClient $client, bool $managesLicenseOptions = false): License
    {
        $config = new Config(
            plugin_basename: 'my-plugin/my-plugin.php',
            plugin_key: 'my_plugin',
            product_id: 'My Plugin',
            update_slug: 'my-plugin',
            license_option_name: 'my_plugin_license_options',
            license_client: static fn (): License_Client_Interface => $client,
            manages_license_options: $managesLicenseOptions
        );

        return new License($config, new Storage($config), $config->create_license_client());
    }

    /**
     * Stub the WordPress side of a license check for a site that has
     * credentials and the given response already stored.
     *
     * @param array<string, mixed>|null $stored_response
     * @param array<string, mixed>      $written Captured option writes, by name
     */
    private function stubSiteWith(?array $stored_response, array &$written = []): void
    {
        Functions\when('is_multisite')->justReturn(false);
        Functions\when('wp_doing_cron')->justReturn(false);
        Functions\when('home_url')->justReturn('https://example.com');
        Functions\when('trailingslashit')->alias(
            static fn (string $value): string => rtrim($value, '/\\') . '/'
        );
        Functions\when('get_option')->alias(
            static fn (string $name, mixed $default_value = false): mixed => match ($name) {
                'my_plugin_license_options' => [
                    'license_email' => 'licensee@example.com',
                    'license_key' => 'VALID-LICENSE-KEY',
                ],
                'epiphyt_updater_my_plugin_license_response' => $stored_response ?? $default_value,
                default => $default_value,
            }
        );
        Functions\when('update_option')->alias(
            static function (string $name, mixed $value) use (&$written): bool {
                $written[$name] = $value;

                return true;
            }
        );
    }

    /**
     * The throttling reads a timestamp that no license server is required to
     * send – the WooCommerce Software Add-on does not. Taking it from the
     * payload left every successful response unstamped, so the success branch
     * of the throttling could never be reached and a host calling
     * check_license() hit the license server on every request.
     */
    public function testSuccessfulCheckStampsATimestamp(): void
    {
        $written = [];

        $this->stubSiteWith(null, $written);

        $client = new RecordingLicenseClient();
        $client->check_response = [
            'success' => true,
            'activations' => [['instance' => 'https://example.com/']],
        ];

        $this->makeLicenseWith($client)->check();

        $stored = $written['epiphyt_updater_my_plugin_license_response'] ?? null;

        self::assertIsArray($stored);
        self::assertIsInt($stored['timestamp'] ?? null);
    }

    /**
     * And with a timestamp present, a recent success skips the request.
     */
    public function testRecentSuccessIsThrottled(): void
    {
        $this->stubSiteWith([
            'activations' => [['instance' => 'https://example.com/']],
            'success' => true,
            'timestamp' => time(),
        ]);

        $client = new RecordingLicenseClient();

        $this->makeLicenseWith($client)->check();

        self::assertSame(0, $client->checks);
    }

    /**
     * A failure was only throttled under cron, so a site with a broken license
     * contacted the license server on every admin page load. Entering new
     * credentials still retries immediately, because the option hooks force
     * the check past the throttling.
     */
    public function testRecentFailureIsThrottledOutsideCron(): void
    {
        $this->stubSiteWith([
            'error' => 'Invalid license key.',
            'success' => false,
            'timestamp' => time(),
        ]);

        $client = new RecordingLicenseClient();

        $this->makeLicenseWith($client)->check();

        self::assertSame(0, $client->checks);
    }

    public function testForcedCheckIgnoresTheThrottling(): void
    {
        $this->stubSiteWith([
            'error' => 'Invalid license key.',
            'success' => false,
            'timestamp' => time(),
        ]);

        $client = new RecordingLicenseClient();
        $client->check_response = [
            'success' => true,
            'activations' => [['instance' => 'https://example.com/']],
        ];

        $this->makeLicenseWith($client)->check(true);

        self::assertSame(1, $client->checks);
    }

    /**
     * A fresh installation has no credentials yet. Writing a failure response
     * here made every newly installed plugin report a failed license activation
     * on the very next request, before anything could have been entered.
     */
    public function testCheckWithoutCredentialsStoresNothing(): void
    {
        Functions\when('is_multisite')->justReturn(false);
        Functions\when('get_option')->justReturn(false);
        Functions\expect('update_option')->never();
        Functions\expect('delete_option')->never();

        $this->makeLicense()->check();

        self::assertSame([], array_slice(FakeLicenseClient::$calls, 1));
    }

    /**
     * Stub a site without credentials, backed by an in-memory option store.
     *
     * @param array<string, mixed> $options Stored options, by name
     */
    private function stubOptions(array &$options): void
    {
        Functions\when('is_multisite')->justReturn(false);
        Functions\when('get_option')->alias(
            static function (string $name, mixed $default_value = false) use (&$options): mixed {
                return $options[$name] ?? $default_value;
            }
        );
        Functions\when('add_option')->alias(
            static function (string $name, mixed $value) use (&$options): bool {
                $options[$name] ??= $value;

                return true;
            }
        );
        Functions\when('delete_option')->alias(
            static function (string $name) use (&$options): bool {
                unset($options[$name]);

                return true;
            }
        );
    }

    /**
     * Someone who just installed the plugin is about to enter the credentials,
     * so the first request only starts the clock.
     */
    public function testCredentialsReminderIsNotDueRightAway(): void
    {
        $options = [];
        $this->stubOptions($options);
        $license = $this->makeLicense();

        self::assertFalse($license->is_credentials_reminder_due());

        $license->track_missing_credentials();

        self::assertIsInt($options[self::SINCE_OPTION] ?? null);
        self::assertFalse($license->is_credentials_reminder_due());
    }

    /**
     * Tracking again must not restart the clock, or the reminder never shows.
     * The database returns the timestamp as a string.
     */
    public function testCredentialsReminderIsDueAfterAnHour(): void
    {
        $since = (string) (time() - HOUR_IN_SECONDS);
        $options = [self::SINCE_OPTION => $since];
        $this->stubOptions($options);
        $license = $this->makeLicense();

        $license->track_missing_credentials();

        self::assertSame($since, $options[self::SINCE_OPTION]);
        self::assertTrue($license->is_credentials_reminder_due());
    }

    public function testIncompleteCredentialsCountAsMissing(): void
    {
        $options = [
            self::SINCE_OPTION => time() - HOUR_IN_SECONDS,
            'my_plugin_license_options' => ['license_email' => 'licensee@example.com', 'license_key' => ''],
        ];
        $this->stubOptions($options);

        self::assertTrue($this->makeLicense()->is_credentials_reminder_due());
    }

    public function testEnteringCredentialsResetsTheReminder(): void
    {
        $options = [
            self::SINCE_OPTION => time() - HOUR_IN_SECONDS,
            'my_plugin_license_options' => ['license_email' => 'licensee@example.com', 'license_key' => 'KEY'],
        ];
        $this->stubOptions($options);
        $license = $this->makeLicense();

        self::assertFalse($license->is_credentials_reminder_due());

        $license->track_missing_credentials();

        self::assertArrayNotHasKey(self::SINCE_OPTION, $options);
    }

    /**
     * An absent response means nothing has been attempted yet, which is not a
     * failure. The original implementation agreed here – but its callers then
     * treated “not failed” as “activated”, which reported a fresh install as
     * licensed.
     */
    public function testResponseFailedIsFalseForEmptyResponse(): void
    {
        self::assertFalse(License::response_failed([]));
    }

    public function testResponseFailedIsTrueWithoutSuccess(): void
    {
        self::assertTrue(License::response_failed(['error' => 'nope']));
    }

    /**
     * An empty string was written by the previous implementation after a
     * successful activation, and casting it to an array yields [''], which must
     * count as a failure rather than as a valid response.
     */
    public function testResponseFailedIsTrueForCastEmptyString(): void
    {
        self::assertTrue(License::response_failed((array) ''));
    }

    public function testResponseFailedIsFalseOnSuccess(): void
    {
        self::assertFalse(License::response_failed(['success' => true]));
    }

    /**
     * The original truncated by string length, so a licence covering major
     * version 2 compared '1' against '2' for an update to 10.1 and reported it
     * as covered. Truncation must happen per segment.
     */
    #[DataProvider('provideVersions')]
    public function testTruncateVersion(string $version, string $reference, string $expected): void
    {
        self::assertSame($expected, License::truncate_version($version, $reference));
    }

    public static function provideVersions(): array
    {
        return [
            'same precision' => ['1.6.2', '1.5', '1.6'],
            'single segment reference' => ['10.1', '2', '10'],
            'three segments' => ['3.2.1', '1.0.0', '3.2.1'],
            'shorter candidate' => ['9', '1.2.3', '9'],
            'equal' => ['2.0', '2.0', '2.0'],
        ];
    }

    /**
     * The concrete defect the segment-wise comparison fixes.
     */
    public function testVersionTenIsNewerThanTwo(): void
    {
        $truncated = License::truncate_version('10.1', '2');

        self::assertSame(1, version_compare($truncated, '2'));
    }

    /**
     * By default, only the network admin may disable the license of a network.
     * If this package manages the credentials, the capability is what counts.
     */
    public function testWhoMayDeactivateTheLicenseOnMultisite(): void
    {
        $isNetworkAdmin = false;
        $isSuperAdmin = true;
        Functions\when('is_multisite')->justReturn(true);
        Functions\when('network_site_url')->justReturn('https://example.com/');
        Functions\when('trailingslashit')->returnArg();
        Functions\when('is_network_admin')->alias(static function () use (&$isNetworkAdmin): bool {
            return $isNetworkAdmin;
        });
        Functions\when('current_user_can')->alias(
            static function (string $capability) use (&$isSuperAdmin): bool {
                return $capability === 'manage_options' || $isSuperAdmin;
            }
        );
        Functions\when('get_site_option')->alias(
            static fn (string $name): array => $name === 'my_plugin_license_options'
                ? ['license_email' => 'licensee@example.com', 'license_key' => 'VALID-LICENSE-KEY']
                : ['success' => true, 'activations' => [['instance' => 'https://example.com/']]]
        );

        $default = $this->makeLicenseWith(new RecordingLicenseClient());
        $managed = $this->makeLicenseWith(new RecordingLicenseClient(), true);

        self::assertFalse($default->can_deactivate());
        self::assertTrue($managed->can_deactivate());

        $isNetworkAdmin = true;
        $isSuperAdmin = false;

        self::assertTrue($default->can_deactivate());
        self::assertFalse($managed->can_deactivate());
    }
}
