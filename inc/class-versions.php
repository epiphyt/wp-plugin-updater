<?php
declare(strict_types = 1);

namespace epiphyt\Plugin_Updater;

/**
 * Elects the newest copy of this package.
 * 
 * Every plugin ships its own copy, but PHP can only load a class once. Without
 * an election, the autoloader registered last decides, and classes missing in
 * that copy are taken from another one.
 * 
 * This class itself is used from whichever copy is loaded first, even if that is
 * an outdated one. Its public methods must therefore never change.
 * 
 * @since	1.2.0
 * 
 * @author	Epiphyt
 * @license	GPL2
 * @package	epiphyt\Plugin_Updater
 */
final class Versions {
	/**
	 * @var		string Version of the elected copy, or an empty string before the election
	 */
	private static string $elected_version = '';
	
	/**
	 * @var		array<string, callable(): void> Callbacks registering the autoloader of a copy, by version
	 */
	private static array $loaders = [];
	
	/**
	 * Elect the newest copy and register its autoloader.
	 */
	public static function elect(): void {
		if ( self::$elected_version !== '' || self::$loaders === [] ) {
			return;
		}
		
		\uksort( self::$loaders, static fn( string $a, string $b ): int => \version_compare( $a, $b ) );
		
		self::$elected_version = (string) \array_key_last( self::$loaders );
		
		( self::$loaders[ self::$elected_version ] )();
	}
	
	/**
	 * Get the version of the elected copy.
	 * 
	 * @return	string Version, or an empty string before the election
	 */
	public static function get_elected(): string {
		return self::$elected_version;
	}
	
	/**
	 * Register a copy.
	 * 
	 * @param	string				$version Version of the copy
	 * @param	callable(): void	$loader Callback registering the autoloader of the copy
	 */
	public static function register( string $version, callable $loader ): void {
		self::$loaders[ $version ] ??= $loader;
		
		// a plugin that is just being activated is loaded later than all others
		if ( \did_action( 'plugins_loaded' ) > 0 ) {
			self::elect();
			
			return;
		}
		
		// all plugins have registered their own autoloaders by then, so the one
		// of the elected copy can be put in front of them
		\add_action( 'plugins_loaded', [ self::class, 'elect' ], \PHP_INT_MIN );
	}
	
	/**
	 * Remove all registered copies.
	 * 
	 * @internal	For tests only.
	 */
	public static function reset(): void {
		self::$elected_version = '';
		self::$loaders = [];
	}
}
