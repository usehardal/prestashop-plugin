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
2. Open **Configure**. Copy the **HTTPS tracking origin** (such as `https://analytics.example.com`), tenant UUID and source UUID from Hardal Setup. Save your choices for automatic tracking, SPA tracking and customer identification. Automatic tracking and SPA tracking default to on. Customer identification defaults to off. Enable **Identify logged-in customers** separately for each shop that needs it.
3. In multishop, configure each shop separately. Installation and removal apply across shops. Use a fresh install for this build. Copying files over a previous development build leaves old controllers behind and misses new hooks. Uninstall deletes settings and purchase deduplication records.
4. Connect your consent tool as described below. Clear storefront and asset caches. Exclude storefront HTML from shared caches, including reverse proxies, CDNs and full-page caching modules. Always bypass these caches for logged-in pages. The first page after login or sign-up can contain customer data for identification. Storefront HTML is served with `Cache-Control: private, no-store`.
5. Visit a product and add it to the cart. Check for one `tracker.js` request in your browser’s Network panel and look for `view_item` and `add_to_cart` in **Hardal → Engagement → Events**.

## Consent

PrestaShop GDPR (`psgdpr`) is the only officially supported consent integration in v1. Hardal registers with `registerGDPRConsent` so it can appear in the GDPR module’s configuration. The theme controls checkbox placement. Hardal never inserts it.

1. In **Module Manager**, open the configuration for `psgdpr`. Enable consent for **Hardal Analytics** and enter the analytics consent text.
2. Check that `psgdpr` is attached to `displayGDPRConsent` for the shop. If the hook has no renderer, ask the shop administrator to restore that association.
3. Open **Hardal Analytics → Configure** and copy the hook below the form. It includes the installed module ID. For example, a shop with module ID 19 uses `{hook h="displayGDPRConsent" id_module=19}`.
4. Have your theme developer place the hook on a private form outside checkout. For a footer placement, check `themes/classic/templates/_partials/footer.tpl` or `themes/hummingbird/templates/_partials/footer.tpl` and any child theme override. Clear the template cache and verify that the checkbox ID ends in the same module number, for example `psgdpr_consent_checkbox_19`.

For example, place this Smarty snippet inside the consent form, replacing 19 with your installed Hardal module ID.

```smarty
{hook h="displayGDPRConsent" id_module=19}
```

Checking or unchecking that box calls the standard `hrd.consent` with `granted` or `denied`. Submitting the form with the box ticked records the grant in `psgdpr_log`. `psgdpr` 1.4.5 and later log it themselves. With `psgdpr` 1.4.4 and earlier, which drop that log request, Hardal sends one same-origin request to the module’s `grant` controller to log it. On later pages, Hardal checks only the matching module and signed-in customer or anonymous PrestaShop guest in `psgdpr_log`. It never uses IP addresses or pre-checks the box. In multishop, the log lacks a shop ID, so only live choices apply. A page with a saved grant starts the tracker with consent `granted`, so it sends no extra consent call. Unchecking the box denies at once and records the withdrawal time in PrestaShop’s own visitor cookie with one request to the module’s `withdraw` controller. From then on only a grant logged after that time counts, so the old grant does not come back on later pages. A withdrawal applies to that browser.

With no decision, consent stays `unknown` and anonymous events continue. The module omits `data-consent` and leaves the tracker’s earlier decision alone. Only the string `"granted"` grants consent in `hrd.consent()`.

**Custom consent bridge (unsupported)**

Your consent tool saves the decision. Before the module loads, set `window.hardalAnalyticsConsent` to `"granted"`, `"denied"` or a synchronous getter. Forward changes through the bridge. Adapt these example callbacks to your tool.

```js
window.hardalAnalyticsConsent = () => cmp.getAnalyticsDecision()
cmp.onAnalyticsChange(decision => window.HardalPrestashop?.consent(decision))
```

The getter and `HardalPrestashop.consent()` also accept `{consent: "granted"}`. On shared event buses, neither a bare `"granted"` nor `{consent: "granted"}` grants consent.

The bridge also listens for `cookieConsent` and `updateConsent` on window, document and the PrestaShop event bus. A generic `{accepted: true}` leaves consent unchanged. `{accepted: false}` denies consent. An explicit `analytics_storage`, `analytics` or `statistics` choice takes priority.

The server renders a single deferred Hardal tracker tag and the page data. Changes to products, lists and carts use PrestaShop’s own responses. Hardal makes no extra module requests except the one that records a consent withdrawal, creates no visitor IDs, writes no cookies of its own and uses no browser storage.

