# Hardal Analytics for PrestaShop 8 and 9

Installable PrestaShop module that adds the current Hardal tracker and sends Hardal standard commerce and account events. There is no Hardal account login and no OAuth. Settings live in the module configuration.

The module targets PrestaShop 8 and 9 with the default Classic and Hummingbird themes (`ps_versions_compliancy` 8.0.0–9.99.99). Licensed under the MIT License. See [LICENSE](LICENSE).

## Install

1. Build the package:

   ```bash
   bash scripts/build-zip.sh
   ```

   The zip is written to `dist/hardalanalytics.zip`.

2. In the back office, open **Modules → Module Manager → Upload a module** and upload that zip.
3. Install **Hardal Analytics**.
4. Open **Configure** and save:

   | Setting | Required | Default |
   | --- | --- | --- |
   | Tracking domain | HTTPS base URL only, no path. Example: `https://analytics.example.com` | empty |
   | Tenant ID | UUID | empty |
   | Source ID | UUID | empty |
   | Auto-track | page views, scroll, outbound clicks | on |
   | SPA tracking | History API and hash route changes | on |
   | Identify logged-in customers | `hrd.identify()` after consent is granted | on |

A trailing slash on the tracking domain is removed. `http://`, paths (`/collect`, `/tracker.js`), query strings, and fragments are rejected, and the form says what is missing or invalid. Nothing is printed on the storefront until the tracking domain, tenant ID, and source ID are all valid. The back office never gets the tracker tag.

Upgrade to 1.0.3 through Module Manager and purge full-page and asset caches. Existing installations must use UUIDs from Hardal Setup. Install and upgrade register the same hooks and create the delivery table. Upgrade migrates existing credit slips. Uninstall drops that table and deletes every `HARDALANALYTICS_*` configuration value.

## What the storefront sends

The cacheable header contains only public tracker settings. The browser sets `data-consent` from the saved CMP decision before inserting the async tracker script into the storefront document. The tracker handles page views, scrolling, outbound clicks and SPA navigation according to the configured switches.

Commerce and account events wait for the tracker. The module applies pending analytics decisions before calling `hrd.track()`. The tracker measures anonymous events when consent is unknown or denied.

| Event | When |
| --- | --- |
| `view_item` | Product page and combination changes. `currency`, `value`, one item with `quantity: 1`. |
| `view_item_list` | Category, search, manufacturer, supplier, new products, bestsellers, and prices-drop pages. Includes `item_list_id`, `item_list_name`, and `index` on each item. |
| `select_item` | A product link is clicked in that list (including quick view). |
| `view_promotion`, `select_promotion` | First intersection and click on a banner marked with `data-promotion-id`. Optional `data-promotion-name`, `data-creative-name` and `data-creative-slot` supply descriptive fields. |
| `add_to_wishlist` | Native blockwishlist success hook, claimed on the next storefront boot. Other modules can emit `addedToWishlist` or `addToWishlist` on confirmed success with product and combination IDs. |
| `search` | Search results page, with `search_term` from the browser’s `s` parameter. Email-like terms and key or token assignments are skipped. |
| `add_to_cart` | Successful `updateCart` additions and increments. Quantity is the increase for this combination and customization. |
| `remove_from_cart` | Successful `updateCart` deletions and decrements. |
| `view_cart` | Cart page. |
| `begin_checkout` | Checkout link activation or direct arrival on the order page. Includes `coupon` when a cart rule has a code. |
| `add_shipping_info` | The carrier changes or the delivery step is submitted (`updatedDeliveryForm` and the delivery option). `shipping_tier` is the carrier name. The delivery option ID suppresses repeated signals. |
| `add_payment_info` | A payment option is selected (`payment-option` / `termsUpdated`). `payment_type` is the option label. |
| `purchase` | Order confirmation, once per order. |
| `refund` | A credit slip records the shop, customer, slip ID and a hash of the destination in the module table. On the next signed-in storefront visit, the module claims up to ten pending slips and sends the original transaction reference, order currency and tax-excluded merchandise refund. Guest refunds, shipping-only credits and customers who never return are outside this browser flow. |
| `login` | Customer logs in. `{ method: "PrestaShop" }`. |
| `sign_up` | Customer registers. `{ method: "PrestaShop" }`. Registration is not also sent as `login`. |

`value` is the items total **without shipping and tax** (discounted unit price × quantity). `purchase` also sends `tax`, `shipping` (tax-excluded shipping), and `coupon` when there is a code. `transaction_id` is the order reference.

### Item object

