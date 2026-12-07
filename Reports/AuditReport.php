<?php
/**
 * Renders the Phase 0B audit output (text form, e.g. for WP-CLI/admin).
 */

namespace Sanestly\Reports;

final class AuditReport {

	private array $scan;

	public function __construct( array $scan ) {
		$this->scan = $scan;
	}

	public function to_text(): string {
		$s = $this->scan;
		$o = array();
		$o[] = 'SANESTLY MIGRATION AUDIT';
		$o[] = '';
		$o[] = 'WordPress: ' . $s['environment']['wp'];
		$o[] = 'Elementor: ' . $s['environment']['elementor'];
		$o[] = 'Elementor Pro: ' . ( $s['environment']['elementor_pro'] ? 'yes' : 'no' );
		$o[] = 'Theme: ' . $s['environment']['theme'];
		$o[] = 'Architecture: ' . $s['architecture'];
		$o[] = '';
		$o[] = 'Elementor pages: ' . $s['pages'];
		foreach ( $s['templates'] as $type => $n ) {
			if ( $n > 0 ) {
				$o[] = ucfirst( $type ) . ' templates: ' . $n;
			}
		}
		$o[] = '';
		$o[] = 'Widgets: ' . $s['widgets_total'] . ' instances / ' . $s['widgets_unique'] . ' unique types';
		$o[] = '  Core Elementor: ' . ( $s['origins']['core'] + $s['origins']['core-v4'] );
		$o[] = '  Elementor Pro: ' . $s['origins']['pro'];
		$o[] = '  Third-party: ' . $s['origins']['third-party'];
		$o[] = '';
		$o[] = 'By support tier:';
		foreach ( $s['by_support'] as $tier => $n ) {
			$o[] = sprintf( '  %-22s %d', $tier . ':', $n );
		}
		$o[] = '';
		$o[] = 'Widget breakdown:';
		foreach ( $s['widgets'] as $wt => $w ) {
			$o[] = sprintf( '  %-28s x%-4d %-22s %s', $wt, $w['count'], $w['support'], $w['origin'] );
		}
		$o[] = '';
		$o[] = 'Elementor dependencies:';
		$o[] = '  Dynamic tags: ' . $s['dependencies']['dynamic_tags'];
		$o[] = '  Custom CSS elements: ' . $s['dependencies']['custom_css'];
		$o[] = '  Global widgets: ' . $s['dependencies']['global_widgets'];
		$o[] = '  Elements w/ responsive overrides: ' . $s['dependencies']['responsive_overrides'];
		$o[] = '';
		$o[] = 'Migration Readiness Score: ' . $s['readiness']['score'] . '%';
		foreach ( $s['readiness']['notes'] ?? array() as $note ) {
			$o[] = '  - ' . $note;
		}
		return implode( "\n", $o );
	}
}
