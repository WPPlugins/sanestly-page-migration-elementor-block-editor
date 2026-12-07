<?php
/**
 * Classifies Elementor widget types: origin (core/pro/third-party) and
 * Sanestly support tier. Unknown stays UNKNOWN - never pretend support.
 */

namespace Sanestly\Elementor;

final class WidgetClassifier {

	public const SUPPORTED             = 'SUPPORTED';
	public const PARTIAL               = 'PARTIAL';
	public const REPLACEMENT_REQUIRED  = 'REPLACEMENT REQUIRED';
	public const UNSUPPORTED           = 'UNSUPPORTED';
	public const UNKNOWN               = 'UNKNOWN';

	/** Phase 0D target: maps cleanly to native blocks. */
	private const SUPPORTED_WIDGETS = array(
		'heading',
		'text-editor',
		'image',
		'button',
		'icon',
		'divider',
		'spacer',
		'video',
		'image-gallery',
		'icon-list',
		'html',
		'menu-anchor',
		'shortcode',
		'star-rating',
		// Compound widgets natively decomposed by the serializer.
		'icon-box',
		'image-box',
		'flip-box',
		'counter',
		'progress',
		'progress-bar',
		'testimonial',
		'tabs',
		'accordion',
		'toggle',
		'call-to-action',
		'alert',
		'blockquote',
		'social-icons',
		'price-table',
		'price-list',
		'google_maps',
		'google-maps',
		'audio',
		'image-carousel',
		'search-form',
		'theme-site-logo',
		'site-logo',
		'table-of-contents',
		// Third-party aliases that map to existing native compositions.
		'eael-adv-accordion',
		'premium-addon-video-box',
		// Elementor 4 atomic primitives.
		'e-heading',
		'e-paragraph',
		'e-image',
		'e-button',
		'e-divider',
		'e-spacer',
		'e-svg',
		'e-youtube',
		'e-link',
		'e-icon',
	);

	/** Mappable with loss or needing group composition. */
	private const PARTIAL_WIDGETS = array(
		'read-more',
		'nav-menu',
		'navigation-menu',
		'slider',
		'e-tabs',
		'e-tab',
		'e-tab-content',
		'e-tabs-menu',
		'e-tabs-content',
		'e-accordion',
		'e-toggle',
		'e-nav-menu',
		// Mapped with known loss: styling, backend wiring, or widget behavior.
		'posts',
		'portfolio',
		'jet-blog-posts',
		'form',
		'login',
		'slides',
		'animated-headline',
		'woocommerce-products',
		'wc-products',
	);

	/** Needs a non-core replacement (block plugin, pattern, or custom block). */
	private const REPLACEMENT_WIDGETS = array(
		'form',
		'nav-menu',
		'search-form',
		'login',
		'posts',
		'portfolio',
		'slides',
		'gallery',
		'media-carousel',
		'animated-headline',
		'flip-box',
		'call-to-action',
		'countdown',
		'price-table',
		'price-list',
		'table-of-contents',
		'testimonial-carousel',
		'reviews',
		'share-buttons',
		'sitemap',
		'author-box',
		'breadcrumbs',
		'global-widget',
		'lottie',
		'hotspot',
		'template',
		'loop-grid',
		'loop-item',
		'off-canvas',
		'mega-menu',
		'nested-tabs',
		'taxonomy-filter',
		'paypal-button',
		'stripe-button',
		'code-highlight',
		'blockquote',
		// Elementor 4 atomic composites that need a runtime/pro replacement.
		'e-form',
		'e-form-fields',
		'e-component',
		'e-loop-grid',
		'e-loop-item',
		'e-posts',
		'e-woocommerce',
	);

	private const PRO_PREFIXES = array(
		'woocommerce-',
		'wc-',
		'theme-',
		'archive-',
		'product-',
		'posts-extra',
	);

	/** Elementor core free widget types (origin check). */
	private const FREE_WIDGETS = array(
		'heading',
		'text-editor',
		'image',
		'button',
		'divider',
		'spacer',
		'google-maps',
		'icon',
		'image-box',
		'icon-box',
		'image-gallery',
		'image-carousel',
		'icon-list',
		'counter',
		'progress-bar',
		'testimonial',
		'tabs',
		'accordion',
		'toggle',
		'social-icons',
		'alert',
		'audio',
		'video',
		'shortcode',
		'html',
		'menu-anchor',
		'sidebar',
		'read-more',
		'star-rating',
		'inner-section',
		'text-path',
		'rating',
		'google_maps',
		'progress',
	);

	/** Elementor Pro widget types. */
	private const PRO_WIDGETS = array(
		'animated-headline',
		'blockquote',
		'call-to-action',
		'countdown',
		'flip-box',
		'form',
		'gallery',
		'hotspot',
		'login',
		'lottie',
		'media-carousel',
		'nav-menu',
		'portfolio',
		'post-comments',
		'post-info',
		'post-navigation',
		'posts',
		'price-list',
		'price-table',
		'progress-tracker',
		'reviews',
		'search-form',
		'share-buttons',
		'sitemap',
		'slides',
		'table-of-contents',
		'testimonial-carousel',
		'video-playlist',
		'loop-grid',
		'loop-item',
		'off-canvas',
		'mega-menu',
		'nested-tabs',
		'taxonomy-filter',
		'paypal-button',
		'stripe-button',
		'code-highlight',
		'template',
		'global-widget',
		'author-box',
		'breadcrumbs',
		'post-title',
	);

	/** @return string support tier for a widget type (one of the class constants). */
	public static function support( string $widget_type ): string {
		if ( '' === $widget_type ) {
			return self::UNKNOWN;
		}
		if ( in_array( $widget_type, self::SUPPORTED_WIDGETS, true ) ) {
			return self::SUPPORTED;
		}
		if ( in_array( $widget_type, self::PARTIAL_WIDGETS, true ) ) {
			return self::PARTIAL;
		}
		if ( self::is_pro( $widget_type ) || in_array( $widget_type, self::REPLACEMENT_WIDGETS, true ) ) {
			return self::REPLACEMENT_REQUIRED;
		}
		return self::UNKNOWN;
	}

	/** @return 'core'|'core-v4'|'pro'|'third-party' */
	public static function origin( string $widget_type ): string {
		if ( 0 === strpos( $widget_type, 'e-' ) || 0 === strpos( $widget_type, 'atomic-' ) ) {
			return 'core-v4';
		}
		if ( self::is_pro( $widget_type ) ) {
			return 'pro';
		}
		if ( in_array( $widget_type, self::FREE_WIDGETS, true ) ) {
			return 'core';
		}
		return 'third-party';
	}

	public static function is_pro( string $widget_type ): bool {
		if ( in_array( $widget_type, self::PRO_WIDGETS, true ) ) {
			return true;
		}
		foreach ( self::PRO_PREFIXES as $prefix ) {
			if ( 0 === strpos( $widget_type, $prefix ) ) {
				return true;
			}
		}
		return false;
	}
}
