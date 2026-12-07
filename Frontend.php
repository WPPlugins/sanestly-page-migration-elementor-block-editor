<?php
/**
 * Frontend asset pipeline for migrated content.
 *
 * Generated per-post CSS (responsive overrides and hide-on-device rules
 * the block attribute/theme.json layer cannot express) is stored by the
 * Converter in the target post's _sanestly_css meta and delivered through
 * the standard WordPress style pipeline: a registered handle plus
 * wp_add_inline_style(). Nothing is echoed as a raw <style> or <script>
 * tag (wp.org review FND-922 / QRL-018). The handle registers early on
 * enqueue_block_assets so inline data always has a registered parent
 * (QRL-021: register before render on block themes).
 *
 * Posts discovered mid-render (template parts, synced patterns, post-
 * content blocks inside query loops) can arrive after the head handle
 * already printed. WP marks printed handles "done" and
 * WP_Dependencies::do_items() skips them - inline data attached to a
 * done handle silently never renders. Those attachments go to a second
 * late handle instead: it stays queued and prints via
 * print_late_styles() in the footer.
 */

namespace Sanestly;

final class Frontend {

	public const META_KEY    = '_sanestly_css';
	public const HANDLE      = 'sanestly-migrated';
	public const LATE_HANDLE = 'sanestly-migrated-late';

	/**
	 * Post IDs whose stored CSS was already attached, keyed per WP_Styles
	 * instance. wp_enqueue_style() and wp_add_inline_style() act on
	 * whichever collection is current, and one request can hold several:
	 * the editor swaps in a fresh WP_Styles for iframe assets via
	 * _wp_get_iframed_editor_assets() after the REST preload has already
	 * rendered blocks through render_block_context. Memoizing per
	 * post_id alone left every later collection without the handle.
	 */
	private static array $done = array();

	public static function register(): void {
		add_action( 'enqueue_block_assets', array( self::class, 'assets' ) );
		add_filter( 'render_block_context', array( self::class, 'block_context' ) );
	}

	/**
	 * Fires on the frontend and inside the block editor (iframe and
	 * classic non-iframed editor both trigger enqueue_block_assets).
	 * Registers the handle first - wp_add_inline_style() requires an
	 * already-registered parent - then attaches the queried post's CSS
	 * so singular pages get it in <head>.
	 */
	public static function assets(): void {
		self::ensure_registered();
		$post_id = self::current_post_id();
		if ( $post_id ) {
			self::enqueue_for_post( $post_id );
		}
	}

	/**
	 * Content rendered inside other entities - template parts, synced
	 * patterns, post-content blocks in query loops - resolves postId
	 * through block context rather than the queried object. Attachments
	 * made after the head print land on the late handle, which
	 * print_late_styles() emits in the footer - still inside the WP
	 * pipeline.
	 */
	public static function block_context( array $context ): array {
		if ( ! empty( $context['postId'] ) ) {
			self::enqueue_for_post( (int) $context['postId'] );
		}
		return $context;
	}

	/**
	 * Attach a post's stored generated CSS to the migrated-styles handle.
	 *
	 * @return bool whether any CSS was attached for this post
	 */
	public static function enqueue_for_post( int $post_id ): bool {
		$styles_key = spl_object_id( wp_styles() );
		if ( isset( self::$done[ $styles_key ][ $post_id ] ) ) {
			return self::$done[ $styles_key ][ $post_id ];
		}
		$attached = false;
		$css      = get_post_meta( $post_id, self::META_KEY, true );
		if ( is_string( $css ) && '' !== trim( $css ) ) {
			self::ensure_registered();
			// The head handle may already have printed. Inline data added
			// to a "done" handle is silently dropped (do_items() skips it),
			// so late discoveries attach to the dedicated late handle that
			// still has a footer print pass ahead of it.
			$handle = wp_style_is( self::HANDLE, 'done' ) ? self::LATE_HANDLE : self::HANDLE;
			wp_enqueue_style( $handle );
			$attached = (bool) wp_add_inline_style( $handle, $css );
		}
		self::$done[ $styles_key ][ $post_id ] = $attached;
		return $attached;
	}

	private static function ensure_registered(): void {
		foreach ( array( self::HANDLE, self::LATE_HANDLE ) as $handle ) {
			if ( ! wp_style_is( $handle, 'registered' ) ) {
				wp_register_style(
					$handle,
					plugins_url( 'assets/migrated.css', SANESTLY_DIR . '/sanestly-page-migration-elementor-block-editor.php' ),
					array(),
					defined( 'SANESTLY_VERSION' ) ? SANESTLY_VERSION : '0'
				);
			}
		}
	}

	private static function current_post_id(): int {
		if ( function_exists( 'is_singular' ) && is_singular() ) {
			$id = (int) get_queried_object_id();
			if ( $id ) {
				return $id;
			}
		}
		$id = (int) get_the_ID();
		if ( $id ) {
			return $id;
		}
		global $post;
		return $post instanceof \WP_Post ? (int) $post->ID : 0;
	}
}
