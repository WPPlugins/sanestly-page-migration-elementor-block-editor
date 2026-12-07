<?php
/**
 * IR -> native Gutenberg block markup.
 *
 * Rules: never overwrite source (caller owns that), emit valid block
 * grammar, prefer native core blocks + block attributes/theme.json-style
 * style keys over inline CSS blobs. Unsupported nodes become an explicit
 * core/html placeholder carrying the source metadata for repair.
 */

namespace Sanestly\Gutenberg;

use Sanestly\IR\Node;
use Sanestly\Sanitize\SafeHtml;

final class Serializer {

	/** breakpoint => list of CSS rules collected during serialization. */
	private array $css = array();

	/**
	 * Responsive style breakpoints => media query fragment.
	 *
	 * The -extra breakpoints are bands inside the base ranges, so they
	 * share the HIDE_MEDIA min+max queries; a bare base ceiling leaked
	 * -extra styles into the wrong range (REV-1471 finding 2). The base
	 * breakpoints keep max-width ceilings so wider values cascade down
	 * to narrower devices the way Elementor's own responsive CSS does.
	 * Array order is widest-to-narrowest; collected_css() sorts emitted
	 * media blocks by their upper bound for the same reason.
	 */
	private const BP_MEDIA = array(
		'widescreen'    => 'min-width:2400px',
		'laptop'        => 'max-width:1440px',
		'tablet-extra'  => 'min-width:1025px) and (max-width:1200px',
		'tablet'        => 'max-width:1024px',
		'mobile-extra'  => 'min-width:768px) and (max-width:880px',
		'mobile'        => 'max-width:767px',
	);

	private const PROP_TO_CSS = array(
		'padding'                 => 'padding',
		'margin'                  => 'margin',
		'typography_font_size'    => 'font-size',
		'typography_line_height'  => 'line-height',
		'typography_letter_spacing' => 'letter-spacing',
		'typography_font_weight'  => 'font-weight',
		'width'                   => 'width',
		'gap'                     => 'gap',
		'flex_gap'                => 'gap',
		'column_gap'              => 'column-gap',
		'row_gap'                 => 'row-gap',
		'flex_direction'          => 'flex-direction',
		'flex_justify_content'    => 'justify-content',
		'flex_align_items'        => 'align-items',
		'text_align'              => 'text-align',
		'align'                   => 'text-align',
		'min_height'              => 'min-height',
		'color'                   => 'color',
		'title_color'             => 'color',
		'text_color'              => 'color',
		'background_color'        => 'background-color',
	);

	public function serialize( Node $root ): string {
		$this->css                 = array();
		$this->css_dropped         = 0;
		$this->emitted_unsupported = array();
		$this->emitted_sanitized   = array();
		$this->emitted_degraded    = 0;
		$this->emitted_forms       = 0;
		$this->prepare_toc( $root );
		$out = '';
		foreach ( 'document' === $root->type ? $root->children : array( $root ) as $node ) {
			$out .= $this->block( $node );
		}
		return $this->resolve_toc( $out );
	}

	/**
	 * Stylesheet collected during serialize() for the WP enqueue pipeline.
	 *
	 * wp.org review (FND-922): generated CSS must never be emitted as a raw
	 * <style> tag inside post_content. The caller (Converter) stores this in
	 * the target post's _sanestly_css meta; Frontend attaches it to the
	 * 'sanestly-migrated' style handle via wp_add_inline_style().
	 */
	public function collected_css(): string {
		if ( ! $this->css ) {
			return '';
		}
		// Emit wider bands first so narrower breakpoints win the cascade.
		uksort(
			$this->css,
			static fn( string $a, string $b ): int => self::media_ceiling( $b ) <=> self::media_ceiling( $a )
		);
		$css = '';
		foreach ( $this->css as $media => $rules ) {
			$css .= "@media ({$media}){" . implode( '', $rules ) . '}';
		}
		return $css;
	}

	/** Upper bound of a media query fragment; min-width-only sorts widest. */
	private static function media_ceiling( string $media ): int {
		if ( preg_match( '/max-width:(\d+)px/', $media, $m ) ) {
			return (int) $m[1];
		}
		return PHP_INT_MAX;
	}

	/** Hide-on-device media queries (values are 'hidden-<device>' when set). */
	private const HIDE_MEDIA = array(
		'mobile'        => 'max-width:767px',
		'mobile-extra'  => 'min-width:768px) and (max-width:880px',
		'tablet'        => 'min-width:768px) and (max-width:1024px',
		'tablet-extra'  => 'min-width:1025px) and (max-width:1200px',
		'laptop'        => 'min-width:1025px) and (max-width:1440px',
		'widescreen'    => 'min-width:2400px',
		'desktop'       => 'min-width:1025px',
	);

	/** Register responsive/hide rules for a node; returns class name or ''. */
	private function responsive_class( Node $n ): string {
		$resp = $n->styles['responsive'] ?? array();
		$hide = $n->styles['state'] ?? array();
		$auto_stack = 'container' === $n->type
			&& 'horizontal' === ( $this->layout_attrs( $n )['layout']['orientation'] ?? '' );

		// Elementor stores hide flags with underscores (hide_mobile_extra);
		// the device keys here use hyphens (mobile-extra) - normalize so
		// -extra flags are not silently dropped (REV-1471 finding 2).
		$hide_key = static fn( string $device ): string => 'hide_' . str_replace( '-', '_', $device );

		if ( ! $resp && ! $auto_stack && ! array_filter( array_map( fn( $bp ) => $hide[ $hide_key( $bp ) ] ?? '', array_keys( self::HIDE_MEDIA ) ) ) ) {
			return '';
		}
		$cls = 'snel-' . substr( md5( wp_json_encode( $n->source ) . serialize( $resp ) ), 0, 8 );

		foreach ( $resp as $bp => $buckets ) {
			if ( ! isset( self::BP_MEDIA[ $bp ] ) ) {
				continue;
			}
			foreach ( $buckets as $bucket ) {
				foreach ( (array) $bucket as $prop => $value ) {
					$css_prop = self::PROP_TO_CSS[ $prop ] ?? null;
					$value    = $this->style_val( $value );
					if ( $css_prop && '' !== $value ) {
						$this->css[ self::BP_MEDIA[ $bp ] ][] = ".$cls{{$css_prop}:{$value}!important}";
					}
				}
			}
		}
		foreach ( self::HIDE_MEDIA as $device => $media ) {
			if ( ! empty( $hide[ $hide_key( $device ) ] ) ) {
				$this->css[ $media ][] = ".$cls{display:none!important}";
			}
		}
		if ( $auto_stack ) {
			$this->css['max-width:767px'][] = ".$cls{flex-direction:column!important}";
		}
		return $cls;
	}

