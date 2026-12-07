<?php
/**
 * Persistent migration record model.
 *
 * Every migrated Elementor post gets a record stored in post meta
 * `_sanestly_migration` keyed on the SOURCE post id. WordPress revisions
 * already preserve source content, so we store pointers and outcomes, not
 * duplicated content.
 *
 * Statuses are explicit, never inferred from unrelated metadata.
 */

namespace Sanestly\Migration;

final class MigrationStore {

	public const META_KEY = '_sanestly_migration';

	// Explicit state model.
	public const NOT_STARTED      = 'not_started';
	public const SCANNED          = 'scanned';
	public const READY            = 'ready';
	public const MIGRATING        = 'migrating';
	public const MIGRATED         = 'migrated';
	public const QA_FAILED        = 'qa_failed';
	public const REVIEW_REQUIRED  = 'review_required';
	public const VERIFIED         = 'verified';
	public const CUTOVER_READY    = 'cutover_ready';
	public const COMPLETED        = 'completed';

	private const ALLOWED = array(
		self::NOT_STARTED,
		self::SCANNED,
		self::READY,
		self::MIGRATING,
		self::MIGRATED,
		self::QA_FAILED,
		self::REVIEW_REQUIRED,
		self::VERIFIED,
		self::CUTOVER_READY,
		self::COMPLETED,
	);

	/** @return array<string,mixed>|null */
	public static function get( int $source_id ): ?array {
		$r = get_post_meta( $source_id, self::META_KEY, true );
		return is_array( $r ) ? $r : null;
	}

	public static function status( int $source_id ): string {
		$r = self::get( $source_id );
		return $r['status'] ?? self::NOT_STARTED;
	}

	/** Create or merge a migration record. */
	public static function update( int $source_id, array $fields ): array {
		$rec         = self::get( $source_id ) ?? array(
			'migration_id'     => wp_generate_uuid4(),
			'source_id'        => $source_id,
			'status'           => self::NOT_STARTED,
			'created_at'       => time(),
			'plugin_version'   => defined( 'SANESTLY_VERSION' ) ? SANESTLY_VERSION : '0',
		);
		if ( isset( $fields['status'] ) && ! in_array( $fields['status'], self::ALLOWED, true ) ) {
			unset( $fields['status'] ); // never persist an unknown status.
		}
		$rec['updated_at'] = time();
		$rec               = array_merge( $rec, $fields );
		update_post_meta( $source_id, self::META_KEY, $rec );
		return $rec;
	}

	/** Record the conversion outcome. */
	public static function record_conversion( int $source_id, array $conv ): array {
		$unmapped  = (array) ( $conv['unmapped'] ?? array() );
		$pro       = (array) ( $conv['pro_widgets'] ?? array() );
		$degraded  = (int) ( $conv['stats']['degraded'] ?? 0 );
		$sanitized = (array) ( $conv['sanitized'] ?? array() );
		$reasons   = array();
		if ( $unmapped ) {
			$reasons['unmapped'] = $unmapped;
		}
		if ( $pro ) {
			$reasons['pro_widgets'] = $pro;
		}
		if ( $degraded ) {
			$reasons['degraded'] = $degraded;
		}
		if ( $sanitized ) {
			$reasons['sanitized_html'] = $sanitized;
		}
		// Any review evidence blocks the fully-migrated state: unmapped,
		// Elementor Pro usage, stripped unsafe markup, or degraded
		// conversions all need human review.
		$status = $reasons ? self::REVIEW_REQUIRED : self::MIGRATED;
		// A live cutover stays completed: re-migration may refresh the target,
		// but the source already serves migrated content and its rollback
		// snapshot is still authoritative. Never silently downgrade a
		// completed cutover - that would hide the Rollback action and erase
		// the live-state history without an explicit user action.
		if ( get_post_meta( $source_id, '_sanestly_cutover', true ) ) {
			$status = self::COMPLETED;
		}
		return self::update(
			$source_id,
			array(
				'status'           => $status,
				'target_id'        => (int) $conv['target_id'],
				'migrated_at'      => time(),
				'source_checksum'  => md5( (string) get_post_meta( $source_id, '_elementor_data', true ) ),
				'elementor_version' => (string) get_post_meta( $source_id, '_elementor_version', true ),
				'flavor'           => (string) ( $conv['flavor'] ?? '' ),
				'unmapped'         => $unmapped,
				'pro_widgets'      => $pro,
				'sanitized'        => $sanitized,
				'review_reasons'   => $reasons,
				'stats'            => (array) ( $conv['stats'] ?? array() ),
			)
		);
	}

	/**
	 * Human acknowledge of a review-required migration: REVIEW_REQUIRED -> VERIFIED.
	 * Review evidence (review_reasons) is kept - the site verdict stays
	 * SAFE_AFTER_REVIEW, this only unblocks the explicit cutover action.
	 * Idempotent on VERIFIED records; refuses any other state.
	 *
	 * @return array{ok:bool,error?:string}
	 */
	public static function mark_reviewed( int $source_id ): array {
		$status = self::status( $source_id );
		if ( self::VERIFIED === $status ) {
			return array( 'ok' => true );
		}
		if ( self::REVIEW_REQUIRED !== $status ) {
			return array(
				'ok'    => false,
				'error' => 'migration not in a reviewable state (' . $status . ')',
			);
		}
		self::update(
			$source_id,
			array(
				'status'      => self::VERIFIED,
				'reviewed_at' => time(),
				'reviewed_by' => get_current_user_id(),
			)
		);
		return array( 'ok' => true );
	}

	/** List all source posts with a migration record. */
	public static function all(): array {
		$ids = get_posts(
			array(
				'post_type' => 'any',
				'post_status' => 'any',
				'posts_per_page' => -1,
				'fields' => 'ids',
				'meta_query' => array(
					array(
						'key' => self::META_KEY,
						'compare' => 'EXISTS',
					),
				),
			)
		);
		$out = array();
		foreach ( $ids as $id ) {
			$rec = self::get( (int) $id );
			if ( $rec ) {
				$out[ (int) $id ] = $rec;
			}
		}
		return $out;
	}

	/** Forget the record (target deletion is the caller's choice). */
	public static function delete( int $source_id ): void {
		delete_post_meta( $source_id, self::META_KEY );
	}
}
