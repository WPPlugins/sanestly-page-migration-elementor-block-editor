<?php
/**
 * Converts one Elementor document to a NEW Gutenberg post.
 * Duplicate-first: the source post is never modified.
 */

namespace Sanestly\Migration;

use Sanestly\Elementor\Atomic\Parser as AtomicParser;
use Sanestly\Elementor\ElementTree;
use Sanestly\Elementor\V3\Parser as V3Parser;
use Sanestly\Elementor\WidgetClassifier;
use Sanestly\Gutenberg\Serializer;

final class Converter {

	/**
	 * @return array{target_id:int,flavor:string,unmapped:array,stats:array}
	 */
	public function convert( int $post_id, bool $publish = false ): array {
		$raw = get_post_meta( $post_id, '_elementor_data', true );
		$data = is_string( $raw ) ? json_decode( $raw, true ) : $raw;
		if ( ! is_array( $data ) ) {
			throw new \RuntimeException( sprintf( 'post %d has no usable _elementor_data', absint( $post_id ) ) );
		}

		$flavor = ElementTree::flavor( $data );
		$parser = in_array( $flavor, array( 'v4', 'mixed' ), true ) ? new AtomicParser() : new V3Parser();

		$settings = get_post_meta( $post_id, '_elementor_page_settings', true );
		$kit      = $this->kit();
		$ir       = $parser->parse(
			$data,
			array(
				'id' => $post_id,
				'title' => get_the_title( $post_id ),
				'flavor' => $flavor,
			),
			$kit
		);

		$serializer = new Serializer();
		$blocks     = $serializer->serialize( $ir->root );
		$ser_report = $serializer->report();
		$css        = $serializer->collected_css();

		$title    = get_the_title( $post_id );
		$tpl_type = (string) get_post_meta( $post_id, '_elementor_template_type', true );
		// Theme Builder templates convert to block template parts, not pages.
		$is_tb    = 'elementor_library' === get_post_type( $post_id )
			&& in_array( $tpl_type, array( 'header', 'footer', 'single', 'archive', '404', 'search' ), true );
		$target_id = $this->resolve_target( $post_id );
		$args    = array(
			'post_title'   => $title,
			'post_type'    => $is_tb ? 'wp_template_part' : get_post_type( $post_id ),
			'post_status'  => $publish ? 'publish' : 'draft',
			'post_content' => $blocks,
		);
		if ( $target_id ) {
			// Keep the existing target's slug - it is already linked to us.
			$target_id = wp_update_post( array( 'ID' => $target_id ) + $args, true );
		} else {
			// New target: unique slug so we never collide with a foreign post.
			$args['post_name'] = wp_unique_post_slug(
				get_post_field( 'post_name', $post_id ) . '-g',
				0,
				$args['post_status'],
				$args['post_type'],
				0
			);
			$target_id = wp_insert_post( $args, true );
		}
		if ( is_wp_error( $target_id ) ) {
			throw new \RuntimeException( 'target post creation failed' );
		}
		update_post_meta( $target_id, '_sanestly_source_id', $post_id );
		update_post_meta( $target_id, '_sanestly_flavor', $flavor );
		// Generated responsive/hide-on-device CSS travels in post meta and is
		// delivered through the WP style pipeline (Frontend, wp_add_inline_style
		// on the sanestly-migrated handle) - never as a <style> tag in content.
		if ( '' !== trim( $css ) ) {
			update_post_meta( $target_id, '_sanestly_css', $css );
		} else {
			delete_post_meta( $target_id, '_sanestly_css' );
		}
		if ( $is_tb ) {
			// Block template parts need the area taxonomy + theme link.
			$area = in_array( $tpl_type, array( 'header', 'footer' ), true ) ? $tpl_type : 'uncategorized';
			wp_set_object_terms( $target_id, array( $area ), 'wp_template_part_area' );
			wp_set_object_terms( $target_id, array( get_stylesheet() ), 'wp_theme' );
			update_post_meta( $target_id, '_sanestly_template_type', $tpl_type );
		}

		$unmapped = array_values( array_unique( array_merge( $ir->unmapped, $ser_report['unsupported'] ) ) );
		$pro      = $this->pro_widgets( $data );

		return array(
			'target_id'    => (int) $target_id,
			'flavor'       => $flavor,
			'unmapped'     => $unmapped,
			'pro_widgets'  => $pro,
			'sanitized'    => (array) $ser_report['sanitized'],
			'stats'        => $this->stats( $ir->root, $blocks ) + array(
				'degraded' => $ser_report['degraded'],
				'forms' => $ser_report['forms'],
				'sanitized' => count( (array) $ser_report['sanitized'] ),
				'css_rules' => (int) $ser_report['css_rules'],
				'css_dropped' => (int) $ser_report['css_dropped'],
			),
		);
	}