	/** Inject a class onto the first HTML tag in saved block markup. */
	private function cls( string $html, string $class ): string {
		if ( '' === $class ) {
			return $html;
		}
		if ( preg_match( '/^(<[a-z0-9-]+\s[^>]*class=")([^"]*)"/i', $html ) ) {
			return preg_replace( '/^(<[a-z0-9-]+\s[^>]*class=")([^"]*)"/i', '$1$2 ' . $class . '"', $html, 1 );
		}
		return preg_replace( '/^<([a-z0-9-]+)/i', '<$1 class="' . $class . '"', $html, 1 );
	}

	private string $current_cls = '';

	private function block( Node $n ): string {
		$prev              = $this->current_cls;
		$this->current_cls = $this->responsive_class( $n );
		$out               = $this->dispatch( $n );
		$this->current_cls = $prev;
		return $out;
	}

	private function dispatch( Node $n ): string {
		switch ( $n->type ) {
			case 'container':
				return $this->container( $n );
			case 'column':
				return $this->column_block( $n );
			case 'heading':
				return $this->heading( $n );
			case 'text':
				return $this->text( $n );
			case 'image':
				return $this->image( $n );
			case 'button':
				return $this->button( $n );
			case 'divider':
				return $this->wrap( 'core/separator', $this->style_wrapper_attrs( $n ), '<hr class="wp-block-separator has-alpha-channel-opacity"/>' );
			case 'spacer':
				$height = $this->style_val( $n->props['height'] ?? '' );
				if ( '' === $height ) {
					$height = '50px';
				}
				return $this->wrap( 'core/spacer', array( 'height' => $height ), '<div style="height:' . esc_attr( $height ) . '" aria-hidden="true" class="wp-block-spacer"></div>' );
			case 'media':
				return $this->media( $n );
			case 'gallery':
				return $this->gallery( $n );
			case 'list':
				return $this->list( $n );
			case 'html':
				return $this->html_widget( $n );
			case 'anchor':
				return $this->wrap( 'core/html', array(), '<a id="' . esc_attr( $n->props['name'] ?? '' ) . '"></a>' );
			case 'shortcode':
				return $this->shortcode_block( $n );
			case 'icon':
				return $this->unsupported( $n, 'icon rendering needs a block plugin or custom block' );
			case 'card':
				return $this->card( $n );
			case 'counter':
				return $this->counter( $n );
			case 'testimonial':
				return $this->quote( $n, 'testimonial' );
			case 'tabs':
				return $this->tabs( $n );
			case 'accordion':
				return $this->accordion( $n );
			case 'cta':
				return $this->cta( $n );
			case 'alert':
				return $this->alert( $n );
			case 'quote':
				return $this->quote( $n, 'quote' );
			case 'social-links':
				return $this->social_links( $n );
			case 'pricing-table':
				return $this->pricing_table( $n );
			case 'map':
				return $this->map( $n );
			case 'navigation':
				return $this->navigation( $n );
			case 'posts':
				return $this->posts( $n );
			case 'form':
				return $this->form( $n );
			case 'login':
				return $this->login( $n );
			case 'slides':
				return $this->slides( $n );
			case 'animated-headline':
				return $this->animated_headline( $n );
			case 'toc':
				return '<!-- SANESTLY:TOC title="' . esc_attr( (string) ( $n->props['title'] ?? 'Table of Contents' ) ) . '" -->';
			case 'wc-products':
				return $this->wc_products( $n );
			case 'logo':
				return $this->wrap( 'core/site-logo', array( 'width' => 160 ), '<figure class="wp-block-site-logo"><img src="' . esc_url( $n->props['url'] ?? '' ) . '" alt="" /></figure>' );
			case 'search':
				return $this->wrap(
					'core/search',
					array(
						'label' => '',
						'showLabel' => false,
						'placeholder' => (string) ( $n->props['placeholder'] ?? '' ),
						'buttonText' => 'Search',
					),
					'<form class="wp-block-search"><input class="wp-block-search__input" type="search" placeholder="' . esc_attr( $n->props['placeholder'] ?? '' ) . '"/><button class="wp-block-search__button wp-element-button">Search</button></form>'
				);
			case 'audio':
				return $this->wrap( 'core/audio', array( 'src' => (string) ( $n->props['url'] ?? '' ) ), '<figure class="wp-block-audio"><audio controls src="' . esc_url( $n->props['url'] ?? '' ) . '"></audio></figure>' );
			case 'rating':
				return $this->wrap( 'core/paragraph', $this->style_wrapper_attrs( $n ), '<p>' . str_repeat( '★', (int) floor( (float) ( $n->props['rating'] ?? 0 ) ) ) . ' ' . esc_html( $n->props['rating'] ?? '' ) . '/' . esc_html( $n->props['scale'] ?? '5' ) . ( '' !== ( $n->props['title'] ?? '' ) ? ' - ' . esc_html( $n->props['title'] ) : '' ) . '</p>' );
			case 'noop':
				return '';
			case 'unknown':
				return $this->unsupported( $n, 'unmapped widget' );
			default:
				return $this->unsupported( $n, 'no serializer for type ' . $n->type );
		}
	}

	private function card( Node $n ): string {
		$marker = '';
		$inner  = '';
		if ( ! empty( $n->props['image']['url'] ) ) {
			$inner .= '<figure class="wp-block-image size-large"><img src="' . esc_url( $n->props['image']['url'] ) . '" alt=""/></figure>';
		}
		[ $heading, $m ] = $this->sanitize_markup( $n, (string) ( $n->props['heading'] ?? '' ), true );
		$marker         .= $m;
		if ( '' !== $heading ) {
			if ( '' !== ( $n->props['link']['url'] ?? '' ) ) {
				$heading = '<a href="' . esc_url( $n->props['link']['url'] ) . '">' . $heading . '</a>';
			}
			$lvl     = max( 1, min( 6, (int) ( $n->props['level'] ?? 3 ) ) );
			$inner  .= '<h' . $lvl . ' class="wp-block-heading">' . $heading . '</h' . $lvl . '>';
		}
		[ $body, $m ]    = $this->sanitize_markup( $n, (string) ( $n->props['html'] ?? '' ) );
		$marker         .= $m;
		$inner          .= '<p>' . $body . '</p>';
		return $marker . $this->wrap( 'core/group', $this->style_wrapper_attrs( $n ), '<div class="wp-block-group is-layout-flow">' . $inner . '</div>' );
	}

	private function counter( Node $n ): string {
		$num  = esc_html( (string) ( $n->props['prefix'] ?? '' ) . (string) ( $n->props['number'] ?? '' ) . (string) ( $n->props['suffix'] ?? '' ) );
		$inner = '<p class="has-large-font-size"><strong>' . $num . '</strong></p>';
		if ( '' !== ( $n->props['title'] ?? '' ) ) {
			$inner .= '<p>' . esc_html( $n->props['title'] ) . '</p>';
		}
		return $this->wrap( 'core/group', $this->style_wrapper_attrs( $n ), '<div class="wp-block-group is-layout-flow">' . $inner . '</div>' );
	}

