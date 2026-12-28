# Changelog

All notable changes to WP License Manager are documented here.

The format follows [Keep a Changelog](https://keepachangelog.com/en/1.0.0/). This project uses [Semantic Versioning](https://semver.org/).

---

## [1.5.0] - 2026-12-28

### Added
- **Offers** (License Manager → Offers, administrators only). A named offer with a start and an end
  (entered in the site's time zone, stored in UTC; the start is inclusive, the end exclusive) takes a
  percentage (below 100) or a fixed amount off the plans or single licence types it covers, and
  optionally off the add-ons bought with the licence. It applies automatically during its dates, with
  no coupon code. Add, Edit, End now, and Delete for an offer nobody bought at. Once customers have
  bought at an offer, its start, discount and licence types are locked: it can be renamed, switched
  off, or have its end moved.
- **The price.** The product page and the cart show the list price struck through next to the offer
  price. Each part (licence, each add-on) is cut by the percentage and rounded to the store's
  decimals; a fixed amount is spread over the parts by list price, the rounding remainder on the
  licence type. An offer that would make a priced part free does not apply to it.
- **Renewals keep the offer price.** The order line's subtotal is the list price and its total the
  offer price. The subscription's `recurring_total` and each item's line total are the offer price per
  period, so every renewal invoice and card charge bills it, long after the offer ends. A lifetime
  licence gets it once. The order records the offer (`_wplm_offers`, and per line `_wplm_offer_id`
  and the signed-off terms); the subscription item records `offer_id`, `offer_name` and
  `list_total`, and the subscription and order get a note.
- **Invoice and email totals** read "List price", then "<Offer name> discount: −X", then the total.
  A coupon's part, when there is one, keeps its own "Discount" row.
- **Offer banner**: on the product page of a covered plan, and anywhere with `[wplm_offer_banner]`
  (`plan="ID"` / `package="ID"`). It shows the offer's name, what it takes off and a countdown run in
  the browser from the end time the server printed, then hides itself at the end. The HTML is the same
  for every visitor, so it is safe behind a page cache. Accessible: an `<aside>` named after the
  offer, a static "Ends <date>" for screen readers, a countdown hidden from them, and a once-a-minute
  countdown with `prefers-reduced-motion`. Filters `wplm_offer_banner_args` and
  `wplm_offer_banner_html` let an add-on reword or restyle it.
- The product form's data gains `sale_by_package` (offer id, name, type, amount, add-ons included,
  end time, list and offer first payment), for storefront scripts that show their own prices.
- **Public offer routes** for a storefront on another site (read-only, no key needed; they show only
  what product pages show): `GET /wp-json/wplm/v1/offers` lists the live offers (name, label, type,
  amount, add-ons included, start and end as Unix time) with every active licence type each sells at
  (its plan's name and profile) and its list and offer prices; `GET /wp-json/wplm/v1/offers/quote?package_id=&extras[id]=qty&cycle=`
  prices one choice exactly as the cart does. `Cache-Control: public, max-age` is never longer than
  5 minutes nor past the next start or end of an offer. Browsers on other sites can read them
  (WordPress's REST CORS headers).
- **Orders placed over the WooCommerce REST API follow the same rules** (a site that sells through
  this shop with `POST /wc/v3/orders`): a licence line (`_wplm_package_id`, with its `_wplm_extras`
  snapshot if any) sent at its list price, or at the offer price, is sold at the offer that applies
  now and recorded like a checkout line, so it renews at the offer price. A line at any other price is
  left as sent. With coupons, the same rule as the cart decides per line (below) and they never
  combine. A line may carry `_wplm_offer_seen` (the offer id the customer was shown): if that offer
  is over (ended, switched off or deleted), the order is refused with 409 `wplm_offer_ended` and nothing
  is created. An offer still on that does not price the line (another licence type, or a price it
  cannot cut) refuses nothing: the line sells at whatever applies now.
- Filter `wplm_offers_now` (the time offers are judged at; for tests).
- The translation template (`languages/wp-license-manager.pot`) is regenerated with every string.

### Rules
- **Coupons do not stack with an offer: per line, the one that costs the customer less over three
  years wins** (owner decision 2026-12-28; `OfferService::COMPARE_YEARS`, filter
  `wplm_offer_compare_years`). The offer's total is today's payment at the offer (the sign-up fee in
  full) plus every later payment at the offer price, since renewals keep it. The coupon's total is
  today's payment less the coupon, plus every later payment at list, because renewals bill without
  coupons, so a WooCommerce coupon is once-only. Payments counted: monthly 36, yearly 3, lifetime 1; a
  trial moves the first paid period to its end. The offer wins a tie. So a once-only 50% coupon loses
  to a 30% yearly offer (125,000 against 105,000), a coupon on a trial's sign-up fee does not beat the
  offer, and on a lifetime licence the bigger saving wins. One helper decides for the cart and REST
  orders (`OfferService::offer_beats_coupon()`). A line where the coupon won is sold at list less the
  coupon and renews at list; the cart says why. Before WooCommerce 8.8, which cannot skip a coupon per
  line, a coupon always wins.
- **Renewals keep the offer price for the life of the subscription**, long after the offer ends (owner
  decision 2026-12-28; pinned by a test 400 days on).
- **An agreed amount overrides the offer** (the subscription bills the agreed amount). Clearing the
  agreed amount goes back to the offer price the order was placed at.
- **The sign-up fee is charged in full.** The offer comes off the licence price only, so a 1.4.1
  agreed-amount change on such an order still weighs the line correctly.
- **A free trial** charges nothing for the trial (and shows no discount); the offer price applies from
  the first payment after it.
- **The end.** A cart made during the offer goes back to list price once it ends, even from a cached
  page: every cart is priced again on the server. A checkout started at the offer price is stopped
  once with a notice, so the customer sees the new price before paying (classic checkout: a notice;
  block checkout / Store API: a 409 with the same message). An order placed during the
  offer and paid later (a bank transfer) keeps the offer.
- **Overlaps are refused at save**: two switched-on offers whose dates overlap may not cover the same
  licence type (an offer for every plan overlaps everything). Back-to-back offers are fine. Offers
  written around that check resolve deterministically: the lower price, then the one ending first.
- Not covered: add-on plans (add-ons for a licence the customer already has) and plans built at
  purchase are sold at their own prices.
- An order line whose total was changed by hand after checkout is issued at list price, with a note.
- The REST API cannot change an order's offer records.

### Database
- New table `wplm_offers`; `WPLM_DB_VERSION` 1.5.0. The upgrade runs on the next request. Until it
  has, no offer applies.

### Known issues
- Unchanged from 1.4.1: three HPOS order-storage tests fail in the local test environment
  (`PackageExtrasTest` ×2, `RenewalRollbackTest` ×1, "get_customer_id() on bool").

---

## [1.4.1] - 2026-12-27

### Added
- **Change agreed amount, for an order whose licences are already issued.** An order issued before
  1.4.0, or at list price, showed "List price. Locked: the licence is issued", so a negotiated price
  (say Rs 35,000 on a Rs 50,000 licence) could not be recorded. Under the locked amount on the order
  screen there is now a *Change agreed amount* action, for administrators only (`manage_options`). It
  opens the new amount, a required *I understand this changes the order total and future renewals*
  box, and *Email the customer the updated invoice* (off by default). Without the confirmation nothing
  changes.
  - **The order.** Each licence line keeps its list price as its subtotal; its total becomes its share,
    with the same proportional split and rounding as before. The totals are recalculated and the split
    is signed again. The order note reads "Agreed amount changed from X to Y by <user>", with each
    line's share and what it renews at. The amount received (posted with it, or as recorded) must fit
    the new total, or nothing changes. After a change the screen always says "Agreed amount changed
    to Y". Saving the same amount again changes nothing and emails nothing.
  - **Nothing is issued again.** Fulfilment does not run, no key is generated, the status is not
    touched and the Completed email is not sent. When the invoice box is ticked and the save has no
    errors, WooCommerce's customer invoice / order details email goes to the customer, after
    WooCommerce saves the billing details, so it reaches an address changed in the same save.
  - **Renewals.** On a monthly or yearly licence, the subscription's licence item and each renewing
    add-on's item bill their new shares. On a lifetime licence, the add-ons subscription's items do the
    same. Each recurring total is again the sum of its items. Items from other orders are not
    touched. An add-on removed from its subscription since has nothing to change, and the note says so.
    Add-ons still waiting to be added join at their new shares. Renewal orders already created and
    unpaid keep their amounts. They are listed in the order note and on the screen after the save, so
    they can be changed or cancelled by hand. A lifetime licence and one-time add-ons only change the
    order.
  - **Orders with no split** (issued before 1.4.0, or at list price) are weighed at the list price the
    line recorded: its subtotal, less the extras' list prices and the sign-up fee charged at checkout
    (the subscription's; when there is none, the licence type's current fee, and the note says so), is
    the licence type's price per period. A trial line charged no price at checkout, so it uses the
    licence type's price.
  - **Rules.** The amount can be 0 up to the list total per billing period, and sign-up fees are waived.
    Nothing that renews may be left at 0. A quantity other than 1, or an add-on for a licence the
    customer already has, refuses the change. A subscription whose items no longer match the order is
    refused, with a pointer to its own Recurring Amount: it was switched to another plan, it bills on
    another schedule than the order sold, its recurring amount is not the sum of its items (set by
    hand), it has an adjustment item, or its licence item has moved to another line.
  - **A sign-up fee charged at checkout stays charged:** the line is never taken below it.
  - **Coupons afterwards.** Once changed, an issued licence line keeps its share when a coupon is
    applied or removed (or the order is recalculated): WooCommerce resets line totals then, and the
    shares are put back, with taxes recalculated. A line total edited by hand goes back too, and the
    order note says so. The amount changes only through Change agreed amount.
  - **A coupon does not refuse here.** It refuses an agreed amount on a line not yet issued so that a
    licence never goes out at a price the order does not charge. Nothing is issued on an issued order.
    WooCommerce locks a paid order's items, so the coupon came from checkout. The amount typed is the
    licence lines' whole price and replaces what the coupon took off them. The note says the coupon
    stays on the order as it was at checkout.
  - **A free trial does not refuse either.** Its order line keeps what it charged at checkout
    (nothing for the licence); only its subscription bills the new share. The note says so. Whether
    a line was sold with a trial is read from its subscription (its trial end), not from the licence
    type as it is now.

### Fixed
- After the site's security keys change, an issued licence line whose add-ons are still waiting (their
  first try failed) now adds them at the shares read back from the line, when the line confirms them.
  Before, fulfilment refused them until the amount was saved again, and on a fully issued order the
  amount can no longer be saved. A line not yet issued is still refused until the amount is saved again.
- The REST API refused a write of the agreed-amount meta by key, but a `meta_data` entry naming one of
  its rows by `id` with another key renamed the row. Such an entry is now refused on the order and on its
  lines, and so is one that renames another row to one of these keys.

## [1.4.0] - 2026-12-27

### Added
- **Agreed amount for an order's licences and add-ons: sell them below list price** (owner decisions
  2026-12-27). On the WooCommerce order screen, in the order totals, one field: *Agreed amount for
  licences and add-ons (what the customer pays for them). Leave blank for list price. Other lines and
  shipping are added on top.* It is the price of the order's licences and their extras together (a Rs 40,000 licence type with Rs 10,000 of extras, list Rs 50,000, sold for
  Rs 20,000). Each line keeps its list price as its subtotal and takes its share as its total, so the
  order, the admin screen and every email show the discount and the lower total. An order note records
  "Agreed amount Rs 20,000 for the licences and add-ons (list Rs 50,000)", each line's share (licence type and
  each add-on) and what it renews at.
  - **The split.** The agreed amount is spread over every part of every licence line (each licence type
    at its list price per billing period, each extra at its list price) in proportion to list price.
    Each share is rounded to the shop's decimals, and what rounding leaves over goes on the first
    licence type, so the shares add up to exactly the agreed amount. Licence type 40,000 + extras 10,000
    agreed at 20,000: the licence type is sold at 16,000 and the extras at 4,000.
  - **Why one order-level field.** Once extras share the discount, a per-line amount would mean typing a
    figure that is then split again inside the line, and an order with two licence lines would need the
    admin to do the split by hand. The deal is one figure for the order, so the field is one figure for
    the order. Each line shows its share (read-only) under it.
  - **When it applies:** on save, at `woocommerce_process_shop_order_meta` priority 35. WooCommerce saves
    the items at 10 and the status at 40, so the order it then reads, completes and hands to the
    Completed email already carries the new totals. Setting the amount and *Completed* in one save works,
    and so does completing the order later from the orders list.
  - **Renewals bill the shares.** Fulfilment issues each licence at its licence type's share and each
    extra at its own share. A monthly or yearly licence's subscription bills its licence share plus its
    renewing extras' shares, in `recurring_total` and in each item's `line_total`. On a lifetime licence,
    monthly / yearly extras renew at their shares on their add-ons subscription. Every renewal invoice,
    card charge and dunning retry reads the subscription, never the package. A lifetime licence and
    one-time extras are paid once.
  - **Rules.** 0 up to the order's list total per billing period. Nothing that renews may be left at 0
    (a monthly / yearly licence, or a monthly / yearly extra whose share rounds to 0): each renewal
    invoice would be for nothing. A **sign-up fee is waived**: the subtotal stays the list first payment
    (fee included), and the licence type weighs its price per period, so a renewal never costs more than
    list. Works the same for packages built at purchase (dynamic plans).
  - **Refused, with the reason:** an add-on for a licence the customer already has, a free-trial licence
    type, a quantity other than 1, an order with a coupon. One refused line refuses the order's agreed
    amount.
  - **Only the order screen's save makes an agreed amount.** The order stores the split as saved (the
    amount, and per line the list prices it was weighed at and its shares) with an HMAC over it. With no
    valid signature (order meta written any other way, e.g. through the HPOS custom-fields box, or the
    site's security keys changed since) nothing is issued, neither at the agreed price nor at list price
    (which the order does not charge): the order note asks for the amount to be saved again on the order
    screen, which signs it again, and completing again retries.
  - **Issued shares are never dropped.** If the signature no longer holds on a partly issued order, a
    re-save reads each issued line's share back from the line itself, taken only when its recorded shares
    add up and match what the line charged; otherwise the save (and clearing) is refused with the reason.
  - **Fulfilment trusts nothing on the lines.** It issues each line at its saved share. A line not yet
    issued is refused (the order note says why; completing again retries) unless the order still takes
    an agreed amount for it (no coupon, quantity 1, no trial, not an add-on) and its total is still its
    share. So a coupon applied after the amount was set (or applied and removed), or a quantity or line
    total changed in the items box, never issues a licence at a price the order does not charge. Saving
    the screen again with the same amount puts the lines right. With a coupon on the order the field
    stays on screen with the reason, so it can be cleared.
  - **A partial fulfilment never sticks.** Shares are the saved ones, so a list price changed between a
    partial fulfilment and its retry does not block the retry, and the lock is per line: lines not yet
    issued can still be saved again (the amount includes the issued shares and must be at least their
    total) or cleared, while issued lines keep their shares.
  - **The stored meta is protected.** The line meta is hidden from (and so refused by) the line meta
    editor. The meta is left out of WooCommerce's REST order responses (order and lines), and an orders
    request (batch included) that changes any of it is refused with 400 before the endpoint runs, so
    nothing is stored. Sending a stored value back unchanged (a read-then-write round-trip) is accepted.
  - **Who.** Only WPLM's manage capability (`manage_options`, as for a subscription's Recurring Amount)
    sees and sets the agreed amount: it sets what renewals bill. A shop manager still records the amount
    received.
  - **Numbers.** Amounts are numbers of 0 or more with no more decimals than the shop's prices
    ("20.000" in a shop without decimals is refused, never read as 20). Both fields' formats and the
    agreed amount's rules are checked before either is saved; the amount received's cap (at most the new
    order total) is checked after the agreed amount is applied.
  - **Locked once issued.** After any of the order's licences or subscriptions exists, the amount is
    shown, not edited, and a posted value is ignored. A live subscription's price is changed on its own
    screen (License Manager → Subscriptions → Recurring Amount), as before.
  - An invalid amount saves nothing, shows why, and keeps the order from being marked Completed on that
    save, so a licence is never issued at a price nobody agreed.
