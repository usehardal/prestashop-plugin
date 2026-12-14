# Hardal Analytics for PrestaShop 8 and 9

Version 1.0.0 sends Hardal events from the storefront browser on Classic and Hummingbird. The back office only configures the module. No Hardal login or OAuth is required. See [LICENSE](LICENSE).

## Setup

1. Run `bash scripts/build-zip.sh`. Upload `dist/hardalanalytics.zip` in **Modules → Module Manager** and install **Hardal Analytics**. This build targets a fresh installation. Remove any existing theme tracker snippet.
2. In multishop, select an individual shop before opening **Configure**. Enter the HTTPS tracking origin, tenant UUID and source UUID from Hardal Setup. Use an origin such as `https://analytics.example.com`. A trailing slash is fine. Paths, credentials, queries and fragments are rejected.
3. Choose auto-track, SPA tracking and identification of signed-in customers. All three default to on. Repeat for each shop. Install and uninstall operate across all shops. Uninstall removes the module settings and its three tables.
4. Purge storefront and asset caches. In the browser Network panel, verify one async `tracker.js` in the main document and private POST responses with `Cache-Control: private, no-store`. Check the events in **Hardal → Engagement → Events**.

## Consent and identity

The CMP owns the saved decision. Before the module boots, set `window.hardalAnalyticsConsent` to `"granted"`, `"denied"`, or a synchronous getter. Use a getter for back/forward cache restores. Pass each change to the bridge.

```js
window.hardalAnalyticsConsent = () => cmp.getAnalyticsDecision();
cmp.onAnalyticsChange(allowed => {
  window.HardalPrestashop?.consent(allowed ? "granted" : "denied");
});
```