	private function quote( Node $n, string $kind ): string {
		$marker          = '';
		[ $body, $m ]    = $this->sanitize_markup( $n, (string) ( $n->props['html'] ?? '' ) );
		$marker         .= $m;
		$inner           = '<p>' . $body . '</p>';
		[ $cite, $m ]    = $this->sanitize_markup( $n, trim( (string) ( $n->props['author'] ?? '' ) . ( '' !== (string) ( $n->props['job'] ?? '' ) ? ', ' . $n->props['job'] : '' ) ), true );
		$marker         .= $m;
		if ( ! empty( $n->props['image']['url'] ) ) {
			$inner .= '<img src="' . esc_url( $n->props['image']['url'] ) . '" alt="' . esc_attr( $cite ) . '" style="width:56px;height:56px;border-radius:50%;object-fit:cover"/>';
		}
		if ( '' !== $cite ) {
			$inner .= '<cite>' . $cite . '</cite>';
		}
		$attrs = $this->style_wrapper_attrs( $n );
		if ( '' !== $cite ) {
			$attrs['citation'] = $cite;
		}
		return $marker . $this->wrap( 'core/quote', $attrs, '<blockquote class="wp-block-quote">' . $inner . '</blockquote>' );
	}

	private function tabs( Node $n ): string {
		// No native tabs block - degrade to titled sections inside a group.
		$marker = '';
		$inner  = '';
		foreach ( (array) ( $n->props['items'] ?? array() ) as $item ) {
			[ $tab_html, $m ] = $this->sanitize_markup( $n, (string) $item['html'] );
			$marker          .= $m;
			$inner           .= '<h4 class="wp-block-heading">' . esc_html( $item['title'] ) . '</h4>' . $tab_html;
		}
		return $marker . $this->wrap( 'core/group', $this->style_wrapper_attrs( $n ), '<div class="wp-block-group is-layout-flow">' . $inner . '</div>' );
	}

	private function accordion( Node $n ): string {
		$marker = '';
		$inner  = '';
		foreach ( (array) ( $n->props['items'] ?? array() ) as $item ) {
			[ $item_html, $m ] = $this->sanitize_markup( $n, (string) $item['html'] );
			$marker           .= $m;
			$inner            .= $this->wrap(
				'core/details',
				array( 'summary' => (string) $item['title'] ),
				'<details class="wp-block-details"><summary>' . esc_html( $item['title'] ) . '</summary><p>' . $item_html . '</p></details>'
			);
		}
		return $marker . $this->wrap( 'core/group', $this->style_wrapper_attrs( $n ), '<div class="wp-block-group is-layout-flow">' . $inner . '</div>' );
	}

	private function cta( Node $n ): string {
		$marker = '';
		$inner  = '';
		if ( '' !== ( $n->props['heading'] ?? '' ) ) {
			$inner .= '<h2 class="wp-block-heading">' . esc_html( $n->props['heading'] ) . '</h2>';
		}
		if ( '' !== ( $n->props['html'] ?? '' ) ) {
			[ $cta_html, $m ] = $this->sanitize_markup( $n, (string) $n->props['html'] );
			$marker          .= $m;
			$inner           .= '<p>' . $cta_html . '</p>';
		}
		$link = $n->props['link']['url'] ?? '';
		if ( '' !== ( $n->props['button_text'] ?? '' ) ) {
			$inner .= '<!-- wp:buttons --><div class="wp-block-buttons"><!-- wp:button --><div class="wp-block-button"><a class="wp-block-button__link wp-element-button" href="' . esc_url( $link ) . '">' . esc_html( $n->props['button_text'] ) . '</a></div><!-- /wp:button --></div><!-- /wp:buttons -->';
		}
		return $marker . $this->wrap( 'core/group', $this->style_wrapper_attrs( $n ) + array( 'layout' => array( 'type' => 'constrained' ) ), '<div class="wp-block-group is-layout-constrained">' . $inner . '</div>' );
	}

	private function alert( Node $n ): string {
		$inner = '';
		if ( '' !== ( $n->props['heading'] ?? '' ) ) {
			$inner .= '<p><strong>' . esc_html( $n->props['heading'] ) . '</strong></p>';
		}
		[ $body, $marker ] = $this->sanitize_markup( $n, (string) ( $n->props['html'] ?? '' ) );
		$inner .= '<p>' . $body . '</p>';
		return $marker . $this->wrap( 'core/group', $this->style_wrapper_attrs( $n ) + array( 'layout' => array( 'type' => 'constrained' ) ), '<div class="wp-block-group is-layout-constrained">' . $inner . '</div>' );
	}

	private function social_links( Node $n ): string {
		$inner = '';
		foreach ( (array) ( $n->props['items'] ?? array() ) as $item ) {
			$service = (string) ( $item['service'] ?? '' );
			$inner  .= $this->wrap(
				'core/social-link',
				array(
					'url' => (string) ( $item['url'] ?? '' ),
					'service' => $service,
				),
				'<li class="wp-social-link wp-social-link-' . esc_attr( $service ) . '"><a href="' . esc_url( $item['url'] ?? '' ) . '"><span class="wp-block-social-link-label screen-reader-text">' . esc_html( $service ) . '</span></a></li>'
			);
		}
		return $this->wrap( 'core/social-links', array(), '<ul class="wp-block-social-links">' . $inner . '</ul>' );
	}

	private function pricing_table( Node $n ): string {
		$inner = '';
		if ( '' !== ( $n->props['heading'] ?? '' ) ) {
			$inner .= '<h3 class="wp-block-heading">' . esc_html( $n->props['heading'] ) . '</h3>';
		}
		$price = trim( (string) ( $n->props['currency'] ?? '' ) . (string) ( $n->props['price'] ?? '' ) . ( '' !== (string) ( $n->props['period'] ?? '' ) ? '/' . $n->props['period'] : '' ) );
		if ( '' !== $price ) {
			$inner .= '<p class="has-large-font-size"><strong>' . esc_html( $price ) . '</strong></p>';
		}
		if ( ! empty( $n->props['features'] ) ) {
			$inner .= '<ul>';
			foreach ( $n->props['features'] as $f ) {
				$inner .= '<li>' . esc_html( $f ) . '</li>';
			}
			$inner .= '</ul>';
		}
		if ( '' !== ( $n->props['button_text'] ?? '' ) ) {
			$inner .= '<p><a href="' . esc_url( $n->props['link']['url'] ?? '' ) . '">' . esc_html( $n->props['button_text'] ) . '</a></p>';
		}
		return $this->wrap( 'core/group', $this->style_wrapper_attrs( $n ), '<div class="wp-block-group is-layout-flow">' . $inner . '</div>' );
	}

