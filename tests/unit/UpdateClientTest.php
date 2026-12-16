<?php

declare(strict_types=1);

namespace epiphyt\Plugin_Updater\Tests\Unit;

use Brain\Monkey;
use Brain\Monkey\Functions;
use epiphyt\Plugin_Updater\Config;
use epiphyt\Plugin_Updater\License;
use epiphyt\Plugin_Updater\Storage;
use epiphyt\Plugin_Updater\Update_Client;
use epiphyt\Plugin_Updater\Update_Response;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(Update_Client::class)]
#[CoversClass(Update_Response::class)]
final class UpdateClientTest extends TestCase
{
    use MockeryPHPUnitIntegration;

    private const DOWNLOAD_URL = 'https://update.example.com/?action=download&slug=my-plugin';

    /** @var array<string, string> */
    private array $sent = [];

    protected function setUp(): void
    {
        parent::setUp();
        Monkey\setUp();
        Functions\when('is_multisite')->justReturn(false);
        Functions\when('home_url')->justReturn('https://example.com');
        Functions\when('trailingslashit')->alias(
            static fn (string $value): string => rtrim($value, '/\\') . '/'
        );
        Functions\when('get_locale')->justReturn('en_US');
        Functions\when('get_plugin_data')->justReturn(['Version' => '1.0.0']);
        Functions\when('get_site_transient')->justReturn(false);
        Functions\when('is_wp_error')->justReturn(false);
        Functions\when('wp_parse_url')->alias('parse_url');
        Functions\when('wp_parse_str')->justReturn(null);
        Functions\when('add_query_arg')->alias(
            static fn (array $args, string $url): string => $url . '&' . urldecode(http_build_query($args))
        );
        Functions\when('wp_remote_retrieve_response_code')->justReturn(200);
        Functions\when('wp_remote_retrieve_body')->justReturn((string) json_encode([
            'download_url' => self::DOWNLOAD_URL,
            'version' => '1.1.0',
        ]));
        Functions\when('wp_remote_post')->alias(function (string $url, array $args): array {
            $this->sent = $args['body'];

            return [];
        });
    }

    protected function tearDown(): void
    {
        Monkey\tearDown();
        parent::tearDown();
    }

    /**
     * @return array{0: array<string, mixed>, 1: \stdClass} Metadata and the resulting update object
     */
    private function getUpdate(mixed $credentials): array
    {
        Functions\when('get_option')->alias(
            static fn (string $name, mixed $default_value = false): mixed
                => $name === 'my_plugin_license_options' ? $credentials : $default_value
        );

        $config = new Config(
            plugin_basename: 'my-plugin/my-plugin.php',
            plugin_key: 'my_plugin',
            product_id: 'My Plugin',
            update_slug: 'my-plugin',
            license_option_name: 'my_plugin_license_options'
        );
        $license = new License($config, new Storage($config), $config->create_license_client());
        $metadata = (new Update_Client($config, $license))->get_metadata();

        self::assertIsArray($metadata);

        return [$metadata, (new Update_Response($config, $license))->to_update($metadata)];
    }

    /**
     * The update has to be visible, but the server refuses the download, so the
     * user must not be sent there. Automatic updates stay enabled on purpose:
     * their failure is what makes WordPress inform the site admin by email.
     */
    #[DataProvider('provideMissingCredentials')]
    public function testUpdateIsOfferedWithoutDownloadIfCredentialsAreMissing(mixed $credentials): void
    {
        [$metadata, $update] = $this->getUpdate($credentials);

        self::assertArrayNotHasKey('email', $this->sent);
        self::assertArrayNotHasKey('license_key', $this->sent);
        self::assertSame('1.1.0', $metadata['version']);
        self::assertArrayNotHasKey('download_url', $metadata);
        self::assertSame('1.1.0', $update->new_version);
        self::assertSame('', $update->package);
        self::assertObjectNotHasProperty('disable_autoupdate', $update);
    }

    /**
     * @return array<string, array{0: mixed}>
     */
    public static function provideMissingCredentials(): array
    {
        return [
            'nothing stored' => [false],
            'email only' => [['license_email' => 'licensee@example.com', 'license_key' => '']],
        ];
    }

    public function testDownloadIsOfferedWithCredentials(): void
    {
        [, $update] = $this->getUpdate(['license_email' => 'licensee@example.com', 'license_key' => 'KEY']);

        self::assertSame('licensee@example.com', $this->sent['email']);
        self::assertSame('KEY', $this->sent['license_key']);
        self::assertStringStartsWith(self::DOWNLOAD_URL, $update->package);
        self::assertStringContainsString('license_key=KEY', $update->package);
    }
}
