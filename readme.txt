=== Forest Valley Redirect & 404 Helper for Ecwid ===
Contributors: alexfv
Tags: ecwid, 404, redirect, broken links, seo
Requires at least: 6.0
Tested up to: 7.1
Requires PHP: 7.4
Stable tag: 1.0.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Finds, classifies, and helps fix 404s on WordPress sites with an embedded Ecwid store.

== Description ==

Forest Valley Redirect & 404 Helper for Ecwid logs, explains, and helps you fix 404 errors on
WordPress sites running an embedded Ecwid store.

When your site embeds an Ecwid store, the 404s WordPress serves come in two kinds
that look identical to a visitor:

* **WordPress 404s** — an old blog post, a renamed page, a mistyped link.
* **Ecwid store URLs** — an old or mistyped product or category URL
  (`/shop/some-product-p123456789`) requested from WordPress, for example from an
  old link, a search result, or a store page that moved.

This plugin recognizes Ecwid product and category URLs in your 404 log, can check
them against your live Ecwid catalog, and lets you fix any logged URL with a real
301 redirect.

= What it does (free) =

* **Ecwid-aware 404 logging.** Every 404 that WordPress serves is recorded on your
  own site and classified — WordPress page, Ecwid product, or Ecwid category — with
  hit counts, last referrer, and last-seen time.
* **Manual 301 redirects.** Create real 301s for any logged URL, or any other path
  that returns a 404, with wildcards and hit counts, served before WordPress takes
  its own "did you mean" guess. Pages that exist are never redirected.
* **False-404 collision warner.** Warns when a WordPress page slug looks like an
  Ecwid product or category URL, which produces confusing "false 404s".
* **CSV export.** Download the 404 log for offline analysis.
* **Catalog check (optional, after you click Connect).** For Ecwid product and
  category 404s, the plugin asks the Ecwid API whether the item still exists:
  "In catalog — broken link" or "Not in catalog". If your store also uses the paid
  Redirect & 404 Manager app, items that are not in the catalog are further
  labelled "Deleted" or "Never existed" from the app's deletion history.

Logging, redirects, the collision warner, and CSV export work without connecting
and without the paid app.

= What a WordPress plugin cannot see =

Ecwid renders the pages *inside* the embedded store with JavaScript, in the
visitor's browser. When a visitor follows a broken link from one store page to
another, WordPress is not asked for a new page, so no WordPress plugin — this one
included — can log or redirect that 404. This plugin works only with what reaches
WordPress. The paid Redirect & 404 Manager app, which runs inside your Ecwid admin,
handles those in-store 404s.

= Free vs. paid =

The free plugin is complete for logging 404s and fixing them by hand with 301s, one
at a time. The paid **Redirect & 404 Manager** app adds in-store (storefront)
redirects, bulk URL mapping, migration imports, and automatic redirects for deleted
products. The plugin links to the app from its own screens only. The larger
upgrade boxes can be dismissed and stay dismissed. Small links to the app always
stay: a button at the top of the 404 Log, a link on each Ecwid row of the log, a
note on the Redirects screen, and, once you connect, a link in the Settings banner.
The Upgrade screen lists what the app adds. The plugin never changes your store.

= Not affiliated with Ecwid =

This is an independent plugin by Forest Valley. It is not affiliated with, endorsed
by, or sponsored by Ecwid or Lightspeed. "Ecwid" is a trademark of its owner and is
used here only to describe compatibility.

== Installation ==

1. In wp-admin, go to **Plugins → Add New** and search for "Forest Valley Redirect & 404 Helper
   for Ecwid", or upload the plugin zip via **Upload Plugin**.
2. Click **Install Now**, then **Activate**.
3. Open **Redirect & 404 → 404 Log**. From now on, every 404 WordPress serves is
   recorded and classified there.
4. Optional: for catalog checks, make sure the official **Ecwid Shopping Cart**
   plugin is installed and connected to your store, then click **Connect** under
   **Redirect & 404 → Settings**. The plugin reads your Store ID and public
   storefront token from the Ecwid plugin — no passwords or API keys are entered.
   Read the "Privacy and external services" section first: connecting sends data
   to two external services.

== Frequently Asked Questions ==

= Does this work without the Ecwid plugin? =

Yes for 404 logging, manual 301 redirects, the collision warner, and CSV export.
Catalog checks need the official Ecwid Shopping Cart plugin, because the helper
reads your store connection from it.

= Do I have to enter any API keys or passwords? =

No. The plugin reads your Store ID and public storefront token from the official
Ecwid plugin's own settings. Nothing is entered into this plugin.

