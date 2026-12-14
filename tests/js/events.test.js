const assert = require('node:assert/strict');
const { test } = require('node:test');
const { browser, cart, product, payload, element, flush, deferred } = require('./browser.cjs');
require('./checkout.test.cjs');
require('./consent.test.cjs');
const productPage = { page: 'product', productId: 3 };
const listing = { page: 'search', list: { item_list_id: 'search', item_list_name: 'Results', products: ['3-7'] } };
const confirmation = { config: { page: 'order-confirmation' }, path: '?key=private&id_cart=13&secure_key=abc&token=z&id_customer=7&lang=en' };
const miniature = { dataset: { idProduct: '3', idProductAttribute: '7' } };
const link = { tagName: 'A', parentNode: miniature };
const granted = 'granted';
const denied = 'denied';
const account = { consent: granted, signedIn: true };
const snapshot = b => b.requests.filter(r => r.route === 'snapshot' && !r.data.bootstrap && r.data.scope !== 'cart');
const privateCalls = b => b.requests.filter(r => r.data.consent);

test('single async tracker and same-origin POST bootstrap precede all snapshots', async () => {
  const b = browser({ config: productPage, consent: () => granted });
  await flush();
  assert.equal(b.scriptsLoaded.length, 1);
  const script = b.scriptsLoaded[0];
  assert.equal(script.async, true);
  assert.equal(script.src, 'https://analytics.example/tracker.js');
  assert.deepEqual(script.attrs, { 'data-tenant-id': 'tenant', 'data-source-id': 'source',
    'data-auto-track': 'true', 'data-spa': 'true', 'data-consent': granted });
  assert.deepEqual(b.requests[0].data, { bootstrap: '1', scope_id: 'shop' });
  for (const [i, { init }] of b.requests.entries()) {
    assert.equal(init.method, 'POST');
    assert.equal(init.mode, 'same-origin');
    assert.equal(init.headers['X-Requested-With'], 'XMLHttpRequest');
    if (i) assert.equal(init.headers['X-Hardal-Token'], 'session');
  }
  const stale = browser({ respond: () => ({ ok: false }) });
  await flush();
  assert.equal(stale.scriptsLoaded.length, 0);
  assert.equal(stale.requests.length, 1);
});

test('anonymous events work without consent or storage and with throwing getters', async () => {
  for (const consent of [undefined, denied, granted]) {
    const b = browser({ consent, blocked: consent === granted, config: { page: 'order' }, cart: cart(1) });
    await flush();
    assert.deepEqual(b.names(), ['begin_checkout']);
    assert.equal(b.scriptsLoaded[0].attrs['data-consent'], consent);
    b.hide(false);
    assert.deepEqual(b.writes, []);
    assert.deepEqual(privateCalls(b), []);
  }
});

test('late tracker drains bounded queue after fast polling and uses latest bridge decision', async () => {
  const b = browser({ ...account, late: true, consent: denied, blocked: true });
  await flush();
  b.consent(granted);
  for (let i = 0; i < 125; i++) {
    b.timers.shift().fn();
    b.doc.emit('click', { target: { closest: () => ({ dataset: { promotionId: String(i) } }) } });
  }
  assert.equal(b.timers[0].ms, 2000);
  b.load();
  b.timers.shift().fn();
  await flush();
  assert.equal(b.hits.length, 100);
  assert.equal(b.hits[0][1].promotion_id, '25');
  assert.equal(b.state.status, granted);
  assert.equal(b.identities.length, 1);
});

test('psgdpr accepts only Hardal checkbox, CMP events revoke', async () => {
  const b = browser({ signedIn: true });
  await flush();
  b.doc.emit('change', { target: { id: 'psgdpr_consent_checkbox_1', checked: true } });
  assert.deepEqual(privateCalls(b), []);
  b.doc.emit('change', { target: { id: 'psgdpr_consent_checkbox_19', checked: true } });
  await flush();
  assert.deepEqual(JSON.parse(JSON.stringify(b.identities)), [['7', { phone: 1234 }]]);
  b.ps.emit('updateConsent', { analytics_storage: denied });
  assert.equal(b.state.status, denied);
  b.win.emit('cookieConsent', { detail: { accepted: true } });
  await flush();
  assert.equal(b.state.status, granted);
  assert.equal(b.identities.length, 2);
  b.ps.emit('updateConsent', { accepted: false });
  assert.equal(b.state.status, denied);
});

