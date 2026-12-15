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

1. Download the release ZIP. Remove existing Hardal snippets from the active theme and tag manager first. A second installation can duplicate events even when the browser caches the script. In **Modules → Module Manager**, upload `hardalanalytics.zip` and install **Hardal Analytics**.
2. Open **Configure**. Copy the **HTTPS tracking origin** (such as `https://analytics.example.com`), tenant UUID and source UUID from Hardal Setup. Save your choices for automatic tracking, SPA tracking and customer identification. Automatic tracking and SPA tracking default to on. Customer identification defaults to off. After an update from an earlier version, identification stays off until you enable **Identify logged-in customers** for that shop.
3. In multishop, configure each shop separately. Installation and removal apply across shops. Uninstall deletes the settings and purchase deduplication table.
4. Connect your consent tool as described below. Clear storefront and asset caches. Exclude the [private endpoints](postman/prestashop.postman_collection.json) from shared caches.
5. Visit a product and add it to the cart. Check for one `tracker.js` request in your browser’s Network panel and look for `view_item` and `add_to_cart` in **Hardal → Engagement → Events**.

## Consent

PrestaShop GDPR (`psgdpr`) is the only officially supported consent integration in v1. Hardal registers with `registerGDPRConsent` so it can appear in the GDPR module’s configuration. This alone does not display a checkbox.

1. In **Module Manager**, open the configuration for `psgdpr`. Enable consent for **Hardal Analytics** and enter the analytics consent text.
2. Check that `psgdpr` is attached to `displayGDPRConsent` for the shop. If the hook has no renderer, ask the shop administrator to restore that association.
3. Open **Hardal Analytics → Configure** and copy the hook below the form. It includes the installed module ID. For example, a shop with module ID 19 uses `{hook h="displayGDPRConsent" id_module=19}`.
4. Have your theme developer place the hook on a private form outside checkout. For a footer placement, check `themes/classic/templates/_partials/footer.tpl` or `themes/hummingbird/templates/_partials/footer.tpl` and any child theme override. Clear the template cache and verify that the checkbox ID ends in the same module number, for example `psgdpr_consent_checkbox_19`.

Only changes to Hardal’s own checkbox update analytics consent. The module does not remember a grant or pre-check the box on later pages. The collector can report a prior grant while the browser still reports `unknown`.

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
| `add_to_wishlist` | A clicked blockwishlist heart changes from `favorite_border` to `favorite`, or the theme emits `addedToWishlist` or `addToWishlist` with `idProduct` and optional `idProductAttribute` |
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

Purchases include `transaction_id` (order reference), `value`, `currency`, `tax`, `shipping`, `items` and, when available, `coupon` (comma-separated codes), `shipping_tier` (carrier) and `payment_type`. Bank wire, cash on delivery and check payments use the language-independent module names `ps_wirepayment`, `ps_cashondelivery` and `ps_checkpayment` at both steps when the theme provides `data-module-name`. Other methods retain their labels. Cart and purchase value covers merchandise after cart rules, excluding tax, shipping and gift wrapping.

## Known limitations

- v1 officially supports only the PrestaShop GDPR module (`psgdpr`). Other consent tools are out of scope.
- `refund` — Not sent by the module in v1. Send refunds through the Hardal API. Credit slips are created in the back office where no tracker runs.
- Login and registration redirects rely on the first page completing the private bootstrap within ten minutes. Themes that stay on the same page must emit the success signal. The blockwishlist fallback depends on the theme retaining the stock heart markup. A toast alone does not trigger an event.
- If two tabs load simultaneously right after login or registration, the `login` or `sign_up` event can be sent twice.
- If login or registration completes without a page load, Hardal identifies the customer on the next page load, subject to consent and identification settings.
- Items retain PrestaShop’s discounted unit prices. Cart rules and rounding differences can make the item sum differ from `value`. Rapid changes, split gift lines and overlapping delivery or payment updates can be missed or use stale totals.
- An email entered as a search term can reach the automatic `page_view` URL even when the module skips `search`. Password pages and recognized credential URLs are excluded. PrestaShop needs the original confirmation link for a reload. The module strips credentials before loading the tracker, so refreshing the cleaned address can show a login page or a 404. Reopen the original link to view the order. When credential-bearing links disable automatic tracking on confirmation, the module requests a single page view if auto-track was enabled.
- A product click needs the list snapshot to resolve before the page closes. Only queued selections can transfer to the next page, and only with consent on both pages. A request already handed to the tracker can be interrupted by navigation.
- Delivery is best effort. The in-memory queue holds 100 events. Navigation, blockers or network failures can lose events, including purchases already marked as served. Confirmation tracking needs HTTPS and Web Crypto. Restored pages do not detect account switches by fingerprint.
- Purge storefront and asset caches after changing the tenant, source or HTTPS tracking origin.

## Development

Build `dist/hardalanalytics.zip` with `bash scripts/build-zip.sh`. Run `bash scripts/verify.sh` with PHP 7.2.5–8.4 and Node.js 22 for lint, PHP fixtures, browser tests and ZIP validation.

## Links

- [Hardal documentation](https://docs.usehardal.com)
- [Hardal website](https://usehardal.com)
- [Report an issue](https://github.com/usehardal/prestashop-plugin/issues)