= Why don't some store 404s show up in the log? =

Links followed inside the embedded store are handled by Ecwid's JavaScript in the
visitor's browser, so WordPress never receives a request for them and cannot log
or redirect them. The log shows every 404 that WordPress itself served, including
Ecwid product and category URLs requested from WordPress.

= What do the catalog labels mean? =

"In catalog — broken link" means the product or category still exists, so the URL
that 404'd is wrong. "Not in catalog" means the Ecwid API no longer returns it
(it was deleted, disabled, or the ID was mistyped). With the paid app installed,
"Not in catalog" becomes "Deleted" when a deletion is on record, or "Never existed"
when it is not. Deletion history starts when the app is installed, so items deleted
before that show as "Never existed".

= A redirect I created isn't firing. =

Redirects only fire for URLs that would otherwise return a 404; a page that exists
is never redirected. Confirm the redirect is enabled, check that the source path
matches exactly what the browser requests (compare with the path in the 404 Log),
and purge any page cache that may be serving a stale 404. If the destination itself redirects again, point the
source directly at the final URL.

= Does the plugin track me or send data anywhere? =

Not unless you click **Connect**. Without it, everything stays in your own
WordPress database. After you connect, the data listed under "Privacy and
external services" is sent; **Disconnect** stops it. There is no analytics or
visitor tracking.

== Privacy and external services ==

The plugin connects to two external services. **Neither is contacted until you click
Connect** under Redirect & 404 → Settings — that is the explicit opt-in, and
**Disconnect** stops both. Activation and the background tasks do not contact them
while you are not connected. No analytics or visitor tracking is performed.

**1. The Redirect & 404 Manager service** (https://redirect-manager-prod.up.railway.app),
operated by Forest Valley, the companion service of the paid Redirect & 404 Manager app.

* **Store 404 reports** — only while the paid app is installed, when a visitor gets
  a 404 on an Ecwid product or category URL: your public Ecwid store ID, the
  requested path, and its referrer. WordPress-page 404s are never sent.
* **Redirect hit reports** — only while the paid app is installed, when one of your
  WordPress redirects fires: your store ID and the source path of that redirect.
* **App status** — when you click Connect or Refresh, and in the hourly background
  task: your store ID, to check whether the paid app is installed (so reports are
  sent only while it is, and the plugin's links open the app instead of its App
  Market listing).
* **Deletion history** — during catalog checks (the "Check catalog" button or the
  hourly background task): your store ID, to read the store's deletion history.
* **Why** — the reports feed your store's Redirect & 404 Manager dashboard (so
  without the app, none are sent), and the deletion history powers the
  "Deleted" / "Never existed" labels.
* Service: https://apps.fv.dev/redirect-404-manager/ — Terms of service:
  https://apps.fv.dev/terms/ — Privacy policy: https://apps.fv.dev/privacy/

**2. The Ecwid API** (https://app.ecwid.com/api/v3), operated by Lightspeed (Ecwid by
Lightspeed), the platform your store runs on.

* **Connection check** — when you click Connect or Refresh: one read-only request,
  to confirm the store ID and public storefront token work.
* **Catalog checks** — the "Check catalog" button and the hourly background task:
  read-only lookups of the product and category IDs found in your own 404 log.
* Authenticated with your store's public storefront token, read from the official
  Ecwid plugin. The secret token is never read or sent. No visitor data is sent.
* Terms of service: https://www.lightspeedhq.com/legal/lightspeed-service-agreement/ —
  Privacy policy: https://www.lightspeedhq.com/legal/privacy-policy/

The plugin uses only public read and report endpoints and never changes your store.

== Screenshots ==

1. The 404 Log — every 404 WordPress served, classified by type, with a "Create redirect" link on each row.
2. Catalog labels for Ecwid product and category 404s (the "Deleted" and "Never existed" labels need the paid Redirect & 404 Manager app).
3. The Redirects screen — manual 301s, with wildcards and hit counts.

== Changelog ==

= 1.0.0 =
* Initial public release.
* Ecwid-aware 404 logging and classification (WordPress page / Ecwid product /
  Ecwid category).
* Optional catalog checks against the live Ecwid catalog.
* False-404 slug-collision warner.
* Manual WordPress-layer 301 redirects with hit tracking.
* CSV export of the 404 log.
* Store ID and public token read from the official Ecwid Shopping Cart plugin.

== Upgrade Notice ==

= 1.0.0 =
First public release of Forest Valley Redirect & 404 Helper for Ecwid.
