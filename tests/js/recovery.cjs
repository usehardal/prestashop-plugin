const browser = require('./browser.cjs');
module.exports = async function ({ hardal, check, checkDeep, fakeWindow, viewPayload }) {
  const settle = () => new Promise(resolve => setImmediate(resolve));
  const shared = fakeWindow();
  const config = { ready: true, scope: 'recover', snapshotUrl: '/snap' };
  function page() {
    const win = fakeWindow();
    win.location = { search: '?id_cart=7&key=private', hash: '#/8-red' };
    win.sessionStorage = shared.sessionStorage;
    win.localStorage = shared.localStorage;
    const handlers = {};
    win.addEventListener = (key, fn, capture) => {
      const listeners = handlers[key] ||= [];
      if (capture) listeners.unshift(fn);
      else listeners.push(fn);
    };
    win.emit = key => handlers[key].forEach(fn => fn({ persisted: true }));
    win.bus = {};
    win.prestashop = { on(key, fn) { win.bus[key] = fn; } };
    return win;
  }
  const events = [];
  const hrd = { consent() {}, track(name) { events.push(name); return Promise.resolve({ success: true }); } };
  for (const settings of [{ page: 'product', productId: 3 },
    { page: 'category', list: { products: ['4-5'], item_list_id: 'tops', item_list_name: 'Tops' } }]) {
    const old = page();
    browser(hardal, old, { http: () => new Promise(() => {}) }).boot({ ...config, ...settings });
    await settle();
    old.emit('pagehide');
    const next = page();
    next.hrd = hrd;
    let request;
    browser(hardal, next, { http: async url => {
      if (url !== '/snap') request = url;
      return { ok: true, payload: viewPayload };
    } }).boot(config);
    await settle();
    check(settings.list ? request.includes('products=4-5') && request.includes('item_list_name=Tops')
      : request.includes('attributes=8'), settings.page + ' replay retains original selection');
  }
  checkDeep(events, ['view_item', 'view_item_list'], 'unresolved catalog impressions survive navigation');

  const delivery = { ...config, authUrl: '/auth' };
  const confirmation = page();
  confirmation.fetch = () => new Promise(() => {});
  hardal.createBrowserApi(confirmation).boot({ ...delivery, page: 'order-confirmation' });
  confirmation.emit('pagehide');
  const recovered = page();
  const recoveredLog = [];
  let accept = false;
  recovered.hrd = { track: async name => { recoveredLog.push(name); return { success: accept }; } };
  const retryApi = hardal.createBrowserApi(recovered, { http: async (url, data) => {
    if (data.received) recoveredLog.push(data.receipt);
    return { ok: true, events: [{ id: 'early', name: 'purchase', ttl: 58, receipt: 'early-receipt',
      payload: { ...viewPayload, transaction_id: 'EARLY' } }] };
  } });
  retryApi.boot(delivery);
  await settle();
  checkDeep(recoveredLog, ['purchase'], 'navigation during bootstrap recovers server purchase without premature acknowledgement');
  accept = true;
  recovered._flush();
  await settle();
  checkDeep(recoveredLog, ['purchase', 'purchase', 'early-receipt'], 'purchase acknowledgement follows successful retry');
  const old = page();
  const purchase = { id: 'purchase1', receipt: 'lease1', name: 'purchase', ttl: 58,
    payload: { ...viewPayload, transaction_id: 'ORDER' } };
  browser(hardal, old, { http: async () => ({ ok: true, events: [purchase] }) })
    .boot({ ...delivery, page: 'order-confirmation' });
  await settle();
  old.emit('pagehide');
  const transferred = shared.sessionStorage.getItem('hardalanalytics:pending:recover');
  check(!transferred.includes('ORDER') && !transferred.includes('private') && transferred.includes('lease1'),
    'replay stores only opaque lease');
  const next = page();
  next.hrd = hrd;
  const receipts = [];
  browser(hardal, next, { http: async (url, data) => {
    if (data.received) receipts.push(data.receipt);
    if (data.resume === 'lease1') return { ok: true, events: [{ ...purchase, receipt: 'lease2' }] };
    return { ok: true, events: [] };
  } }).boot(delivery);
  await settle();
  checkDeep(receipts, ['lease2'], 'replayed purchase acknowledges renewed lease off confirmation');
  check(!JSON.stringify(receipts).includes('private'), 'replay never needs order key');

  const win = page();
  const line = (custom, quantity) => ({ id_product: '3', id_product_attribute: '7', id_customization: custom, quantity });
  win.prestashop.cart = { products: [line(1, 8), line(2, 99)] };
  const requests = [];
  win.hrd = hrd;
  let tokens = 0;
  let quantities = 0;
  let reject = true;
  win.fetch = async (url, request) => {
    let body = { ok: true };
    if (request.body.get('bootstrap')) body.token = 't' + (++tokens);
    else if (reject) { body = { error: 'token', ok: false }; reject = false; }
    else if (request.body.get('scope') === 'quantities') body.products = [line(1, 8), line(2, ++quantities === 1 ? 2 : 6)];
    else if (url.includes('?')) {
      requests.push(new URL(url, 'https://shop.example').searchParams);
      body.payload = viewPayload;
    }
    return { ok: true, json: async () => body };
  };
  hardal.createBrowserApi(win).boot(delivery);
  await settle();
  check(tokens === 2, 'token rejection retries once');
  win.bus.updateCart({ reason: { downUrl: '/cart?down=1' },
    resp: { success: true, id_product: 3, id_product_attribute: 7, id_customization: 2, quantity: 1 } });
  await settle();
  check(requests[0].get('id_customization') === '2' && requests[0].get('quantity') === '1'
    && events.at(-1) === 'remove_from_cart', 'Classic response identifies customized decrement');
  check(win.prestashop.cart.products[1].quantity === 99, 'private baseline does not mutate cached cart');
  win.emit('pagehide');
  win.emit('pageshow');
  win.bus.updateCart({ resp: { success: true, id_product: 3, id_product_attribute: 7, id_customization: 2, quantity: 7 } });
  await settle();
  check(tokens === 3 && requests[1].get('quantity') === '1' && events.at(-1) === 'add_to_cart',
    'BFCache refreshes token and quantities before response-only update');
  win.bus.updateCart({ reason: { linkAction: 'delete-from-cart', idProduct: '3', idProductAttribute: '7', idCustomization: '2' },
    resp: new Response(null, { status: 200 }) });
  await settle();
  check(requests[2].get('quantity') === '7' && requests[2].get('id_customization') === '2',
    'Hummingbird raw Response deletes only selected customization');

  const checkout = page();
  checkout.hrd = hrd;
  let count = 0;
  checkout.document.querySelector = () => ({ labels: [{ textContent: 'Card' }] });
  hardal.createBrowserApi(checkout, { http: async (url, data) => data.scope === 'quantities' ? { ok: true, products: [] } : ({ ok: ++count > 1, payload: viewPayload }) }).boot(config);
  checkout.bus.termsUpdated();
  await settle();
  checkout.bus.termsUpdated();
  checkout.bus.termsUpdated();
  await settle();
  checkout.bus.termsUpdated();
  await settle();
  check(count === 2 && events.filter(name => name === 'add_payment_info').length === 1, 'payment label retries failure and collapses pending and delivered repeats');

  const redirected = page();
  redirected.hrd = hrd;
  redirected.document.querySelector = checkout.document.querySelector;
  hardal.createBrowserApi(redirected, { http: async () => ({ ok: true, payload: viewPayload }) }).boot(config);
  redirected.bus.termsUpdated();
  await settle();
  check(events.filter(name => name === 'add_payment_info').length === 1, 'payment selection survives step redirect without double counting');
  let shippingAttempts = 0;
  const carrier = page();
  carrier.hrd = hrd;
  carrier.document.querySelector = () => ({ labels: [{ textContent: 'Express' }] });
  hardal.createBrowserApi(carrier, { http: async (url, data) => {
    if (data.scope === 'quantities') return { ok: true, products: [] };
    if (!shippingAttempts++) throw new Error('offline');
    return { ok: true, payload: viewPayload };
  } }).boot(config);
  carrier.bus.updatedDeliveryForm();
  await settle();
  carrier.bus.updatedDeliveryForm();
  await settle();
  check(shippingAttempts === 2 && events.filter(name => name === 'add_shipping_info').length === 1,
    'carrier label retries after network failure');
};
