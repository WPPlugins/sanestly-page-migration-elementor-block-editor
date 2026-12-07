<?php
/**
 * Conservative sanitization of user-authored HTML carried in Elementor
 * settings. Production path is wp_kses() with a narrowed allowlist:
 * content markup only - no script/style/embed/form/svg/math tags, no
 * event-handler attributes, no javascript:/data: URLs, no style attr.
 *
 * Anything the allowlist removes is treated as review evidence, never
 * silently dropped: callers emit a non-executable marker with the
 * original source so a human can repair the migrated page.
 */

namespace Sanestly\Sanitize;

final class SafeHtml {

	/** Narrowed KSES allowlist: structural + formatting markup only. */
	public static function block_tags(): array {
		$text = array(
			'class' => true,
			'id'    => true,
		);
		return array(
			'a'          => $text + array(
				'href'   => true,
				'title'  => true,
				'rel'    => true,
				'target' => true,
			),
			'abbr'       => array( 'title' => true ),
			'address'    => $text,
			'article'    => $text,
			'aside'      => $text,
			'b'          => $text,
			'bdi'        => $text,
			'bdo'        => $text,
			'blockquote' => $text + array( 'cite' => true ),
			'br'         => array( 'class' => true ),
			'caption'    => $text,
			'cite'       => $text,
			'code'       => $text,
			'col'        => array( 'span' => true ),
			'colgroup'   => array( 'span' => true ),
			'dd'         => $text,
			'del'        => $text + array( 'datetime' => true ),
			'details'    => $text + array( 'open' => true ),
			'dfn'        => array( 'title' => true ),
			'div'        => $text,
			'dl'         => $text,
			'dt'         => $text,
			'em'         => $text,
			'figcaption' => $text,
			'figure'     => $text,
			'footer'     => $text,
			'h1'         => $text,
			'h2'         => $text,
			'h3'         => $text,
			'h4'         => $text,
			'h5'         => $text,
			'h6'         => $text,
			'header'     => $text,
			'hr'         => array( 'class' => true ),
			'i'          => $text,
			'img'        => array(
				'src'     => true,
				'alt'     => true,
				'title'   => true,
				'width'   => true,
				'height'  => true,
				'class'   => true,
				'id'      => true,
				'srcset'  => true,
				'sizes'   => true,
				'loading' => true,
			),
			'ins'        => $text + array( 'datetime' => true ),
			'kbd'        => $text,
			'li'         => $text,
			'main'       => $text,
			'mark'       => $text,
			'nav'        => $text,
			'ol'         => $text + array(
				'start'    => true,
				'reversed' => true,
				'type'     => true,
			),
			'p'          => $text,
			'pre'        => $text,
			'q'          => array( 'cite' => true ),
			'rp'         => $text,
			'rt'         => $text,
			'ruby'       => $text,
			's'          => $text,
			'samp'       => $text,
			'section'    => $text,
			'small'      => $text,
			'span'       => $text,
			'strong'     => $text,
			'sub'        => $text,
			'summary'    => $text,
			'sup'        => $text,
			'table'      => $text,
			'tbody'      => $text,
			'td'         => $text + array(
				'colspan' => true,
				'rowspan' => true,
			),
			'tfoot'      => $text,
			'th'         => $text + array(
				'colspan' => true,
				'rowspan' => true,
				'scope'   => true,
			),
			'thead'      => $text,
			'time'       => $text + array( 'datetime' => true ),
			'tr'         => $text,
			'u'          => $text,
			'ul'         => $text,
			'var'        => $text,
			'wbr'        => array(),
		);
	}

	/** Inline-only allowlist for fields that hold phrasing content. */
	public static function inline_tags(): array {
		$block   = self::block_tags();
		$inline  = array( 'a', 'abbr', 'b', 'bdi', 'bdo', 'br', 'cite', 'code', 'del', 'dfn', 'em', 'i', 'ins', 'kbd', 'mark', 'q', 'rp', 'rt', 'ruby', 's', 'samp', 'small', 'span', 'strong', 'sub', 'sup', 'time', 'u', 'var', 'wbr' );
		$allowed = array();
		foreach ( $inline as $tag ) {
			$allowed[ $tag ] = $block[ $tag ];
		}
		return $allowed;
	}

