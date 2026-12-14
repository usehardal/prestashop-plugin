const assert = require('node:assert/strict');
const { readFileSync } = require('node:fs');
const { browser, flush } = require('./browser.cjs');

async function run() {
  const cases = JSON.parse(readFileSync(process.argv[2], 'utf8'));
  assert.deepEqual(cases.map(c => c.event), ['view_item', 'view_item', 'view_item', 'view_cart', 'begin_checkout']);
  for (const { session, config, event, params, response } of cases) {
    const page = browser({ config, respond(route, data) {
      if (route === 'authevent' && data.scope_id === config.scope) return session;
      if (route === 'snapshot' && JSON.stringify(data) === JSON.stringify(params)) return response;
      return { ok: false };
    } });
    await flush();
    assert.equal(page.scriptsLoaded.length, 1);
    assert.equal(page.requests[0].init.method, 'POST');
    for (const request of page.requests.slice(1)) assert.equal(request.init.headers['X-Hardal-Token'], session.token);
    assert.deepEqual(page.hits, [[event, response.payload]]);
    console.log('PASS rendered configuration and private POST for ' + event);
  }
}
run().catch(error => { console.error(error); process.exitCode = 1; });
