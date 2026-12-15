const assert = require('node:assert/strict');
const { test } = require('node:test');
const { browser, flush } = require('./browser.cjs');

const miniature = { dataset: { idProduct: '3', idProductAttribute: '7' } };

test('blockwishlist counts only a clicked empty heart becoming filled', async () => {
  const b = browser({ config: { page: 'product', productId: 3 } });
  await flush();
  const icon = { textContent: 'favorite_border' };
  const button = { querySelector: () => icon, closest: () => miniature };
  const target = { closest: selector => selector === '.wishlist-button-add' ? button : null };
  b.doc.emit('click', { target });
  b.state.mutate();
  await flush();
  assert.deepEqual(b.names(), ['view_item']);
  icon.textContent = 'favorite';
  b.state.mutate();
  b.timers.filter(timer => timer.ms === 1000).forEach(timer => timer.fn());
  await flush();
  assert.deepEqual(b.names(), ['view_item', 'add_to_wishlist']);
  b.ps.emit('addedToWishlist', { idProduct: 3, idProductAttribute: 7 });
  await flush();
  assert.deepEqual(b.names(), ['view_item', 'add_to_wishlist']);
  assert.equal(b.requests.at(-1).data.id_product_attribute, '7');
  b.ps.emit('addedToWishlist', { idProduct: 3 });
  await flush();
  assert.deepEqual(b.names(), ['view_item', 'add_to_wishlist']);
});

test('early product clicks resolve with the list before navigation', async () => {
  const listing = { page: 'category', list: { products: ['3-7'] } };
  const link = { tagName: 'A', parentNode: miniature };
  const b = browser({ config: listing });
  b.doc.emit('click', { target: link });
  await flush();
  assert.deepEqual(b.names(), ['view_item_list', 'select_item']);
  assert.deepEqual(b.writes, []);
});

test('confirmation with sensitive links keeps a single clean page view when auto tracking was enabled', async () => {
  for (const enabled of [true, false]) {
    const b = browser({ config: { page: 'order-confirmation' }, path: '?key=x&id_cart=13&lang=en', links: [{ href: '/account?token=x' }],
      beforeEvents(win) {
        win.document.getElementById('hardalanalytics-tracker').setAttribute('data-auto-track', String(enabled));
      } });
    await flush();
    assert.equal(b.scriptsLoaded[0].attrs['data-auto-track'], 'false');
    assert.equal(b.win.location.search, '?lang=en');
    assert.deepEqual(b.hits.filter(([name]) => name === 'page_view'), enabled ? [['page_view', {}]] : []);
    assert.equal(b.names().filter(name => name === 'purchase').length, 1);
  }
});

test('overlapping hearts keep the combination selected at each click', async () => {
  const b = browser({ config: { page: 'product', productId: 3 } });
  await flush();
  function clickHeart(parent) {
    const icon = { textContent: 'favorite_border' };
    const button = { querySelector: () => icon, closest: () => parent };
    b.doc.emit('click', { target: { closest: selector => selector === '.wishlist-button-add' ? button : null } });
    const mutate = b.state.mutate;
    return () => { icon.textContent = 'favorite'; mutate(); };
  }
  b.ps.emit('updatedProduct', { idProductAttribute: 8 });
  const first = clickHeart(null);
  const second = clickHeart({ dataset: { idProduct: '4' } });
  await flush();
  const start = b.requests.length;
  first();
  second();
  b.timers.filter(timer => timer.ms === 1000).forEach(timer => timer.fn());
  await flush();
  assert.deepEqual(b.requests.slice(start).map(({ data }) => [data.id_product, data.id_product_attribute]),
    [['3', '8'], ['4', '0']]);
  assert.equal(b.names().filter(name => name === 'add_to_wishlist').length, 2);
});

test('merchant setup uses a release ZIP and leaves build steps to development', () => {
  const readme = require('node:fs').readFileSync(__dirname + '/../../README.md', 'utf8');
  const [setup, development] = readme.split('## Development');
  assert.match(setup, /release ZIP/);
  assert.doesNotMatch(setup, /build-zip/);
  assert.match(development, /bash scripts\/build-zip.sh/);
});

