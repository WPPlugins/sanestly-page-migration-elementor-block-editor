<?php
/**
 * Sanestly IR document: root node + site-level style context (kit).
 */

namespace Sanestly\IR;

final class Document implements \JsonSerializable {

	public Node $root;
	public array $kit;     // global colors/typography/content width.
	public array $meta;    // source post id, title, elementor version...
	public array $unmapped; // widget types with no IR mapping.

	public function __construct(
		Node $root,
		array $kit = array(),
		array $meta = array(),
		array $unmapped = array()
	) {
		$this->root     = $root;
		$this->kit      = $kit;
		$this->meta     = $meta;
		$this->unmapped = $unmapped;
	}

	public function jsonSerialize(): array {
		return array(
			'ir_version' => '0.1',
			'meta'       => $this->meta,
			'kit'        => $this->kit,
			'root'       => $this->root,
			'unmapped'   => $this->unmapped,
		);
	}
}
