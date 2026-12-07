<?php
/**
 * Scans a WordPress site (or fixture corpus) for remaining Elementor
 * dependencies. This is the gate input for SAFE TO REMOVE ELEMENTOR.
 */

namespace Sanestly\Elementor\Dependency;

use Sanestly\Scanner\ContentProvider;

final class DependencyScanner {

	/** Post meta keys that are Elementor-owned. */
	public const META_KEYS = array(
		'_elementor_data',
		'_elementor_edit_mode',
		'_elementor_page_settings',
		'_elementor_template_type',
		'_elementor_css',
		'_elementor_assets',
		'_elementor_controls_usage',
		'_elementor_page_assets',
		'_elementor_screenshot',
		'_elementor_pro_use_wide_thumbnail',
	);

	/** Shortcodes that require Elementor at runtime. */
	private const SHORTCODE_PATTERNS = array(
		'[elementor-template',
		'[elementor_library',
		'[elementor_pro_',
		'[elementor-template-kit',
		'[elementor-popup',
	);

	/** Markers in post_content/enqueued assets. */
	private const CONTENT_MARKERS = array(
		'elementor',
		'e-con',
		'elementor-widget',
		'elementor-kit',
		'elementor-section',
		'elementor-column',
		'elementor-element',
		'elementor-button',
		'elementor-heading',
		'elementor-icon',
	);

	/**
	 * @return array<string, int|array> counts + detail lists.
	 */
	public function scan( ContentProvider $provider ): array {
		$result = array(
			'pages_with_elementor_data' => 0,
			'templates_remaining'       => 0,
			'dynamic_tag_refs'          => 0,
			'shortcode_refs'            => array(),
			'elementor_markup_refs'     => 0,
			'meta_refs'                 => 0,
			'third_party_widgets'       => 0,
			'documents'                 => array(),
		);

		foreach ( $provider->documents() as $doc ) {
			$hit = array(
				'id' => $doc['id'],
				'title' => $doc['title'],
				'issues' => array(),
			);

			if ( ! empty( $doc['data'] ) ) {
				$result['pages_with_elementor_data']++;
				$hit['issues'][] = '_elementor_data present';
			}
			if ( 'builder' === $doc['edit_mode'] || '' !== $doc['edit_mode'] ) {
				$result['meta_refs']++;
			}
			if ( '' !== $doc['template_type'] ) {
				$result['templates_remaining']++;
				$hit['issues'][] = 'elementor template: ' . $doc['template_type'];
			}

			foreach ( \Sanestly\Elementor\ElementTree::walk( $doc['data'] ) as $el ) {
				$dyn = \Sanestly\Elementor\ElementTree::dynamic_tags( $el['settings'] );
				if ( $dyn ) {
					$result['dynamic_tag_refs'] += count( $dyn );
					$hit['issues'][] = 'dynamic tags x' . count( $dyn );
				}
			}

			if ( $hit['issues'] ) {
				$result['documents'][] = $hit;
			}
		}
		return $result;
	}

	/**
	 * Scan raw post_content strings for Elementor shortcode/markup residue.
	 * Usable on already-converted pages to prove cleanliness.
	 */
	public function scan_content( string $content ): array {
		$found = array();
		foreach ( self::SHORTCODE_PATTERNS as $needle ) {
			if ( false !== strpos( $content, $needle ) ) {
				$found[] = "shortcode:$needle";
			}
		}
		// Strip our own UNSUPPORTED marker payloads (they embed source JSON for
		// review - counted separately as unsupported_blocks, not markup deps).
		$scan = (string) preg_replace( '/SANESTLY:UNSUPPORTED.*?-->/s', '-->', $content );
		// Markup deps live in tag attributes (class/id/data-*/style), not in text.
		preg_match_all( '/(?:class|id|data-[a-z_-]+|style)="([^"]*)"/i', $scan, $m );
		$haystack = implode( ' ', $m[1] );
		foreach ( self::CONTENT_MARKERS as $marker ) {
			if ( false !== strpos( $haystack, $marker ) ) {
				$found[] = "markup:$marker";
			}
		}
		return $found;
	}
}
