const assert = require('node:assert/strict');
const { test } = require('node:test');
const { browser, cart, deferred, flush } = require('./browser.cjs');
const granted = 'granted';
const denied = 'denied';
const identity = { userId: '7', traits: { phone: '+1 234' } };
const account = { config: { accountEvent: 'login', identity }, consent: () => 'granted' };

for (const accountEvent of ['login', 'sign_up']) {
  test(accountEvent + ' requires a server event, identifies once after confirmation', async () => {
    const b = browser({ config: { accountEvent, identity } });
    b.ps.emit(accountEvent);
    assert.deepEqual(b.hits, [[accountEvent, { method: 'PrestaShop' }]]);
    assert.deepEqual(b.identities, []);
    await b.consent(granted);
    await b.consent(denied);
    await b.consent(granted);
    assert.equal(b.identities.length, 1);
    const next = browser({ config: { identity, savedGrant: true } });
    next.ps.emit(accountEvent);
    await flush();
    assert.deepEqual(next.signals, [granted]);
    assert.deepEqual(next.identities, []);
    assert.deepEqual(next.hits, []);
  });
}

test('a tracker started with the stored grant gets no consent call and still identifies', async () => {
  const b = browser({ config: { ...account.config, savedGrant: true }, tagConsent: granted });
  b.ps.emit('login');
  await flush();
  assert.deepEqual(b.signals, []);
  assert.equal(b.identities.length, 1);
});

test('unticking the psgdpr box records the withdrawal once and denies', async () => {
  const withdrawUrl = 'https://shop.example/module/hardalanalytics/withdraw';
  const b = browser({ config: { savedGrant: true, withdrawUrl }, tagConsent: granted });
  b.doc.emit('change', { target: { id: 'psgdpr_consent_checkbox_19', checked: false } });
  await flush();
  assert.deepEqual(b.signals, [denied]);
  assert.deepEqual(b.beacons, [withdrawUrl]);
  b.doc.emit('change', { target: { id: 'psgdpr_consent_checkbox_19', checked: true } });
  await flush();
  assert.deepEqual(b.beacons, [withdrawUrl]);
});

test('submitting a form with the ticked psgdpr box records the grant', async () => {
  const grantUrl = 'https://shop.example/module/hardalanalytics/grant';
  const b = browser({ config: { grantUrl } });
  const form = checked => ({ querySelector: selector => selector === '#psgdpr_consent_checkbox_19' ? { checked } : null });
  b.doc.emit('submit', { target: form(false) });
  b.doc.emit('submit', { target: { querySelector: () => null } });
  assert.deepEqual(b.beacons, []);
  b.doc.emit('submit', { target: form(true) });
  assert.deepEqual(b.beacons, [grantUrl]);
});

test('a withdrawal after a grant from the same page is sent again after the grant', async () => {
  const grantUrl = 'https://shop.example/module/hardalanalytics/grant';
  const withdrawUrl = 'https://shop.example/module/hardalanalytics/withdraw';
  const b = browser({ config: { grantUrl, withdrawUrl } });
  const box = checked => ({ target: { id: 'psgdpr_consent_checkbox_19', checked } });
  const form = { target: { querySelector: () => ({ checked: true }) } };
  b.doc.emit('change', box(false));
  assert.equal(b.timers.filter(t => t.ms === 2000).length, 0, 'no grant from this page, no repeat');
  b.doc.emit('change', box(true));
  b.doc.emit('submit', form);
  b.doc.emit('change', box(false));
  b.timers.filter(t => t.ms === 2000).forEach(t => t.fn());
  assert.deepEqual(b.beacons, [withdrawUrl, grantUrl, withdrawUrl, withdrawUrl]);
  b.timers.length = 0;
  b.doc.emit('change', box(true));
  b.doc.emit('submit', form);
  b.doc.emit('change', box(false));
  b.doc.emit('change', box(true));
  b.doc.emit('submit', form);
  b.timers.filter(t => t.ms === 2000).forEach(t => t.fn());
  assert.deepEqual(b.beacons.slice(4), [grantUrl, withdrawUrl, grantUrl], 'a newer grant cancels the repeat');
});

test('explicit denial takes priority over saved psgdpr consent', async () => {
  const b = browser({ config: { ...account.config, savedGrant: true }, consent: denied });
  await flush();
  assert.deepEqual(b.signals, [denied]);
  assert.deepEqual(b.identities, []);
});

test('unsuccessful optimistic grant retries before identifying', async () => {
  let attempts = 0;
  const b = browser({ ...account, signal(value, state) {
    state.status = value;
    return { success: ++attempts > 1 };
  } });
  await flush();
  assert.equal(b.identities.length, 0);
  b.timers.find(t => t.ms >= 1000).fn();
  await flush();
  assert.equal(attempts, 2);
  assert.equal(b.identities.length, 1);
});

test('pending grant cannot identify after pagehide or revocation', async () => {
  for (const hide of [true, false]) {
    const wait = deferred();
    const b = browser({ ...account, signal(value, state) {
      state.status = value;
      if (value === granted) return wait.promise;
    } });
    if (hide) b.hide(true);
    else b.consent(denied);
    wait.resolve();
    await flush();
    assert.deepEqual(b.identities, []);
  }
});

test('continuous grant across bfcache never sends a denial', async () => {
  const b = browser(account);
  await flush();
  b.hide(true);
  b.show();
  await flush();
  assert.equal(b.signals.includes('denied'), false);
  assert.equal(b.state.status, 'granted');
  assert.equal(b.identities.length, 1);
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

test('generic acceptance leaves consent unknown until an explicit category decides', async () => {
  const b = browser({ consent: { accepted: true }, config: { page: 'order' }, cart: cart(1) });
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
  assert.equal(b.state.status, 'granted');
  b.doc.emit('updateConsent', { detail: { accepted: true, analytics: false } });
  await flush();
  assert.deepEqual(b.signals, ['granted', 'denied']);
  assert.equal(b.identities.length, 0);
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
  const b = browser({ config: account.config });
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
  assert.equal(b.identities.length, 1);
  b.ps.emit('updateConsent', { accepted: false });
  assert.equal(b.state.status, denied);
});

test('out-of-order grants and denials converge to latest choice', async () => {
  for (const choice of [granted, denied]) {
    const wait = deferred();
    let pause = false;
    const b = browser({ config: account.config, signal(value, state) {
      if (pause) return wait.promise.then(() => { state.status = value; });
      state.status = value;
    } });
    await flush();
    if (choice === granted) {
      b.consent(granted);
      await flush();
      assert.equal(b.identities.length, 1);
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

test('direct tracker denial while a grant settles prevents identification and retries', async () => {
  const wait = deferred();
  const b = browser({ ...account, signal(value, state) {
    state.status = value;
    if (value === granted) return wait.promise;
  } });
  await b.win.hrd.consent(denied);
  wait.resolve();
  await flush();
  b.timers.forEach(timer => timer.fn());
  assert.deepEqual(b.signals, [granted, denied]);
  assert.deepEqual(b.identities, []);
});
