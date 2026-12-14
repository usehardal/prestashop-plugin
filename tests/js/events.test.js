const assert = require('node:assert/strict');
const hardal = require('../../hardalanalytics/views/js/hardal-events.js');

let passed = 0;
let failed = 0;

function check(condition, name) {
  if (condition) {
    passed += 1;
    console.log('PASS ' + name);
    return;
  }
  failed += 1;
  console.log('FAIL ' + name);
}

function checkDeep(actual, expected, name) {
  try {
    assert.deepEqual(actual, expected);
    check(true, name);
  } catch (error) {
    check(false, name + '\n' + error.message);
  }
}

function memoryStorage(seed) {
  const data = Object.assign({}, seed || {});
  return {
    getItem(key) {
      return Object.prototype.hasOwnProperty.call(data, key) ? data[key] : null;
    },
    removeItem(key) { delete data[key]; },
    setItem(key, value) {
      data[key] = String(value);
    },
  };
}

function fakeWindow() {
  const timers = [];
  return {
    hrd: null,
    prestashop: null,
    document: {
      readyState: 'complete',
      getElementById() {
        return null;
      },
      addEventListener() {},
      querySelector() {
        return null;
      },
      querySelectorAll() {
        return [];
      },
    },
    localStorage: memoryStorage(),
    sessionStorage: memoryStorage(),
    setTimeout(fn) {
      timers.push(fn);
      return timers.length;
    },
    addEventListener() {},
    _timers: timers,
    _flush() {
      const queued = timers.splice(0, timers.length);
      queued.forEach((fn) => fn());
    },
  };
}

function hatEvent(linkAction, quantity, lineQuantity) {
  return {
    reason: {
      linkAction,
      quantity,
      idProduct: 3,
      idProductAttribute: 0,
      cart: {
        products: [{
          id_product: 3,
          id_product_attribute: 0,
          name: 'Hat',
          reference: 'SKU-3',
          quantity: lineQuantity,
          price_with_reduction_without_tax: 10,
          price_wt: 12,
          price_amount: 12,
          category_name: 'Accessories',
          manufacturer_name: 'Hardal',
        }],
      },
    },
    resp: { quantity: lineQuantity },
  };
}