	private function map( Node $n ): string {
		$addr = (string) ( $n->props['address'] ?? '' );
		if ( '' === $addr ) {
			return $this->unsupported( $n, 'map without address' );
		}
		$src = 'https://maps.google.com/maps?q=' . rawurlencode( $addr ) . '&z=' . ( (string) ( $n->props['zoom'] ?? '' ) ? (string) $n->props['zoom'] : '14' ) . '&output=embed';
		return $this->wrap( 'core/html', array(), '<iframe src="' . esc_url( $src ) . '" width="600" height="450" style="border:0" loading="lazy" title="' . esc_attr( $addr ) . '"></iframe>' );
	}

	/** Heading anchors collected for table-of-contents. */
	private array $toc_headings = array();

	/** When the doc contains a TOC, give every heading an anchor id. */
	private function prepare_toc( Node $root ): void {
		$this->toc_headings = array();
		$has_toc = false;
		foreach ( $root->walk() as $n ) {
			if ( 'toc' === $n->type ) {
				$has_toc = true;
			}
		}
		if ( ! $has_toc ) {
			return;
		}
		foreach ( $root->walk() as $n ) {
			if ( 'heading' === $n->type && '' !== trim( (string) ( $n->props['text'] ?? '' ) ) ) {
				$anchor = sanitize_title( (string) $n->props['text'] );
				if ( '' === $anchor ) {
					continue;
				}
				$n->props['anchor']         = $anchor;
				$this->toc_headings[]       = array(
					'text' => (string) $n->props['text'],
					'anchor' => $anchor,
					'level' => (int) ( $n->props['level'] ?? 2 ),
				);
			}
		}
	}

	private function resolve_toc( string $out ): string {
		if ( false === strpos( $out, 'SANESTLY:TOC' ) ) {
			return $out;
		}
		$items = '';
		foreach ( $this->toc_headings as $h ) {
			$items .= '<li style="margin-left:' . ( ( $h['level'] - 1 ) * 12 ) . 'px"><a href="#' . esc_attr( $h['anchor'] ) . '">' . esc_html( $h['text'] ) . '</a></li>';
		}
		$block = '<!-- wp:list --><ul>' . $items . '</ul><!-- /wp:list -->';
		return (string) preg_replace(
			'/<!-- SANESTLY:TOC title="([^"]*)" -->/',
			'<!-- wp:group --><div class="wp-block-group"><p><strong>$1</strong></p>' . $block . '</div><!-- /wp:group -->',
			$out
		);
	}

	private function posts( Node $n ): string {
		$per_page = max( 1, (int) ( $n->props['per_page'] ?? 3 ) );
		$columns  = max( 1, (int) ( $n->props['columns'] ?? 3 ) );
		$template = '<!-- wp:post-template {"layout":{"type":"grid","columnCount":' . $columns . '}} -->'
			. '<!-- wp:post-featured-image /-->'
			. '<!-- wp:post-title {"isLink":true} /-->'
			. '<!-- wp:post-excerpt {"showMoreOnNewLine":false} /-->'
			. '<!-- wp:post-date /-->'
			. '<!-- /wp:post-template -->'
			. '<!-- wp:query-pagination --><div class="wp-block-query-pagination"><!-- wp:query-pagination-previous /--><!-- wp:query-pagination-numbers /--><!-- wp:query-pagination-next /--></div><!-- /wp:query-pagination -->';
		return $this->wrap(
			'core/query',
			array(
				'queryId'   => 0,
				'query'     => array(
					'perPage' => $per_page,
					'pages' => 0,
					'offset' => 0,
					'postType' => 'post',
					'order' => 'desc',
					'orderBy' => 'date',
					'author' => '',
					'search' => '',
					'exclude' => array(),
					'sticky' => '',
					'inherit' => false,
				),
				'namespace' => 'core/posts',
			),
			'<div class="wp-block-query">' . $template . '</div>'
		);
	}

	private function form( Node $n ): string {
		$fields  = (array) ( $n->props['fields'] ?? array() );
		$complex = false;
		foreach ( $fields as $f ) {
			if ( in_array( $f['type'], array( 'file', 'upload', 'acceptance', 'honeypot', 'recaptcha', 'date', 'time', 'select' ), true ) ) {
				$complex = true;
			}
		}
		foreach ( (array) ( $n->props['actions'] ?? array() ) as $a ) {
			if ( ! in_array( $a, array( 'email', 'email2', 'redirect', 'webhook', 'save-to-database' ), true ) ) {
				$complex = true;
			}
		}
		if ( $complex ) {
			return $this->unsupported( $n, 'complex form - migrate to a forms plugin' );
		}
		// Simple contact/email-capture form: emit native form markup.
		$inner = '<form class="sanestly-form" method="post" action="#">';
		foreach ( $fields as $f ) {
			$req   = ! empty( $f['required'] ) ? ' required' : '';
			$label = esc_html( (string) ( $f['label'] ?? '' ) );
			$type  = 'textarea' === $f['type'] ? 'textarea' : 'input';
			$inner .= '<p><label>' . $label . '<br/>';
			$inner .= 'textarea' === $type
				? '<textarea name="' . esc_attr( sanitize_title( $label ) ) . '"' . $req . ' placeholder="' . esc_attr( (string) ( $f['placeholder'] ?? '' ) ) . '"></textarea>'
				: '<input type="' . esc_attr( in_array( $f['type'], array( 'email', 'url', 'tel', 'number' ), true ) ? $f['type'] : 'text' ) . '" name="' . esc_attr( sanitize_title( $label ) ) . '"' . $req . ' placeholder="' . esc_attr( (string) ( $f['placeholder'] ?? '' ) ) . '"/>';
			$inner .= '</label></p>';
		}
		$inner .= '<p><button type="submit">' . esc_html( (string) ( $n->props['button'] ?? 'Send' ) ) . '</button></p></form>';
		$this->emitted_forms++;
		return $this->wrap(
			'core/html',
			array( 'metadata' => array( 'name' => 'sanestly/form' ) ),
			'<!-- SANESTLY:FORM ' . esc_attr( (string) ( $n->props['name'] ?? 'form' ) ) . ' (no backend action - wire to a forms plugin or endpoint) -->' . $inner
		);
	}

	private function login( Node $n ): string {
		$redir = (string) ( $n->props['redirect'] ?? '' );
		$inner = '<form class="sanestly-login" method="post" action="' . esc_url( wp_login_url() ) . '">'
			. '<p><label>Username or Email Address<br/><input type="text" name="log" required/></label></p>'
			. '<p><label>Password<br/><input type="password" name="pwd" required/></label></p>'
			. ( '' !== $redir ? '<input type="hidden" name="redirect_to" value="' . esc_attr( $redir ) . '"/>' : '' )
			. '<p><button type="submit">Log In</button></p></form>';
		return $this->wrap( 'core/html', array( 'metadata' => array( 'name' => 'sanestly/login' ) ), $inner );
	}

