const browser = require('./browser.cjs');
module.exports = async function ({ hardal, check, checkDeep, fakeWindow, hatEvent, viewPayload, listingConfig }) {
  await reloadChecks({ hardal, check, checkDeep, fakeWindow, viewPayload });
  await orderChecks({ hardal, check, checkDeep, fakeWindow, viewPayload });
  await themeChecks({ hardal, check, checkDeep, fakeWindow, viewPayload, hatEvent });
  const settle = () => new Promise(resolve => setImmediate(resolve));
  const tracked = [];
  const listeners = {};
  const callbacks = {};
  const win = fakeWindow();
  win.addEventListener = win.document.addEventListener = (name, fn) => {
    (callbacks[name] ||= []).push(fn);
    listeners[name] = event => callbacks[name].forEach(handler => handler(event));
  };
  win.prestashop = { cart: { products: [] }, on: win.addEventListener };
  const config = { ...listingConfig, list: { ...listingConfig.list, map: { '3:0': 0 } }, scope: 'shop', snapshotUrl: '/snapshot', currency: 'EUR' };
  let finish;
  let clicked = false;
  const pending = new Promise(resolve => { finish = resolve; });
  const api = browser(hardal, win, { http: (url, data) => {
    if (data && data.scope === 'quantities') return Promise.resolve({ ok: true, products: [] });
    if (data && data.scope === 'cart' && !clicked) return Promise.resolve({ ok: true, cartId: 1, payload: viewPayload });
    return pending;
  } });
  api.boot(config);
  await settle();
  listeners.updateCart(hatEvent('add-to-cart', 1, 1));
  listeners.updateCart(hatEvent('add-to-cart', 1, 1));
  listeners.change({ target: { labels: [{ textContent: 'Card' }], getAttribute: () => 'payment-option' } });
  await settle();
  clicked = true;
  listeners.click({ target: { tagName: 'A', dataset: { idProduct: 3 } } });
  listeners.click({ target: { closest: s => s.includes('checkout') ? {} : null } });
  await Promise.resolve();
  const restore = listeners.pageshow;
  listeners.pagehide({ persisted: true });
  const buffer = JSON.parse(win.sessionStorage.getItem('hardalanalytics:pending:shop'));
  check(buffer.entries.some(e => e.name === 'begin_checkout' && e.payload), 'checkout click transfers original snapshot');
  win.hrd = { track: (name, payload) => tracked.push([name, payload]) };
  const snapshot = async () => ({ ok: true, payload: viewPayload });
  const next = { ready: true, scope: 'shop', page: 'index', snapshotUrl: '/snapshot' };
  const second = fakeWindow();
  Object.assign(second, { localStorage: win.localStorage, sessionStorage: win.sessionStorage, hrd: win.hrd });
  browser(hardal, second, { http: snapshot }).boot(next);
  finish({ ok: true, payload: viewPayload });
  await settle();
  restore({ persisted: true });
  win._flush();
  await settle();
  for (const name of ['select_item', 'add_to_cart', 'begin_checkout']) {
    check(tracked.filter(([n]) => n === name).length === 1, name + ' survives navigation once including BFCache restore');
  }
  tracked.length = 0;
  const productWindow = fakeWindow();
  Object.assign(productWindow, { hrd: win.hrd, prestashop: { on(name, fn) { listeners[name] = fn; } } });
  productWindow.location = { hash: '#/8-size-l', search: '?group%5B1%5D=7' };
  const urls = [];
  const product = hardal.createBrowserApi(productWindow, { http: async url => {
    if (url === '/snapshot') return { ok: true, products: [] };
    urls.push(url);
    return { ok: true, payload: viewPayload, attribute: urls.length === 1 ? 8 : 9 };
  } });
  product.boot({ ready: true, page: 'product', productId: 3, snapshotUrl: '/snapshot' });
  await settle();
  listeners.updatedProduct({ id_product_attribute: 9 });
  listeners.updatedProduct({ id_product_attribute: 9 });
  await settle();
  check(urls[0].includes('attributes=8') && urls[1].includes('id_product_attribute=9'), 'hash selection precedes query and updates use combination id');
  checkDeep(tracked.map(([n]) => n), ['view_item', 'view_item'], 'duplicate combination updates collapse');
  tracked.length = 0;
  listeners.addToWishlist({ idProduct: 3, success: true });
  listeners.addToWishlist({ idProduct: 3, success: false });
  await settle();
  checkDeep(tracked, [['add_to_wishlist', viewPayload]], 'wishlist success uses a priced snapshot');
  tracked.length = 0;
  win.location = { search: '?group%5B2%5D=11' };
  hardal.createBrowserApi(win, { http: async url => { urls.push(url); return snapshot(); } })
    .boot({ ready: true, page: 'product', productId: 3, snapshotUrl: '/snapshot' });
  await settle();
  check(urls.pop().includes('attributes=11'), 'query groups resolve without a hash');
  const stale = fakeWindow();
  let resolveIdentity;
  const identities = [];
  stale.hrd = {
    track() {}, consent(state) { this.state = state; }, state: 'granted',
    consentStatus() { return { data: { consent: this.state } }; },
    identify(id) { identities.push(id); },
  };
  const bridge = hardal.createBrowserApi(stale, { http: () => new Promise(resolve => { resolveIdentity = resolve; }) });
  bridge.boot({ ready: true, identify: true, identityUrl: '/identity' });
  const old = resolveIdentity;
  bridge.consent('denied');
  bridge.consent('granted');
  old({ ok: true, userId: 'old' });
  resolveIdentity({ ok: true, userId: 'new' });
  await settle();
  checkDeep(identities, ['new'], 'revocation invalidates in-flight identity across regrant');
};

