<?php
/**
 * Elementor v3 (sections/columns) + container-era JSON -> Sanestly IR.
 * Also serves as the shared walker; Atomic parser overrides widget mapping.
 */

namespace Sanestly\Elementor\V3;

use Sanestly\IR\Document;
use Sanestly\IR\Node;
use Sanestly\IR\Styles;

class Parser {

	/** Elementor widgetType -> IR node type. */
	protected const WIDGET_MAP = array(
		'heading'       => 'heading',
		'text-editor'   => 'text',
		'image'         => 'image',
		'button'        => 'button',
		'icon'          => 'icon',
		'divider'       => 'divider',
		'spacer'        => 'spacer',
		'video'         => 'media',
		'audio'         => 'audio',
		'image-gallery' => 'gallery',
		'image-carousel' => 'gallery',
		'icon-list'     => 'list',
		'html'          => 'html',
		'menu-anchor'   => 'anchor',
		'shortcode'     => 'shortcode',
		// compound widgets -> native block compositions.
		'icon-box'      => 'card',
		'image-box'     => 'card',
		'flip-box'      => 'card',
		'counter'       => 'counter',
		'progress'      => 'counter',
		'progress-bar'  => 'counter',
		'testimonial'   => 'testimonial',
		'tabs'          => 'tabs',
		'accordion'     => 'accordion',
		'toggle'        => 'accordion',
		'call-to-action' => 'cta',
		'alert'         => 'alert',
		'blockquote'    => 'quote',
		'social-icons'  => 'social-links',
		'price-table'   => 'pricing-table',
		'price-list'    => 'pricing-table',
		'google_maps'   => 'map',
		'google-maps'   => 'map',
		'nav-menu'      => 'navigation',
		'theme-site-logo' => 'logo',
		'site-logo'     => 'logo',
		'search-form'   => 'search',
		'star-rating'   => 'rating',
		// Pro/dynamic widgets mapped to native equivalents or degraded output.
		'posts'         => 'posts',
		'portfolio'     => 'posts',
		'jet-blog-posts' => 'posts',
		'form'          => 'form',
		'login'         => 'login',
		'slides'        => 'slides',
		'animated-headline' => 'animated-headline',
		'table-of-contents' => 'toc',
		'woocommerce-products' => 'wc-products',
		'wc-products'   => 'wc-products',
		// Third-party addon aliases with Elementor-compatible field shapes.
		'eael-adv-accordion' => 'accordion',
		'premium-addon-video-box' => 'media',
		// Renders nothing in page context (excerpt marker only).
		'read-more'     => 'noop',
	);

	public function parse( array $data, array $meta = array(), array $kit = array() ): Document {
		$root     = new Node( 'document' );
		$unmapped = array();
		foreach ( $data as $el ) {
			$node = $this->element( (array) $el, $unmapped );
			if ( $node ) {
				$root->add_child( $node );
			}
		}
		return new Document( $root, $kit, $meta, array_values( array_unique( $unmapped ) ) );
	}

	protected function element( array $el, array &$unmapped ): ?Node {
		$type     = (string) ( $el['elType'] ?? '' );
		$settings = is_array( $el['settings'] ?? null ) ? $el['settings'] : array();
		$source   = array(
			'id' => $el['id'] ?? null,
			'elType' => $type,
			'widgetType' => $el['widgetType'] ?? null,
			'settings' => $settings,
		);
		$node     = null;

		switch ( $type ) {
			case 'section':
				$node = new Node( 'container', array( 'variant' => 'section' ), Styles::normalize( $settings ), array(), $source );
				break;
			case 'column':
				$width = isset( $settings['_column_size'] ) && is_numeric( $settings['_column_size'] ) ? (float) $settings['_column_size'] : null;
				$node  = new Node( 'column', array_filter( array( 'width' => $width ) ), Styles::normalize( $settings ), array(), $source );
				break;
			case 'container':
				$node = new Node( 'container', array( 'variant' => 'container' ), Styles::normalize( $settings ), array(), $source );
				break;
			case 'widget':
				$node = $this->widget( (string) ( $el['widgetType'] ?? '' ), $settings, $source, $unmapped );
				break;
			default:
				// v4 atomic elements carry elType='e-*'/'atomic-*' directly.
				if ( preg_match( '/^(e-|atomic-)/', $type ) ) {
					$wt   = (string) ( $el['widgetType'] ?? $type );
					$node = $this->widget( $wt, $settings, $source, $unmapped );
					break;
				}
				return null;
		}

		if ( null === $node ) {
			return null;
		}
		foreach ( (array) ( $el['elements'] ?? array() ) as $child ) {
			$child_node = $this->element( (array) $child, $unmapped );
			if ( $child_node ) {
				$node->add_child( $child_node );
			}
		}
		return $node;
	}

