=== Frontpen – Front-End Text Editor & Internal Links ===
Contributors: gopalbogati
Tags: front-end editing, inline editor, internal links, content editing, block editor
Requires at least: 6.4
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.6.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Edit WordPress text and links on the front end. Find internal pages, update copy, and save changes without opening the block editor.

== Description ==

Review text before and after edits. Check up to 20 same-origin post links in a block. Archives, custom routes and redirects can appear unresolved. Optional AI offers grammar, translation and link suggestions for manual review.

**Frontpen is a front-end text editor for WordPress** that helps site owners and content teams make everyday updates directly on a post or page. Correct a typo, refresh an outdated sentence, or add a relevant internal link while viewing your content.

https://www.youtube.com/watch?v=1JjUWhxn5SM

Click **Edit page**, select an outlined text region, and make your changes. Use **Save changes**, or enable autosave. Frontpen supports paragraphs, headings and list items in the block editor, plus supported classic HTML content.

= New: edit links and find internal pages =

Select words and click **Insert/edit link**, or use **Ctrl/Cmd+K**. Paste a URL or search your site's published posts and pages. Click an existing link in edit mode to change its destination or remove the link while keeping its text.

* Search published posts and pages without switching to another tab.
* Add internal links using normal HTML anchors with href attributes.
* Update old destinations, email links, phone links and section anchors.
* Choose whether a link opens in a new tab.
* Mark paid links as sponsored, or use nofollow when appropriate.
* Keep the existing inline formatting when inserting or removing a link.

Link search uses your own WordPress REST API. No external search service, account or API key is needed.

= Everyday ways to use Frontpen =

* **Refresh older articles:** update dates, wording and links to newer resources.
* **Maintain service pages:** correct contact details or point readers to a related service.
* **Add internal links:** select descriptive words and find a relevant post or page.
* **Fix an outdated link:** change the URL directly in the text where readers see it.
* **Review copy with a client:** make small wording changes while viewing the page layout.

= Editing controls that keep you informed =

* A visible **Save changes** button, autosave, and Ctrl/Cmd+S.
* **Done** waits for successful saves before leaving edit mode.
* Failed saves stay visible and keep your unsaved text available.
* A navigation warning when changes have not been saved.
* **Undo last save**, using WordPress revisions when available.
* Source checks that detect changes to text, formatting and link URLs in current editor sessions.
* Keyboard-accessible link controls and larger touch targets.

= Content and access controls =

Frontpen updates supported text content while preserving its surrounding block markup and layout attributes. It can edit text nested inside Groups and Columns when the text block itself is supported.

Classic HTML support includes paragraphs, headings, list items, table cells, captions and definition lists when the rendered element can be matched to stored content.

Only logged-in users who already have permission to edit a post can use Frontpen. Settings let administrators choose allowed roles, allow individual users, or block individual users. Per-user rules never grant WordPress editing capabilities the user does not already have.

Lock a whole post from the edit screen, or add the CSS class **frontpen-no-edit** to an individual block. The server checks permissions, locks and allowed content before saving.

= What Frontpen does not edit =

Frontpen is for supported post content. It does not edit theme templates, menus, custom fields, page-builder widgets, WooCommerce prices, or product metadata. Unsupported posts and pages offer a link to the standard WordPress editor. It does not replace an SEO metadata plugin or promise higher rankings.

== Installation ==

1. Install and activate **Frontpen** from Plugins → Add New, or upload the plugin ZIP.
2. Visit **Settings → Front-End Editor** to choose roles, editable blocks and autosave behavior.
3. While logged in, open a post or page you can edit and click **Edit page**.
4. Edit text, or select words and click **Insert/edit link**.
5. Click **Save changes** or **Done**, and wait for confirmation.

Changes to published posts and pages go live when saved.

== Frequently Asked Questions ==

= Can I edit WordPress text without opening the block editor? =

Yes. Supported paragraphs, headings and list items can be edited directly on the front end. Classic content also works when Frontpen can safely match the text to its stored HTML.

= How do I add an internal link? =

Select words inside one editable region and click Insert/edit link, or press Ctrl/Cmd+K. Search for a published post or page, select the result, then click Apply link. Save changes if autosave is disabled.

