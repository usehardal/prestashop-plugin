module.exports = async function ({ hardal, check, checkDeep, fakeWindow, viewPayload, hatEvent }) {
  const settle = () => new Promise(resolve => setImmediate(resolve));
  const config = { ready: true, scope: 'four', snapshotUrl: '/snap', currency: 'EUR' };
  function page() {
    const win = fakeWindow();
    const handlers = {};
    win.addEventListener = win.document.addEventListener = (key, fn) => (handlers[key] ||= []).push(fn);
    win.emit = (key, data = { persisted: true }) => handlers[key].forEach(fn => fn(data));
    win.bus = {};
    win.prestashop = { on(key, fn) { win.bus[key] = fn; } };
    win.hits = [];
    win.hrd = {
      state: 'granted', consentStatus() { return { data: { consent: this.state } }; },
      consent(state) { this.state = state; if (state === 'denied') this.user = ''; },
      identify(user) { this.user = user; },
      track(name, payload) { win.hits.push([name, payload, this.user]); },
    };
    return win;
  }

  const identity = { ready: true, identify: true, identityUrl: '/identity' };
  const direct = page();
  direct.hardalAnalyticsConsent = 'granted';
  const tracker = direct.hrd;
  direct.hrd = null;
  hardal.createBrowserApi(direct, { http: async () => ({ ok: true, userId: 'A' }) }).boot(identity);
  direct.hrd = tracker;
  tracker.consent('denied');
  direct._flush();
  await settle();
  check(tracker.state === 'denied' && !tracker.user, 'direct denial wins before first poll');

  const old = page();
  old.sessionStorage = null;
  old.hardalAnalyticsConsent = () => 'granted';
  let owner = 'A';
  let requests = 0;
  let resolveJob;
  const http = async url => {
    if (url !== '/identity') return new Promise(resolve => { resolveJob = resolve; });
    requests++;
    return owner === 'A' ? { ok: true, userId: owner } : { ok: false };
  };
  http.bootstrap = async () => ({ owner });
  const api = hardal.createBrowserApi(old, { http });
  api.boot({ ...config, ...identity });
  await settle();
  check(old.hrd.user === 'A', 'initial customer identified');
  old.bus.addToWishlist({ idProduct: 3 });
  const active = old.hrd;
  old.hrd = null;
  api.trackPurchase({ transaction_id: 'private' });
  old.emit('pagehide');
  owner = 'guest';
  old.hrd = active;
  old.emit('pageshow');
  old._flush();
  await settle();
  resolveJob({ ok: true, payload: viewPayload });
  for (let i = 0; i < 5; i++) { old._flush(); await settle(); }
  check(!old.hits.length, 'owner change drops memory purchase and unresolved job before pump');
  api.queue.enqueue('search', {});
  check(old.hits.at(-1)[2] === '' && active.state === 'granted', 'live grant restores without old userId');
  check(requests === 2, 'anonymous identity response stops retries');

  const delayed = page();
  let releaseClaim;
  let session = 'first';
  const claim = async () => session === 'first' ? new Promise(resolve => { releaseClaim = resolve; }) : { ok: true };
  claim.bootstrap = async () => ({ owner: session });
  hardal.createBrowserApi(delayed, { http: claim }).boot({ ready: true, authUrl: '/auth' });
  await settle();
  delayed.emit('pagehide');
  session = 'next';
  delayed.emit('pageshow');
  await settle();
  releaseClaim({ ok: true, events: [{ name: 'purchase', payload: { transaction_id: 'old' }, ttl: 50 }] });
  await settle();
  check(!delayed.hits.length, 'late claim cannot enter the restored owner queue');

  const switched = page();
  switched.hardalAnalyticsConsent = 'granted';
  let account = 'A';
  switched.fetch = async (url, request) => {
    const body = request.body.get('bootstrap') ? { token: account, owner: account }
      : request.headers['X-Hardal-Token'] !== account ? { error: 'token' }
      : url === '/identity' ? { ok: true, userId: account } : { ok: true, payload: viewPayload };
    return { ok: true, json: async () => body };
  };
  hardal.createBrowserApi(switched).boot({ ...config, ...identity, authUrl: '/auth' });
  await settle();
  account = 'B';
  switched.bus.addToWishlist({ idProduct: 3 });
  await settle();
  check(switched.hrd.user === 'B' && !switched.hits.some(h => h[2] === 'A'), 'token refresh resets identity on account switch');

  const fast = page();
  const key = 'hardalanalytics:pending:four';
  fast.sessionStorage.setItem(key, 'existing');
  fast.fetch = () => new Promise(() => {});
  hardal.createBrowserApi(fast).boot({ ...config, authUrl: '/auth' });
  fast.emit('pagehide');
  check(fast.sessionStorage.getItem(key) === 'existing', 'navigation before bootstrap preserves replay');

  const stale = page();
  let finish;
  const cart = async (url, data) => data.scope === 'quantities' ? { ok: true, products: [] }
    : new Promise(resolve => { finish = resolve; });
  cart.bootstrap = async () => ({ owner: 'A' });
  hardal.createBrowserApi(stale, { http: cart }).boot({ ...config, page: 'cart' });
  await settle();
  stale.emit('pagehide');
  check(!stale.sessionStorage.getItem(key).includes('view_cart'), 'unresolved cart impression never transfers');
  const order = page();
  hardal.createBrowserApi(order, { http: cart }).boot({ ...config, page: 'order' });
  await settle();
  order.bus.updateCart({});
  finish({ ok: true, payload: viewPayload });
  await settle();
  check(!order.hits.length, 'invalidated checkout response cannot emit');

  const pay = page();
  const input = { id: 'card1', labels: [{ textContent: 'Card' }], getAttribute: () => 'payment-option' };
  pay.document.querySelector = () => input;
  hardal.createBrowserApi(pay, { http: async () => ({ ok: true, payload: viewPayload }) }).boot(config);
  pay.emit('change', { target: input });
  await settle();
  pay.bus.termsUpdated();
  input.id = 'card2';
  pay.bus.termsUpdated();
  await settle();
  checkDeep(pay.hits.map(h => h[1].payment_type), ['Card', 'Card'], 'payment signals deduplicate by option');

  async function mutations(products, events, queued = false) {
    const win = page();
    const http = async (url, data) => data ? { ok: !!products, products } : { ok: true, payload: viewPayload };
    hardal.createBrowserApi(win, { http }).boot(config);
    if (!queued) await settle();
    events.forEach(win.bus.updateCart);
    await settle();
    return win.hits.map(([name, body]) => [name, body.value]);
  }
  const add = n => hatEvent('add-to-cart', 1, n);
  const line = { id_product: 3, quantity: 2, name: 'Hat', price_tax_excl: 7 };
  checkDeep(await mutations([line], [add(1), add(2)], true), [['add_to_cart', 10], ['add_to_cart', 10]], 'refresh includes both additions');
  const ambiguous = add(6);
  delete ambiguous.reason.quantity;
  checkDeep(await mutations(null, [ambiguous]), [], 'failed baseline never counts resulting total');
  const another = { reason: { linkAction: 'add-to-cart', idProduct: 4 }, resp: { quantity: 9 } };
  checkDeep(await mutations(null, [ambiguous, another]), [], 'partial baseline stays unknown for other products');
  const both = { reason: { downUrl: '/down', upUrl: '/up' }, resp: { id_product: 3, quantity: 4 } };
  checkDeep(await mutations([{ ...line, quantity: 4 }], [both], true), [], 'both URLs cannot establish direction');
  checkDeep(await mutations([line], [hatEvent('remove-from-cart', 1, 1)]), [['remove_from_cart', 7]], 'removal uses price before threshold change');
  const tier = page();
  const priced = async (url, data) => {
    if (data) return { ok: true, products: [line] };
    const quantity = new URL(url, 'https://shop.example').searchParams.get('price_quantity');
    const price = quantity === '3' && tier.hits.length === 0 ? 5 : 7;
    return { ok: true, payload: { currency: 'EUR', value: price, items: [{ item_id: 'hat', item_name: 'Hat', price, quantity: 1 }] } };
  };
  hardal.createBrowserApi(tier, { http: priced }).boot(config);
  await settle();
  tier.bus.updateCart({ resp: { id_product: 3, quantity: 3 } });
  await settle();
  tier.bus.updateCart({ resp: { id_product: 3, quantity: 2 } });
  await settle();
  checkDeep(tier.hits.map(h => h[1].value), [5, 5], 'quantity-only increment retains discounted unit for next removal');
  checkDeep(await mutations([{ ...line, id_customization: 9 }], [{
    reason: { linkAction: 'delete-from-cart', idProduct: 3, idCustomization: 9 }, resp: { quantity: 0 },
  }]), [['remove_from_cart', 14]], 'deleted customization retains private price');
};
