(function (factory) {
  if (typeof module === 'object' && module.exports) {
    module.exports = factory(require('./hardal-cart'), require('./hardal-consent'),
      require('./hardal-delivery'), require('./hardal-catalog'));
  } else if (!window.HardalPrestashop) {
    window.HardalPrestashop = factory(window.HardalCart, window.HardalConsent,
      window.HardalDelivery, window.HardalCatalog).createBrowserApi(window);
  }
}(function (cart, identity, delivery, catalog) {
  function browserHttp(win, config) {
    var token;
    function post(url, data, csrf) {
      var timeout = typeof AbortSignal !== 'undefined' && AbortSignal.timeout;
      var requestTimeoutMs = 10000;
      return win.fetch(url, {
        signal: timeout ? AbortSignal.timeout(requestTimeoutMs) : undefined,
        method: 'POST', mode: 'same-origin', credentials: 'same-origin',
        cache: 'no-store', keepalive: !!(data && data.received === '1'), redirect: 'error', referrerPolicy: 'no-referrer',
        headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest',
          'X-Hardal-Token': csrf || '' },
        body: new URLSearchParams(data || {}),
      }).then(function (response) {
        if (!response.ok) throw new Error('snapshot');
        return response.json();
      });
    }
    return function (url, data) {
      if (!token) {
        token = post(config.authUrl, { bootstrap: '1', scope_id: config.scope }).then(function (body) {
          if (!body.token) throw new Error('token');
          return body.token;
        }).catch(function (error) { token = null; throw error; });
      }
      return token.then(function (csrf) { return post(url, data, csrf); });
    };
  }

  function bindWhenReady(win, schedule, attach) {
    var attempts = 0;
    function bind() {
      if (!attach()) schedule(bind, ++attempts < delivery.FAST_ATTEMPTS ? delivery.FAST_MS : delivery.SLOW_MS);
    }
    if (win.document && win.document.readyState === 'loading') win.document.addEventListener('DOMContentLoaded', bind);
    else bind();
  }

  function createBrowserApi(win, options) {
    options = options || {};
    var schedule = options.schedule || win.setTimeout.bind(win);
    var guard = delivery.createPurchaseGuard(win);
    var config;
    var http;
    var navigation;
    var early = [];
    var pages;
    var checkoutStarted = false;
    var labels = {};
    var bridge = identity.bridge(win, options.getHrd || function () { return win.hrd; },
      function (url, data) { return http(url, data); }, schedule, options, delivery);
    var queue = delivery.createQueue({
      getHrd: bridge.tracker, schedule: schedule, maxAttempts: options.maxAttempts,
      sent: function (event) {
        if (pages) pages.sent(event.name);
        if (event.name === 'purchase') {
          guard.markSent(scoped(event.payload.transaction_id));
          if (config.page === 'order-confirmation') purchaseRequest(event.payload.transaction_id);
        }
      },
    });

    function scoped(id) { return config && config.scope ? config.scope + ':' + id : id; }

    function trackPurchase(payload) {
      if (!payload || !payload.transaction_id || guard.alreadySent(scoped(payload.transaction_id))) return false;
      var duplicate = early.concat(queue.pending().map(function (event) { return event.payload; }))
        .some(function (entry) { return entry.transaction_id === payload.transaction_id; });
      if (duplicate) return false;
      if (!config) {
        if (early.length >= delivery.LIMIT) return false;
        early.push(payload);
      } else queue.enqueue('purchase', payload);
      return true;
    }

    function purchaseRequest(ack) {
      var params = new URLSearchParams(win.location.search);
      http(config.snapshotUrl, {
        scope: 'purchase', cart_id: params.get('id_cart') || '', order_key: params.get('key') || '',
        received: ack ? '1' : '0', transaction_id: ack || '',
      }).then(function (body) {
        if (!ack && body && body.ok) trackPurchase(body.payload);
      }).catch(function () {});
    }

    function send(name, payload) {
      if (name === 'purchase') return trackPurchase(payload);
      if (name === 'begin_checkout') checkoutStarted = true;
      if (pages.accept(name, payload)) queue.enqueue(name, payload);
    }

    function run(job) {
      if (job.name === 'begin_checkout') checkoutStarted = true;
      if (job.line) {
        return cart.requestSnapshot(config.snapshotUrl, job.line, http).then(function (payload) {
          if (!job.list) return payload;
          return { item_list_id: job.list.item_list_id, item_list_name: job.list.item_list_name,
            items: [Object.assign({}, payload.items[0], { index: job.list.index })] };
        }).catch(function () { return job.line.fallback; });
      }
      return http(config.snapshotUrl, { scope: 'cart' }).then(function (body) {
        if (!body || !body.ok || !cart.isTrackablePayload(body.payload)) return null;
        var result = cart.checkoutPayload(body.payload, job.extra);
        if (job.name === 'view_cart') delete result.coupon;
        return result;
      });
    }

    function boot(settings) {
      if (config || !settings || !settings.ready) return false;
      config = settings;
      http = options.http || browserHttp(win, config);
      pages = delivery.pageGuard(win, config);
      checkoutStarted = pages.arrival;
      bridge.boot(config);
      navigation = delivery.navigation(win, config, queue, run, send);
      navigation.resume();
      (config.events || []).forEach(function (event) {
        if (event && event.payload && event.name !== 'purchase') send(event.name, event.payload);
      });
      early.splice(0).forEach(trackPurchase);
      if (config.page === 'order-confirmation') purchaseRequest(false);
      if (config.page === 'order' && !checkoutStarted) navigation.start({ name: 'begin_checkout' });
      if (config.page === 'cart') navigation.start({ name: 'view_cart' });
      if (config.authUrl) {
        http(config.authUrl).then(function (body) {
          var payload = identity.accountPayload(body && body.event);
          if (payload) send(body.event, payload);
          if (body && Array.isArray(body.wishlist)) body.wishlist.forEach(function (pair) {
            navigation.start({ name: 'add_to_wishlist', line: {
              idProduct: pair[0], idProductAttribute: pair[1], quantity: 1,
            } });
          });
          if (body && Array.isArray(body.refunds)) body.refunds.forEach(function (refund) {
            send('refund', refund);
          });
        }).catch(function () {});
      }
      cart.bindCart(win, config, {
        line: function (name, parsed) { return navigation.start({ name: name, line: parsed }); },
      }, http, bindWhenReady, schedule);
      bindStorefront();
      return true;
    }

    function ready(callback) {
      bindWhenReady(win, schedule, function () {
        if (!win.prestashop || typeof win.prestashop.on !== 'function') return false;
        callback(win.prestashop);
        return true;
      });
    }

    function checkout(name, field, label) {
      if (!label || labels[name] === label) return;
      labels[name] = label;
      navigation.start({ name: name, extra: { [field]: label } });
    }

    function bindStorefront() {
      var doc = win.document;
      var select = catalog.bind(win, config, http, send, navigation.start, ready, cart);
      function shipping() {
        checkout('add_shipping_info', 'shipping_tier', checkedLabel(doc, 'input[name^="delivery_option"]:checked'));
      }
      function payment() {
        checkout('add_payment_info', 'payment_type', checkedLabel(doc, 'input[name="payment-option"]:checked'));
      }
      if (doc && doc.addEventListener) {
        doc.addEventListener('click', function (event) {
          if (!event || event.defaultPrevented) return;
          var target = event.target || event.srcElement;
          var link = target && target.closest && target.closest('a[data-link-action="proceed-to-checkout"], .checkout a, .cart-detailed-actions a');
          var anchor = target && target.closest && target.closest('a[href]');
          if (anchor && win.prestashop && win.prestashop.urls && win.prestashop.urls.pages
              && anchor.href === win.prestashop.urls.pages.order) link = anchor;
          if (link && !checkoutStarted) navigation.start({ name: 'begin_checkout' });
          else select(target);
        }, true);
        doc.addEventListener('change', function (event) {
          var input = event.target;
          if (!input || !input.getAttribute) return;
          var name = input.getAttribute('name') || '';
          if (name.indexOf('delivery_option') === 0) checkout('add_shipping_info', 'shipping_tier', labelText(doc, input));
          if (name === 'payment-option') checkout('add_payment_info', 'payment_type', labelText(doc, input));
        });
        doc.addEventListener('submit', function (event) {
          if (event.target.id === 'js-delivery') shipping();
          if (event.target.closest && event.target.closest('#payment-confirmation, #checkout-payment-step')) payment();
        }, true);
      }
      ready(function (ps) {
        ps.on('cookieConsent', bridge.consent);
        ps.on('updateConsent', bridge.consent);
        ps.on('updatedDeliveryForm', shipping);
        ps.on('termsUpdated', payment);
      });
    }

    function bootFromPage() {
      var node = win.document && win.document.getElementById('hardalanalytics-config');
      if (!node) return false;
      var settings;
      try { settings = JSON.parse(node.textContent || node.innerText); } catch (error) { return false; }
      return boot(settings);
    }

    if (options.autoBoot !== false && !bootFromPage() && win.document && win.document.readyState === 'loading') {
      win.document.addEventListener('DOMContentLoaded', bootFromPage, { once: true });
    }
    return { boot, trackPurchase, consent: bridge.consent, bootFromPage, queue };
  }

  function labelText(doc, input) {
    if (!input) {
      return '';
    }
    var label = input.labels && input.labels[0];
    if (!label && /^[a-zA-Z0-9_:-]+$/.test(input.id || '') && doc && typeof doc.querySelector === 'function') {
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

  return Object.assign({ createBrowserApi }, cart, identity, delivery, catalog);
}));
