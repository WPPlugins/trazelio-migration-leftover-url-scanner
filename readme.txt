=== Trazelio – Migration URL Scanner & Mixed Content Fixer ===
Contributors: mujahidwp
Tags: migration, search replace, mixed content, replace urls, localhost
Requires at least: 6.2
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.0.1
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Find old domains, staging and localhost URLs and insecure http:// links left behind after a migration, then fix them safely with one-click rollback.

== Description ==

After moving a WordPress site, the database is often still full of addresses that point somewhere else: the old domain, the staging copy, `localhost:8080`, a temporary hosting domain, or `http://` links that cause mixed content warnings. Search-and-replace tools can fix these, but only if you already know every address to look for.

**Trazelio finds them for you.** It scans post content, post meta, term meta and options, groups everything it finds by address, and shows exactly where each one is stored. You decide what to fix.

= What it detects =

* **Local / development addresses** – `localhost`, `127.0.0.1`, private network IPs, `.local`, `.test` and similar development domains.
* **Staging and temporary domains** – staging subdomains and temporary domains from common hosts (WP Engine, Kinsta, Cloudways, Pantheon, InstaWP, WordPress.com staging and more).
* **Other WordPress addresses** – links to `wp-content`, `wp-includes`, `wp-json` or `?p=` URLs on another domain. When a linked upload also exists in your own uploads folder, Trazelio marks the host as **"Old address of this site"**.
* **Insecure http:// links** – links to your own site over `http://` on an `https://` site.
* **Old server paths** – absolute folder paths from a previous server (for example `/home/olduser/` or `C:\xampp\`), reported so you can re-save the plugin settings that hold them.

URLs are found in every form WordPress stores them: plain, JSON-escaped (`https:\/\/old.com`, used by page builders such as Elementor) and URL-encoded.

= Safe fixing =

* **Preview first.** See how many values change and before/after examples. Nothing is written during a preview.
* **Serialization-aware.** Serialized arrays are unserialized, changed and serialized again, so string lengths stay valid. Values that contain custom PHP objects or broken serialization are skipped and listed, never corrupted. No code from other plugins is run while data is inspected.
* **Only the domain changes.** The scheme and host are replaced with your current site address; paths, query strings and file names stay the same.
* **Built-in backups and rollback.** Every changed value is copied to a backup table before it is written. A rollback restores each value, but only if it was not edited again after the fix.
* **Resumable batches.** Scans and fixes run in small batches, so large sites and short PHP time limits are fine.
* **Protected options.** `siteurl`, `home`, cron, rewrite rules and transients are never changed.

= WP-CLI =

* `wp trazelio scan` – scan and list findings.
* `wp trazelio fix "<id>" --dry-run` – count what would change.
* `wp trazelio fix "<id>"` – apply the fix.
* `wp trazelio rollback <run>` – roll a fix back.

= Privacy =

Trazelio does not send any data anywhere, does not call external services, has no tracking and needs no account. Everything happens in your own database.

== Installation ==

1. Install and activate the plugin through the **Plugins** screen, or upload the `trazelio` folder to `/wp-content/plugins/`.
2. Go to **Tools → Trazelio**.
3. Click **Scan database**.
4. Review the findings, open **Locations** to see where an address is stored, and use **Preview fix** and **Apply fix** for the ones you want to replace.

== Frequently Asked Questions ==

= Does scanning change anything? =

No. Scanning only reads the database. Values change only when you click **Apply fix** after a preview.

= Do I still need a database backup? =

Yes. Trazelio backs up every value it changes and can roll a fix back, but a full database backup before any bulk change is always recommended.

= What does the fix replace the address with? =

Your current site address (Settings → General → Site Address), keeping the rest of each URL. For insecure links, only `http://` is changed to `https://`.

= A finding is a site I link to on purpose. =

Click **Ignore host**, or add it to **Ignored hosts**. Subdomains of an ignored host are ignored too. WordPress.org, WordPress.com, Gravatar and Jetpack are ignored by default.

= Why are some values skipped? =

Values that contain PHP objects of other plugins, or serialized data that is already broken, cannot be rewritten without risk. They are listed in the preview so you can update them in the owning plugin.

= Which tables are scanned? =

Posts (content and excerpt, revisions excluded), post meta, term meta and options of the current site. On multisite, each site is scanned from its own dashboard.

= What happens on uninstall? =

The scan results, settings, fix history and backup table are deleted. Fixes that were applied stay in place.

== Screenshots ==

1. Scan results grouped by address, with type, count and location.
2. Preview with before/after examples and backup confirmation.
3. Fix history with one-click rollback.

== Changelog ==

= 1.0.1 =
* Fixed: sites moved out of a subfolder (for example http://localhost/mysite to https://example.com) now get the old folder replaced too, so links no longer point to /mysite/ on the new domain.
* Fixed: a rollback keeps the backups of values it could not restore, instead of deleting them.
* Fixed: a finding stays in the list when some of its values were skipped during a fix.
* Fixed: a URL at the end of a sentence ("see http://old.com.") is found and fixed.
* Fixed: ftp:// and other non-web links on the old domain are left alone.
* Fixed: on multisite, the domains of the other sites in the network are no longer reported as old domains.
* Fixed: the backup table is created before the first fix, also from WP-CLI and after a network activation.
* Changed: the text domain now matches the plugin slug, so translations from translate.wordpress.org load.

= 1.0.0 =
* Initial release.

== Upgrade Notice ==

= 1.0.1 =
Fixes subfolder migrations, safer rollbacks and multisite domain detection. Recommended for all users.

= 1.0.0 =
Initial release.
