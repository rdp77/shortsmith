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
			throw new Config_Error( 'The base URL or API key is not set.' );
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
				'messages'    => [ [ 'role' => 'user', 'content' => 'Reply with one word only: OK' ] ],
			],
			60,
			1
		);
		return [ 'reply' => trim( $res['text'] ), 'usage' => $res['usage'], 'model' => $res['model'] ];
	}

	public function generate( array $video, string $transcript, string $feedback = '', array $opts = [] ): array {
		$langs  = $opts['langs'] ?? [ 'id', 'en' ];
		$source = $opts['source'] ?? null;
		$lang   = (string) reset( $langs );
		$site   = Terms::for_prompt( $lang ) + [ 'keywords' => array_slice( Keywords::used( $lang, (string) ( $video['video_id'] ?? '' ) ), 0, Keywords::PROMPT ) ];
		$body   = [
			'temperature' => 0.5,
			'messages'    => [
				[ 'role' => 'system', 'content' => Prompt::system( $langs, null !== $source ) ],
				[ 'role' => 'user', 'content' => Prompt::user( $video, $transcript, $feedback, $source, $langs, $site ) ],
			],
		];

		// Strictest format first. Not every compatible server supports json_schema (or response_format at all):
		// a 400 on json_schema falls back to json_object, a 400 naming response_format falls back to plain text.
		$formats = [
			[ 'type' => 'json_schema', 'json_schema' => [ 'name' => 'articles', 'strict' => true, 'schema' => Prompt::json_schema( $langs ) ] ],
			[ 'type' => 'json_object' ],
			null,
		];
		foreach ( $formats as $i => $format ) {
			unset( $body['response_format'] );
			if ( null !== $format ) {
				$body['response_format'] = $format;
			}
			try {
				return $this->request( $body, 180, 3 );
			} catch ( \RuntimeException $e ) {
				$unsupported = 400 === $e->getCode() && ( 0 === $i || false !== stripos( $e->getMessage(), 'response_format' ) );
				if ( ! $unsupported || null === $format ) {
					throw $e;
				}
			}
		}
		throw new \LogicException( 'unreachable' );
	}

	/** @return array{text:string,usage:array{in:int,out:int},model:string} */
	private function request( array $body, int $timeout, int $attempts ): array {
		[ 'base' => $base, 'key' => $key, 'model' => $model ] = self::config();
		if ( '' === $key || '' === $base ) {
			throw new Config_Error( 'The base URL or API key is not set.' );
		}
		if ( '' === $model ) {
			throw new Config_Error( 'The model name is not set.' );
		}

		$headers = [ 'Content-Type' => 'application/json', 'Authorization' => 'Bearer ' . $key ];
		$send    = static fn( array $body ) => Http::json( 'POST', $base . '/chat/completions', $headers, [ 'model' => $model ] + $body, $timeout, $attempts, [ $key ] );
		try {
			$res = $send( $body );
		} catch ( \RuntimeException $e ) {
			if ( 400 !== $e->getCode() || false === stripos( $e->getMessage(), 'temperature' ) ) {
				throw $e;
			}
			unset( $body['temperature'] ); // Reasoning models only accept their default.
			$res = $send( $body );
		}

		$usage = [
			'in'  => (int) ( $res['usage']['prompt_tokens'] ?? 0 ),
			'out' => (int) ( $res['usage']['completion_tokens'] ?? 0 ),
		];
		Usage::record( $usage['in'], $usage['out'] ); // Every billed call counts toward the monthly budget, even failed ones below.

		// A cut-off answer is broken JSON; say why instead of "not valid JSON".
		if ( 'length' === ( $res['choices'][0]['finish_reason'] ?? '' ) ) {
			throw new \RuntimeException( 'The AI output was cut off by the output token limit of the model. Choose a model with a higher output limit or lower the minimum length.' );
		}

		$text = (string) ( $res['choices'][0]['message']['content'] ?? '' );
		if ( '' === trim( $text ) ) {
			throw new \RuntimeException( 'The provider returned no text.' );
		}

		return [
			'text'  => $text,
			'usage' => $usage,
			'model' => (string) ( $res['model'] ?? $model ),
		];
	}
}