test('product-only theme success keeps the clicked non-default variant and its own time window', async () => {
  const b = browser();
  await flush();
  b.ps.emit('addedToWishlist', { idProduct: 3, idProductAttribute: 7 });
  const expireFirst = b.timers.find(timer => timer.ms === 1000);
  const icon = { textContent: 'favorite_border' };
  const button = { querySelector: () => icon, closest: () => ({ dataset: { idProduct: '3', idProductAttribute: '8' } }) };
  b.doc.emit('click', { target: { closest: selector => selector === '.wishlist-button-add' ? button : null } });
  b.ps.emit('addedToWishlist', { idProduct: 3 });
  expireFirst.fn();
  icon.textContent = 'favorite';
  b.state.mutate();
  b.timers.filter(timer => timer.ms === 1000 && timer !== expireFirst).forEach(timer => timer.fn());
  await flush();
  assert.equal(b.requests.at(-1).data.id_product_attribute, '8');
  assert.equal(b.names().filter(name => name === 'add_to_wishlist').length, 2);
});

test('explicit theme combination takes priority over an ambiguous or hash-selected heart', async () => {
  for (const hash of [false, true]) {
    const b = browser(hash ? { config: { page: 'product', productId: 3 }, path: '?id_product_attribute=7#/8-red/4-small',
      respond: (_, data) => data.attributes && { ok: true, attribute: 8, payload: { sku: 8 } } } : {});
    await flush();
    const icon = { textContent: 'favorite_border' };
    const button = { querySelector: () => icon, closest: () => hash ? null : { dataset: { idProduct: '3' } } };
    b.doc.emit('click', { target: { closest: selector => selector === '.wishlist-button-add' ? button : null } });
    icon.textContent = 'favorite';
    b.state.mutate();
    b.ps.emit('addToWishlist', { idProduct: 3 });
    await flush();
    b.ps.emit('addedToWishlist', { idProduct: 3, idProductAttribute: 8 });
    await flush();
    b.timers.filter(timer => timer.ms === 1000).forEach(timer => timer.fn());
    await flush();
    assert.equal(b.names().filter(name => name === 'add_to_wishlist').length, 1);
    const data = b.requests.at(-1).data;
    assert.ok(data.id_product_attribute === '8' || data.attributes === '8,4');
  }
});

test('theme success supersedes a stale miniature combination', async () => {
  const b = browser();
  await flush();
  const icon = { textContent: 'favorite_border' };
  const button = { querySelector: () => icon, closest: () => miniature };
  b.doc.emit('click', { target: { closest: selector => selector === '.wishlist-button-add' ? button : null } });
  icon.textContent = 'favorite';
  b.state.mutate();
  b.ps.emit('addedToWishlist', { idProduct: 3, idProductAttribute: 8 });
  b.timers.filter(timer => timer.ms === 1000).forEach(timer => timer.fn());
  await flush();
  assert.deepEqual(b.names(), ['add_to_wishlist']);
  assert.equal(b.requests.at(-1).data.id_product_attribute, '8');
});

test('late confirmation for one variant leaves another variant pending', async () => {
  const b = browser();
  await flush();
  const start = b.requests.length;
  for (const attr of ['7', '8']) {
    const icon = { textContent: 'favorite_border' };
    const button = { querySelector: () => icon, closest: () => ({ dataset: { idProduct: '3', idProductAttribute: attr } }) };
    b.doc.emit('click', { target: { closest: selector => selector === '.wishlist-button-add' ? button : null } });
    icon.textContent = 'favorite';
    b.state.mutate();
  }
  b.ps.emit('addedToWishlist', { idProduct: 3, idProductAttribute: 7 });
  b.timers.filter(timer => timer.ms === 1000).forEach(timer => timer.fn());
  await flush();
  assert.deepEqual(b.requests.slice(start).map(request => request.data.id_product_attribute), ['7', '8']);
  assert.deepEqual(b.names(), ['add_to_wishlist', 'add_to_wishlist']);
});

