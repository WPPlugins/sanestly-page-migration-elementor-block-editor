<?php
/**
 * Plugin Name: Sanestly Page Migration for Elementor to Block Editor
 * Plugin URI: https://sanestly.com/products/elementor-to-gutenberg-migration
 * Description: Convert Elementor pages to native Gutenberg blocks and verify when Elementor can safely be removed.
 * Version: 1.0.2
 * Requires at least: 6.4
 * Requires PHP: 7.4
 * Author: Sanestly
 * Author URI: https://sanestly.com
 * License: GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: sanestly-page-migration-elementor-block-editor
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'SANESTLY_VERSION', '1.0.2' );
define( 'SANESTLY_DIR', __DIR__ );

spl_autoload_register(
	static function ( string $class ): void {
		$prefix = 'Sanestly\\';
		if ( 0 !== strpos( $class, $prefix ) ) {
			return;
		}
		$path = SANESTLY_DIR . '/' . str_replace( '\\', '/', substr( $class, strlen( $prefix ) ) ) . '.php';
		if ( is_file( $path ) ) {
			require $path;
		}
	}
);

if ( defined( 'ABSPATH' ) ) {
	Sanestly\Plugin::boot();
}