async function reloadChecks({ hardal, check, checkDeep, fakeWindow, viewPayload }) {
  const win = fakeWindow();
  const log = [];
  const handlers = {};
  win.hrd = { track(name, payload) { log.push([name, payload]); } };
  win.addEventListener = win.document.addEventListener = (name, fn) => { handlers[name] = fn; };
  win.prestashop = { on: win.addEventListener };
  win.location = { search: '?s=red%20hat' };
  let type = 'navigate';
  win.performance = { getEntriesByType() { return [{ type }]; } };
  const base = { ready: true, scope: 'A', snapshotUrl: '/snapshot' };
  const settle = () => new Promise(resolve => setImmediate(resolve));
  const http = async () => ({ ok: true, payload: viewPayload });
  function page(name, extra) {
    hardal.createBrowserApi(win, { http }).boot({ ...base, page: name, ...extra });
  }
  page('search');
  type = 'reload';
  page('search');
  checkDeep(log, [['search', { search_term: 'red hat' }]], 'reload does not duplicate search');
  type = 'navigate';
  page('cart');
  await settle();
  handlers.click({ target: { closest: s => s.includes('checkout') ? {} : null } });
  await settle();
  page('order');
  await settle();
  type = 'reload';
  page('order');
  await settle();
  check(log.filter(([name]) => name === 'begin_checkout').length === 1, 'completed checkout click deduplicates arrival and reload');
  type = 'navigate';
  log.length = 0;
  const link = { dataset: { idProduct: 3 } };
  win.document.querySelectorAll = () => [link];
  page('category', { list: { item_list_id: 'category-1', item_list_name: 'Accessories' } });
  await settle();
  handlers.updateProductList();
  handlers.updateProductList();
  await settle();
  check(log.length === 1 && log[0][0] === 'view_item_list', 'identical listing renders are suppressed');
  log.length = 0;
  const posted = [];
  win.fetch = async (url, request) => {
    posted.push(request);
    let body = { ok: true, payload: viewPayload };
    if (request.body.get('bootstrap')) body = { token: 'fixture' };
    else if (url === '/auth' && !request.body.get('received')) body = { ok: true, events: [
      { name: 'refund', payload: { transaction_id: 'A', currency: 'EUR', value: 3 }, id: 'refund', receipt: 'r', ttl: 58 },
      { name: 'add_to_wishlist', payload: viewPayload, id: 'wish', receipt: 'w', ttl: 58 },
    ] };
    return { ok: true, json: async () => body };
  };
  hardal.createBrowserApi(win).boot({ ...base, authUrl: '/auth' });
  await settle();
  check(posted.length === 5 && posted[2].body.get('scope') === 'quantities' && posted.slice(3).every(r => r.keepalive && r.body.get('receipt')) && posted.every(r => r.method === 'POST' && r.mode === 'same-origin' && r.cache === 'no-store')
    && posted.slice(1).every(r => r.headers['X-Hardal-Token'] === 'fixture'), 'private requests share a scoped bootstrap token');
  checkDeep(log.map(([name]) => name), ['refund', 'add_to_wishlist'], 'credit slip and confirmed native wishlist reach tracker');
}

