const browser = require('./browser.cjs');
module.exports = async function ({ hardal, check, checkDeep, fakeWindow, viewPayload }) {
  const settle = () => new Promise(resolve => setImmediate(resolve));
  const shared = fakeWindow();
  function page() {
    const win = fakeWindow();
    win.sessionStorage = shared.sessionStorage;
    win.localStorage = shared.localStorage;
    const callbacks = {};
    win.addEventListener = (name, fn) => (callbacks[name] ||= []).push(fn);
    win.emit = name => callbacks[name].forEach(fn => fn({ persisted: true }));
    win.bus = {};
    win.prestashop = { on(name, fn) { win.bus[name] = fn; }, cart: { products: [] } };
    win.location = { search: '' };
    return win;
  }
  const config = { ready: true, scope: 'shop', snapshotUrl: '/snapshot' };
  const first = page();
  let calls = 0;
  const sent = [];
  first.hrd = { track() {
    calls++;
    if (calls === 1) return Promise.resolve({ success: false });
    if (calls === 2) return Promise.reject(new Error('offline'));
    return Promise.resolve({ success: true });
  } };
  const queue = hardal.createQueue({ getHrd: () => first.hrd, schedule: first.setTimeout, sent: e => sent.push(e.name) });
  queue.enqueue('purchase', { transaction_id: 'retry' });
  await settle();
  check(!sent.length && queue.pending().length === 1, 'negative tracker result retains purchase');
  first._flush();
  await settle();
  first._flush();
  await settle();
  check(calls === 3 && sent.length === 1, 'rejection retries until confirmed handoff');

  const failing = page();
  let failures = 0;
  const blocked = hardal.createQueue({ getHrd: () => ({ track: async () => {
    failures++;
    return { success: true, data: { accepted: false } };
  } }), schedule: failing.setTimeout, sent: () => sent.push('unexpected') });
  blocked.enqueue('refund', {});
  for (let i = 0; i < 10; i++) {
    await settle();
    failing._flush();
  }
  check(failures === 5 && sent.length === 1 && !blocked.pending().length, 'explicit nonacceptance exhausts bounded retries without acknowledgement');

  let cartId = 1;
  const events = [];
  const snapshot = async () => ({ ok: true, payload: viewPayload, cartId });
  for (const id of [1, 1, 1, 2]) {
    const win = page();
    cartId = id;
    win.hrd = { track: name => events.push(name) };
    hardal.createBrowserApi(win, { http: snapshot }).boot({ ...config, page: 'order' });
    await settle();
  }
  checkDeep(events, ['begin_checkout', 'begin_checkout'], 'checkout redirects deduplicate per cart');

  const old = page();
  let savedDecision = 'granted';
  old.hardalAnalyticsConsent = () => savedDecision;
  old.hrd = { track() {}, consent(state) { this.state = state; }, identify() {},
    consentStatus() { return { data: { consent: this.state } }; } };
  let identities = 0;
  hardal.createBrowserApi(old, { http: async url => { if (url === '/identity') identities++; return { ok: false }; } })
    .boot({ ...config, identify: true, identityUrl: '/identity' });
  await settle();
  old.emit('pagehide');
  savedDecision = 'denied';
  old.emit('pageshow');
  await settle();
  check(identities === 1 && old.hrd.state === 'denied', 'BFCache rechecks CMP before identity');

  old.emit('pagehide');
  old.hardalAnalyticsConsent = 'granted';
  old.emit('pageshow');
  await settle();
  check(identities === 1 && old.hrd.state === 'denied', 'frozen literal grant cannot authorize identity on restore');

  const busy = page();
  const api = browser(hardal, busy, { http: () => new Promise(() => {}) });
  api.boot({ ...config, page: 'order' });
  await settle();
  for (let i = 0; i < 120; i++) api.queue.enqueue('view_item', { i });
  busy.emit('pagehide');
  const saved = JSON.parse(shared.sessionStorage.getItem('hardalanalytics:pending:shop'));
  check(saved.entries.length === 100 && saved.entries.some(e => e.name === 'begin_checkout'), 'shared limit protects checkout job');
};
