<?php
namespace Shortsmith;

defined( 'ABSPATH' ) || exit;

interface Provider {
	/**
	 * Quick connection test (text only, no video): confirms the API key, model, and endpoint work.
	 *
	 * @return array{reply:string,usage:array{in:int,out:int},model:string}
	 * @throws \RuntimeException
	 */
	public function ping(): array;

	/**
	 * @param array  $video      Video row (video_id, title, ...).
	 * @param string $transcript Supadata transcript (the only content source; may be empty only in complete languages mode).
	 * @param string $feedback   Revision notes for a retry (e.g. article too short).
	 * @param array  $opts       langs: output languages; source: source article (complete languages mode).
	 * @return array{text:string,usage:array{in:int,out:int},model:string}
	 * @throws \RuntimeException
	 */
	public function generate( array $video, string $transcript, string $feedback = '', array $opts = [] ): array;
}
