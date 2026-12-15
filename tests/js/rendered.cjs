const assert = require('node:assert/strict');
const { readFileSync } = require('node:fs');
const { browser, flush } = require('./browser.cjs');

async function run() {
  const cases = JSON.parse(readFileSync(process.argv[2], 'utf8'));
  assert.deepEqual(cases.map(c => c.event), ['view_item', 'view_item', 'view_item', 'view_cart', 'begin_checkout']);
  for (const { config, event, response } of cases) {
    const page = browser({ config });
    await flush();
    assert.deepEqual(page.requests, []);
    assert.deepEqual(page.hits, [[event, response.payload]]);
    console.log('PASS rendered configuration for ' + event);
  }
}
run().catch(error => { console.error(error); process.exitCode = 1; });
