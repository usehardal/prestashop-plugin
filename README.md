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
   | Tenant ID | yes | empty |
   | Source ID | yes | empty |
   | Auto-track | page views, scroll, outbound clicks | on |
   | SPA tracking | History API and hash route changes | on |
   | Identify logged-in customers | `hrd.identify()` after consent is granted | on |

A trailing slash on the tracking domain is removed. `http://`, paths (`/collect`, `/tracker.js`), query strings, and fragments are rejected, and the form says what is missing or invalid. Nothing is printed on the storefront until the tracking domain, tenant ID, and source ID are all valid. The back office never gets the tracker tag.

Uninstall deletes every `HARDALANALYTICS_*` configuration value.

## What the storefront sends

The front office `<head>` gets one tracker tag:

```html
<script async src="https://analytics.example.com/tracker.js" data-tenant-id="..." data-source-id="..." data-auto-track="true" data-spa="true"></script>
```

`data-auto-track` and `data-spa` are `"true"` or `"false"`. The module does not set `data-consent`. With auto-track on, the tracker itself sends `page_view` (and scroll / outbound clicks). Those show up in **Engagement → Events**.

Commerce and account events call `hrd.track()` after `window.hrd.track` is a function, once each, in order.

| Event | When |
| --- | --- |
| `view_item` | Product page. `currency`, `value`, one item with `quantity: 1`. |
| `view_item_list` | Category, search, manufacturer, supplier, new products, bestsellers, and prices-drop pages. Includes `item_list_id`, `item_list_name`, and `index` on each item. |
| `select_item` | A product link is clicked in that list (including quick view). |
| `search` | Search results page, with `search_term`. |
| `add_to_cart` | PrestaShop emits `updateCart` with `reason.linkAction === "add-to-cart"`. Quantity is the quantity just added. |
| `remove_from_cart` | `updateCart` with `delete-from-cart` (Hummingbird uses the same core event). |
| `view_cart` | Cart page. |
| `begin_checkout` | Checkout (`order`) page opens. Includes `coupon` when a cart rule has a code. |
| `add_shipping_info` | The carrier changes or the delivery step is submitted (`updatedDeliveryForm` and the delivery option). `shipping_tier` is the carrier label. |
| `add_payment_info` | A payment option is selected (`payment-option` / `termsUpdated`). `payment_type` is the option label. |
| `purchase` | Order confirmation, once per order. |
| `login` | Customer logs in. `{ method: "PrestaShop" }`. |
| `sign_up` | Customer registers. `{ method: "PrestaShop" }`. Registration is not also sent as `login`. |

`value` is the items total **without shipping and tax** (discounted unit price × quantity). `purchase` also sends `tax`, `shipping` (tax-excluded shipping), and `coupon` when there is a code. `transaction_id` is the order reference.

### Item object

| Field | Source |
| --- | --- |
| `item_id` | Reference / SKU when it is non-empty, otherwise the combination id, otherwise the product id |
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

`add_to_cart` and `remove_from_cart` ask the shop for a fresh tax-excluded price (`module/hardalanalytics/snapshot`). If that request fails, the module uses a tax-excluded price already on the cart update and otherwise sends nothing.

## Purchase deduplication

A confirmation reload must not send a second `purchase`. The module records the order reference in the PrestaShop cookie and, when PHP has a session, in `$_SESSION`. The browser also writes `localStorage` and `sessionStorage` under `hardalanalytics:purchase:{transaction_id}` before the event is queued. A full-page cache can still serve the confirmation HTML; the browser keys are what stop the second send.

## Consent

The module does not ship a cookie banner. Any consent tool can call the bridge after the storefront script has loaded:

```javascript
HardalPrestashop.consent("granted");
HardalPrestashop.consent("denied");
```

The same states are accepted from:

- `window` or `document` event `cookieConsent` (`detail.accepted` true/false, or `detail: "granted"` / `"denied"`)
- `prestashop.emit("cookieConsent", ...)` and `prestashop.emit("updateConsent", ...)`

PrestaShop 8 and 9 do not include a cookie banner in core. `psgdpr` records form checkboxes; it does not emit a cookie-consent event. Point the banner you actually use at `HardalPrestashop.consent`.

The bridge waits until `hrd.consent` exists, then calls `hrd.consent("granted")` or `hrd.consent("denied")`. It also wraps later calls to `hrd.consent` so a tool that calls the tracker directly is still observed.

## Identify

**Identify logged-in customers** defaults to on. `hrd.identify(userId, traits)` runs only when `hrd.consentStatus().data.consent === "granted"`, including when consent later changes to granted.

`userId` is the PrestaShop customer id. Traits are only the non-empty values among `email`, `firstName`, `lastName`, `phone`, `city`, `state`, `zip`, and `country`. They are loaded from `module/hardalanalytics/identity`, which is `Cache-Control: private, no-store`. Guests get `{ "ok": false }` and no traits. The page HTML never contains the customer’s email or name, so a cached guest page cannot leak them.

## Remove an existing theme snippet

If the theme already contains a Hardal `<script src=".../tracker.js">` tag, remove that snippet after this module is configured. Two tags send two `page_view` events. Use this module or the theme snippet, not both.

## Verify in Hardal

1. Save a real tracking domain, tenant ID, and source ID from **Hardal → Setup**.
2. Open the storefront and view source. The `<head>` has one tracker tag. The back office has none.
3. In Hardal, open **Engagement → Events**. Confirm `page_view` (auto-track), then `view_item`, `view_item_list`, `select_item`, `search`, `add_to_cart`, `view_cart`, `begin_checkout`, `add_shipping_info`, `add_payment_info`, and `login` / `sign_up` as you walk through the shop.
4. Place a test order. **Engagement → Events** and **Commerce** show one `purchase` with the order reference, the items total as `value`, and `tax` / `shipping` beside it. Reload the confirmation page: there is still one `purchase`.

## PrestaShop 8 and 9

- Classic (PrestaShop 8 default) and Hummingbird (PrestaShop 9 default) both load the core `prestashop` event bus. `updateCart`, `updatedDeliveryForm`, `termsUpdated`, `clickQuickView`, and `updateProductList` are the same event names. The storefront script waits until `prestashop.on` exists, because theme JavaScript is not ready during `<head>`.
- Checkout is still the `order` front controller. `begin_checkout` fires when that page opens, not on every step. Carrier and payment events fire when those steps change.
- `add_to_cart` / `remove_from_cart` depend on the core `updateCart` event. A theme that never emits it will not send those two events.
- Tax-excluded prices use `Product::getPriceStatic(..., $usetax = false)`, which is still the compatibility API on PrestaShop 8 and 9.
- There is no per-shop settings screen. Values are stored with PrestaShop’s normal configuration context.

## Develop

```bash
bash scripts/verify.sh
```

That runs `php -l` on every PHP file, `php tests/run.php`, `node tests/js/events.test.js`, and `scripts/build-zip.sh`. The zip’s top folder is `hardalanalytics/`, with `index.php` guards and `LICENSE`, ready for Module Manager.

GitHub Actions runs the same script as the `validate` workflow, job `checks`, on pull requests and on pushes to `main`.

Requires PHP 8.1+ (PrestaShop 8’s minimum) and Node.js to run the JavaScript tests. No Composer install and no PrestaShop checkout are required for the unit tests.
