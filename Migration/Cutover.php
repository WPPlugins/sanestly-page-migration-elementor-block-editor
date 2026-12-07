<?php
/**
 * Cutover + rollback.
 *
 * Cutover copies the migrated Gutenberg content into the ORIGINAL post,
 * which means the live URL starts serving native blocks. The Elementor
 * metadata stays attached (as backup evidence); the pre-cutover content is
 * preserved by a WordPress revision captured automatically on update.
 *
 * Rollback restores that revision. Nothing is irreversible.
 */

namespace Sanestly\Migration;

final class Cutover {

	/** Cut the source post over to its migrated Gutenberg content. */
	public static function cutover( int $source_id ): array {
		$rec = MigrationStore::get( $source_id );
		if ( ! $rec || empty( $rec['target_id'] ) ) {
			return array(
				'ok' => false,
				'error' => 'no migrated target',
			);
		}
		if ( ! in_array( $rec['status'], array( MigrationStore::MIGRATED, MigrationStore::VERIFIED, MigrationStore::CUTOVER_READY ), true ) ) {
			return array(
				'ok' => false,
				'error' => 'migration not in a cutover-ready state (' . $rec['status'] . ')',
			);
		}
		$target  = (int) $rec['target_id'];
		$blocks  = get_post_field( 'post_content', $target );
		if ( '' === (string) $blocks ) {
			return array(
				'ok' => false,
				'error' => 'target has no content',
			);
		}

		// Capture a full pre-cutover snapshot and persist it BEFORE the
		// first mutation. Revisions don't help here: wp_save_post_revision
		// snapshots the NEW content, so we store the pre-cutover state
		// explicitly - content plus every field we touch. If the operation
		// fails midway, this record is the only recovery source.
		$tpl_meta     = get_post_meta( $source_id, '_wp_page_template', true );
		$cutover_meta = get_post_meta( $source_id, '_sanestly_cutover', true );
		$css_meta     = get_post_meta( $source_id, \Sanestly\Frontend::META_KEY, true );
		$pre_snapshot = array(
			'post_content'    => (string) get_post_field( 'post_content', $source_id ),
			// Distinguish "meta absent" from "meta was empty string".
			'has_page_tpl'    => metadata_exists( 'post', $source_id, '_wp_page_template' ),
			'page_tpl'        => is_string( $tpl_meta ) ? $tpl_meta : '',
			// The generated-CSS meta is copied from the target below; keep
			// the source's exact pre-cutover state so rollback can mirror it.
			'has_css'         => metadata_exists( 'post', $source_id, \Sanestly\Frontend::META_KEY ),
			'css'             => is_string( $css_meta ) ? $css_meta : '',
			// Rollback restores the exact pre-cutover migration status.
			'pre_status'      => (string) $rec['status'],
			'had_cutover'     => metadata_exists( 'post', $source_id, '_sanestly_cutover' ),
			'cutover_marker'  => is_string( $cutover_meta ) ? $cutover_meta : '',
			'attempted_at'    => time(),
		);
		MigrationStore::update(
			$source_id,
			array(
				'pre_content'    => $pre_snapshot['post_content'],
				'pre_snapshot'   => $pre_snapshot,
				'cutover_state'  => 'in_progress',
			)
		);

		// If the post's page template is no longer registered (e.g. Elementor
		// was already deactivated), wp_update_post() fails with
		// "Invalid page template". Remove it - the snapshot preserves it.
		$tpl         = (string) $tpl_meta;
		$removed_tpl = false;
		if ( '' !== $tpl && 'default' !== $tpl && ! array_key_exists( $tpl, wp_get_theme()->get_page_templates( get_post( $source_id ) ) ) ) {
			delete_post_meta( $source_id, '_wp_page_template' );
			$removed_tpl = true;
		}

		$ok = wp_update_post(
			array(
				'ID' => $source_id,
				'post_content' => $blocks,
			),
			true
		);
		if ( is_wp_error( $ok ) ) {
			// Nothing but the template meta was touched - put it back so a
			// failed cutover leaves zero user-data changes.
			$restore_note = '';
			if ( $removed_tpl && ! update_post_meta( $source_id, '_wp_page_template', (string) $pre_snapshot['page_tpl'] ) && ! metadata_exists( 'post', $source_id, '_wp_page_template' ) ) {
				$restore_note = ' (page template restore failed - original value preserved in pre_snapshot)';
			}
			MigrationStore::update(
				$source_id,
				array( 'cutover_state' => 'failed' )
			);
			return array(
				'ok' => false,
				'error' => $ok->get_error_message() . $restore_note,
			);
		}
		update_post_meta( $source_id, '_sanestly_cutover', 1 );

		// The generated-CSS meta lives on the migration target (Converter),
		// but after cutover the live URL renders the SOURCE post - the meta
		// must follow the content or the page loses all generated
		// responsive/hide-on-device rules. Mirror the target state exactly:
		// present and non-empty copies over, absent or empty deletes any
		// stale value. The pre-cutover state is snapshotted above and
		// restored by rollback().
		$target_css = get_post_meta( $target, \Sanestly\Frontend::META_KEY, true );
		if ( is_string( $target_css ) && '' !== trim( $target_css ) ) {
			update_post_meta( $source_id, \Sanestly\Frontend::META_KEY, $target_css );
		} else {
			delete_post_meta( $source_id, \Sanestly\Frontend::META_KEY );
		}

		MigrationStore::update(
			$source_id,
			array(
				'status'        => MigrationStore::COMPLETED,
				'cutover_at'    => time(),
				'cutover_state' => 'completed',
			)
		);
		return array( 'ok' => true );
	}

