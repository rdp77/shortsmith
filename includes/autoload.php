<?php
/**
 * Autoloader sederhana: Shortsmith\Quality_Gate => includes/class-quality-gate.php
 */

spl_autoload_register(
	static function ( string $class ): void {
		$prefix = 'Shortsmith\\';
		if ( 0 !== strpos( $class, $prefix ) ) {
			return;
		}
		$name = strtolower( str_replace( '_', '-', substr( $class, strlen( $prefix ) ) ) );
		foreach ( [ 'class-', 'interface-' ] as $type ) {
			$file = SHORTSMITH_DIR . 'includes/' . $type . $name . '.php';
			if ( is_readable( $file ) ) {
				require_once $file;
				return;
			}
		}
	}
);
