const assert = require('node:assert/strict');
const { test } = require('node:test');
const { browser, cart, deferred, flush, payload } = require('./browser.cjs');
const granted = 'granted';
const denied = 'denied';
const account = { signedIn: true, config: { identify: true }, consent: () => 'granted' };

test('a stale consent bridge skips shared-bus consent listeners', async () => {
  const b = browser({ beforeEvents(win) {
    const create = win.HardalConsent;
    win.HardalConsent = (...args) => {
      const bridge = create(...args);
      delete bridge.consentEvent;
      return bridge;
    };
  } });
  await flush();
  b.ps.emit('cookieConsent', { consent: granted });
  b.ps.emit('updateConsent', { consent: granted });
  assert.deepEqual(b.signals, []);
});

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

test('identify requires explicit enablement even with a URL and granted consent', async () => {
  for (const identify of [undefined, false]) {
    const b = browser({ ...account, config: { identify } });
    await flush();
    assert.equal(b.requests.some(r => r.data.consent), false);
    assert.deepEqual(b.identities, []);
  }
});

test('generic acceptance leaves consent unknown until an explicit category decides', async () => {
  const b = browser({ signedIn: true, consent: { accepted: true }, config: { identify: true, page: 'order' }, cart: cart(1) });
  await flush();
  assert.equal(b.scriptsLoaded[0].attrs['data-consent'], undefined);
  assert.deepEqual(b.names(), ['begin_checkout']);
  b.ps.emit('updateConsent', 'granted');
  b.ps.emit('cookieConsent', { consent: granted });
  b.win.emit('updateConsent', { detail: { consent: granted } });
  b.win.emit('cookieConsent', { detail: { consent: { accepted: true } } });
  b.doc.emit('updateConsent', { detail: { accepted: true } });
  b.ps.emit('cookieConsent', { accepted: true, consent: 'granted' });
  await flush();
  assert.equal(b.state.status, 'unknown');
  assert.deepEqual(b.signals, []);
  assert.deepEqual(b.identities, []);
  assert.equal(b.requests.some(r => r.data.consent), false);
  b.ps.emit('updateConsent', { accepted: false, detail: { consent: { analytics: true } } });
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
  const b = browser({ ...account, consent: 'granted' });
  await flush();
  b.hide(true);
  b.win.hardalAnalyticsConsent = 'denied';
  b.show();
  assert.equal(b.state.status, 'denied');
  await flush();
  assert.deepEqual(b.signals, ['granted', 'denied']);
  assert.equal(b.identities.length, 1);
});

test('psgdpr accepts only Hardal checkbox, CMP events revoke', async () => {
  const b = browser({ signedIn: true, config: { identify: true } });
  await flush();
  b.doc.emit('change', { target: { id: 'psgdpr_consent_checkbox_1', checked: true } });
  assert.deepEqual(b.requests.filter(r => r.data.consent), []);
  b.doc.emit('change', { target: { id: 'psgdpr_consent_checkbox_19', checked: true } });
  await flush();
  assert.deepEqual(JSON.parse(JSON.stringify(b.identities)), [['7', { phone: 1234 }]]);
  b.ps.emit('updateConsent', { analytics_storage: denied });
  assert.equal(b.state.status, denied);
  b.win.emit('cookieConsent', { detail: { accepted: true } });
  await flush();
  assert.equal(b.state.status, denied);
  assert.equal(b.identities.length, 1);
  b.ps.emit('updateConsent', { accepted: false, statistics: true });
  await flush();
  assert.equal(b.state.status, granted);
  assert.equal(b.identities.length, 2);
  b.ps.emit('updateConsent', { accepted: false });
  assert.equal(b.state.status, denied);
});

test('out-of-order grants and denials converge to latest choice', async () => {
  for (const choice of [granted, denied]) {
    const wait = deferred();
    let pause = false;
    const b = browser({ signedIn: true, config: { identify: true }, signal(value, state) {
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

test('Hardal API and saved getter accept explicit consent objects', async () => {
  for (const getter of [true, false]) {
    const b = browser({ ...account, consent: getter ? () => ({ consent: granted }) : undefined });
    if (!getter) {
      b.consent({ accepted: true });
      await flush();
      assert.deepEqual(b.signals, []);
      b.consent({ consent: granted });
    }
    await flush();
    assert.deepEqual(b.signals, [granted]);
    assert.equal(b.identities.length, 1);
  }
});

for (const getter of [true, false]) {
  test(`${getter ? 'Saved getter' : 'Hardal API'} ignores ambiguous consent grants`, async () => {
    for (const extra of [
      { analytics: 'unknown' }, { analytics_storage: 'unknown' }, { statistics: 'unknown' },
      { analytics: null }, { accepted: true }, { detail: { analytics: 'unknown' } },
    ]) {
      const value = { ...extra, consent: granted };
      const b = browser({ ...account, consent: getter ? () => value : undefined });
      if (!getter) b.consent(value);
      await flush();
      assert.equal(b.state.status, 'unknown', JSON.stringify(value));
      assert.deepEqual(b.signals, []);
      assert.deepEqual(b.identities, []);
    }
  });
}
