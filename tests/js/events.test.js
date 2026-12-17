const assert = require('node:assert/strict');
const { test } = require('node:test');
const { browser, cart, product, payload, flush } = require('./browser.cjs');
require('./checkout.test.cjs');
require('./consent.test.cjs');
require('./lead.test.cjs');
require('./storefront.test.cjs');
const productPage = { page: 'product', product: { id: 3, attribute: 7, payload } };
const listing = { page: 'search', list: { keys: ['3:7'], currency: 'KWD', payload: {
  item_list_id: 'search', item_list_name: 'Results', items: [{ ...product, index: 0 }],
} } };
const miniature = { dataset: { idProduct: '3', idProductAttribute: '7' } };
const link = { tagName: 'A', parentNode: miniature };

test('server product and native combination responses deduplicate views', () => {
  const b = browser({ config: productPage });
  const next = { ...productPage.product, attribute: 8, payload: { ...payload, value: 3 } };
  for (const hardal of [productPage.product, next, next]) b.ps.emit('updatedProduct', { hardal });
  assert.deepEqual(b.hits, [['view_item', payload], ['view_item', next.payload]]);
  assert.deepEqual(browser({ config: productPage, navigation: 'reload' }).hits, []);
});

test('native list updates replace selections and clear empty lists', () => {
  const b = browser({ config: listing });
  const hardal = { ...listing.list, keys: ['4:0'] };
  b.ps.emit('updateProductList', { hardal });
  b.ps.emit('updateProductList', { hardal });
  b.ps.emit('clickQuickView', miniature);
  b.ps.emit('clickQuickView', { idProduct: 4 });
  b.ps.emit('updateProductList', { hardal: null });
  b.doc.emit('click', { target: link });
  assert.deepEqual(b.names(), ['view_item_list', 'view_item_list', 'select_item']);
});

