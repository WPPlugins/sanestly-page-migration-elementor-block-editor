<?php
/**
 * Style normalization helpers shared by the v3/v4 parsers.
 *
 * Normalized buckets: layout, spacing, typography, color, background,
 * border, responsive, state. Responsive values are stored under
 * styles['responsive'][<breakpoint>][<bucket>][<prop>].
 */

namespace Sanestly\IR;

final class Styles {

	private const BREAKPOINTS = array( 'tablet', 'mobile', 'laptop', 'tablet_extra', 'mobile_extra', 'widescreen' );

	/**
	 * Normalize raw Elementor settings into style buckets.
	 * Desktop-first; `_*_<breakpoint>` suffixed keys land under responsive.
	 */
	public static function normalize( array $settings ): array {
		$base = array();
		$resp = array();

		foreach ( $settings as $key => $value ) {
			if ( ! is_string( $key ) || '' === $key || 0 === strpos( $key, '_' ) || '__dynamic__' === $key ) {
				continue;
			}
			$breakpoint = 'desktop';
			$prop       = $key;
			// `hide_<device>` keys end with a breakpoint-looking suffix but are state switches.
			if ( 0 !== strpos( $key, 'hide_' ) ) {
				foreach ( self::BREAKPOINTS as $bp ) {
					if ( substr( $key, -strlen( '_' . $bp ) ) === '_' . $bp ) {
						$breakpoint = str_replace( '_extra', '-extra', $bp );
						$prop       = substr( $key, 0, -strlen( '_' . $bp ) );
						break;
					}
				}
			}
			$bucket = self::bucket( $prop );
			if ( null === $bucket ) {
				continue;
			}
			$normalized = self::value( $value );
			if ( 'desktop' === $breakpoint ) {
				$base[ $bucket ][ $prop ] = $normalized;
			} else {
				$resp[ $breakpoint ][ $bucket ][ $prop ] = $normalized;
			}
		}

		if ( $resp ) {
			$base['responsive'] = $resp;
		}
		return $base;
	}

	private static function bucket( string $prop ): ?string {
		static $map = array(
			'layout'     => array( 'content_width', 'layout', 'flex_direction', 'flex_justify_content', 'flex_align_items', 'flex_gap', 'flex_wrap', 'grid_columns', 'grid_rows', 'column_gap', 'row_gap', 'gap', 'width', 'min_height', 'height', 'overflow', 'position', 'z_index', 'align', 'text_align', 'vertical_align', 'stretch_section', 'gap_columns', 'gap_rows', 'columns', 'columns_gap', 'content_position', 'column_position' ),
			'spacing'    => array( 'padding', 'margin', '_element_width', '_element_custom_width', 'space' ),
			'typography' => array( 'typography_typography', 'typography_font_family', 'typography_font_size', 'typography_font_weight', 'typography_font_style', 'typography_text_transform', 'typography_text_decoration', 'typography_line_height', 'typography_letter_spacing', 'typography_word_spacing' ),
			'color'      => array( 'title_color', 'text_color', 'color', 'text_color_text', 'button_text_color', 'icon_color', 'primary_color' ),
			'background' => array( 'background_background', 'background_color', 'background_image', 'background_position', 'background_size', 'background_repeat', 'background_overlay_background', 'background_overlay_color', 'background_gradient', 'background_video_link' ),
			'border'     => array( 'border_border', 'border_width', 'border_color', 'border_radius', 'box_shadow_box_shadow', 'border_hover_border' ),
			'state'      => array( 'hide_desktop', 'hide_tablet', 'hide_mobile', 'motion_fx_motion_fx_scrolling', 'sticky', 'entrance_animation' ),
		);
		foreach ( $map as $bucket => $props ) {
			if ( in_array( $prop, $props, true ) ) {
				return $bucket;
			}
		}
		// Generic fallbacks for group-control prefixes.
		foreach ( array(
			'typography' => 'typography',
			'background' => 'background',
			'border' => 'border',
			'margin' => 'spacing',
			'padding' => 'spacing',
			'color' => 'color',
			'hide_' => 'state',
		) as $prefix => $bucket ) {
			if ( 0 === strpos( $prop, $prefix ) ) {
				return $bucket;
			}
		}
		return null;
	}

	/** Normalize Elementor value envelopes (size/unit arrays) to scalars or compact arrays. */
	/**
	 * @param mixed $value
	 * @return mixed
	 */
	private static function value( $value ) {
		if ( is_array( $value ) ) {
			if ( isset( $value['size'], $value['unit'] ) ) {
				return '' === (string) $value['size'] ? '' : $value['size'] . $value['unit'];
			}
			// Dimension set {top,right,bottom,left,unit}.
			if ( isset( $value['top'], $value['right'], $value['bottom'], $value['left'] ) ) {
				if ( '' === (string) $value['top'] && '' === (string) $value['right'] && '' === (string) $value['bottom'] && '' === (string) $value['left'] ) {
					return '';
				}
				$unit = $value['unit'] ?? 'px';
				return $value['top'] . $unit . ' ' . $value['right'] . $unit . ' ' . $value['bottom'] . $unit . ' ' . $value['left'] . $unit;
			}
			if ( isset( $value['url'] ) ) {
				return array(
					'url' => $value['url'],
					'id' => $value['id'] ?? null,
				);
			}
			return array_map( array( self::class, 'value' ), $value );
		}
		return $value;
	}
}
