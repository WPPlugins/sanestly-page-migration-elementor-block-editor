<?php
/**
 * WordPress admin: menu, screens, and action endpoints.
 *
 * Every mutating endpoint requires manage_options + a nonce.
 * The admin is a thin shell over MigrationStore/Migrator/Verdict - no
 * business logic lives here.
 */

namespace Sanestly\Admin;

use Sanestly\Elementor\Dependency\DependencyScanner;
use Sanestly\Migration\Cutover;
use Sanestly\Migration\MigrationStore;
use Sanestly\Migration\Migrator;
use Sanestly\Safety\Verdict;
use Sanestly\Scanner\SiteScanner;
use Sanestly\Scanner\WpContentProvider;

final class Admin {

	private const SLUG = 'sanestly-migrate';
	private const SCREENS = array(
		'overview'      => 'Overview',
		'pages'         => 'Pages',
		'migration'     => 'Migration',
		'reports'       => 'Reports',
		'compatibility' => 'Compatibility',
		'tools'         => 'Tools',
		'settings'      => 'Settings',
		'help'          => 'Help',
	);

	public static function register(): void {
		add_action( 'admin_menu', array( self::class, 'menu' ) );
		add_action( 'admin_enqueue_scripts', array( self::class, 'assets' ) );
		add_action( 'admin_post_sanestly_scan', array( self::class, 'action_scan' ) );
		add_action( 'admin_post_sanestly_migrate', array( self::class, 'action_migrate' ) );
		add_action( 'admin_post_sanestly_migrate_batch', array( self::class, 'action_migrate_batch' ) );
		add_action( 'admin_post_sanestly_cutover', array( self::class, 'action_cutover' ) );
		add_action( 'admin_post_sanestly_mark_reviewed', array( self::class, 'action_mark_reviewed' ) );
		add_action( 'admin_post_sanestly_rollback', array( self::class, 'action_rollback' ) );
		add_action( 'admin_post_sanestly_discard', array( self::class, 'action_discard' ) );
	}

	public static function menu(): void {
		add_menu_page(
			'Sanestly Migrate',
			'Sanestly Migrate',
			'manage_options',
			self::SLUG,
			array( self::class, 'render' ),
			'dashicons-migrate',
			58
		);
		foreach ( self::SCREENS as $screen => $label ) {
			add_submenu_page( self::SLUG, $label, $label, 'manage_options', self::SLUG . '-' . $screen, array( self::class, 'render' ) );
		}
		// Hide the redundant top-level submenu entry (same slug as parent).
		remove_submenu_page( self::SLUG, self::SLUG );
	}

	public static function assets( string $hook ): void {
		if ( false === strpos( (string) $hook, self::SLUG ) ) {
			return;
		}
		$css = SANESTLY_DIR . '/Admin/assets/admin.css';
		if ( is_file( $css ) ) {
			wp_enqueue_style( 'sanestly-admin', plugins_url( 'Admin/assets/admin.css', SANESTLY_DIR . '/sanestly-page-migration-elementor-block-editor.php' ), array(), defined( 'SANESTLY_VERSION' ) ? SANESTLY_VERSION : '0' );
		}
	}