| Field | Source |
| --- | --- |
| `item_id` | Reference / SKU when it is non-empty, otherwise `combination:<id>` for a combination or the numeric product ID for a simple product |
| `item_name` | Product name |
| `item_brand` | Manufacturer |
| `item_category` | Default category |
| `item_category2`, `item_category3` | Next categories, when the product has them |
| `item_variant` | Combination attributes, such as `Size: M` |
| `item_sku` | Reference, when it is non-empty |
| `item_url` | Product URL |
| `price` | Discounted unit price, tax excluded |
| `discount` | Unit discount, only when it is greater than 0 |
| `quantity` | Integer |
| `index` | Position on list events |

The private cart baseline retains line quantities and permitted tax-excluded prices, including customizations. Removals use the pre-change unit price when available. Additions use a fresh price from `module/hardalanalytics/snapshot` with a tax-excluded cart price as a fallback. The module skips ambiguous quantity changes and respects explicit price denials.

## Purchase deduplication

The confirmation hook checks the cart, key, shop and signed-in customer and saves the order ID before the browser starts. The order key stays out of module storage and AJAX requests. Guest recovery uses a random handle in a dedicated 24-hour analytics cookie with Secure, HttpOnly and SameSite=Lax. The verified confirmation hook binds the guest handle to the checkout cart so shipping and payment events can follow the guest through logout. Shop, tenant and source scope both the server and browser purchase guards.

On order confirmation, the module preserves form actions that submit to the current URL, then uses `history.replaceState` before loading the tracker to remove `key`, `id_cart`, `secure_key`, `token` and other sensitive query fields. This keeps them out of tracker URLs and the next page’s referrer. Reloading the cleaned URL triggers PrestaShop’s normal redirect for a confirmation without a key. The server has already recorded the purchase for delivery, and the purchase guards prevent duplicate tracking. If the browser blocks the URL change, the module skips tracker loading on that page and can recover the purchase on a later visit.

## Delivery and caching

Cacheable HTML carries public configuration and catalog IDs. Prices, cart contents, order data and identity come from private, no-store POST requests. The same-origin bootstrap returns a shop and destination-scoped token and an opaque owner fingerprint. The bootstrap also returns the currency code and precision. The replay fingerprint uses the analytics cookie and the authenticated customer session or guest cart. Bootstrap leaves the PrestaShop cookie untouched. Tab replay requires a matching fingerprint on the next bootstrap. See [local Postman examples](postman/prestashop.postman_collection.json). Keep the three module routes out of shared caches. Keep full-page caches separate by shop, page and language.

**Known cache limitation.** Purge full-page caches whenever the tracking domain, tenant or source changes. Until the purge completes, stale HTML can send automatic tracker events to the previous destination before the private bootstrap rejects the old scope.

The module skips tracker loading when a non-confirmation URL or the document referrer contains credentials such as a password reset token, secure key or cart ID. The shop retains the original URL on these pages.

**Known search privacy limitation.** Filtering email-like terms from the explicit `search` event does not remove them from the tracker's automatic `page_view`. The tracker can collect the search URL, page title and subsequent referrer even when analytics consent is denied.

The private `authevent` endpoint claims up to ten records with 60-second leases. The browser acknowledges the event ID and receipt after tracker acceptance. Navigation can transfer a receipt and renew the lease. A late tracker triggers a fresh claim when the lease expires. An abandoned lease becomes available again on a later visit. Account and wishlist records expire after 30 minutes, unacknowledged purchases after 24 hours and refunds after 90 days. Acknowledged purchases retain a destination-scoped transaction record until uninstall. The module removes expired rows in batches on new writes. Tracker acceptance means local queuing. A downstream network failure can still prevent ingestion.

The tracker flushes accepted events on page exit. The module retries a late tracker every two seconds after the initial fast polling period. Cart impressions stay on the original page. Up to 100 other unsent events or unresolved actions transfer through tab storage for five minutes on navigation. In-flight tracker calls stay on the sending page. Checkout actions can transfer the last private snapshot from that page while a fresh request is pending. Without a snapshot, a shipping or payment action may be lost on navigation. Denied storage falls back to memory. Navigation is never delayed. A browser closing before handoff, blocked storage or simultaneous tabs can still affect delivery.

Prices use the active currency precision. When the rule exposes a specific product or gift and its tax-excluded amount, the module discounts eligible items first. Cart-wide reductions and rules with insufficient detail, including combined rules and historical orders without product targets, are allocated proportionally in minor units. A line can split across two unit prices when the reduction is indivisible. Free shipping affects shipping separately. Lists use at most 48 distinct product and combination pairs per snapshot.

