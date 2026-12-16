const { readFileSync } = require('node:fs');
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
    cart: options.cart || cart(0), moduleId: 19, page: 'index', ...options.config,
  };
  const tag = element({ 'data-tenant-id': 'tenant', 'data-source-id': 'source', 'data-auto-track': 'true', 'data-spa': 'true',
    ...(options.tagConsent ? { 'data-consent': options.tagConsent } : {}) });
  tag.src = 'https://analytics.example/tracker.js';
  const scriptsLoaded = [tag], requests = [], hits = [], identities = [], writes = [], timers = [], signals = [], beacons = [];
  const state = { cart: options.cart || cart(0), status: 'unknown', inputs: {} };
  const doc = {
    ...events(), referrer: options.referrer,
    getElementById(id) { return id.endsWith('config') ? { textContent: JSON.stringify(config) } : tag; },
    querySelectorAll(selector) {
      return selector === '[data-promotion-id]' ? options.promos || [] : [];
    },
    querySelector(selector) { return state.inputs[selector]; },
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
    state.originalConsent = win.hrd.consent;
  }
  const win = {
    ...events(), prestashop: ps, document: doc, hardalAnalyticsConsent: options.consent,
    location: location('https://shop.example/' + (options.path || '')),
    performance: { getEntriesByType: () => [{ type: options.navigation || 'navigate' }] },
    setTimeout(fn, ms) { timers.push({ fn, ms }); },
    get localStorage() { throw Error('Unexpected storage access'); },
    get sessionStorage() { throw Error('Unexpected storage access'); },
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
    async fetch(url) { requests.push(url); throw Error('Unexpected request'); },
    navigator: { sendBeacon(url) { beacons.push(url); return true; } },
  };
  if (!options.late) load();
  const context = vm.createContext({ window: win, document: doc, URL, URLSearchParams, TextEncoder });
  scripts.slice(0, -1).forEach(script => vm.runInContext(script, context));
  options.beforeEvents?.(win);
  vm.runInContext(scripts.at(-1), context);
  return { win, doc, ps, state, scriptsLoaded, requests, hits, identities, writes, timers, signals, beacons, load,
    consent: value => win.HardalPrestashop.consent(value),
    names: () => hits.map(hit => hit[0]),
    hide: persisted => win.emit('pagehide', { persisted }),
    show: () => win.emit('pageshow', { persisted: true }),
  };
}
module.exports = { browser, cart, product, payload, element, flush, deferred };
