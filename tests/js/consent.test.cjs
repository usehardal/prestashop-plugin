const assert = require('node:assert/strict');
const { test } = require('node:test');
const { browser, deferred, flush, payload } = require('./browser.cjs');
const account = { signedIn: true, consent: () => 'granted' };

test('direct hrd.consent revocation invalidates pending identity and claims', async () => {
  const wait = deferred();
  const b = browser({ ...account, respond: (_, data) => data.consent && wait.promise });
  await flush();
  assert.equal(b.requests.filter(r => r.data.consent).length, 2);
  b.win.hrd.consent('denied');
  wait.resolve({ ok: true, userId: 7, events: [{ name: 'refund', payload }] });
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
  assert.equal(b.requests.filter(r => r.data.consent).length, 2);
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
