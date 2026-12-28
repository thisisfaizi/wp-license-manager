=== WP License Manager ===
Contributors: wplm
Tags: licensing, license key, woocommerce, software licensing, subscriptions
Requires at least: 5.8
Tested up to: 6.5
Requires PHP: 8.0
Stable tag: 1.5.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Self-hosted software licensing for WooCommerce: issue, validate, activate, monitor, and revoke cryptographically signed license keys with a native subscription engine.

== Description ==

WP License Manager (WPLM) is a self-hosted licensing server that runs as a WordPress plugin. It issues, validates, activates, monitors, and revokes cryptographically signed license keys, and can sell recurring licenses through a built-in subscription engine — no paid extensions required.

Client software (desktop apps, plugins, SaaS) calls the REST API to enforce licensing, and can verify Ed25519-signed license payloads offline without contacting the server.

= Core licensing =

* License key CRUD via admin UI, REST API, and PHP functions.
* Cryptographically signed keys (Ed25519) for tamper-proof offline validation.
* Encrypted key storage (XChaCha20-Poly1305 AEAD) with a SHA-256 hash column for fast lookup.
* Per-license absolute expiry and "valid for N days from activation" relative expiry, with grace periods.
* Configurable key generators (charset, chunks, length, separator, prefix, suffix) and bulk generation.

= Device & machine management =

* Hardware fingerprint binding (HMAC-SHA256 anonymized) with per-license seat limits.
* Floating / concurrent licensing with automatic lease reclaim.
* Per-device records, component sub-fingerprints, and overage strategies (deny / 1.25x / 2x).

= Monitoring & revocation =

* Heartbeat monitor with automatic zombie-seat culling.
* Full activation log and a usage analytics dashboard.
* Instant revoke / suspend / terminate, per-device revocation, fingerprint/IP/email blacklists.
* Signed certificate revocation list (CRL) for offline enforcement.

= Plans, packages & native subscriptions =

* Build reusable **Plans** containing one or more **Packages** (Monthly, Yearly, Lifetime, or benefit-based tiers), each with its own price, billing schedule, trial, sign-up fee, generator and seat rules.
* Assign a plan to any **native** WooCommerce product — no special product types. Customers pick a package on the product page.
* Recurring packages create a subscription billed daily/weekly/monthly/yearly; lifetime/one-time packages issue a perpetual or fixed-term license.
* Automatic rebilling via WooCommerce payment tokens, with dunning (failed-payment retries).
* Customer self-service: pause, resume, cancel, change payment method.
* Subscription lifecycle is bound to the license status.

= WooCommerce integration =