	private function slides( Node $n ): string {
		// Carousel degrades to a vertical stack of slides - content preserved,
		// sliding behavior lost. Marked for review rather than silently dropped.
		$marker = '';
		$inner  = '';
		foreach ( (array) ( $n->props['items'] ?? array() ) as $i => $sl ) {
			$slide = '';
			if ( ! empty( $sl['image']['url'] ) ) {
				$slide .= '<figure class="wp-block-image"><img src="' . esc_url( $sl['image']['url'] ) . '" alt=""/></figure>';
			}
			if ( '' !== ( $sl['heading'] ?? '' ) ) {
				$slide .= '<h3 class="wp-block-heading">' . esc_html( $sl['heading'] ) . '</h3>';
			}
			if ( '' !== ( $sl['html'] ?? '' ) ) {
				[ $slide_html, $m ] = $this->sanitize_markup( $n, (string) $sl['html'] );
				$marker            .= $m;
				$slide             .= '<p>' . $slide_html . '</p>';
			}
			$inner .= '<!-- wp:group --><div class="wp-block-group sanestly-slide">' . $slide . '</div><!-- /wp:group -->';
		}
		$this->emitted_degraded++;
		return $marker . '<!-- SANESTLY:DEGRADED slides -> static stack -->'
			. $this->wrap( 'core/group', $this->style_wrapper_attrs( $n ), '<div class="wp-block-group">' . $inner . '</div>' );
	}

	private function animated_headline( Node $n ): string {
		// Content preserved as static text; rotation animation marked degraded.
		$before   = (string) ( $n->props['before'] ?? '' );
		$rotating = (array) ( $n->props['rotating'] ?? array() );
		$lvl      = max( 1, min( 6, (int) ( $n->props['level'] ?? 2 ) ) );
		$text     = trim( $before . ' ' . implode( ' / ', $rotating ) );
		$this->emitted_degraded++;
		return '<!-- SANESTLY:DEGRADED animated-headline -> static heading -->'
			. $this->wrap( 'core/heading', array( 'level' => $lvl ), '<h' . $lvl . ' class="wp-block-heading">' . esc_html( $text ) . '</h' . $lvl . '>' );
	}

	private function wc_products( Node $n ): string {
		if ( ! function_exists( 'wc_get_products' ) ) {
			return $this->unsupported( $n, 'WooCommerce not active on target' );
		}
		$per     = max( 1, (int) ( $n->props['per_page'] ?? 4 ) );
		$columns = max( 1, (int) ( $n->props['columns'] ?? 4 ) );
		// WooCommerce product-collection block = native WC grid.
		$inner = '<div class="wp-block-woocommerce-product-collection">'
			. '<!-- wp:woocommerce/product-template -->'
			. '<!-- wp:woocommerce/product-image /--><!-- wp:post-title {"isLink":true} /--><!-- wp:woocommerce/product-price /--><!-- wp:woocommerce/product-button /-->'
			. '<!-- /wp:woocommerce/product-template --></div>';
		return $this->wrap(
			'woocommerce/product-collection',
			array(
				'queryId' => 0,
				'query'   => array(
					'perPage' => $per,
					'pages' => 0,
					'offset' => 0,
					'postType' => 'product',
					'order' => 'desc',
					'orderBy' => 'date',
				),
				'displayLayout' => array(
					'type' => 'flex',
					'columns' => $columns,
				),
			),
			$inner
		);
	}

	private function navigation( Node $n ): string {
		$items = (array) ( $n->props['items'] ?? array() );
		if ( ! $items ) {
			return $this->unsupported( $n, 'menu could not be resolved' );
		}
		$inner = '';
		foreach ( $items as $item ) {
			$inner .= $this->wrap(
				'core/navigation-link',
				array(
					'label' => (string) ( $item['label'] ?? '' ),
					'url' => (string) ( $item['url'] ?? '' ),
					'type' => 'custom',
				),
				'<a class="wp-block-navigation-item__content" href="' . esc_url( $item['url'] ?? '' ) . '">' . esc_html( $item['label'] ?? '' ) . '</a>'
			);
		}
		return $this->wrap(
			'core/navigation',
			array(
				'layout' => array(
					'type' => 'flex',
					'orientation' => 'vertical' === ( $n->props['layout'] ?? '' ) ? 'vertical' : 'horizontal',
				),
				'overlayMenu' => 'mobile',
			),
			'<nav class="wp-block-navigation">' . $inner . '</nav>'
		);
	}

	private function children( Node $n ): string {
		$out = '';
		foreach ( $n->children as $c ) {
			$out .= $this->block( $c );
		}
		return $out;
	}

	private function container( Node $n ): string {
		// v3 section-of-columns -> core/columns; otherwise core/group.
		$cols = array_filter( $n->children, static fn( $c ) => 'column' === $c->type );
		if ( 'section' === ( $n->props['variant'] ?? '' ) && count( $cols ) > 1 ) {
			// Gutenberg stacks columns at <=781px; Elementor stacks at <=767px. Disable the
			// native stack and emit our own rule so tablet widths (768-781) match the source.
			$sel = 'snel-' . substr( md5( wp_json_encode( $n->source ) . 'cols' ), 0, 8 );
			$cls = '' !== $this->current_cls ? $sel . ' ' . $this->current_cls : $sel;
			$this->css['max-width:767px'][] = ".$sel{flex-wrap:wrap}.$sel>.wp-block-column{flex-basis:100%!important;flex-grow:0;flex-shrink:1}";
			$inner = '<div class="wp-block-columns is-not-stacked-on-mobile ' . $cls . '">';
			foreach ( $cols as $c ) {
				$inner .= $this->block( $c );
			}
			$attrs                 = $this->style_wrapper_attrs( $n );
			$attrs['isStackedOnMobile'] = false;
			$attrs['className']         = $cls;
			$this->current_cls          = ''; // already applied.
			return $this->wrap( 'core/columns', $attrs, $inner . '</div>' );
		}
		$layout = $this->layout_attrs( $n );
		// Single-column section: unwrap the column wrapper into the group.
		$children = $n->children;
		if ( 1 === count( $cols ) && count( $children ) === 1 ) {
			$only     = reset( $cols );
			$children = $only->children;
		}
		$inner = '';
		foreach ( $children as $c ) {
			$inner .= $this->block( $c );
		}
		return $this->wrap( 'core/group', $this->style_wrapper_attrs( $n ) + $layout, '<div class="wp-block-group">' . $inner . '</div>' );
	}

	private function layout_attrs( Node $n ): array {
		$layout = $n->styles['layout'] ?? array();
		$attrs  = array( 'layout' => array( 'type' => 'constrained' ) );
		if ( 'full' === ( $layout['content_width'] ?? '' ) || 'full_width' === ( $layout['layout'] ?? '' ) ) {
			$attrs['layout']['type'] = 'default';
		}
		if ( ! empty( $layout['flex_direction'] ) || ! empty( $layout['flex_gap'] ) ) {
			$attrs['layout'] = array(
				'type'        => 'flex',
				'orientation' => 'column' === ( $layout['flex_direction'] ?? '' ) ? 'vertical' : 'horizontal',
			);
		}
		return $attrs;
	}

