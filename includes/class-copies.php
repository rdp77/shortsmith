<?php
namespace Shortsmith;

defined( 'ABSPATH' ) || exit;

/** Makes an uploaded zip replace this plugin whatever its folder name, and keeps leftover copies harmless. */
class Copies {
	public static function boot(): void {
		add_filter( 'upgrader_source_selection', [ self::class, 'use_our_folder' ], 20 );
		add_action( 'pre_uninstall_plugin', [ self::class, 'protect_data' ] );
	}

	/**
	 * WordPress offers "replace current" only when the folder in the zip has the same name as the installed one.
	 *
	 * @param string|\WP_Error $source Unpacked plugin folder.
	 * @return string|\WP_Error
	 */
	public static function use_our_folder( $source ) {
		global $wp_filesystem;
		if ( ! is_string( $source ) || ! $wp_filesystem ) {
			return $source;
		}
		$from   = untrailingslashit( $source );
		$target = dirname( $from ) . '/' . basename( SHORTSMITH_DIR );
		$main   = $from . '/shortsmith.php';
		if ( $from === $target || ! $wp_filesystem->exists( $main ) || ! preg_match( '/^\s*\*\s*Plugin Name:\s*Shortsmith\s*$/m', (string) $wp_filesystem->get_contents( $main ) ) ) {
			return $source;
		}
		return $wp_filesystem->move( $from, $target ) ? trailingslashit( $target ) : new \WP_Error( 'shortsmith_folder', 'The Shortsmith plugin folder could not be prepared to replace the installed version.' );
	}

	/** Deleting a leftover copy runs its uninstall.php, which could drop the tables this copy still uses. */
	public static function protect_data( $plugin ): void {
		$file = plugin_basename( (string) $plugin );
		if ( 'shortsmith.php' === basename( $file ) && plugin_basename( SHORTSMITH_FILE ) !== $file ) {
			add_filter( 'option_shortsmith_settings', static fn( $s ) => [ 'uninstall_delete' => 0 ] + (array) $s );
		}
	}

	/** @return string[] folders of other installed copies. */
	public static function others(): array {
		$out = [];
		foreach ( get_plugins() as $file => $data ) {
			if ( 'shortsmith.php' === basename( $file ) && 'Shortsmith' === $data['Name'] && plugin_basename( SHORTSMITH_FILE ) !== $file ) {
				$out[] = dirname( $file );
			}
		}
		return $out;
	}
}