test('late identify response cannot restore a revoked grant', async () => {
  const wait = deferred();
  const b = browser({ ...account, identify: state => wait.promise.then(() => { state.status = granted; }) });
  await flush();
  assert.equal(b.identities.length, 1);
  b.consent(denied);
  wait.resolve();
  await flush();
  assert.equal(b.state.status, denied);
});

test('out-of-order grants and denials converge to latest choice', async () => {
  for (const choice of [granted, denied]) {
    const wait = deferred();
    let pause = false;
    const b = browser({ signedIn: true, signal(value, state) {
      if (pause) return wait.promise.then(() => { state.status = value; });
      state.status = value;
    } });
    await flush();
    if (choice === granted) {
      b.consent(granted);
      await flush();
      b.identities.length = 0;
    }
    pause = true;
    b.consent(choice === granted ? denied : granted);
    pause = false;
    b.consent(choice);
    await flush();
    wait.resolve();
    await flush();
    assert.equal(b.state.status, choice);
    assert.equal(b.identities.length, choice === granted ? 1 : 0);
  }
});

test('bfcache discards stale queued events and verifies consent before identity', async () => {
  let decision = granted;
  const b = browser({ ...account, config: productPage, consent: () => decision, blocked: true });
  await flush();
  b.hide(true);
  decision = denied;
  b.show();
  assert.equal(b.state.status, denied);
  await flush();
  assert.equal(b.identities.length, 1);
  assert.deepEqual(b.names(), ['view_item']);
  const late = browser({ config: productPage, late: true });
  await flush();
  late.hide(true);
  late.show();
  late.load();
  await flush();
  assert.deepEqual(late.hits, []);
});

test('combination query, hash precedence, repeated product events and reload', async () => {
  for (const [path, attributes] of [['?group[1]=5&group[2]=9', '5,9'], ['?group[1]=5#/8-color-red/4-size-m', '8,4']]) {
    const b = browser({ config: productPage, path });
    await flush();
    assert.equal(snapshot(b)[0].data.attributes, attributes);
    b.ps.emit('updatedProduct', { id_product_attribute: 8 });
    b.ps.emit('updatedProduct', { id_product_attribute: 8 });
    await flush();
    assert.deepEqual(b.names(), ['view_item', 'view_item']);
    assert.equal(snapshot(b)[1].data.id_product_attribute, '8');
  }
  const reload = browser({ config: productPage, navigation: 'reload' });
  await flush();
  assert.deepEqual(reload.names(), []);
});

test('search and synchronous exact-combination click, Classic and Hummingbird quick view', async () => {
  const b = browser({ config: listing, path: '?s=red+hat' });
  await flush();
  assert.deepEqual(b.hits[0], ['search', { search_term: 'red hat' }]);
  assert.equal(b.hits[1][0], 'view_item_list');
  b.doc.emit('click', { target: link });
  assert.deepEqual(b.hits[2], ['select_item', b.hits[1][1]]);
  b.ps.emit('clickQuickView', { jquery: true, 0: miniature });
  b.ps.emit('clickQuickView', miniature);
  await flush();
  b.ps.emit('clickQuickView', { closest: () => miniature });
  await flush();
  b.ps.emit('clickQuickView', { idProduct: 3, idProductAttribute: 9 });
  assert.equal(b.names().filter(n => n === 'select_item').length, 3);
  const email = browser({ config: listing, path: '?s=user%40example.com' });
  await flush();
  assert.deepEqual(email.names(), ['view_item_list']);
});

test('late tracker drains both quick views after the list exactly once', async () => {
  for (const consent of [denied, granted]) {
    const b = browser({ config: listing, consent, late: true });
    await flush();
    for (let i = 0; i < 2; i++) {
      b.ps.emit('clickQuickView', miniature);
      await flush();
    }
    b.load();
    await flush();
    b.hide(false);
    assert.deepEqual(b.names(), ['view_item_list', 'select_item', 'select_item']);
    assert.equal(b.store.size, 0);
  }
});

