<?php
namespace Shortsmith;

/** Schema.org builders (FAQPage, VideoObject). Pure functions (no WordPress). */
class Schema {
	public static function faq( array $faq ): ?array {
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

	/**
	 * VideoObject for the embedded Short. Google requires name, description, thumbnailUrl, and uploadDate.
	 *
	 * @param array{video_id:string,name:string,description:string,published_at:?string,duration:int} $v published_at in UTC.
	 */
	public static function video( array $v ): ?array {
		$id   = (string) ( $v['video_id'] ?? '' );
		$name = trim( strip_tags( (string) ( $v['name'] ?? '' ) ) );
		$date = (string) ( $v['published_at'] ?? '' );
		if ( '' === $id || '' === $name || '' === $date ) {
			return null;
		}
		$node = [
			'@type'        => 'VideoObject',
			'name'         => $name,
			'description'  => trim( strip_tags( (string) ( $v['description'] ?? '' ) ) ) ?: $name,
			'thumbnailUrl' => [ "https://i.ytimg.com/vi/{$id}/maxresdefault.jpg", "https://i.ytimg.com/vi/{$id}/hqdefault.jpg" ],
			'uploadDate'   => gmdate( 'Y-m-d\TH:i:s\Z', (int) strtotime( $date . ' UTC' ) ),
			'embedUrl'     => "https://www.youtube.com/embed/{$id}",
			'url'          => "https://www.youtube.com/shorts/{$id}",
		];
		if ( (int) ( $v['duration'] ?? 0 ) > 0 ) {
			$node['duration'] = 'PT' . (int) $v['duration'] . 'S';
		}
		return $node;
	}

	/** JSON-LD ready to print inside <script>. The <, >, & characters are escaped so they cannot close the tag. */
	public static function json_ld( ?array $node ): string {
		if ( null === $node ) {
			return '';
		}
		return (string) json_encode( [ '@context' => 'https://schema.org' ] + $node, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP );
	}
}
