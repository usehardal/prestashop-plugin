/**
 * Hardal storefront events for PrestaShop 8 and 9.
 *
 * Events wait until window.hrd.track is a function, then each one is sent once,
 * in the order they were queued. Purchase reloads are suppressed with
 * localStorage and sessionStorage. This file does not call hrd.consent.
 *
 * @author    Hardal
 * @copyright 2026 Hardal
 * @license   https://www.apache.org/licenses/LICENSE-2.0 Apache-2.0
 */
(function (root, factory) {
  var api = factory();
  if (typeof module === 'object' && module.exports) {
    module.exports = api;
  }
  if (typeof window !== 'undefined') {
    window.HardalPrestashop = api.createBrowserApi(window);
  }
}(typeof globalThis !== 'undefined' ? globalThis : this, function () {
  var PURCHASE_PREFIX = 'hardalanalytics:purchase:';

  function roundMoney(amount) {
    var number = Number(amount);
    if (!isFinite(number)) {
      return 0;
    }
    var sign = number < 0 ? -1 : 1;
    return sign * Math.round((Math.abs(number) * 100) + 1e-8) / 100;
  }

  function numeric(value) {
    if (typeof value === 'number' && isFinite(value)) {
      return value;
    }
    if (typeof value === 'string' && value.trim() !== '' && isFinite(Number(value))) {
      return Number(value);
    }
    return null;
  }

  function taxExcludedUnit(product) {
    if (!product || typeof product !== 'object') {
      return null;
    }
    var keys = ['price_tax_excl', 'price_with_reduction_without_tax', 'unit_price_tax_excl'];
    var i;
    for (i = 0; i < keys.length; i += 1) {
      var value = numeric(product[keys[i]]);
      if (value !== null) {
        return value;
      }
    }
    if (product.price_wt != null && numeric(product.price) !== null) {
      return numeric(product.price);
    }
    return null;
  }

  function itemIdFromProduct(product, fallbackId) {
    var reference = String(product.reference || product.product_reference || '').trim();
    if (reference) {
      return reference;
    }
    var attribute = Number(product.id_product_attribute || product.product_attribute_id || 0);
    if (attribute > 0) {
      return String(attribute);
    }
    if (product.id_product != null && String(product.id_product) !== '') {
      return String(product.id_product);
    }
    if (product.product_id != null && String(product.product_id) !== '') {
      return String(product.product_id);
    }
    return String(fallbackId == null ? '' : fallbackId);
  }

  function buildCommercePayload(currency, items, extra) {
    if (!currency || !/^[A-Za-z]{3}$/.test(String(currency))) {
      return null;
    }
    var normalized = [];
    var value = 0;
    var i;
    for (i = 0; i < items.length; i += 1) {
      var item = items[i];
      if (!item || item.item_id == null || String(item.item_id) === '' || !item.item_name) {
        continue;
      }
      var quantity = Math.round(Number(item.quantity));
      if (!isFinite(quantity) || quantity < 1) {
        continue;
      }
      var price = roundMoney(item.price);
      value += roundMoney(price * quantity);
      var built = {
        item_id: String(item.item_id),
        item_name: String(item.item_name),
        item_brand: item.item_brand ? String(item.item_brand) : '',
        item_category: item.item_category ? String(item.item_category) : '',
      };
      var optionalKeys = ['item_category2', 'item_category3', 'item_variant', 'item_sku', 'item_url'];
      var optionalIndex;
      for (optionalIndex = 0; optionalIndex < optionalKeys.length; optionalIndex += 1) {
        var optionalKey = optionalKeys[optionalIndex];
        if (item[optionalKey]) {
          built[optionalKey] = String(item[optionalKey]);
        }
      }
      built.price = price;
      if (numeric(item.discount) !== null && numeric(item.discount) > 0) {
        built.discount = roundMoney(item.discount);
      }
      built.quantity = quantity;
      if (item.index != null && isFinite(Number(item.index))) {
        built.index = Math.round(Number(item.index));
      }
      normalized.push(built);
    }
    if (!normalized.length) {
      return null;
    }
    value = roundMoney(value);
    var code = String(currency).toUpperCase();
    if (extra && extra.transaction_id) {
      return {
        transaction_id: String(extra.transaction_id),
        value: value,
        currency: code,
        items: normalized,
      };
    }
    return {
      currency: code,
      value: value,
      items: normalized,
    };
  }

  function cartProducts(cart) {
    if (!cart) {
      return null;
    }
    if (Array.isArray(cart)) {
      return cart;
    }
    if (Array.isArray(cart.products)) {
      return cart.products;
    }
    return null;
  }

  function findCartProduct(cart, idProduct, idAttribute) {
    var products = cartProducts(cart);
    if (!products) {
      return null;
    }
    var targetAttr = Number(idAttribute || 0);
    var i;
    for (i = 0; i < products.length; i += 1) {
      var product = products[i];
      var productId = product.id_product != null ? product.id_product : product.product_id;
      if (String(productId) !== String(idProduct)) {
        continue;
      }
      var attr = product.id_product_attribute != null
        ? Number(product.id_product_attribute)
        : (product.product_attribute_id != null ? Number(product.product_attribute_id) : 0);
      if (attr === targetAttr) {
        return product;
      }
    }
    return null;
  }

  function lineAction(event) {
    if (!event || !event.reason) {
      return null;
    }
    if (event.reason.linkAction === 'add-to-cart') {
      return 'add_to_cart';
    }
    if (event.reason.linkAction === 'delete-from-cart' || event.reason.linkAction === 'remove-from-cart') {
      return 'remove_from_cart';
    }
    return null;
  }

  function copyProducts(products) {
    return products && products.map(function (line) { return Object.assign({}, line); });
  }

  function updatedProducts(event) {
    return cartProducts(event && event.resp && event.resp.cart)
      || cartProducts(event && event.reason && event.reason.cart);
  }

  function cartFailed(resp) {
    return resp && (resp.ok === false || resp.hasError || (Array.isArray(resp.errors) && resp.errors.length));
  }

  function parseLine(event, currency, expected, previous) {
    if (lineAction(event) !== expected || cartFailed(event.resp)) {
      return null;
    }
    var reason = event.reason;
    var idProduct = reason.idProduct;
    var idProductAttribute = reason.idProductAttribute || 0;
    var products = updatedProducts(event);
    var before = findCartProduct(previous, idProduct, idProductAttribute);
    var product = findCartProduct(products, idProduct, idProductAttribute);
    var adding = expected === 'add_to_cart';
    var oldQty = before ? Number(before.quantity) : 0;
    // CartController returns the resulting line total. A deleted line can be absent entirely.
    var newQty = NaN;
    if (event.resp && event.resp.quantity != null) {
      newQty = Number(event.resp.quantity);
    } else if (product) {
      newQty = Number(product.quantity);
    } else if (products || reason.linkAction === 'delete-from-cart') {
      newQty = 0;
    }
    var delta = adding ? newQty - oldQty : oldQty - newQty;
    var quantity = previous && delta > 0 ? delta : Number(reason.quantity);
    if (!(quantity > 0 && isFinite(quantity))) {
      quantity = adding && !previous && newQty > 0 && isFinite(newQty) ? newQty : 1;
    }
    quantity = Math.round(quantity);
    product = product || before;
    var fallback = null;
    if (product) {
      var unit = taxExcludedUnit(product);
      var name = product.name || product.product_name || '';
      if (unit !== null && name && currency) {
        var draft = {
          item_id: itemIdFromProduct(product, idProduct),
          item_name: name,
          price: unit,
          quantity: quantity,
          item_category: product.category_name || product.category || '',
          item_brand: product.manufacturer_name || product.brand || '',
        };
        var reference = String(product.reference || product.product_reference || '').trim();
        if (reference) {
          draft.item_sku = reference;
        }
        if (product.attributes_small) {
          draft.item_variant = String(product.attributes_small);
        }
        if (product.url) {
          draft.item_url = String(product.url);
        }
        fallback = buildCommercePayload(currency, [draft]);
      }
    }
    return {
      idProduct: idProduct,
      idProductAttribute: idProductAttribute,
      quantity: quantity,
      fallback: fallback,
    };
  }

  function parseAddedItem(event, currency) {
    return parseLine(event, currency, 'add_to_cart');
  }

  function parseRemovedItem(event, currency) {
    return parseLine(event, currency, 'remove_from_cart');
  }

  function isTrackablePayload(payload) {
    return !!(payload
      && typeof payload.currency === 'string'
      && typeof payload.value === 'number'
      && Array.isArray(payload.items)
      && payload.items.length);
  }

  function requestSnapshot(url, parsed, http) {
    var sep = url.indexOf('?') === -1 ? '?' : '&';
    var full = url + sep
      + 'id_product=' + encodeURIComponent(parsed.idProduct)
      + '&id_product_attribute=' + encodeURIComponent(parsed.idProductAttribute || 0)
      + '&quantity=' + encodeURIComponent(parsed.quantity)
      + '&ajax=1';
    return Promise.resolve(http(full)).then(function (body) {
      if (body && body.ok && isTrackablePayload(body.payload)) {
        return body.payload;
      }
      if (isTrackablePayload(body)) {
        return body;
      }
      throw new Error('snapshot');
    });
  }

  function onUpdateCart(event, config, queue, http, previous) {
    var name = lineAction(event);
    var parsed = name && parseLine(event, config && config.currency, name, previous);
    if (!name || !parsed) {
      return Promise.resolve(false);
    }
    if (config && config.snapshotUrl && typeof http === 'function') {
      return requestSnapshot(config.snapshotUrl, parsed, http).then(function (payload) {
        queue.enqueue(name, payload);
        return true;
      }).catch(function () {
        if (parsed.fallback) {
          queue.enqueue(name, parsed.fallback);
          return true;
        }
        return false;
      });
    }
    if (parsed.fallback) {
      queue.enqueue(name, parsed.fallback);
      return Promise.resolve(true);
    }
    return Promise.resolve(false);
  }

  function normalizeConsent(value) {
    if (value === 'granted' || value === 'denied') {
      return value;
    }
    if (value === true || value === 'accept' || value === 'accepted' || value === 'allow' || value === 'granted') {
      return 'granted';
    }
    if (value === false || value === 'deny' || value === 'rejected' || value === 'reject' || value === 'denied') {
      return 'denied';
    }
    if (value && typeof value === 'object') {
      if (value.consent != null) {
        return normalizeConsent(value.consent);
      }
      if (value.detail != null) {
        return normalizeConsent(value.detail);
      }
      if (value.accepted != null) {
        return value.accepted ? 'granted' : 'denied';
      }
      if (value.analytics_storage != null) {
        return normalizeConsent(value.analytics_storage);
      }
    }
    return null;
  }

  function readConsent(hrd) {
    try {
      if (!hrd || typeof hrd.consentStatus !== 'function') {
        return null;
      }
      var status = hrd.consentStatus();
      if (status && status.data && typeof status.data.consent === 'string') {
        return status.data.consent === 'granted' || status.data.consent === 'denied' ? status.data.consent : null;
      }
    } catch (error) {
      return null;
    }
    return null;
  }

  function checkoutPayload(cart, extra) {
    if (!cart || typeof cart.currency !== 'string' || typeof cart.value !== 'number' || !Array.isArray(cart.items) || !cart.items.length) {
      return null;
    }
    extra = extra || {};
    var payload = {
      currency: cart.currency,
      value: cart.value,
    };
    if (cart.coupon) {
      payload.coupon = String(cart.coupon);
    }
    if (extra.shipping_tier) {
      payload.shipping_tier = String(extra.shipping_tier);
    }
    if (extra.payment_type) {
      payload.payment_type = String(extra.payment_type);
    }
    payload.items = cart.items;
    return payload;
  }

  function selectItemPayload(listPayload, index) {
    if (!listPayload || !Array.isArray(listPayload.items) || listPayload.items[index] == null) {
      return null;
    }
    return {
      item_list_id: listPayload.item_list_id,
      item_list_name: listPayload.item_list_name,
      items: [listPayload.items[index]],
    };
  }

  function accountPayload(name) {
    if (name !== 'login' && name !== 'sign_up') {
      return null;
    }
    return { method: 'PrestaShop' };
  }

  function nonEmptyTraits(traits) {
    var clean = {};
    var keys = ['email', 'firstName', 'lastName', 'phone', 'city', 'state', 'zip', 'country'];
    var i;
    for (i = 0; i < keys.length; i += 1) {
      if (traits && traits[keys[i]]) {
        clean[keys[i]] = String(traits[keys[i]]);
      }
    }
    return clean;
  }

  function createQueue(options) {
    var getHrd = options.getHrd;
    var schedule = options.schedule || function (fn, delay) {
      return setTimeout(fn, delay || 50);
    };
    var maxAttempts = options.maxAttempts || 200;
    var items = [];
    var pumping = false;
    var attempts = 0;

    function enqueue(name, payload) {
      items.push({ name: name, payload: payload });
      if (!pumping) {
        attempts = 0;
      }
      kick();
    }

    function kick() {
      if (pumping) {
        return;
      }
      pumping = true;
      pump();
    }

    function pump() {
      var hrd = getHrd();
      if (hrd && typeof hrd.track === 'function') {
        var batch = items.slice();
        items = [];
        pumping = false;
        attempts = 0;
        var i;
        for (i = 0; i < batch.length; i += 1) {
          hrd.track(batch[i].name, batch[i].payload);
        }
        if (items.length) {
          kick();
        }
        return;
      }
      attempts += 1;
      if (attempts >= maxAttempts) {
        pumping = false;
        return;
      }
      schedule(function () {
        pumping = false;
        kick();
      }, 50);
    }

    return {
      enqueue: enqueue,
      pending: function () {
        return items.slice();
      },
    };
  }

  function storageKey(transactionId) {
    return PURCHASE_PREFIX + String(transactionId);
  }

  function createPurchaseGuard(storage) {
    function read(store, key) {
      try {
        if (!store || typeof store.getItem !== 'function') {
          return null;
        }
        return store.getItem(key);
      } catch (error) {
        return null;
      }
    }

    function write(store, key) {
      try {
        if (store && typeof store.setItem === 'function') {
          store.setItem(key, '1');
        }
      } catch (error) {
        /* private mode can reject storage writes */
      }
    }

    return {
      alreadySent: function (transactionId) {
        var key = storageKey(transactionId);
        return read(storage.localStorage, key) === '1' || read(storage.sessionStorage, key) === '1';
      },
      markSent: function (transactionId) {
        var key = storageKey(transactionId);
        write(storage.localStorage, key);
        write(storage.sessionStorage, key);
      },
    };
  }

  function bindWhenReady(win, schedule, attach) {
    var attempts = 0;

    function tryAttach() {
      if (attach()) {
        return;
      }
      attempts += 1;
      if (attempts < 80) {
        schedule(tryAttach, 50);
      }
    }

    var doc = win && win.document;
    if (doc && doc.readyState === 'loading' && typeof doc.addEventListener === 'function') {
      doc.addEventListener('DOMContentLoaded', tryAttach);
    } else {
      tryAttach();
    }
  }

  function browserHttp(url) {
    return fetch(url, {
      credentials: 'same-origin',
      headers: { Accept: 'application/json' },
    }).then(function (response) {
      if (!response.ok) {
        throw new Error('snapshot');
      }
      return response.json();
    });
  }

  function createBrowserApi(win, options) {
    options = options || {};
    var schedule = options.schedule || function (fn, delay) {
      var timer = win && typeof win.setTimeout === 'function' ? win.setTimeout.bind(win) : setTimeout;
      return timer(fn, delay || 50);
    };
    var http = options.http || browserHttp;
    var getHrd = options.getHrd || function () {
      return win.hrd;
    };
    var guard = createPurchaseGuard({
      localStorage: win.localStorage,
      sessionStorage: win.sessionStorage,
    });
    var queue = createQueue({
      getHrd: getHrd,
      schedule: schedule,
      maxAttempts: options.maxAttempts || 200,
    });
    var booted = false;
    var cartBound = false;
    var early = [];
    var sentKeys = {};
    var identifyStarted = false;
    var activeConfig = null;

    function trackPurchase(payload) {
      if (!payload || !payload.transaction_id) {
        return false;
      }
      if (guard.alreadySent(payload.transaction_id)) {
        return false;
      }
      guard.markSent(payload.transaction_id);
      if (!booted) {
        early.push(payload);
        return true;
      }
      queue.enqueue('purchase', payload);
      return true;
    }

    function boot(config) {
      if (booted || !config || !config.ready) {
        return false;
      }
      booted = true;
      var events = config.events || [];
      var i;
      for (i = 0; i < events.length; i += 1) {
        var event = events[i];
        if (!event || !event.name || !event.payload || event.name === 'purchase') {
          continue;
        }
        queue.enqueue(event.name, event.payload);
      }
      var pending = early.splice(0, early.length);
      var j;
      for (j = 0; j < pending.length; j += 1) {
        queue.enqueue('purchase', pending[j]);
      }
      activeConfig = config;
      bindCart(config);
      bindStorefront(config);
      pullAuth(config);
      whenTrackerReady(config);
      return true;
    }

    function whenTrackerReady(config) {
      var attempts = 0;
      function tick() {
        var hrd = getHrd();
        if (hrd && typeof hrd.track === 'function') {
          watchConsent(hrd);
          if (readConsent(hrd) === 'granted') {
            onGranted();
          }
          return;
        }
        attempts += 1;
        if (attempts < (options.maxAttempts || 200)) {
          schedule(tick, 50);
        }
      }
      tick();
    }

    function watchConsent(hrd) {
      if (!hrd || typeof hrd.consent !== 'function' || hrd.__hardalConsentWrapped) {
        return;
      }
      var original = hrd.consent;
      hrd.consent = function (state) {
        var result = original.apply(hrd, arguments);
        if (normalizeConsent(state) === 'granted') {
          onGranted();
        }
        return result;
      };
      hrd.__hardalConsentWrapped = true;
    }

    function onGranted() {
      var config = activeConfig;
      if (!config || !config.identify || !config.identityUrl || identifyStarted) {
        return;
      }
      var hrd = getHrd();
      if (!hrd || typeof hrd.identify !== 'function' || readConsent(hrd) !== 'granted') {
        return;
      }
      identifyStarted = true;
      Promise.resolve(http(config.identityUrl)).then(function (body) {
        var current = getHrd();
        if (!body || !body.ok || !body.userId || !current || typeof current.identify !== 'function' || readConsent(current) !== 'granted') {
          identifyStarted = false;
          return;
        }
        current.identify(String(body.userId), nonEmptyTraits(body.traits));
      }).catch(function () {
        identifyStarted = false;
      });
    }

    function consent(state) {
      var normalized = normalizeConsent(state);
      if (!normalized) {
        return false;
      }
      var attempts = 0;
      function attempt() {
        var hrd = getHrd();
        if (hrd && typeof hrd.consent === 'function') {
          hrd.consent(normalized);
          return;
        }
        attempts += 1;
        if (attempts < (options.maxAttempts || 200)) {
          schedule(attempt, 50);
        }
      }
      attempt();
      return true;
    }

    function pullAuth(config) {
      if (!config.authUrl || typeof http !== 'function') {
        return;
      }
      Promise.resolve(http(config.authUrl)).then(function (body) {
        var payload = accountPayload(body && body.event);
        if (payload) {
          queue.enqueue(body.event, payload);
        }
      }).catch(function () {});
    }

    function embeddedCart(config) {
      var events = (config && config.events) || [];
      var i;
      for (i = 0; i < events.length; i += 1) {
        if (events[i] && (events[i].name === 'begin_checkout' || events[i].name === 'view_cart') && events[i].payload) {
          return events[i].payload;
        }
      }
      return null;
    }

    function freshCart(config) {
      var embedded = embeddedCart(config);
      if (!config.snapshotUrl || typeof http !== 'function') {
        return Promise.resolve(embedded);
      }
      var sep = config.snapshotUrl.indexOf('?') === -1 ? '?' : '&';
      return Promise.resolve(http(config.snapshotUrl + sep + 'scope=cart&ajax=1')).then(function (body) {
        if (body && body.ok && isTrackablePayload(body.payload)) {
          if (body.payload.coupon == null && embedded && embedded.coupon) {
            body.payload.coupon = embedded.coupon;
          }
          return body.payload;
        }
        return embedded;
      }).catch(function () {
        return embedded;
      });
    }

    function sendCheckout(config, eventName, field, value) {
      value = String(value || '').replace(/\s+/g, ' ').trim();
      if (!value || sentKeys[eventName + ':' + value]) {
        return;
      }
      sentKeys[eventName + ':' + value] = true;
      freshCart(config).then(function (cart) {
        var extra = {};
        extra[field] = value;
        var payload = checkoutPayload(cart, extra);
        if (payload) {
          queue.enqueue(eventName, payload);
        }
      });
    }

    function listPayload(config) {
      var events = (config && config.events) || [];
      var i;
      for (i = 0; i < events.length; i += 1) {
        if (events[i] && events[i].name === 'view_item_list') {
          return events[i].payload;
        }
      }
      return null;
    }

    function bindStorefront(config) {
      function selectProduct(found) {
        if (!found || !config.list || !config.list.map) {
          return;
        }
        var index = config.list.map[found.id + ':' + found.attr];
        if (index == null) {
          index = config.list.map[found.id + ':0'];
        }
        var payload = selectItemPayload(listPayload(config), index);
        if (payload) {
          queue.enqueue('select_item', payload);
        }
      }

      var doc = win.document;
      if (doc && typeof doc.addEventListener === 'function') {
        doc.addEventListener('click', function (event) {
          if (event && !event.defaultPrevented) {
            selectProduct(productFromClick(event.target || event.srcElement, doc));
          }
        });
        doc.addEventListener('change', function (event) {
          var target = event && (event.target || event.srcElement);
          if (!target || !target.getAttribute) {
            return;
          }
          var name = target.getAttribute('name') || '';
          if (name.indexOf('delivery_option') === 0) {
            sendCheckout(config, 'add_shipping_info', 'shipping_tier', labelText(doc, target));
          }
          if (name === 'payment-option') {
            sendCheckout(config, 'add_payment_info', 'payment_type', labelText(doc, target));
          }
        });
        doc.addEventListener('cookieConsent', function (event) {
          consent(event && event.detail != null ? event.detail : event);
        });
      }
      if (win.addEventListener) {
        win.addEventListener('cookieConsent', function (event) {
          consent(event && event.detail != null ? event.detail : event);
        });
      }
      bindWhenReady(win, schedule, function () {
        var ps = win.prestashop;
        if (!ps || typeof ps.on !== 'function') {
          return false;
        }
        ps.on('updatedDeliveryForm', function () {
          sendCheckout(config, 'add_shipping_info', 'shipping_tier', checkedLabel(doc, 'input[name^="delivery_option"]:checked, input[name="delivery_option"]:checked'));
        });
        ps.on('termsUpdated', function () {
          sendCheckout(config, 'add_payment_info', 'payment_type', checkedLabel(doc, 'input[name="payment-option"]:checked'));
        });
        ps.on('cookieConsent', function (detail) {
          consent(detail);
        });
        ps.on('updateConsent', function (detail) {
          consent(detail);
        });
        ps.on('clickQuickView', function (source) {
          if (source && source.closest) {
            source = source.closest('[data-id-product]') || source;
          }
          selectProduct(productIds(source));
        });
        ps.on('updateProductList', function () {
          refreshList(config, doc);
        });
        return true;
      });
    }

    function refreshList(config, doc) {
      if (!config.list || !config.snapshotUrl || typeof http !== 'function' || !doc || typeof doc.querySelectorAll !== 'function') {
        return;
      }
      var nodes = doc.querySelectorAll('[data-id-product]');
      var seen = {};
      var ids = [];
      var i;
      for (i = 0; i < nodes.length && ids.length < 48; i += 1) {
        var id = nodes[i].getAttribute('data-id-product');
        var attr = nodes[i].getAttribute('data-id-product-attribute') || '0';
        var key = id + '-' + attr;
        if (!id || seen[key]) {
          continue;
        }
        seen[key] = true;
        ids.push(key);
      }
      if (!ids.length) {
        return;
      }
      var sep = config.snapshotUrl.indexOf('?') === -1 ? '?' : '&';
      var url = config.snapshotUrl + sep
        + 'scope=list&ajax=1'
        + '&item_list_id=' + encodeURIComponent(config.list.item_list_id || '')
        + '&item_list_name=' + encodeURIComponent(config.list.item_list_name || '')
        + '&products=' + encodeURIComponent(ids.join(','));
      Promise.resolve(http(url)).then(function (body) {
        if (body && body.ok && body.payload && Array.isArray(body.payload.items) && body.payload.items.length) {
          // item_id can be a SKU. Snapshot keys exclude products PHP could not load.
          var keys = body.productKeys || ids;
          var map = {};
          body.payload.items.forEach(function (item, position) {
            if (keys[position]) {
              map[keys[position].replace('-', ':')] = position;
            }
          });
          config.list.map = map;
          (config.events || []).forEach(function (event) {
            if (event && event.name === 'view_item_list') {
              event.payload = body.payload;
            }
          });
          queue.enqueue('view_item_list', body.payload);
        }
      }).catch(function () {});
    }

    function bindCart(config) {
      function attach() {
        if (cartBound) {
          return true;
        }
        var ps = win.prestashop;
        if (!ps || typeof ps.on !== 'function') {
          return false;
        }
        // Core can replace prestashop.cart before our listener runs.
        var previous = copyProducts(cartProducts(ps.cart));
        ps.on('updateCart', function (event) {
          onUpdateCart(event, config, queue, http, previous);
          if (!event || cartFailed(event.resp)) {
            return;
          }
          var products = updatedProducts(event);
          if (products) {
            previous = copyProducts(products);
          } else if (event.reason && event.reason.idProduct != null) {
            // Hummingbird can emit a raw fetch Response for a deletion.
            var line = findCartProduct(previous, event.reason.idProduct, event.reason.idProductAttribute);
            if (line && event.reason.linkAction === 'delete-from-cart') {
              previous.splice(previous.indexOf(line), 1);
            } else if (event.resp && event.resp.quantity != null) {
              if (!line) {
                previous = previous || [];
                line = { id_product: event.reason.idProduct, id_product_attribute: event.reason.idProductAttribute };
                previous.push(line);
              }
              line.quantity = event.resp.quantity;
            }
          }
        });
        cartBound = true;
        return true;
      }
      bindWhenReady(win, schedule, attach);
    }

    function bootFromPage() {
      var doc = win.document;
      if (!doc || typeof doc.getElementById !== 'function') {
        return false;
      }
      var node = doc.getElementById('hardalanalytics-config');
      if (!node) {
        return false;
      }
      var text = node.textContent || node.innerText || '';
      if (!text) {
        return false;
      }
      try {
        return boot(JSON.parse(text));
      } catch (error) {
        return false;
      }
    }

    if (options.autoBoot !== false && !bootFromPage() && win.document && win.document.readyState === 'loading') {
      // Listing pages render their config after the product search.
      win.document.addEventListener('DOMContentLoaded', bootFromPage, { once: true });
    }

    return {
      boot: boot,
      trackPurchase: trackPurchase,
      consent: consent,
      bootFromPage: bootFromPage,
      queue: queue,
    };
  }

  function productIds(source) {
    if (!source) {
      return null;
    }
    var data = source.dataset || source;
    var id = data.idProduct || data.id_product;
    var attr = data.idProductAttribute || data.id_product_attribute;
    if (source.getAttribute) {
      id = id || source.getAttribute('data-id-product');
      attr = attr || source.getAttribute('data-id-product-attribute');
    }
    return id ? { id: id, attr: attr || 0 } : null;
  }

  function productFromClick(node, doc) {
    var clickable = false;
    var current = node;
    while (current && current !== doc) {
      var tag = current.tagName ? String(current.tagName).toUpperCase() : '';
      // Classic may emit clickQuickView after our document listener runs.
      if (current.getAttribute && current.getAttribute('data-link-action') === 'quickview') {
        return null;
      }
      if (tag === 'A') {
        clickable = true;
      }
      var found = clickable && productIds(current);
      if (found) {
        return found;
      }
      current = current.parentNode;
    }
    return null;
  }

  function labelText(doc, input) {
    if (!input) {
      return '';
    }
    var label = null;
    if (input.id && doc && typeof doc.querySelector === 'function') {
      label = doc.querySelector('label[for="' + String(input.id).replace(/"/g, '') + '"]');
    }
    var text = label && (label.textContent || label.innerText) ? (label.textContent || label.innerText) : '';
    return String(text).replace(/\s+/g, ' ').trim();
  }

  function checkedLabel(doc, selector) {
    if (!doc || typeof doc.querySelector !== 'function') {
      return '';
    }
    return labelText(doc, doc.querySelector(selector));
  }

  return {
    roundMoney: roundMoney,
    numeric: numeric,
    taxExcludedUnit: taxExcludedUnit,
    buildCommercePayload: buildCommercePayload,
    parseAddedItem: parseAddedItem,
    parseRemovedItem: parseRemovedItem,
    lineAction: lineAction,
    onUpdateCart: onUpdateCart,
    normalizeConsent: normalizeConsent,
    readConsent: readConsent,
    checkoutPayload: checkoutPayload,
    selectItemPayload: selectItemPayload,
    accountPayload: accountPayload,
    nonEmptyTraits: nonEmptyTraits,
    createQueue: createQueue,
    createPurchaseGuard: createPurchaseGuard,
    storageKey: storageKey,
    createBrowserApi: createBrowserApi,
  };
}));
