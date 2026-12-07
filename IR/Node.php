<?php
/**
 * Sanestly IR node. Builder-agnostic: parsers emit this, mappers consume it.
 *
 * $source always carries the original element so unsupported components can
 * be repaired later without re-reading the source document.
 */

namespace Sanestly\IR;

final class Node implements \JsonSerializable {

	public string $type;
	public array $props;
	public array $styles;
	public array $children;
	public array $source;

	public function __construct(
		string $type,
		array $props = array(),
		array $styles = array(),
		array $children = array(),
		array $source = array()
	) {
		$this->type     = $type;
		$this->props    = $props;
		$this->styles   = $styles;
		$this->children = $children;
		$this->source   = $source;
	}

	public function add_child( Node $child ): void {
		$this->children[] = $child;
	}

	public function jsonSerialize(): array {
		return array_filter(
			array(
				'type'     => $this->type,
				'props'    => $this->props ? $this->props : null,
				'styles'   => $this->styles ? $this->styles : null,
				'children' => $this->children ? $this->children : null,
				'source'   => $this->source ? $this->source : null,
			),
			static fn( $v ) => null !== $v
		);
	}

	/** Depth-first iteration. */
	public function walk(): iterable {
		yield $this;
		foreach ( $this->children as $c ) {
			yield from $c->walk();
		}
	}
}