	/**
	 * Collect Elementor Pro widget types used anywhere in the raw document.
	 * Pro widgets may convert best-effort, but their presence must force
	 * REVIEW_REQUIRED - v1 does not claim Pro support.
	 */
	private function pro_widgets( array $data ): array {
		$found = array();
		$walk  = static function ( array $els ) use ( &$walk, &$found ): void {
			foreach ( $els as $el ) {
				if ( ! is_array( $el ) ) {
					continue;
				}
				$wt = (string) ( $el['widgetType'] ?? '' );
				if ( '' !== $wt && WidgetClassifier::is_pro( $wt ) ) {
					$found[ $wt ] = true;
				}
				foreach ( (array) ( $el['elements'] ?? array() ) as $child ) {
					$walk( array( $child ) );
				}
			}
		};
		$walk( $data );
		return array_keys( $found );
	}

	/**
	 * Find the target post linked to this source, if one exists.
	 *
	 * Identity is the `_sanestly_source_id` meta only - never the slug, so a
	 * foreign post that happens to be named "<slug>-g" is never overwritten.
	 * Checks (in order) the recorded target_id, then a meta query covering
	 * every post type incl. wp_template_part/wp_template ('any' misses those).
	 */
	private function resolve_target( int $post_id ): int {
		$rec = MigrationStore::get( $post_id );
		$tid = (int) ( $rec['target_id'] ?? 0 );
		if ( $tid && get_post( $tid ) && (int) get_post_meta( $tid, '_sanestly_source_id', true ) === $post_id ) {
			return $tid;
		}
		$found = get_posts(
			array(
				'post_type'      => 'any',
				'post_status'    => 'any',
				'posts_per_page' => 1,
				'fields'         => 'ids',
				'meta_query'     => array(
					array(
						'key'   => '_sanestly_source_id',
						'value' => $post_id,
					),
				),
			)
		);
		if ( ! $found ) {
			$found = get_posts(
				array(
					'post_type'      => array( 'wp_template_part', 'wp_template' ),
					'post_status'    => 'any',
					'posts_per_page' => 1,
					'fields'         => 'ids',
					'meta_query'     => array(
						array(
							'key'   => '_sanestly_source_id',
							'value' => $post_id,
						),
					),
				)
			);
		}
		return $found ? (int) $found[0] : 0;
	}

	/** Kit global styles (colors/typography/content width) for the IR document. */
	private function kit(): array {
		$kit_id = (int) get_option( 'elementor_active_kit' );
		if ( ! $kit_id ) {
			return array();
		}
		$ps = get_post_meta( $kit_id, '_elementor_page_settings', true );
		return is_array( $ps ) ? $ps : array();
	}

	private function stats( \Sanestly\IR\Node $root, string $blocks ): array {
		$native      = 0;
		$html        = 0;
		$unsupported = 0;
		foreach ( $root->walk() as $n ) {
			if ( 'document' === $n->type ) {
				continue;
			}
			if ( 'unknown' === $n->type ) {
				$unsupported++;
			}
		}
		preg_match_all( '/<!--\s*wp:([a-z-]+)/', $blocks, $m );
		foreach ( $m[1] as $b ) {
			'html' === $b ? $html++ : $native++;
		}
		return array(
			'native_blocks' => $native,
			'html_blocks' => $html,
			'unsupported' => $unsupported,
		);
	}
}
