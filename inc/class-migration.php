<?php
declare(strict_types = 1);

namespace epiphyt\Plugin_Updater;

/**
 * One-time migration of legacy option names.
 * 
 * This migration is a convenience, not a correctness requirement: Storage reads
 * legacy option names as a fallback anyway, and the stored license response is a
 * cache that the next check rebuilds. Copying it across merely avoids a spurious
 * “activation failed” notice right after an update.
 * 
 * Consequently the migration is deliberately lazy and non-destructive. It copies
 * instead of moving, never overwrites an existing value, and never touches the
 * option holding the license credentials.
 * 
 * @author	Epiphyt
 * @license	GPL2
 * @package	epiphyt\Plugin_Updater
 */
final class Migration {
	public const SCHEMA_VERSION = 1;
	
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
	 * Copy a single option if the target does not exist yet.
	 * 
	 * @param	string	$target Target option name
	 * @param	string	$source Source option name
	 * @return	bool Whether something has been copied
	 */
	private function copy( string $target, string $source ): bool {
		if ( $this->storage->has_option( $target ) ) {
			return false;
		}
		
		$value = $this->storage->get_option( $source, null );
		
		if ( $value === null ) {
			return false;
		}
		
		return $this->storage->add_option( $target, $value );
	}
	
	/**
	 * Get the map of target option names by logical key.
	 * 
	 * The option holding update data is deliberately absent: nothing reads it
	 * any more, and on the older layout it was shared between plugins, so
	 * copying it could make one plugin act on another plugin’s data.
	 * 
	 * @return	array<string, string> Target option names by logical key
	 */
	private function get_targets(): array {
		return [
			Storage::KEY_DEACTIVATION_RESPONSE => $this->config->get_deactivation_response_option_name(),
			Storage::KEY_LICENSE_RESPONSE => $this->config->get_license_response_option_name(),
		];
	}
	
	/**
	 * Check whether the migration should run at all.
	 * 
	 * Never runs on a front-end request: this writes options, and a visitor’s
	 * page load is the wrong place for that.
	 * 
	 * @return	bool Whether the migration may run
	 */
	private function is_allowed(): bool {
		if ( \defined( 'EPIPHYT_UPDATER_SKIP_MIGRATION' ) && \constant( 'EPIPHYT_UPDATER_SKIP_MIGRATION' ) ) {
			return false;
		}
		
		if ( $this->config->get_all_legacy_option_names() === [] ) {
			return false;
		}
		
		return \is_admin() || \wp_doing_cron() || ( \defined( 'WP_CLI' ) && \constant( 'WP_CLI' ) );
	}
	
	/**
	 * Run the migration.
	 * 
	 * Safe to call repeatedly: the schema marker short-circuits it, and every
	 * write is an add that cannot overwrite newer data even without the marker.
	 * 
	 * Everything goes through Storage, so the migration writes to exactly the
	 * scope the read-through fallback reads from – on a multisite the network
	 * options, otherwise the site options.
	 * 
	 * The consequence on a multisite: legacy data the original libraries wrote
	 * to per-site options, because they branched on is_network_admin() in some
	 * places and is_multisite() in others, is neither migrated nor read back.
	 * Such a site re-checks its license once and rebuilds the response, which is
	 * a cache – the credentials themselves are owned by the host plugin and are
	 * never touched here.
	 */
	public function migrate(): void {
		if ( ! $this->is_allowed() ) {
			return;
		}
		
		$schema_option = $this->config->get_schema_option_name();
		$schema_version = $this->storage->get_option( $schema_option, null );
		
		if ( \is_numeric( $schema_version ) && (int) $schema_version >= self::SCHEMA_VERSION ) {
			return;
		}
		
		$migrated = [];
		
		foreach ( $this->get_targets() as $key => $target ) {
			foreach ( $this->config->get_legacy_option_names( $key ) as $source ) {
				if ( $this->copy( $target, $source ) ) {
					$migrated[ $target ] = $source;
					
					break;
				}
			}
		}
		
		$this->storage->update_option( $schema_option, self::SCHEMA_VERSION );
		$this->storage->update_option( $schema_option . '_migration', $this->get_breadcrumb( $migrated ) );
	}
	
	/**
	 * Build the breadcrumb recording what has been migrated.
	 * 
	 * @param	array<string, string>	$migrated Source option name by target option name
	 * @return	array<string, mixed> Breadcrumb
	 */
	private function get_breadcrumb( array $migrated ): array {
		return [
			'migrated' => $migrated,
			'network' => \is_multisite(),
			'time' => \time(),
			'version' => self::SCHEMA_VERSION,
		];
	}
	
	/**
	 * Register all hooks.
	 */
	public function register_hooks(): void {
		\add_action( 'admin_init', [ $this, 'migrate' ], 0 );
		
		if ( \wp_doing_cron() || ( \defined( 'WP_CLI' ) && \constant( 'WP_CLI' ) ) ) {
			$this->migrate();
		}
	}
}
