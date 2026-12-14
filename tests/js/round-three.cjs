module.exports = async function ({ hardal, check, checkDeep, fakeWindow, viewPayload, hatEvent }) {
  const settle = () => new Promise(resolve => setImmediate(resolve));
  const base = { ready: true, scope: 'three', authUrl: '/auth' };
  const shared = fakeWindow().sessionStorage;
  const saved = () => JSON.parse(shared.getItem('hardalanalytics:pending:three'));
  function page() {
    const win = fakeWindow();
    win.sessionStorage = shared;
    const handlers = {};
    win.addEventListener = win.document.addEventListener = (key, fn) => (handlers[key] ||= []).push(fn);
    win.emit = (key, data = { persisted: true }) => handlers[key].forEach(fn => fn(data));
    win.bus = {};
    win.prestashop = { on(key, fn) { win.bus[key] = fn; }, cart: { products: [] } };
    return win;
  }

  const unavailable = page();
  let bootstraps = 0;
  unavailable.fetch = async () => { bootstraps++; throw new Error('offline'); };
  hardal.createBrowserApi(unavailable).boot(base);
  for (let i = 0; i < 8; i++) { await settle(); unavailable._flush(); }
  check(bootstraps === 4, 'unavailable bootstrap shares bounded claim retries');

  const win = page();
  let finish;
  const acks = [];
  const receipt = { name: 'refund', id: 'r', ttl: 58, receipt: 'old', payload: viewPayload };
  win.hrd = { track: () => new Promise(resolve => { finish = resolve; }) };
  require('./browser.cjs')(hardal, win, { http: async (url, data) => {
    if (data.received) acks.push(data.receipt);
    return { ok: true, events: [receipt] };
  } }).boot(base);
  await settle();
  win.emit('pagehide');
  check(!saved().entries.length, 'in-flight receipt excluded from navigation');
  finish({ success: true });
  await settle();
  checkDeep(acks, ['old'], 'in-flight acceptance still acknowledges after pagehide');

  const late = page();
  const delivered = [];
  const leases = [
    { ...receipt, id: 'late', receipt: 'lease-r' },
    { ...receipt, id: 'order', name: 'purchase', receipt: 'lease-p', payload: { transaction_id: 'ORDER' } },
  ];
  hardal.createBrowserApi(late, { http: async (url, data) => {
    if (data.received) delivered.push(data.receipt);
    if (data.resume) {
      const previous = leases.find(entry => entry.receipt === data.resume);
      return { ok: true, events: [{ ...previous, receipt: data.resume + '-renewed' }] };
    }
    return { ok: true, events: leases };
  } }).boot(base);
  await settle();
  const now = Date.now;
  try {
    Date.now = () => now() + 61000;
    late._flush();
    await settle();
    late.hrd = { track: name => delivered.push(name) };
    late._flush();
    await settle();
    late._flush();
    await settle();
    checkDeep(delivered, ['refund', 'lease-r-renewed', 'purchase', 'lease-p-renewed'],
      'expired purchase and refund claims renewed while tracker is late');
  } finally { Date.now = now; }

  for (const owner of ['a', 'b']) {
    const origin = page();
    const hits = [];
    function boot(w, fingerprint) {
      w.fetch = async () => ({ ok: true, json: async () => ({ token: 'fixture', ok: true, owner: fingerprint }) });
      const api = hardal.createBrowserApi(w);
      api.boot(base);
      return api;
    }
    const api = boot(origin, 'a');
    await settle();
    api.queue.enqueue('view_item', { variant: 1 }, { current: () => false });
    api.queue.enqueue('view_item', { variant: 2 });
    origin.emit('pagehide');
    const next = page();
    next.hrd = { track: (name, data) => hits.push(data.variant) };
    boot(next, owner);
    await settle();
    checkDeep(hits, owner === 'a' ? [1, 2] : [], 'completed impressions replay only for matching bootstrap owner ' + owner);
  }

  const identity = { ready: true, identify: true, identityUrl: '/identity' };
  const cmp = page();
  let state = 'denied';
  let complete;
  let identified = 0;
  cmp.hrd = {
    track() {}, consentStatus: () => ({ data: { consent: state } }),
    async consent(choice) { await settle(); state = choice; },
    identify() { identified++; return new Promise(resolve => { complete = resolve; }); },
  };
  const bridge = hardal.createBrowserApi(cmp, { http: async () => ({ ok: true, userId: '7' }) });
  bridge.boot(identity);
  bridge.consent('granted');
  await settle();
  await settle();
  check(identified === 1, 'async consent fulfillment triggers identification');
  bridge.consent('denied');
  await settle();
  state = 'granted';
  if (complete) complete({ success: true });
  await settle();
  await settle();
  check(state === 'denied', 'stale identify completion reconciles revocation');

  const direct = page();
  let directCalls = 0;
  direct.hrd = { track() {}, state: 'denied', consent(choice) { this.state = choice; },
    consentStatus() { return { data: { consent: this.state } }; } };
  hardal.createBrowserApi(direct, { http: async () => ({ ok: true, userId: '7' }) }).boot(identity);
  direct.hrd.consent('granted');
  direct.hrd.identify = () => { directCalls++; };
  direct._flush();
  await settle();
  check(directCalls === 1, 'direct grant retries late identify method');

  const retry = page();
  let attempts = 0;
  let calls = 0;
  retry.hrd = { track() {}, consent() {} };
  retry.hardalAnalyticsConsent = 'granted';
  hardal.createBrowserApi(retry, { http: async () => {
    if (++attempts === 1) throw new Error('offline');
    return { ok: true, userId: '7' };
  } }).boot(identity);
  retry.hrd.consentStatus = () => ({ data: { consent: 'granted' } });
  retry._flush();
  retry.hrd.identify = async () => ({ success: ++calls > 1 });
  for (let i = 0; i < 6; i++) { retry._flush(); await settle(); }
  check(attempts === 3 && calls === 2, 'late identity APIs retry transient endpoint and tracker failures');

  const restored = page();
  let total = 4;
  const deltas = [];
  restored.hrd = { track() {} };
  hardal.createBrowserApi(restored, { http: async (url, data) => {
    if (data && data.scope === 'quantities') return { ok: true, products: [{ id_product: 3, quantity: total }] };
    deltas.push(new URL(url, 'https://shop.example').searchParams.get('quantity'));
    return { ok: true, payload: viewPayload };
  } }).boot({ ready: true, snapshotUrl: '/snap' });
  restored.bus.updateCart(hatEvent('add-to-cart', 1, 5));
  await settle();
  restored.emit('pagehide');
  total = 6;
  restored.emit('pageshow');
  restored.bus.updateCart(hatEvent('add-to-cart', 1, 6));
  await settle();
  checkDeep(deltas, ['1', '1'], 'private initial baseline and already-mutated bfcache refresh');

  const checkout = page();
  checkout.hrd = { track() {} };
  checkout.document.querySelector = () => ({ labels: [{ textContent: 'Card' }] });
  let pending = false;
  const order = { ...base, page: 'order', snapshotUrl: '/snap' };
  checkout.fetch = async (url, request) => {
    if (pending) return new Promise(() => {});
    const body = request.body.get('bootstrap') ? { token: 'fixture', owner: 'customer' }
      : { ok: true, cartId: 8, payload: viewPayload };
    return { ok: true, json: async () => body };
  };
  hardal.createBrowserApi(checkout).boot(order);
  await settle();
  pending = true;
  checkout.bus.termsUpdated();
  checkout.bus.updatedDeliveryForm();
  checkout.emit('pagehide');
  const confirmation = page();
  const payments = [];
  confirmation.fetch = async () => ({ ok: true, json: async () => ({ ok: true, token: 'fixture', owner: 'customer' }) });
  confirmation.hrd = { track: (name, data) => payments.push([name, data.value]) };
  hardal.createBrowserApi(confirmation).boot({ ...order, page: 'order-confirmation' });
  await settle();
  checkDeep(payments, [['add_payment_info', viewPayload.value], ['add_shipping_info', viewPayload.value]],
    'pending payment and delivery retain private order snapshot after cart clears');

  const shop = page();
  const hits = [];
  shop.hrd = { track: (name, data) => hits.push([name, data.shipping_tier]) };
  const http = async () => ({ ok: true, products: [], payload: viewPayload });
  hardal.createBrowserApi(shop, { http }).boot({ ready: true, snapshotUrl: '/snap' });
  shop.emit('click', { target: { closest: s => s.includes('.checkout a') ? {} : null } });
  const canceled = { target: { closest: s => s.includes('proceed-to-checkout') ? {} : null } };
  shop.emit('click', canceled);
  canceled.defaultPrevented = true;
  await settle();
  check(!hits.length, 'unrelated and canceled checkout links ignored');
  shop.emit('click', { target: { closest: s => s.includes('proceed-to-checkout') ? {} : null } });
  await settle();
  check(hits.length === 1 && hits[0][0] === 'begin_checkout', 'real checkout control accepted');
  const carrier = { textContent: 'Express tomorrow 5', querySelector: selector => selector.includes('.carrier-name') && ({ textContent: 'Express' }) };
  const input = { value: '2,', labels: [carrier], getAttribute: () => 'delivery_option[1]' };
  shop.emit('change', { target: input });
  await settle();
  carrier.textContent = 'Express tomorrow 8';
  shop.emit('change', { target: input });
  await settle();
  input.value = '3,';
  shop.emit('change', { target: input });
  await settle();
  checkDeep(hits.filter(h => h[0] === 'add_shipping_info'), Array(2).fill(['add_shipping_info', 'Express']), 'carrier name and stable option id');
  shop.bus.addToWishlist({ idProduct: 4, idProductAttribute: 2 });
  shop.bus.addToWishlist({ idProduct: 4, idProductAttribute: 3 });
  await settle();
  shop.bus.addedToWishlist({ idProduct: 4, idProductAttribute: 2 });
  await settle();
  check(hits.filter(h => h[0] === 'add_to_wishlist').length === 2, 'async wishlist signals deduplicate per combination');
  shop._flush();
  shop.bus.addToWishlist({ idProduct: 4, idProductAttribute: 2 });
  await settle();
  check(hits.filter(h => h[0] === 'add_to_wishlist').length === 3, 'wishlist window expires');
  const add = hatEvent('add-to-cart', 1, 1);
  const item = add.reason.cart.products[0];
  item.reference = '';
  item.id_product_attribute = add.reason.idProductAttribute = 9;
  check(hardal.parseAddedItem(add, 'EUR').fallback.items[0].item_id === 'combination:9', 'JS combination fallback distinct from product 9');
};
