<?php
/**
 * Source of documents to scan. Implementations: WordPress DB or fixtures.
 */

namespace Sanestly\Scanner;

interface ContentProvider {

	/** @return array{wp:string,elementor:string,elementor_pro:bool,theme:string} Environment info. */
	public function environment(): array;

	/**
	 * @return iterable<array{id:int,title:string,post_type:string,template_type:string,data:array,page_settings:array,edit_mode:string}>
	 *         Each document carries decoded `_elementor_data` (array of root elements).
	 */
	public function documents(): iterable;
}