The bridge also accepts `cookieConsent` on window or document and `cookieConsent` or `updateConsent` on the PrestaShop bus. Supply an explicit analytics decision, for example `{analytics: true}`. For [psgdpr](https://github.com/PrestaShop/psgdpr/blob/dev/views/templates/hook/display_rgpd_consent.tpl), enable consent for Hardal and render the analytics-specific `displayGDPRConsent` field with Hardal's module ID on a private form. Only changes to `psgdpr_consent_checkbox_<Hardal module ID>` affect the bridge. Registration and other modules' checkboxes do not grant analytics consent. Supply the saved choice through the CMP on subsequent pages.

Before inserting the tracker, the browser sets `data-consent` from the latest decision. Unknown defaults to denied for anonymous measurement. The module never writes cookies or local storage. Only a grant enables guarded tab storage. Hardal manages its own identity cookie after consent. A signed-in customer with a confirmed grant can be identified by customer ID and available email, first and last name, numeric phone, city, state, postal code and country code. Address data must belong to that customer. Turning identification off leaves commerce tracking enabled.

## Events

Merchandise events use `currency`, `value` and `items`. Value sums discounted, tax-excluded unit prices times quantities. It excludes shipping and wrapping. The server applies known product and gift rules first, then spreads remaining discounts proportionally at currency precision. A line may split across two unit prices to preserve minor units. Items include `item_id` (SKU, otherwise `product:<id>` or `combination:<id>`), name, brand, category, price and quantity, with variant, SKU, URL, discount and additional categories when available.

| Event | Trigger and fields |
| --- | --- |
| `view_item` | Product page or changed combination, including group queries and attribute anchors. Quantity one. |
| `view_item_list` | Category, search, manufacturer, supplier, new products, bestsellers or prices drop. List ID, name and indexed items, up to 48 pairs. |
| `select_item` | Product link or quick view. Same list fields and one resolved item. Swatches require an exact combination in the resolved list. |
| `view_promotion`, `select_promotion` | First intersection or click on `data-promotion-id`. Optional `data-promotion-name`, `data-creative-name` and `data-creative-slot`. |
| `search` | Search results with `search_term` from `s`. Email-like terms and token or key assignments are skipped. |
| `add_to_cart`, `remove_from_cart` | Successful `updateCart` quantity change for the same product, combination and customization. |
| `add_to_wishlist` | Native blockwishlist success hook on a later visit. Other integrations can emit `prestashop.emit('addedToWishlist', {idProduct: 3, idProductAttribute: 7})` or `addToWishlist` after success. |
| `view_cart` | Cart page with all visible items. |
| `begin_checkout` | Arrival on the order page. Includes `coupon` when available. |
| `add_shipping_info` | Carrier change after the delivery update, or delivery submission. `shipping_tier` uses the carrier name, deduplicated by carrier ID. |
| `add_payment_info` | Payment choice or confirmation. `payment_type` uses the label, deduplicated by option or module ID. |
| `purchase` | Confirmation, excluding error and canceled orders and any split purchase containing one. Order reference as `transaction_id`, merchandise, tax, tax-excluded shipping and optional coupon. |
| `refund` | Credit slip on a later signed-in visit. Original transaction ID, currency and tax-excluded product value. Partial slips use detail amounts. Shipping-only credits are skipped. |
| `login`, `sign_up` | Successful authentication or registration with `method: "PrestaShop"`. |

## Private requests and delivery

Cacheable module HTML carries only public settings, page type and catalog identifiers. Keep full-page caches separate by shop, language and page. Exclude all [module endpoints](postman/prestashop.postman_collection.json) from shared caches. The same-origin POST bootstrap checks the shop and destination and returns a session-bound token. Subsequent requests require this token and the XMLHttpRequest header.

On order confirmation, the module preserves current-URL form actions and removes the order key and cart ID from the address before loading the tracker. Reloading the cleaned URL follows PrestaShop’s normal redirect because the confirmation credentials are gone. On password-reset pages with credentials, the module leaves the URL and forms untouched, loads no tracker and sends no events. The reset link remains reloadable.

Purchase requests use the cart ID and SHA-256 of `scope:cartId:secureKey`. Treat the proof as private. The module never puts the raw key in tab storage. Other page URLs or referrers with recognized credential parameter names suppress tracker loading. If links in the initial document contain credentials, the module disables automatic tracking for that page.

A bounded queue holds 100 events in memory and checks for a late tracker every two seconds after five seconds of fast polling. With consent, a tab can hand off one unresolved tracker selection and one pending purchase request to the next page for up to five minutes. No other event payloads transfer. Server purchase deduplication is per shop, destination and order reference. Each signed-in, consented claim consumes up to ten credit slips and ten account or wishlist records.

## Known limitations

- Private AJAX requests run PrestaShop’s `FrontController::init()` like other storefront requests. Core may update the storefront cookie or cart during initialization. The module itself writes neither.
- Events already queued inside the Hardal tracker retain the `userId` captured when queued, even if consent is revoked before the tracker flushes them.
- Delivery is best effort. Closing a tab during a request, navigating before data resolves, a blocked tracker or a network failure can lose events. Serving a purchase or claiming a record consumes it even if tracking later fails.
- Refunds and native account or wishlist events need a later signed-in, consented visit. Account and wishlist records expire after 30 minutes. Guest refunds are unsupported.
- An email address typed as a search term can reach the tracker's automatic `page_view` URL even though the explicit search event is filtered. The URL and referrer credential filter checks parameter names only. A search term containing `token=private` or `key=private` also skips the explicit search event, but the full URL can still appear in automatic and commerce events.
- Purge full-page caches after changing tenant, source or domain. Stale configuration may suppress tracking or load a previous domain.
- Ambiguous cart deltas, hidden prices and selections before list resolution are skipped. Tab storage restrictions limit cross-page checkout deduplication and handoff. Purchase confirmation needs HTTPS and Web Crypto.

## Development

Use PHP 7.2.5–8.4 and Node.js 22. Run `bash scripts/verify.sh` for PHP lint, PHP fixtures, rendered browser tests, both JavaScript suites and ZIP validation. The standalone checks are `node tests/js/events.test.js` and `node tests/js/branch-name.test.mjs`.
