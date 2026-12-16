<?php
declare(strict_types = 1);

namespace epiphyt\Plugin_Updater;

/**
 * Access to the stored license credentials.
 * 
 * On a multisite, the license belongs to the whole network. If the host plugin
 * opts in, credentials submitted on a single site are stored for the network and
 * never for the site itself.
 * 
 * @since	1.2.0
 * 
 * @author	Epiphyt
 * @license	GPL2
 * @package	epiphyt\Plugin_Updater
 */
final class License_Options {
	/**
	 * @var		\epiphyt\Plugin_Updater\Config Plugin configuration
	 */
	private Config $config;
	
	/**
	 * @var		\epiphyt\Plugin_Updater\Storage Storage handler
	 */
	private Storage $storage;
	
	/**
	 * Class constructor.
	 * 
	 * @param	\epiphyt\Plugin_Updater\Config	$config Plugin configuration
	 * @param	\epiphyt\Plugin_Updater\Storage	$storage Storage handler
	 */
	public function __construct( Config $config, Storage $storage ) {
		$this->config = $config;
		$this->storage = $storage;
	}
	
	/**
	 * Check whether the current user is allowed to manage the license.
	 * 
	 * @return	bool Whether the current user is allowed to manage the license
	 */
	public static function can_manage(): bool {
		return \current_user_can( \is_multisite() ? 'manage_network_options' : 'manage_options' );
	}
	
	/**
	 * Delete the license credentials.
	 * 
	 * @return	bool Whether the credentials have been deleted
	 */
	public function delete(): bool {
		if ( ! \is_multisite() ) {
			return $this->storage->delete_option( $this->config->get_license_option_name() );
		}
		
		if ( $this->get() === [] ) {
			return false;
		}
		
		// an existing option prevents migrating the credentials of another site
		return $this->update( [] );
	}
	
	/**
	 * Get the license credentials.
	 * 
	 * @return	array<string, mixed> License credentials
	 */
	public function get(): array {
		return $this->storage->get_option_array( $this->config->get_license_option_name() );
	}
	
	/**
	 * Move credentials stored for the current site to the network.
	 * 
	 * Credentials of the network are never overwritten, not even empty ones,
	 * since those are the result of disabling the license.
	 */
	public function migrate(): void {
		$option_name = $this->config->get_license_option_name();
		
		if ( $this->storage->has_option( $option_name ) ) {
			return;
		}
		
		$credentials = Credentials::from_option_value( \get_option( $option_name ) );
		
		if ( $credentials === null || ! $credentials->is_complete() ) {
			return;
		}
		
		$is_migrated = $this->update( [
			'license_email' => $credentials->get_email(),
			'license_key' => $credentials->get_license_key(),
		] );
		
		if ( $is_migrated ) {
			\delete_option( $option_name );
		}
	}
	
	/**
	 * Store credentials submitted on a single site for the network.
	 * 
	 * @param	mixed	$value New value
	 * @param	mixed	$old_value Old value
	 * @return	mixed Old value, so that nothing is stored for the single site
	 */
	public function redirect_to_network( mixed $value, mixed $old_value ): mixed {
		// the value is null if the form has been submitted without credentials
		if ( \is_array( $value ) && self::can_manage() ) {
			$this->update( $value );
		}
		
		return $old_value;
	}
	
	/**
	 * Register all hooks.
	 */
	public function register_hooks(): void {
		if ( ! $this->config->manages_license_options() || ! \is_multisite() ) {
			return;
		}
		
		\add_action( 'admin_init', [ $this, 'migrate' ] );
		// before a host plugin replaces a masked license key by the one of the site
		\add_filter( 'pre_update_option_' . $this->config->get_license_option_name(), [ $this, 'redirect_to_network' ], 5, 2 );
	}
	
	/**
	 * Update the license credentials.
	 * 
	 * @param	mixed[]	$options License credentials
	 * @return	bool Whether the credentials have been updated
	 */
	public function update( array $options ): bool {
		return $this->storage->update_option( $this->config->get_license_option_name(), $options );
	}
}
