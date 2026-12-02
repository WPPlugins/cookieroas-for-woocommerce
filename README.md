# CookieROAS for WooCommerce

A WordPress plugin that connects WooCommerce to CookieROAS (2.0.0), and keeps the ad click ids of the landing page
with the order, for the internal ROAS on the CookieROAS ROAS page. It also
works for visitors who refused cookies, because it uses WooCommerce's own
session and not a cookie of its own. Nothing goes to an ad platform from it.

## Connection (2.0.0)

**WooCommerce > CookieROAS** takes three settings:

- **CookieROAS address**, `https://cookieroas.eu` unless you run CookieROAS
  yourself. Only an https origin without a path is accepted.
- **Order token**, from CookieROAS, Tracking > Setup (`cro_live_…`). It is
  stored as an option that is not autoloaded and never shown again.
- **Measuring code**, the install code from Tracking > Setup, printed as is
  early in `<head>` (after `window.CookieROASKeep`). Leave it empty when the
  theme or a tag manager already loads it. Only a user with
  `unfiltered_html` can change it.

With a valid token the plugin creates one WooCommerce webhook, the same one
`docs/order-webhooks.md` asks to add by hand: status Active, topic Order
updated, API version WP REST API Integration v3, the token as secret,
delivered to `<address>/api/public/order-webhooks/woocommerce/<token>`. Saving
again updates that webhook (and makes it again when it was deleted in
WooCommerce); removing the token deletes it. Deactivating the plugin pauses
the webhook, activating resumes it, and deleting the plugin deletes the
webhook and its settings (`uninstall.php`). The settings page shows the
webhook's status and failed deliveries in a row; WooCommerce turns a webhook
off after 5.

## Click ids

1. On a page whose URL has a click id (`gclid`, `gbraid`, `wbraid`, `fbclid`,
   `msclkid`, `ttclid`, `epik`, `ScCid`, `li_fat_id`, `rdt_cid`, `twclid`,
   `oppref`), a small inline script posts the query string to WooCommerce's
   AJAX endpoint `?wc-ajax=cookieroas_click_ids`. It runs from the browser so
   that it also works behind a page cache that ignores click ids.
2. The endpoint keeps only those parameters, each with one value matching
   `^[A-Za-z0-9._~-]{1,512}$`, in the WooCommerce session. The latest click
   of the visit wins. WooCommerce sets its own session cookie for this.
3. At checkout (classic and block checkout) the value is saved on the order
   as the meta `_cookieroas_click_ids`, for example `gclid=abc&fbclid=def`.
4. The WooCommerce order webhook to CookieROAS carries it in `meta_data`.

The plugin stores nothing in the browser itself and does not read or write
the WooCommerce Order Attribution data. Same-session purchases only: a visitor
who clicks today and buys tomorrow in a new session is not covered.

## Install

Zip the folder `cookieroas-for-woocommerce` (with `includes/` and `uninstall.php`;
`tests/` may be left out) and use Plugins > Add New > Upload, then activate it
and open WooCommerce > CookieROAS. The folder name stays the same as in 1.x,
so an update replaces the old plugin.
Requires WooCommerce 8.5 or later and WordPress 6.5 or later.

## New or returning customer (1.1.0)

At checkout the plugin also saves the meta `_cookieroas_customer_type`:
`returning` when the shop has a paid order (processing, completed or
refunded) with the same billing email in the 365 days before, otherwise
`new`. The order webhook carries it in `meta_data`. Because the shop knows
its whole history, CookieROAS uses this label instead of its own order
history. CookieROAS sends it to Google Ads, Meta, TikTok and Snapchat only
with granted marketing consent, and shows the ROAS of new customers on the
ROAS page.

## Keep copy for Safari (1.2.0)

Safari erases what a script stores, such as localStorage and cookies written
by JavaScript, after 7 days without a visit, and after 24 hours following an
ad click. A cookie that the shop's own server sets keeps its lifetime. The
plugin therefore offers the CookieROAS snippet a keep endpoint on the shop's
own domain, `?wc-ajax=cookieroas_keep`, and announces it early in `<head>` as
`window.CookieROASKeep`.

- **What gets copied.** Only after granted marketing consent, the snippet
  stores a copy of its own records there:
  - the visitor id of its marketing context, with the click ids and campaigns;
  - the click continuity of Google Ads, Meta, Microsoft Ads and TikTok.
- **How it is stored.** Each copy is an HttpOnly, Secure, SameSite=Strict
  cookie (`__Host-crmk_<record>_v1_<site>`) that lasts at most 90 days from
  the click. A copy is at most 3 KB.
- **When it is used.** The snippet reads a copy back once per tab session,
  only when its own copy is gone and consent is granted.
- **When it is deleted.** A refused consent or a logout deletes it.
- **What the plugin does with it.** It only checks the shape of a copy and
  only answers requests from the shop's own pages. It never reads or sends
  the click ids itself.

Without this plugin, the snippet uses the first-party Worker's `/k` for the
same copies, when the site has one.

## Tests

`php integrations/woocommerce/cookieroas-for-woocommerce/tests/run.php` runs plain-PHP
checks with WordPress and WooCommerce stubbed: the address, token and
measuring code checks, saving the settings, and creating, updating, pausing
and deleting the webhook.
