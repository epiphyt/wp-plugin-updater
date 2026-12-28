<?php
declare(strict_types = 1);

namespace epiphyt\Plugin_Updater;

/**
 * Update checker.
 * 
 * @author	Epiphyt
 * @license	GPL2
 * @package	epiphyt\Plugin_Updater
 */
final class Update_Checker {
	private const METADATA_CACHE_LIFETIME = 3600;
	
	private const REQUEST_THROTTLE = 10;
	
	/**
	 * @var		\epiphyt\Plugin_Updater\Update_Client_Interface Update server client
	 */
	private Update_Client_Interface $client;
	
	/**
	 * @var		\epiphyt\Plugin_Updater\Config Plugin configuration
	 */
	private Config $config;
	
	/**
	 * @var		bool Whether the next lookup bypasses the cache and the throttling
	 */
	private bool $is_cache_bypassed = false;
	
	/**
	 * @var		\epiphyt\Plugin_Updater\Update_Response Update response mapper
	 */
	private Update_Response $response;
	
	/**
	 * @var		\epiphyt\Plugin_Updater\Storage Storage handler
	 */
	private Storage $storage;
	
	/**
	 * Class constructor.
	 * 
	 * @param	\epiphyt\Plugin_Updater\Config			$config Plugin configuration
	 * @param	\epiphyt\Plugin_Updater\Storage			$storage Storage handler
	 * @param	\epiphyt\Plugin_Updater\Update_Client_Interface	$client Update server client
	 * @param	\epiphyt\Plugin_Updater\Update_Response	$response Update response mapper
	 */
	public function __construct( Config $config, Storage $storage, Update_Client_Interface $client, Update_Response $response ) {
		$this->client = $client;
		$this->config = $config;
		$this->response = $response;
		$this->storage = $storage;
	}
	
	/**
	 * Request the metadata from the update server on the next lookup.
	 * 
	 * The cached metadata is kept, so it is still available if the request fails
	 * or if there is no lookup at all.
	 */
	public function bypass_cache(): void {
		$this->is_cache_bypassed = true;
	}
	
	/**
	 * Add update data of this plugin to the update transient.
	 * 
	 * @param	mixed	$data Current update data
	 * @return	mixed Updated update data
	 */
	public function check_updates( mixed $data ): mixed {
		// compatibility with plugins filtering this value with something else
		if ( ! $data instanceof \stdClass ) {
			return $data;
		}
		
		$metadata = $this->get_metadata();
		
		if ( $metadata === null ) {
			return $data;
		}
		
		$update = $this->response->to_update( $metadata );
		$basename = $this->config->get_plugin_basename();
		
		if ( ! isset( $data->no_update ) || ! \is_array( $data->no_update ) ) {
			$data->no_update = [];
		}
		
		if ( ! isset( $data->response ) || ! \is_array( $data->response ) ) {
			$data->response = [];
		}
		
		if ( $this->has_update( $update->new_version ) ) {
			$data->response[ $basename ] = $update;
			
			unset( $data->no_update[ $basename ] );
		}
		else {
			$data->no_update[ $basename ] = $update;
			
			unset( $data->response[ $basename ] );
		}
		
		return $data;
	}
	
	/**
	 * Let the next update check of WordPress request everything anew.
	 * 
	 * WordPress skips the check if the last one was less than 12 hours ago, in
	 * which case this package would not be asked for updates at all.
	 */
	public function force_check(): void {
		$this->bypass_cache();
		\delete_site_transient( 'update_plugins' );
	}
	
	/**
	 * Get the metadata of this plugin, cached.
	 * 
	 * @return	array<string, mixed>|null Metadata, or null if unavailable
	 */
	public function get_metadata(): ?array {
		if ( ! $this->is_cache_bypassed && ! $this->is_force_check() ) {
			$cached = $this->storage->get_transient( $this->config->get_update_transient_name() );
			
			if ( \is_array( $cached ) ) {
				/** @var array<string, mixed> $cached */
				return $cached;
			}
			
			if ( $this->storage->get_transient( $this->config->get_request_time_transient_name() ) ) {
				return null;
			}
		}
		
		// WordPress stores the transient twice per check, one request is enough
		$this->is_cache_bypassed = false;
		$this->storage->set_transient(
			$this->config->get_request_time_transient_name(),
			\time(),
			self::REQUEST_THROTTLE
		);
		$metadata = $this->client->get_metadata();
		
		if ( $metadata instanceof \WP_Error ) {
			return null;
		}
		
		$this->storage->set_transient(
			$this->config->get_update_transient_name(),
			$metadata,
			self::METADATA_CACHE_LIFETIME
		);
		
		return $metadata;
	}
	