## Consent

The module does not ship a cookie banner. A CMP can set `window.hardalAnalyticsConsent` to `"granted"` or `"denied"` before module startup. For back/forward cache restores, provide a synchronous function that reads the current CMP choice, for example `window.hardalAnalyticsConsent = () => cmp.getAnalyticsDecision()`. A restored document without a live decision defaults to denied until the CMP signals again. Any consent tool can call the bridge after the storefront script has loaded:

```javascript
HardalPrestashop.consent("granted");
HardalPrestashop.consent("denied");
```

The same states are accepted from:

- `window` or `document` event `cookieConsent` (`detail.accepted` true/false, or `detail: "granted"` / `"denied"`)
- `prestashop.emit("cookieConsent", ...)` and `prestashop.emit("updateConsent", ...)`

PrestaShop 8 and 9 do not include a cookie banner in core. `psgdpr` records form checkboxes; it does not emit a cookie-consent event. Point the banner you actually use at `HardalPrestashop.consent`.

Only an explicit analytics decision is appropriate. A registration checkbox does not authorize identity. On an owner change the bridge clears the previous tracker identity through denial and reapplies the current decision before delivery resumes. The bridge waits until `hrd.consent` exists, then calls `hrd.consent("granted")` or `hrd.consent("denied")`. It also wraps later calls to `hrd.consent` so a tool that calls the tracker directly is still observed.

## Identify

**Identify logged-in customers** defaults to on. `hrd.identify(userId, traits)` runs only when `hrd.consentStatus().data.consent === "granted"`, including when consent later changes to granted.

`userId` is the PrestaShop customer id. Phone is numeric and country is an ISO code. Address traits require an address owned by the current customer. Traits are only the non-empty values among `email`, `firstName`, `lastName`, `phone`, `city`, `state`, `zip`, and `country`. They are loaded from `module/hardalanalytics/identity`, which is `Cache-Control: private, no-store`. Guests get `{ "ok": false }` and no traits. The page HTML never contains the customer’s email or name, so a cached guest page cannot leak them.

## Remove an existing theme snippet

If the theme already contains a Hardal `<script src=".../tracker.js">` tag, remove that snippet after this module is configured. Two tags send two `page_view` events. Use this module or the theme snippet, not both.

## Verify in Hardal

1. Save a real tracking domain, tenant ID, and source ID from **Hardal → Setup**.
2. Open the storefront and inspect the Network panel for a single tracker script loaded directly in the storefront document. The back office has none.
3. In Hardal, open **Engagement → Events**. Confirm `page_view` (auto-track), then `view_item`, `view_item_list`, `select_item`, `search`, `add_to_cart`, `view_cart`, `begin_checkout`, `add_shipping_info`, `add_payment_info`, and `login` / `sign_up` as you walk through the shop.
4. Place a test order. **Engagement → Events** and **Commerce** show one `purchase` with the order reference, the items total as `value`, and `tax` / `shipping` beside it. Reload the confirmation page and verify that PrestaShop redirects and there is still one `purchase`.

## PrestaShop 8 and 9

- Classic (PrestaShop 8 default) and Hummingbird (PrestaShop 9 default) both load the core `prestashop` event bus. `updateCart`, `updatedDeliveryForm`, `termsUpdated`, `clickQuickView`, and `updateProductList` are the same event names. The storefront script waits until `prestashop.on` exists, because theme JavaScript is not ready during `<head>`.
- Checkout uses the `order` front controller. Link and page triggers share a deduplication guard. Carrier and payment events fire when those steps change.
- `add_to_cart` / `remove_from_cart` depend on the core `updateCart` event. A theme that never emits it will not send those two events.
- Tax-excluded prices use `Product::getPriceStatic(..., $usetax = false)`, which is still the compatibility API on PrestaShop 8 and 9.
- There is no per-shop settings screen. Values are stored with PrestaShop’s normal configuration context.

## Develop

```bash
bash scripts/verify.sh
```

That runs `php -l` on every PHP file, `php tests/run.php`, browser boot with rendered PHP fixtures, `node tests/js/events.test.js`, `node tests/js/branch-name.test.mjs`, and `scripts/build-zip.sh`. The zip’s top folder is `hardalanalytics/`, with `index.php` guards and `LICENSE`, ready for Module Manager.

GitHub Actions runs the same script as the `validate` workflow, job `checks`, on pull requests and on pushes to `main`.

Use PHP 7.2.5–8.4 and Node.js 22 for verification. No Composer install and no PrestaShop checkout are required for the unit tests.