	/** Undo a cutover: restore the pre-cutover snapshot of the source post. */
	public static function rollback( int $source_id ): array {
		$rec = MigrationStore::get( $source_id );
		if ( ! $rec ) {
			return array(
				'ok' => false,
				'error' => 'no migration record',
			);
		}
		// Restore the exact pre-cutover content we captured.
		$snap    = is_array( $rec['pre_snapshot'] ?? null ) ? $rec['pre_snapshot'] : array();
		$content = array_key_exists( 'post_content', $snap )
			? (string) $snap['post_content']
			: (string) ( $rec['pre_content'] ?? '' );

		// If the source still carries an unregistered template (e.g. Elementor
		// was deactivated), wp_update_post() would fail - neutralize it first,
		// exactly like cutover does. The snapshot already preserves the
		// original state; restore the meta immediately if the update fails.
		$tpl_meta    = get_post_meta( $source_id, '_wp_page_template', true );
		$tpl         = (string) $tpl_meta;
		$removed_tpl = false;
		if ( '' !== $tpl && 'default' !== $tpl && ! array_key_exists( $tpl, wp_get_theme()->get_page_templates( get_post( $source_id ) ) ) ) {
			delete_post_meta( $source_id, '_wp_page_template' );
			$removed_tpl = true;
		}

		$ok = wp_update_post(
			array(
				'ID' => $source_id,
				'post_content' => $content,
			),
			true
		);
		if ( is_wp_error( $ok ) ) {
			// Failed rollbacks claim nothing: restore the meta we removed
			// and keep status, marker and snapshot exactly as they were.
			if ( $removed_tpl ) {
				update_post_meta( $source_id, '_wp_page_template', $tpl );
			}
			return array(
				'ok' => false,
				'error' => $ok->get_error_message(),
			);
		}

		// Restore the original _wp_page_template state exactly - presence and value.
		if ( array_key_exists( 'has_page_tpl', $snap ) ) {
			if ( $snap['has_page_tpl'] ) {
				update_post_meta( $source_id, '_wp_page_template', (string) ( $snap['page_tpl'] ?? '' ) );
			} else {
				delete_post_meta( $source_id, '_wp_page_template' );
			}
		}

		// Restore the pre-cutover marker state exactly. The snapshot is kept
		// in the record for audit/recovery - re-cutover overwrites it.
		if ( array_key_exists( 'had_cutover', $snap ) && $snap['had_cutover'] ) {
			update_post_meta( $source_id, '_sanestly_cutover', (string) ( $snap['cutover_marker'] ?? '1' ) );
		} else {
			delete_post_meta( $source_id, '_sanestly_cutover' );
		}

		// Mirror the generated-CSS meta back to its pre-cutover state:
		// the value the source had is restored, a value cutover copied in
		// is removed. Legacy snapshots predate has_css - the source never
		// received the meta under the old code, so nothing is lost by
		// skipping the restore there.
		if ( array_key_exists( 'has_css', $snap ) ) {
			if ( $snap['has_css'] ) {
				update_post_meta( $source_id, \Sanestly\Frontend::META_KEY, (string) ( $snap['css'] ?? '' ) );
			} else {
				delete_post_meta( $source_id, \Sanestly\Frontend::META_KEY );
			}
		}

		// Restore the status the source had before cutover. Legacy snapshots
		// predate pre_status and fall back to MIGRATED.
		$restore_status = (string) ( $snap['pre_status'] ?? '' );
		if ( ! in_array( $restore_status, array( MigrationStore::MIGRATED, MigrationStore::VERIFIED, MigrationStore::CUTOVER_READY ), true ) ) {
			$restore_status = MigrationStore::MIGRATED;
		}
		MigrationStore::update(
			$source_id,
			array(
				'status'        => $restore_status,
				'cutover_state' => 'rolled_back',
			)
		);
		return array( 'ok' => true );
	}

	/** Discard a migration entirely: trash the OWNED target, reset the record. */
	public static function discard( int $source_id ): array {
		$rec     = MigrationStore::get( $source_id );
		$trashed = 0;
		if ( $rec && ! empty( $rec['target_id'] ) ) {
			$target = (int) $rec['target_id'];
			// Never trash a post we cannot prove belongs to this source -
			// a corrupted record must not take a foreign post with it.
			if ( (int) get_post_meta( $target, '_sanestly_source_id', true ) === $source_id ) {
				wp_trash_post( $target );
				$trashed = $target;
			}
		}
		MigrationStore::delete( $source_id );
		return array(
			'ok'      => true,
			'trashed' => $trashed,
		);
	}
}
