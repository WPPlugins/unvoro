=== Unvoro ===
Contributors: unvoro
Tags: seo, publishing, ai, blog, rest api
Requires at least: 5.6
Tested up to: 7.0
Requires PHP: 7.4
Stable tag: 1.6.1
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Publish AI-generated, SEO-optimized posts from Unvoro to WordPress with meta tags, Open Graph, Twitter cards, canonical, JSON-LD and featured image.

== Description ==

Unvoro plans, writes and optimizes blog content for your site. This plugin is the one-click bridge that lets Unvoro publish that content straight to your WordPress site — as fully-formed posts, with the SEO already in place.

When Unvoro publishes a post through this plugin it also delivers:

* **Meta description** and **SEO title**
* **Open Graph** (Facebook/LinkedIn) and **Twitter Card** tags
* **Canonical URL** (self-referential by default)
* **JSON-LD structured data** (Article, FAQ, Breadcrumb)
* The **featured image**, sideloaded into your Media Library

**Works with your SEO plugin.** If Yoast SEO, Rank Math or SEOPress is active, Unvoro writes the metadata into that plugin's own fields so it stays your single source of truth. If you don't run an SEO plugin, this plugin renders the tags into your page's `<head>` for you.

**Secure by design.** The connection uses a per-site API key you generate here — never your WordPress password. Revoke it any time to disconnect.

== WordPress-native landing pages ==

The authenticated landing-page publisher can send `form_mode: "wordpress"`. The
page and lead form then run entirely on this WordPress site; `loader_url` may be
empty. Existing iframe-based pages continue to work.

By default the page renders inside the active theme, which adds the
`unvoro-in-theme` body class (and `unvoro-theme-json` for themes with global
styles) so the page stylesheet defers typography, colours and buttons to the
theme. Send `standalone: true` for the plugin's minimal shell instead.

`GET /wp-json/unvoro/v1/theme-styles` (same authentication) returns the active
theme's global settings and styles, custom logo and site icon.

Optional `native_form` configuration supplies `fields` (key, label, type,
required and select options), headline, buttonText, successMessage,
requireConsent, consentText, clusterId and an HTTPS privacyUrl. Omit it for
first name, work email, company, phone and optional message fields. Optional `brand_name` labels the standalone header; the site's
name is the default. Supplied page CSS controls the brand colors and spacing.

Submissions appear under **Landing page leads** in WordPress admin. Only users
with manage_options can read or manage them. Leads are private and excluded from
public search and the WordPress REST API. The plugin does not send mail itself;
the Unvoro sync imports new leads and queues notifications to the configured
campaign destination through its notification worker. A running sync/worker and
configured mail provider are required.
Authenticated integrations may retrieve their page's leads with
`GET /wp-json/unvoro/v1/landing-leads?unvoro_page_id=PAGE_ID&after_id=0&limit=100`.
The same X-Unvoro-Key authentication used for publishing is required.

== Installation ==

1. Install and activate the plugin.
2. Go to **Settings → Unvoro**.
3. Copy the **REST endpoint** and **API key**.
4. In Unvoro, add a WordPress site and paste them in.
5. Approve a post in Unvoro and publish — it appears on your site with SEO applied.

== Frequently Asked Questions ==

= Do I need an SEO plugin? =

No. If one (Yoast, Rank Math, SEOPress) is active, Unvoro writes into its fields. If not, this plugin outputs the SEO tags itself.

= Will re-publishing create duplicate posts? =

No. Each post is tracked by a stable Unvoro id, so re-publishing updates the existing post instead of creating a new one.

= Is my WordPress password shared with Unvoro? =

No. Authentication uses a dedicated API key you generate in Settings → Unvoro. You can regenerate or revoke it at any time.

= What data does the plugin store? =

The API key and your publishing defaults (as site options), plus per-post SEO metadata and a tracking id on the posts Unvoro publishes. All of it is removed when you delete the plugin.

== Changelog ==

= 1.6.1 =
* Publish lead pages to nested public folders, including WordPress sites hosted in a subdirectory.

= 1.6.0 =
* Add scoped recommendation inventory, exact new-content plans, publication receipts and conflict-aware unpublication.
* Serialize metadata compare-and-set writes against concurrent database edits.

