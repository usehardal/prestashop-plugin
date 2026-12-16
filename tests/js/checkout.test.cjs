const assert = require('node:assert/strict');
const { test } = require('node:test');
const { browser, cart, flush } = require('./browser.cjs');

async function checkout() {
  const b = browser({ config: { page: 'order' }, cart: cart(1) });
  await flush();
  b.carrier = { name: 'delivery_option[2]', value: '3,', labels: [{ querySelector: () => ({ textContent: 'Fast' }) }] };
  b.state.inputs['input[name^="delivery_option"]:checked'] = b.carrier;
  b.state.inputs['input[name="payment-option"]:checked'] = { id: 'card', labels: [{ textContent: 'Card' }] };
  return b;
}

test('default choices dispatch synchronously before navigation', async () => {
  for (const [target, name] of [
    [{ id: 'js-delivery' }, 'add_shipping_info'],
    [{ closest: selector => selector.includes('#checkout-payment-step') }, 'add_payment_info'],
  ]) {
    const b = await checkout();
    const count = b.requests.length;
    b.doc.emit('submit', { target });
    b.hide(false);
    assert.deepEqual(b.names(), ['begin_checkout', name]);
    assert.equal(b.hits[1][1].value, 1.235);
    await flush();
    assert.equal(b.requests.length, count);
  }
});

test('confirmation button counts even when payment module submits programmatically', async () => {
  const b = await checkout();
  b.doc.emit('click', { target: { closest: selector => selector === '#payment-confirmation button' } });
  assert.deepEqual(b.names(), ['begin_checkout', 'add_payment_info']);
});

test('terms initialization and rejection never select payment', async () => {
  const b = await checkout();
  for (const isChecked of [true, false]) b.ps.emit('termsUpdated', { isChecked });
  await flush();
  assert.deepEqual(b.names(), ['begin_checkout']);
});

test('packaging updates never select shipping', async () => {
  const b = await checkout();
  for (const name of ['gift', 'recyclable']) {
    b.doc.emit('change', { target: { name } });
    b.ps.emit('updatedDeliveryForm');
  }
  await flush();
  assert.deepEqual(b.names(), ['begin_checkout']);
});

test('carrier uses merchandise from the delivery update', async () => {
  const b = await checkout();
  const count = b.requests.length;
  b.doc.emit('change', { target: b.carrier });
  await flush();
  assert.equal(b.requests.length, count);
  b.state.cart = cart(2);
  b.state.cart.payload.coupon = 'NEW';
  b.ps.emit('updatedDeliveryForm', { resp: { hardal: b.state.cart }, deliveryOption: [{ contains: node => node === b.carrier }] });
  await flush();
  assert.deepEqual(b.names(), ['begin_checkout', 'add_shipping_info']);
  assert.equal(b.hits[1][1].coupon, 'NEW');
});

test('checkout and cart pages, carrier and payment IDs deduplicate duplicate theme events', async () => {
  const b = browser({ config: { page: 'order' }, cart: cart(2), consent: 'granted' });
  await flush();
  const carrier = { name: 'delivery_option[2]', value: '3,', labels: [{ querySelector: () => ({ textContent: 'Fast' }) }] };
  const payment = { name: 'payment-option', id: 'payment-option-1', labels: [{ textContent: 'Card' }] };
  b.state.inputs['input[name^="delivery_option"]:checked'] = carrier;
  b.state.inputs['input[name="payment-option"]:checked'] = payment;
  b.doc.emit('change', { target: carrier });
  b.ps.emit('updatedDeliveryForm', { resp: { hardal: b.state.cart }, deliveryOption: [{ contains: node => node === carrier }] });
  b.doc.emit('change', { target: payment });
  b.ps.emit('termsUpdated');
  await flush();
  carrier.value = '4,';
  payment.id = 'payment-option-2';
  payment.labels[0].textContent = 'Transfer';
  b.doc.emit('change', { target: carrier });
  b.ps.emit('updatedDeliveryForm', { resp: { hardal: b.state.cart }, deliveryOption: [{ contains: node => node === carrier }] });
  b.doc.emit('change', { target: payment });
  b.ps.emit('termsUpdated');
  await flush();
  assert.deepEqual(b.names(), ['begin_checkout', 'add_shipping_info', 'add_payment_info', 'add_shipping_info', 'add_payment_info']);
  assert.equal(b.hits[1][1].shipping_tier, 'Fast');
  assert.equal(b.hits[2][1].payment_type, 'Card');
  assert.equal(b.hits[0][1].coupon, 'SAVE');
  const repeat = browser({ config: { page: 'order' }, cart: cart(2), consent: 'granted' });
  const view = browser({ config: { page: 'cart' }, cart: cart(2) });
  await flush();
  assert.deepEqual(repeat.names(), ['begin_checkout']);
  assert.deepEqual(view.names(), ['view_cart']);
  assert.equal(view.hits[0][1].coupon, undefined);
});

