<?php
namespace Shortsmith;

defined( 'ABSPATH' ) || exit;

class Plugin {
	public static function boot(): void {
		Migrator::maybe_run();
		Error_Tracker::boot();
		Notifier::boot();
		Scheduler::boot();
		Post_Sync::boot();
		Manual_Edits::boot();
		Seo::boot();
		Embed::boot();
		Keywords::boot();
		Auto_Links::boot();
		Index_Now::boot();
		Search_Console::boot();
		Featured_Image::boot();

		if ( is_admin() ) {
			Admin::boot();
			Ajax::boot();
			Copies::boot();
		}
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			\WP_CLI::add_command( 'shortsmith', Cli::class );
		}
	}
}