	private function column_block( Node $n ): string {
		// Build children first so pending style mods are set right before wrap() consumes them.
		$inner = '<div class="wp-block-column">' . $this->children( $n ) . '</div>';
		return $this->wrap( 'core/column', $this->column_attrs( $n ), $inner );
	}

	private function column_attrs( Node $n ): array {
		$attrs = $this->style_wrapper_attrs( $n );
		if ( isset( $n->props['width'] ) && is_numeric( $n->props['width'] ) ) {
			$attrs['width'] = (float) $n->props['width'] . '%';
		}
		return $attrs;
	}

	private function heading( Node $n ): string {
		[ $text, $marker ] = $this->sanitize_markup( $n, (string) ( $n->props['text'] ?? '' ), true );
		if ( '' !== ( $n->props['link']['url'] ?? '' ) ) {
			$text = '<a href="' . esc_url( $n->props['link']['url'] ) . '">' . $text . '</a>';
		}
		$attrs = array( 'level' => (int) ( $n->props['level'] ?? 2 ) ) + $this->style_wrapper_attrs( $n );
		if ( in_array( $n->props['align'] ?? '', array( 'left', 'right', 'center', 'justify' ), true ) ) {
			$attrs['textAlign'] = $n->props['align'];
		}
		$anchor = '';
		if ( '' !== ( $n->props['anchor'] ?? '' ) ) {
			$attrs['anchor'] = $n->props['anchor'];
			$anchor          = ' id="' . esc_attr( $n->props['anchor'] ) . '"';
		}
		$h   = 'h' . ( $attrs['level'] );
		$cls = 'wp-block-heading' . ( isset( $attrs['textAlign'] ) ? ' has-text-align-' . $attrs['textAlign'] : '' );
		return $marker . $this->wrap( 'core/heading', $attrs, "<{$h}{$anchor} class=\"{$cls}\">{$text}</{$h}>" );
	}

	private function text( Node $n ): string {
		[ $html, $marker ] = $this->sanitize_markup( $n, trim( (string) ( $n->props['html'] ?? '' ) ) );
		$attrs = $this->style_wrapper_attrs( $n );
		$mods  = $this->pending_mods;
		// Strip a single outer <p> wrapper; multiple/stray <p> runs are
		// handled segment-wise below so a <p> never nests inside another
		// (wp_kses keeps stray <p>/</p> verbatim - e.g. "<p>a</p><p>b</p>tail").
		if ( preg_match( '/^<p[^>]*>(.*)<\/p>$/s', $html, $m ) ) {
			$html = $m[1];
		}
		if ( ! preg_match( '/<(div|section|table|blockquote|figure|h[1-6])[\s>]/', $html ) ) {
			if ( preg_match( '#<(ul|ol)[\s>]#', $html ) ) {
				return $marker . $this->mixed_list_text( $html, $attrs, $mods );
			}
			if ( preg_match( '/<\/?p[\s>]/i', $html ) ) {
				return $marker . $this->paragraph_blocks( $html, $attrs, $mods );
			}
			return $marker . $this->wrap( 'core/paragraph', $attrs, '<p>' . $html . '</p>' );
		}
		return $marker . $this->wrap( 'core/html', array(), $html );
	}

	/**
	 * Emit one core/paragraph per <p>-delimited segment of inline content.
	 * Splitting on both <p> and </p> flattens stray/unclosed paragraph
	 * tags, so emitted markup can never contain <p> inside <p>.
	 */
	private function paragraph_blocks( string $html, array $attrs, array $mods ): string {
		$out = '';
		foreach ( preg_split( '/<\/?p[^>]*>/i', $html ) as $seg ) {
			if ( '' === trim( wp_strip_all_tags( $seg ) ) && ! preg_match( '/<(img|video|audio|br|hr)[\s>\/]/i', $seg ) ) {
				continue;
			}
			$this->pending_mods = $mods;
			$out               .= $this->wrap( 'core/paragraph', $attrs, '<p>' . $seg . '</p>' );
		}
		return $out;
	}

	/** Paragraph+list mixtures: paragraphs as core/paragraph, lists as core/list. */
	private function mixed_list_text( string $html, array $attrs, array $mods = array() ): string {
		$out  = '';
		$rest = $html;
		while ( preg_match( '#^(.*?)<(ul|ol)[\s>]#si', $rest, $m ) ) {
			if ( trim( wp_strip_all_tags( $m[1] ) ) !== '' ) {
				$out .= $this->paragraph_blocks( $m[1], $attrs, $mods );
			}
			if ( ! preg_match( '#<' . $m[2] . '[^>]*>(.*?)</' . $m[2] . '>#si', $rest, $lm ) ) {
				break;
			}
			$items = '';
			preg_match_all( '/<li[^>]*>(.*?)<\/li>/s', $lm[1], $li );
			foreach ( $li[1] as $item ) {
				$items .= $this->wrap( 'core/list-item', array(), '<li>' . $item . '</li>' );
			}
			$this->pending_mods = $mods;
			$out               .= $this->wrap( 'core/list', array(), '<ul>' . $items . '</ul>' );
			$rest               = substr( $rest, strpos( $rest, $lm[0] ) + strlen( $lm[0] ) );
		}
		if ( trim( wp_strip_all_tags( $rest ) ) !== '' ) {
			$out .= $this->paragraph_blocks( $rest, $attrs, $mods );
		}
		return $out;
	}

	private function image( Node $n ): string {
		$url   = (string) ( $n->props['url'] ?? '' );
		$id    = $n->props['id'] ?? null;
		$alt   = (string) ( $n->props['alt'] ?? '' );
		$attrs = $this->style_wrapper_attrs( $n );
		if ( $id ) {
			$attrs['id'] = $id;
		}
		$size_class = $id ? ' wp-image-' . $id : '';
		$img        = '<img src="' . esc_url( $url ) . '" alt="' . esc_attr( $alt ) . '" class="' . trim( $size_class ) . '"/>';
		return $this->wrap( 'core/image', $attrs, '<figure class="wp-block-image">' . $img . '</figure>' );
	}

	private function button( Node $n ): string {
		$url    = (string) ( $n->props['url'] ?? '' );
		$target = '' !== ( $n->props['target'] ?? '' ) ? ' target="' . esc_attr( $n->props['target'] ) . '"' : '';
		$rel    = '' !== ( $n->props['rel'] ?? '' ) ? ' rel="' . esc_attr( $n->props['rel'] ) . '"' : '';
		[ $label, $marker ] = $this->sanitize_markup( $n, (string) ( $n->props['text'] ?? '' ), true );
		$btn    = $this->wrap(
			'core/button',
			$this->style_wrapper_attrs( $n ),
			'<div class="wp-block-button"><a class="wp-block-button__link wp-element-button" href="' . esc_url( $url ) . '"' . $target . $rel . '>' . $label . '</a></div>'
		);
		return $marker . $this->wrap( 'core/buttons', array(), '<div class="wp-block-buttons">' . $btn . '</div>' );
	}