= How do I edit or remove an existing link? =

Enter edit mode and click the link. Change its URL and click Apply link, or choose Remove link to keep the text without the hyperlink. Links work normally outside edit mode.

= Does this help with SEO? =

Frontpen makes manual internal linking and content updates easier. It saves standard HTML links and offers sponsored and nofollow controls. Choose relevant destinations and descriptive link text. Frontpen does not generate SEO titles, meta descriptions, sitemaps or automated link suggestions, and does not guarantee rankings.

= What can link search find? =

Published posts and pages exposed through the site's WordPress REST API. It is a site-content search, not a web search or broken-link scanner. If search is unavailable, paste the destination URL instead.

= Does it work with Yoast SEO or Rank Math? =

Frontpen edits post content rather than SEO-plugin metadata. It does not add competing title tags, meta descriptions or sitemaps. No dedicated integration with those plugins is included; test your site's combination on staging.

= How do manual saving and autosave differ? =

Autosave saves after typing pauses and when leaving a text region. With autosave disabled, use Save changes, Ctrl/Cmd+S inside a region, or Done. Clicking away from the text does not save in manual mode.

= What if a save fails or another editor changes the page? =

Your unsaved text remains on the page. Retry a connection failure with Save changes. When Frontpen reports a conflict, copy your unsaved text before reloading. Conflict checks reduce accidental overwrites but are not a shared real-time editor or an exclusive post lock.

= Can I undo an edit? =

After a successful save in the current page session, Undo last save restores the previous differing WordPress revision and reloads the page. Revisions must be enabled. Each region saves separately, so Undo restores the last revision, not an entire multi-region session.

= Can visitors see the editor? =

No. Frontpen loads its editing assets and controls only for permitted logged-in editors on supported content.

= Can I format text? =

Ctrl/Cmd+B and Ctrl/Cmd+I provide the browser's bold and italic commands, and Shift+Enter inserts a line break. Frontpen sanitizes saved content to supported inline markup. Link editing preserves existing inline formatting.

== Screenshots ==

1. The floating edit-mode toolbar on a live page.
2. Edit mode with outlined text regions.
3. Settings for supported blocks, roles and per-user access.
4. Insert/edit link dialog with search for published posts and pages.
5. Review text and check local links before editing. Rendered example with sample data.

== External services ==

On WordPress 7.0 or later, optional AI actions send up to 4,000 characters from the selected block, the requested language and, for link suggestions, up to 40 published titles to the text provider configured in the WordPress AI Client. Only an explicit request initiates this. Check the configured provider’s terms, retention and fees first. Review generated suggestions before use.

== Changelog ==

= 1.6.0 =
* Review text before and after edits. Check up to 20 same-origin post links in a block. Archives, custom routes and redirects can appear unresolved. Optional AI offers grammar, translation and link suggestions for manual review.

= 1.5.0 =
* Add an inline link editor: insert, update or remove links without leaving the page.
* Search published posts and pages to choose internal link destinations.
* Add new-tab, sponsored and nofollow link controls.
* Add Ctrl/Cmd+K, labeled dialog fields and keyboard focus handling.
* Validate link URLs and preserve selected inline formatting.
* Detect URL-only and formatting changes with source fingerprints.
* Update documentation with everyday workflows and clear feature boundaries.

= 1.4.0 =
* Add Save changes and predictable manual saving.
* Keep editing open until Done saves all pending changes successfully.
* Preserve save errors across multiple regions and avoid unnecessary cursor resets.
* Guard undo requests; improve keyboard, input-method and touch support.
* Add plain-language settings and setup instructions.

= 1.3.0 =
* Support nested classic text, table cells, captions and definition lists.
* Add per-user access controls and an editable-region count.

= 1.2.0 =
* Add classic HTML editing with source matching, sanitization and conflict checks.

= 1.1.1 =
* Hide unsupported WooCommerce fallback controls and avoid unnecessary editor assets.

= 1.1.0 =
* Improve front-page detection, queued saves and safe block annotation.
* Add the Plugins-screen settings shortcut.

= 1.0.0 =
* Initial release.

== Upgrade Notice ==

= 1.5.0 =
Adds inline link editing and internal-page search. Reload any open editing tabs after updating to use the new controls and source checks.
