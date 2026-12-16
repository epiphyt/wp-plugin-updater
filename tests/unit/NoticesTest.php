<?php

declare(strict_types=1);

namespace epiphyt\Plugin_Updater\Tests\Unit;

use Brain\Monkey;
use Brain\Monkey\Functions;
use epiphyt\Plugin_Updater\Config;
use epiphyt\Plugin_Updater\License;
use epiphyt\Plugin_Updater\Notices;
use epiphyt\Plugin_Updater\Storage;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(Notices::class)]
final class NoticesTest extends TestCase
{
    use MockeryPHPUnitIntegration;

    private const FAILURE = ['error' => 'Invalid license key.', 'success' => false];

    protected function setUp(): void
    {
        parent::setUp();
        Monkey\setUp();
        Functions\when('is_multisite')->justReturn(false);
        Functions\when('current_user_can')->justReturn(true);
        Functions\when('esc_html')->returnArg();
        Functions\when('wp_kses_post')->returnArg();
        Functions\when('wp_admin_notice')->alias(static function (string $message, array $args): void {
            echo $args['type'] . ': ' . $message;
        });
        $GLOBALS['pagenow'] = 'index.php';
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['pagenow']);
        Monkey\tearDown();
        parent::tearDown();
    }

    /**
     * @param array<string, mixed> $response Stored license response
     */
    private function makeNotices(int $missing_since, array $response = []): Notices
    {
        Functions\when('get_option')->alias(
            static fn (string $name, mixed $default_value = false): mixed => match ($name) {
                'epiphyt_updater_my_plugin_license_response' => $response,
                'epiphyt_updater_my_plugin_missing_credentials_since' => $missing_since,
                default => $default_value,
            }
        );

        $config = new Config(
            plugin_basename: 'my-plugin/my-plugin.php',
            plugin_key: 'my_plugin',
            product_id: 'My Plugin',
            update_slug: 'my-plugin',
            license_option_name: 'my_plugin_license_options'
        );

        return new Notices($config, new License($config, new Storage($config), $config->create_license_client()));
    }

    public function testMissingCredentialsAreReportedOnEveryScreen(): void
    {
        $this->expectOutputRegex('/^warning: .*No license credentials have been entered for My Plugin\./');

        $this->makeNotices(time() - HOUR_IN_SECONDS)->missing_credentials_notice();
    }

    public function testMissingCredentialsAreOnlyReportedToUsersUpdatingPlugins(): void
    {
        Functions\when('current_user_can')->justReturn(false);
        $this->expectOutputString('');

        $this->makeNotices(time() - HOUR_IN_SECONDS)->missing_credentials_notice();
    }

    /**
     * A stored failure survives the removal of the credentials. It must neither
     * suppress the reminder nor be shown next to it.
     */
    public function testMissingCredentialsReplaceAnOldFailure(): void
    {
        $GLOBALS['pagenow'] = 'plugins.php';
        $this->expectOutputRegex('/^warning: (?!.*failed).*$/');

        $notices = $this->makeNotices(time() - HOUR_IN_SECONDS, self::FAILURE);
        $notices->activation_failed_notice();
        $notices->missing_credentials_notice();
    }

    public function testFailureIsReportedUntilTheReminderIsDue(): void
    {
        $GLOBALS['pagenow'] = 'plugins.php';
        $this->expectOutputRegex('/^error: .*License activation of My Plugin failed:/');

        $notices = $this->makeNotices(time(), self::FAILURE);
        $notices->activation_failed_notice();
        $notices->missing_credentials_notice();
    }
}
