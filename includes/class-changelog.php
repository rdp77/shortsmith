<?php
namespace Shortsmith;

/** Mengubah CHANGELOG.md menjadi HTML sederhana untuk halaman admin. Fungsi murni (tanpa WordPress). */
class Changelog {
	public static function to_html( string $md ): string {
		$out     = '';
		$in_list = false;

		foreach ( preg_split( '/\r?\n/', $md ) ?: [] as $line ) {
			if ( preg_match( '/^(#{1,3})\s+(.*)$/', $line, $m ) ) {
				$out    .= $in_list ? '</ul>' : '';
				$in_list = false;
				$level   = strlen( $m[1] ) + 1; // # -> h2, ## -> h3, ### -> h4.
				$out    .= "<h{$level}>" . self::inline( $m[2] ) . "</h{$level}>";
			} elseif ( preg_match( '/^\s*-\s+(.*)$/', $line, $m ) ) {
				$out    .= $in_list ? '' : '<ul>';
				$in_list = true;
				$out    .= '<li>' . self::inline( $m[1] ) . '</li>';
			} elseif ( '' === trim( $line ) ) {
				$out    .= $in_list ? '</ul>' : '';
				$in_list = false;
			} else {
				$out    .= $in_list ? '</ul>' : '';
				$in_list = false;
				$out    .= '<p>' . self::inline( $line ) . '</p>';
			}
		}
		return $out . ( $in_list ? '</ul>' : '' );
	}

	private static function inline( string $s ): string {
		$s = htmlspecialchars( $s, ENT_QUOTES, 'UTF-8' );
		$s = preg_replace( '/`([^`]+)`/', '<code>$1</code>', $s ) ?? $s;
		$s = preg_replace( '/\*\*([^*]+)\*\*/', '<strong>$1</strong>', $s ) ?? $s;
		$s = preg_replace( '/\[([^\]]+)\]\((https?:\/\/[^)\s]+)\)/', '<a href="$2" target="_blank" rel="noopener">$1</a>', $s ) ?? $s;
		return $s;
	}
}
