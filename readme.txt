=== Promo Revert – Schedule Sale Page Changes & Auto-Revert ===
Contributors: jaypeeperos
Tags: schedule content, sale, elementor, revert, black friday
Requires at least: 6.2
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.0.5
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Run a temporary sale on a WordPress or Elementor page, then automatically restore the original content at the same URL.

== Description ==

Promo Revert gives a temporary page change an end date. Save the regular version of a page, prepare a sale version in the block editor or Elementor, and start the sale at the same URL. When it ends, the regular version comes back.

https://www.youtube.com/watch?v=LSo26EPdx-E

= How it works =

1. Save the regular version of the page.
2. Edit a private sale version. Visitors don't see it yet.
3. Set the end time and start the sale. The sale version goes live at the same URL.
4. At the end time, the regular version comes back and supported caches are purged.

= If someone edits the sale page =

The campaign moves to Needs review and the owner gets an email. The review screen compares the approved sale version with the current page and offers three choices:

* Approve the current sale version and keep the restore time.
* Restore the regular version now, after saving a copy of the current page.
* Keep the current page and cancel the automatic restore.

During setup, you choose what happens if nobody decides by the end time. By default, Promo Revert saves a copy of the current page and restores on time. You can choose to keep the current page live instead.

= What you can rely on =

* Saved versions are stored separately from WordPress revisions, so pruning revisions can't break a restore.
* Each write to the page is conditional. If a save lands at the deadline, Promo Revert checks again and never overwrites work it hasn't seen.
* Repeated scheduler runs are harmless.
* Each campaign records the scheduled and actual restore times and flags overdue restores.
* After a restore, Promo Revert purges supported caches and checks whether the public page still shows the sale.

= What it changes =

Promo Revert swaps the block content or Elementor widget layout stored on one published page. Page titles, featured images, page settings, templates, SEO fields, global styles, shared content, and WooCommerce prices and coupons stay outside the campaign. Edits to shared content may not trigger a review. Edits aren't merged, so a change that should stay on the regular page must be added again after the restore.

For an Elementor page, choose Promo Revert in the editor's top bar or open Page Settings and select the Promo Revert tab. Use Save page & continue to save current edits and capture the regular version, or Publish page & continue to publish a draft first. Choose Edit sale version to open the private copy, then Save sale version to save it without making it public. Save your Elementor changes before starting a campaign.

= Timing =

WP-Cron runs when someone visits your site, so a restore can run late on a quiet site. If your sale needs precise timing, set up a server cron job.

= Promo Revert Pro =

With the free plugin, start campaigns manually and set when the regular content comes back automatically. You can run campaigns on multiple pages, with one unfinished campaign per page.

Promo Revert Pro is a separate add-on with these features:

* **Scheduled starts.** Set a future start time for a campaign.
* **Reusable presets.** Reuse campaign settings on block-editor pages.
* **Coordinated multi-page campaigns.** Start and restore a group of pages together.
* **Cross-site overview (Agency plan).** See live, overdue, and pending-review campaigns across connected client sites and your multisite network.

[Learn more about Promo Revert Pro](https://persjay.com/plugins/promo-revert/).

== Installation ==

1. Install and activate the plugin.
2. In Pages, choose Create promo for a page, or open Promo Revert and use Create promo to search for a page. Setup opens automatically in the block editor or Elementor.
3. Choose Use as regular version, Save page & continue, or Publish page & continue as appropriate. Edit the private sale version, then use Save & return to setup to finish setting the end time and start the sale.

== Frequently Asked Questions ==

= Can I run a campaign on an Elementor page or a WooCommerce store landing page? =

Yes. Use a published landing page built with Elementor or the WordPress block editor. Promo Revert swaps the page content or widget layout. WooCommerce product prices and coupons are managed separately in WooCommerce.

= Can I schedule a campaign to start later? =

Yes, with the Pro add-on. In the free plugin, start the campaign manually and set the time for automatic restoration.

= Which page caches can Promo Revert purge? =

Promo Revert has built-in purge integrations for WP Super Cache, W3 Total Cache, WP Rocket, SiteGround Optimizer, and LiteSpeed Cache. It requests a purge for the affected page when the campaign starts and when the regular version comes back. Other cache integrations can use the `promo_revert_purge_page` action.

Some caches, including SiteGround's, keep separate copies of a page opened from a link with tracking parameters, such as `?utm_source=` from a newsletter. A single-page purge doesn't reach those copies. If you link to sales from emails or ads, turn on "Clear the whole page cache when a sale ends" on the Promo Revert dashboard. Other caches can join the full purge through the `promo_revert_purge_all` action.

= Does the check after a restore cover links with tracking parameters? =

The check requests the page's main address. It doesn't request every tracked link you may have shared, so the campaign record says the main address shows the regular version. With "Clear the whole page cache when a sale ends" turned on, those cached copies are cleared too.

= Does a campaign change my URL or SEO settings? =

The page keeps its existing URL and stored SEO fields. The visible page content changes while the campaign is live, so search engines may see the sale version if they crawl the page during that time.

= Does this add anything to my site's front end? =

While a sale is running, the target page includes one HTML comment, which Promo Revert uses to detect cached copies after the restore. It adds no CSS or JavaScript.

= What happens if I deactivate the plugin during a sale? =

The sale stays on the page and the automatic restore stops. If you reactivate the plugin, an overdue restore runs soon afterward.

= What data does it send? =

None to third parties. After a restore, your site requests its own public page to check for a cached copy. Emails go through your site's normal mail system.

== Screenshots ==

1. Promo Revert dashboard with the 7-day promotion schedule, 3-column lifecycle board (Needs Decision, Live Now, Scheduled & Drafts), and campaign list.
2. The Promo Revert panel in the block editor shows live sale status, end time controls, and one-click actions.
3. Native Elementor integration with a Top Bar shortcut and a dedicated Page Settings → Promo Revert tab supporting Light and Dark themes.
4. Review changes displays a 3-stage version stepper and compares the approved sale version with the current page before you decide.

== Changelog ==

= 1.0.5 =
* New setting: "Clear the whole page cache when a sale ends". It clears cached copies of the page opened from links with tracking parameters, such as `?utm_source=` from a newsletter, which a single-page purge doesn't reach. Supports WP Super Cache, W3 Total Cache, WP Rocket, SiteGround Optimizer and LiteSpeed Cache, plus a `promo_revert_purge_all` action for other caches.
* The check after a restore now says it tested the page's main address, and notes when links with tracking parameters weren't covered.

= 1.0.4 =
* Redesigned the Promo Revert admin dashboard with a Persjay Apps masthead, 7-day promotion schedule timeline, 3-column lifecycle board, 3-stage review stepper, scrollable diff viewer, and compact scheduler health strip.
* Moved Elementor setup into a native Page Settings → Promo Revert tab with dynamic Light/Dark theme support and a 1-click Top Bar shortcut button.
* Unified the Promo Revert promo-tag icon across the WordPress admin menu, Block Editor, and Elementor.

= 1.0.3 =
* Escaped the Elementor sale preview output.
* Moved the Promo Revert admin menu below the core WordPress menu items.

= 1.0.2 =
* Fixed the "If a review is missed" choice in the Elementor editor, where the option you hadn't picked looked selected.

= 1.0.1 =
* The free plugin now runs any number of live campaigns at once.
* Admin reminders for campaigns that need review or are overdue can be dismissed. A new edit or a new deadline shows the reminder again.
* Code and translation tidy-ups for the WordPress.org directory.

= 1.0.0 =
* Initial release.
