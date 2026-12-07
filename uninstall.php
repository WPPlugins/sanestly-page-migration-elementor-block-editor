<?php
/**
 * Uninstall handler.
 *
 * Default behavior preserves all migration results (converted posts, template
 * parts, source Elementor data). Sanestly metadata is only removed if the
 * site owner opted in via the sanestly_delete_data_on_uninstall option.
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

if ( get_option( 'sanestly_delete_data_on_uninstall' ) ) {
	// Remove migration records only - converted posts and source data stay.
	$sanestly_ids = get_posts(
		array(
			'post_type'      => 'any',
			'post_status'    => 'any',
			'posts_per_page' => -1,
			'fields'         => 'ids',
			'meta_query'     => array(
				array(
					'key' => '_sanestly_migration',
					'compare' => 'EXISTS',
				),
			),
		)
	);
	foreach ( $sanestly_ids as $sanestly_post_id ) {
		delete_post_meta( $sanestly_post_id, '_sanestly_migration' );
		delete_post_meta( $sanestly_post_id, '_sanestly_cutover' );
	}
	// Generated per-post styles live on the migrated targets, keyed off the
	// source link - remove them alongside the migration record.
	$sanestly_targets = get_posts(
		array(
			'post_type'      => 'any',
			'post_status'    => 'any',
			'posts_per_page' => -1,
			'fields'         => 'ids',
			'meta_query'     => array(
				array(
					'key'     => '_sanestly_css',
					'compare' => 'EXISTS',
				),
			),
		)
	);
	foreach ( $sanestly_targets as $sanestly_post_id ) {
		delete_post_meta( $sanestly_post_id, '_sanestly_css' );
	}
}
