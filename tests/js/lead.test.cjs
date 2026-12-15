const assert = require('node:assert/strict');
const { test } = require('node:test');
const { browser, flush } = require('./browser.cjs');

const config = { page: 'contact', contactSent: true };

test('confirmed contact sends only a fresh ID and fixed source through normal consent handling', async () => {
  const ids = new Set();
  for (const consent of [undefined, 'denied', 'granted']) {
    const b = browser({ config, consent });
    await flush();
    assert.equal(b.state.status, consent || 'unknown');
    assert.deepEqual(b.names(), ['generate_lead']);
    const id = b.hits[0][1].lead_id;
    assert.match(id, /^lead-\d+-[a-z0-9]+$/);
    ids.add(id);
    assert.deepEqual(b.hits[0][1], { lead_id: id, lead_source: 'PrestaShop contact form' });
    assert.deepEqual(b.identities, []);
  }
  assert.equal(ids.size, 3);
});

test('no lead on unconfirmed contact views or revisiting a confirmation', async () => {
  for (const options of [{ config: { page: 'contact', contactSent: false } },
    { config, navigation: 'reload' }, { config, navigation: 'back_forward' }]) {
    const b = browser(options);
    await flush();
    assert.deepEqual(b.hits, []);
  }
});

test('dispatching hardal_analytics_lead sends nothing', async () => {
  const b = browser({ config: { page: 'contact', contactSent: false } });
  await flush();
  const detail = { lead_id: 'private@example.test', lead_source: 'Trade show', value: 10, currency: 'eur' };
  b.doc.emit('hardal_analytics_lead', { detail });
  await flush();
  assert.deepEqual(b.hits, []);
});
