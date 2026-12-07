<?php
/**
 * WordPress-backed content provider. Read-only: only post meta reads.
 */

namespace Sanestly\Scanner;

final class WpContentProvider implements ContentProvider {

	public function environment(): array {
		global $wp_version;
		return array(
			'wp'           => (string) $wp_version,
			'elementor'    => defined( 'ELEMENTOR_VERSION' ) ? ELEMENTOR_VERSION : (string) get_option( 'elementor_version', 'unknown' ),
			'elementor_pro' => defined( 'ELEMENTOR_PRO_VERSION' ) || is_plugin_active( 'elementor-pro/elementor-pro.php' ),
			'theme'        => (string) wp_get_theme()->get( 'Name' ),
		);
	}

	public function documents(): iterable {
		$post_ids = get_posts(
			array(
				'post_type'      => 'any',
				'post_status'    => 'any',
				'posts_per_page' => -1,
				'fields'         => 'ids',
				'meta_query'     => array(
					array(
						'key' => '_elementor_data',
						'compare' => 'EXISTS',
					),
				),
			)
		);

		foreach ( $post_ids as $post_id ) {
			$raw = get_post_meta( $post_id, '_elementor_data', true );
			if ( is_string( $raw ) ) {
				$raw = json_decode( $raw, true );
			}
			if ( ! is_array( $raw ) ) {
				continue;
			}
			$settings = get_post_meta( $post_id, '_elementor_page_settings', true );
			yield array(
				'id'            => (int) $post_id,
				'title'         => (string) get_the_title( $post_id ),
				'post_type'     => (string) get_post_type( $post_id ),
				'template_type' => (string) get_post_meta( $post_id, '_elementor_template_type', true ),
				'data'          => $raw,
				'page_settings' => is_array( $settings ) ? $settings : ( is_string( $settings ) ? (array) json_decode( $settings, true ) : array() ),
				'edit_mode'     => (string) get_post_meta( $post_id, '_elementor_edit_mode', true ),
			);
		}
	}
}
