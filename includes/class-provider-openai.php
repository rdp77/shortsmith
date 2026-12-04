<?php
namespace Shortsmith;

defined( 'ABSPATH' ) || exit;

/** Endpoint kompatibel OpenAI (/chat/completions). Hanya menerima teks, jadi butuh transkrip. */
class Provider_Openai implements Provider {
	public function needs_transcript(): bool {
		return true;
	}

	public function ping(): array {
		$res = $this->request(
			[
				'temperature' => 0,
				'messages'    => [ [ 'role' => 'user', 'content' => 'Balas hanya dengan satu kata: OK' ] ],
			],
			60,
			1
		);
		return [ 'reply' => trim( $res['text'] ), 'usage' => $res['usage'], 'model' => $res['model'] ];
	}

	public function generate( array $video, string $transcript, string $feedback = '', array $opts = [] ): array {
		$langs  = $opts['langs'] ?? [ 'id', 'en' ];
		$source = $opts['source'] ?? null;
		$body = [
			'temperature'     => 0.4,
			'messages'        => [
				[ 'role' => 'system', 'content' => Prompt::system( $langs, null !== $source ) ],
				[ 'role' => 'user', 'content' => Prompt::user( $video, $transcript, $feedback, $source ) ],
			],
			'response_format' => [ 'type' => 'json_object' ],
		];

		try {
			return $this->request( $body, 180, 3 );
		} catch ( \RuntimeException $e ) {
			// Sebagian server kompatibel tidak mengenal response_format: ulangi tanpa itu.
			if ( 400 === $e->getCode() && false !== stripos( $e->getMessage(), 'response_format' ) ) {
				unset( $body['response_format'] );
				return $this->request( $body, 180, 3 );
			}
			throw $e;
		}
	}

	/** @return array{text:string,usage:array{in:int,out:int},model:string} */
	private function request( array $body, int $timeout, int $attempts ): array {
		$key   = (string) Settings::get( 'openai_api_key' );
		$base  = rtrim( (string) Settings::get( 'openai_base_url' ), '/' );
		$model = (string) Settings::get( 'openai_model' );
		if ( '' === $key || '' === $base ) {
			throw new \RuntimeException( 'Base URL atau API key OpenAI-compatible belum diisi.' );
		}
		if ( '' === $model ) {
			throw new \RuntimeException( 'Nama model OpenAI-compatible belum diisi.' );
		}

		$res = Http::json(
			'POST',
			$base . '/chat/completions',
			[
				'Content-Type'  => 'application/json',
				'Authorization' => 'Bearer ' . $key,
			],
			[ 'model' => $model ] + $body,
			$timeout,
			$attempts,
			[ $key ]
		);

		$text = (string) ( $res['choices'][0]['message']['content'] ?? '' );
		if ( '' === trim( $text ) ) {
			throw new \RuntimeException( 'Provider tidak mengembalikan teks.' );
		}

		return [
			'text'  => $text,
			'usage' => [
				'in'  => (int) ( $res['usage']['prompt_tokens'] ?? 0 ),
				'out' => (int) ( $res['usage']['completion_tokens'] ?? 0 ),
			],
			'model' => (string) ( $res['model'] ?? $model ),
		];
	}
}
