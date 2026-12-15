const { readFileSync } = require('node:fs');
const { createHash } = require('node:crypto');
const vm = require('node:vm');
const scripts = ['cart', 'consent', 'catalog', 'events'].map(name =>
  readFileSync(__dirname + '/../../hardalanalytics/views/js/hardal-' + name + '.js', 'utf8'));
const flush = () => new Promise(resolve => setImmediate(resolve));
function deferred() {
  let resolve;
  const promise = new Promise(done => { resolve = done; });
  return { promise, resolve };
}
function events() {
  const handlers = {};
  return {
    addEventListener(name, fn) { (handlers[name] ||= []).push(fn); },
    emit(name, data = {}) { (handlers[name] || []).forEach(fn => fn(data)); },
  };
}
function element(attrs = {}) {
  return {
    attrs, dataset: {},
    getAttribute(name) { return attrs[name]; },
    setAttribute(name, value) { attrs[name] = value; },
  };
}
const product = { item_id: 'RED', item_name: 'Hat', item_brand: 'Hardal', item_category: 'Caps', price: 1.235, quantity: 1 };
const payload = { currency: 'KWD', value: product.price, items: [product] };
function cart(quantity, key = '3:7:0', cartId = 5) {
  return { ok: quantity > 0, empty: quantity === 0, cartId, keys: [key], precision: 3,
    payload: { ...payload, value: product.price * quantity, items: [{ ...product, quantity }], coupon: 'SAVE' } };
}
function location(href) {
  const { origin, pathname, search, hash } = new URL(href);
  return { href, origin, pathname, search, hash };
}
function browser(options = {}) {
  const config = {
    identify: false, identityUrl: '/identity', snapshotUrl: '/snapshot',
    scope: 'shop', moduleId: 19, page: 'index', ...options.config,
  };
  const tag = element({ 'data-tenant-id': 'tenant', 'data-source-id': 'source', 'data-auto-track': 'true', 'data-spa': 'true' });
  tag.dataset.src = 'https://analytics.example/tracker.js';
  const scriptsLoaded = [], requests = [], hits = [], identities = [], writes = [], timers = [], signals = [];
  const store = options.store || new Map();
  const state = { cart: options.cart || cart(0), status: 'unknown', nodes: [], inputs: {} };
  const doc = {
    ...events(), forms: options.forms || [], referrer: options.referrer,
    getElementById(id) { return id.endsWith('config') ? { textContent: JSON.stringify(config) } : tag; },
    querySelectorAll(selector) {
      if (selector.includes('a[href]')) return (options.links || []).filter(link =>
        selector.split(/,\s*/).includes((link.tagName || 'A').toLowerCase() + '[href]'));
      if (selector === '[data-promotion-id]') return options.promos || [];
      return state.nodes;
    },
    querySelector(selector) { return state.inputs[selector]; },
    createElement: () => element(),
    head: { appendChild(script) {
      scriptsLoaded.push(script);
      if (!options.late) load();
    } },
    set cookie(value) { writes.push(value); },
  };
  const ps = { ...events(), currency: { iso_code: 'KWD', sign: 'KD' } };
  ps.on = ps.addEventListener;
  function load() {
    const script = scriptsLoaded[0];
    state.status = script.attrs['data-consent'] || 'unknown';
    win.hrd = {
      consentStatus: () => ({ data: { consent: state.status } }),
      consent(value) {
        signals.push(value);
        if (options.signal) return Promise.resolve(options.signal(value, state)).then(result => result ?? { success: true });
        state.status = value;
        return Promise.resolve({ success: true });
      },
      identify(...args) {
        identities.push(args);
        if (options.identify) return options.identify(state);
      },
      track(name, data) { hits.push([name, JSON.parse(JSON.stringify(data))]); },
    };
    script.onload();
  }
  const win = {
    ...events(), prestashop: ps, document: doc, hardalAnalyticsConsent: options.consent,
    location: location('https://shop.example/' + (options.path || '')),
    history: { replaceState(_, title, href) { win.location = location(href); } },
    crypto: { subtle: { digest: async (_, data) => createHash('sha256').update(data).digest() } },
    performance: { getEntriesByType: () => [{ type: options.navigation || 'navigate' }] },
    setTimeout(fn, ms) { timers.push({ fn, ms }); },
    localStorage: { setItem(key) { writes.push(key); }, removeItem(key) { writes.push(key); } },
    get sessionStorage() {
      if (options.blocked) throw Error('blocked');
      return {
        getItem: name => store.get(name) || null,
        setItem(name, data) { writes.push(name); store.set(name, data); },
        removeItem(name) { writes.push(name); store.delete(name); },
      };
    },
    MutationObserver: class {
      constructor(callback) { this.callback = callback; }
      disconnect() { this.disconnected = true; }
      observe() { state.mutate = () => { if (!this.disconnected) this.callback(); }; }
    },
    IntersectionObserver: class {
      constructor(callback) { state.intersect = callback; }
      observe(node) { state.observed = node; }
      unobserve() {}
    },
    async fetch(url, init) {
      const data = Object.fromEntries(init.body);
      const route = new URL(url).pathname.split('/').pop();
      requests.push({ route, data, init, url });
      let result = options.respond && options.respond(route, data, state);
      if (!result) {
        if (data.bootstrap) result = { ok: true, token: 'session', signedIn: !!options.signedIn };
        else if (route === 'identity') result = { ok: true, userId: '7', traits: { phone: '+1 234' } };
        else if (data.scope === 'cart') result = state.cart;
        else if (data.scope === 'purchase') result = { ok: true, payload: { ...payload, transaction_id: 'REF' } };
        else if (data.scope === 'list') result = { ok: true, productKeys: ['3:7'], payload: {
          item_list_id: data.item_list_id, item_list_name: data.item_list_name, items: [{ ...product, index: 0 }],
        } };
        else result = { ok: true, payload, attribute: Number(data.id_product_attribute) || 7 };
      }
      return { ok: true, json: () => result };
    },
  };
  const context = vm.createContext({ window: win, document: doc, URL, URLSearchParams, TextEncoder });
  scripts.slice(0, -1).forEach(script => vm.runInContext(script, context));
  options.beforeEvents?.(win);
  vm.runInContext(scripts.at(-1), context);
  return { win, doc, ps, state, scriptsLoaded, requests, hits, identities, store, writes, timers, signals, load,
    consent: value => win.HardalPrestashop.consent(value),
    names: () => hits.map(hit => hit[0]),
    hide: persisted => win.emit('pagehide', { persisted }),
    show: () => win.emit('pageshow', { persisted: true }),
  };
}
module.exports = { browser, cart, product, payload, element, flush, deferred };
