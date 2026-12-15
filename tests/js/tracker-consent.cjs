// Run with the path to Virgo's tracker.js. All collection stays in this VM.
const vm = require('node:vm');
const { readFileSync } = require('node:fs');
const { test } = require('node:test');
const assert = require('node:assert/strict');
const { deferred, element, flush } = require('./browser.cjs');
const tracker = readFileSync(process.argv[2], 'utf8');
const bridge = readFileSync(__dirname + '/../../hardalanalytics/views/js/hardal-consent.js', 'utf8');

for (const grantFirst of [true, false]) {
  test('tracker keeps denial when grant resolves ' + (grantFirst ? 'first' : 'last'), async () => {
    const calls = [];
    const script = element({ 'data-source-id': 'source', 'data-tenant-id': 'tenant',
      'data-auto-track': 'false', 'data-spa': 'false', 'data-consent': 'granted' });
    script.src = 'https://analytics.example/tracker.js';
    const document = { currentScript: script, addEventListener() {} };
    const window = { document, location: { href: 'https://shop.example/' },
      hardalAnalyticsConsent: 'granted', addEventListener() {}, setTimeout() {}, clearTimeout() {} };
    const context = vm.createContext({ window, document, URL, navigator: {}, fetch(_, init) {
      const call = deferred();
      call.body = JSON.parse(init.body);
      calls.push(call);
      return call.promise;
    } });
    vm.runInContext(tracker, context);
    vm.runInContext(bridge, context);
    const consent = window.HardalConsent(window, {}, null, () => {});
    consent.sync();
    consent.consent('denied');
    assert.deepEqual(calls.map(c => c.body.consentStatus), ['granted', 'denied']);
    for (const index of grantFirst ? [0, 1] : [1, 0]) {
      const { consentStatus } = calls[index].body;
      calls[index].resolve({ ok: true, text: async () => JSON.stringify({ success: true, data: { consentStatus } }) });
      await flush();
      await window.hrd.pageview('https://shop.example/' + index);
      const page = calls.pop().body;
      assert.equal(page.events[0].eventName, 'page_view');
      assert.equal(page.consentStatus, 'denied');
      assert.equal(window.hrd.consentStatus().data.consent, 'denied');
    }
    assert.deepEqual(calls.map(c => c.body.consentStatus), ['granted', 'denied', 'denied']);
  });
}

test('unknown sends a Virgo page view without overriding server consent', async () => {
  const b = require('./browser.cjs').browser({ late: true, signedIn: true });
  await flush();
  const calls = [];
  b.doc.currentScript = b.scriptsLoaded[0];
  assert.equal('data-consent' in b.doc.currentScript.attrs, false);
  b.doc.currentScript.setAttribute('data-auto-track', 'false');
  b.doc.currentScript.setAttribute('data-spa', 'false');
  vm.runInNewContext(tracker, { window: b.win, document: b.doc, URL, navigator: {}, fetch: async (_, init) => {
    calls.push(JSON.parse(init.body));
    return { ok: true, text: async () => JSON.stringify({ success: true, data: { consentStatus: 'granted' } }) };
  } });
  b.doc.currentScript.onload();
  assert.equal(b.win.hrd.consentStatus().data.consent, 'unknown');
  await b.win.hrd.pageview('https://shop.example/');
  b.timers.shift().fn();
  await flush();
  assert.equal(b.win.hrd.consentStatus().data.consent, 'unknown');
  assert.equal(calls.length, 1);
  assert.equal(calls[0].events[0].eventName, 'page_view');
  assert.equal('consentStatus' in calls[0], false);
  assert.deepEqual(b.writes, []);
});