	protected function widget( string $wt, array $settings, array $source, array &$unmapped ): ?Node {
		// Dynamic tags override their underlying control's value at render time;
		// resolve safe ones before prop extraction and record all uses.
		$dynamic = array();
		if ( ! empty( $settings['__dynamic__'] ) && is_array( $settings['__dynamic__'] ) ) {
			foreach ( $settings['__dynamic__'] as $key => $def ) {
				$tag = $this->dynamic_tag_name( $def );
				if ( null !== $tag ) {
					$dynamic[] = $tag;
					$resolved  = $this->resolve_dynamic( $tag );
					if ( null !== $resolved ) {
						$settings[ $key ] = $resolved;
					}
				}
			}
		}
		$ir_type = static::WIDGET_MAP[ $wt ] ?? null;
		if ( null === $ir_type ) {
			$unmapped[] = $wt;
			$node       = new Node( 'unknown', array( 'widget' => $wt ), Styles::normalize( $settings ), array(), $source );
			$node->props['dynamic_tags'] = $dynamic;
			return $node;
		}
		$node = new Node( $ir_type, $this->props( $wt, $settings ), Styles::normalize( $settings ), array(), $source );
		if ( $dynamic ) {
			$node->props['dynamic_tags'] = $dynamic;
		}
		return $node;
	}

	/** Extract the tag name from [elementor-tag ... name="x" ...]. */
	/**
	 * @param mixed $def
	 */
	private function dynamic_tag_name( $def ): ?string {
		if ( is_string( $def ) && preg_match( '/name="([^"]+)"/', $def, $m ) ) {
			return $m[1];
		}
		return is_string( $def ) ? $def : null;
	}

	/** Tags safe to resolve statically. Returns null for MANUAL_REVIEW cases. */
	private function resolve_dynamic( string $tag ): ?string {
		if ( ! function_exists( 'home_url' ) ) {
			return null;
		}
		switch ( $tag ) {
			case 'post-url':
				return (string) get_permalink();
			case 'site-url':
				return home_url();
			case 'post-title':
				return (string) get_the_title();
			case 'post-excerpt':
				return (string) get_the_excerpt();
			case 'author-name':
				return (string) get_the_author_meta( 'display_name' );
			case 'post-date':
				return get_the_date();
			case 'site-title':
				return get_bloginfo( 'name' );
			case 'site-tagline':
				return get_bloginfo( 'description' );
			default:
				return null;
		}
	}