test('payment follows module and label across option renumbering', async () => {
  const b = await checkout();
  const option = { name: 'payment-option', labels: [{ textContent: 'Card' }] };
  for (const [id, moduleName] of [['1', 'bank'], ['2', 'bank'], ['2', 'wallet']]) {
    b.doc.emit('change', { target: { ...option, id: 'payment-option-' + id, dataset: { moduleName } } });
    await flush();
    assert.equal(b.names().length, moduleName === 'bank' ? 2 : 3);
  }
  assert.deepEqual(b.names(), ['begin_checkout', 'add_payment_info', 'add_payment_info']);
});

test('successful cart update with a stock warning sends the confirmed delta', async () => {
  const b = browser({ cart: cart(1) });
  await flush();
  b.state.cart = cart(2);
  b.ps.emit('updateCart', { resp: { hardal: b.state.cart, success: true, errors: 'Low stock', id_product: 3, id_product_attribute: 7, quantity: 2 } });
  await flush();
  assert.deepEqual(b.names(), ['add_to_cart']);
  assert.equal(b.hits[0][1].items[0].quantity, 1);
});

test('core payment methods send translated labels', async () => {
  const paymentModules = ['ps_wirepayment', 'ps_cashondelivery', 'ps_checkpayment'];
  const b = browser({ config: { page: 'order' }, cart: cart(1) });
  await flush();
  for (const moduleName of paymentModules) {
    b.doc.emit('change', { target: { name: 'payment-option', dataset: { moduleName },
      labels: [{ textContent: 'Translated payment label' }] } });
    await flush();
    assert.equal(b.hits.at(-1)[1].payment_type, 'Translated payment label');
  }
});

test('a page restored from bfcache does not measure against its stale cart', () => {
  const b = browser({ cart: cart(1) });
  b.hide(true);
  b.show();
  // Two units were added on another page; reducing the real quantity from 3 to 2 here.
  b.ps.emit('updateCart', { resp: { hardal: cart(2), id_product: 3, id_product_attribute: 7, quantity: 2 } });
  assert.deepEqual(b.names(), []);
  b.ps.emit('updateCart', { resp: { hardal: cart(1), id_product: 3, id_product_attribute: 7, quantity: 1 } });
  assert.deepEqual(b.names(), ['remove_from_cart']);
  assert.equal(b.hits[0][1].items[0].quantity, 1);
});

test('unavailable baseline suppresses ambiguous changes and a later valid update recovers', () => {
  const b = browser({ cart: { ok: false, empty: false, keys: null } });
  for (const quantity of [2, 3]) {
    b.ps.emit('updateCart', { resp: { hardal: cart(quantity), id_product: 3, id_product_attribute: 7, quantity } });
  }
  assert.deepEqual(b.names(), ['add_to_cart']);
  assert.equal(b.hits[0][1].items[0].quantity, 1);
});