* Licensing tab on any product: assign a subscription plan, or enable simple one-time licensing.
* Auto-issue and deliver keys on order completion; resend on demand.
* Customer "My Account" portal for keys, devices, and subscriptions.
* A full refund of a renewal order takes its period back (paid-through dates, next payment, a classic licence's expiry); a partial refund changes nothing. Refunding the latest renewal puts the subscription on hold: nothing is charged or invoiced until you resume it. An add-on bought after the renewal keeps its period, and the next renewal does not charge for it while it is paid ahead.
* Mark add-ons settled: on the order screen, close an add-on line that could not be added (the licence already has it, its add-ons subscription ended) once you have dealt with the customer. Settling adds, removes, bills and refunds nothing; the line stops holding its modules and is never added later, an add-ons subscription opened for it that never billed is cancelled, and the order note names anything settling leaves as it is. Undo settled add-ons reopens a settled line: completing the order again adds it, with the usual checks.

= REST API & developer tools =

* Full `wplm/v1` REST API for licenses, devices, generators, releases, subscriptions, and webhooks.
* Internal PHP API (`wplm_*()` functions) plus action and filter hooks for deep integration.
* Signed webhooks (HMAC-SHA256) with automatic retry for license, device, and subscription events.

== External services ==

This plugin does not connect to any external service on its own. It is a licensing *server*: your own client software connects to *your* site's REST API. Outgoing HTTP requests occur only when you explicitly configure webhooks (delivered to URLs you specify) or when a payment is processed through your existing WooCommerce payment gateway.

== Installation ==

1. Download wp-license-manager-x.y.z.zip from the latest GitHub release (https://github.com/thisisfaizi/wp-license-manager/releases/latest) and install it via Plugins → Add New → Upload Plugin, or upload the `wp-license-manager` folder to `/wp-content/plugins/`.
2. Activate the plugin through the Plugins menu in WordPress.
3. On activation, the plugin creates its database tables and generates its cryptographic secrets automatically.
4. Visit License Manager → Settings to configure defaults, then Generators to create your first key generator.
5. (Optional) Activate WooCommerce to sell licenses and subscriptions.

= Updating =

Upload the newer ZIP the same way and choose Replace current with uploaded. If WordPress installs it as a second plugin instead (the old copy is in a folder with another name, such as wp-license-manager-main), never use Delete on the old copy: copies older than 1.3.2 delete all licences and settings when deleted. Deactivate it, then remove its folder with your host's file manager, FTP or SSH.

= Requirements =

* PHP 8.0 or higher with the sodium extension (bundled with PHP 7.2+).
* WordPress 5.8 or higher.
* WooCommerce 6.0+ is optional: core licensing and subscriptions work standalone.
* MySQL 5.7 / MariaDB 10.3 or higher.

== Frequently Asked Questions ==

= Do I need WooCommerce? =

No. Core licensing, device management, monitoring, revocation, and the REST API all work without WooCommerce. WooCommerce is only required if you want to sell licenses or subscriptions through a store.

= Do I need the paid WooCommerce Subscriptions extension? =

No. WPLM ships its own subscription engine and manages billing schedules, automatic rebilling, trials, dunning, and switching on your site.

= How do clients validate a license offline? =

Each license payload is signed with Ed25519. The public key is exposed at `GET /wp-json/wplm/v1/public-key`, and clients verify the signature locally without a network call. A signed revocation list is available at `GET /wp-json/wplm/v1/crl`.

= Where are the secret keys stored? =

The signing private key, encryption key, and HMAC secrets are stored as non-autoloaded options (or as `wp-config.php` constants if you prefer). Only the Ed25519 public key is ever exposed.

== Changelog ==

= 1.5.0 =
* New: Offers (License Manager -> Offers). A named offer with a start and end in the site's time zone takes a percentage or a fixed amount off the plans or licence types it covers, with no coupon code. The cart, product page and invoice show the list price struck through and the offer price. Whoever buys during the offer keeps the offer price on every renewal of that subscription; a lifetime licence gets it once.
* New: offer banner with a countdown, on covered product pages and anywhere with [wplm_offer_banner]. Safe behind a page cache.
* Rules: an offer and a coupon do not stack (the better price wins, per line); an agreed amount overrides the offer; the sign-up fee is charged in full; a free trial gets the offer on its renewals. After the end, carts go back to list price and a checkout started at the offer price is stopped once so the customer sees the new price.
* Overlapping offers on the same licence types are refused. An offer customers bought at cannot be deleted, only ended.
* New: public read-only routes GET wplm/v1/offers and wplm/v1/offers/quote, cache-safe, for a pricing page on another site. Orders created over the WooCommerce REST API get the same offer rules, and an order for an offer that has ended is refused (409). On a free trial with a sign-up fee, an offer is weighed against a coupon by what it saves on the payments after the trial.

= 1.4.1 =
* New: Change agreed amount, for an order whose licences are already issued (including orders issued at list price, before 1.4.0). An explicit action on the order screen with a confirmation. It changes the order total and what the order's subscriptions bill from the next renewal. Nothing is issued again and no Completed email is sent. Unpaid renewal orders already created keep their amounts and are listed. Optionally emails the customer the updated invoice.
* Fix: after the site's security keys change, add-ons still waiting on an issued licence line can be added at their agreed shares.
* Fix: the REST API can no longer rename the agreed-amount meta by its row id.

= 1.4.0 =
* New: Agreed amount for an order's licences and add-ons on the WooCommerce order screen. Sell an order's licences and add-ons below list price: the amount is spread over them by list price, the order and its emails show the discount, and each monthly or yearly part renews at its share. A sign-up fee is waived.
* New: Amount received on the order screen, for part payments. The order note, the order totals and the customer's emails show Agreed, Received and Balance due. Editable after the licence is issued.
* New: administrators can Show and Copy licence keys in full on the licences list (masked by default) and in the order screen's Licence keys box. The list has Customer and Order columns.
* Change: the order screen's Licence keys box is for administrators only and no longer shows part of each key to anyone who can edit orders.

= 1.3.2 =
* Fix: deleting the plugin no longer deletes your data. Before, Delete on the Plugins screen dropped every licence, device, subscription and setting, with no setting to stop it. Now it keeps everything unless you tick Settings > Uninstall > Delete all data (off by default).
* Fix: when that box is ticked, every WPLM table is dropped. Before, plans, packages and entitlements were left behind, and two scheduled events were never cleared.
* New: a warning on every admin screen when a second copy of the plugin is installed under another folder name (a GitHub "Download ZIP" copy unpacks to wp-license-manager-main), with how to remove it without running its uninstall.

= 1.3.1 =
* New: License Manager > API Keys screen. Create a key for the management REST API (the secret is shown once), see when each key was last used, and revoke one.
* Fix: POST /api-keys failed with a fatal error, and GET /api-keys/{id} could not find any key.
* Security: a WPLM API key now works only on wplm/v1 routes. Before, it signed in as its owner on every REST route, so a key owned by an administrator, even a read key, could act as that administrator on the rest of the WordPress REST API. Review your keys after updating.

= 1.3.0 =
* New: package extras at purchase and for an existing licence (see CHANGELOG.md for the full list).
* New: Mark add-ons settled on the WooCommerce order screen (posts storage and HPOS) for add-on lines refused at fulfilment; refusal notes a retry cannot cure now say to refund the line or mark it settled instead of completing the order again. Settling cancels an add-ons subscription opened for the line that never billed, and Undo settled add-ons reopens a settled line.
* New: a full refund of a renewal order takes the period it paid for back; a partial refund changes nothing and says so. Refunding the latest renewal puts the subscription on hold (resume it to keep billing). A dated add-on that joined after the renewal keeps its period, and the next renewal skips it once while it is paid ahead; one bought while the renewal invoice was still unpaid was extended by it, so it goes back with the rest. Card (cron) renewal orders are marked as renewals, so completing one again after a refund applies it again, once.
* Fix: the subscription screen's Pause, Resume and Cancel buttons now go through the subscription service, sending the same webhooks and emails as everywhere else.

= 1.0.8 =
* Fixed: device deactivation failed with a database error ("Unknown column 'deactivated_at'") because the `wplm_machines` table was missing that column — devices could not be deactivated and clients received a corrupted response. The column is now part of the schema and is added automatically to existing installs on upgrade.
* Improved: REST responses are hardened so a database error can never leak into the JSON body (errors are suppressed on `wplm/v1` routes and still logged).

= 1.0.7 =
* New: product binding — each signed license now carries its product id (`pid`). Client SDKs configured with a product id reject any key issued for a different product, enforced online and offline. Includes a "Re-sign licenses" tool under Settings → Tools (with optional product-id backfill) to embed `pid` into existing keys.
* Fixed: `validate` did not hash the device fingerprint before lookup, so an already-activated device was reported as needing activation. Validation now matches activated devices correctly.
* Fixed: re-activating a device left the license inactive; the license is now reconciled to active whenever a device is bound.
* Improved: seat counts are now recomputed from the actual active devices on every activate/deactivate, so the count can no longer drift after an error or retry.

= 1.0.6 =
* New: `[wplm_license_manager]` shortcode — a standalone, themeable front-end license portal where customers check status, see devices, and deactivate seats on any page (no WooCommerce account needed).
* Changed: plan tiers are now labelled "License Types" throughout the admin and storefront (clearer wording; same underlying model).
* Docs: complete documentation site covering Guides, Subscriptions, WooCommerce, REST API, PHP API, Client Integration, and Reference.

= 1.0.5 =
* New: no-code webhook delivery presets — send events straight to Slack, Discord, or Email by pasting a URL/address (no receiver to build). "Custom endpoint" remains for signed JSON to your own backend.
* New: "Send test delivery" button to verify a webhook works before relying on it.

= 1.0.4 =
* New: reusable Subscription Plans with multiple Packages (Monthly/Yearly/Lifetime/benefit-based), assignable to any native WooCommerce product — no custom product types.
* New: storefront package selector, per-package pricing, and automatic subscription/license fulfilment on purchase.
* New: webhooks now fire on events — an event bridge forwards internal license/device/subscription actions to your registered endpoints (HMAC-signed, with hourly retry).
* New: `wplm_webhook_payload` filter to customise webhook bodies.
* Removed: the WPLM Subscription / WPLM Variable Subscription custom product types (superseded by Plans) and their associated WooCommerce-internals workarounds.

= 1.0.3 =
* Fixed: database installer failed to create the generators table because the reserved word `separator` was not quoted.
* Fixed: installer now verifies all tables exist before recording the schema version, so a partial install retries automatically.
* Fixed: schema upgrade check moved to `admin_init` to avoid "unexpected output during activation".
* Improved: KeyVault now always encrypts with XChaCha20-Poly1305 and stores an algorithm marker, so license keys stay decryptable across server/CPU migrations.
* Improved: the WooCommerce product Licensing tab now shows generators in a dropdown.

= 1.0.0 =
* Initial release: cryptographic licensing, device management, monitoring, revocation, native subscriptions, WooCommerce integration, and the full REST API.

== Upgrade Notice ==

= 1.5.0 =
Adds dated offers. Adds one database table (wplm_offers); the upgrade runs automatically.

= 1.4.1 =
Adds Change agreed amount for orders whose licences are already issued. No database change.

= 1.4.0 =
Adds Agreed amount and Amount received to the order screen, and Show / Copy for licence keys. No database change.

= 1.3.2 =
Deleting the plugin now keeps your data. If another copy of WP License Manager is installed in a different folder, do not use Delete on it: older copies delete everything when deleted. Deactivate it and remove its folder with your file manager, FTP or SSH.

= 1.0.8 =
Fixes device deactivation (adds a missing database column, migrated automatically). Recommended for all installs. Visit any admin page once after upgrading to apply the migration.

= 1.0.7 =
Adds product binding so a key for one product cannot be used in another, plus important activation/validation fixes. Run Settings → Tools → Re-sign licenses after upgrading to embed product ids into existing keys.

= 1.0.6 =
Adds a front-end license self-service shortcode and full documentation.

= 1.0.5 =
Adds no-code webhook presets (Slack/Discord/Email) and a test button.

= 1.0.4 =
Adds reusable subscription plans/packages and makes webhooks fire on events. Recommended for all installs.

= 1.0.3 =
Fixes database table creation and improves at-rest encryption portability. Recommended for all installs.
