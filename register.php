<?php
/**
 * Registers this copy of the package, so that the newest one of all active
 * plugins is used.
 * 
 * Every plugin has to require this file itself. Composer's ‘files’ autoloading
 * is no alternative, since it loads the same file of a package only once, no
 * matter how many plugins ship it.
 * 
 * @since	1.2.0
 * 
 * @author	Epiphyt
 * @license	GPL2
 * @package	epiphyt\Plugin_Updater
 */
declare(strict_types = 1);

namespace epiphyt\Plugin_Updater;

// all copies share this class, so the first one providing it wins
if ( ! \class_exists( Versions::class, false ) ) {
	require_once __DIR__ . '/inc/class-versions.php';
}

// the version has to match the Git tag of the release
Versions::register( '1.2.0', static function(): void {
	\spl_autoload_register( static function( string $class_name ): void {
		if ( ! \str_starts_with( $class_name, __NAMESPACE__ . '\\' ) ) {
			return;
		}
		
		$name = \substr( $class_name, \strlen( __NAMESPACE__ ) + 1 );
		$name = \strtolower( \str_replace( '_', '-', $name ) );
		$files = [
			__DIR__ . '/inc/class-' . $name . '.php',
			__DIR__ . '/inc/interface-' . \preg_replace( '/-interface$/', '', $name ) . '.php',
		];
		
		foreach ( $files as $file ) {
			if ( \file_exists( $file ) ) {
				require_once $file;
				
				return;
			}
		}
	}, true, true );
} );