	public static function render(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'Forbidden' );
		}
		$screen = sanitize_key( (string) wp_unslash( $_GET['page'] ?? 'overview' ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only screen routing; mutations go through nonced admin-post actions.
		$screen = str_replace( self::SLUG . '-', '', $screen );
		if ( self::SLUG === $screen ) {
			$screen = 'overview';
		}
		if ( ! isset( self::SCREENS[ $screen ] ) ) {
			$screen = 'overview';
		}
		echo '<div class="wrap sanestly">';
		self::nav( $screen );
		$method = 'screen_' . $screen;
		self::$method();
		echo '</div>';
	}

	private static function nav( string $active ): void {
		echo '<h1 class="sanestly-title">Sanestly Migrate</h1><nav class="sanestly-nav">';
		foreach ( self::SCREENS as $slug => $label ) {
			$cls = $slug === $active ? ' is-active' : '';
			printf(
				'<a href="%s" class="sanestly-nav-link%s">%s</a>',
				esc_url( admin_url( 'admin.php?page=' . self::SLUG . '-' . $slug ) ),
				esc_attr( $cls ),
				esc_html( $label )
			);
		}
		echo '</nav>';
	}

	// ------------------------------------------------------------------
	// Actions
	// ------------------------------------------------------------------

	/**
	 * Verify capability and nonce for an admin-post action.
	 */
	private static function guard( string $action ): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'Forbidden' );
		}
		$nonce = isset( $_REQUEST['_sanestly_nonce'] ) ? sanitize_text_field( wp_unslash( (string) $_REQUEST['_sanestly_nonce'] ) ) : '';
		if ( ! wp_verify_nonce( $nonce, $action ) ) {
			wp_die( 'Nonce verification failed', '', array( 'response' => 403 ) );
		}
	}

	private static function back( string $screen = 'pages', array $extra = array() ): void {
		wp_safe_redirect( admin_url( 'admin.php?page=' . self::SLUG . '-' . $screen . '&' . http_build_query( $extra ) ) );
		exit;
	}

	public static function action_scan(): void {
		self::guard( 'sanestly_scan' );
		// Scan = mark every Elementor post as SCANNED (no content writes).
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
			if ( MigrationStore::NOT_STARTED === MigrationStore::status( (int) $id ) ) {
				MigrationStore::update( (int) $id, array( 'status' => MigrationStore::SCANNED ) );
			}
		}
		self::back( 'overview', array( 'scanned' => count( $ids ) ) );
	}

	public static function action_migrate(): void {
		self::guard( 'sanestly_migrate' );
		$id = absint( wp_unslash( $_GET['id'] ?? 0 ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- nonce verified in guard() above.
		if ( $id ) {
			( new Migrator() )->migrate( $id );
		}
		self::back( 'pages', array( 'migrated' => $id ) );
	}

	public static function action_migrate_batch(): void {
		self::guard( 'sanestly_migrate_batch' );
		$offset  = absint( wp_unslash( $_GET['offset'] ?? 0 ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- nonce verified in guard() above.
		$limit   = min( 10, max( 1, absint( wp_unslash( $_GET['limit'] ?? 5 ) ) ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- nonce verified in guard() above.
		$ids     = ( new Migrator() )->eligible_ids();
		$chunk   = ( new Migrator() )->migrate_batch( $ids, $offset, $limit );
		if ( $chunk['done'] < $chunk['total'] ) {
			self::back(
				'migration',
				array(
					'offset' => $chunk['next_offset'],
					'limit' => $limit,
					'continuing' => 1,
				)
			);
		}
		self::back(
			'migration',
			array(
				'done' => $chunk['done'],
				'total' => $chunk['total'],
			)
		);
	}

	public static function action_cutover(): void {
		self::guard( 'sanestly_cutover' );
		$id = absint( wp_unslash( $_GET['id'] ?? 0 ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- nonce verified in guard() above.
		$r  = $id ? Cutover::cutover( $id ) : array(
			'ok' => false,
			'error' => 'no id',
		);
		self::back(
			'pages',
			array(
				'cutover' => $r['ok'] ? $id : 0,
				'err' => $r['error'] ?? '',
			)
		);
	}

	public static function action_mark_reviewed(): void {
		self::guard( 'sanestly_mark_reviewed' );
		$id = absint( wp_unslash( $_GET['id'] ?? 0 ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- nonce verified in guard() above.
		$r  = $id ? MigrationStore::mark_reviewed( $id ) : array(
			'ok' => false,
			'error' => 'no id',
		);
		self::back(
			'pages',
			array(
				'reviewed' => $r['ok'] ? $id : 0,
				'err' => $r['error'] ?? '',
			)
		);
	}

	public static function action_rollback(): void {
		self::guard( 'sanestly_rollback' );
		$id = absint( wp_unslash( $_GET['id'] ?? 0 ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- nonce verified in guard() above.
		if ( $id ) {
			Cutover::rollback( $id );
		}
		self::back( 'pages', array( 'rolledback' => $id ) );
	}

	public static function action_discard(): void {
		self::guard( 'sanestly_discard' );
		$id = absint( wp_unslash( $_GET['id'] ?? 0 ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- nonce verified in guard() above.
		if ( $id ) {
			Cutover::discard( $id );
		}
		self::back( 'pages', array( 'discarded' => $id ) );
	}

	// ------------------------------------------------------------------
	// Screens
	// ------------------------------------------------------------------

	/**
	 * Render a status badge chip.
	 */
	private static function badge( string $label, string $tone ): string {
		return '<span class="sn-badge sn-' . esc_attr( $tone ) . '">' . esc_html( $label ) . '</span>';
	}

	/** Human-readable summary of why a record needs review. */
	private static function reasons( ?array $rec ): string {
		if ( ! $rec ) {
			return '-';
		}
		$bits = array();
		$pro  = (array) ( $rec['pro_widgets'] ?? array() );
		$unm  = (array) ( $rec['unmapped'] ?? array() );
		if ( $pro ) {
			$bits[] = 'Elementor Pro: ' . implode( ', ', $pro );
		}
		if ( $unm ) {
			$bits[] = 'unmapped: ' . implode( ', ', $unm );
		}
		$san = (array) ( $rec['sanitized'] ?? array() );
		if ( $san ) {
			$bits[] = 'stripped unsafe markup: ' . implode( ', ', $san );
		}
		$deg = (int) ( $rec['stats']['degraded'] ?? 0 );
		if ( $deg ) {
			$bits[] = 'degraded x' . $deg;
		}
		$css_dropped = (int) ( $rec['stats']['css_dropped'] ?? 0 );
		if ( $css_dropped ) {
			$bits[] = 'dropped unsafe CSS x' . $css_dropped;
		}
		return $bits ? implode( '; ', $bits ) : '-';
	}

	private static function status_badge( string $status ): string {
		switch ( $status ) {
			case MigrationStore::COMPLETED:
				return self::badge( 'Completed', 'ok' );
			case MigrationStore::CUTOVER_READY:
				return self::badge( 'Ready to Cutover', 'ok' );
			case MigrationStore::VERIFIED:
				return self::badge( 'Verified', 'ok' );
			case MigrationStore::MIGRATED:
				return self::badge( 'Migrated', 'ok' );
			case MigrationStore::MIGRATING:
				return self::badge( 'Migrating', 'info' );
			case MigrationStore::REVIEW_REQUIRED:
				return self::badge( 'Needs Review', 'warn' );
			case MigrationStore::QA_FAILED:
				return self::badge( 'QA Failed', 'bad' );
			case MigrationStore::SCANNED:
				return self::badge( 'Scanned', 'info' );
			case MigrationStore::READY:
				return self::badge( 'Ready', 'info' );
			default:
				return self::badge( 'Not Started', 'muted' );
		}
	}

	private static function screen_overview(): void {
		$scan    = ( new SiteScanner( new WpContentProvider() ) )->scan();
		$verdict = Verdict::evaluate();
		$records = MigrationStore::all();
		$by_status = array();
		foreach ( $records as $r ) {
			$by_status[ $r['status'] ] = ( $by_status[ $r['status'] ] ?? 0 ) + 1;
		}
		$pages = (int) ( $scan['pages'] ?? 0 ) + array_sum( (array) ( $scan['templates'] ?? array() ) );
		$ready = ( $by_status[ MigrationStore::SCANNED ] ?? 0 ) + ( $by_status[ MigrationStore::READY ] ?? 0 );
		$migrated = ( $by_status[ MigrationStore::MIGRATED ] ?? 0 ) + ( $by_status[ MigrationStore::VERIFIED ] ?? 0 ) + ( $by_status[ MigrationStore::COMPLETED ] ?? 0 );
		$review = $by_status[ MigrationStore::REVIEW_REQUIRED ] ?? 0;

		echo '<div class="sn-cards">';
		printf(
			'<div class="sn-card"><div class="sn-card-label">Elementor</div><div class="sn-card-val">%s</div><div class="sn-card-sub">%s · %s</div></div>',
			esc_html( (string) ( $scan['environment']['elementor'] ?? 'not detected' ) ),
			esc_html( ! empty( $scan['environment']['elementor_pro'] ) ? 'Pro active' : 'Free' ),
			esc_html( (string) ( $scan['environment']['theme'] ?? '' ) )
		);
		printf( '<div class="sn-card"><div class="sn-card-label">Pages</div><div class="sn-card-val">%d</div><div class="sn-card-sub">Elementor posts</div></div>', (int) $pages );
		printf( '<div class="sn-card"><div class="sn-card-label">Migrated</div><div class="sn-card-val">%d</div><div class="sn-card-sub">of %d</div></div>', (int) $migrated, (int) $pages );
		printf( '<div class="sn-card"><div class="sn-card-label">Needs Review</div><div class="sn-card-val sn-warn">%d</div><div class="sn-card-sub">unsupported widgets</div></div>', (int) $review );
		printf(
			'<div class="sn-card"><div class="sn-card-label">Removal Verdict</div><div class="sn-card-val">%s</div><div class="sn-card-sub">%d remaining deps</div></div>',
			esc_html( (string) $verdict['verdict'] ),
			count( (array) $verdict['missing_targets'] ) + count( (array) $verdict['targets_unsupported'] )
		);
		echo '</div>';

		echo '<p>';
		printf(
			'<a class="button button-primary" href="%s">Scan Elementor Site</a>',
			esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=sanestly_scan' ), 'sanestly_scan', '_sanestly_nonce' ) )
		);
		printf( ' <a class="button" href="%s">Review Migration Plan</a>', esc_url( admin_url( 'admin.php?page=' . self::SLUG . '-migration' ) ) );
		echo '</p>';

		if ( $scan['widgets'] ?? array() ) {
			echo '<h2>Widget inventory</h2><table class="widefat striped sn-table"><thead><tr><th>Widget</th><th>Instances</th><th>Support</th><th>Origin</th></tr></thead><tbody>';
			foreach ( (array) $scan['widgets'] as $name => $w ) {
				printf(
					'<tr><td>%s</td><td>%d</td><td>%s</td><td>%s</td></tr>',
					esc_html( (string) $name ),
					(int) ( $w['count'] ?? 0 ),
					esc_html( (string) ( $w['support'] ?? '' ) ),
					esc_html( (string) ( $w['origin'] ?? '' ) )
				);
			}
			echo '</tbody></table>';
		}
	}

	private static function screen_pages(): void {
		$records = MigrationStore::all();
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
		echo '<table class="widefat striped sn-table"><thead><tr><th>Page</th><th>Type</th><th>Migration</th><th>Target</th><th>Review reasons</th><th>Actions</th></tr></thead><tbody>';
		foreach ( $ids as $id ) {
			$rec    = $records[ (int) $id ] ?? null;
			$status = $rec['status'] ?? MigrationStore::NOT_STARTED;
			$target = (int) ( $rec['target_id'] ?? 0 );
			$tt     = (string) get_post_meta( $id, '_elementor_template_type', true );
			printf(
				'<tr><td><strong>%s</strong></td><td>%s</td><td>%s</td><td>%s</td><td>%s</td><td class="sn-actions">',
				esc_html( get_the_title( $id ) ),
				esc_html( '' !== $tt ? $tt : get_post_type( $id ) ),
				self::status_badge( $status ), // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- pre-escaped badge HTML.
				$target ? '<a href="' . esc_url( (string) get_edit_post_link( $target ) ) . '">#' . $target . '</a>' : '-', // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- URL escaped, id is int.
				esc_html( self::reasons( $rec ) )
			);

			// Actions: migrate / cutover / rollback / discard, each nonce'd.
			$base = admin_url( 'admin-post.php' );
			if ( in_array( $status, array( MigrationStore::NOT_STARTED, MigrationStore::SCANNED, MigrationStore::QA_FAILED ), true ) ) {
				printf( '<a href="%s">Migrate</a> ', esc_url( wp_nonce_url( $base . '?action=sanestly_migrate&id=' . $id, 'sanestly_migrate', '_sanestly_nonce' ) ) );
			}
			if ( MigrationStore::REVIEW_REQUIRED === $status ) {
				printf( '<a href="%s">Mark Reviewed</a> ', esc_url( wp_nonce_url( $base . '?action=sanestly_mark_reviewed&id=' . $id, 'sanestly_mark_reviewed', '_sanestly_nonce' ) ) );
			}
			if ( in_array( $status, array( MigrationStore::MIGRATED, MigrationStore::VERIFIED, MigrationStore::CUTOVER_READY ), true ) ) {
				printf( '<a href="%s" class="sn-cutover">Cutover</a> ', esc_url( wp_nonce_url( $base . '?action=sanestly_cutover&id=' . $id, 'sanestly_cutover', '_sanestly_nonce' ) ) );
				printf( '<a href="%s">Discard</a> ', esc_url( wp_nonce_url( $base . '?action=sanestly_discard&id=' . $id, 'sanestly_discard', '_sanestly_nonce' ) ) );
			}
			if ( MigrationStore::COMPLETED === $status ) {
				printf( '<a href="%s">Rollback</a>', esc_url( wp_nonce_url( $base . '?action=sanestly_rollback&id=' . $id, 'sanestly_rollback', '_sanestly_nonce' ) ) );
			}
			echo '</td></tr>';
		}
		echo '</tbody></table>';
	}

	private static function screen_migration(): void {
		$records   = MigrationStore::all();
		$eligible  = ( new Migrator() )->eligible_ids();
		$offset    = absint( wp_unslash( $_GET['offset'] ?? 0 ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only batch progress display.
		$done      = isset( $_GET['done'] ) ? absint( wp_unslash( $_GET['done'] ) ) : null; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only batch progress display.

		echo '<h2>Migration plan</h2>';
		printf(
			'<p><strong>%d</strong> Elementor pages detected, <strong>%d</strong> eligible for automatic migration.</p>',
			count( MigrationStore::all() ) + count( $eligible ),
			count( $eligible )
		);
		printf(
			'<p><a class="button button-primary" href="%s">Start bulk migration</a></p>',
			esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=sanestly_migrate_batch&offset=0&limit=5' ), 'sanestly_migrate_batch', '_sanestly_nonce' ) )
		);

		if ( isset( $_GET['continuing'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only batch progress display.
			printf(
				'<p>Migrating... %d done.</p><p><a class="button" href="%s">Continue batch</a></p>',
				(int) $offset,
				esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=sanestly_migrate_batch&offset=' . $offset . '&limit=5' ), 'sanestly_migrate_batch', '_sanestly_nonce' ) )
			);
		}
		if ( null !== $done ) {
			printf( '<p>Batch complete: %d of %d migrated.</p>', (int) $done, absint( wp_unslash( $_GET['total'] ?? 0 ) ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only batch progress display.
		}

		echo '<table class="widefat striped sn-table"><thead><tr><th>Page</th><th>Status</th><th>Review reasons</th></tr></thead><tbody>';
		foreach ( $records as $id => $r ) {
			printf(
				'<tr><td>%s</td><td>%s</td><td>%s</td></tr>',
				esc_html( get_the_title( $id ) ),
				self::status_badge( $r['status'] ), // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- pre-escaped badge HTML.
				esc_html( self::reasons( $r ) )
			);
		}
		echo '</tbody></table>';
	}

	private static function screen_reports(): void {
		$verdict = Verdict::evaluate();
		$records = MigrationStore::all();
		$by_status = array();
		foreach ( $records as $r ) {
			$by_status[ $r['status'] ] = ( $by_status[ $r['status'] ] ?? 0 ) + 1;
		}
		echo '<h2>Site migration report</h2><pre class="sn-report">';
		echo esc_html(
			sprintf(
				"SANESTLY MIGRATION REPORT\n\nPages                 %d\nMigrated              %d\nNeeds review          %d\nCompleted             %d\n\nRemaining Elementor\ndependencies            %d\n\nSAFE REMOVAL\n\n%s\n",
				count( $records ),
				( $by_status[ MigrationStore::MIGRATED ] ?? 0 ) + ( $by_status[ MigrationStore::VERIFIED ] ?? 0 ),
				$by_status[ MigrationStore::REVIEW_REQUIRED ] ?? 0,
				$by_status[ MigrationStore::COMPLETED ] ?? 0,
				count( (array) $verdict['missing_targets'] ) + count( (array) $verdict['targets_unsupported'] ) + count( (array) $verdict['unmigrated_library'] ),
				$verdict['verdict']
			)
		);
		echo '</pre>';
	}

	private static function screen_compatibility(): void {
		$scan = ( new SiteScanner( new WpContentProvider() ) )->scan();
		echo '<h2>Widget compatibility</h2>';
		foreach ( array(
			'core' => 'Elementor Core',
			'core-v4' => 'Elementor v4 Atomic',
			'pro' => 'Elementor Pro',
			'third-party' => 'Third-party',
		) as $origin => $label ) {
			$rows = array_filter( (array) ( $scan['widgets'] ?? array() ), static fn( $w ) => ( $w['origin'] ?? '' ) === $origin );
			if ( ! $rows ) {
				continue;
			}
			echo '<h3>' . esc_html( $label ) . '</h3><table class="widefat striped sn-table"><thead><tr><th>Widget</th><th>Instances</th><th>Support</th></tr></thead><tbody>';
			foreach ( $rows as $name => $w ) {
				printf(
					'<tr><td>%s</td><td>%d</td><td>%s</td></tr>',
					esc_html( (string) $name ),
					(int) ( $w['count'] ?? 0 ),
					esc_html( (string) ( $w['support'] ?? '' ) )
				);
			}
			echo '</tbody></table>';
		}
	}

	private static function screen_tools(): void {
		echo '<h2>Tools</h2>';
		printf( '<p><a class="button" href="%s">Rescan Elementor data</a> ', esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=sanestly_scan' ), 'sanestly_scan', '_sanestly_nonce' ) ) );
		echo '<a class="button" href="' . esc_url( admin_url( 'admin.php?page=' . self::SLUG . '-reports' ) ) . '">Regenerate report</a></p>';
		echo '<p class="description">Scans, dependency checks and reports are read-only. Migration, cutover and rollback are explicit actions on the Pages and Migration screens.</p>';
	}

	private static function screen_settings(): void {
		echo '<h2>Settings</h2><p>Sanestly performs no destructive actions by default. Elementor is never auto-disabled or uninstalled. On uninstall, migration records are preserved unless explicitly removed.</p>';
	}

	private static function screen_help(): void {
		echo '<h2>Help</h2><ul>
			<li><strong>Scan</strong> - inventory Elementor content and dependencies.</li>
			<li><strong>Migrate</strong> - convert a page to a native Gutenberg draft. Source is never modified.</li>
			<li><strong>Cutover</strong> - copy migrated content into the original page. The previous version is kept as a revision.</li>
			<li><strong>Rollback</strong> - restore the pre-cutover revision.</li>
			<li><strong>Verdict</strong> - the site-level SAFE / SAFE_AFTER_REVIEW / NOT_SAFE / UNKNOWN result.</li>
		</ul>';
	}
}
