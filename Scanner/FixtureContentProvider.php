<?php
/**
 * Fixture-backed provider for standalone tests (no WordPress required).
 * Fixture dir layout: <dir>/<name>.json each containing
 * {"title":..., "post_type":..., "template_type":..., "data":[...], "page_settings":{...}}
 * or a bare _elementor_data element array.
 */

namespace Sanestly\Scanner;

final class FixtureContentProvider implements ContentProvider {

	private string $dir;

	public function __construct( string $dir ) {
		$this->dir = $dir;
	}

	public function environment(): array {
		return array(
			'wp' => 'fixture',
			'elementor' => 'fixture',
			'elementor_pro' => false,
			'theme' => 'fixture',
		);
	}

	public function documents(): iterable {
		$files = glob( rtrim( $this->dir, '/' ) . '/*.json' );
		foreach ( ( $files ? $files : array() ) as $file ) {
			$json = json_decode( (string) file_get_contents( $file ), true );
			if ( ! is_array( $json ) ) {
				continue;
			}
			$is_document = isset( $json['data'] ) || isset( $json['post_type'] );
			yield array(
				'id'            => crc32( $file ) % 100000,
				'title'         => $is_document ? (string) ( $json['title'] ?? basename( $file ) ) : basename( $file ),
				'post_type'     => $is_document ? (string) ( $json['post_type'] ?? 'page' ) : 'page',
				'template_type' => $is_document ? (string) ( $json['template_type'] ?? '' ) : '',
				'data'          => $is_document ? (array) $json['data'] : $json,
				'page_settings' => $is_document ? (array) ( $json['page_settings'] ?? array() ) : array(),
				'edit_mode'     => 'builder',
			);
		}
	}
}