	/**
	 * Sanitize block-level user HTML through a narrowed KSES allowlist.
	 * Outside WordPress (standalone tooling without the wp_kses shim) the
	 * conservative fallback strips every tag - never approximate a
	 * sanitizer when the real one is unavailable.
	 */
	public static function sanitize( string $html ): string {
		if ( '' === trim( $html ) ) {
			return '';
		}
		if ( function_exists( 'wp_kses' ) ) {
			return self::strip_comments( (string) wp_kses( self::strip_comments( $html ), self::block_tags() ) );
		}
		return wp_strip_all_tags( self::strip_comments( $html ), true );
	}

	/** Sanitize phrasing-only fields (titles, button text, list items). */
	public static function sanitize_inline( string $text ): string {
		if ( '' === trim( $text ) ) {
			return '';
		}
		if ( function_exists( 'wp_kses' ) ) {
			return self::strip_comments( (string) wp_kses( self::strip_comments( $text ), self::inline_tags() ) );
		}
		return wp_strip_all_tags( self::strip_comments( $text ) );
	}

	/**
	 * Remove HTML comments. wp_kses does not treat comments as markup
	 * and emits them verbatim, so comment text can carry Gutenberg block
	 * delimiters (`<!-- wp:x -->`) that the editor parses as real blocks.
	 * Applied before kses (comment bodies must not re-enter as markup)
	 * and after, so a filtered kses result can never reintroduce one.
	 * An unterminated opener is cut to end-of-string: left in place it
	 * would swallow the closing `<!-- /wp:x -->` delimiter we generate.
	 */
	private static function strip_comments( string $html ): string {
		$html = (string) preg_replace( '/<!--.*?-->/s', '', $html );
		return (string) preg_replace( '/<!--.*$/s', '', $html );
	}