test('dismissed picker does not swallow a later product-only success', async () => {
  const b = browser();
  await flush();
  for (const attr of ['7', '8']) {
    const button = { querySelector: () => ({ textContent: 'favorite_border' }),
      closest: () => ({ dataset: { idProduct: '3', idProductAttribute: attr } }) };
    b.doc.emit('click', { target: { closest: selector => selector === '.wishlist-button-add' ? button : null } });
  }
  b.ps.emit('addedToWishlist', { idProduct: 3 });
  b.timers.filter(timer => timer.ms === 1000).forEach(timer => timer.fn());
  await flush();
  assert.deepEqual(b.names(), ['add_to_wishlist']);
  assert.equal(b.requests.at(-1).data.id_product_attribute, '8');
});

test('earlier explicit success does not suppress the next product-only addition', async () => {
  const b = browser();
  await flush();
  const start = b.requests.length;
  for (const attr of ['7', '8']) {
    const button = { querySelector: () => ({ textContent: 'favorite_border' }),
      closest: () => ({ dataset: { idProduct: '3', idProductAttribute: attr } }) };
    b.doc.emit('click', { target: { closest: selector => selector === '.wishlist-button-add' ? button : null } });
    b.ps.emit('addedToWishlist', attr === '7' ? { idProduct: 3, idProductAttribute: 7 } : { idProduct: 3 });
  }
  b.timers.filter(timer => timer.ms === 1000).forEach(timer => timer.fn());
  await flush();
  assert.deepEqual(b.requests.slice(start).map(request => request.data.id_product_attribute), ['7', '8']);
  assert.deepEqual(b.names(), ['add_to_wishlist', 'add_to_wishlist']);
});

test('pagehide flushes a resolved product-only heart using the selected combination', async () => {
  const b = browser({ config: { page: 'product', productId: 3 } });
  await flush();
  b.ps.emit('updatedProduct', { idProductAttribute: 8 });
  await flush();
  const button = { querySelector: () => ({ textContent: 'favorite_border' }),
    closest: () => ({ dataset: { idProduct: '3' } }) };
  b.doc.emit('click', { target: { closest: selector => selector === '.wishlist-button-add' ? button : null } });
  b.ps.emit('addedToWishlist', { idProduct: 3 });
  await flush();
  b.hide(false);
  assert.equal(b.requests.at(-1).data.id_product_attribute, '8');
  assert.equal(b.names().filter(name => name === 'add_to_wishlist').length, 1);
});

test('switching to an already filled combination does not confirm a dismissed picker', async () => {
  const b = browser({ config: { page: 'product', productId: 3 } });
  await flush();
  const icon = { textContent: 'favorite_border' };
  const button = { querySelector: () => icon, closest: () => null };
  b.doc.emit('click', { target: { closest: selector => selector === '.wishlist-button-add' ? button : null } });
  b.ps.emit('updatedProduct', { idProductAttribute: 8 });
  icon.textContent = 'favorite';
  b.state.mutate();
  b.timers.filter(timer => timer.ms === 1000).forEach(timer => timer.fn());
  await flush();
  assert.ok(!b.names().includes('add_to_wishlist'));
});

test('product-only theme events ignore dismissed hearts from a previous combination', async () => {
  const b = browser({ config: { page: 'product', productId: 3 } });
  b.ps.emit('updatedProduct', { idProductAttribute: 8 });
  await flush();
  const button = { querySelector: () => ({ textContent: 'favorite_border' }), closest: () => null };
  b.doc.emit('click', { target: { closest: selector => selector === '.wishlist-button-add' ? button : null } });
  b.ps.emit('updatedProduct', { idProductAttribute: 7 });
  await flush();
  b.ps.emit('addedToWishlist', { idProduct: 3 });
  b.timers.filter(timer => timer.ms === 1000).forEach(timer => timer.fn());
  await flush();
  assert.equal(b.names().filter(name => name === 'add_to_wishlist').length, 1);
  assert.notEqual(b.requests.at(-1).data.id_product_attribute, '8');
});