test('stale and empty lists never overwrite the current selection', async () => {
  const slow = deferred();
  const b = browser({ config: listing, respond(route, data) {
    if (data.products === '3-7') return slow.promise;
    if (data.products === '4-0') return { ok: true, productKeys: ['4:0'], payload: { items: [{ item_id: 'NEW' }] } };
  } });
  await flush();
  b.state.nodes = [{ dataset: { idProduct: '4' } }];
  b.ps.emit('updateProductList');
  await flush();
  slow.resolve({ ok: true, productKeys: ['3:7'], payload: { items: [product] } });
  await flush();
  b.ps.emit('clickQuickView', { idProduct: 4, idProductAttribute: 7 });
  b.ps.emit('clickQuickView', { idProduct: 4 });
  b.state.nodes = [];
  b.ps.emit('updateProductList');
  b.ps.emit('updateProductList');
  await flush();
  assert.deepEqual(b.hits.map(e => e[1].items[0].item_id), ['NEW', 'NEW']);
  assert.equal(snapshot(b).length, 2);
});

test('promotion intersection and third-party wishlist confirmations deduplicate', async () => {
  const promo = { dataset: { promotionId: 'A', promotionName: 'Sale', creativeName: 'Hero', creativeSlot: 'top' } };
  const b = browser({ promos: [promo] });
  await flush();
  assert.equal(b.state.observed, promo);
  const entry = { isIntersecting: true, target: promo };
  b.state.intersect([entry, entry]);
  b.doc.emit('click', { target: { closest: () => promo } });
  b.ps.emit('addedToWishlist', { idProduct: 3 });
  await flush();
  b.ps.emit('addToWishlist', { idProduct: 3 });
  b.ps.emit('addedToWishlist', { success: false, idProduct: 4 });
  await flush();
  assert.deepEqual(b.names(), ['view_promotion', 'select_promotion', 'add_to_wishlist']);
  assert.deepEqual(b.hits[0][1], { promotion_id: 'A', promotion_name: 'Sale', creative_name: 'Hero', creative_slot: 'top' });
});

test('only one pending selection transfers, only after consent, never other queued events', async () => {
  for (const consent of [undefined, denied, granted]) {
    const b = browser({ config: listing, consent, late: true, path: '?s=hat' });
    await flush();
    b.doc.emit('click', { target: link });
    b.hide(false);
    const next = browser({ store: b.store, consent });
    await flush();
    assert.deepEqual(next.names(), consent === granted ? ['select_item'] : []);
    assert.equal(next.store.size, 0);
    if (consent !== granted) assert.deepEqual(b.writes, []);
  }
});

test('password pages and credential URLs never start tracking', async () => {
  for (const options of [{ config: { page: 'password' } }, { config: { page: 'password-reset' } },
    { path: '?access_token=x' }, { path: '#key=x' }, { referrer: 'https://shop.example/?password=x' }]) {
    const b = browser(options);
    await flush();
    assert.deepEqual([b.requests, b.scriptsLoaded, b.writes], [[], [], []]);
  }
});

test('reset links remain reloadable without tracker, requests or events', async () => {
  for (const page of ['password', 'password-reset']) {
    const path = '?id_customer=7&reset_token=abc&token=z';
    const form = element();
    const b = browser({ config: { page }, path, forms: [form] });
    await flush();
    assert.equal(b.win.location.search, path);
    assert.deepEqual(form.attrs, {});
    assert.deepEqual([b.scriptsLoaded, b.requests, b.hits, b.writes], [[], [], [], []]);
  }
});

