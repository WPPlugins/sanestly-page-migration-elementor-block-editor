<?php
/**
 * Preliminary Migration Readiness Score.
 *
 * Weighted: supported widgets count full, partial half, replacement 0.25,
 * unsupported/unknown 0. Dependency signals reduce confidence slightly.
 * Conservative on purpose - UNKNOWN drags the score down rather than up.
 */

namespace Sanestly\Scanner;

use Sanestly\Elementor\WidgetClassifier;

final class ReadinessScore {

	public static function calculate( array $by_support, int $total, array $dep ): array {
		if ( $total <= 0 ) {
			return array(
				'score' => 0,
				'basis' => 'no widgets found',
			);
		}

		$weighted =
			$by_support[ WidgetClassifier::SUPPORTED ] * 1.0 +
			$by_support[ WidgetClassifier::PARTIAL ] * 0.5 +
			$by_support[ WidgetClassifier::REPLACEMENT_REQUIRED ] * 0.25 +
			$by_support[ WidgetClassifier::UNSUPPORTED ] * 0.0 +
			$by_support[ WidgetClassifier::UNKNOWN ] * 0.0;

		$score = (int) round( 100 * $weighted / $total );

		$notes = array();
		if ( $dep['dynamic_tags'] > 0 ) {
			$notes[] = $dep['dynamic_tags'] . ' dynamic tag refs';
			$score   = max( 0, $score - min( 10, $dep['dynamic_tags'] ) );
		}
		if ( $dep['custom_css'] > 0 ) {
			$notes[] = $dep['custom_css'] . ' elements with custom CSS';
			$score   = max( 0, $score - min( 10, intdiv( $dep['custom_css'], 2 ) ) );
		}
		if ( $dep['global_widgets'] > 0 ) {
			$notes[] = $dep['global_widgets'] . ' global widgets';
			$score   = max( 0, $score - 5 );
		}
		if ( $by_support[ WidgetClassifier::UNKNOWN ] > 0 ) {
			$notes[] = $by_support[ WidgetClassifier::UNKNOWN ] . ' UNKNOWN widget instances (score penalized)';
		}

		return array(
			'score' => $score,
			'notes' => $notes,
		);
	}
}
