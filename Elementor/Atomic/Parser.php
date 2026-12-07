<?php
/**
 * Elementor v4 (Atomic) parser. v4 documents store atomic widgets as
 * e-* widgetTypes inside containers; props may also appear in the
 * `$$type`-enveloped "props" array. We normalize both shapes.
 */

namespace Sanestly\Elementor\Atomic;

use Sanestly\IR\Node;
use Sanestly\IR\Styles;

final class Parser extends \Sanestly\Elementor\V3\Parser {

	protected const WIDGET_MAP = array(
		// v4 atomic primitives.
		'e-heading'   => 'heading',
		'e-paragraph' => 'text',
		'e-image'     => 'image',
		'e-button'    => 'button',
		'e-divider'   => 'divider',
		'e-spacer'    => 'spacer',
		'e-svg'       => 'media',
		'e-youtube'   => 'media',
		'e-link'      => 'button',
		'e-icon'      => 'icon',
	) + parent::WIDGET_MAP;

	protected function props( string $wt, array $s ): array {
		// v4 stores values flat, under `props`, or as `{$$type,value}` envelopes.
		$s = array_merge( $this->unwrap_deep( $s ), $this->unwrap_props( $s ) );
		switch ( $wt ) {
			case 'e-heading':
				return array(
					'text'  => (string) ( $s['title'] ?? $s['text'] ?? '' ),
					'level' => max( 1, min( 6, (int) ltrim( (string) ( $s['tag'] ?? $s['header_size'] ?? 'h2' ), 'h' ) ) ),
					'link'  => $this->link( $s['link'] ?? null ),
				);
			case 'e-paragraph':
				return array( 'html' => (string) ( $s['paragraph'] ?? $s['text'] ?? $s['editor'] ?? '' ) );
			case 'e-image':
				$img = is_array( $s['image'] ?? null ) ? $s['image'] : $s;
				return array(
					'url' => (string) ( $img['url'] ?? $img['src'] ?? '' ),
					'id' => isset( $img['id'] ) ? (int) $img['id'] : null,
				);
			case 'e-button':
			case 'e-link':
				$link = is_array( $s['link'] ?? null ) ? $s['link'] : array();
				return array(
					'text' => (string) ( $s['text'] ?? '' ),
					'url' => (string) ( $link['href'] ?? $link['url'] ?? '' ),
					'target' => ! empty( $link['is_external'] ) || '_blank' === ( $link['target'] ?? '' ) ? '_blank' : '',
				);
			case 'e-divider':
				return array();
			case 'e-spacer':
				return array( 'height' => '50px' );
			case 'e-youtube':
				return array(
					'provider' => 'youtube',
					'url' => (string) ( $s['source'] ?? $s['url'] ?? '' ),
				);
			case 'e-svg':
			case 'e-icon':
				return array( 'icon' => (string) ( $s['icon'] ?? $s['value'] ?? '' ) );
			default:
				return parent::props( $wt, $s );
		}
	}

	/**
	 * Deep-unwrap v4 `{$$type,value}` envelopes anywhere in a settings array.
	 * Known typed shapes: html-v3 (nests {content:{string}}), link (destination/
	 * isTargetBlank), url/string/boolean/number (scalar value).
	 */
	private function unwrap_deep( array $s ): array {
		$out = array();
		foreach ( $s as $k => $v ) {
			$out[ $k ] = $this->unwrap_value( $v );
		}
		return $out;
	}

	/**
	 * @param mixed $v
	 * @return mixed
	 */
	private function unwrap_value( $v ) {
		if ( ! is_array( $v ) ) {
			return $v;
		}
		if ( isset( $v['$$type'] ) && array_key_exists( 'value', $v ) ) {
			$t = $v['$$type'];
			$x = $v['value'];
			switch ( $t ) {
				case 'html-v3':
					return $this->unwrap_value( $x['content'] ?? $x );
				case 'link':
					return $this->unwrap_link( $x );
				case 'classes':
					return $x;
				default:
					return $this->unwrap_value( $x );
			}
		}
		return array_map( array( $this, 'unwrap_value' ), $v );
	}

	/**
	 * @param mixed $x
	 */
	private function unwrap_link( $x ): array {
		if ( ! is_array( $x ) ) {
			return array();
		}
		$dest = $x['destination'] ?? $x['href'] ?? $x['url'] ?? '';
		if ( is_array( $dest ) && isset( $dest['$$type'] ) ) {
			$dest = $dest['value'] ?? '';
		}
		return array_filter(
			array(
				'url'    => (string) $dest,
				'target' => (bool) ( $this->unwrap_value( $x['isTargetBlank'] ?? $x['is_external'] ?? false ) ) ? '_blank' : '',
			)
		);
	}

	/** Unwrap v4 `{$$type:..., value:...}` envelopes in a props array. */
	private function unwrap_props( array $s ): array {
		$out = array();
		foreach ( (array) ( $s['props'] ?? array() ) as $key => $def ) {
			if ( is_array( $def ) && array_key_exists( 'value', $def ) ) {
				$out[ $key ] = $def['value'];
			}
		}
		return $out;
	}
}