test('early clicks have no queue or hand-off', () => {
  const b = browser({ config: listing, late: true });
  b.doc.emit('click', { target: link });
  b.load();
  b.hide();
  assert.deepEqual(b.hits, []);
  assert.deepEqual(b.writes, []);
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

test('promotion intersection and third-party wishlist confirmations deduplicate', async () => {
  const promo = { dataset: { promotionId: 'A', promotionName: 'Sale', creativeName: 'Hero', creativeSlot: 'top' } };
  const b = browser({ config: productPage, promos: [promo] });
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
  assert.deepEqual(b.names(), ['view_item', 'view_promotion', 'select_promotion', 'add_to_wishlist']);
  assert.deepEqual(b.hits[1][1], { promotion_id: 'A', promotion_name: 'Sale', creative_name: 'Hero', creative_slot: 'top' });
});

test('Classic and Hummingbird successful deltas use customized lines and server precision', async () => {
  const b = browser({ cart: cart(1, '3:7:9') });
  await flush();
  b.state.cart = cart(4, '3:7:9');
  const classic = { reason: { upUrl: '/up', downUrl: '/down' },
    resp: { hardal: b.state.cart, success: true, id_product: 3, id_product_attribute: 7, id_customization: 9, quantity: 4 } };
  b.ps.emit('updateCart', classic);
  await flush();
  b.ps.emit('updateCart', classic);
  await flush();
  b.state.cart = cart(3, '3:7:9');
  b.ps.emit('updateCart', { reason: { idProduct: 3, idProductAttribute: 7, idCustomization: 9 },
    resp: { hardal: b.state.cart, cart: { products: [{ id_product: 3, id_product_attribute: 7, id_customization: 9, quantity: 3 }] } } });
  await flush();
  b.state.cart = cart(0);
  b.ps.emit('updateCart', { reason: { linkAction: 'delete-from-cart', idProduct: 3, idProductAttribute: 7, idCustomization: 9 },
    resp: { hardal: b.state.cart, success: true, cart: { products: [] } } });
  await flush();
  assert.deepEqual(b.hits.map(([name, p]) => [name, p.value, p.items[0].quantity]), [
    ['add_to_cart', 3.705, 3], ['remove_from_cart', 1.235, 1], ['remove_from_cart', 3.705, 3],
  ]);
});

test('Hummingbird line deletion reads its unread fetch response and keeps later changes tracked', async () => {
  const b = browser({ cart: cart(2) });
  await flush();
  const deletion = { linkAction: 'delete-from-cart', idProduct: '3', idProductAttribute: '7', idCustomization: '0' };
  b.ps.emit('updateCart', { reason: deletion, resp: new Response(JSON.stringify({ success: true, hardal: cart(0) })) });
  // A change that arrives while the deletion body is still being read is measured after it.
  b.ps.emit('updateCart', { reason: { idProduct: 3, idProductAttribute: 7 },
    resp: { hardal: cart(1), success: true, id_product: 3, id_product_attribute: 7, quantity: 1 } });
  await flush();
  b.ps.emit('updateCart', { reason: deletion, resp: new Response('{"success":false}') });
  b.ps.emit('updateCart', { reason: deletion, resp: new Response('<html>', { status: 500 }) });
  await flush();
  // Failed deletions keep the baseline, so the next change is still measured.
  b.ps.emit('updateCart', { reason: { idProduct: 3, idProductAttribute: 7 },
    resp: { hardal: cart(3), success: true, id_product: 3, id_product_attribute: 7, quantity: 3 } });
  await flush();
  assert.deepEqual(b.hits.map(([name, p]) => [name, p.items[0].quantity]), [
    ['remove_from_cart', 2], ['add_to_cart', 1], ['add_to_cart', 2],
  ]);
});

test('Hummingbird deletion queue survives a broken snapshot and an already read body', async () => {
  const b = browser({ cart: cart(2) });
  await flush();
  const deletion = { linkAction: 'delete-from-cart', idProduct: '3', idProductAttribute: '7' };
  const broken = { ...cart(0), ok: true, empty: false, keys: null };
  b.ps.emit('updateCart', { reason: deletion, resp: new Response(JSON.stringify({ success: true, hardal: broken })) });
  const read = new Response('{"success":true}');
  await read.text();
  b.ps.emit('updateCart', { reason: deletion, resp: read });
  b.ps.emit('updateCart', { reason: { idProduct: 3, idProductAttribute: 7 },
    resp: { hardal: cart(1), success: true, id_product: 3, id_product_attribute: 7, quantity: 1 } });
  await flush();
  // Without a measurable baseline the first change is skipped; the next one is tracked.
  b.ps.emit('updateCart', { reason: { idProduct: 3, idProductAttribute: 7 },
    resp: { hardal: cart(2), success: true, id_product: 3, id_product_attribute: 7, quantity: 2 } });
  await flush();
  assert.deepEqual(b.hits.map(([name, p]) => [name, p.items[0].quantity]), [['add_to_cart', 1]]);
});

test('skips ambiguous baseline, mismatched response and failed changes', async () => {
  const b = browser({ cart: cart(2) });
  b.ps.emit('updateCart', { resp: { hardal: b.state.cart, id_product: 3, quantity: 2 } });
  await flush();
  b.state.cart = cart(4);
  b.ps.emit('updateCart', { resp: { hardal: b.state.cart, id_product: 3, id_product_attribute: 7, quantity: 3 } });
  await flush();
  b.ps.emit('updateCart', { resp: { hardal: b.state.cart, hasError: true, id_product: 3, quantity: 4 } });
  await flush();
  assert.deepEqual(b.names(), []);
});

test('add-to-cart accepts a first cart and coalesces duplicate theme updates', async () => {
  const b = browser({ cart: cart(0, '3:7:0', 0) });
  await flush();
  b.state.cart = cart(2);
  const event = { reason: { idProduct: '3', idProductAttribute: '7', linkAction: 'add-to-cart', quantity: 2 },
    resp: { hardal: b.state.cart, success: true, quantity: 2, cart: { products: [{ id: '3', id_product_attribute: '7', quantity: 2 }] } } };
  b.ps.emit('updateCart', event);
  b.ps.emit('updateCart', event);
  await flush();
  assert.deepEqual(b.names(), ['add_to_cart']);
  assert.equal(b.hits[0][1].value, 2.47);
});

test('anonymous checkout step redirects and reloads suppress duplicate starts', async () => {
  const config = { page: 'order' };
  const redirected = browser({ config, cart: cart(1), path: 'order', referrer: 'https://shop.example/order?step=1' });
  const reload = browser({ config, cart: cart(1), navigation: 'reload' });
  await flush();
  assert.deepEqual(redirected.hits, []);
  assert.deepEqual(reload.hits, []);
});

test('index.php cart to order starts checkout with a browser Location', async () => {
  const b = browser({ config: { page: 'order' }, cart: cart(1), path: 'index.php?controller=order',
    referrer: 'https://shop.example/index.php?controller=cart' });
  await flush();
  assert.deepEqual(b.names(), ['begin_checkout']);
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

test('Classic swatch with an explicit resolved combination selects the linked SKU', () => {
  const list = { keys: ['3:7', '3:8'], payload: { items: [product, { ...product, item_id: 'BLUE' }] } };
  const b = browser({ config: { list } });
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

test('README directs refunds to the Hardal API in both sections', () => {
  const readme = require('node:fs').readFileSync(__dirname + '/../../README.md', 'utf8');
  const wording = 'Not sent by the module in v1. Send refunds through the Hardal API.';
  assert.ok(readme.includes('| `refund` | ' + wording + ' |'));
  assert.ok(readme.split('## Known limitations')[1].includes(wording));
});

test('blockwishlist requires a successful save on its own bus, before or after initialization', async () => {
  for (const early of [true, false]) {
    const handlers = {};
    const bus = { $on(name, callback) { (handlers[name] ||= []).push(callback); } };
    const emit = (name, detail) => (handlers[name] || []).forEach(fn => fn({ detail }));
    const b = browser({ config: productPage, beforeEvents(win) {
      if (early) win.WishlistEventBus = bus;
    } });
    b.win.WishlistEventBus = bus;
    b.ps.emit('wishlistEventBusInit');
    b.ps.emit('wishlistEventBusInit');
    const detail = { productId: 3, productAttributeId: '7', listId: 1 };
    emit('showToast', { type: 'error' });
    emit('addedToWishlist', detail);
    emit('showToast', { type: 'success' });
    await flush();
    emit('addedToWishlist', detail);
    assert.deepEqual(b.names(), ['view_item']);
    emit('showToast', { type: 'success' });
    emit('addedToWishlist', detail);
    assert.deepEqual(b.hits[1], ['add_to_wishlist', payload]);
    b.ps.emit('addedToWishlist', { idProduct: 3, idProductAttribute: 7 });
    assert.equal(b.hits.length, 2);
    assert.equal(handlers.addedToWishlist.length, 1);
  }
});