	/**
	 * Report which unsafe constructs raw HTML contains. The labels feed
	 * the user-facing review report; empty array = nothing stripped.
	 *
	 * @return string[]
	 */
	public static function scan( string $raw ): array {
		// Decode entities first - KSES validates the decoded form, so an
		// obfuscated 'java&#115;cript:' scheme must flag the same as plain
		// 'javascript:'. $norm is only for detection; output always comes
		// from the sanitizer run on the original string.
		$norm = html_entity_decode( $raw, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		if ( '' === trim( $norm ) ) {
			return array();
		}
		$raw   = $norm;
		$found = array();

		if ( false !== strpos( $raw, '<?' ) ) {
			$found[] = 'php';
		}
		// HTML comments are not markup to kses: they pass through
		// verbatim and can carry `<!-- wp:x -->` block delimiters into
		// post_content, where Gutenberg parses them as real blocks.
		if ( false !== strpos( $raw, '<!--' ) ) {
			$found[] = 'html-comment';
		}
		if ( preg_match( '/<\s*script\b/i', $raw ) ) {
			$found[] = 'script';
		}
		if ( preg_match( '/<\s*style\b/i', $raw ) ) {
			$found[] = 'style-tag';
		}
		if ( preg_match( '/<\s*(svg|math)\b/i', $raw ) ) {
			$found[] = 'svg-math';
		}
		if ( preg_match( '/<\s*(iframe|object|embed|applet|audio|video|source|track|portal|frame|frameset)\b/i', $raw, $m ) ) {
			$found[] = 'embed:' . strtolower( $m[1] );
		}
		if ( preg_match( '/<\s*(form|input|button|textarea|select|option|optgroup|fieldset|label|datalist|output|meter|progress)\b/i', $raw, $m ) ) {
			$found[] = 'form:' . strtolower( $m[1] );
		}
		if ( preg_match( '/<\s*(link|meta|base|template|noscript|xmp|plaintext|title|head|body|html|!doctype)\b/i', $raw, $m ) ) {
			$found[] = 'element:' . strtolower( $m[1] );
		}
		if ( preg_match( '/<[a-zA-Z][^>]*?\son[a-zA-Z]+\s*=/s', $raw ) ) {
			$found[] = 'event-handler';
		}
		// URL schemes are checked the way wp_kses_bad_protocol checks
		// them: whitespace/control characters inside the value are
		// removed first, so 'jav&#9;ascript:' still resolves to
		// javascript:. A contiguous-regex check misses the obfuscated
		// form and lets kses strip the attribute without a review flag.
		static $ok_schemes = array( 'http', 'https', 'ftp', 'ftps', 'mailto', 'news', 'irc', 'irc6', 'ircs', 'gopher', 'nntp', 'feed', 'telnet', 'mms', 'rtsp', 'sms', 'svn', 'tel', 'fax', 'xmpp', 'webcal', 'urn' );
		if ( preg_match_all( '/\b(?:href|src|cite|action|formaction|poster|background|xlink:href|longdesc|srcset)\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s>]+))/is', $raw, $um ) ) {
			foreach ( $um[1] as $i => $dq ) {
				$val     = '' !== $dq ? $dq : ( '' !== $um[2][ $i ] ? $um[2][ $i ] : $um[3][ $i ] );
				$compact = (string) preg_replace( '/[\x00-\x20\x7f]+/', '', $val );
				if ( '' === $compact || in_array( $compact[0], array( '#', '/', '?' ), true ) ) {
					continue;
				}
				if ( ! preg_match( '/^([a-zA-Z][a-zA-Z0-9+.-]*):/', $compact, $sm ) ) {
					continue;
				}
				if ( ! in_array( strtolower( $sm[1] ), $ok_schemes, true ) ) {
					$found[] = 'unsafe-url';
				}
			}
		}
		if ( preg_match( '/\sstyle\s*=/i', $raw ) ) {
			$found[] = 'inline-style';
		}
		if ( preg_match( '/<\s*[a-zA-Z][^>]*\b(?:srcset|src)\s*=\s*["\'][^"\']*\bdata\s*:/i', $raw ) ) {
			$found[] = 'data-url';
		}
		// Any tag outside the allowlist counts as stripped content.
		$allowed = self::block_tags();
		if ( preg_match_all( '/<\s*\/?\s*([a-zA-Z][a-zA-Z0-9]*)/', $raw, $mm ) ) {
			foreach ( array_unique( array_map( 'strtolower', $mm[1] ) ) as $tag ) {
				if ( ! isset( $allowed[ $tag ] ) ) {
					$found[] = 'tag:' . $tag;
				}
			}
		}
		// Attributes kses removes from allowlisted tags (data-*,
		// aria-*, align, width where the tag does not allow it) are a
		// content change too: report them so nothing is silently
		// dropped even when the strip itself is benign.
		if ( preg_match_all( '/<\s*([a-zA-Z][a-zA-Z0-9]*)((?:"[^"]*"|\'[^\']*\'|[^>"\'])*)\s*\/?>/s', $raw, $tm, PREG_SET_ORDER ) ) {
			foreach ( $tm as $t ) {
				$tag = strtolower( $t[1] );
				if ( ! isset( $allowed[ $tag ] ) ) {
					continue;
				}
				if ( preg_match_all( '/([a-zA-Z_:][-a-zA-Z0-9_:.]*)\s*(?:=\s*(?:"[^"]*"|\'[^\']*\'|[^\s>]+))?/', $t[2], $am ) ) {
					foreach ( array_unique( array_map( 'strtolower', $am[1] ) ) as $attr ) {
						if ( ! isset( $allowed[ $tag ][ $attr ] ) ) {
							$found[] = 'attr:' . $attr;
						}
					}
				}
			}
		}
		return array_values( array_unique( $found ) );
	}

	/**
	 * Validate a single CSS value destined for a generated style="" attr
	 * or stylesheet rule. Returns '' when the value is unsafe: quotes,
	 * angle brackets, braces, @, backslash and semicolons enable rule or
	 * attribute breakout; url()/expression()/behavior keywords enable
	 * script-bearing CSS. Dimensions, colors, calc(), var() pass.
	 *
	 * @param mixed $value
	 */
	public static function style_value( $value ): string {
		if ( ! is_scalar( $value ) ) {
			return '';
		}
		$v = trim( (string) $value );
		if ( '' === $v ) {
			return '';
		}
		if ( preg_match( '/["\'<>&{}@\\\\;]/', $v ) ) {
			return '';
		}
		if ( preg_match( '/(url|expression|javascript|vbscript|-moz-binding|behavior|import|charset|https?:)/i', $v ) ) {
			return '';
		}
		return $v;
	}
}
