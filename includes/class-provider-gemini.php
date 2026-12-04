<?php
namespace Shortsmith;

defined( 'ABSPATH' ) || exit;

class Provider_Gemini implements Provider {
	public function needs_transcript(): bool {
		return false;
	}

	public function ping(): array {
		$res = $this->request(
			[
				'contents'         => [ [ 'role' => 'user', 'parts' => [ [ 'text' => 'Balas hanya dengan satu kata: OK' ] ] ] ],
				// Model dengan "thinking" butuh ruang token lebih agar tetap menghasilkan teks.
				'generationConfig' => [ 'temperature' => 0, 'maxOutputTokens' => 256 ],
			],
			60,
			1
		);
		return [
			'reply' => trim( $res['text'] ),
			'usage' => $res['usage'],
			'model' => $res['model'],
		];
	}

	public function generate( array $video, string $transcript, string $feedback = '', array $opts = [] ): array {
		$langs  = $opts['langs'] ?? [ 'id', 'en' ];
		$source = $opts['source'] ?? null;
		// Transkrip adalah sumber utama. Video dilampirkan sebagai konteks visual, kecuali dimatikan (hemat token).
		$parts = [];
		if ( null === $source && ( '' === trim( $transcript ) || ! empty( Settings::get( 'gemini_attach_video' ) ) ) ) {
			$parts[] = [ 'file_data' => [ 'file_uri' => Youtube::watch_url( (string) $video['video_id'] ) ] ];
		}
		$parts[] = [ 'text' => Prompt::user( $video, $transcript, $feedback, $source ) ];

		$res = $this->request(
			[
				'system_instruction' => [ 'parts' => [ [ 'text' => Prompt::system( $langs, null !== $source ) ] ] ],
				'contents'           => [ [ 'role' => 'user', 'parts' => $parts ] ],
				'generationConfig'   => [
					'temperature'      => 0.4,
					'responseMimeType' => 'application/json',
				],
			],
			180,
			3
		);
		return [ 'text' => $res['text'], 'usage' => $res['usage'], 'model' => $res['model'] ];
	}

	/** @return array{text:string,usage:array{in:int,out:int},model:string} */
	private function request( array $body, int $timeout, int $attempts ): array {
		$key   = (string) Settings::get( 'gemini_api_key' );
		$model = (string) Settings::get( 'gemini_model' );
		if ( '' === $key ) {
			throw new \RuntimeException( 'Gemini API key belum diisi.' );
		}
		if ( '' === $model ) {
			throw new \RuntimeException( 'Nama model Gemini belum diisi.' );
		}

		$url = 'https://generativelanguage.googleapis.com/v1beta/models/' . rawurlencode( $model ) . ':generateContent';
		$res = Http::json(
			'POST',
			$url,
			[
				'Content-Type'   => 'application/json',
				'x-goog-api-key' => $key,
			],
			$body,
			$timeout,
			$attempts,
			[ $key ]
		);

		$text = '';
		foreach ( (array) ( $res['candidates'][0]['content']['parts'] ?? [] ) as $part ) {
			$text .= (string) ( $part['text'] ?? '' );
		}
		if ( '' === trim( $text ) ) {
			$reason = $res['candidates'][0]['finishReason'] ?? ( $res['promptFeedback']['blockReason'] ?? 'tidak diketahui' );
			throw new \RuntimeException( 'Gemini tidak mengembalikan teks (alasan: ' . $reason . ').' );
		}

		return [
			'text'  => $text,
			'usage' => [
				'in'  => (int) ( $res['usageMetadata']['promptTokenCount'] ?? 0 ),
				'out' => (int) ( $res['usageMetadata']['candidatesTokenCount'] ?? 0 ),
			],
			'model' => (string) ( $res['modelVersion'] ?? $model ),
		];
	}
}