async function main() {
  console.log('\n# javascript events');

  const calls = [];
  let hrd = null;
  const timers = [];
  const queue = hardal.createQueue({
    getHrd: () => hrd,
    schedule: (fn) => timers.push(fn),
    maxAttempts: 3,
  });
  queue.enqueue('view_item', { currency: 'EUR', value: 10, items: [{ item_id: 'SKU-3' }] });
  queue.enqueue('add_to_cart', { currency: 'EUR', value: 20, items: [{ item_id: 'SKU-3' }] });
  check(calls.length === 0, 'events wait until hrd.track is a function');
  hrd = {};
  timers.shift()();
  check(calls.length === 0, 'an hrd object without track does not send');
  hrd = {
    track(name, payload) {
      calls.push([name, payload.value]);
    },
  };
  timers.shift()();
  checkDeep(calls, [['view_item', 10], ['add_to_cart', 20]], 'queued events are sent once, in order');
  timers.splice(0, timers.length).forEach((fn) => fn());
  check(calls.length === 2, 'a later pump does not send the events again');

  const local = memoryStorage();
  const session = memoryStorage();
  const guard = hardal.createPurchaseGuard({ localStorage: local, sessionStorage: session });
  check(guard.alreadySent('XKBKNABJK') === false, 'a new transaction has not been sent');
  guard.markSent('XKBKNABJK');
  check(local.getItem(hardal.storageKey('XKBKNABJK')) === '1', 'purchase is stored in localStorage');
  check(session.getItem(hardal.storageKey('XKBKNABJK')) === '1', 'purchase is stored in sessionStorage');
  for (let i = 0; i < hardal.LIMIT; ++i) guard.markSent('entry-' + i);
  check(!guard.alreadySent('XKBKNABJK') && guard.alreadySent('entry-99'), 'persistent receipt history is bounded');
  const sessionOnly = hardal.createPurchaseGuard({
    localStorage: memoryStorage(),
    sessionStorage: memoryStorage({ [hardal.storageKey('ORD-2')]: '1' }),
  });
  check(sessionOnly.alreadySent('ORD-2') === true, 'sessionStorage alone blocks a reload');
  const localOnly = hardal.createPurchaseGuard({
    localStorage: memoryStorage({ [hardal.storageKey('ORD-3')]: '1' }),
    sessionStorage: memoryStorage(),
  });
  check(localOnly.alreadySent('ORD-3') === true, 'localStorage alone blocks a cached reload');

  const added = hardal.parseAddedItem(hatEvent('add-to-cart', 3, 5), 'EUR');
  check(added.quantity === 3, 'add_to_cart quantity is the quantity just added');
  check(added.fallback.value === 30, 'add_to_cart value excludes tax');
  check(added.fallback.items[0].price === 10, 'add_to_cart price is tax-excluded');
  check(added.fallback.items[0].item_sku === 'SKU-3', 'add_to_cart keeps the reference as item_sku');
  check(hardal.parseAddedItem(hatEvent('delete-from-cart', 1, 1), 'EUR') === null, 'a removal is not an add_to_cart');
  const removed = hardal.parseRemovedItem(hatEvent('delete-from-cart', 1, 0), 'EUR');
  check(removed && removed.fallback.value === 10, 'remove_from_cart uses the tax-excluded price');
  check(hardal.taxExcludedUnit({ price: '€12.00', price_amount: 12 }) === null, 'a formatted price is not treated as tax-excluded');
  check(hardal.itemIdFromProduct === undefined, 'item id helper stays internal');

  const cartShop = fakeWindow();
  const requests = [];
  let updateCart;
  cartShop.prestashop = {
    cart: hatEvent('add-to-cart', 2, 2).reason.cart,
    on(name, fn) { if (name === 'updateCart') updateCart = fn; },
  };
  hardal.createBrowserApi(cartShop, {
    autoBoot: false,
    http: async (url, data) => {
      if (data && data.scope === 'quantities') return { ok: true, products: [{ id_product: 3, quantity: 2 }] };
      const quantity = Number(new URL(url).searchParams.get('quantity'));
      requests.push(quantity);
      return { currency: 'EUR', value: 10 * quantity, items: [{ quantity }] };
    },
  }).boot({ ready: true, currency: 'EUR', snapshotUrl: 'https://shop.example/snapshot', events: [] });
  await new Promise(resolve => setImmediate(resolve));
  const add = hatEvent('add-to-cart', 1, 3);
  delete add.reason.quantity;
  cartShop.prestashop.cart = add.reason.cart;
  updateCart(add);
  checkDeep(requests, [1], 'adding one to two sends one to the snapshot');
  const deletion = { linkAction: 'delete-from-cart', idProduct: 3 };
  updateCart({ reason: deletion, resp: { quantity: 0, cart: { products: [] } } });
  checkDeep(requests, [1, 3], 'deleting the line sends all three removed units');
  updateCart({ reason: { linkAction: 'add-to-cart', idProduct: 3 }, resp: { quantity: 4 } });
  updateCart({ reason: deletion, resp: { ok: true } });
  checkDeep(requests, [1, 3, 4, 4], 'first add and Hummingbird deletion without a response cart use four units');

  const queued = [];
  const lineQueue = { enqueue(name, payload) { queued.push({ name, payload }); } };
  await hardal.onUpdateCart(hatEvent('add-to-cart', 2, 5), {
    currency: 'EUR',
    snapshotUrl: 'https://shop.example/snapshot?ajax=1',
  }, lineQueue, async () => ({
    ok: true,
    payload: {
      currency: 'EUR',
      value: 16,
      items: [{ item_id: 'SKU-3', item_name: 'Hat', item_brand: 'Hardal', item_category: 'Accessories', price: 8, quantity: 2 }],
    },
  }));
  check(queued[0].name === 'add_to_cart' && queued[0].payload.value === 16, 'the server snapshot wins over a taxed cart price');

  queued.length = 0;
  await hardal.onUpdateCart(hatEvent('add-to-cart', 2, 5), {
    currency: 'EUR',
    snapshotUrl: 'https://shop.example/snapshot?ajax=1',
  }, lineQueue, async () => {
    throw new Error('down');
  });
  check(queued[0].payload.value === 20, 'a failed snapshot falls back to the tax-excluded cart price');

  queued.length = 0;
  await hardal.onUpdateCart(hatEvent('add-to-cart', 1, 1), {
    currency: 'EUR', snapshotUrl: '/snapshot',
  }, lineQueue, async () => ({ ok: false, denied: true }));
  check(!queued.length, 'price denial prevents fallback to cached numeric price');

  const formatted = hatEvent('add-to-cart', 1, 1);
  delete formatted.reason.cart.products[0].price_with_reduction_without_tax;
  formatted.reason.cart.products[0].price = '€12.00';
  queued.length = 0;
  const skipped = await hardal.onUpdateCart(formatted, {
    currency: 'EUR',
    snapshotUrl: 'https://shop.example/snapshot?ajax=1',
  }, lineQueue, async () => {
    throw new Error('down');
  });
  check(skipped === false && queued.length === 0, 'without a tax-excluded price, nothing is sent');

  await hardal.onUpdateCart(hatEvent('delete-from-cart', 1, 1), {
    currency: 'EUR',
  }, lineQueue, async () => {
    throw new Error('unused');
  });
  check(queued[0].name === 'remove_from_cart', 'delete-from-cart queues remove_from_cart');

  const purchaseCalls = [];
  const win = fakeWindow();
  const api = hardal.createBrowserApi(win, {
    autoBoot: false,
    maxAttempts: 5,
    getHrd: () => win.hrd,
    schedule: (fn) => win._timers.push(fn),
    http: async (url) => {
      if (String(url).indexOf('authevent') !== -1) {
        return { ok: true, events: [{ name: 'login', id: 'login1', receipt: 'claim', ttl: 58, payload: { method: 'PrestaShop' } }] };
      }
      if (String(url).indexOf('identity') !== -1) {
        return { ok: true, userId: '7', traits: { email: 'alex@example.com', firstName: 'Alex', phone: '' } };
      }
      return { ok: false };
    },
  });
  const viewPayload = { currency: 'EUR', value: 10, items: [{ item_id: 'SKU-3', item_name: 'Hat', price: 10, quantity: 1 }] };
  const purchasePayload = {
    transaction_id: 'XKBKNABJK',
    value: 20,
    currency: 'EUR',
    tax: 4,
    shipping: 5,
    items: viewPayload.items,
  };
  api.boot({
    ready: true,
    currency: 'EUR',
    snapshotUrl: '',
    authUrl: 'https://shop.example/authevent',
    identityUrl: 'https://shop.example/identity',
    identify: true,
    events: [{ name: 'view_item', payload: viewPayload }],
  });
  check(purchaseCalls.length === 0, 'boot does not send before the tracker exists');
  check(api.trackPurchase(purchasePayload) === true, 'the first purchase is accepted');
  check(api.trackPurchase(purchasePayload) === false, 'a second purchase call for the same transaction is ignored');
  win.hrd = {
    _consent: 'denied',
    track(name, payload) {
      purchaseCalls.push(name + ':' + (payload.transaction_id || payload.value || ''));
    },
    consent(state) {
      this._consent = state;
    },
    consentStatus() {
      return { data: { consent: this._consent } };
    },
    identify(userId, traits) {
      purchaseCalls.push('identify:' + userId + ':' + (traits.email || '') + ':' + (traits.phone || ''));
    },
  };
  win._flush();
  await Promise.resolve();
  await Promise.resolve();
  check(purchaseCalls.indexOf('view_item:10') !== -1, 'view_item is sent');
  check(purchaseCalls.indexOf('purchase:XKBKNABJK') !== -1, 'purchase is sent after view_item');
  check(purchaseCalls.indexOf('view_item:10') < purchaseCalls.indexOf('purchase:XKBKNABJK'), 'page events stay ahead of purchase');
  check(purchaseCalls.filter((entry) => entry.indexOf('purchase:') === 0).length === 1, 'purchase is sent once');
  check(purchaseCalls.some((entry) => entry.indexOf('login:') === 0 || entry === 'login:'), 'login is queued from the auth endpoint');

  const reloaded = hardal.createBrowserApi(win, {
    autoBoot: false,
    getHrd: () => win.hrd,
    schedule: (fn) => win._timers.push(fn),
    http: async () => ({ ok: false }),
  });
  check(reloaded.trackPurchase(purchasePayload) === false, 'a reloaded confirmation does not send the purchase again');

  check(hardal.normalizeConsent({ accepted: true }) === 'granted', 'a PrestaShop-style accepted flag maps to granted');
  check(hardal.normalizeConsent({ accepted: false }) === 'denied', 'a rejected flag maps to denied');
  check(hardal.normalizeConsent('granted') === 'granted', 'granted passes through');
  check(hardal.normalizeConsent('nope') === null, 'unknown consent values are ignored');

  const consentLog = [];
  const consentWindow = fakeWindow();
  consentWindow.hrd = {
    _consent: 'denied',
    track() {},
    consent(state) {
      this._consent = state;
      consentLog.push('consent:' + state);
    },
    consentStatus() {
      return { data: { consent: this._consent } };
    },
    identify(userId, traits) {
      consentLog.push('identify:' + userId + ':' + traits.email + ':' + (traits.phone === undefined));
    },
  };
  let identityCalls = 0;
  const consented = hardal.createBrowserApi(consentWindow, {
    autoBoot: false,
    getHrd: () => consentWindow.hrd,
    schedule: (fn) => consentWindow._timers.push(fn),
    http: async (url) => {
      if (String(url).indexOf('identity') !== -1) {
        identityCalls += 1;
        return { ok: true, userId: '7', traits: { email: 'alex@example.com', phone: '', city: 'Paris' } };
      }
      return { ok: false, event: null };
    },
  });
  consented.boot({
    ready: true,
    identify: true,
    identityUrl: 'https://shop.example/identity',
    authUrl: '',
    events: [],
  });
  await Promise.resolve();
  check(identityCalls === 0, 'identify is not called while consent is denied');
  check(consented.consent('granted') === true, 'the consent bridge accepts granted');
  consentWindow._flush();
  await Promise.resolve();
  await Promise.resolve();
  check(consentLog.indexOf('consent:granted') !== -1, 'the bridge calls hrd.consent("granted")');
  check(consentLog.some((entry) => entry.indexOf('identify:7:alex@example.com:true') === 0), 'identify runs after consent is granted and drops empty traits');
  const before = identityCalls;
  consented.consent('granted');
  await Promise.resolve();
  await Promise.resolve();
  check(identityCalls === before, 'identify is not repeated for the same granted customer');

  identityCalls = 0;
  const deniedWindow = fakeWindow();
  deniedWindow.hrd = {
    _consent: 'granted',
    track() {},
    consent(state) {
      this._consent = state;
    },
    consentStatus() {
      return { data: { consent: this._consent } };
    },
    identify() {
      identityCalls += 1;
    },
  };
  const off = hardal.createBrowserApi(deniedWindow, {
    autoBoot: false,
    getHrd: () => deniedWindow.hrd,
    schedule: (fn) => deniedWindow._timers.push(fn),
    http: async () => ({ ok: true, userId: '7', traits: { email: 'alex@example.com' } }),
  });
  off.boot({ ready: true, identify: false, identityUrl: 'https://shop.example/identity', events: [] });
  deniedWindow._flush();
  await Promise.resolve();
  check(identityCalls === 0, 'identify stays off when the module switch is off');

  const shipping = hardal.checkoutPayload({
    currency: 'EUR',
    value: 20,
    coupon: 'WELCOME10',
    items: [{ item_id: 'SKU-3', price: 10, quantity: 2 }],
  }, { shipping_tier: 'Next-day' });
  check(shipping.value === 20 && shipping.shipping_tier === 'Next-day' && shipping.coupon === 'WELCOME10', 'add_shipping_info keeps the items value and adds the carrier');
  check(shipping.shipping === undefined && shipping.tax === undefined, 'checkout payload does not fold shipping into the event total');
  const shop = fakeWindow();
  const handlers = {};
  const tracked = [];
  shop.hrd = { track: (name, payload) => tracked.push([name, payload]) };
  shop.prestashop = { on(name, fn) { handlers[name] = fn; } };
  shop.document.addEventListener = (name, fn) => { handlers[name] = fn; };
  const link = (id, attr) => ({
    tagName: 'A',
    getAttribute: (name) => name === 'data-id-product' ? id : attr,
  });
  const links = [link('9', '0'), link('4', '7'), link('3', '0')];
  shop.document.querySelectorAll = () => links;
  const meta = { item_list_id: 'search', item_list_name: 'Search Results' };
  const refreshed = { ...meta, items: [{ item_id: 'NEW', index: 0 }, { item_id: 'HAT', index: 1 }] };
  const listingConfig = {
    ready: true, snapshotUrl: '/snapshot',
    list: { ...meta, map: { '3:0': 0, '5:0': 1 } },
    events: [{ name: 'view_item_list', payload: { ...meta, items: [{ item_id: 'HAT', index: 0 }] } }],
  };
  shop.document.readyState = 'loading';
  const lateConfig = { ...listingConfig, events: listingConfig.events.slice() };
  lateConfig.events.push({ name: 'search', payload: { search_term: 'hat' } });
  const lateApi = hardal.createBrowserApi(shop, {
    http: async () => ({ ok: true, payload: refreshed, productKeys: ['4:7', '3:0'] }),
  });
  shop.document.getElementById = id => id === 'hardalanalytics-config'
    ? { textContent: JSON.stringify(lateConfig) } : null;
  shop.document.readyState = 'interactive';
  handlers.DOMContentLoaded?.();
  checkDeep(tracked.map(([name]) => name), ['view_item_list', 'search'], 'late listing boots at DOMContentLoaded');
  lateApi.bootFromPage();
  handlers.click({ target: links[2] });
  handlers.clickQuickView({ idProduct: 3 });
  const initial = { ...meta, items: listingConfig.events[0].payload.items };
  checkDeep(tracked, [
    ['view_item_list', initial], ['search', { search_term: 'hat' }],
    ['select_item', initial], ['select_item', initial],
  ], 'one initial listing and search, with click and quick view using the late map');
  tracked.length = 0;
  handlers.updateProductList();
  await new Promise(resolve => setImmediate(resolve));
  handlers.click({ target: links[1] });
  checkDeep(tracked, [
    ['view_item_list', refreshed],
    ['select_item', { ...meta, items: [refreshed.items[0]] }],
  ], 'AJAX refresh updates the late list and click map');
  tracked.length = 0;
  hardal.createBrowserApi(shop, {
    autoBoot: false,
    http: async () => ({ ok: true, payload: refreshed, productKeys: ['4:7', '3:0'] }),
  }).boot(listingConfig);
  handlers.updateProductList();
  await new Promise(resolve => setImmediate(resolve));
  handlers.click({ target: links[1] });
  handlers.clickQuickView({ id_product: 3, id_product_attribute: 8 });
  handlers.clickQuickView({ idProduct: 5 });
  checkDeep(listingConfig.list.map, { '4:7': 0, '3:0': 1 }, 'refresh replaces stale keys and skips unavailable products');
  checkDeep(tracked.slice(1), [
    ['view_item_list', refreshed],
    ['select_item', { ...meta, items: [refreshed.items[0]] }],
    ['select_item', { ...meta, items: [refreshed.items[1]] }],
  ], 'click and quick view use refreshed products and positions including the :0 fallback');
  const miniature = { tagName: 'ARTICLE', dataset: { idProduct: '4', idProductAttribute: '7' } };
  const quickLink = {
    tagName: 'A', parentNode: miniature,
    getAttribute: (key) => key === 'data-link-action' ? 'quickview' : null,
  };
  tracked.length = 0;
  handlers.click({ target: quickLink });
  handlers.clickQuickView({ dataset: { idProduct: 4, idProductAttribute: 7 } });
  checkDeep(tracked, [['select_item', { ...meta, items: [refreshed.items[0]] }]], 'Classic quick view counts once even before preventDefault');
  const button = {
    tagName: 'BUTTON', dataset: {}, parentNode: miniature,
    closest: (selector) => selector === '[data-id-product]' ? miniature : null,
  };
  for (const source of [miniature, button]) {
    tracked.length = 0;
    handlers.clickQuickView(source);
    handlers.click({ target: button });
    checkDeep(tracked, [['select_item', { ...meta, items: [refreshed.items[0]] }]], 'Hummingbird quick view counts once for ' + source.tagName);
  }


  const selected = hardal.selectItemPayload({
    item_list_id: 'search',
    item_list_name: 'Search Results',
    items: [{ item_id: 'SKU-3', index: 0 }, { item_id: 'SKU-4', index: 1 }],
  }, 1);
  checkDeep(selected.items[0].item_id, 'SKU-4', 'select_item uses the clicked list index');
  checkDeep(hardal.accountPayload('sign_up'), { method: 'PrestaShop' }, 'sign_up uses the PrestaShop method');
  checkDeep(hardal.nonEmptyTraits({ email: 'a@b.c', phone: '', city: 'Paris' }), { email: 'a@b.c', city: 'Paris' }, 'empty traits are removed');

  const docs = hardal.buildCommercePayload('USD', [
    { item_id: 'JKT-WIND-M', item_name: 'StormShield Windbreaker', item_brand: 'North', item_category: 'Apparel', item_sku: 'JKT-WIND-M', price: 79.99, quantity: 1 },
    { item_id: 'SNK-URBAN-10', item_name: 'UrbanGlide Sneakers', item_brand: 'Urban', item_category: 'Footwear', item_sku: 'SNK-URBAN-10', price: 134.99, quantity: 1 },
  ], { transaction_id: 'ORD-20260615-7891' });
  check(docs.value === 214.98, 'purchase value is the sum of item prices');
  check(docs.tax === undefined && docs.shipping === undefined, 'the item builder does not invent tax or shipping');

  const blocked = fakeWindow();
  for (const key of ['localStorage', 'sessionStorage']) {
    Object.defineProperty(blocked, key, { get() { throw new Error('SecurityError'); } });
  }
  Object.defineProperty(blocked.document, 'cookie', { get() { throw new Error('SecurityError'); } });
  const late = hardal.createBrowserApi(blocked, { autoBoot: false, maxAttempts: 1 });
  late.consent('granted');
  late.consent('denied');
  late.boot({ ready: true, events: [{ name: 'view_item', payload: viewPayload }] });
  late.trackPurchase(purchasePayload);
  check(!late.trackPurchase(purchasePayload), 'blocked storage retains in-memory purchase guard');
  blocked._flush();
  const delayed = [];
  blocked.hrd = { consent: s => delayed.push(s), track: n => delayed.push(n) };
  blocked._flush();
  blocked._flush();
  checkDeep(delayed, ['denied', 'view_item', 'purchase'], 'latest consent precedes late tracker drain even with denied getters');
  check(!late.trackPurchase(purchasePayload) && delayed.length === 3, 'blocked storage suppresses purchase after handoff');
  check(hardal.normalizeConsent({ accepted: 'false' }) !== 'granted', 'string false cannot authorize identity');
  check(hardal.normalizeConsent({ accepted: true, analytics_storage: 'denied' }) === 'denied', 'analytics choice takes priority');
  checkDeep(hardal.nonEmptyTraits({ phone: '+33 10', country: 'FR' }), { phone: 3310, country: 'FR' }, 'phone uses numeric contract');
  const stalled = hardal.createQueue({ getHrd: () => null, schedule() {} });
  for (let i = 0; i < 500; i++) stalled.enqueue('select_item', { i });
  check(stalled.pending().length <= 100, 'unavailable tracker backlog is bounded');
  updateCart({ reason: deletion, resp: { ok: true } });
  checkDeep(requests, [1, 3, 4, 4], 'duplicate deletion has no delta');
  await require('./round-four.cjs')({ hardal, check, checkDeep, fakeWindow, viewPayload, hatEvent });
  await require('./round-three.cjs')({ hardal, check, checkDeep, fakeWindow, viewPayload, hatEvent });
  await require('./privacy.cjs')({ hardal, check, checkDeep, fakeWindow });
  await require('./recovery.cjs')({ hardal, check, checkDeep, fakeWindow, viewPayload });
  await require('./delivery.cjs')({ hardal, check, checkDeep, fakeWindow, viewPayload });
  await require('./storefront.cjs')({ hardal, check, checkDeep, fakeWindow, hatEvent, viewPayload, listingConfig });

  console.log('\n' + passed + ' passed, ' + failed + ' failed');
  if (failed) {
    process.exit(1);
  }
}

main().catch((error) => {
  console.error(error);
  process.exit(1);
});
