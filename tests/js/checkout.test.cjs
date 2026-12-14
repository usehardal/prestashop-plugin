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

test('carrier waits for delivery update before requesting merchandise', async () => {
  const b = await checkout();
  const count = b.requests.length;
  b.doc.emit('change', { target: b.carrier });
  await flush();
  assert.equal(b.requests.length, count);
  b.state.cart = cart(2);
  b.state.cart.payload.coupon = 'NEW';
  b.ps.emit('updatedDeliveryForm');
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
  b.ps.emit('updatedDeliveryForm');
  b.doc.emit('change', { target: payment });
  b.ps.emit('termsUpdated');
  carrier.value = '4,';
  payment.id = 'payment-option-2';
  b.doc.emit('change', { target: carrier });
  b.ps.emit('updatedDeliveryForm');
  b.doc.emit('change', { target: payment });
  b.ps.emit('termsUpdated');
  await flush();
  assert.deepEqual(b.names(), ['begin_checkout', 'add_shipping_info', 'add_payment_info', 'add_shipping_info', 'add_payment_info']);
  assert.equal(b.hits[1][1].shipping_tier, 'Fast');
  assert.equal(b.hits[2][1].payment_type, 'Card');
  assert.equal(b.hits[0][1].coupon, 'SAVE');
  const repeat = browser({ config: { page: 'order' }, cart: cart(2), consent: 'granted', store: b.store });
  const view = browser({ config: { page: 'cart' }, cart: cart(2) });
  await flush();
  assert.deepEqual(repeat.names(), []);
  assert.deepEqual(view.names(), ['view_cart']);
  assert.equal(view.hits[0][1].coupon, undefined);
});

test('submitting during the carrier snapshot cannot lock in the old coupon', async () => {
  const b = await checkout();
  b.doc.emit('change', { target: b.carrier });
  b.state.cart = cart(2);
  b.state.cart.payload.coupon = 'NEW';
  b.ps.emit('updatedDeliveryForm');
  b.doc.emit('submit', { target: { id: 'js-delivery' } });
  await flush();
  assert.deepEqual(b.names(), ['begin_checkout', 'add_shipping_info']);
  assert.equal(b.hits[1][1].coupon, 'NEW');
});
