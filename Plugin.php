<?php
/**
 * Plugin bootstrap: admin screens, frontend assets, actions, WP-CLI.
 */

namespace Sanestly;

use Sanestly\Admin\Admin;

final class Plugin {

	public static function boot(): void {
		Admin::register();
		Frontend::register();
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			Cli::register();
		}
	}
}
