<?php
namespace Shortsmith;

/** FAQPage schema builder. Pure function (no WordPress). */
class Faq_Schema {
	public static function build( array $faq ): ?array {
		$items = [];
		foreach ( $faq as $f ) {
			$q = trim( strip_tags( (string) ( $f['q'] ?? '' ) ) );
			$a = trim( strip_tags( (string) ( $f['a'] ?? '' ) ) );
			if ( '' === $q || '' === $a ) {
				continue;
			}
			$items[] = [
				'@type'          => 'Question',
				'name'           => $q,
				'acceptedAnswer' => [ '@type' => 'Answer', 'text' => $a ],
			];
		}
		return $items ? [ '@type' => 'FAQPage', 'mainEntity' => $items ] : null;
	}

	/** JSON-LD ready to print inside <script>. The <, >, & characters are escaped so they cannot close the tag. */
	public static function json_ld( array $faq ): string {
		$node = self::build( $faq );
		if ( null === $node ) {
			return '';
		}
		return (string) json_encode( [ '@context' => 'https://schema.org' ] + $node, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP );
	}
}
