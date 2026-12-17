const assert = require('node:assert/strict');
const { test } = require('node:test');
const { browser, payload } = require('./browser.cjs');

test('confirmation preserves the original URL and sends only the server purchase', () => {
  const path = '?id_cart=13&key=fixture';
  const purchase = { ...payload, transaction_id: 'REF' };
  const page = browser({ path, config: { page: 'order-confirmation', purchase } });
  assert.equal(page.win.location.search, path);
  assert.deepEqual(page.hits, [['purchase', purchase]]);
  assert.deepEqual(page.requests, []);
  assert.deepEqual(page.writes, []);
  assert.deepEqual(browser({ path, config: { page: 'order-confirmation' }, navigation: 'reload' }).hits, []);
});

test('only the consent controllers, no storage, tracker insertion, overrides or hand-offs', () => {
  assert.deepEqual(require('../../postman/prestashop.postman_collection.json').item.map(item => item.name), ['Record a consent withdrawal', 'Record a consent grant']);
  assert.deepEqual(require('node:fs').readdirSync(__dirname + '/../../hardalanalytics/controllers/front').sort(), ['grant.php', 'index.php', 'withdraw.php']);
  for (const name of ['cart', 'catalog', 'consent', 'events']) {
    const script = require('node:fs').readFileSync(__dirname + '/../../hardalanalytics/views/js/hardal-' + name + '.js', 'utf8');
    assert.doesNotMatch(script, /sessionStorage|localStorage|\.cookie\b|fetch\(|createElement|replaceState|pendingClicks|lead_id|page_view/);
  }
  const b = browser();
  assert.equal(b.win.hrd.consent, b.state.originalConsent);
});

test('merchant setup uses a release ZIP and leaves build steps to development', () => {
  const readme = require('node:fs').readFileSync(__dirname + '/../../README.md', 'utf8');
  const [setup, development] = readme.split('## Development');
  assert.match(setup, /release ZIP/);
  assert.doesNotMatch(setup, /build-zip/);
  assert.match(development, /bash scripts\/build-zip.sh/);
});
