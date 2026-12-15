(function (win, doc) {
  var node = doc.getElementById('hardalanalytics-config');
  var tag = doc.getElementById('hardalanalytics-tracker');
  if (!node || !tag || win.HardalPrestashop) return;
  var config = JSON.parse(node.textContent);
  if (config.page === 'password' || config.page === 'password-reset') return;
  var url = new URL(win.location.href);
  var confirmation = config.page === 'order-confirmation';
  var manualView = false;
  var cartId = confirmation && Number(url.searchParams.get('id_cart'));
  var key = confirmation && (url.searchParams.get('key') || url.searchParams.get('secure_key'));

  function sensitive(name) {
    return /(?:key|token)$|^(?:id_cart|id_customer|email|password|passwd|reset_token.*|token_.+)$/i.test(name);
  }
  function credentials(link) {
    return link.username || link.password || Array.from(link.searchParams.keys()).some(sensitive)
      || Array.from(new URLSearchParams(link.hash.slice(1).split('?').pop()).keys()).some(sensitive);
  }
  try {
    if (credentials(url)) {
      if (!confirmation) return;
      Array.from(doc.forms).forEach(function (form) {
        var action = (form.getAttribute('action') || '').trim();
        if (!action || action[0] === '#') form.setAttribute('action', new URL(action || url.href, url).href);
      });
      Array.from(url.searchParams.keys()).forEach(function (name) {
        if (sensitive(name)) url.searchParams.delete(name);
      });
      if (credentials(url)) url.hash = '';
      win.history.replaceState(win.history.state, '', url.href);
      if (credentials(new URL(win.location.href))) return;
    }
    if (doc.referrer && credentials(new URL(doc.referrer))) return;
    // Automatic click collection cannot redact credentials inside a link.
    if (Array.from(doc.querySelectorAll('a[href], area[href]')).some(function (link) {
      return credentials(new URL(link.href, url));
    })) {
      manualView = confirmation && tag.getAttribute('data-auto-track') === 'true';
      tag.setAttribute('data-auto-track', 'false');
    }
  } catch (error) { return; }

  var MAX_EVENTS = 100;
  var FAST_POLLS = 100;
  var FAST_MS = 50;
  var SLOW_MS = 2000;
  var HANDOFF_MS = 300000;
  var queue = [];
  var session;
  var currency;
  var epoch = 0;
  var active = true;
  var refreshingSession = false;
  var purchase;
  var polls = 0;
  var timer;
  var listeners = [];
  var bridge = win.HardalConsent(win, config, post, drain);
  win.HardalPrestashop = { consent: bridge.consent };

  function storage(name, value) {
    if (!bridge.granted()) return;
    try {
      var store = win.sessionStorage;
      var id = 'hardal:' + config.scope + ':' + name;
      if (value === null) store.removeItem(id);
      else if (value !== undefined) store.setItem(id, JSON.stringify(value));
      else return JSON.parse(store.getItem(id));
    } catch (error) { /* Storage may be blocked even at property access. */ }
  }

  function request(endpoint, data, token) {
    var target = new URL(endpoint, url);
    if (target.origin !== url.origin) return Promise.reject(new Error('Unexpected origin'));
    var headers = { 'X-Requested-With': 'XMLHttpRequest' };
    if (token) headers['X-Hardal-Token'] = token;
    return win.fetch(target.href, {
      method: 'POST', mode: 'same-origin', credentials: 'same-origin', redirect: 'error',
      cache: 'no-store', headers, body: new URLSearchParams(data),
    }).then(function (response) {
      if (!response.ok) throw new Error('Private request failed');
      return response.json();
    });
  }

  function post(endpoint, data) {
    var stamp = epoch;
    var version = bridge.version();
    var current = session;
    return current.then(function (user) {
      if (!active || stamp !== epoch || !user.token || (data.consent && version !== bridge.version())) return {};
      return request(endpoint, data, user.token);
    }).then(function (body) {
      if (active && stamp === epoch) {
        if (body.error === 'token' && current === session) {
          // A session change invalidates outstanding work.
          epoch++;
          queue.length = 0;
          bridge.pause();
          if (refreshingSession) return {};
          refreshingSession = true;
          session = bootstrap();
          var refreshEpoch = epoch;
          session.then(function (user) {
            if (!active || epoch !== refreshEpoch || !user.ok || !user.token) return;
            currency = user.currency;
            bridge.resume();
            sendAccount(user.accountEvent);
            bridge.insert(tag);
            restoreCart();
            catalog.restore();
          });
          return {};
        }
        if (body.ok || body.empty) refreshingSession = false;
        return body;
      }
      return {};
    });
  }
  function snapshot(data) {
    return post(config.snapshotUrl, data).catch(function () { return {}; });
  }

  function track(name, payload) {
    try { Promise.resolve(win.hrd.track(name, payload)).catch(function () {}); } catch (error) {}
  }
  function available() {
    return active && win.hrd && typeof win.hrd.track === 'function' && bridge.allowed();
  }
  function send(name, payload) {
    if (!active || !payload) return;
    if (queue.length === MAX_EVENTS) queue.shift();
    queue.push({ name, payload, version: bridge.version() });
    flushEvents();
  }

  function flushEvents() {
    while (queue.length && available()) {
      var event = queue.shift();
      if (event.version === bridge.version()) track(event.name, event.payload);
    }
  }

  function drain() {
    if (!available()) return;
    flushEvents();
    if (!bridge.granted() || !session) return;
    var version = bridge.version();
    session.then(function (user) {
      if (version !== bridge.version() || !user.signedIn || !available()) return;
      bridge.identify();
    });
  }

  function ready(callback) { listeners.push(callback); }
  function poll() {
    if (!active) return;
    if (win.prestashop && typeof win.prestashop.on === 'function') {
      listeners.splice(0).forEach(function (fn) { fn(win.prestashop); });
    }
    bridge.sync();
    timer = win.setTimeout(poll, ++polls <= FAST_POLLS ? FAST_MS : SLOW_MS);
  }

  var accountEvents = ['login', 'sign_up'];
  var sentAccounts = {};
  function sendAccount(name) {
    if (!active || !accountEvents.includes(name) || sentAccounts[name]) return false;
    sentAccounts[name] = true;
    send(name, { method: 'PrestaShop' });
    return true;
  }

  function sendLead() {
    send('generate_lead', {
      lead_id: 'lead-' + Date.now() + '-' + Math.random().toString(36).slice(2),
      lead_source: 'PrestaShop contact form'
    });
  }

  function bootstrap() {
    return request(config.snapshotUrl, { bootstrap: 1, scope_id: config.scope })
      .catch(function () { return {}; });
  }

  function fetchPurchase(marker) {
    if (!marker || storage('order:' + marker.id_cart)) return;
    purchase = marker;
    snapshot({ scope: 'purchase', id_cart: marker.id_cart, proof: marker.proof }).then(function (body) {
      if (purchase !== marker) return;
      purchase = null;
      if (!body.ok) return;
      storage('order:' + marker.id_cart, true);
      send('purchase', body.payload);
    });
  }
  function take(name) {
    var record = storage(name);
    if (!record) return;
    storage(name, null);
    if (Date.now() - record.time < HANDOFF_MS) return record.data;
  }

  var navigation = win.performance && win.performance.getEntriesByType && win.performance.getEntriesByType('navigation')[0];
  var impressions = !navigation || navigation.type === 'navigate';
  session = bootstrap();
  session.then(function (user) {
    if (!active || epoch !== 0 || !user.ok || !user.token) return;
    currency = user.currency;
    var selection = take('select');
    if (selection && selection.currency === currency) {
      queue.unshift({ name: 'select_item', payload: selection.payload, version: bridge.version(), transferred: true });
      if (queue.length > MAX_EVENTS) queue.pop();
    }
    bridge.insert(tag);
    sendAccount(user.accountEvent);
  });
  if (manualView) send('page_view', {});
  if (impressions && config.contactSent) sendLead();
  var pending = take('purchase');
  if (cartId && key && win.crypto && win.crypto.subtle) {
    var bytes = new TextEncoder().encode(config.scope + ':' + cartId + ':' + key);
    key = null;
    win.crypto.subtle.digest('SHA-256', bytes).then(function (hash) {
      var proof = Array.from(new Uint8Array(hash), function (b) { return b.toString(16).padStart(2, '0'); }).join('');
      if (active) fetchPurchase({ id_cart: cartId, proof });
    });
  } else if (pending) fetchPurchase(pending);
  ready(function (ps) {
    accountEvents.forEach(function (name) {
      ps.on(name, function (event) {
        if (event && (event.success === false || event.error)) return;
        // Consume the matching cookie marker before the next navigation.
        if (sendAccount(name)) bootstrap();
      });
    });
    if (typeof bridge.consentEvent === 'function') {
      ps.on('cookieConsent', bridge.consentEvent);
      ps.on('updateConsent', bridge.consentEvent);
    }
  });
  var restoreCart = win.HardalCart(win, config, snapshot, send, ready, storage, impressions);
  var catalog = win.HardalCatalog(win, config, snapshot, send, ready, impressions, bridge.version);
  doc.addEventListener('click', function (event) {
    if (!event.defaultPrevented) catalog.click(event.target);
  });
  win.addEventListener('pagehide', function () {
    if (win.clearTimeout) win.clearTimeout(timer);
    var select = queue.slice().reverse().find(function (event) {
      return event.name === 'select_item' && !event.transferred && event.version === bridge.version();
    });
    if (select) {
      storage('select', { time: Date.now(), data: { currency, payload: select.payload } });
    }
    if (purchase && purchase !== pending) storage('purchase', { time: Date.now(), data: purchase });
    active = false;
    epoch++;
    queue.length = 0;
    purchase = null;
  });
  win.addEventListener('pageshow', function (event) {
    if (!event.persisted) return;
    bridge.pause(true);
    var restored = epoch;
    session = bootstrap();
    session.then(function (user) {
      if (restored !== epoch || !user.ok || !user.token) return;
      active = true;
      currency = user.currency;
      bridge.resume();
      sendAccount(user.accountEvent);
      bridge.insert(tag);
      restoreCart();
      catalog.restore();
      poll();
    });
  });
  poll();
})(window, document);
