const assert = require('node:assert/strict');
const { test } = require('node:test');
const { browser, deferred, flush, payload } = require('./browser.cjs');
const account = { signedIn: true, consent: () => 'granted' };

test('direct hrd.consent revocation invalidates pending identity', async () => {
  const wait = deferred();
  const b = browser({ ...account, respond: (_, data) => data.consent && wait.promise });
  await flush();
  assert.equal(b.requests.filter(r => r.data.consent).length, 1);
  b.win.hrd.consent('denied');
  wait.resolve({ ok: true, userId: 7 });
  await flush();
  b.timers.shift().fn();
  await flush();
  assert.deepEqual(b.signals, ['granted', 'denied']);
  assert.deepEqual([b.identities, b.hits], [[], []]);
});

test('continuous grant across bfcache never sends a denial', async () => {
  const b = browser(account);
  await flush();
  b.hide(true);
  b.show();
  await flush();
  assert.equal(b.signals.includes('denied'), false);
  assert.equal(b.state.status, 'granted');
  assert.equal(b.identities.length, 2);
});

test('unsuccessful optimistic grant retries after delay and unlocks private requests once', async () => {
  let attempts = 0;
  const b = browser({ ...account, signal: () => ({ success: ++attempts > 1 }) });
  await flush();
  b.timers.shift().fn();
  await flush();
  assert.equal(attempts, 1);
  assert.equal(b.requests.filter(r => r.data.consent).length, 0);
  b.timers.find(t => t.ms >= 1000).fn();
  await flush();
  assert.equal(attempts, 2);
  assert.equal(b.requests.filter(r => r.data.consent).length, 1);
});

test('bfcache suspension blocks pending identification before restoration', async () => {
  const wait = deferred();
  const b = browser({ ...account, respond: route => route === 'identity' && wait.promise });
  await flush();
  b.hide(true);
  wait.resolve({ ok: true, userId: 7 });
  await flush();
  assert.deepEqual(b.identities, []);
  assert.deepEqual(b.signals, ['granted']);
});

test('token refresh rechecks a live CMP grant before identifying the new session', async () => {
  let expired = false;
  const b = browser({ ...account, respond(route) {
    if (route === 'identity' && !expired) {
      expired = true;
      return { error: 'token' };
    }
  } });
  await flush();
  assert.equal(b.identities.length, 1);
  assert.equal(b.state.status, 'granted');
});

test('a stale grant is corrected while denial is still in flight', async () => {
  const grant = deferred(), denial = deferred();
  const b = browser({ ...account, signal(value, state) {
    state.status = value;
    return (value === 'granted' ? grant : denial).promise.then(() => { state.status = value; });
  } });
  await flush();
  b.consent('denied');
  grant.resolve();
  await flush();
  assert.equal(b.state.status, 'denied');
  assert.deepEqual(b.signals, ['granted', 'denied', 'denied']);
  denial.resolve();
  await flush();
  assert.equal(b.requests.filter(r => r.data.consent).length, 0);
});

test('queued anonymous events cannot inherit a later grant or a new denial', async () => {
  for (const revoke of [true, false]) {
    const b = browser({ late: true, config: { page: 'product', productId: 3 } });
    await flush();
    b.consent('granted');
    if (revoke) b.consent('denied');
    b.load();
    await flush();
    assert.deepEqual(b.names(), []);
  }
});

test('a transferred selection cannot be handed off again by a second late page', async () => {
  const store = new Map([['hardal:shop:select', JSON.stringify({ time: Date.now(), data: { payload } })]]);
  const next = browser({ store, consent: 'granted', late: true });
  await flush();
  assert.equal(store.size, 0);
  next.hide(false);
  assert.equal(store.size, 0);
});

test('saved generic acceptance and analytics-specific overrides use tracker strings', async () => {
  const b = browser({ signedIn: true, consent: { accepted: true } });
  await flush();
  assert.equal(b.scriptsLoaded[0].attrs['data-consent'], 'granted');
  b.doc.emit('updateConsent', { detail: { accepted: true, analytics: false } });
  await flush();
  assert.deepEqual(b.signals, ['granted', 'denied']);
  assert.equal(b.identities.length, 1);
});

test('a successful response without tracker confirmation cannot unlock identity', async () => {
  const b = browser({ ...account, signal(value, state) {
    state.status = 'unknown';
    return { success: true };
  } });
  await flush();
  assert.deepEqual(b.requests.filter(r => r.route === 'identity'), []);
  assert.deepEqual(b.identities, []);
});

test('cache restore applies a saved string denial before resuming', async () => {
  const b = browser({ signedIn: true, consent: 'granted' });
  await flush();
  b.hide(true);
  b.win.hardalAnalyticsConsent = 'denied';
  b.show();
  assert.equal(b.state.status, 'denied');
  await flush();
  assert.deepEqual(b.signals, ['granted', 'denied']);
  assert.equal(b.identities.length, 1);
});
