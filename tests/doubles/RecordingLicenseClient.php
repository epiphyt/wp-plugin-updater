<?php

declare(strict_types=1);

namespace epiphyt\Plugin_Updater\Tests\Doubles;

use epiphyt\Plugin_Updater\Credentials;
use epiphyt\Plugin_Updater\License_Client_Interface;
use WP_Error;

/**
 * A license client counting its calls, so throttling can be asserted.
 *
 * Unlike FakeLicenseClient this keeps its state per instance and lets the test
 * dictate the check response, which is what the throttling reads back.
 */
final class RecordingLicenseClient implements License_Client_Interface
{
    public int $activations = 0;

    public int $checks = 0;

    /** @var array<string, mixed> */
    public array $check_response = ['success' => true];

    /**
     * @return array<string, mixed>|WP_Error
     */
    public function activate(Credentials $credentials): array|WP_Error
    {
        ++$this->activations;

        return ['success' => true];
    }

    /**
     * @return array<string, mixed>|WP_Error
     */
    public function check(Credentials $credentials): array|WP_Error
    {
        ++$this->checks;

        return $this->check_response;
    }

    /**
     * @return array<string, mixed>|WP_Error
     */
    public function deactivate(Credentials $credentials): array|WP_Error
    {
        return ['success' => true];
    }
}
