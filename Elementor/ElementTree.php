<?php
/**
 * Walks decoded `_elementor_data` trees (v3 sections/columns + v4 atomic
 * containers/widgets) and yields normalized element facts for scanning.
 */

namespace Sanestly\Elementor;

final class ElementTree {

	/**
	 * Iterate every element in a document tree.
	 *
	 * @param array $data Decoded _elementor_data (list of root elements).
	 * @return iterable<array{elType:string,widgetType:string,id:string,settings:array,depth:int,path:string}>
	 */
	public static function walk( array $data ): iterable {
		yield from self::walk_level( $data, 0, '' );
	}

	private static function walk_level( array $elements, int $depth, string $path ): iterable {
		$i = 0;
		foreach ( $elements as $el ) {
			if ( ! is_array( $el ) ) {
				continue;
			}
			$el_type = (string) ( $el['elType'] ?? '' );
			$widget  = (string) ( $el['widgetType'] ?? '' );
			$id      = (string) ( $el['id'] ?? '' );
			$p       = $path . '/' . ( '' !== $widget ? 'widget:' . $widget : $el_type ) . '[' . $i . ']';

			yield array(
				'elType'     => $el_type,
				'widgetType' => $widget,
				'id'         => $id,
				'settings'   => is_array( $el['settings'] ?? null ) ? $el['settings'] : array(),
				'depth'      => $depth,
				'path'       => $p,
				'raw'        => $el,
			);

			if ( isset( $el['elements'] ) && is_array( $el['elements'] ) ) {
				yield from self::walk_level( $el['elements'], $depth + 1, $p );
			}
			$i++;
		}
	}

	/**
	 * Detect document architecture flavor.
	 *
	 * @return 'v3'|'v4'|'mixed'|'empty'
	 */
	public static function flavor( array $data ): string {
		$v3 = false;
		$v4 = false;
		foreach ( self::walk( $data ) as $el ) {
			if ( in_array( $el['elType'], array( 'section', 'column' ), true ) ) {
				$v3 = true;
			}
			// container elType exists since 3.16 - not v4. Atomic = e-*/atomic-*
			// widgetTypes or elTypes (v4 stores atomic elType directly) or
			// $$type-typed prop envelopes.
			foreach ( array( $el['widgetType'], $el['elType'] ) as $t ) {
				if ( 0 === strpos( (string) $t, 'e-' ) || 0 === strpos( (string) $t, 'atomic-' ) ) {
					$v4 = true;
				}
			}
			if ( ! $v4 ) {
				foreach ( (array) $el['settings'] as $v ) {
					if ( is_array( $v ) && isset( $v['$$type'] ) ) {
						$v4 = true;
						break;
					}
				}
			}
			if ( $v3 && $v4 ) {
				return 'mixed';
			}
		}
		if ( $v4 ) {
			return 'v4';
		}
		return $v3 || array() !== $data ? 'v3' : 'empty';
	}

	/** Settings keys with responsive overrides (_tablet/_mobile/_mobile_extra etc.). */
	public static function responsive_settings( array $settings ): array {
		$out = array();
		foreach ( $settings as $key => $value ) {
			if ( is_string( $key ) && preg_match( '/_(desktop|tablet|mobile|laptop|tablet_extra|mobile_extra|widescreen)$/', $key ) ) {
				$out[ $key ] = $value;
			}
		}
		return $out;
	}

	/** Elementor dynamic tags live under settings.__dynamic__. */
	public static function dynamic_tags( array $settings ): array {
		$dyn = $settings['__dynamic__'] ?? null;
		if ( ! is_array( $dyn ) ) {
			return array();
		}
		$tags = array();
		foreach ( $dyn as $key => $tag_def ) {
			$tags[] = array(
				'setting' => (string) $key,
				'tag' => is_string( $tag_def ) ? $tag_def : wp_json_encode( $tag_def ),
			);
		}
		return $tags;
	}

	public static function has_custom_css( array $settings ): bool {
		return ! empty( $settings['custom_css'] ) || ! empty( $settings['_custom_css'] ) || ! empty( $settings['custom_css_pro'] );
	}
}
