<?php
/**
 * Plugin Name: Shortsmith
 * Description: Turns your own YouTube Shorts into multilingual SEO articles (with FAQ and VideoObject schema), published automatically every week.
 * Version: 0.18.0
 * Author: rdp77
 * Author URI: https://ravidwiputra.web.id
 * Requires at least: 6.0
 * Requires PHP: 8.1
 * License: GPL-2.0-or-later
 * Text Domain: shortsmith
 */

defined( 'ABSPATH' ) || exit;

add_action( 'admin_init', require __DIR__ . '/includes/keep-newest.php' );
if ( defined( 'SHORTSMITH_VERSION' ) ) {
	return; // Another copy is already running in this request. The next one runs the newest copy only.
}

define( 'SHORTSMITH_VERSION', '0.18.0' );
define( 'SHORTSMITH_FILE', __FILE__ );
define( 'SHORTSMITH_DIR', plugin_dir_path( __FILE__ ) );
define( 'SHORTSMITH_URL', plugin_dir_url( __FILE__ ) );

require_once SHORTSMITH_DIR . 'includes/autoload.php';

register_activation_hook( __FILE__, [ \Shortsmith\Activator::class, 'activate' ] );
register_deactivation_hook( __FILE__, [ \Shortsmith\Activator::class, 'deactivate' ] );

add_action( 'plugins_loaded', [ \Shortsmith\Plugin::class, 'boot' ] );
