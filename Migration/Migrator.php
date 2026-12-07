<?php
/**
 * Orchestrates conversion with explicit state transitions and batching.
 * The source post is never modified by migrate(); cutover is a separate step.
 */

namespace Sanestly\Migration;

final class Migrator {

	private Converter $converter;

	public function __construct( ?Converter $converter = null ) {
		$this->converter = $converter ?? new Converter();
	}

	/**
	 * Migrate a single source post. Duplicate-first: writes a *-g target.
	 *
	 * Targets are drafts by default - nothing goes live until cutover, per
	 * the readme contract. $publish is an explicit opt-in (CLI --publish)
	 * for QA tooling that must render the target publicly.
	 *
	 * @return array{status:string,target_id?:int,unmapped:array,error?:string}
	 */
	public function migrate( int $source_id, bool $publish = false ): array {
		$raw = get_post_meta( $source_id, '_elementor_data', true );
		if ( ! $raw ) {
			return array(
				'status' => 'error',
				'unmapped' => array(),
				'error' => 'no _elementor_data',
			);
		}
		MigrationStore::update( $source_id, array( 'status' => MigrationStore::MIGRATING ) );
		try {
			$conv = $this->converter->convert( $source_id, $publish );
		} catch ( \Throwable $e ) {
			MigrationStore::update(
				$source_id,
				array(
					'status' => MigrationStore::QA_FAILED,
					'error' => $e->getMessage(),
				)
			);
			return array(
				'status' => 'error',
				'unmapped' => array(),
				'error' => $e->getMessage(),
			);
		}
		$rec = MigrationStore::record_conversion( $source_id, $conv );
		return array(
			'status'    => $rec['status'],
			'target_id' => (int) $conv['target_id'],
			'flavor'    => $conv['flavor'],
			'unmapped'  => $conv['unmapped'],
			'stats'     => $conv['stats'],
		);
	}

	/**
	 * Chunked batch migration. Processes at most $limit sources per call so
	 * large sites never run in one request. Idempotent + resumable.
	 *
	 * @param int[] $ids     eligible source post ids (caller-filtered)
	 * @param int   $offset  resume offset
	 * @param int   $limit   chunk size
	 * @return array{done:int,total:int,next_offset:int,results:array}
	 */
	public function migrate_batch( array $ids, int $offset = 0, int $limit = 5 ): array {
		$slice   = array_slice( $ids, $offset, $limit );
		$results = array();
		foreach ( $slice as $id ) {
			$results[ (int) $id ] = $this->migrate( (int) $id );
		}
		return array(
			'done'        => $offset + count( $slice ),
			'total'       => count( $ids ),
			'next_offset' => $offset + count( $slice ),
			'results'     => $results,
		);
	}

	/**
	 * IDs eligible for safe bulk migration: have _elementor_data and are in a
	 * state that awaits migration. Already-processed records (migrated,
	 * verified, cutover-ready, completed, in-flight, needs-review) are NOT
	 * re-included by default - passing true is an explicit opt-in retry, and
	 * target reuse keeps retry idempotent.
	 */
	public function eligible_ids( bool $include_processed = false ): array {
		$ids = get_posts(
			array(
				'post_type' => 'any',
				'post_status' => 'any',
				'posts_per_page' => -1,
				'fields' => 'ids',
				'meta_query' => array(
					array(
						'key' => '_elementor_data',
						'compare' => 'EXISTS',
					),
				),
			)
		);
		if ( $include_processed ) {
			return array_map( 'intval', $ids );
		}
		$pending = array(
			MigrationStore::NOT_STARTED,
			MigrationStore::SCANNED,
			MigrationStore::READY,
			MigrationStore::QA_FAILED,
		);
		return array_values(
			array_filter(
				array_map( 'intval', $ids ),
				static function ( int $id ) use ( $pending ): bool {
					return in_array( MigrationStore::status( $id ), $pending, true );
				}
			)
		);
	}
}
