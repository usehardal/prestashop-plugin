<p align="center">
  <a href="https://usehardal.com/">
    <picture>
      <source media="(prefers-color-scheme: dark)" srcset="https://imge.usehardal.com/cdn/logo/new/svg/hnav0hronsb1fttdnmph.svg?raw=1">
      <source media="(prefers-color-scheme: light)" srcset="https://imge.usehardal.com/cdn/logo/new/svg/ptlior6hfvknmblekenh.svg?raw=1">
      <img src="https://imge.usehardal.com/cdn/logo/new/svg/ptlior6hfvknmblekenh.svg?raw=1" alt="Hardal" width="180">
    </picture>
  </a>
</p>

# Hardal Analytics for PrestaShop 8 and 9

Version 1.0.0 sends events from the storefront browser on Classic and Hummingbird.

[![License: MIT](https://img.shields.io/badge/License-MIT-blue.svg)](LICENSE)

## Setup

1. Remove any existing Hardal theme snippet. In **Modules → Module Manager**, upload `hardalanalytics.zip` and install **Hardal Analytics**. For a fresh build, run `bash scripts/build-zip.sh` and use the ZIP in `dist/`.
2. Open **Configure**. Copy the HTTPS tracking origin (such as `https://analytics.example.com`), tenant UUID and source UUID from Hardal Setup. Save your choices for automatic tracking, SPA tracking and customer identification. Automatic tracking and SPA tracking default to on. Customer identification defaults to off. After an update from an earlier version, identification stays off until you enable **Identify logged-in customers** for that shop.
3. In multishop, configure each shop separately. Installation and removal apply across shops. Uninstall deletes the settings and purchase deduplication table.
4. Connect your consent tool as described below. Clear storefront and asset caches. Exclude the [private endpoints](postman/prestashop.postman_collection.json) from shared caches.
5. Visit a product and add it to the cart. Check for one `tracker.js` request in your browser’s Network panel and look for `view_item` and `add_to_cart` in **Hardal → Engagement → Events**.

## Consent

PrestaShop GDPR (`psgdpr`) is the only officially supported consent integration in v1. Enable Hardal in `psgdpr` and render its `displayGDPRConsent` checkbox on a private form. Only Hardal’s own checkbox changes analytics consent.

With no decision, consent stays `unknown` and anonymous events continue. The module omits `data-consent` and leaves the tracker’s earlier decision alone. Only the string `"granted"` grants consent in `hrd.consent()`.

**Custom consent bridge (unsupported)**

Your consent tool saves the decision. Before the module loads, set `window.hardalAnalyticsConsent` to `"granted"`, `"denied"` or a synchronous getter. Forward changes through the bridge. Adapt these example callbacks to your tool.

```js
window.hardalAnalyticsConsent = () => cmp.getAnalyticsDecision()
cmp.onAnalyticsChange(decision => window.HardalPrestashop?.consent(decision))
```

The getter and `HardalPrestashop.consent()` also accept `{consent: "granted"}`. On shared event buses, neither a bare `"granted"` nor `{consent: "granted"}` grants consent.

The bridge also listens for `cookieConsent` and `updateConsent` on window, document and the PrestaShop event bus. A generic `{accepted: true}` leaves consent unchanged. `{accepted: false}` denies consent. An explicit `analytics_storage`, `analytics` or `statistics` choice takes priority.

The module adds no cookies and writes no local storage. It stores only the account event name and timestamp in PrestaShop’s existing cookie. The private bootstrap request clears both fields and ignores events older than ten minutes. Uninstall leaves these transient fields alone. It uses session storage only after a grant. When identification is enabled, the module requests a signed-in customer’s ID and available contact and address details only after the tracker confirms the grant.

## Events

| Event | When it fires |
| --- | --- |
| `view_item` | Product view or combination change |
| `view_item_list` | Product list or search results, up to 48 products |
| `select_item` | Product link or quick view in a resolved list |
| `view_promotion` | First appearance of an element with `data-promotion-id` |
| `select_promotion` | Click on that promotion |
| `search` | Search results with a nonempty, filtered search term |
| `add_to_cart` | Confirmed quantity increase |
| `remove_from_cart` | Confirmed quantity decrease or removal |
| `add_to_wishlist` | Storefront success signal `addedToWishlist` or `addToWishlist` with `idProduct` and optional `idProductAttribute` |
| `view_cart` | Cart page |
| `begin_checkout` | Checkout starts |
| `add_shipping_info` | Delivery update or submission |
| `add_payment_info` | Payment selection or confirmation |
| `purchase` | Order confirmation, excluding error or canceled orders |
| `refund` | Not sent by the module in v1. Send refunds through the Hardal API. |
| `generate_lead` | After the native PrestaShop contact form confirms a successful submission. Sends a random `lead_id` and `lead_source` set to `PrestaShop contact form`. |
| `login` | First page after the login redirect or the theme’s same-page success signal `prestashop.emit('login')` |
| `sign_up` | First page after the registration redirect or the theme’s same-page success signal `prestashop.emit('sign_up')` |

Account events use `method: "PrestaShop"`. Items include `item_id`, `item_name`, `item_brand`, `item_category`, `price` and `quantity`. The ID uses the SKU/reference, then the plain combination ID, then the plain product ID. List events add `item_list_id`, `item_list_name` and a zero-based item `index`.

Purchases include `transaction_id` (order reference), `value`, `currency`, `tax`, `shipping`, `items` and, when available, `coupon` (comma-separated codes), `shipping_tier` (carrier) and `payment_type`. Cart and purchase value covers merchandise after cart rules, excluding tax, shipping and gift wrapping.

## Known limitations

- v1 officially supports only the PrestaShop GDPR module (`psgdpr`). Other consent tools are out of scope.
- `refund` — Not sent by the module in v1. Send refunds through the Hardal API. Credit slips are created in the back office where no tracker runs.
- Login and registration redirects rely on the first page completing the private bootstrap within ten minutes. Themes that stay on the same page must emit the success signal. Wishlist tracking still requires a same-page signal.
- If two tabs load simultaneously right after login or registration, the `login` or `sign_up` event can be sent twice.
- If login or registration completes without a page load, Hardal identifies the customer on the next page load, subject to consent and identification settings.
- Items retain PrestaShop’s discounted unit prices. Cart rules and rounding differences can make the item sum differ from `value`. Rapid changes, split gift lines and overlapping delivery or payment updates can be missed or use stale totals.
- An email entered as a search term can reach the automatic `page_view` URL even when the module skips `search`. Password pages and recognized credential URLs are excluded. Order confirmation removes the order key and cart ID before tracking, so reloading can redirect.
- Delivery is best effort. The in-memory queue holds 100 events. Navigation, blockers or network failures can lose events, including purchases already marked as served. Confirmation tracking needs HTTPS and Web Crypto. Restored pages do not detect account switches by fingerprint.
- Purge storefront and asset caches after changing the tenant, source or tracking domain.

## Development

Run `bash scripts/verify.sh` with PHP 7.2.5–8.4 and Node.js 22 for lint, PHP fixtures, browser tests and ZIP validation.

## Links

- [Hardal documentation](https://docs.usehardal.com)
- [Hardal website](https://usehardal.com)
- [Report an issue](https://github.com/usehardal/prestashop-plugin/issues)