	private function media( Node $n ): string {
		$url = (string) ( $n->props['url'] ?? '' );
		if ( in_array( $n->props['provider'] ?? '', array( 'youtube', 'vimeo' ), true ) && '' !== $url ) {
			$provider = 'youtube' === $n->props['provider'] ? 'youtube' : 'vimeo';
			return $this->wrap(
				'core/embed',
				array(
					'url' => $url,
					'type' => 'video',
					'providerNameSlug' => $provider,
				),
				'<figure class="wp-block-embed is-type-video is-provider-' . $provider . '"><div class="wp-block-embed__wrapper">' . esc_url( $url ) . '</div></figure>'
			);
		}
		if ( '' !== $url ) {
			return $this->wrap( 'core/video', array(), '<figure class="wp-block-video"><video controls src="' . esc_url( $url ) . '"></video></figure>' );
		}
		return $this->unsupported( $n, 'media without url' );
	}

	private function gallery( Node $n ): string {
		$items = (array) ( $n->props['items'] ?? array() );
		if ( ! $items ) {
			$items = array_map( static fn( $id ) => array( 'id' => $id ), (array) ( $n->props['ids'] ?? array() ) );
		}
		$ids  = array();
		$figs = '';
		foreach ( $items as $it ) {
			$id  = (int) ( $it['id'] ?? 0 );
			$url = (string) ( $it['url'] ?? '' );
			if ( $id ) {
				$ids[]  = $id;
				$figs  .= '<!-- wp:image {"id":' . $id . '} --><figure class="wp-block-image"><img class="wp-image-' . $id . '"' . ( $url ? ' src="' . esc_url( $url ) . '"' : '' ) . '/></figure><!-- /wp:image -->';
			} elseif ( '' !== $url ) {
				$figs .= '<!-- wp:image --><figure class="wp-block-image"><img src="' . esc_url( $url ) . '" alt=""/></figure><!-- /wp:image -->';
			}
		}
		return $this->wrap( 'core/gallery', array_filter( array( 'ids' => $ids ) ), '<figure class="wp-block-gallery has-nested-images columns-default">' . $figs . '</figure>' );
	}

	private function list( Node $n ): string {
		$marker = '';
		$items  = '';
		foreach ( (array) ( $n->props['items'] ?? array() ) as $item ) {
			[ $text, $m ] = $this->sanitize_markup( $n, (string) ( $item['text'] ?? '' ), true );
			$marker      .= $m;
			if ( '' !== ( $item['link']['url'] ?? '' ) ) {
				$text = '<a href="' . esc_url( $item['link']['url'] ) . '">' . $text . '</a>';
			}
			$items .= $this->wrap( 'core/list-item', array(), '<li>' . $text . '</li>' );
		}
		return $marker . $this->wrap( 'core/list', $this->style_wrapper_attrs( $n ), '<ul>' . $items . '</ul>' );
	}

	/** Widgets that emitted UNSUPPORTED/DEGRADED markers during serialize(). */
	private array $emitted_unsupported = array();
	private array $emitted_sanitized   = array();
	private int $emitted_degraded      = 0;
	private int $emitted_forms         = 0;

	public function report(): array {
		return array(
			'unsupported' => $this->emitted_unsupported,
			'sanitized'   => array_values( array_unique( $this->emitted_sanitized ) ),
			'degraded'    => $this->emitted_degraded,
			'forms'       => $this->emitted_forms,
			'css_rules'   => array_sum( array_map( 'count', $this->css ) ),
			'css_dropped' => $this->css_dropped,
		);
	}

	/**
	 * Style declarations rejected by the SafeHtml value allowlist.
	 * Counted so dropped responsive/custom styling is reported, not silent.
	 */
	private int $css_dropped = 0;

	/**
	 * Sanitize one Elementor style value for a generated declaration.
	 * A non-empty value the allowlist rejects counts as dropped styling.
	 *
	 * @param mixed $value
	 */
	private function style_val( $value ): string {
		$v = SafeHtml::style_value( $value );
		if ( '' === $v && is_scalar( $value ) && '' !== trim( (string) $value ) ) {
			$this->css_dropped++;
		}
		return $v;
	}

	private function unsupported( Node $n, string $reason ): string {
		$wt                            = (string) ( $n->source['widgetType'] ?? $n->type );
		$this->emitted_unsupported[]   = $wt;
		return $this->wrap(
			'core/html',
			array( 'metadata' => array( 'name' => 'sanestly/unsupported' ) ),
			'<!-- SANESTLY:UNSUPPORTED ' . esc_attr( $wt ) . ' (' . esc_attr( $reason ) . ') source=' . esc_attr( (string) wp_json_encode( $n->source ) ) . ' -->'
		);
	}

	/**
	 * Elementor HTML widget: raw markup never passes through verbatim.
	 * Allowlisted formatting is kept; everything the allowlist strips is
	 * recorded in a non-executable marker so the page lands in Needs
	 * Review instead of silently executing embedded JS/CSS/PHP.
	 */
	private function html_widget( Node $n ): string {
		$raw = (string) ( $n->props['html'] ?? '' );
		if ( '' === trim( $raw ) ) {
			return '';
		}
		[ $safe, $marker ] = $this->sanitize_markup( $n, $raw );
		if ( '' === trim( $safe ) ) {
			return '' !== $marker ? $marker : $this->unsupported( $n, 'empty HTML widget' );
		}
		return $marker . $this->wrap( 'core/html', array(), $safe );
	}

	/**
	 * Shortcode widget: plain shortcode syntax carries over, but embedded
	 * markup/code and Elementor-runtime shortcodes are flagged for review.
	 */
	private function shortcode_block( Node $n ): string {
		$raw = trim( (string) ( $n->props['shortcode'] ?? '' ) );
		if ( '' === $raw ) {
			return '';
		}
		$threats = SafeHtml::scan( $raw );
		if ( preg_match( '/\[\s*\/?\s*elementor/i', $raw ) ) {
			$threats = array_values( array_unique( array_merge( $threats, array( 'elementor-shortcode' ) ) ) );
		}
		$safe = SafeHtml::sanitize_inline( $raw );
		if ( ! $threats ) {
			return $this->wrap( 'core/shortcode', array(), $safe );
		}
		$this->flag_sanitized( $n, $threats );
		$out = $this->review_marker( $n, $threats );
		if ( '' !== trim( $safe ) ) {
			$out .= $this->wrap( 'core/shortcode', array(), $safe );
		}
		return $out;
	}

