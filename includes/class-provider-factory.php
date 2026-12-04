<?php
namespace Shortsmith;

defined( 'ABSPATH' ) || exit;

class Provider_Factory {
	public static function make(): Provider {
		return new Provider_Openai();
	}
}