test('multiple early clicks stay ordered and never cross a consent change', async () => {
  for (const revoke of [false, true]) {
    const b = browser({ config: { page: 'category', list: { products: ['3-7', '4-0'] } },
      respond: (_, data) => data.scope === 'list' && { ok: true, productKeys: ['3:7', '4:0'],
        payload: { items: [{ item_id: 'A' }, { item_id: 'B' }] } } });
    for (const parentNode of [miniature, { dataset: { idProduct: '4' } }]) {
      b.doc.emit('click', { ctrlKey: true, target: { tagName: 'A', parentNode } });
    }
    if (revoke) b.consent('denied');
    await flush();
    assert.deepEqual(b.hits.filter(([event]) => event === 'select_item').map(([, data]) => data.items[0].item_id),
      revoke ? [] : ['A', 'B']);
    assert.deepEqual(b.writes, []);
  }
});

test('explicit success matches the most recent button for the same variant', async () => {
  const b = browser();
  await flush();
  const icon = { textContent: 'favorite_border' };
  for (let i = 0; i < 2; i++) {
    const button = { querySelector: () => icon, closest: () => miniature };
    b.doc.emit('click', { target: { closest: selector => selector === '.wishlist-button-add' ? button : null } });
  }
  b.ps.emit('addedToWishlist', { idProduct: 3, idProductAttribute: 7 });
  icon.textContent = 'favorite';
  b.state.mutate();
  b.timers.filter(timer => timer.ms === 1000).forEach(timer => timer.fn());
  await flush();
  assert.deepEqual(b.names(), ['add_to_wishlist']);
});

for (const confirmed of [7, 9]) {
  test('explicit variant ' + confirmed + ' overrides a filled heart even with another dismissed picker', async () => {
    const b = browser();
    await flush();
    for (const attr of ['7', '8']) {
      const icon = { textContent: 'favorite_border' };
      const button = { querySelector: () => icon, closest: () => ({ dataset: { idProduct: '3', idProductAttribute: attr } }) };
      b.doc.emit('click', { target: { closest: selector => selector === '.wishlist-button-add' ? button : null } });
      if (attr === '8') {
        icon.textContent = 'favorite';
        b.state.mutate();
      }
    }
    b.ps.emit('addedToWishlist', { idProduct: 3, idProductAttribute: confirmed });
    b.timers.filter(timer => timer.ms === 1000).forEach(timer => timer.fn());
    await flush();
    assert.deepEqual(b.names(), ['add_to_wishlist']);
    assert.equal(b.requests.at(-1).data.id_product_attribute, String(confirmed));
  });
}

test('new explicit matches and old duplicate signals preserve adjacent pending variants', async () => {
  for (const duplicate of [true, false]) {
    const b = browser();
    await flush();
    const start = b.requests.length;
    for (const attr of ['7', '8']) {
      const icon = { textContent: 'favorite_border' };
      const button = { querySelector: () => icon, closest: () => ({ dataset: { idProduct: '3', idProductAttribute: attr } }) };
      b.doc.emit('click', { target: { closest: selector => selector === '.wishlist-button-add' ? button : null } });
      if ((attr === '7') === duplicate) b.ps.emit('addedToWishlist', { idProduct: 3, idProductAttribute: attr });
      icon.textContent = 'favorite';
      b.state.mutate();
    }
    if (duplicate) b.ps.emit('addedToWishlist', { idProduct: 3, idProductAttribute: 7 });
    b.timers.filter(timer => timer.ms === 1000).forEach(timer => timer.fn());
    await flush();
    assert.deepEqual(b.requests.slice(start).map(request => request.data.id_product_attribute), ['7', '8']);
    assert.deepEqual(b.names(), ['add_to_wishlist', 'add_to_wishlist']);
  }
});