	/** Map raw settings to IR props per widget type. */
	protected function props( string $wt, array $s ): array {
		switch ( $wt ) {
			case 'heading':
				return array(
					'text'  => (string) ( $s['title'] ?? '' ),
					'level' => max( 1, min( 6, (int) ltrim( (string) ( $s['header_size'] ?? 'h2' ), 'h' ) ) ),
					'align' => (string) ( $s['align'] ?? '' ),
					'link'  => $this->link( $s['link'] ?? null ),
				);
			case 'text-editor':
				return array( 'html' => (string) ( $s['editor'] ?? '' ) );
			case 'image':
				$img = is_array( $s['image'] ?? null ) ? $s['image'] : array();
				return array(
					'url' => (string) ( $img['url'] ?? '' ),
					'id'  => isset( $img['id'] ) ? (int) $img['id'] : null,
					'alt' => (string) ( $img['alt'] ?? '' ),
					'link' => $this->link( $s['link_to'] ?? null ),
					'size' => (string) ( $s['image_size'] ?? 'full' ),
				);
			case 'button':
				$link = is_array( $s['link'] ?? null ) ? $s['link'] : array();
				return array(
					'text'   => (string) ( $s['text'] ?? '' ),
					'url'    => (string) ( $link['url'] ?? '' ),
					'target' => ! empty( $link['is_external'] ) ? '_blank' : '',
					'rel'    => ! empty( $link['nofollow'] ) ? 'nofollow' : '',
					'align'  => (string) ( $s['align'] ?? '' ),
				);
			case 'video':
				return array(
					'provider' => (string) ( $s['video_type'] ?? 'youtube' ),
					'url'      => (string) ( $s['youtube_url'] ?? ( $s['vimeo_url'] ?? ( $s['url'] ?? '' ) ) ),
				);
			case 'image-gallery':
			case 'image-carousel':
				$items = (array) ( $s['wp_gallery'] ?? $s['carousel'] ?? array() );
				$ids   = array();
				$urls  = array();
				foreach ( $items as $img ) {
					if ( ! empty( $img['id'] ) ) {
						$ids[] = (int) $img['id'];
					}
					if ( ! empty( $img['url'] ) ) {
						$urls[] = (string) $img['url'];
					}
				}
				return array(
					'ids' => $ids,
					'urls' => $urls,
					'items' => $items,
				);
			case 'icon-list':
				$items = array();
				foreach ( (array) ( $s['icon_list'] ?? array() ) as $item ) {
					$items[] = array(
						'text' => (string) ( $item['text'] ?? '' ),
						'link' => $this->link( $item['link'] ?? null ),
						'icon' => is_array( $item['selected_icon'] ?? null ) ? (string) ( $item['selected_icon']['value'] ?? '' ) : '',
					);
				}
				return array( 'items' => $items );
			case 'spacer':
				return array( 'height' => (string) ( $s['space']['size'] ?? '50' ) . ( $s['space']['unit'] ?? 'px' ) );
			case 'menu-anchor':
				return array( 'name' => (string) ( $s['anchor'] ?? '' ) );
			case 'shortcode':
				return array( 'shortcode' => (string) ( $s['shortcode'] ?? '' ) );
			case 'html':
				return array( 'html' => (string) ( $s['html'] ?? '' ) );
			case 'icon':
				$icon = is_array( $s['selected_icon'] ?? null ) ? $s['selected_icon'] : array();
				return array(
					'icon' => (string) ( $icon['value'] ?? '' ),
					'library' => (string) ( $icon['library'] ?? '' ),
				);
			case 'icon-box':
			case 'image-box':
			case 'flip-box':
				$img = is_array( $s['image'] ?? null ) ? $s['image'] : array();
				return array(
					'heading' => (string) ( $s['title_text'] ?? '' ),
					'level'   => max( 1, min( 6, (int) ltrim( (string) ( $s['title_size'] ?? 'h3' ), 'h' ) ) ),
					'html'    => (string) ( $s['description_text'] ?? '' ),
					'image'   => array(
						'url' => (string) ( $img['url'] ?? '' ),
						'id' => isset( $img['id'] ) ? (int) $img['id'] : null,
					),
					'link'    => $this->link( $s['link'] ?? null ),
					'variant' => $wt,
				);
			case 'counter':
			case 'progress':
			case 'progress-bar':
				return array(
					'number' => (string) ( $s['ending_number'] ?? $s['percent']['size'] ?? '' ),
					'prefix' => (string) ( $s['prefix'] ?? '' ),
					'suffix' => (string) ( $s['suffix'] ?? ( 'progress' === $wt || 'progress-bar' === $wt ? '%' : '' ) ),
					'title'  => (string) ( $s['title'] ?? '' ),
					'variant' => $wt,
				);
			case 'testimonial':
				return array(
					'html'   => (string) ( $s['testimonial_content'] ?? '' ),
					'author' => (string) ( $s['testimonial_name'] ?? '' ),
					'job'    => (string) ( $s['testimonial_job'] ?? '' ),
					'image'  => $this->img( $s['testimonial_image'] ?? null ),
				);
			case 'tabs':
			case 'accordion':
			case 'toggle':
				$items = array();
				foreach ( (array) ( $s['tabs'] ?? array() ) as $tab ) {
					$items[] = array(
						'title' => (string) ( $tab['tab_title'] ?? $tab['title'] ?? '' ),
						'html'  => (string) ( $tab['tab_content'] ?? $tab['content'] ?? '' ),
					);
				}
				return array( 'items' => $items );
			case 'call-to-action':
				return array(
					'heading'     => (string) ( $s['title'] ?? '' ),
					'html'        => (string) ( $s['description'] ?? '' ),
					'button_text' => (string) ( $s['button_text'] ?? '' ),
					'link'        => $this->link( $s['link'] ?? null ),
				);
			case 'alert':
				return array(
					'kind'    => (string) ( $s['alert_type'] ?? 'info' ),
					'heading' => (string) ( $s['alert_title'] ?? '' ),
					'html'    => (string) ( $s['alert_description'] ?? '' ),
				);
			case 'blockquote':
				return array(
					'html'   => (string) ( $s['blockquote_content'] ?? '' ),
					'author' => (string) ( $s['author'] ?? '' ),
				);
			case 'social-icons':
				$items = array();
				foreach ( (array) ( $s['social_icon_list'] ?? array() ) as $item ) {
					$items[] = array(
						'service' => preg_replace( '/^fa[bsr]? fa-/', '', (string) ( $item['social'] ?? '' ) ),
						'url'     => (string) ( $item['link']['url'] ?? '' ),
					);
				}
				return array( 'items' => $items );
			case 'price-table':
			case 'price-list':
				$features = array();
				foreach ( (array) ( $s['features_list'] ?? $s['features'] ?? array() ) as $f ) {
					$features[] = (string) ( $f['item_text'] ?? $f['text'] ?? '' );
				}
				return array(
					'heading' => (string) ( $s['heading'] ?? '' ),
					'price'   => (string) ( $s['price'] ?? '' ),
					'currency' => (string) ( $s['currency_symbol'] ?? '$' ),
					'period'  => (string) ( $s['period'] ?? '' ),
					'features' => $features,
					'button_text' => (string) ( $s['button_text'] ?? '' ),
					'link'    => $this->link( $s['link'] ?? ( $s['button_url'] ?? null ) ),
				);
			case 'google_maps':
			case 'google-maps':
				return array(
					'address' => (string) ( $s['address'] ?? '' ),
					'zoom'    => (string) ( $s['zoom']['size'] ?? '' ),
				);
			case 'nav-menu':
				return array(
					'menu'   => (string) ( $s['menu'] ?? '' ),
					'layout' => (string) ( $s['layout'] ?? 'horizontal' ),
					'items'  => $this->resolve_menu( (string) ( $s['menu'] ?? '' ) ),
				);
			case 'theme-site-logo':
			case 'site-logo':
				return array( 'url' => function_exists( 'wp_get_attachment_url' ) && get_theme_mod( 'custom_logo' ) ? (string) wp_get_attachment_url( (int) get_theme_mod( 'custom_logo' ) ) : '' );
			case 'search-form':
				return array( 'placeholder' => (string) ( $s['placeholder'] ?? '' ) );
			case 'audio':
				return array( 'url' => (string) ( $s['link']['url'] ?? '' ) );
			case 'star-rating':
				return array(
					'rating' => (string) ( $s['rating'] ?? '' ),
					'scale' => (string) ( $s['rating_scale'] ?? 5 ),
					'title' => (string) ( $s['title'] ?? '' ),
				);
			case 'posts':
			case 'portfolio':
				return array(
					'per_page'   => (int) ( $s['posts_per_page'] ?? $s['posts_num'] ?? 3 ),
					'columns'    => (int) ( $s['columns'] ?? 3 ),
					'excerpt'    => 'yes' === (string) ( $s['show_excerpt'] ?? '' ),
					'category'   => (string) ( $s['category'] ?? $s['posts_category'] ?? '' ),
				);
			case 'jet-blog-posts':
				return array(
					'per_page' => (int) ( $s['posts_num'] ?? 6 ),
					'columns' => 3,
					'excerpt' => true,
					'category' => '',
				);
			case 'form':
				$fields = array();
				foreach ( (array) ( $s['form_fields'] ?? array() ) as $f ) {
					$fields[] = array(
						'type'        => (string) ( $f['field_type'] ?? 'text' ),
						'label'       => (string) ( $f['field_label'] ?? '' ),
						'required'    => ! empty( $f['required'] ) && 'false' !== (string) $f['required'],
						'placeholder' => (string) ( $f['placeholder'] ?? '' ),
					);
				}
				return array(
					'name'      => (string) ( $s['form_name'] ?? 'form' ),
					'fields'    => $fields,
					'button'    => (string) ( $s['button_text'] ?? 'Send' ),
					'actions'   => (array) ( $s['submit_actions'] ?? array() ),
				);
			case 'login':
				return array( 'redirect' => (string) ( $s['redirect_after_login']['url'] ?? '' ) );
			case 'slides':
				$slides = array();
				foreach ( (array) ( $s['slides'] ?? array() ) as $sl ) {
					$slides[] = array(
						'heading' => (string) ( $sl['heading'] ?? '' ),
						'html'    => (string) ( $sl['description'] ?? '' ),
						'image'   => $this->img( $sl['image'] ?? null ),
						'link'    => $this->link( $sl['link'] ?? null ),
					);
				}
				return array( 'items' => $slides );
			case 'animated-headline':
				return array(
					'before'   => (string) ( $s['before_text'] ?? '' ),
					'rotating' => array_filter( array_map( 'trim', explode( "\n", (string) ( $s['rotating_text'] ?? '' ) ) ) ),
					'level'    => max( 1, min( 6, (int) ltrim( (string) ( $s['header_size'] ?? 'h2' ), 'h' ) ) ),
				);
			case 'table-of-contents':
				return array( 'title' => (string) ( $s['title'] ?? 'Table of Contents' ) );
			case 'woocommerce-products':
			case 'wc-products':
				return array(
					'per_page' => (int) ( $s['posts_per_page'] ?? 4 ),
					'columns'  => (int) ( $s['columns'] ?? 4 ),
				);
			case 'eael-adv-accordion':
				$items = array();
				foreach ( (array) ( $s['adv_accordion_tab'] ?? array() ) as $tab ) {
					$items[] = array(
						'title' => (string) ( $tab['tab_title'] ?? '' ),
						'html'  => (string) ( $tab['content'] ?? '' ),
					);
				}
				return array( 'items' => $items );
			case 'premium-addon-video-box':
				return array(
					'provider' => preg_match( '/youtu\.?be|youtube/', (string) ( $s['video_link'] ?? '' ) ) ? 'youtube' : 'other',
					'url'      => (string) ( $s['video_link'] ?? '' ),
				);
			default:
				return array();
		}
	}