test('confirmation removes credentials before loading and preserves current URL forms', async () => {
  const forms = [element(), element({ action: '#account' }), element({ action: '/other' })];
  const b = browser({ ...confirmation, forms });
  await flush();
  assert.equal(b.win.location.search, '?lang=en');
  assert.equal(b.scriptsLoaded.length, 1);
  assert.match(forms[0].attrs.action, /key=private/);
  assert.match(forms[1].attrs.action, /token=z.*#account/);
  assert.equal(forms[2].attrs.action, '/other');
  assert.equal(snapshot(b).length, 1);
  assert.deepEqual(b.writes, []);
  const links = browser({ links: [{ href: '/cart?token=abc' }] });
  await flush();
  assert.equal(links.scriptsLoaded[0].attrs['data-auto-track'], 'false');
});

test('pending purchase transfers once with consent and browser guard prevents refetch', async () => {
  for (const consent of [granted, denied, undefined]) {
    const wait = deferred();
    const b = browser({ ...confirmation, consent, respond: (_, data) => data.scope === 'purchase' && wait.promise });
    await flush();
    assert.equal(snapshot(b)[0].data.proof.length, 64);
    b.hide(false);
    assert.doesNotMatch(JSON.stringify([...b.store]), /private/);
    const next = browser({ consent, store: b.store });
    await flush();
    assert.deepEqual(next.names(), consent === granted ? ['purchase'] : []);
    wait.resolve({ ok: true, payload });
    await flush();
    assert.deepEqual(b.hits, []);
    if (consent === granted) {
      const reload = browser({ ...confirmation, consent, store: b.store });
      await flush();
      assert.equal(snapshot(reload).length, 0);
    } else assert.deepEqual(b.writes, []);
  }
});

test('Classic and Hummingbird successful deltas use customized lines and server precision', async () => {
  const b = browser({ cart: cart(1, '3:7:9') });
  await flush();
  b.state.cart = cart(4, '3:7:9');
  const classic = { reason: { upUrl: '/up', downUrl: '/down' },
    resp: { success: true, id_product: 3, id_product_attribute: 7, id_customization: 9, quantity: 4 } };
  b.ps.emit('updateCart', classic);
  await flush();
  b.ps.emit('updateCart', classic);
  await flush();
  b.state.cart = cart(3, '3:7:9');
  b.ps.emit('updateCart', { reason: { idProduct: 3, idProductAttribute: 7, idCustomization: 9 },
    resp: { cart: { products: [{ id_product: 3, id_product_attribute: 7, id_customization: 9, quantity: 3 }] } } });
  await flush();
  b.state.cart = cart(0);
  b.ps.emit('updateCart', { reason: { linkAction: 'delete-from-cart', idProduct: 3, idProductAttribute: 7, idCustomization: 9 },
    resp: { success: true, cart: { products: [] } } });
  await flush();
  assert.deepEqual(b.hits.map(([name, p]) => [name, p.value, p.items[0].quantity]), [
    ['add_to_cart', 3.705, 3], ['remove_from_cart', 1.235, 1], ['remove_from_cart', 3.705, 3],
  ]);
});

test('skips ambiguous baseline, mismatched response and failed changes', async () => {
  const b = browser({ cart: cart(2) });
  b.ps.emit('updateCart', { resp: { id_product: 3, quantity: 2 } });
  await flush();
  b.state.cart = cart(4);
  b.ps.emit('updateCart', { resp: { id_product: 3, id_product_attribute: 7, quantity: 3 } });
  await flush();
  b.ps.emit('updateCart', { resp: { hasError: true, id_product: 3, quantity: 4 } });
  await flush();
  assert.deepEqual(b.names(), []);
});

test('add-to-cart accepts a first cart and coalesces duplicate theme updates', async () => {
  const b = browser({ cart: cart(0, '3:7:0', 0) });
  await flush();
  b.state.cart = cart(2);
  const event = { reason: { idProduct: '3', idProductAttribute: '7', linkAction: 'add-to-cart', quantity: 2 },
    resp: { success: true, quantity: 2, cart: { products: [{ id: '3', id_product_attribute: '7', quantity: 2 }] } } };
  b.ps.emit('updateCart', event);
  b.ps.emit('updateCart', event);
  await flush();
  assert.deepEqual(b.names(), ['add_to_cart']);
  assert.equal(b.hits[0][1].value, 2.47);
});

test('purchase pending during bootstrap gets just one next-page attempt', async () => {
  const wait = deferred();
  const b = browser({ ...confirmation, consent: granted, respond: (_, data) => data.bootstrap && wait.promise });
  await flush();
  b.hide(false);
  const next = browser({ consent: granted, store: b.store, respond: (_, data) => data.scope === 'purchase' && wait.promise });
  await flush();
  assert.equal(snapshot(next)[0].data.id_cart, '13');
  next.hide(false);
  const last = browser({ consent: granted, store: b.store });
  await flush();
  assert.equal(snapshot(last).length, 0);
});

test('late tracker selection drops on revocation or a different private currency', async () => {
  for (const revoke of [false, true]) {
    const b = browser({ config: listing, consent: granted, late: true, respond: (_, data) =>
      data.bootstrap && { ok: true, token: 'session', currency: 'USD' } });
    await flush();
    b.doc.emit('click', { target: link });
    if (revoke) b.consent(denied);
    b.hide(false);
    assert.equal(b.store.size, revoke ? 0 : 1);
    const next = browser({ store: b.store, consent: granted, respond: (_, data) =>
      data.bootstrap && { ok: true, token: 'session', currency: 'EUR' } });
    await flush();
    assert.deepEqual(next.hits, []);
  }
});

test('new CMP denial during bfcache bootstrap beats stale saved grant', async () => {
  const wait = deferred();
  let restoring = false;
  const b = browser({ ...account, consent: () => granted,
    respond: (_, data) => restoring && data.bootstrap && wait.promise });
  await flush();
  b.hide(true);
  restoring = true;
  b.show();
  b.consent(denied);
  wait.resolve({ ok: true, signedIn: true, token: 'new' });
  await flush();
  assert.equal(b.state.status, denied);
  assert.equal(b.identities.length, 1);
});

test('anonymous checkout step redirects and reloads suppress duplicate starts', async () => {
  const config = { page: 'order' };
  const redirected = browser({ config, cart: cart(1), path: 'order', referrer: 'https://shop.example/order?step=1' });
  const reload = browser({ config, cart: cart(1), navigation: 'reload' });
  await flush();
  assert.deepEqual(redirected.hits, []);
  assert.deepEqual(reload.hits, []);
});

test('failed cart snapshot can retry the same shipping choice with refreshed prices', async () => {
  const b = browser({ config: { page: 'order' }, cart: { ok: false } });
  await flush();
  const carrier = { name: 'delivery_option[2]', value: '3,', labels: [{ querySelector: () => ({ textContent: 'Fast' }) }] };
  b.doc.emit('change', { target: carrier });
  b.ps.emit('updatedDeliveryForm', { deliveryOption: [{ contains: node => node === carrier }] });
  await flush();
  assert.deepEqual(b.hits, []);
  b.state.cart = cart(2);
  b.doc.emit('change', { target: carrier });
  b.ps.emit('updatedDeliveryForm', { deliveryOption: [{ contains: node => node === carrier }] });
  await flush();
  assert.deepEqual(b.names(), ['begin_checkout', 'add_shipping_info']);
  assert.equal(b.hits[1][1].value, 2.47);
});

test('restored list refreshes private prices without another impression', async () => {
  let price = 1;
  const b = browser({ config: listing, respond(route, data) {
    if (data.scope === 'list') return { ok: true, productKeys: ['3:7'], payload: { items: [{ ...product, price }] } };
  } });
  await flush();
  b.hide(true);
  price = 2;
  b.show();
  await flush();
  b.doc.emit('click', { target: link });
  assert.deepEqual(b.names(), ['view_item_list', 'select_item']);
  assert.equal(b.hits[1][1].items[0].price, 2);
});

test('Postman uses private POST requests and every controller inherits no-store headers', () => {
  const { readFileSync } = require('node:fs');
  const collection = require('../../postman/prestashop.postman_collection.json');
  const routes = new Set();
  for (const { request } of collection.item) {
    assert.equal(request.method, 'POST');
    assert.equal(request.header[0].value, 'XMLHttpRequest');
    const route = request.url.match(/\/([a-z]+)\?ajax=1$/)[1];
    routes.add(route);
    const body = Object.fromEntries(request.body.urlencoded.map(f => [f.key, f.value]));
    if (!body.bootstrap) assert.equal(request.header[1].key, 'X-Hardal-Token');
    else assert.equal(body.scope_id, '{{scope}}');
    const source = readFileSync(__dirname + '/../../hardalanalytics/controllers/front/' + route + '.php', 'utf8');
    assert.match(source, /extends HardalAjaxController/);
  }
  assert.deepEqual([...routes].sort(), ['identity', 'snapshot']);
  const controller = readFileSync(__dirname + '/../../hardalanalytics/classes/HardalAjaxController.php', 'utf8');
  assert.match(controller, /header\('Cache-Control: private, no-store/);
});

test('index.php cart to order starts checkout with a browser Location', async () => {
  const b = browser({ config: { page: 'order' }, cart: cart(1), path: 'index.php?controller=order',
    referrer: 'https://shop.example/index.php?controller=cart' });
  await flush();
  assert.deepEqual(b.names(), ['begin_checkout']);
});

test('latest snapshot reconciles both overlapping product changes once', async () => {
  const first = deferred();
  let count = 0;
  const b = browser({ respond: (_, data) => data.scope === 'cart' && ++count === 2 && first.promise });
  await flush();
  b.state.cart = { ...cart(2), keys: ['3:7:0', '4:0:0'],
    payload: { ...payload, items: [product, { ...product, item_id: 'BLUE' }] } };
  b.ps.emit('updateCart', { resp: { id_product: 3, id_product_attribute: 7, quantity: 1 } });
  b.ps.emit('updateCart', { resp: { id_product: 4, quantity: 1 } });
  await flush();
  first.resolve(cart(1));
  await flush();
  assert.deepEqual(b.hits.map(([name, p]) => [name, p.items[0].item_id]), [['add_to_cart', 'RED'], ['add_to_cart', 'BLUE']]);
});

test('unknown leaves Virgo untouched, including a returning grant', async () => {
  for (const consent of [undefined, 'unknown', true, 'accepted', () => { throw Error(); }]) {
    const b = browser({ signedIn: true, consent, config: { page: 'order' }, cart: cart(1) });
    await flush();
    assert.equal('data-consent' in b.scriptsLoaded[0].attrs, false);
    b.state.status = granted;
    b.timers.shift().fn();
    await flush();
    assert.deepEqual([b.signals, b.writes, b.identities, privateCalls(b)], [[], [], [], []]);
    assert.equal(b.state.status, granted);
  }
});

test('only the literal granted string grants through hrd.consent', async () => {
  for (const value of [true, 'accept', 'allow', 'GRANTED', granted]) {
    const b = browser({ signedIn: true });
    await flush();
    await b.win.hrd.consent(value);
    await flush();
    assert.deepEqual(b.signals, [value === granted ? granted : denied]);
    assert.equal(b.identities.length, Number(value === granted));
  }
});

test('without a marker only explicit storefront success signals send account events once', async () => {
  const b = browser(account);
  await flush();
  assert.deepEqual(b.names(), []);
  for (const name of ['login', 'sign_up']) {
    b.ps.emit(name, { success: false });
    assert.equal(b.names().includes(name), false);
    b.ps.emit(name);
    b.ps.emit(name);
  }
  assert.deepEqual(b.hits, [['login', { method: 'PrestaShop' }], ['sign_up', { method: 'PrestaShop' }]]);
});

test('duplicate grants during settlement and after success share one decision', async () => {
  const wait = deferred();
  const b = browser({ ...account, signal: () => wait.promise });
  await flush();
  b.consent(true);
  b.ps.emit('updateConsent', { analytics: true });
  wait.resolve();
  await flush();
  b.consent(granted);
  await flush();
  assert.deepEqual(b.signals, [granted]);
  assert.equal(privateCalls(b).length, 1);
  assert.equal(b.identities.length, 1);
});

test('optimistic tracker status cannot authorize identity before success', async () => {
  for (const success of [true, false]) {
    const wait = deferred();
    const b = browser({ ...account, signal: () => wait.promise });
    await flush();
    b.timers.shift().fn();
    await flush();
    assert.deepEqual(privateCalls(b), []);
    wait.resolve({ success });
    await flush();
    b.timers.shift().fn();
    await flush();
    assert.equal(privateCalls(b).length, success ? 1 : 0);
  }
});

test('delivery and payment refresh merchandise and coupon before sending', async () => {
  const b = browser({ config: { page: 'order' }, cart: cart(1) });
  await flush();
  const carrier = { name: 'delivery_option[2]', value: '3,', labels: [{ querySelector: () => ({ textContent: 'Fast' }) }] };
  b.state.cart = cart(2);
  b.state.cart.payload.coupon = 'FAST';
  b.doc.emit('change', { target: carrier });
  b.ps.emit('updatedDeliveryForm', { deliveryOption: [{ contains: node => node === carrier }] });
  await flush();
  b.state.cart = cart(3);
  b.doc.emit('change', { target: { name: 'payment-option', id: 'card', labels: [{ textContent: 'Card' }] } });
  await flush();
  assert.deepEqual(b.hits.slice(1).map(([name, p]) => [name, p.value, p.coupon]),
    [['add_shipping_info', 2.47, 'FAST'], ['add_payment_info', cart(3).payload.value, 'SAVE']]);
});

test('restore inserts once when initial bootstrap finished while hidden', async () => {
  const b = browser();
  b.hide(true);
  await flush();
  assert.equal(b.scriptsLoaded.length, 0);
  b.show();
  await flush();
  assert.equal(b.scriptsLoaded.length, 1);
  b.hide(true);
  b.show();
  await flush();
  assert.equal(b.scriptsLoaded.length, 1);
});

test('image map credentials disable automatic tracking', async () => {
  const b = browser({ links: [{ tagName: 'AREA', href: 'https://shop.example/reset?token=abc' }] });
  await flush();
  assert.equal(b.scriptsLoaded[0].attrs['data-auto-track'], 'false');
});

test('repeated grant preserves the version of a selection awaiting the tracker', async () => {
  const b = browser({ config: listing, consent: granted, late: true });
  await flush();
  b.doc.emit('click', { target: link });
  b.consent(granted);
  b.load();
  await flush();
  assert.equal(b.names().filter(name => name === 'select_item').length, 1);
});

test('Classic variant links never inherit the enclosing SKU', async () => {
  const b = browser({ config: listing });
  await flush();
  for (const suffix of ['?id_product_attribute=8', '#/4-color-blue', '']) {
    const target = { ...link, href: 'https://shop.example/hat' + suffix,
      matches: selector => selector.includes('.color') };
    b.doc.emit('click', { target });
  }
  await flush();
  assert.deepEqual(b.names(), ['view_item_list']);
});

test('Classic swatch with an explicit resolved combination selects the linked SKU', async () => {
  const b = browser({ config: listing, respond(_, data) {
    if (data.scope === 'list') return { ok: true, productKeys: ['3:7', '3:8'],
      payload: { items: [product, { ...product, item_id: 'BLUE' }] } };
  } });
  await flush();
  b.doc.emit('click', { target: { ...link, href: 'https://shop.example/hat?id_product_attribute=8',
    matches: selector => selector.includes('.color') } });
  assert.equal(b.hits[1][1].items[0].item_id, 'BLUE');
});

test('late promotions are observed once per element after list updates and DOM insertions', async () => {
  const promos = [];
  const b = browser({ promos });
  await flush();
  for (const update of [() => b.ps.emit('updateProductList'), () => b.state.mutate()]) {
    const promo = { dataset: { promotionId: 'Sale' } };
    promos.push(promo);
    update();
    assert.equal(b.state.observed, promo);
    b.state.intersect(promos.map(target => ({ target, isIntersecting: true })));
  }
  assert.deepEqual(b.names(), ['view_promotion', 'view_promotion']);
});

for (const name of ['login', 'sign_up']) {
  test(name + ' from bootstrap fires once anonymously and identifies only after grant', async () => {
    for (const consent of [undefined, denied]) {
      const b = browser({ consent, respond: (_, data) => data.bootstrap &&
        { ok: true, token: 'session', signedIn: true, accountEvent: name } });
      await flush();
      assert.deepEqual(b.hits, [[name, { method: 'PrestaShop' }]]);
      b.ps.emit(name);
      await flush();
      assert.deepEqual(b.names(), [name]);
      assert.deepEqual(privateCalls(b), []);
      assert.deepEqual(b.identities, []);
      b.consent(granted);
      await flush();
      assert.equal(b.identities.length, 1);
    }
  });

  test(name + ' same-page success consumes the pending marker before navigation', async () => {
    let pending;
    const respond = (_, data) => {
      if (!data.bootstrap) return;
      const accountEvent = pending;
      pending = undefined;
      return { ok: true, token: 'session', accountEvent };
    };
    const b = browser({ respond });
    await flush();
    pending = name;
    b.ps.emit(name);
    await flush();
    assert.equal(pending, undefined);
    const next = browser({ respond });
    await flush();
    assert.deepEqual([...b.names(), ...next.names()], [name]);
  });
}

test('README directs refunds to the Hardal API in both sections', () => {
  const readme = require('node:fs').readFileSync(__dirname + '/../../README.md', 'utf8');
  const wording = 'Not sent by the module in v1. Send refunds through the Hardal API.';
  assert.ok(readme.includes('| `refund` | ' + wording + ' |'));
  assert.ok(readme.split('## Known limitations')[1].includes(wording));
});
