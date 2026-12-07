<?php
/**
 * Read-only site scan: Elementor document inventory, widget census,
 * per-widget support classification, dependency counts, readiness score.
 */

namespace Sanestly\Scanner;

use Sanestly\Elementor\ElementTree;
use Sanestly\Elementor\WidgetClassifier;

final class SiteScanner {

	private ContentProvider $provider;

	public function __construct( ContentProvider $provider ) {
		$this->provider = $provider;
	}

	public function scan(): array {
		$env       = $this->provider->environment();
		$widgets   = array();  // widgetType => [count=>int,support=>,origin=>,pages=>set].
		$templates = array(
			'header' => 0,
			'footer' => 0,
			'popup' => 0,
			'single' => 0,
			'archive' => 0,
			'section' => 0,
			'page' => 0,
			'other' => 0,
		);
		$pages     = 0;
		$flavors   = array();
		$dep       = array(
			'dynamic_tags' => 0,
			'custom_css' => 0,
			'global_widgets' => 0,
			'responsive_overrides' => 0,
		);
		$per_page  = array();

		foreach ( $this->provider->documents() as $doc ) {
			$is_template = 'elementor_library' === $doc['post_type'] || '' !== $doc['template_type'];
			$type        = '' !== $doc['template_type'] ? $doc['template_type'] : 'other';
			if ( $is_template ) {
				$templates[ $type ] = ( $templates[ $type ] ?? 0 ) + 1;
			} else {
				$pages++;
			}

			$flavor            = ElementTree::flavor( $doc['data'] );
			$flavors[ $flavor ] = ( $flavors[ $flavor ] ?? 0 ) + 1;
			$page_widgets      = 0;

			foreach ( ElementTree::walk( $doc['data'] ) as $el ) {
				if ( 'widget' !== $el['elType'] ) {
					continue;
				}
				$wt = $el['widgetType'];
				$page_widgets++;
				if ( ! isset( $widgets[ $wt ] ) ) {
					$widgets[ $wt ] = array(
						'count'   => 0,
						'support' => WidgetClassifier::support( $wt ),
						'origin'  => WidgetClassifier::origin( $wt ),
						'pages'   => array(),
					);
				}
				$widgets[ $wt ]['count']++;
				$widgets[ $wt ]['pages'][ $doc['id'] ] = true;

				if ( 'global-widget' === $wt ) {
					$dep['global_widgets']++;
				}
				$dep['dynamic_tags']         += count( ElementTree::dynamic_tags( $el['settings'] ) );
				$dep['custom_css']           += ElementTree::has_custom_css( $el['settings'] ) ? 1 : 0;
				$dep['responsive_overrides'] += count( ElementTree::responsive_settings( $el['settings'] ) ) > 0 ? 1 : 0;
			}

			$per_page[] = array(
				'id' => $doc['id'],
				'title' => $doc['title'],
				'flavor' => $flavor,
				'widgets' => $page_widgets,
				'template' => $is_template ? $type : '',
			);
		}

		arsort( $widgets );
		$by_support = array_fill_keys(
			array( WidgetClassifier::SUPPORTED, WidgetClassifier::PARTIAL, WidgetClassifier::REPLACEMENT_REQUIRED, WidgetClassifier::UNSUPPORTED, WidgetClassifier::UNKNOWN ),
			0
		);
		$total_instances = 0;
		$origins         = array(
			'core' => 0,
			'core-v4' => 0,
			'pro' => 0,
			'third-party' => 0,
		);
		foreach ( $widgets as $wt => $w ) {
			$by_support[ $w['support'] ] += $w['count'];
			$origins[ $w['origin'] ]     += $w['count'];
			$total_instances             += $w['count'];
			$widgets[ $wt ]['page_count'] = count( $w['pages'] );
			unset( $widgets[ $wt ]['pages'] );
		}

		$score = ReadinessScore::calculate( $by_support, $total_instances, $dep );

		return array(
			'environment' => $env,
			'architecture' => $this->site_flavor( $flavors ),
			'pages' => $pages,
			'templates' => $templates,
			'widgets_total' => $total_instances,
			'widgets_unique' => count( $widgets ),
			'widgets' => $widgets,
			'by_support' => $by_support,
			'origins' => $origins,
			'dependencies' => $dep,
			'per_page' => $per_page,
			'readiness' => $score,
		);
	}

	private function site_flavor( array $flavors ): string {
		unset( $flavors['empty'] );
		if ( isset( $flavors['mixed'] ) || ( isset( $flavors['v3'] ) && isset( $flavors['v4'] ) ) ) {
			return 'MIXED V3 / V4';
		}
		if ( isset( $flavors['v4'] ) ) {
			return 'V4 ATOMIC';
		}
		return isset( $flavors['v3'] ) ? 'V3' : 'NO ELEMENTOR CONTENT';
	}
}
