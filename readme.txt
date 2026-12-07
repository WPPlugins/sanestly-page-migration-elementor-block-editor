=== Sanestly Page Migration for Elementor to Block Editor ===
Contributors: sanestly
Tags: elementor, gutenberg, migration, block-editor, converter
Requires at least: 6.4
Tested up to: 7.1
Requires PHP: 7.4
Stable tag: 1.0.2
License: GPL-2.0-or-later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Scan Elementor pages in WordPress, convert them to clean native Gutenberg blocks, review what cannot migrate, and verify when Elementor can be removed safely.

== Description ==

Sanestly Migrate is an Elementor to Gutenberg migration plugin for WordPress. It does not just convert widgets - it scans your whole site, tells you exactly what will and will not migrate, converts pages to clean native Gutenberg blocks, and proves whether Elementor can actually be removed.

Built for agencies and site owners who want to leave Elementor behind without rebuilding every page by hand: no shortcode soup, no silent content loss, no guessing whether it is safe to deactivate the page builder.

= More from Sanestly =

[Product page, documentation and roadmap](https://sanestly.com/products/elementor-to-gutenberg-migration?utm_source=wporg&utm_medium=readme&utm_campaign=elementor-to-gutenberg-migration)
[Help center](https://sanestly.com/products/elementor-to-gutenberg-migration/help?utm_source=wporg&utm_medium=readme&utm_campaign=elementor-to-gutenberg-migration)

See all plugins on the [Sanestly WordPress.org profile](https://profiles.wordpress.org/sanestly/).

= How it works =

1. **Scan** - inventory every Elementor page, template, widget, dynamic tag and dependency.
2. **Review** - see per-widget compatibility and a migration readiness score.
3. **Migrate** - convert pages to separate Gutenberg drafts. Source pages are never modified.
4. **Compare** - open the migrated draft next to the original.
5. **Verify** - run the dependency scan and safe-removal check.
6. **Cutover** - promote the Gutenberg version to the live page (reversible). Pages flagged Needs Review must be acknowledged with **Mark Reviewed** first; the review evidence stays recorded and still counts toward the removal verdict.
7. **Safe removal** - get an honest SAFE / SAFE_AFTER_REVIEW / NOT_SAFE verdict.

= Safety =

* Original Elementor content is never destroyed automatically.
* Every migration is a separate draft/copy until you explicitly cut over.
* Cutover captures the prior content so rollback is one step.
* Unsupported widgets emit explicit markers - nothing is silently dropped.

= Features =

* Elementor v3 (sections, columns, containers) and v4 (atomic) support
* Mixed v3/v4 documents
* Elementor Pro widgets are detected and flagged for review (Pro features are not migrated in this version)
* Dynamic tag resolution (site title, post title, post URL, excerpt, author, date)
* Third-party addon aliases (Essential Addons, Premium Addons, JetBlog)
* Dependency scanner: content, shortcodes, templates, dynamic tags, runtime markup
* Batched bulk migration with resumable progress
* Full site safe-removal verdict

= Requirements =

* WordPress 6.4 or later
* PHP 7.4 or later
* Elementor 3.x or 4.x installed (to read source data)

== External services ==

Sanestly Migrate itself does not send any site data to external servers. Every scan, conversion and report runs locally on your site. However, when migrated pages contain embeds that already existed in the original Elementor content, visitors' browsers may load third-party embedded content while viewing those pages.

= Google Maps =

If the original page contains a Google Maps widget or embed, the migrated Gutenberg version may load a Google Maps iframe from maps.google.com. The iframe URL can contain the map address or location query and zoom level from the original content. When a visitor views such a page, their browser connects to Google Maps, and Google may receive standard technical data such as IP address, browser/device information, cookies and the requested map location.

Google Maps Terms of Service: https://maps.google.com/help/terms_maps.html
Google Privacy Policy: https://policies.google.com/privacy

= YouTube =

If the original page contains a YouTube embed, the migrated version may load a YouTube iframe using the video URL already present in the original content. When a visitor views or interacts with the embed, their browser connects to YouTube, and YouTube/Google may receive standard technical and usage data such as IP address, browser/device information, cookies and video playback interactions.

YouTube Terms of Service: https://www.youtube.com/t/terms
Google Privacy Policy: https://policies.google.com/privacy

= Vimeo =

If the original page contains a Vimeo embed, the migrated version may load a Vimeo iframe using the video URL already present in the original content. When a visitor views or interacts with the embed, their browser connects to Vimeo, and Vimeo may receive standard technical and usage data such as IP address, browser/device information, cookies and video playback interactions.

Vimeo Terms of Service: https://vimeo.com/legal
Vimeo Privacy Policy: https://vimeo.com/legal/privacy/policy

== Installation ==

1. Upload `sanestly-page-migration-elementor-block-editor` to `/wp-content/plugins/` or install via the plugin installer.
2. Activate the plugin.
3. Open **Sanestly Migrate** in the admin menu and click **Scan Elementor Site**.

== Frequently Asked Questions ==

= Does Sanestly modify my Elementor pages? =

No. Migration always creates a separate Gutenberg draft. Your Elementor pages and data are never touched until you explicitly cut over.

= What happens to widgets that cannot be converted? =

They emit an explicit `SANESTLY:UNSUPPORTED` marker preserving the source data, and the page is flagged Needs Review rather than silently dropped.

= Can I undo a migration? =

Yes. Discard a migration to remove the draft, or Rollback a cutover to restore the previous page content.

= Where do the migrated styles go? =

Responsive and hide-on-device rules that cannot be expressed as block attributes are stored per migrated post (the `_sanestly_css` meta) and loaded through the standard WordPress style pipeline (`wp_register_style` + `wp_add_inline_style` on the `sanestly-migrated` handle) - never as raw style tags inside post content. Deleting a migrated draft removes its styles with it.

= Does it remove Elementor for me? =

No. Sanestly tells you whether removal is safe (SAFE / SAFE_AFTER_REVIEW / NOT_SAFE). You always control plugin removal yourself.

= Does it support Elementor Pro? =

This version targets Elementor Free. Pages containing Elementor Pro widgets are detected, flagged Needs Review, and count against a SAFE verdict - they are never silently dropped.

== Screenshots ==

1. Overview - site scan with readiness cards, removal verdict and widget inventory
2. Pages - per-page migration status, review reasons and actions
3. Migration - bulk migration plan with per-page review reasons
4. Reports - site-level migration report and safe-removal verdict
5. Compatibility - widget support grouped by origin (Core, Pro, third-party)

== Changelog ==

= 1.0.2 =
* Metadata release: added the Plugin URI header, links to the sanestly.com product page and help center, and a keyword-complete short description. No functional changes.

= 1.0.1 =
* Safety fixes: migration target is now linked by metadata, not slug - a foreign page named `*-g` can never be overwritten.
* Theme Builder templates are migrated idempotently (no duplicate template parts).
* Rollback restores the original page template as well as content, and reports failures honestly.
* Pages containing Elementor Pro widgets are now always flagged Needs Review and can never produce a SAFE verdict.
* Bulk migration no longer reprocesses completed pages.

= 1.0.0 =
* Stable release.
