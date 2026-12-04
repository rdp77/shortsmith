<?php
namespace Shortsmith;

defined( 'ABSPATH' ) || exit;

class Provider_Factory {
	public static function make(): Provider {
		return 'openai' === Settings::get( 'provider' ) ? new Provider_Openai() : new Provider_Gemini();
	}
}