- **Amount received** (per order, optional) for part payments. Set, the order note, the admin order totals,
  the customer's emails and My account show *Agreed · Received · Balance due* (agreed is the order total).
  Blank means paid in full and shows nothing. It stays editable after the licence is issued, to record a
  later payment, with an order note on every change. Stored as order meta `_wplm_amount_received`. The
  licence is never held back for a balance, and renewals still bill the agreed amount.
- **Licence keys in full for administrators.** The licences list keeps each key masked
  (`ABCD••••WXYZ`) and adds **Show** and **Copy** for users with WPLM's manage capability
  (`manage_options`). The full key reaches the browser only for them, in a `data-` attribute, and never
  in a URL. New **Customer** (name and email, linked to the user) and **Order** (linked to the order)
  columns.
- The licences list's Order column links by order id, without loading each row's order (falling back to
  the classic edit link on WooCommerce releases without `OrderUtil::get_order_admin_edit_url`).
- The order screen's **Licence keys** box lists every licence whose `order_id` is the order (not only
  those named in the order's meta), with Show / Copy, status and Edit / Revoke / Resend. Administrators
  only, on the posts and the HPOS order screen.

### Security
- **The order screen's key box showed the first 16 characters of each decrypted key to anyone who could
  open the order**, shop managers included. It is now registered for `manage_options` only and shows the
  key masked, with Show / Copy for administrators.

### Tests
- `AgreedAmountTest` (30), driven through WooCommerce's own order-screen save (items save, this feature,
  order-data save): the discount and totals, the Completed email's order object and mail text, the
  subscription and renewal invoice at the agreed amount, the sign-up fee rule, blank and cleared,
  validation blocking completion, the lock after fulfilment, refused lines, dynamic lines; extras: the
  proportional split with the rounding remainder on the licence type, the licence subscription's items
  and renewal at the shares, a lifetime licence's add-ons subscription renewing at the extra's share, an
  amount below the extras total, an extra that would renew free refused, and the split itself (remainder
  up or down, a free licence type, two decimals); two licence lines sharing one amount; the review's
  cases: a coupon added after, a coupon added and removed, a quantity or line total changed after, price
  meta written by hand, the line meta editor and the REST API refused, a shop manager unable to set it
  but able to record a payment, too many decimals; amount received (three lines in the note, the screen
  and the email; validation before anything is saved; later payments; renewals unaffected); and a shop
  whose prices include 16% tax (the customer pays exactly the agreed amount, at 0 decimals).
- `LicenceKeyRevealTest` (4): administrators get Show / Copy and the new columns; a shop manager or editor
  gets no full key anywhere in the HTML and no order box; the box lists exactly the order's licences by
  `order_id`.
- Mutation-checked on the final code (42 mutants, all caught): an invalid signature falling back to list
  price, issued shares not read back (or read back without either check) when the signature fails, an
  unconfirmable issued share not refusing the save, the meta left in REST responses, a REST round-trip
  of a stored value refused, the save hook at 45 instead of 35, each
  fulfilment path without the agreed price, the extras fulfilled at list instead of their shares, the
  line's stored price trusted, the signature not checked, the order meta not matched to the split, no
  terms re-check and no line-total check for a line not yet issued, a whole-order lock instead of per
  line, an amount below the issued shares accepted, issued lines cleared, an unchanged amount not
  re-applied to changed lines, the REST guard off, the meta not hidden from the line editor, the agreed
  amount gated on `manage_woocommerce`, extra decimals accepted, the amount received not checked before
  saving, the field hidden while refused but set, the split weighted per line or by the first payment,
  no rounding remainder, the remainder always on the largest share, a posted value on a fully issued
  order not ignored, no status hold, no cap, the sign-up fee kept, no received cap, a renewing part left
  free, tax not taken out of an amount entered with tax, the reveal or the box (render, registration)
  without the capability, the box queried by the wrong column.

---

## [1.3.2] - 2026-10-27

### Fixed
- **Deleting the plugin deleted all its data, with no way to stop it.** `uninstall.php` dropped the
  licence tables and every `wplm_` option unless `wplm_keep_data_on_uninstall` was set, and no screen
  ever set it. Uploading the release ZIP over a copy from GitHub's "Download ZIP" (folder
  `wp-license-manager-main`) installs a second plugin, and Delete on the old copy wiped a live licence
  server: licences, devices, activation log, subscriptions and generators. It now keeps everything
  unless **Settings → Uninstall → Delete all data** is ticked, off by default. A site that set the
  old keep option by hand keeps its data either way.
- When the box is ticked, every table is dropped. The old list missed `plans`, `packages` and
  `entitlements`; the installer and uninstall now share one list (`Install\Tables`). Every `wplm_`
  option and transient goes too (the old list missed newer ones), and all five scheduled events are
  cleared (it missed `wplm_five_minutes` and `wplm_lapse_notices`).

### Added
- **A notice when a second copy is installed** under another folder name
  (`Admin\DuplicateCopyNotice`), saying not to use Delete on it, because a copy older than 1.3.2
  runs its own uninstall, and how to remove its folder instead.

### Tests
- `UninstallTest` (6): the table list is every table the installer creates; by default nothing is
  dropped and the keypair stays; ticked, every table, option and transient goes and other options
  stay; the old keep option still wins; an unticked box saves as off; a second copy is found.
  Mutation-checked (wipe by default, a table missing from the list).

---

## [1.3.1] - 2026-10-27

### Added
- **License Manager → API Keys screen.** Create a key for the management REST API, pick read, write
  or read and write, see its owner, the last seven characters of its consumer key and when it was last
  used, and revoke it. The consumer secret is shown once, on the page that created it: it is stored only
  as a SHA-256 hash and is never kept in plain text, not even in a transient across a redirect.
- **`ApiKeyService`** issues and revokes keys for both the screen and `POST /api-keys`. It refuses an
  unknown permission or a user that does not exist.
- **`ApiKeyRepository::find()`.**

### Fixed
- `POST /api-keys` called `ApiKeyRepository::insert()`, which does not exist, so creating a key over
  REST was a fatal error. With no admin screen either, there was no supported way to get a first key.
- The stored `truncated_key` was an ellipsis plus seven characters (eight) for a `CHAR(7)` column, so
  the insert would have failed even with the right method. It now stores the last seven characters
  and the screen adds the ellipsis.
- `GET /api-keys/{id}` called a missing `ApiKeyRepository::find()`.
- A key's `created_at` defaulted to site time while `last_access_at` is UTC. Both are UTC now.

### Security
- **A WPLM API key acts only on `wplm/v1` routes.** `BasicAuth` signed the request in as the key's
  owner on every REST route, so a key owned by an administrator (even a `read` key) could act as that
  administrator on `wp/v2` and other plugins' routes. It now passes through outside `wplm/v1`
  (`BasicAuth::is_wplm_request()`, which reads the raw request so it works for pretty and plain
  permalinks and for sites in a subdirectory).

### Tests
- `ApiKeysTest` (6): issue over REST with a write key, fetch by id, a read key refused on POST, a
  revoked key no longer signs in, the `wplm/v1` scope (including `wplm/v10` and plain permalinks), and
  bad input refused. Scope and truncated-key length mutation-checked.

---

## [1.3.0] — 2026-10-15

### Added
- **Package extras at purchase.** Beside a licence type the customer can tick **extras**: modules and
  extra quantities (users, seats, phones…). The result is one key and one bill. A recurring licence gets
  one subscription that bills the base and every extra, and each renewal bills base + extras and extends
  every line. A lifetime licence is one payment. WP License Manager stays product-agnostic: a plugin for
  the licence profile prices the extras through the hooks below.
- **`Package::billing_key()`** returns how a package is priced for extras:
  - `month`: recurring, every 1 month.
  - `year`: recurring, every 1 year.
  - `lifetime`.
  - `null` for anything else (one-time, other intervals).

  A package with a **trial is offered no extras** at purchase: the filter is not even called.
