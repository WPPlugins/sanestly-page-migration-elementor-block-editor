<?php
/**
 * WP-CLI commands: sanestly scan | convert <id> | depscan <id>
 */

namespace Sanestly;

use Sanestly\Elementor\Dependency\DependencyScanner;
use Sanestly\Migration\Converter;
use Sanestly\Migration\Cutover;
use Sanestly\Migration\MigrationStore;
use Sanestly\Migration\Migrator;
use Sanestly\Safety\Verdict;
use Sanestly\Reports\AuditReport;
use Sanestly\Scanner\SiteScanner;
use Sanestly\Scanner\WpContentProvider;
use WP_CLI;

final class Cli {

	public static function register(): void {
		WP_CLI::add_command( 'sanestly', array( self::class, 'dispatch' ) );
	}

	public static function dispatch( array $args, array $assoc ): void {
		$sub = $args[0] ?? 'scan';
		switch ( $sub ) {
			case 'scan':
				$scan = ( new SiteScanner( new WpContentProvider() ) )->scan();
				WP_CLI::log( ( new AuditReport( $scan ) )->to_text() );
				break;

			case 'convert':
				$id = (int) ( $args[1] ?? 0 );
				if ( ! $id ) {
					WP_CLI::error( 'usage: wp sanestly convert <post_id> [--publish]' );
				}
				$publish = isset( $assoc['publish'] );
				try {
					$r = ( new Converter() )->convert( $id, $publish );
				} catch ( \Throwable $e ) {
					WP_CLI::error( $e->getMessage() );
				}
				WP_CLI::log( wp_json_encode( $r ) );
				break;

			case 'depscan':
				$id = (int) ( $args[1] ?? 0 );
				$content = $id ? (string) get_post_field( 'post_content', $id ) : '';
				$hits = ( new DependencyScanner() )->scan_content( $content );
				$unsupported = substr_count( $content, 'SANESTLY:UNSUPPORTED' );
				WP_CLI::log(
					wp_json_encode(
						array(
							'post' => $id,
							'markers' => $hits,
							'unsupported_blocks' => $unsupported,
						)
					)
				);
				break;

			case 'migrate':
				$id = (int) ( $args[1] ?? 0 );
				$publish = isset( $assoc['publish'] );
				if ( $id ) {
					WP_CLI::log( wp_json_encode( ( new Migrator() )->migrate( $id, $publish ) ) );
					break;
				}
				$ids     = ( new Migrator() )->eligible_ids( isset( $assoc['all'] ) );
				$offset  = 0;
				$results = array();
				do {
					$chunk = ( new Migrator() )->migrate_batch( $ids, $offset, (int) ( $assoc['batch'] ?? 5 ) );
					$results += $chunk['results'];
					$offset   = $chunk['next_offset'];
				} while ( $offset < $chunk['total'] );
				WP_CLI::log(
					wp_json_encode(
						array(
							'migrated' => count( $results ),
							'results' => $results,
						)
					)
				);
				break;

			case 'cutover':
				$id = (int) ( $args[1] ?? 0 );
				WP_CLI::log( wp_json_encode( Cutover::cutover( $id ) ) );
				break;

			case 'mark-reviewed':
				$id = (int) ( $args[1] ?? 0 );
				if ( ! $id ) {
					WP_CLI::error( 'usage: wp sanestly mark-reviewed <post_id>' );
				}
				$r = MigrationStore::mark_reviewed( $id );
				if ( empty( $r['ok'] ) ) {
					WP_CLI::error( (string) ( $r['error'] ?? 'failed' ) );
				}
				WP_CLI::log( wp_json_encode( $r ) );
				break;

			case 'rollback':
				$id = (int) ( $args[1] ?? 0 );
				WP_CLI::log( wp_json_encode( Cutover::rollback( $id ) ) );
				break;

			case 'discard':
				$id = (int) ( $args[1] ?? 0 );
				WP_CLI::log( wp_json_encode( Cutover::discard( $id ) ) );
				break;

			case 'verdict':
				WP_CLI::log( wp_json_encode( Verdict::evaluate(), JSON_PRETTY_PRINT ) );
				break;

			case 'pages':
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
				foreach ( $ids as $id ) {
					WP_CLI::log( "$id\t" . get_post_field( 'post_name', $id ) . "\t" . get_the_title( $id ) );
				}
				break;

			default:
				WP_CLI::error( "unknown subcommand: $sub" );
		}
	}
}