	/**
	 * Sanitize user-authored markup and pair it with a review marker when
	 * the input carried anything outside the safe allowlist. Returns
	 * [safe_html, marker_block]; marker is '' when nothing was stripped.
	 *
	 * @return array{0:string,1:string}
	 */
	private function sanitize_markup( Node $n, string $raw, bool $inline = false ): array {
		if ( '' === trim( $raw ) ) {
			return array( '', '' );
		}
		$threats = SafeHtml::scan( $raw );
		$safe    = $inline ? SafeHtml::sanitize_inline( $raw ) : SafeHtml::sanitize( $raw );
		if ( ! $threats ) {
			return array( $safe, '' );
		}
		$this->flag_sanitized( $n, $threats );
		return array( $safe, $this->review_marker( $n, $threats ) );
	}

	/** Record a widget whose source HTML was partially stripped. */
	private function flag_sanitized( Node $n, array $threats ): void {
		$wt                        = (string) ( $n->source['widgetType'] ?? $n->type );
		$this->emitted_sanitized[] = $wt . ' (removed: ' . implode( ', ', $threats ) . ')';
	}

	/**
	 * Non-executable preservation of quarantined source: the original
	 * Elementor settings JSON is HTML-escaped inside a comment, so no
	 * markup it carries can ever execute, yet the page is inspectable and
	 * the migration record flags it for human review.
	 */
	private function review_marker( Node $n, array $threats ): string {
		$wt = (string) ( $n->source['widgetType'] ?? $n->type );
		return $this->wrap(
			'core/html',
			array( 'metadata' => array( 'name' => 'sanestly/needs-review' ) ),
			'<!-- SANESTLY:UNSUPPORTED ' . esc_attr( $wt ) . ' (stripped disallowed markup: ' . esc_attr( implode( ', ', $threats ) ) . ') source=' . esc_attr( (string) wp_json_encode( $n->source ) ) . ' -->'
		);
	}

	/** [class-string, style-string] pending injection into the next wrap() call. */
	private array $pending_mods = array();

	/** Block-attribute level style keys (theme.json vocabulary, no inline CSS). */
	private function style_wrapper_attrs( Node $n ): array {
		$attrs = array();
		$s     = $n->styles;
		if ( ! empty( $s['color'] ) ) {
			$attrs['style']['color']['text'] = $this->style_val( $s['color']['title_color'] ?? $s['color']['color'] ?? $s['color']['text_color'] ?? '' );
			$attrs['style']['color']         = array_filter( (array) $attrs['style']['color'] );
		}
		$bg = $this->style_val( $s['background']['background_color'] ?? '' );
		if ( '' !== $bg ) {
			$attrs['style']['color']['background'] = $bg;
		}
		if ( ! empty( $s['spacing'] ) ) {
			foreach ( array( 'padding', 'margin' ) as $box ) {
				$v = $this->style_val( $s['spacing'][ $box ] ?? '' );
				if ( '' !== $v ) {
					$attrs['style']['spacing'][ $box ] = $v;
				}
			}
		}
		$fs = $this->style_val( $s['typography']['typography_font_size'] ?? '' );
		if ( '' !== $fs ) {
			$attrs['style']['typography']['fontSize'] = $fs;
		}
		// WP >= 6.9 serializes support styles into markup at save time; render-time
		// injection no longer exists, so we must write class+style ourselves.
		$this->pending_mods = $this->style_html( $n );
		return $attrs;
	}

	/** Computed [classes, inline-css] for a node's base style buckets. */
	private function style_html( Node $n ): array {
		$s   = $n->styles;
		$cls = array();
		$st  = array();
		$c   = $this->style_val( $s['color']['title_color'] ?? $s['color']['color'] ?? $s['color']['text_color'] ?? null );
		if ( '' !== $c ) {
			$cls[] = 'has-text-color';
			$st[]  = 'color:' . $c;
		}
		$bg = $this->style_val( $s['background']['background_color'] ?? '' );
		if ( '' !== $bg ) {
			$cls[] = 'has-background';
			$st[]  = 'background-color:' . $bg;
		}
		foreach ( array( 'padding', 'margin' ) as $box ) {
			$v = $this->style_val( $s['spacing'][ $box ] ?? '' );
			if ( '' !== $v ) {
				$st[] = "$box:" . $v;
			}
		}
		foreach ( array(
			'typography_font_size' => 'font-size',
			'typography_font_weight' => 'font-weight',
			'typography_line_height' => 'line-height',
			'typography_letter_spacing' => 'letter-spacing',
		) as $prop => $css ) {
			$v = $this->style_val( $s['typography'][ $prop ] ?? '' );
			if ( '' !== $v ) {
				$st[] = "$css:" . $v;
			}
		}
		$mh = $this->style_val( $s['layout']['min_height'] ?? '' );
		if ( '' !== $mh ) {
			$st[] = 'min-height:' . $mh;
		}
		return array( implode( ' ', $cls ), implode( ';', $st ) . ( $st ? ';' : '' ) );
	}

	/** Inject class and/or style onto the first HTML tag in saved block markup. */
	private function inject( string $html, string $class = '', string $style = '' ): string {
		if ( '' === $class && '' === $style ) {
			return $html;
		}
		return preg_replace_callback(
			'/^<([a-zA-Z0-9-]+)((?:(?!<).)*?)>/s',
			static function ( array $m ) use ( $class, $style ): string {
				$attrs = $m[2];
				if ( '' !== $class ) {
					$attrs = preg_match( '/class="([^"]*)"/', $attrs )
						? (string) preg_replace_callback(
							'/class="([^"]*)"/',
							static function ( array $cm ) use ( $class ): string {
								return 'class="' . $cm[1] . ' ' . $class . '"';
							},
							$attrs,
							1
						)
						: $attrs . ' class="' . $class . '"';
				}
				if ( '' !== $style ) {
					$attrs = preg_match( '/style="([^"]*)"/', $attrs )
						? (string) preg_replace_callback(
							'/style="([^"]*)"/',
							static function ( array $sm ) use ( $style ): string {
								return 'style="' . $sm[1] . $style . '"';
							},
							$attrs,
							1
						)
						: $attrs . ' style="' . $style . '"';
				}
				return '<' . $m[1] . $attrs . '>';
			},
			$html,
			1
		);
	}

	private function wrap( string $block, array $attrs, string $inner ): string {
		if ( '' !== $this->current_cls ) {
			$attrs['className'] = trim( ( $attrs['className'] ?? '' ) . ' ' . $this->current_cls );
			$inner            = $this->cls( $inner, $this->current_cls );
		}
		if ( $this->pending_mods ) {
			[ $c, $s ]          = $this->pending_mods;
			$inner              = $this->inject( $inner, $c, $s );
			$this->pending_mods = array();
		}
		$name = 0 === strpos( $block, 'core/' ) ? substr( $block, 5 ) : $block;
		// HEX-escaping keeps untrusted attr values from breaking out of the
		// block delimiter comment (`-->` in a value would otherwise
		// terminate the comment early and leak live markup).
		$json = $attrs ? ' ' . wp_json_encode( $attrs, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT ) : '';
		return '<!-- wp:' . $name . $json . ' -->' . $inner . '<!-- /wp:' . $name . ' -->' . "\n";
	}
}