	/** Resolve Elementor menu slug/name to link items when WP context exists. */
	protected function resolve_menu( string $menu ): array {
		if ( ! function_exists( 'wp_get_nav_menu_items' ) || '' === $menu ) {
			return array();
		}
		$items = wp_get_nav_menu_items( $menu );
		if ( ! is_array( $items ) ) {
			// Fall back: try by name among registered menus.
			foreach ( wp_get_nav_menus() as $m ) {
				if ( $m->slug === $menu || $m->name === $menu ) {
					$items = wp_get_nav_menu_items( $m->term_id );
					break;
				}
			}
		}
		if ( ! is_array( $items ) ) {
			return array();
		}
		return array_map(
			static fn( $i ) => array(
				'label' => $i->title,
				'url' => $i->url,
			),
			$items
		);
	}

	/** Image control envelope {url,id,size} -> normalized array or []. */
	/**
	 * @param mixed $img
	 */
	protected function img( $img ): array {
		if ( ! is_array( $img ) || empty( $img['url'] ) ) {
			return array();
		}
		return array(
			'url' => (string) $img['url'],
			'id' => isset( $img['id'] ) ? (int) $img['id'] : null,
		);
	}

	/**
	 * @param mixed $link
	 */
	protected function link( $link ): array {
		if ( ! is_array( $link ) || empty( $link['url'] ) ) {
			return array();
		}
		return array_filter(
			array(
				'url'    => (string) $link['url'],
				'target' => ! empty( $link['is_external'] ) ? '_blank' : '',
				'rel'    => ! empty( $link['nofollow'] ) ? 'nofollow' : '',
			)
		);
	}
}
