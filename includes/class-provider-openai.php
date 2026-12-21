<?php
namespace Shortsmith;

defined( 'ABSPATH' ) || exit;

/**
 * OpenAI-compatible endpoint (/chat/completions, /models). Gemini is used through its OpenAI-compatible endpoint.
 * Text only: the content source is always the Supadata transcript.
 */
class Provider_Openai implements Provider {
	const GEMINI_BASE = 'https://generativelanguage.googleapis.com/v1beta/openai';

	/** @return array{base:string,key:string,model:string} Active provider config. */
	public static function config(): array {
		if ( 'openai' === Settings::get( 'provider' ) ) {
			return [
				'base'  => rtrim( (string) Settings::get( 'openai_base_url' ), '/' ),
				'key'   => (string) Settings::get( 'openai_api_key' ),
				'model' => (string) Settings::get( 'openai_model' ),
			];
		}
		return [ 'base' => self::GEMINI_BASE, 'key' => (string) Settings::get( 'gemini_api_key' ), 'model' => (string) Settings::get( 'gemini_model' ) ];
	}

	/** @return string[] Model IDs from GET /models, sorted. */
	public function models(): array {
		$c = self::config();
		if ( '' === $c['key'] || '' === $c['base'] ) {
			throw new \RuntimeException( 'Base URL atau API key belum diisi.' );
		}
		$res = Http::json( 'GET', $c['base'] . '/models', [ 'Authorization' => 'Bearer ' . $c['key'] ], null, 30, 1, [ $c['key'] ] );
		$ids = [];
		foreach ( (array) ( $res['data'] ?? [] ) as $m ) {
			$id = preg_replace( '#^models/#', '', (string) ( $m['id'] ?? '' ) );
			if ( '' !== $id ) {
				$ids[] = $id;
			}
		}
		sort( $ids );
		return array_values( array_unique( $ids ) );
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
			// Some compatible servers do not support response_format: retry without it.
			if ( 400 === $e->getCode() && false !== stripos( $e->getMessage(), 'response_format' ) ) {
				unset( $body['response_format'] );
				return $this->request( $body, 180, 3 );
			}
			throw $e;
		}
	}

	/** @return array{text:string,usage:array{in:int,out:int},model:string} */
	private function request( array $body, int $timeout, int $attempts ): array {
		[ 'base' => $base, 'key' => $key, 'model' => $model ] = self::config();
		if ( '' === $key || '' === $base ) {
			throw new \RuntimeException( 'Base URL atau API key belum diisi.' );
		}
		if ( '' === $model ) {
			throw new \RuntimeException( 'Nama model belum diisi.' );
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
