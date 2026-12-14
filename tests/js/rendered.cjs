const assert = require('node:assert/strict');
const { readFileSync } = require('node:fs');
const hardal = require('../../hardalanalytics/views/js/hardal-events');

async function run() {
  const cases = JSON.parse(readFileSync(process.argv[2], 'utf8'));
  assert.deepEqual(cases.map(c => c.event), ['view_item', 'view_item', 'view_item', 'view_cart', 'begin_checkout']);
  for (const { config, event, params, response } of cases) {
    const tracked = [];
    const requests = [];
    const win = {
      location: new URL('https://shop.example/'),
      setTimeout() {}, addEventListener() {},
      document: {
        getElementById: id => id === 'hardalanalytics-config' && { textContent: JSON.stringify(config) },
        addEventListener() {},
      },
      hrd: { track(name, data) { tracked.push([name, data]); } },
    };
    hardal.createBrowserApi(win, { http: async (url, data) => {
      const route = new URL(url);
      if (route.pathname.endsWith('/authevent')) return { ok: true };
      route.searchParams.delete('ajax');
      requests.push([route.pathname, { ...Object.fromEntries(route.searchParams), ...data }]);
      return response;
    } });
    await new Promise(resolve => setImmediate(resolve));
    assert.deepEqual(requests, [['/module/hardalanalytics/snapshot', params]]);
    assert.deepEqual(tracked, [[event, response.payload]]);
    console.log('PASS rendered configuration through browser boot and private snapshot for ' + event);
  }
}

run().catch(error => { console.error(error); process.exitCode = 1; });
