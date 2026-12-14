(function (factory) {
  if (typeof module === 'object' && module.exports) {
    module.exports = factory(require('./hardal-cart'), require('./hardal-consent'),
      require('./hardal-delivery'), require('./hardal-catalog'));
  } else if (!window.HardalPrestashop) {
    window.HardalPrestashop = factory(window.HardalCart, window.HardalConsent,
      window.HardalDelivery, window.HardalCatalog).createBrowserApi(window);
  }
}(function (cart, identity, delivery, catalog) {
  function browserHttp(win, config, refreshed) {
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
    if (win.addEventListener) win.addEventListener('pageshow', function (event) {
      if (event.persisted) token = null;
    }, true);
    function bootstrap() {
      if (!token) {
        var pending = post(config.authUrl, { bootstrap: '1', scope_id: config.scope }).then(function (body) {
          if (!body.token) throw new Error('token');
          if (pending === token) refreshed(body);
          return body;
        }).catch(function (error) {
          if (token === pending) token = null;
          throw error;
        });
        token = pending;
      }
      return token;
    }
    if (config.authUrl) request.bootstrap = bootstrap;
    return request;

    function request(url, data, retried) {
      var current = bootstrap();
      return current.then(function (session) {
        return post(url, data, session.token);
      }).then(function (body) {
        if (!retried && body && body.error === 'token') {
          if (token === current) token = null;
          return request(url, data, true);
        }
        if (token !== current) {
          return Promise.all([current, token]).then(function (sessions) {
            return sessions[1] && sessions[0].owner === sessions[1].owner ? body : { ok: false, denied: true };
          });
        }
        return body;
      });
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
    var lastCart;
    var cartVersion = 0;
    var labels = {};
    var pending = {};
    var bridge = identity.bridge(win, options.getHrd || function () { return win.hrd; },
      function (url, data) { return http(url, data); }, schedule, options, delivery);
    var queue = delivery.createQueue({
      getHrd: bridge.tracker, schedule: schedule, maxAttempts: options.maxAttempts,
      failed: function (event) {
        if (event.receipt && event.ttl > 0 && event.until <= Date.now()) {
          schedule(function () { claim(0, event.receipt); }, delivery.SLOW_MS);
        }
        if (event.name === 'begin_checkout') checkoutStarted = false;
        if (event.extra && pending[event.name] === event.label) delete pending[event.name];
      },
      sent: function (event) {
        if (pages) pages.sent(event.name, event);
        if (event.extra) {
          labels[event.name] = event.label;
          if (pending[event.name] === event.label) delete pending[event.name];
        }
        if (event.name === 'purchase') guard.markSent(scoped(event.payload.transaction_id));
        if (event.receipt) {
          guard.markSent(scoped(event.id));
          acknowledge(event);
        }
      },
    });

    function acknowledge(event, attempts) {
      attempts = attempts || 0;
      http(config.authUrl, { received: '1', receipt: event.receipt, id: event.id }).then(function (body) {
        if (!body.ok) throw new Error('ack');
      }).catch(function () {
        if (attempts < 2) schedule(function () { acknowledge(event, attempts + 1); }, delivery.SLOW_MS);
      });
    }

    function claim(attempt, receipt) {
      if (!navigation.active()) return;
      var generation = navigation.generation();
      var started = Date.now();
      http(config.authUrl, receipt ? { resume: receipt } : {}).then(function (body) {
        if (!navigation.active() || generation !== navigation.generation()) return;
        if (body && body.error === 'token') return;
        if (!body || !body.ok) throw new Error('claim');
        (body.events || []).forEach(function (entry) {
          if (guard.alreadySent(scoped(entry.id))
              || (entry.name === 'purchase' && guard.alreadySent(scoped(entry.payload.transaction_id)))) {
            acknowledge(entry);
          } else {
            entry.until = started + entry.ttl * 1000;
            send(entry.name, entry.payload, entry);
          }
        });
        if (body.retryAfter && attempt < delivery.CLAIM_RETRIES) {
          schedule(function () { claim(attempt + 1); }, body.retryAfter * 1000);
        }
      }).catch(function () {
        if (attempt < delivery.CLAIM_RETRIES) schedule(function () { claim(attempt + 1, receipt); }, delivery.SLOW_MS);
      });
    }

    function scoped(id) { return config && config.scope ? config.scope + ':' + id : id; }

    function trackPurchase(payload, meta) {
      if (!payload || !payload.transaction_id || guard.alreadySent(scoped(payload.transaction_id))) return false;
      var duplicate = early.concat(queue.pending().filter(function (event) { return event.name === 'purchase'; })
        .map(function (event) { return event.payload; }))
        .some(function (entry) { return entry.transaction_id === payload.transaction_id; });
      if (duplicate) return false;
      if (!config) {
        if (early.length >= delivery.LIMIT) return false;
        early.push(payload);
      } else return queue.enqueue('purchase', payload, meta);
      return true;
    }

    function send(name, payload, meta) {
      meta = meta || {};
      if (name === 'purchase') return trackPurchase(payload, meta);
      if (name === 'begin_checkout') checkoutStarted = true;
      if (meta.extra) pending[name] = meta.label;
      if (pages.accept(name, payload, meta)) queue.enqueue(name, payload, meta);
      else if (meta.extra) delete pending[name];
    }

    function run(job) {
      if (job.name === 'begin_checkout') checkoutStarted = true;
      if (job.extra) pending[job.name] = job.label;
      if (job.listQuery) {
        var url = config.snapshotUrl + (config.snapshotUrl.includes('?') ? '&' : '?') + job.listQuery;
        return http(url).then(function (body) {
          if (!body || !body.ok || !body.payload || !Array.isArray(body.payload.items)) return null;
          if (job.update && !job.update(body)) return null;
          return body.payload;
        });
      }
      if (job.line) {
        return cart.requestSnapshot(config.snapshotUrl, job.line, http).then(function (payload) {
          if (job.update && !job.update()) return null;
          if (job.name === 'remove_from_cart' && job.line.fallback) return job.line.fallback;
          if (!job.list) return payload;
          return { item_list_id: job.list.item_list_id, item_list_name: job.list.item_list_name,
            items: [Object.assign({}, payload.items[0], { index: job.list.index })] };
        }).catch(function (error) {
          if (error.denied) return null;
          if (job.line.fallback) return job.line.fallback;
          throw error;
        });
      }
      var version = cartVersion;
      job.current = function () { return version === cartVersion; };
      if (lastCart && (job.extra || job.name === 'begin_checkout')) {
        job.cartId = lastCart.cartId;
        job.payload = checkoutPayload(lastCart.payload, job.extra);
      }
      return http(config.snapshotUrl, { scope: 'cart' }).then(function (body) {
        if (!body || !body.ok || !cart.isTrackablePayload(body.payload)) return null;
        if (!job.current() || !navigation.active()) return null;
        lastCart = body;
        job.cartId = body.cartId;
        var result = checkoutPayload(body.payload, job.extra);
        if (job.name === 'view_cart') delete result.coupon;
        return result;
      });
    }

    function invalidateCart() {
      lastCart = null;
      cartVersion++;
    }

    function boot(settings) {
      if (config || !settings || !settings.ready) return false;
      config = settings;
      http = options.http || browserHttp(win, config, function (session) { navigation.refresh(session); });
      pages = delivery.pageGuard(win, config);
      if (identity.loadTracker(win, config, bridge) === false) return true;
      bridge.boot(config);
      navigation = delivery.navigation(win, config, queue, run, send, claim, http.bootstrap, function (changed) {
        if (changed) {
          invalidateCart();
          checkoutStarted = false;
          labels = {};
          pending = {};
        }
        bridge.resume(changed);
      });
      win.addEventListener('pageshow', function (event) {
        if (event.persisted) invalidateCart();
      });
      navigation.resume(function () {
        if (config.page === 'order' && !checkoutStarted) navigation.start({ name: 'begin_checkout' });
      });
      (config.events || []).forEach(function (event) {
        if (event && event.payload && event.name !== 'purchase') send(event.name, event.payload);
      });
      early.splice(0).forEach(function (payload) { trackPurchase(payload); });
      if (config.page === 'cart') navigation.start({ name: 'view_cart' });
      if (config.authUrl) {
        claim(0);
        win.addEventListener('pageshow', function (event) {
          if (event.persisted) claim(0);
        });
      }
      cart.bindCart(win, config, {
        changed: invalidateCart,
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

    function checkout(name, field, label, option) {
      var key = option || label;
      if (!label || pending[name] === key || (!pending[name] && labels[name] === key)) return;
      navigation.start({ name: name, label: key, extra: { [field]: label } });
    }

    function bindStorefront() {
      var doc = win.document;
      var select = catalog.bind(win, config, http, send, navigation.start, ready, cart);
      function carrier(input) {
        if (input) checkout('add_shipping_info', 'shipping_tier', labelText(doc, input, true), input.value || input.id);
      }
      function shipping() {
        carrier(doc.querySelector('input[name^="delivery_option"]:checked'));
      }
      function payment(input) {
        input = input || doc.querySelector('input[name="payment-option"]:checked');
        if (input) checkout('add_payment_info', 'payment_type', labelText(doc, input),
          input.id || (input.dataset && input.dataset.moduleName) || input.value);
      }
      if (doc && doc.addEventListener) {
        doc.addEventListener('click', function (event) {
          if (!event || event.defaultPrevented) return;
          var target = event.target || event.srcElement;
          var link = target && target.closest && target.closest('a[data-link-action="proceed-to-checkout"]');
          var anchor = target && target.closest && target.closest('a[href]');
          if (anchor && win.prestashop && win.prestashop.urls && win.prestashop.urls.pages
              && anchor.href === win.prestashop.urls.pages.order) link = anchor;
          if (link) Promise.resolve().then(function () {
            if (!event.defaultPrevented && !checkoutStarted) navigation.start({ name: 'begin_checkout' });
          });
          else select(target);
        });
        doc.addEventListener('change', function (event) {
          var input = event.target;
          if (!input || !input.getAttribute) return;
          var name = input.getAttribute('name') || '';
          if (name.indexOf('delivery_option') === 0) carrier(input);
          if (name === 'payment-option') payment(input);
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
        ps.on('termsUpdated', function () { payment(); });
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

  function labelText(doc, input, shipping) {
    if (!input) {
      return '';
    }
    var label = input.labels && input.labels[0];
    if (!label && /^[a-zA-Z0-9_:-]+$/.test(input.id || '') && doc && typeof doc.querySelector === 'function') {
      label = doc.querySelector('label[for="' + String(input.id).replace(/"/g, '') + '"]');
    }
    if (shipping && label && label.querySelector) {
      label = label.querySelector('.carrier-name, [data-carrier-name], .delivery-option__carrier-name') || label;
    }
    var text = label && (label.textContent || label.innerText) ? (label.textContent || label.innerText) : '';
    return String(text).replace(/\s+/g, ' ').trim();
  }

  return Object.assign({ createBrowserApi, checkoutPayload }, cart, identity, delivery, catalog);
}));
