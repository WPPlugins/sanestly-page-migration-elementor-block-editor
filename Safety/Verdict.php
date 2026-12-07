<?php
/**
 * Site-level safe-removal verdict.
 *
 * Ladder: SAFE / SAFE_AFTER_REVIEW / NOT_SAFE / UNKNOWN.
 * Conservative by design - UNKNOWN beats a false SAFE every time.
 */

namespace Sanestly\Safety;

use Sanestly\Elementor\Dependency\DependencyScanner;

final class Verdict {

	/**
	 * @return array{verdict:string,elementor_posts:int,missing_targets:int[],
	 *   targets_with_markers:array<int,array>,targets_unsupported:int[],
	 *   unmigrated_library:array<int,string>,kit_flags:string[]}
	 */
	public static function evaluate(): array {
		$scanner    = new DependencyScanner();
		$source_ids = get_posts(
			array(
				'post_type' => 'any',
				'post_status' => 'any',
				'posts_per_page' => -1,
				'fields' => 'ids',
				'meta_query' => array(
					array(
						'key' => '_elementor_data',
						'compare' => 'EXISTS',
					),
				),
			)
		);
		$missing  = array();
		$markers  = array();
		$unsupported = array();
		$review   = array();
		foreach ( $source_ids as $id ) {
			$targets = self::targets_for( (int) $id );
			if ( ! $targets ) {
				$missing[] = (int) $id;
				continue;
			}
			// A recorded review reason (Pro widgets, unmapped, degraded)
			// blocks SAFE regardless of how clean the target looks. Legacy
			// records predate review_reasons - their status is the signal.
			$rec = \Sanestly\Migration\MigrationStore::get( (int) $id );
			if ( $rec && ( ! empty( $rec['review_reasons'] ) || \Sanestly\Migration\MigrationStore::REVIEW_REQUIRED === ( $rec['status'] ?? '' ) ) ) {
				$reasons = ! empty( $rec['review_reasons'] ) ? array_keys( (array) $rec['review_reasons'] ) : array( 'status' );
				$review[ (int) $id ] = $reasons;
			}
			$content = (string) get_post_field( 'post_content', $targets[0] );
			$hits    = $scanner->scan_content( $content );
			if ( $hits ) {
				$markers[ $targets[0] ] = $hits;
			}
			if ( substr_count( $content, 'SANESTLY:UNSUPPORTED' ) ) {
				$unsupported[] = $targets[0];
			}
		}

		// Elementor library templates (headers/footers/popups/theme parts).
		$library = get_posts(
			array(
				'post_type' => 'elementor_library',
				'post_status' => 'any',
				'posts_per_page' => -1,
				'fields' => 'ids',
			)
		);
		$unmigrated_library = array();
		foreach ( $library as $lid ) {
			$tt = (string) get_post_meta( $lid, '_elementor_template_type', true );
			if ( '' === $tt || in_array( $tt, array( 'page', 'section', 'kit' ), true ) ) {
				continue;
			}
			if ( ! self::targets_for( (int) $lid ) ) {
				$unmigrated_library[ $lid ] = $tt;
			}
		}

		$kit_id    = (int) get_option( 'elementor_active_kit' );
		$kit       = $kit_id ? (array) get_post_meta( $kit_id, '_elementor_page_settings', true ) : array();
		$kit_flags = array();
		foreach ( array( 'custom_css', 'custom_colors', 'system_colors' ) as $k ) {
			if ( ! empty( $kit[ $k ] ) ) {
				$kit_flags[] = $k;
			}
		}

		// Semantics:
		// NOT_SAFE          - missing targets, Elementor markup/deps left in a
		// target, or unmigrated Theme Builder library.
		// SAFE_AFTER_REVIEW - all targets exist but review evidence remains
		// (Pro widgets, unsupported markers, degraded,
		// kit flags).
		// SAFE              - Free-only, fully converted, nothing to review.
		// UNKNOWN           - no Elementor source data to decide on.
		if ( $missing || $unmigrated_library || $markers ) {
			$verdict = 'NOT_SAFE';
		} elseif ( $unsupported || $kit_flags || $review ) {
			$verdict = 'SAFE_AFTER_REVIEW';
		} elseif ( ! $source_ids ) {
			$verdict = 'UNKNOWN';
		} else {
			$verdict = 'SAFE';
		}

		return array(
			'verdict'             => $verdict,
			'elementor_posts'     => count( $source_ids ),
			'missing_targets'     => $missing,
			'targets_with_markers' => $markers,
			'targets_unsupported' => $unsupported,
			'review_required'     => $review,
			'unmigrated_library'  => $unmigrated_library,
			'kit_flags'           => $kit_flags,
		);
	}

	/** Find migrated targets (pages AND wp_template_part, which 'any' excludes). */
	private static function targets_for( int $source_id ): array {
		$t = get_posts(
			array(
				'post_type' => 'any',
				'post_status' => 'any',
				'posts_per_page' => 1,
				'fields' => 'ids',
				'meta_query' => array(
					array(
						'key' => '_sanestly_source_id',
						'value' => $source_id,
					),
				),
			)
		);
		if ( ! $t ) {
			$t = get_posts(
				array(
					'post_type' => array( 'wp_template_part', 'wp_template' ),
					'post_status' => 'any',
					'posts_per_page' => 1,
					'fields' => 'ids',
					'meta_query' => array(
						array(
							'key' => '_sanestly_source_id',
							'value' => $source_id,
						),
					),
				)
			);
		}
		return $t;
	}
}
