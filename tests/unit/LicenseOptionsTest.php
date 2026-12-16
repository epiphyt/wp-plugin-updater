<?php

declare(strict_types=1);

namespace epiphyt\Plugin_Updater\Tests\Unit;

use Brain\Monkey\Functions;
use epiphyt\Plugin_Updater\Config;
use epiphyt\Plugin_Updater\License_Options;
use epiphyt\Plugin_Updater\Storage;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

use function Brain\Monkey\setUp;
use function Brain\Monkey\tearDown;

#[CoversClass(License_Options::class)]
final class LicenseOptionsTest extends TestCase
{
    private const CREDENTIALS = [
        'license_email' => 'admin@example.com',
        'license_key' => '8916de71-cf6e-4145-bd6c-a15d1cb8e821',
    ];

    private const OPTION_NAME = 'my_plugin_license_options';

    /**
     * @var array<string, mixed> Options of the network
     */
    private array $networkOptions = [];

    /**
     * @var array<string, mixed> Options of the current site
     */
    private array $siteOptions = [];

    protected function setUp(): void
    {
        parent::setUp();
        setUp();
        $this->networkOptions = [];
        $this->siteOptions = [];

        Functions\when('get_option')->alias(
            fn (string $name, mixed $default = false): mixed => $this->siteOptions[$name] ?? $default
        );
        Functions\when('get_site_option')->alias(
            fn (string $name, mixed $default = false): mixed => $this->networkOptions[$name] ?? $default
        );
        Functions\when('update_option')->alias(function (string $name, mixed $value): bool {
            $this->siteOptions[$name] = $value;

            return true;
        });
        Functions\when('update_site_option')->alias(function (string $name, mixed $value): bool {
            $this->networkOptions[$name] = $value;

            return true;
        });
        Functions\when('delete_option')->alias(function (string $name): bool {
            $exists = isset($this->siteOptions[$name]);
            unset($this->siteOptions[$name]);

            return $exists;
        });
    }

    protected function tearDown(): void
    {
        tearDown();
        parent::tearDown();
    }

    private function makeLicenseOptions(bool $isManaged = true): License_Options
    {
        $config = new Config(
            plugin_basename: 'my-plugin/my-plugin.php',
            plugin_key: 'my_plugin',
            product_id: 'My Plugin',
            update_slug: 'my-plugin',
            license_option_name: self::OPTION_NAME,
            manages_license_options: $isManaged
        );

        return new License_Options($config, new Storage($config));
    }

    private function setMultisite(bool $isMultisite, bool $isSuperAdmin = true): void
    {
        Functions\when('is_multisite')->justReturn($isMultisite);
        Functions\when('current_user_can')->alias(
            static fn (string $capability): bool => $capability === 'manage_options' || $isSuperAdmin
        );
    }

    public function testStoresForTheSiteWithoutMultisite(): void
    {
        $this->setMultisite(false, false);

        self::assertTrue(License_Options::can_manage());
        self::assertTrue($this->makeLicenseOptions()->update(self::CREDENTIALS));
        self::assertSame(self::CREDENTIALS, $this->makeLicenseOptions()->get());
        self::assertSame([], $this->networkOptions);
        self::assertTrue($this->makeLicenseOptions()->delete());
        self::assertSame([], $this->makeLicenseOptions()->get());

        $this->makeLicenseOptions()->register_hooks();
        self::assertFalse(\has_action('admin_init'));
        self::assertFalse(\has_filter('pre_update_option_' . self::OPTION_NAME));
    }

    public function testStoresForTheNetworkOnMultisite(): void
    {
        $this->setMultisite(true);

        self::assertTrue($this->makeLicenseOptions()->update(self::CREDENTIALS));
        self::assertSame(self::CREDENTIALS, $this->makeLicenseOptions()->get());
        self::assertSame([], $this->siteOptions);

        // host plugins have to opt in
        $this->makeLicenseOptions(false)->register_hooks();
        self::assertFalse(\has_action('admin_init'));
        self::assertFalse(\has_filter('pre_update_option_' . self::OPTION_NAME));

        $licenseOptions = $this->makeLicenseOptions();
        $licenseOptions->register_hooks();
        self::assertSame(10, \has_action('admin_init', [$licenseOptions, 'migrate']));
        self::assertSame(
            5,
            \has_filter('pre_update_option_' . self::OPTION_NAME, [$licenseOptions, 'redirect_to_network'])
        );
    }

    public function testRedirectsSubmissionOfSuperAdmin(): void
    {
        $this->setMultisite(true);

        self::assertFalse($this->makeLicenseOptions()->redirect_to_network(self::CREDENTIALS, false));
        self::assertSame(self::CREDENTIALS, $this->makeLicenseOptions()->get());

        // submitting another form must not remove the credentials
        self::assertFalse($this->makeLicenseOptions()->redirect_to_network(null, false));
        self::assertSame(self::CREDENTIALS, $this->makeLicenseOptions()->get());
    }

    public function testIgnoresSubmissionOfSiteAdmin(): void
    {
        $this->setMultisite(true, false);

        self::assertFalse(License_Options::can_manage());
        self::assertFalse($this->makeLicenseOptions()->redirect_to_network(self::CREDENTIALS, false));
        self::assertSame([], $this->makeLicenseOptions()->get());
    }

    public function testMigratesCredentialsOfTheSite(): void
    {
        $this->setMultisite(true);
        $this->siteOptions[self::OPTION_NAME] = self::CREDENTIALS + ['license_request' => '1'];

        $this->makeLicenseOptions()->migrate();

        self::assertSame(self::CREDENTIALS, $this->makeLicenseOptions()->get());
        self::assertSame([], $this->siteOptions);
    }

    public function testDoesNotMigrateIncompleteCredentials(): void
    {
        $this->setMultisite(true);
        $this->siteOptions[self::OPTION_NAME] = ['license_email' => 'admin@example.com'];

        $this->makeLicenseOptions()->migrate();

        self::assertSame([], $this->networkOptions);
    }

    public function testDoesNotRestoreDeletedCredentials(): void
    {
        $this->setMultisite(true);
        $this->networkOptions[self::OPTION_NAME] = self::CREDENTIALS;
        $this->siteOptions[self::OPTION_NAME] = self::CREDENTIALS;

        self::assertTrue($this->makeLicenseOptions()->delete());
        self::assertFalse($this->makeLicenseOptions()->delete());

        $this->makeLicenseOptions()->migrate();

        self::assertSame([], $this->makeLicenseOptions()->get());
    }
}