= 1.5.0 =
* Landing pages render inside your theme by default: its header, menus, footer, fonts, colours and buttons. The standalone shell is opt-in (`standalone: true`).
* New authenticated `GET /theme-styles` route returns the active theme's global styles (theme.json presets, button, link and heading styles), custom logo and site icon, so Unvoro can match your design system exactly.
* Landing markup uses WordPress block classes (`wp-element-button`, `wp-block-table`, `wp-block-details`), so block themes style buttons, tables and FAQs natively. Block themes and themes with wide alignment show landing pages at the theme's wide width.
* The standalone shell shows the theme's primary and footer menus, sizes the logo naturally, and no longer forces its own heading letter-spacing, logo size or form styling.
* Form styles ship with the page stylesheet, and the spam trap is hidden even without it. Pages with WordPress forms are never cached, in either layout.
* Per-page structured data (breadcrumbs, BlogPosting, Product, FAQ) can now be added from Unvoro's on-page suggestions. It is printed alongside your SEO plugin's own schema, and only for types the page is missing.
* Per-page Open Graph title, description and share image can now be updated from Unvoro's on-page suggestions (written into Yoast, Rank Math or SEOPress when active).
* Without an SEO plugin, a share image set from Unvoro is used for og:image / twitter:image ahead of the featured image.

= 1.4.2 =
* Native forms include first name, work email, company and phone defaults, while keeping customer field overrides.
* Native leads retain page/cluster identity, landing path, referrer path and allowlisted UTMs/click ids; URL queries and fragments are otherwise discarded.
* Align native short-answer limits with the platform and require an email field.
* Authenticated lead sync exports consent and attribution for platform inbox/notification delivery.


= 1.4.1 =
* Native landing pages carry the approved brand logo, source homepage and font stylesheet.

= 1.4.0 =
* Optional WordPress-native landing forms: submissions stay in a private, administrator-only Landing page leads inbox. No external form server or notification email is needed.
* Optional standalone landing template, isolated from theme headers and footers, with responsive forms and one page headline.
* Native forms enforce nonce, required/email/select validation, consent, honeypot and network rate limits. Unpublished pages reject submissions.


= 1.3.0 =
* Lead pages are styled to match your site: Unvoro sends a small stylesheet scoped to the landing page, printed in the page head. It cannot affect any other page.
* Unvoro never takes an address that belongs to other content. If a page already exists at the requested address the request is refused, so you can decide what to do; nothing is overwritten or renamed.
* A landing page's address is set once and never changed by a later update.
* Canonical URLs for landing pages.
* When two landing pages are merged, the retired one redirects (301) to the page that replaced it.
* Optional IndexNow support: the plugin can serve the IndexNow key file so search engines are told when a landing page changes.

= 1.2.0 =
* Lead pages: Unvoro can publish landing pages as WordPress pages under a path you choose (for example /work/), each with an enquiry form. The form is rendered by the plugin through the [unvoro_lead_form] shortcode, so no script is stored in page content.
* Landing pages can be unpublished (moved to draft) from Unvoro.

= 1.1.0 =
* One-click technical SEO fixes from Unvoro: SEO titles and meta descriptions (written into Yoast, Rank Math or SEOPress when active), noindex, image alt text, redirects, and site-wide Open Graph / Twitter / viewport / schema / canonical tags.
* Every fix is compare-and-set: an edit made in wp-admin since Unvoro planned the fix is never overwritten, and every fix can be reverted from Unvoro.
* SEO tags Unvoro stores now render on any page type, not only posts.
* After a fix, changed pages are submitted to IndexNow (Bing, Yandex and others) so search engines re-crawl them sooner.

= 1.0.0 =
* Initial release: authenticated publish endpoint, idempotent create/update, SEO metadata + JSON-LD delivery, featured-image sideload, and SEO-plugin field mapping.

== Upgrade Notice ==

= 1.3.0 =
Adds one-click per-page structured data. Update, then use "Test connection" in Unvoro to enable it.

= 1.2.0 =
Adds one-click share (Open Graph) fields. Update, then use "Test connection" in Unvoro to enable them.

= 1.1.0 =
Adds one-click technical SEO fixes. Update, then use "Test connection" in Unvoro to enable them.

= 1.0.0 =
Initial release.