async function themeChecks({ hardal, check, checkDeep, fakeWindow, viewPayload, hatEvent }) {
  const win = fakeWindow();
  const handlers = {};
  const tracked = [];
  win.hrd = { track: (name, payload) => tracked.push([name, payload]) };
  win.document.addEventListener = (name, fn) => { handlers[name] = fn; };
  const offer = { dataset: { promotionId: 'summer', creativeSlot: 'hero' } };
  win.document.querySelectorAll = s => s.includes('promotion') ? [offer] : [];
  let visible;
  win.IntersectionObserver = class {
    constructor(fn) { visible = fn; }
    observe() {}
    unobserve() {}
  };
  win.prestashop = { on: win.document.addEventListener, currency: { iso_code: 'KWD' },
    cart: hatEvent('add-to-cart', 1, 1).reason.cart };
  const requests = [];
  const http = async (url, data) => {
    if (data && data.scope === 'quantities') return { ok: true, products: [{ id_product: 3, quantity: 1 }] };
    requests.push(url);
    if (url.includes('quantity=')) throw new Error('offline');
    return { ok: true, payload: viewPayload };
  };
  http.bootstrap = async () => ({ owner: 'shop', currency: 'KWD', precision: 3 });
  hardal.createBrowserApi(win, { http }).boot({ ready: true, snapshotUrl: '/snapshot' });
  if (visible) {
    visible([{ isIntersecting: false, target: offer }]);
    visible([{ isIntersecting: true, target: offer }]);
    visible([{ isIntersecting: true, target: offer }]);
  }
  handlers.click({ target: { closest: s => s.includes('promotion') ? offer : null } });
  const promotion = { promotion_id: 'summer', creative_slot: 'hero' };
  checkDeep(tracked, [['view_promotion', promotion], ['select_promotion', promotion]], 'visible offer and selection use documented fields once');
  tracked.length = 0;
  const cart = hatEvent('add-to-cart', 1, 2).reason.cart;
  const event = { reason: { upUrl: '/cart?up=1' },
    resp: { success: true, id_product: 3, id_product_attribute: 0, quantity: 2, cart } };
  cart.products[0].price_with_reduction_without_tax = 1.234;
  handlers.updateCart(event);
  handlers.updateCart(event);
  await new Promise(resolve => setImmediate(resolve));
  check(tracked.length === 1 && tracked[0][1].value === 1.234, 'quantity change uses live currency precision on offline fallback');
  check(requests[0].includes('price_quantity=2'), 'tier price uses resulting quantity');
  tracked.length = 0;
  const input = { labels: [{ textContent: 'Next day' }], getAttribute: () => 'delivery_option[1]' };
  win.document.querySelector = () => input;
  handlers.change({ target: input });
  handlers.updatedDeliveryForm();
  await new Promise(resolve => setImmediate(resolve));
  check(tracked.length === 1 && tracked[0][1].shipping_tier === 'Next day', 'duplicate delivery signals use one carrier label');
}

async function orderChecks({ hardal, check, checkDeep, fakeWindow, viewPayload }) {
  const win = fakeWindow();
  const settle = () => new Promise(resolve => setImmediate(resolve));
  const tracked = [];
  const ack = [];
  const config = { ready: true, scope: 'A', page: 'order-confirmation', authUrl: '/auth' };
  const record = { name: 'purchase', id: 'id', receipt: 'opaque', ttl: 58,
    payload: { ...viewPayload, transaction_id: 'ORDER' } };
  const http = async (url, params) => {
    if (params.received === '1') {
      ack.push(params.receipt);
      return { ok: ack.length > 1 };
    }
    return { ok: true, events: [record] };
  };
  hardal.createBrowserApi(win, { http }).boot(config);
  await settle();
  check(!ack.length, 'purchase is not acknowledged before tracker handoff');
  win.hrd = { track: name => tracked.push(name) };
  win._flush();
  await settle();
  checkDeep(ack, ['opaque'], 'acknowledgement is bound to the delivered receipt');
  win._flush();
  await settle();
  win._flush();
  await settle();
  checkDeep(ack, ['opaque', 'opaque'], 'lost acknowledgement retries once through success');
  checkDeep(tracked, ['purchase'], 'ack retry does not resubmit');
  hardal.createBrowserApi(win, { http }).boot(config);
  await settle();
  checkDeep(tracked, ['purchase'], 'private purchase refresh is suppressed');
  hardal.createBrowserApi(win, { http }).boot({ ...config, scope: 'B' });
  await settle();
  checkDeep(tracked, ['purchase', 'purchase'], 'purchase guard is isolated by shop and source');

  const bus = {};
  const results = [];
  const list = { products: ['1-0'] };
  const impressions = [];
  win.hrd.track = (name, data) => impressions.push([name, data.items[0].item_id, data.items[0].index]);
  win.prestashop = { on(name, fn) { bus[name] = fn; } };
  let id = 1;
  win.document.querySelectorAll = () => id ? [{ dataset: { idProduct: id } }] : [];
  hardal.createBrowserApi(win, { http: url => url === '/snapshot' ? Promise.resolve({ ok: true, products: [] }) : new Promise(resolve => results.push(resolve)) })
    .boot({ ready: true, list, snapshotUrl: '/snapshot' });
  id = 2;
  bus.updateProductList();
  results[1]({ ok: true, payload: { items: [{ item_id: '2', index: 2 }] } });
  results[0]({ ok: true, payload: { items: [{ item_id: '1' }] } });
  await settle();
  checkDeep(list.map, { '2:0': 0 }, 'selection uses compact payload offset');
  bus.clickQuickView({ idProduct: 2 });
  checkDeep(impressions, [['view_item_list', '2', 2], ['select_item', '2', 2]], 'only newest listing and original position selected');
  id = 0;
  bus.updateProductList();
  bus.updateProductList();
  check(results.length === 2 && !Object.keys(list.map).length, 'repeated empty listings stay empty');
}