	/**
	 * Provide plugin information for the plugin details screen.
	 * 
	 * @param	mixed	$data Current plugin information
	 * @param	string	$action Requested action
	 * @param	mixed	$args Request arguments
	 * @return	mixed Plugin information
	 */
	public function get_info( mixed $data, string $action, mixed $args ): mixed {
		if ( $action !== 'plugin_information' ) {
			return $data;
		}
		
		if ( ! \is_object( $args ) || ! \is_string( $args->slug ?? null ) ) {
			return $data;
		}
		
		if ( $args->slug !== $this->config->get_plugin_slug() ) {
			return $data;
		}
		
		$metadata = $this->get_metadata();
		
		if ( $metadata === null ) {
			return $data;
		}
		
		return $this->response->to_information( $metadata );
	}
	
	/**
	 * Check whether the offered version is newer than the installed one.
	 * 
	 * @param	string	$new_version Offered version
	 * @return	bool Whether an update is available
	 */
	public function has_update( string $new_version ): bool {
		$installed_version = $this->config->get_installed_version();
		
		if ( $new_version === '' || $installed_version === '' ) {
			return false;
		}
		
		return \version_compare( $installed_version, $new_version, '<' );
	}
	
	/**
	 * Check whether the user explicitly requested a fresh check.
	 * 
	 * Evaluated before any throttling, so the button in the admin always works.
	 * Restricted to users who may actually update plugins, since bypassing the
	 * throttling means an uncached request to the update server.
	 * 
	 * @return	bool Whether a fresh check was requested
	 */
	private function is_force_check(): bool {
		if ( ! \current_user_can( 'update_plugins' ) ) {
			return false;
		}
		
		return ! empty( $_GET['force-check'] ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
	}
	
	/**
	 * Remove the cached metadata.
	 */
	public function invalidate_cache(): void {
		$this->storage->delete_transient( $this->config->get_update_transient_name() );
	}
	
	/**
	 * Discard everything known about updates after the credentials have changed.
	 * 
	 * Whether an update can be downloaded depends on the credentials, and that is
	 * part of the cached data. Without this, an update offered before entering
	 * the license would remain unavailable for hours. WordPress checks for
	 * updates again on the next admin request.
	 */
	public function refresh(): void {
		$this->invalidate_cache();
		$this->storage->delete_transient( $this->config->get_request_time_transient_name() );
		\delete_site_transient( 'update_plugins' );
	}
	
	/**
	 * Register the hooks for WP-CLI commands looking for updates.
	 * 
	 * ‘plugin list’ discards the update data of WordPress itself, unless it is
	 * told to skip the update check.
	 */
	private function register_cli_hooks(): void {
		if ( ! \class_exists( 'WP_CLI', false ) ) {
			return;
		}
		
		\WP_CLI::add_hook( 'before_invoke:plugin check-update', [ $this, 'force_check' ] );
		\WP_CLI::add_hook( 'before_invoke:plugin list', [ $this, 'bypass_cache' ] );
	}
	
	/**
	 * Register all hooks.
	 */
	public function register_hooks(): void {
		$option_name = $this->config->get_license_option_name();
		
		// after the license check, which runs on the same hooks
		foreach ( [ 'add', 'delete', 'update' ] as $action ) {
			\add_action( $action . '_option_' . $option_name, [ $this, 'refresh' ], 20, 0 );
			\add_action( $action . '_site_option_' . $option_name, [ $this, 'refresh' ], 20, 0 );
		}
		
		\add_filter( 'plugins_api', [ $this, 'get_info' ], 10, 3 );
		\add_filter( 'pre_set_site_transient_update_plugins', [ $this, 'check_updates' ] );
		
		$this->register_cli_hooks();
	}
}