When identification is enabled, the private HTML for the account event includes the customer ID and available contact and address details. These fields are present before the browser checks consent. The module calls `hrd.identify` at most once on that page, only after the tracker confirms an explicit grant. A later page without an account event never identifies the customer.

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
| `add_to_wishlist` | blockwishlist reports a successful save through its native `WishlistEventBus`, or the theme confirms an item in the rendered product or list data by emitting `addedToWishlist` or `addToWishlist` with `idProduct` and optional `idProductAttribute` |
| `view_cart` | Cart page |
| `begin_checkout` | Checkout starts |
| `add_shipping_info` | Delivery update or submission |
| `add_payment_info` | Payment selection or confirmation |
| `purchase` | Order confirmation, excluding error or canceled orders |
| `refund` | Not sent by the module in v1. Send refunds through the Hardal API. |
| `generate_lead` | After the native PrestaShop contact form confirms a successful submission. Sends only `lead_source` set to `PrestaShop contact form`. The form exposes no `lead_id`. The module does not listen for `hardal_analytics_lead`. |
| `login` | First storefront render after `actionAuthentication` |
| `sign_up` | First storefront render after `actionCustomerAccountAdd` for a non-guest account |

Account events use `method: "PrestaShop"`. Items include `item_id`, `item_name`, `item_brand`, `item_category`, `price` and `quantity`. The ID uses the SKU/reference, then the plain combination ID, then the plain product ID. List events add `item_list_id`, `item_list_name` and a zero-based item `index`.

Purchases include `transaction_id` (order reference), `value`, `currency`, `tax`, `shipping`, `items` and, when available, `coupon` (comma-separated codes), `shipping_tier` (carrier) and `payment_type`. For all payment methods, `payment_type` uses the storefront option label at checkout and the payment label recorded on the order at purchase. Cart and purchase value covers merchandise after cart rules, excluding tax, shipping and gift wrapping.

## Known limitations

- v1 officially supports only the PrestaShop GDPR module (`psgdpr`) 1.x. Other consent tools are out of scope. Hardal does not record grants for `psgdpr` 2.x, which has no `GDPRLog`, so there a grant may apply only on the page where it is given.
- `refund` — Not sent by the module in v1. Send refunds through the Hardal API. Credit slips are created in the back office where no tracker runs.
- Login and registration require PrestaShop’s PHP session and the theme’s `displayBeforeBodyClosingTag` hook. Each successful login, including a login after logout in the same window, records a fresh one-time event. The next eligible render within ten minutes must verify the signed-in customer, shop and customer session before consuming the event. Registration takes precedence if both hooks run.
- Theme updates must pass through the native PrestaShop response data. A heart icon change alone does not confirm a wishlist addition. Checkout choices are deduplicated within the current page only.
- Items retain PrestaShop’s discounted unit prices. Cart rules and rounding differences can make the item sum differ from `value`. Rapid changes, split gift lines and overlapping delivery or payment updates can be missed or use stale totals.
- An email entered as a search term can reach the automatic `page_view` URL even when the module skips `search`. Password pages and recognized sensitive request parameters are excluded. On the confirmation page, a small inline script removes `id_cart`, `key` and `secure_key` from the address before the tracker loads, so the order key never reaches the automatic `page_view` or the next page’s referrer. Reloading the confirmation page then opens PrestaShop’s order history instead. Hardal sends no extra confirmation page view. Automatic tracking stays off on pages with credential-bearing links in the rendered HTML, except for links repeating the current receipt’s cart ID or order key on confirmation. The server cannot inspect the current URL fragment or links added later by JavaScript.
- An early same-tab product click can be lost before the list or tracker is ready. The standard tracker has no pre-load command queue. The module neither buffers clicks nor transfers them to another page.
- Delivery is best effort. Navigation, blockers or network failures can lose events, including purchases already marked as served. Reloading does not retry those purchases.
- Purge storefront and asset caches after changing the tenant, source or HTTPS tracking origin.

## Development

Build `dist/hardalanalytics.zip` with `bash scripts/build-zip.sh`. Run `bash scripts/verify.sh` with PHP 7.2.5–8.4 and Node.js 22 for lint, PHP fixtures, browser tests and ZIP validation.

## Links

- [Hardal documentation](https://docs.usehardal.com)
- [Hardal website](https://usehardal.com)
- [Report an issue](https://github.com/usehardal/prestashop-plugin/issues)