- **Hooks:**
  - `apply_filters( 'wplm_package_extras', array(), array $ctx )` returns the offers for a context.
    - `$ctx` always has `profile`, `plan`, `billing`, `flow` (`new` | `existing`), `package`, `license`
      and `held_modules`.
    - Each offer has `id`, `label`, `group`, `unit_price`, `max_qty`, `lines` (per unit), and optionally
      `requires` (any-of groups of module codes, every group to be met), `term_days` and `description`.
  - `apply_filters( 'wplm_package_extras_snapshot', array $snapshot, array $ctx )` adds keys to the
    order-line snapshot (for example a price-list version). Unknown keys are kept; WPLM's own
    (`billing`, `flow`, `items`) always win.
  - `do_action( 'wplm_package_extras_form', array $data )` prints the form after the licence-type radios.
    - `$data` holds `plan`, `flow`, `offers_by_package`, `offers_by_license`, `base_prices` (each
      package's first payment, sign-up fee included) and `currency`.
    - With nothing hooked, WPLM prints a plain, accessible fallback: a checkbox or number input per
      offer, shown for the selected licence type or licence. The other groups are `disabled`, so their
      same-named fields never post.
- **What WPLM holds an offer to, whatever the filter returns** (`PackageExtrasService::offers()`):
  - **Dropped:**
    - a bad or repeated id (`[a-z0-9:_-]`);
    - a price that is not a finite number of 0 or more;
    - `max_qty` below 1;
    - lines the profile does not allow;
    - a `term` offer without `term_days`;
    - a module offer for a module already held. A term offer is never "held", so packs stack.
  - **Rounded:** prices to the shop's decimals.
  - **Bought once:** a module-only or term offer (`max_qty` forced to 1).
  - **Refused choices** (`PackageExtrasService::choose()`), with a message the customer sees:
    - an id that is not offered (a held module says so);
    - a quantity below 0 or above `max_qty`;
    - a requirement that is not met. Requirements are the profile's `requires` plus the offer's own,
      checked against the held modules and the modules ticked now. On an existing licence, any module
    still live there (not read-only) also meets a requirement, as the add-on checks read it.
- **The browser's price is never used.**
  - The posted field is `wplm_extras[<offer id>] = <qty>`, and the cart keeps only that choice
    (`wplm_extras`).
  - The price is rebuilt from the filter on add to cart, on every cart total (`first payment of the
    base + extras`), in the cart display, in `woocommerce_check_cart_items` (stops the checkout with
    the reason) and when the order line is saved.
  - A line with extras is forced to quantity 1.
- **The order line keeps the sale:**
  - `_wplm_extras` (JSON: `billing`, `flow`, `items` with id, label, qty, unit_price, amount, lines
    already × qty, term_days). It also records what the sale was made against:
    - a new licence: `base_price` and `base_signup_fee`. The subscription is created at that price,
      so the renewal is exactly what the cart showed, even if the licence type's price changes before
      the order is completed;
    - an existing licence: `target_subscription_id` and `target_paid_through` (null for lifetime);
  - `_wplm_extras_total`;
  - a visible **"Add-ons"** entry ("Factory; 2 × Extra phone").
- **Fulfilment writes from the snapshot only:**
  - The snapshot is checked **before a key is generated**: its billing must still be the package's,
    and every line valid for the profile.
  - The licence is issued as before (`source = plan`). The extras are written with `source = addon`
    and the order id.
    - **Recurring:** extras are paid through the same day as the base and join the new subscription,
      one item per extra (`addon`, `extra_id`, `entitlement_ids`). The recurring total is the sum of
      the items.
    - **Lifetime:** extras are undated.
    - **Term** (`term_days`): a dated line that never joins a subscription.
  - **Idempotent:** `_wplm_license_ids` marks the licence done and `_wplm_entitlement_ids` the extras;
    `_wplm_plan_fulfilled` is set only when both are. A retry does only what is missing and never issues
    a second key. An extras step that fails part-way removes every line it wrote.
  - **One fulfilment at a time per order.** Two completions at once (a gateway callback and the return
    page) could both see an unfulfilled line. Fulfilment now first claims the order with an atomic
    insert of the option `wplm_fulfil_lock_{order id}`, reads the order again, and releases the claim
    when done. A claim older than 5 minutes (a request that died) is taken over. A completion that finds
    the order claimed does nothing, logs it, and leaves an order note saying to complete the order again
    after 5 minutes if nothing appears. This covers every plan line, not only extras.
- **Extras for an existing licence.** The add-ons product (plan kind `addon`) prices extras with the same
  filter (`flow = existing`, the licence's billing). It needs **no stored packages**:
  - The product is purchasable, and the licence picker and form render, when the filter offers something
    for one of the customer's licences.
  - The cart keeps `wplm_addon_license_id` + `wplm_extras`.
  - Fulfilment checks the extras as one in-memory add-on (id 0, the add-on plan, the licence's billing),
    so every add-on rule still applies (status, trial, overdue, base module, "already has",
    requirements, `wplm_addon_eligibility`).
  - **Checked again at completion, item by item.** An extra whose module the licence now holds for the
    same term is refused, for example when two orders for the same module were both paid before either
    was completed (placed before this check, or a gateway that reports a payment on its own). The line
    fails with an order note and nothing is added, so the module is never added twice. Term items
    (packs) are exempt: they stack.
  - **A module a paid order not completed yet adds is held before payment.** Add to cart, checkout
    and an order paid later refuse extras or a stored add-on whose module a paid order of the customer's
    (on hold, processing, or completed with its add-ons still to be added) already adds to the licence:
    "Your order #12, not completed yet, already adds Factory to your licence ending ABCD. Wait for it to
    be completed, or ask us to cancel it" (an order on hold may be a bank transfer never paid, which the
    customer cannot cancel; for a completed one: "… is still adding …, please contact us"). Both were
    charged before, and the second was refused at completion for a refund by hand. An order not paid
    yet holds nothing (the first one paid wins); a line already added, taken back or refunded in full
    holds nothing. Not counted at completion: there the first order completed adds the module
    (`AddonService::unfulfilled_addon_modules()`).
  - **The same module twice in one cart** for one licence is refused when added, and again at checkout.
  - **Aligned to the plan as it is at completion.** If the plan renewed between the sale and completion,
    the extras cover through the new day, and an order note tells the shop (no proration is invented).
    If the licence is billed on another subscription now, or is overdue, the line fails with an order
    note.
  - **Stored add-ons and extras on one plan:** the form adds a "None — only the add-ons ticked below"
    choice, checked by default for a licence that is offered extras. Posting a stored add-on together
    with extras is refused with a notice: one cart line is one or the other.
  - Stored add-on packages (1.2.6) work exactly as before.
  - **Plan editor:** an add-on plan may be saved with no add-on types. It then warns when no plugin
    prices add-ons (`wplm_package_extras`). The plans list shows "Add-ons priced by a plugin", and the
    product **Licensing** tab lists it as "Name (add-ons priced by a plugin)".

- **Recurring add-ons on a lifetime licence.** An add-on with no lifetime price can still be sold to a
  lifetime licence or licence type. The customer pays it monthly or yearly on a subscription that bills
  **only add-ons**, while the licence itself stays lifetime.
  - **Offer:** in a lifetime context only, the filter may return
    `'recurring' => array( 'month' => ?float, 'year' => ?float )` (at least one set) with
    `'unit_price' => null`. WPLM refuses such an offer in any other context, with a unit price as well,
    with a negative price, with no price for either cycle, or as a term. Every sanitised offer carries
    `recurring` (null for an ordinary one).
  - **Cycle:** `wplm_extras_cycle` (`month` | `year`) is posted and kept in the cart. There is one cycle
    per cart line. The default is monthly, unless a ticked recurring add-on has no monthly price; then
    it is yearly. A ticked add-on with no price for the chosen cycle is refused.
  - **Forced cycle:** a licence that already has an add-ons subscription is forced to that
    subscription's cycle, whatever is posted. New recurring add-ons join it, aligned with its
    paid-through day, and are paid in full now.
  - **Today's price** = lifetime base (new purchase only) + lifetime add-ons + one cycle of each
    recurring add-on.
  - **Form data** gains `cycle_by_license` (licence id → the forced `month`/`year`, or null when the
    customer chooses). The fallback form shows a Monthly / Yearly choice when a recurring offer is
    listed.
  - **Snapshot** gains `cycle` on the line and on each item. An item's cycle is null for lifetime and
    term items. Its `unit_price` is the price charged for that cycle. An existing-licence sale also
    records `addons_subscription_id` and `addons_paid_through`.
  - **Fulfilment** creates one add-ons-only subscription, or reuses the licence's open one:
    - billed every 1 cycle, one item per recurring add-on (`addon`, `addons_only`, `entitlement_ids`);
    - `recurring_total` is the sum of its items;
    - the first period is paid now, so its lines are paid through today + 1 cycle;
    - the lines have `source = addon` and the subscription's id.
    - It stays pending until its first line is written, and a retry reuses it
      (`_wplm_addons_subscription_id` on the order line). A changed, on-hold or overdue add-ons
      subscription fails the line with a note; a renewal since the sale is noted.
  - **Renewals** of the add-ons subscription charge only its items and extend only its lines.
  - **Safety:** an add-ons-only subscription is marked by the new column
    `wplm_subscriptions.addons_license_id` and is **never bound through `license_id`**. Every path that
    moves a licence because of a subscription checks for it explicitly and leaves the licence alone:
    - status sync (`SubscriptionService::update_status`, which also covers pause, resume, cancel, REST,
      My Account and the admin screen);
    - renewal extension (`RenewalProcessor::apply_payment`);
    - the seat change on a plan switch;
    - `bind_license()`, which refuses to bind it.
    On hold, cancelled, expired, failed or refunded: only its own lines lapse, after their paid-through
    day plus grace.
  - **Refunds:** a full refund of the order that bought the licence still suspends or revokes the
    licence, and now also cancels its add-ons subscription. A refund of an order that added to an
    existing licence removes only its own add-ons, even when that order opened the add-ons subscription
    and later orders joined it; the subscription is cancelled only when nothing is left on it. The
    licence is untouched either way.
  - **Emails:** the cancelled, expired and payment-failed emails for an add-ons subscription say the
    lifetime licence keeps working and only those add-ons stop. Webhooks for it are `subscription.*`
    only: no `license.*` event is ever derived from it.
  - **Labels:** "Add-ons for licence ending ABCD" appears in the admin subscription list and screen and
    in My Account. The licence's admin panel lists its add-ons subscriptions under its own lifetime
    status.
- **Tax.** Extras are part of the same order line as the licence type, so they follow the product's tax
  class and the shop's "prices entered with tax" setting exactly like the base, at checkout and on
  renewal invoices (which bill the subscription's recurring total on the same product).
- **Partial refunds** change no licence line: WPLM cannot tell which extra a part refund was for. An
  order with extras gets a note saying so. To take an extra back, remove its line on the licence screen;
  its billing goes with it. A full refund works as described under "Changed".

- **Mark add-ons settled** (the WooCommerce order screen, posts storage and HPOS alike). An add-on line
  refused at fulfilment for good used to stay open forever: the order was never marked fulfilled, the
  line kept holding its modules and its monthly / yearly cycle against the customer's next purchase
  ("Your order #N is still adding …, please contact us"), and a partial refund did not release it. Now:
  - a line whose add-ons are still to be added on a **completed** order (package extras or a stored
    add-on for a licence the customer already had, or the extras of a licence bought with them once
    that licence is issued) gets a **Mark add-ons settled** tick in the order's items, and the order a
    **Mark add-ons settled** order action with an optional note. Needs `manage_woocommerce` and the
    form's nonce.
  - Settling stamps the line `_wplm_addon_settled` (JSON: `by` user id, `at` UTC, `note`) and adds an
    order note ("add-ons on line "X" marked settled by Y: note"). It writes and removes no line and
    moves no money.
  - A settled line no longer holds its modules or its add-ons cycle anywhere (product page, add to cart,
    checkout, order-pay, the Store API) and is never added later, however often the order is completed
    again (`AddonService::released()`). Once every line of the order is done, the order is marked
    fulfilled (`_wplm_plan_fulfilled`).
  - What settling leaves as it is, the order note names: add-on lines an earlier attempt of the order
    left on the licence without recording them (not another line's, which a retry records) stay there ("remove
    them on the licence screen if they should go"), and still count as the settled line's, so a sibling
    line of the order is written as usual on the next completion.
  - **Settling cancels the add-ons subscription the line opened (or joined) when it never billed** —
    add-ons-only, still pending, no items and no lines (`AddonService::end_unbilled_addons_subscription()`,
    as a full refund does). It is cancelled, never deleted, and the note says "Its add-ons subscription
    #N never billed and was cancelled". Left pending it kept the licence's monthly / yearly add-ons on its
    cycle for good, so the customer could never buy yearly. One that has billed, or that holds another
    order's lines, is left as it is (and the note keeps its usual wording). Another order sold against
    the cancelled one is billed on a new add-ons subscription when it is completed, as after a refund.
  - A line whose add-ons are on the licence already — an attempt wrote exactly what it adds and was cut
    off before recording them — is never settled (no tick, no action): completing the order again
    records them (`AddonService::retry_records()`), and they are billed.
  - Settling twice changes nothing and adds no second note. It claims the order's fulfilment lock, so
    it never races a completion.
- **Undo settled add-ons** (the same order screen, posts storage and HPOS). A settled line gets an
  **Undo settled add-ons** tick, and the order an **Undo settled add-ons** order action with an optional
  note — the same rules as settling: `manage_woocommerce`, its own nonce (`wplm_unsettle_addons_<id>`)
  and the order's fulfilment lock.
  - Undo moves the stamp into `_wplm_addon_settled_history` (a JSON list of `settled` — the stamp —,
    `undone_by`, `undone_at` UTC and `note`) and deletes `_wplm_addon_settled`, so the line holds its
    modules and add-ons cycle again. The order's fulfilled mark (`_wplm_plan_fulfilled`) goes when a
    line of the order is left to do, and the order note says "settled add-ons on line "X" reopened by Y
    — set the order to Completed again to add them".
  - It writes no line and brings back no add-ons subscription settling cancelled. Completing the order
    again runs the usual checks: the line may join or open an add-ons subscription, or be refused again
    with the usual note (and then be settled again).
  - Undoing a line that is not settled does nothing (no note, no history entry).
- **A refunded renewal takes its period back.** Until now a full refund of a monthly / yearly renewal
  order changed nothing: the customer kept the month they got their money back for.
  - **At payment** (`RenewalProcessor::apply_payment()`, shared by paid renewal invoices and the cron's
    card charge), an order carrying the payment gets `_wplm_renewal_snapshot` (JSON), written before
    anything moves and completed after: `subscription_id`, the billing `interval` and `period`,
    `before` / `after` (`next_payment`, `last_payment`, `status`, `failed_attempts`), `lines` (line id
    => `from` / `to` paid-through dates, from `EntitlementService::extend_subscription_lines()`'s new
    optional `&$moved` collector), a classic licence's `license` (`id`, `from` / `to` expiry) and the
    `renewal_id` row. The order is stamped `_wplm_renewal_applied` (the card path too).
  - **Card renewal orders are renewal orders.** The order a gateway module builds for a cron card charge
    (`wplm_create_renewal_order`) is now stamped like a renewal invoice (`_wplm_is_renewal`,
    `_wplm_subscription_id`, `_wplm_renewal_term_days`, `_wplm_renewal_cycle`;
    `RenewalProcessor::stamp_renewal_order()`, shared with `SelfServiceRenewal`), with
    `_wplm_renewal_applied` in the same save. Completing it again after a refund applies it again,
    exactly once; completing it twice without a refund extends once. Card orders made before this
    change carry no flag and still roll back from their snapshot.
  - **On a full refund** (`woocommerce_order_status_refunded`, priority 10 — before the add-ons'
    listeners at 20), `RenewalProcessor::roll_back()` takes back what that renewal moved: each line's
    paid-through date (`EntitlementService::roll_back_line()` / `taken_back()`), the subscription's next
    payment and a classic licence's expiry (`LicenseService::roll_back_term()` / `expiry_taken_back()`,
    through `update()`, so the offline token is re-signed). Only for orders with `_wplm_is_renewal` or
    a snapshot, `_wplm_renewal_applied`, and no `_wplm_renewal_rolled_back`.
    - Still where the renewal left it → back to where it was, exactly.
    - Moved further by later renewals that each continued from the old end → back by exactly one
      billing period, counted in calendar periods (a month as a month). Never by the days a renewal paid
      after grace skipped: refunding a renewal that started afresh after a lapse, under a later one,
      takes back one month, not the lapse with it.
    - Moved by a later renewal that started afresh after this period had ended → left as it is: the
      refunded period is over, and the later payment owes nothing to it. The note says so.
    - A line removed since, or already earlier (moved by hand), is left as it is.
    - **Refunds in any order.** Rolling back a renewal that is not the latest also moves back the
      snapshots of the renewals paid after it (each keeps a `rebased` record: `order`, `at`), so
      refunding one of them later still takes back exactly its own period. Refunding two renewals
      oldest first takes both periods back.
  - **One at a time.** A rollback holds the claim `wplm_renewal_lock_{subscription id}`, reads the order
    again inside it, and stamps it `_wplm_renewal_rolled_back` (`at`, `by`, dropping
    `_wplm_renewal_applied`) before anything moves, so an overlapping refund (an admin and a gateway
    webhook) or a listener re-entering finds it done and moves nothing more. A refund that finds the
    claim held moves nothing and says how to retry (Completed, then Refunded again: completing a renewal
    still marked applied extends nothing).
  - **A dated add-on that joined after the renewal is kept.** Only the lines in the renewal's snapshot
    move back, and the subscription's next payment follows them alone. An add-on bought after the
    renewal (co-termed with the renewed period) keeps the period it was bought for; the note says
    "Kept: Factory, added by order #N (paid through D)". `wplm_entitlement_saved( $line, 'rolled_back' )`
    fires only for the lines that moved. Every line in the snapshot moves back, whatever order added it:
    an add-on bought while the renewal's invoice was still unpaid (Renew now, early) has a later order
    id, yet paying the invoice extended it, so the refund takes it back with the rest and the next
    renewal charges for it. A renewal paid before snapshots keeps a line only when a later order added
    it at or after the moment the renewal was paid (the order's paid date, else its completed date).
  - **Completed again after a refund, a renewal extends only what it extended the first time** (its
    earlier snapshot): an add-on that joined meanwhile keeps the period its own order paid for, and the
    next renewal charges for it with the rest.
  - **Known limitation:** an add-on bought while a renewal invoice is unpaid is not on that
    invoice, yet paying the invoice extends it with the rest (one period not charged). A refund of the
    invoice takes it back.
  - **Skipped once at the next renewal** (`RenewalProcessor::items_paid_ahead()`). An add-on item whose
    lines already reach the date the next renewal gives the subscription's lines
    (`EntitlementService::renewal_target()`) is not charged that time and its lines are not extended:
    the card is charged the rest (the renewal row records it), the invoice leaves the item out, and the
    order (or, for a card charge without an order, the subscription) says "Factory not charged this
    time — already paid through D". The lines are in step again, and the renewal after that bills
    everything together. An invoice records what it left out (`_wplm_renewal_skipped`), and paying it
    extends exactly that, however late. The plan's own item, adjustments and lines no item names are
    always charged; nothing is skipped when it would leave nothing to charge; the subscription's items
    and recurring total never change. `EntitlementService::extend_subscription_lines()` takes the lines
    to leave as a new optional `$skip` argument. The `wplm_create_renewal_order` filter now gets the
    amount to bill as a third argument (`apply_filters( 'wplm_create_renewal_order', 0, $sub, $amount )`):
    a gateway module that builds the order a card charge is recorded on should bill it at that amount
    (WPLM notes the order when its total differs from what was charged); an invoice a module builds
    leaves the paid-ahead add-ons out only when it is billed at that amount.
  - When the renewal that skipped an add-on is itself refunded, the add-on is left as it is (that
    renewal did not pay for it); the note says "Kept: Factory (paid through D) — not charged by this
    renewal, so not taken back".
  - **Nothing moved, not stamped** — the order note asks for a check by hand — when applying the
    renewal was cut off part-way.
  - The subscription is read again before it is written, and its last payment and failed attempts come
    back only when no later renewal was paid, counting one paid while the rollback ran. A plan switch
    since is not a payment (it pays no period and moves no date), so it does not stop them.
    Then its next payment comes back exactly; otherwise it follows the dates as a payment sets it (the
    start of the day after the latest of the renewal's own lines, or a classic licence's expiry). When it
    was the latest renewal and a classic licence now ends before
    its grace is over, the licence is marked expired at once, as validation would. An add-ons-only
    subscription moves only its own lines; the licence's status is never changed for it.
  - The renewal and invoice rows become `refunded`, and the order note says "renewal refunded:
    subscription #N now paid through X (was Y); next payment Z". Setting the order to Completed again
    applies the payment again (a fresh snapshot), and a later full refund takes it back again.
  - **Hooks:** `wplm_entitlement_saved( $line, 'rolled_back' )` per line, `wplm_license_term_extended(
    $id, $earlier, $later )` with the earlier expiry, and the new `do_action(
    'wplm_renewal_rolled_back', int $order_id, int $subscription_id, array $snapshot )`.
  - A **partial refund** of a renewal changes nothing; the order note says "the renewal period is
    unchanged; refund in full to take it back".
  - A renewal **paid before 1.3.0** has no snapshot: it is shifted back one billing period from the
    cycle it renewed (`_wplm_renewal_cycle`), only while the subscription's next payment is still what
    that renewal produced. Otherwise the order is noted and nothing changes.
  - **On hold after a refund.** Refunding the latest renewal puts an `active` or `trial` subscription
    on hold (`SubscriptionService::update_status()`: the `subscription.paused` webhook; an add-ons-only
    subscription never touches its licence). The cron neither charges a saved card nor invoices an
    on-hold subscription, so nothing is billed again until the owner clicks Resume; otherwise the lines
    lapse after grace as usual. Pending, pending-cancel, on-hold, cancelled and expired subscriptions are
    left as they are, and refunding a renewal that is not the latest changes no status. The order and
    subscription notes say "Renewal refunded — subscription put on hold; resume it to keep billing."
    Completing the refunded order again makes the subscription active again.

### Changed
- **Subscription admin buttons go through `SubscriptionService`.** Pause, Resume and Cancel on the
  subscription screen, the row Cancel and bulk Cancel used to write the status straight to the table,
  skipping the webhooks, the cancellation email, the status hooks and the licence sync. They now call
  `SubscriptionService::pause()` / `resume()` / `cancel()`, like the REST API and My Account. A button
  the status no longer allows changes nothing and says so; a subscription already cancelled or expired
  is not cancelled again (no second email or webhook). Bulk Cancel now checks the list's nonce
  (`bulk-subscriptions`), so a crafted link cannot cancel subscriptions, and its notice counts only
  the subscriptions it cancelled and names how many it could not.
- `AddonService::apply()` now writes through one private line writer, shared with the new
  `AddonService::apply_extras()` and `AddonService::apply_extras_to_licence()`. If it fails part-way,
  it removes what it wrote through the service, which also detaches any subscription items.
- **Plan switch with add-ons** (`SwitchManager::switch_plan()`). Add-on items (stored add-ons and
  extras) are carried forward:
  - **`$new_plan['recurring_total']` now means the new plan's OWN price, without the add-ons, on a
    subscription that has add-on items.** On a subscription without them it is still the whole
    recurring charge. The price is set on the plan's item, and adjustments are dropped.
  - An add-on the new plan already grants is not billed twice. Pass `package_id` (the licence type
    switched to) or `modules` in `$new_plan` (the REST switch endpoint accepts both in its body). An add-on item whose lines are all modules the new plan
    grants leaves the subscription. Its lines stay on the licence as plan lines (`source` plan, no
    order) and renew with the plan, so a later refund of the original order no longer removes them.
  - The recurring total is re-derived from the items.
  - The proration charge is the new plan plus the add-ons.
  - Switching to another period or interval while add-on items exist is refused
    (`wplm_switch_addons_billing`), because the add-ons are priced per period.
  - Without add-on items, a switch is unchanged.
- **Refund note.** For a licence issued with extras, a full refund still suspends (or revokes) the
  licence and removes its extras lines. The note now says so, instead of "the licence itself is
  unchanged". An order that did both (a new licence with extras, and extras for a licence the customer
  already had) gets one note for each. `revert()` removes only add-on lines.
- The completed-order email no longer says a brand-new licence's extras were "added to your licence".
- The classic checkout handler also skips lines with `_wplm_extras`.
- `AddonService::eligible_targets()` entries carry `extras` (the offers for that licence).
  `AddonService::blocked_targets()` accepts the eligible targets the caller already has, and the
  product page computes both once per request.

### Fixed (pre-release review)
- **A retried fulfilment never writes or bills add-ons twice.** An order line is stamped
  (`_wplm_entitlement_ids`) right after its add-ons are written, before the add-ons subscription is
  started or any hook runs; a listener that fails on that status change is logged and no longer fails
  the line. Add-on lines an interrupted attempt wrote but never stamped (a fatal or a timeout) are
  **adopted** by the retry, never taken back: when they are exactly what the line adds they are
  recorded on it, any subscription item the attempt did not get to is attached, a pending add-ons
  subscription starts, and nothing is checked or written again — so a retry made while the add-ons
  renewal is overdue or paused can no longer remove add-ons the customer has and pays for. Leftovers
  that are another line's of the order (still to be recorded, same licence) — exactly what it adds, or
  the first of its lines and not the first of this line's — are left to that line, which deals with
  them in its turn. Lines from an attempt cut off part-way through writing a line are left as they are
  and that line is refused with a note naming them, for the owner (refund the line or mark its add-ons
  settled; nothing is removed); its sibling lines are written as usual, and none is written twice. Every path: new licence with extras,
  extras for an existing licence, stored add-ons (`AddonService::adopt_unstamped()`).
- **An add-ons subscription's first period starts when its add-ons are written**, not when it was
  opened: a pending one that bills nothing yet gets next payment = now + 1 cycle before its lines are
  dated (`AddonService::open_addons_period()`), so a late retry, or another order joining it, is never
  granted a period already over and billed again at once.
- **A cancelled, expired or ending add-ons subscription is never reused** on a retry: a new one is
  opened (`AddonService::reusable_addons_subscription()`). A write rolled back part-way no longer
  cancels the add-ons subscription it was about to bill.
- **A refund cancels an add-ons subscription the order opened but never billed** (pending, no items,
  no lines), whatever kind of line opened it. One holding another order's lines (written on it, that
  order's request cut off before their item was attached) stays open, and that order's retry starts
  it; refunding that order too then cancels it once nothing is on it (it is cancelled whichever order
  is refunded last), so a never-billed add-ons subscription no longer fixes the licence's cycle for
  good. The same holds when the shop refunds in full only the line that opened it, not yet added (a
  partial refund: the order stays completed), and when the shop sets the order to Cancelled or trashes
  it (`woocommerce_order_status_cancelled`, `woocommerce_trash_order`, and `wp_trash_post` for the
  orders list on posts storage): a cancelled order takes nothing
  back from the licence, it only ends that never-billed subscription
  (`AddonService::end_abandoned_addons_subscriptions()`). Cancelled, never deleted. A retry never records add-on lines on an add-ons subscription that has ended (cancelled or
  expired): they would never renew, so the line is refused with a note for the owner and nothing is
  changed. Another order sold against it while it was pending is no longer
  stranded: its add-ons join the licence's current add-ons subscription, or open a new one, with an
  order note — it had no dates to align with, so it was priced a full cycle either way. Add-ons sold
  against an add-ons subscription that billed and then ended are still refused.
- **Monthly / yearly add-ons for a lifetime licence are refused before payment** when its add-ons
  subscription could not take them: on hold (paused: "resume it"; unpaid: "pay the renewal first"), its
  paid period over, or set to cancel at period end (it would never renew them). The product page no
  longer offers them, add to cart and checkout refuse them, and fulfilment applies the same check
  (`AddonService::addons_join_problem()`). Lifetime-priced add-ons are still sold.
- An add-ons subscription set to cancel whose last period is over is no longer the licence's open
  add-ons subscription: its modules can be bought again and a new purchase chooses its own cycle.
- **One cycle per licence in a cart.** Two cart lines adding monthly and yearly add-ons to the same
  licence are refused at add to cart and at checkout: the second could be charged but never added.
- **One cycle per licence across orders, too.** A lifetime licence with no add-ons subscription yet
  takes the cycle of an order of its owner whose monthly / yearly add-ons are still to be written
  (pending payment, failed — still payable from My account — on hold — a bank transfer awaiting the
  shop — processing, or completed and awaiting a retry; a paid one before one not paid yet;
  `AddonService::unfulfilled_addons_cycle()`). A line the shop refunded in full (its whole quantity or
  its whole total, as WPLM's note for a refused line asks) no longer holds it, though its order stays
  completed — and it is never added: completing the order again adds its other lines only, opens no
  add-ons subscription for it, and notes that it was refunded in full. The same goes for a stored
  add-on and for the add-ons of a new licence's line, and such a line never claims add-on lines an
  interrupted attempt left on the licence. The product page offers that cycle
  (`cycle_by_license`, `AddonService::offered_cycle()`), and add to cart and checkout refuse the other
  one, naming the order: "choose the same, or cancel that order first" (for a completed order still
  awaiting its add-ons: "choose the same, or contact us"). The fallback form's note under a fixed cycle
  now says so too. The order being paid for now does not count: `order_awaiting_payment` while it is
  still the cart's own (unpaid and placed for this very cart, so WooCommerce pays it rather than placing
  a new order), or the order-pay page's. One left in the session for another cart counts. Before, both orders were accepted and
  the second was paid for and could never be added.
- **An order paid later is checked again before payment.** My account → Pay, the order-pay page
  (`woocommerce_before_pay_action`) and the block checkout's order-pay
  (`woocommerce_checkout_validate_order_before_payment`) refuse payment of an order whose add-ons for
  an existing licence could no longer be added. Every such line, whatever its billing, is checked as
  fulfilment checks it: the licence still takes add-ons priced like these, it has not since got a
  module they add (another order of the customer's, completed first — before, the stale order was
  charged in full and then refused at fulfilment), no paid order of the customer's not completed yet
  adds one, and the add-on checks pass (the licence's status, its plan not overdue). A licence type's
  line is issued as a new licence whatever licence id an older order left on it, so it is never
  checked as an add-on. A stored add-on is checked at its quantity. Monthly / yearly add-ons for a
  lifetime licence are also refused when they could no longer be added: the licence's add-ons subscription
  now bills the other cycle, a paid order of the customer's will open it on the other cycle, the
  add-ons subscription it was sold against billed and has ended, or the add-ons subscription cannot
  take them (`AddonService::payment_problem()`). A gateway that reports a payment on its own (a late
  notification) cannot be stopped: such an order is still refused at fulfilment, with a note, for a
  refund by hand.
- **One request at a time adds to a licence.** Adding add-ons or extras to an existing licence now
  checks and writes under a per-licence lock (option `wplm_addons_lock_{licence id}`, taken over after
  5 minutes), so two orders completed at once cannot both pass the "already has" check or both open
  an add-ons subscription. The one that waits fails with a note and is retried by completing it again.
  The per-order fulfilment claim (`wplm_fulfil_lock_{order id}`) uses the same `WPLM\Support\Lock`.
- **Security: a licence id is only recorded on an add-on line, for its owner.** A licence id posted
  with any other product (`wplm_target_license_id`) was stored on the order line as
  `_wplm_addon_license_id` with an "Added to: licence ending ABCD" label, for anyone's licence. It is
  now ignored unless the line is an add-on plan's, and the order line records it only when the licence
  belongs to the buyer. Orders placed before this release may still carry such ids: readers of
  `_wplm_addon_license_id` must check the line was applied (`_wplm_entitlement_ids`) and the licence is
  the order customer's.
- **The add-ons renewal invoice lists the add-ons** ("FBR — Add-ons for licence ending ABCD", one fee
  line per add-on at what it bills, taxed as the product it was bought on), not the lifetime product
  the licence was bought as.
- **A draft (or pending, or private) plan product is not for sale.** WPLM made every product with a
  plan purchasable, whatever its status, so a product created as a draft for review could be bought
  through `?add-to-cart=`. WooCommerce's own rule now holds: published, or a user who can edit it.
- **The database upgrade runs on the first request of any kind** (`init`), not only admin, REST and
  cron; opening an add-ons subscription runs it first if it has still not run. A storefront order
  completed right after the update no longer fails to open its add-ons subscription.
- **An add-ons-only subscription cannot be switched** (`wplm_switch_addons_only`, from PHP, REST or
  `wplm_switch_subscription()`): a switch added a plan charge to it, or turned its add-ons into plan
  lines it no longer billed but still renewed.
- **WPLM's own extras form** (shown when no plugin hooks `wplm_package_extras_form`): its scripts work
  on their own form only, so with two products on one page, picking a licence type on one no longer
  hides and disables the other's ticked add-ons. Only the shown licence's Monthly / Yearly choice is
  checked when the page opens (they share one radio group), and a licence's default is checked when it
  is shown. The add-ons product with nothing chosen says "Choose an add-on…", not "choose a license
  type".

- **Refusal notes no longer tell the shop to retry what a retry cannot cure.** When the licence already
  has a module the line adds, the subscription the add-ons were sold against no longer bills them, they
  were priced on another cycle than the licence's add-ons are now billed, or an earlier attempt left
  lines on the licence for the owner, fulfilment throws `WPLM\Services\AddonRefusal` and the order note
  ends "A retry cannot add them: refund this line, or use Mark add-ons settled." (for a new licence's
  extras, where refunding only the add-ons' part never closes the line: "use Mark add-ons settled, and
  refund the add-ons' part of this line if it is owed"), never "set the order to Completed again". Refusals a
  retry can cure (another order adding to the licence right now, a failed write, a paused or overdue
  add-ons subscription) still say to complete the order again.

### Deploy
- **Database 1.3.0:** `wplm_subscriptions` gains `addons_license_id` (indexed). It is added
  automatically on the first request after the update, and existing rows are unchanged. Until then,
  subscriptions are still created and the add-ons lookups return nothing instead of querying the
  missing column.
- Deploy this before Super Ledger Licensing 1.4.0, which requires WPLM 1.3.0. Plans built at purchase
  (1.2.7) and their orders keep working.

## [1.2.7] — 2026-10-14

### Added
- **Plans built at purchase (`dynamic`).** A plan can now let the customer build their package on the
  product page instead of choosing one of the plan's licence types. WP License Manager stays
  product-agnostic: a plugin for the licence profile supplies the form, the prices and the package
  through the hooks below. Without such a plugin the product cannot be bought (the cart refuses it).
  - **Plan editor:** "What the plan sells" is now a choice of three: a licence, add-ons to an existing
    licence, or **"The customer builds the package at purchase"**. A built-at-purchase plan needs a
    licence profile and has no licence types: the rows are hidden, and the save ignores them and leaves
    any stored ones untouched. The editor warns when nothing is hooked into `wplm_dynamic_package`.
    The old `plan_addon` checkbox value is still accepted.
  - **Plans list:** such a plan shows "(built at purchase)" and "Built at purchase" in place of its
    licence types. The product **Licensing** tab lists it as "Name (built at purchase)".
  - No database change: `wplm_plans.kind` stores `dynamic`.
- **Hooks for a plugin that builds packages:**
  - `do_action( 'wplm_dynamic_package_form', Plan $plan, WC_Product $product )` prints the form on the
    product page. Its fields post as `wplm_dynamic[...]`.
  - `apply_filters( 'wplm_dynamic_package', null, array $spec, Plan $plan, WC_Product $product )` returns
    the `Package` for that choice, or a `WP_Error` whose message the customer sees.
  - `apply_filters( 'wplm_dynamic_price_html', $html, Plan $plan, WC_Product $product )` is the price shown
    for the product (for example "From …").
  - `apply_filters( 'wplm_dynamic_package_snapshot', array $snapshot, Package $package, array $spec )`
    adds keys to the order-line snapshot (for example a price-list version). It cannot change the
    package's own fields.
- **What WPLM holds a built package to, whatever the filter returns** (`PlanCheckout::dynamic_package()`):
  - It must be a `Package` of the plan.
  - **Billing:** recurring every 1 month or every 1 year, or lifetime. One-time packages are refused.
  - **Price:** a finite price of 0 or more, rounded to the shop's decimals.
  - **Entitlements:** a template valid for the plan's profile, with at least one line.
  - **Forced:** id 0, no sign-up fee, trial, length or "valid for" days, status active.
  - **Computers per key:** the filter's value if it is 1 or more, otherwise 1.

  Anything else is refused with "This plan cannot be bought right now. Please contact us." The reason
  is logged.
- **The browser's price is never used.** The cart line stores only the customer's choice
  (`wplm_dynamic_spec`, sanitised). The package is rebuilt from it on add to cart, on every cart total
  (the line price), in the cart display, in `woocommerce_check_cart_items` (a choice that can no longer
  be built stops the checkout, with the reason) and when the order line is saved. Such a product is
  sold one per line (quantity 1, no quantity box).
- **The order line keeps the sale:** `_wplm_plan_id`, `_wplm_dynamic_spec` (the choice, JSON) and
  `_wplm_dynamic_package` (a JSON snapshot of the package), plus the visible "License Type" (the
  package name). It never stores `_wplm_package_id`.
- **Fulfilment issues from the snapshot** on Completed, so a price change after the order never alters
  the sale:
  - **Monthly or yearly:** one licence and a subscription that renews at the snapshot price. Its item
    meta carries `dynamic_spec`.
  - **Lifetime:** undated lines and no subscription.
  - Completing again issues nothing more (`_wplm_license_ids`).
  - Renewals, refunds, add-ons and My Account treat it like any other licence.
  - A snapshot that is unreadable or belongs to another plan issues nothing. It leaves an order note
    and stays retryable.
- The classic checkout handler skips built-at-purchase lines, as it skips package lines.

### Changed
- `Package::from_row()` also accepts entitlements as an array (a snapshot made with `to_array()`).

### Deploy
- Deploy this before any plugin that builds packages (Super Ledger Licensing 1.3.0). Nothing changes
  for existing plans.

## [1.2.6] — 2026-10-13

### Added
- **Add-ons for an existing licence.** A plan can now sell add-ons — a module, extra users/seats/phones,
  or a dated pack — that are **added to a licence the customer already has. No new key is issued.**
  - **Plan editor:** tick **"This plan sells add-ons to an existing licence"**. It needs a licence profile;
    a classic (no-profile) add-on plan is refused on save.
  - **Fields hidden on add-on types:** Generator, Computers per licence key, Grace, Sign-up fee, Trial days
    and Length. **The save resets them**, whether or not they were posted.
  - **What add-on plans offer and warn about:** a saved add-on plan offers every module code, including
    `template_excluded_codes`. It never shows the "no licence type grants Base" warning. It warns when an
    add-on type does grant the base module.
  - **Product page:** a logged-in customer picks one of their licences ("Add to licence: licence ending
    ABCD"). Only the add-on types that fit the chosen licence are shown. `?wplm_license=<id>` preselects a
    licence.
  - **Who can buy:** logged-out visitors see "Log in to add this to your licence." Customers with no
    licence that can take the add-on are told why, per licence (for example "Pay your plan's renewal
    first, then add this."). For both, the product is not purchasable. A customer with several licences
    sees the ones that cannot take it now listed, disabled, with the reason.
  - **Checks are repeated** on add to cart, in `woocommerce_check_cart_items` (an error stops the checkout),
    and at fulfilment. At fulfilment the licence must belong to the order's customer.
- **Which add-ons fit which licence.** An add-on type must match how the licence's base module is billed:
  - **Recurring licence:** recurring add-ons with the same period and interval. Monthly licences see
    monthly add-ons; yearly licences see yearly ones. The subscription must be active, in trial or on hold.
  - **Lifetime licence:** lifetime and one-time (fixed term) add-ons.
  - **Fixed-term licence** (dated, no subscription): no add-ons.
- **Other refusals:**
  - a licence of another profile;
  - a licence that is suspended, revoked, expired or terminated (active and inactive licences are
    accepted — a licence is *inactive* until its first computer);
  - no base module, or a read-only one;
  - **a recurring add-on while the plan is in trial** ("Add-ons can be bought after your trial ends.")
    **or overdue** — on hold, or paid through a day before today, i.e. in grace ("Pay your plan's
    renewal first, then add this."). An add-on aligned to an overdue plan would be paid for again at the
    very next renewal. Lifetime and one-time add-ons on a lifetime licence have no subscription and are
    unaffected;
  - an add-on whose modules the licence already has for the same term;
  - a module whose requirement is not met (`Profile::$requires`);
  - more than one of an add-on that grants only modules.
- **What fulfilment writes.** Each add-on line is written with `source = 'addon'` and the `order_id` that
  bought it. Template limit quantities are multiplied by the item quantity.
  - **Recurring:** the customer pays the full price now. The line's paid-through date is the plan's own
    paid-through date. The line joins the plan's subscription: it gets `subscription_id`, the subscription
    gets an item (`line_total` = price × quantity), and `recurring_total` is **re-derived as the sum of the
    items, never incremented**. Renewals extend the add-on with the plan
    (`EntitlementService::extend_subscription_lines()`), and the renewal invoice bills both.
  - **Lifetime:** the line has no date.
  - **One-time with days:** the line is paid through `today + days − 1`. **A second pack of the same
    module stacks**, by the renewal rule. It continues from the end of the latest dated line of that module
    that no subscription pays for (an earlier pack, or one added by hand) if that line is still inside
    grace; after grace it starts today. Limit lines do not stack.
- **How fulfilment marks the order.** The order item is marked `_wplm_entitlement_ids`, plus
  `_wplm_addon_subscription_item_id` when the add-on is recurring. It never gets `_wplm_license_ids` or
  `_wplm_subscription_id`: refunds, tunnel provisioning and the order screen read those as "a key was
  issued here". Fulfilment fires **`do_action( 'wplm_order_addons_applied', int $order_id, array $applied )`**
  (one `array{license, lines, item_id}` per add-on line), and **never `wplm_order_licenses_issued`**. A
  failure leaves an order note and the order retryable, as with a licence.
- **Subscriptions edited by hand stay correct.** Some subscriptions have no items, or an amount someone
  edited by hand. Before an add-on joins or leaves one, WPLM adds an item marked "adjustment" that covers
  the difference, so the edited amount is kept.
- **The completed-order email.** An add-on order says what was added: **"Added to your licence ending
  ABCD: FBR (paid through …)."** The lines are read by order id, because the order object WooCommerce
  hands the email predates fulfilment. An order with no new licence attaches no setup sheet. An order that
  issues a new licence and also adds to an existing one says both.
- **A full refund takes back exactly what the add-on order added:** its lines and its subscription item,
  and then the total is re-derived. **The licence is never suspended or revoked** for an add-on refund,
  and the plan's subscription is not cancelled. Running the refund twice removes nothing more.
- **Removing an add-on line in admin also removes its billing.** This works on any path, through
  `wplm_entitlement_deleted`. Once the last line an add-on purchase wrote is gone, its subscription item
  is removed and the total is re-derived. The licence screen shows each line's source, order and
  subscription.
- **My Account → Licenses** shows an **"Add modules or users"** button on each active or inactive
  entitlement licence when a published product sells add-ons for its profile. The button links to that
  product with `?wplm_license=<id>`.
- **`Profile::$requires`** (`array<string, string[]>`, default `array()`): module code ⇒ modules of which
  the licence (or the same add-on) must have at least one that is not read-only.
- **Filter `apply_filters( 'wplm_addon_eligibility', true|WP_Error $result, License $license, Package
  $package, Profile $profile, array $summary, ?Subscription $subscription )`.**
  - WPLM's own verdict is passed in, refusals included, so a product can reword them.
  - Return a `WP_Error` to refuse; its message is shown to the customer.
  - Returning `true` cannot lift WPLM's refusal.
  - Profile, licence-status and ownership refusals are decided before the filter runs.
- `EntitlementService::add_lines()` (all lines validated before any is written).
- `EntitlementRepository::get_by_order()`.
- `SubscriptionRepository::get_items()`, `add_item()`, `update_item()` and `delete_item()`.
- `Plan::$kind` / `Plan::is_addon()`, and `Entitlement::$order_id`.

### Known limits
- **Seats and phones add-ons add to the profile's limits only.** They do not raise "Computers per licence
  key" (`max_activations`), and they do not fire `wplm_order_licenses_issued`, so nothing listening to it
  (such as remote-access provisioning) runs.
- **An overwritten subscription amount drops add-on billing.** A plan switch (`SwitchManager`) or an admin
  or REST edit that sets `recurring_total` replaces the total the items add up to. An add-on that had
  joined the subscription keeps renewing with the plan, but is no longer in the amount charged, until an
  add-on joins or leaves (which itemises the difference again) or the amount is corrected by hand.
- **Re-completing a refunded add-on order does not add the add-on back.** The refund cleared the item's
  `_wplm_entitlement_ids`, but the order stays marked fulfilled. Add the lines on the licence screen, or
  place a new order.

### Changed
- **Database 1.2.2.** `wplm_plans.kind` (`standalone` | `addon`, default `standalone`) and
  `wplm_entitlements.order_id` (indexed) are added by dbDelta on the next admin, REST or cron request.
  Existing plans read as `standalone`; existing lines have no order.

## [1.2.5] — 2026-10-13

### Changed
- **The plan editor shows only the fields that apply to each licence type.** Recurring shows Every, Period,
  Sign-up fee, Trial days and Length (cycles); Lifetime shows none of them; One-time, now labelled
  **"One-time (fixed term)"**, shows "Valid for (days)" instead. Hidden fields are also disabled, so they are
  not posted. The script runs on load, when a row's type changes, and after "+ Add license type".
- **The save resets the fields a type cannot use, whether or not they were posted.** A lifetime or one-time
  package is stored with interval 1, period `month`, sign-up fee 0, trial 0 and length 0. Any type other than
  one-time is stored with no "Valid for (days)". A limit of 0 is stored blank.
- **Lifetime and one-time packages no longer charge a sign-up fee.** Before 1.2.5, checkout added a stored
  sign-up fee to every type, but the storefront showed it only for recurring types. So a lifetime or one-time
  package that had a fee charged price + fee without showing it. From 1.2.5 that package charges its price
  only, even if the fee was stored before the upgrade. **If you meant that fee, add it to the price.**
- **"Valid for (days)" is shown on plans that sell a licence profile too** (it used to be classic-only).
  Grace stays classic-only.
- **A profiled one-time package WITH days now expires.** Its licence's lines are paid through
  `today + days − 1` (the same `paid_through_for()` convention as a recurring period). Before 1.2.5 the
  editor hid the field on such plans, so in practice they granted for life. Once the date passes, those lines
  lapse like any dated line, and the read-only email is sent.
- **A one-time package with no days still grants for life**, exactly as before, so existing rows keep selling
  what they sold. Saving one shows a warning: "One-time needs 'Valid for (days)'; blank grants for life —
  choose Lifetime instead."
- **"Max seats" is now "Computers per licence key".** It is the number of computers that may activate one
  key, which is not the same as a product's own limits (users, phones…) set in the template box below it.
- **A package with a blank computer limit now issues the default (Settings → Default Max Activations, at
  least 1).** Before 1.2.5, licences issued from such a package allowed unlimited computers. The default now
  applies when the licence is issued, so packages already saved blank are covered without being re-saved.
  **Existing licences are unchanged — check the Licences list for blank limits.**

### Added
- **`Profile::$template_excluded_codes`** (`string[]`, default `array()`): module codes kept off the
  licence-type (package) checkboxes of the plan editor. They are still valid codes. A licence's own screen
  (EntitlementPanel) still offers them, `Profile::allows()` and template validation still accept them, and a
  package whose stored template already grants one still shows it, so a re-save does not drop it.
- **`Profile::template_module_codes(): string[]`**, which returns the module codes the editor offers:
  `module_codes` minus `template_excluded_codes`, then passed through the filter
  **`apply_filters( 'wplm_profile_template_module_codes', string[] $codes, Profile $profile )`**. Only codes
  in the profile's module list survive the filter, so it can hide codes but not add them.
- **Filter `apply_filters( 'wplm_lapse_notice_module_phrase', string $phrase, string $module_code, string
  $date, Profile $profile, License $license )`**, applied to each module a read-only notice names:
  - `$phrase` is `''` (WPLM's own wording). Return a non-empty plain-text sentence to use it instead.
  - `$date` is the first read-only day, formatted in the site's date format.
  - A module with its own sentence is left out of the "will become read-only" wording and out of the
    base-module (whole product) check. Its sentence is printed as its own paragraph (escaped).
  - When every module in a notice has its own sentence, the email omits the read-only paragraphs, and its
    subject is the first sentence.
  - Default output is unchanged.

## [1.2.4] — 2026-09-13

### Changed
- **The licence key now travels as a PDF attached to the completed-order email, not as text in the body.**
  A key in an email body is the thing mail filters inspect and forwarded threads leak, and the one message
  that carried setup details inline was the one message that never arrived. The body now says only that the
  attachment is there; the sheet holds the key and whatever else an add-on contributes.
- New filter `wplm_setup_sheet_sections` (label => value) replaces `wplm_email_order_licence_lines`, which
  printed into the body.

### Added
- `WPLM\Support\SetupPdf`, a dependency-free one-page PDF writer using only the fonts every reader has
  built in — the plugin ships without a `vendor/` directory, and a text sheet needs nothing more. The file is
  written to the system temp directory, never below `uploads/` where a web server could serve a key, and is
  deleted when the request that mailed it ends.

## [1.2.3] — 2026-09-13

### Changed
- **The licence keys are now printed in WooCommerce's completed-order email**, under the order table, instead
  of arriving as a separate plain-text message. That separate email is no longer sent. Customers open the
  order email; a bare text message beside it was easy to miss, easy to lose and easy to mistake for spam.
  Admin copies and the processing email never carry keys.
- **Issuance moved to priority 5 on `woocommerce_order_status_completed`.** WooCommerce sends its
  completed-order email on the same hook at priority 10, so the licences have to exist before it renders.
- New filter `wplm_email_order_licence_lines` lets an add-on print extra lines in that block — used by the
  Super Ledger add-on for the office address.

### Removed
- `CheckoutHandler::deliver_license_email()` and `::send_license_email()`, which existed only to send the
  separate message. The admin's Resend action on an order is unchanged and still sends a plain message.

## [1.2.2] — 2026-09-13

### Changed
- **Licences are issued when an order is Completed, and no longer when it reaches Processing.** Both the
  standard and the plan/package path used to fulfil on either status, so a customer paying through a gateway
  that lands orders in Processing received their key before the shop had confirmed the order. The shop now
  decides when a key goes out, by marking the order Completed. **A store that leaves paid orders in Processing
  and never completes them will stop delivering keys** — complete those orders and the keys are issued and
  emailed as usual.

### Fixed
- **A standard order that could not issue every key was still marked delivered**, so re-completing it never
  retried and the customer was left without a key. Issuance now records the failure as an order note, leaves
  the order retryable (as the plan path already did), and skips line items that already have their keys so a
  retry never issues a second one.

## [1.2.1] — 2026-09-12

### Fixed
- **The zombie cull deactivated machines that were never floating.** `MachineRepository::create()` bound a null
  `lease_expires_at` as `''`, which MySQL outside strict mode stores as `0000-00-00 00:00:00`. Every machine
  therefore looked leased, and every licence with a heartbeat — floating or not — lost its machine 20 minutes
  after the last one. Found on the live Super Ledger licence server: an office that checks in every 6 hours was
  refused its next check-in with `machine_inactive`.
  - `create()` now writes SQL `NULL` for every null value.
  - The database upgrade to 1.2.1 clears the zero-date leases already stored.
  - `Machine` reads a zero date as null, and the cull ignores one.
- **An entitlement licence is never floating, and never culled.** It checks in with its own deadline
  (`checkInBy`). Creating or updating a profile licence forces `is_floating` off, activation gives its machine
  no lease even if an older row says floating, the cull skips profile licences, and the admin form hides the
  Floating checkbox for them.

## [1.2.0] — Unreleased

Entitlement licences: per-module and per-limit lines with their own paid-through dates, and a signed, machine-bound v2 token. Classic licences, their v1 tokens and every other product are unchanged.

### Added
- **Licence profiles.** A plan can sell a licence profile. A licence bought from such a plan is an *entitlement licence*.
  - WPLM builds no profile in. A product's add-on plugin registers its own (`Licensing\Profile`: code, label, module codes, limit codes) through the `wplm_license_profiles` filter.
  - A profile code is lower-case letters, digits and hyphens (at most 32); a malformed registration is ignored.
  - A licence whose profile nobody registers gets no v2 token, so the add-on must stay active on the licence server.
- **Entitlement lines** (`wplm_entitlements`).
  - A `module` line grants one of the profile's modules; a `limit` line adds to one of its limits (for example `users`).
  - `paid_through` is the inclusive last paid day in the site's time zone; `NULL` means lifetime.
  - Codes are a closed list per profile, and an unknown code is refused on save.
  - Actions: `wplm_entitlement_saved`, `wplm_entitlement_deleted`.
- **Package entitlement templates.** Buying a package writes its template's lines: paid through the day before the next payment, or lifetime.
- **v2 token** (`Licensing\TokenV2Service`):
  - fields `{v, pid, lid, mid, fp, iat, srv, checkInBy, graceDays, status, modules, limits}`, signed with the existing key and format;
  - per-profile settings for the check-in window and grace (default 7 days each);
  - `status` is `suspended` only when the owner suspended the licence; revoked and terminated licences get no token.
- **Renewals extend entitlement lines.** A card charge or a renewal order marked Completed moves the paying subscription's dated lines (`EntitlementService::extend_subscription_lines()`).
  - It uses the same rule as classic licences: inside the profile's grace, the period continues from the old end; after grace, a full period starts today.
  - Month and year steps clamp to month end.
  - Lifetime lines and other subscriptions' lines never move.
  - `next_payment` becomes the start of the day after the new paid-through date, in the site's time zone.
  - The order note tells the owner the new date.
- **Check-in for entitlement licences** (`Licensing\CheckInService`), on the existing public routes:
  - `POST /activate` and `POST /heartbeat` also return `token_v2` (a fresh signed v2 token) and `server_time` (unix seconds).
  - They accept `usage: {users, seats, phones}` and `app_version`, and store them on the machine (`usage_json`), with the signed `fp` (`token_fp`).
  - A malformed fingerprint (anything but lowercase 64-hex) is refused before any machine is created.
  - A suspended licence still checks in, and its token says `suspended`. A revoked or terminated licence gets 403 and no token.
  - **Rate limit:** 30 check-ins per machine per rolling hour (`wplm_check_in_rate_limit`). Beyond that: HTTP 429 `wplm_rate_limited` with `retry_after`.
  - **Moves:** a self-service `POST /deactivate` of an active machine is a move, limited to 2 per rolling 30 days (`wplm_move_limit`). Beyond that: HTTP 429 `wplm_move_limit_reached` with `moves_reset_at`. The response carries `moves_left`.
  - `CheckInService::reset_moves()` lets the owner allow moves again. Re-deactivating an inactive machine is not a move.
  - Classic licences keep their responses, and have no move limit.
- Index `activation_log (machine_id, event, created_at)` for the rate limit.
- **Offline renewal codes** (`Licensing\OfflineCodeService`, `wp wplm offline-code <machine-id> --days=30`).
  - A code is an ordinary v2 token for that machine, with the check-in deadline the owner picks (1–365 days).
  - It is logged as `offline_code`, with who issued it and for how many days.
  - It is refused for a machine that has not checked in since the upgrade, because its signed `fp` is not yet known.
- **Fleet extension notice** (`Licensing\FleetNotice`): `{"v":1,"pid":"<profile code>","kind":"extend-check-in","until","iat"}`, signed from a keypair **file**.
  - `wp wplm fleet-notice --pid=<profile code> --until=YYYY-MM-DD --keypair-file=…` signs it. `--pid` is required: a notice for the wrong product is rejected by every client.
  - `bin/fleet-notice.php` does the same without WordPress: plain PHP with sodium.
  - It refuses more than 30 days. A bare date means the end of that day in Asia/Karachi (`--timezone`).
- **"Will become read-only" email** (`Licensing\LapseNoticeService`, cron `wplm_lapse_notices`, hourly; template `templates/emails/read-only-soon.php`).
  - Sent on a module's paid-through day, naming the last working day (`paid_through + grace`) and the first read-only day. A lapsing base module (`Profile::$base_module`) is worded as the whole product; other modules are named.
  - Sent once per module and date: each notice is logged as `lapse_notice`. A renewal that moves the date starts a new cycle.
  - A missed run catches up while the module is still in grace, never after read-only has started. A failed send is retried on the next run.
  - It goes to the purchase order's billing email, else the licence owner's account email (filter `wplm_lapse_notice_recipient`). A licence with neither is logged as `no_recipient`.
  - Suspended, revoked and terminated licences are not emailed. Action: `wplm_lapse_notice_sent`.
- Profiles carry human names for their codes (`Profile::code_label()`) and may name a **base module** (`Profile::$base_module`): the module without which the whole product is read-only. A profile without one treats every module alone.
- **"Licences are not being renewed" notice** (`Admin\UnregisteredProfileNotice`): every admin screen names any licence type that licences or plans use but no active plugin registers, since their computers get no new tokens and go read-only when the check-in window runs out.
- **Settings → "<Profile> licences"**: the check-in window and grace for each licence profile (blank = default 7; 1–60 and 0–60 days). A change reaches each computer at its next check-in.
- **Settings → Subscriptions → Default grace (days)**, the 1.1.0 `wplm_default_grace_days` setting, which had no field.
- **The entitlement licence screen** (Licences → Edit, for a licence with a profile):
  - **What this licence grants today:** each module's paid-through date and state (active, due soon, grace, read-only, lifetime), each limit against the usage last reported, and a warning when the profile's base module has no line.
  - **Entitlement lines:** add, change the date or quantity, extend by months (the renewal rule), remove. A line of another licence cannot be reached through a tampered id.
  - **Computers:** last check-in, app version, usage, and **Offline renewal code** with a days field (default 30). The code is shown once, with a copy button, and as a QR when a QR renderer is installed. Also the moves left, and **Reset moves**.
  - **Status:** suspend and revoke need a note; reinstate takes an optional one. Each change is logged as `status_note` with the note and the admin.
  - **Licence log:** status notes, offline codes, read-only notices, moves and activations.
  - Logic in `Admin\LicenceAdminActions`; every panel form posts to `admin-post.php?action=wplm_licence_action`.
- **The plan editor sells modules and limits.** A plan chooses its licence type (classic, or a registered profile).
  - Each licence type (package) of a profile plan gets a checkbox per module and a quantity per limit of the profile: the template a purchase writes onto the licence.
  - Every template is checked before the plan or its packages change, so a bad one leaves the plan as it was.
  - Saving warns when no licence type grants the profile's base module: right for an add-on plan, wrong for a main one.
  - Grace and Valid-for fields are hidden for a profile plan: its dates come from the lines and the profile's grace.
  - Logic in `Admin\PlanAdminActions`; save results and warnings are shown through `Admin\Flash`.
- **My Account → My Licenses → View Devices** now opens (the link went nowhere):
  - the licence's active computers;
  - for an entitlement licence, each module's paid-through date and state, and the moves left;
  - a **Move to another computer** button per computer. This is a self-service move that counts against the limit like one made from the app. A third move within 30 days is refused, naming the day it frees up.
  - A customer sees and moves only their own licences. The list shows an entitlement licence's modules instead of "Expires: Never". (`Integrations\WooCommerce\MyAccountLicences`.)
- The Add Licence form chooses the licence type (classic, or a registered profile). An entitlement licence opens on its lines after it is created. Its screen has no expiry, grace or valid-for fields.
- Bulk Suspend and Revoke leave entitlement licences unchanged and say so: those are locked from their own screen, with a note. Their list rows link there instead of offering Revoke or Delete.
- `EntitlementService::extend_line()`, `renewed_paid_through()` (the renewal rule, now shared with renewals) and `module_state()`.
- A warning on the Settings page when licence tokens are signed with a keypair from the database on a `production` site. Define `WPLM_SIGNING_KEYPAIR` in `wp-config.php` instead.
- `TokenV2Service::compose()` and `wire()` are public and static, so a product's add-on can build contract fixtures with the same composition code as real tokens.
- `Crypto\CompactToken`: the token format in one place, usable without WordPress. `Signer` delegates to it, and its output is byte-identical to before.

### Changed
- **An entitlement licence never stores `expires_at`.** Its lines carry the dates, so no path can make classic validation mark it expired or refuse its activation.
  - Covered paths: checkout, renewal payment, subscription cancellation, first activation with `valid_for_days`, admin, REST.
  - Enforced once, in `LicenseRepository`. Turning a licence into an entitlement licence clears its expiry.
- `LicenseService::extend_term()` returns `null` for an entitlement licence.
- `ActivationLogRepository::count_events_since()` compared a UTC cutoff with site-time `created_at` values; it now compares in site time.

### Fixed
- **Saving the Settings page failed with a fatal error.** `options.php` passes `null` for the group option the form never posts, and `validate_settings()` accepted only an array.
- **The dunning retry schedule entered in Settings was ignored.** The page saves a comma list ("2,4,9") but dunning read only a JSON array, so it always used 1, 3, 5. Both forms are read now. The field also showed "3,7,14" as the default, which was never the default.
- **My Account → My Licenses was always empty.** Listing licences without an explicit sort built `ORDER BY  DESC`, so the query failed and customers were told they had no licences.
- **Add New Licence always failed.** The form had no key field and ignored the chosen generator, so creation threw "key_string is required". A blank key is now generated with the chosen generator, else the default one. Errors come back to the form as a notice instead of a fatal.

### Requirements
- DB version 1.2.0 (adds `wplm_entitlements`, `licenses.profile`, `plans.profile`, `packages.entitlements`, `machines.token_fp`, `machines.usage_json`).

---

## [1.1.0] — Unreleased

This release fixes billing and licensing correctness. The problems were found by running the real purchase → activate → renew paths on a live install ([docs/audit/2026-09-11-subscription-walk.md](docs/audit/2026-09-11-subscription-walk.md)). Every fix below has an integration test (`tests/`) that failed before it.

### Changed — how access ends when a customer does not pay
- **Billing never locks a licence by changing its status.**
  - Access ends because the paid term runs out: a licence stays valid until `expires_at` + `grace_days`, then validates as `expired`.
  - Suspending, revoking and terminating are owner actions only.
- **A recurring plan licence now expires at the end of the paid period** (the trial end or the first `next_payment`), instead of never. Each renewal extends it (F1).
- **Grace:** a new `wplm_default_grace_days` setting (default **7**) and a per-package **Grace (days)** field. New licences carry it.
- **Dunning (F3):** the retry schedule (`wplm_dunning_schedule`, default 1, 3, 5 days = three retries) now actually runs.
  - A declined charge keeps the subscription `active`, with the retry date as `next_payment`.
  - After the last retry, the subscription goes `on-hold` and the customer is sent a renewal invoice.
  - The licence is never suspended or revoked for a failed charge.
- **Subscription → licence sync:**
  - `active`/`trial` brings a pending, inactive or expired licence to active, but never lifts a suspension or revocation.
  - `on-hold` changes nothing.
  - `cancelled`/`expired` no longer revokes. The licence runs to the end of the paid period; a legacy perpetual licence is given that end date.
- **Renewal payments use one rule** (`LicenseService::extend_term()`, `RenewalProcessor::apply_payment()`) for cron card charges and paid renewal orders alike:
  - Paid before the end or inside grace → the new period continues from the old end.
  - Paid after grace → a full period starts from the payment.
  - `next_payment` follows the licence.

### Added
- **Manual renewal invoices (F2).**
  - When a subscription without a stored card falls due, one pending renewal order per cycle is created and emailed to the customer as a WooCommerce customer invoice. Previously `wplm_subscription_manual_renewal_due` had no listener, and nothing happened.
  - Invoices are tracked in `wplm_subscription_renewals` (`type = invoice`), so this works with and without HPOS.
  - New action: `wplm_subscription_renewal_invoiced`.
- New action: `wplm_license_term_extended`.
- An admin notice when a signing, encryption or fingerprint secret is missing.
- **An integration test suite** on real WordPress + WooCommerce (`wp-phpunit`); see `tests/README.md`.

### Fixed
- An expired licence stayed `expired` after a successful payment, so a paying customer was refused (F4).
- Late cron renewals were counted from the old expiry, so the customer lost the late days (F5).
- Self-service renewal did not re-sign the offline token, so offline clients kept the old expiry (F6).
- **Dates (F7).**
  - Due checks for subscriptions, heartbeats, API-key access and "expiring soon" used MySQL `NOW()` (the database server's time zone) against UTC values.
  - Purchase and scheduler dates used site-local time as if it were UTC.
  - On a server whose MySQL is not on UTC (for example Pakistan Standard Time), renewals came due hours early and floating-licence heartbeats were judged against the wrong clock.
- A missing secret fataled every request, including wp-admin, so the Tools page that fixes it was unreachable (F9). Secrets now load on first use.
- A fresh install had no key generator. A plan purchase issued no licence, only logged the failure, and still marked the order fulfilled (F10). Now:
  - activation seeds a default generator;
  - a failed fulfilment adds an order note and stays retryable (set the order to Processing or Completed again);
  - a retry never issues a second licence for an item already issued.
- The package editor had no "Valid for (days)" field, so saving a plan erased a one-time package's validity (F12).
- A licence that ran out was marked `expired` without firing `wplm_license_status_changed`, so the `license.expired` webhook and add-ons listening for it never heard. It matters more now that expiry, not suspension, is how an unpaid licence ends. It fires once.
- Admin deactivation by machine id and zombie culling decremented the seat count instead of recomputing it. Deactivating an already inactive device is now a no-op.
- The schema upgrade ran only on `admin_init`. It now also runs on REST and cron requests, so a licence server updated without anyone opening wp-admin still migrates.

### Security
- **Public `POST /wplm/v1/deactivate` accepted a bare `machine_id`**, letting anyone deactivate any customer's device by counting upward (F11). The route now requires `license_key`, and a `machine_id` must belong to that licence.

### Requirements
- **PHP 8.0+.** It was stated as 7.4, but the code already required 8.0.
- DB version 1.1.0 (adds `packages.grace_days`).

### Upgrade notes
- **Subscriptions left `on-hold` by the old dunning, with a suspended licence, are not changed automatically.** Such a suspension can't be told apart from a manual one. After upgrading, review on-hold subscriptions: resume the subscription and reinstate the licence where appropriate.
- **Existing recurring licences with no expiry stay perpetual** until either their next renewal payment (which starts timing them) or cancellation (which gives them the paid-through end date). An admin tool to backfill `expires_at` from `next_payment` can follow. It was left out deliberately: it would lock overdue customers the moment it runs.
- **To lock a customer now, suspend the licence.** Pausing a subscription no longer does it.


## [1.0.8] — 2026-06-28

### Fixed
- Device deactivation failed with `Unknown column 'deactivated_at'` — the `wplm_machines` schema was missing the `deactivated_at` column referenced by `MachineRepository::deactivate()`. The column is now defined in the installer and added to existing tables via the `1.0.6` DB migration (DB version bumped). Devices now deactivate cleanly.

### Security / Hardening
- `RestServer` now suppresses error display **and** `$wpdb` error output for `wplm/v1` routes, so a database error can never corrupt a JSON response (failures are still logged).

## [1.0.7] — 2026-06-28

### Added
- **Product binding.** The Ed25519 signed license payload now carries a `pid` (product id) field. `LicenseService::build_signing_payload()` is the single source of truth used by `create()`, the `update()` re-sign path (now also triggered by a `product_id` change), and a new `resign_all()` migration. A **Settings → Tools → Re-sign licenses** tool re-signs every key and can backfill a product id onto keys that have none. All four client SDKs reject a key whose signed `pid` does not match the configured product id, online and offline (`product_mismatch` / `WplmProductMismatch`).

### Fixed
- `validate()` did not hash the device fingerprint before the machine lookup (activate/deactivate/heartbeat did), so an activated device was always reported `needs_activation: true`. `LicenseService` now receives `Crypto\Fingerprint` and hashes before lookup.
- Re-activating a previously-deactivated device (idempotent path) left the license inactive; the license is now reconciled to active whenever an active device is bound.

### Changed
- Seat counts are now recomputed from the actual active machines (`LicenseRepository::sync_activation_count()`) on activate, re-activate, and deactivate, replacing increment/decrement — the count can no longer drift after an error, retry, or race.

## [1.0.0] — 2026-06-15

### Added

#### Core / Architecture
- PSR-4 autoloader (`WPLM\` → `src/`) with Composer integration and fallback `spl_autoload_register`
- Lightweight DI container (`src/Container.php`) with bind / make / has / instance
- Plugin bootstrap (`src/Plugin.php`) with single-instance `get_instance()`, service container wiring, and conditional WooCommerce boot
- Database installer (`src/Install/Installer.php`) — 15 tables created via `dbDelta()` with schema version tracking
- Database seeder (`src/Install/Seeder.php`) — generates Ed25519 keypair, AES-256-GCM key, HMAC secret, and webhook secret on first activation
- Uninstall handler (`uninstall.php`) — drops all tables and options; respects `wplm_keep_data_on_uninstall` toggle

#### Cryptography
- `src/Crypto/Signer.php` — Ed25519 sign/verify via libsodium; `base64url(json).base64url(sig)` token format
- `src/Crypto/KeyVault.php` — symmetric encryption with AES-256-GCM (hardware) / XChaCha20-Poly1305 (fallback); nonce-prepended ciphertext
- `src/Crypto/Fingerprint.php` — HMAC-SHA256 device fingerprint hashing and SHA-256 static helper

#### Models
- `src/Models/License.php` — `from_row()`, `to_array()`, status helpers, `is_within_expiry()`
- `src/Models/Machine.php`
- `src/Models/Subscription.php`
- `src/Models/Renewal.php`
- `src/Models/ApiKey.php`
- `src/Models/Generator.php`

#### Repositories (15 tables)
- `LicenseRepository` — CRUD + status queries with INET6_ATON/NTOA for IPv4/IPv6 storage
- `MachineRepository` — device seat management, floating lease timestamps
- `ActivationLogRepository`
- `BlacklistRepository`
- `SubscriptionRepository`
- `RenewalRepository`
- `ApiKeyRepository`
- `GeneratorRepository`
- `WebhookRepository`
- `ReleaseRepository`
- `EnvironmentRepository`
- `MetaRepository`
- `ProductMappingRepository`
- `AuditLogRepository`
- `NotificationRepository`

#### Services
- `src/Services/LicenseService.php` — 7-step validation algorithm, encrypted key creation, Ed25519 signing, `wplm_license_created` action
- `src/Services/ActivationService.php` — idempotent activation, overage ceilings (deny / 1.25× / 2×), floating leases
- `src/Services/RevocationService.php` — revoke/suspend/terminate per license or device, signed CRL (1-hour transient cache)
- `src/Services/HeartbeatService.php` — lease renewal, zombie cull via `wplm_zombie_window` filter (default 1200 s)
- `src/Services/GeneratorService.php` — configurable key format, sequential/random generation, batch creation
- `src/Services/AnalyticsService.php` — anomaly detection: fingerprint churn, validation spikes, impossible travel; 10-min cache
- `src/Services/WebhookService.php` — signed webhook dispatch with HMAC-SHA256 signature header
- `src/Services/ReleaseService.php` — software release and update management

#### Subscriptions Engine
- `src/Services/Subscriptions/RenewalProcessor.php` — charges via GatewayBridge, writes renewal record, advances `next_payment`, falls through to dunning on failure
- `src/Services/Subscriptions/DunningManager.php` — configurable retry schedule, sends email notifications, suspends subscription after max failures
- `src/Services/Subscriptions/BillingScheduler.php` — WP-Cron–based next-payment scheduling
- `src/Services/Subscriptions/GatewayBridge.php` — dispatches `wplm_gateway_charge` filter; returns `WP_Error('no_gateway')` when no gateway hooked
- `src/Services/Subscriptions/Proration.php` — upgrade/downgrade prorated credit calculation

#### REST API
- `src/Rest/Auth/BasicAuth.php` — HTTP Basic with SHA-256 consumer key, `hash_equals()` secret check, `determine_current_user` hook
- `src/Rest/Controllers/BaseController.php` — abstract; `require_read/write/public_route()` permission callbacks
- Controllers: `LicensesController`, `ActivationsController`, `ValidateController`, `HeartbeatController`, `RevocationController`, `GeneratorsController`, `ApiKeysController`, `WebhooksController`, `ReleasesController`, `SubscriptionsController`, `AnalyticsController`

#### Admin UI
- `src/Admin/Menu.php` — 5 top-level menu pages, Settings API init, nonce-guarded save handlers
- `src/Admin/Screens/DashboardScreen.php` — summary widgets (active/inactive/expiring/revenue)
- `src/Admin/Screens/LicenseListTable.php` — extends `WP_List_Table`; bulk revoke, suspend, export
- `src/Admin/Settings/SettingsPage.php` — Settings API, 6 sections: General, Security, Activation, Monitoring, Subscriptions, Dunning

#### WooCommerce Integration
- `src/Integrations/WooCommerce/ProductPanel.php` — "License Data" product tab with 7 meta fields
- `src/Integrations/WooCommerce/CheckoutHandler.php` — idempotent key delivery on `woocommerce_order_status_completed`; refund → suspend
- `src/Integrations/WooCommerce/MyAccountSubscriptions.php` — My Account endpoints `wplm-licenses` and `wplm-subscriptions` with pause/resume/cancel POST forms

#### Global Helper Functions
- `src/functions.php` — 30 globally namespaced helper functions (`wplm_get_license()`, `wplm_validate()`, `wplm_activate()`, etc.), all guarded with `function_exists()`

#### Frontend & Templates
- `assets/css/admin.css` — dashboard grid, 7 status badge classes, list-table extras, settings styles
- `assets/js/admin.js` — product panel field toggle, dangerous-action confirm, copy-to-clipboard, keypair re-roll warning
- `templates/myaccount/wplm-licenses.php` — WooCommerce My Account licenses table with truncated key display
- `templates/myaccount/wplm-subscriptions.php` — My Account subscriptions table with action forms

#### Developer Tools
- `composer.json` — PSR-4 autoload, dev deps: PHPUnit ^9, WPCS ^3, phpcs ^3.7, Brain\Monkey ^2.6
- `phpcs.xml` — WordPress coding standards, text-domain enforcement, PHP 7.4+ / WP 5.8+ targets
- Documentation site (Astro Starlight 0.32.6) in `docs-site/`

---

[1.0.0]: https://github.com/wplm/wp-license-manager/releases/tag/v1.0.0
