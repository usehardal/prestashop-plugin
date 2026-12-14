const fs = require('node:fs');
const vm = require('node:vm');

module.exports = async function ({ hardal, check, checkDeep, fakeWindow }) {
  const original = 'https://shop.example/confirmation?key=a&id_cart=7&secure_key=b&token=c&KEY=d&%6Bey=e&access_token=f&email=a%40b.com&utm_source=shop&id_order=9#thanks';
  const clean = 'https://shop.example/confirmation?utm_source=shop&id_order=9#thanks';
  const settings = { 'data-source-id': 'source', 'data-tenant-id': 'tenant', 'data-auto-track': 'true', 'data-spa': 'true' };
  const src = 'https://analytics.example/tracker.js';
  function storefront(href, insert) {
    const win = fakeWindow();
    win.location = new URL(href);
    win.history = {
      state: { step: 3 },
      replaceState(state, title, url) { this.state = state; win.location = new URL(url); },
    };
    win.hardalAnalyticsConsent = 'denied';
    const tag = { dataset: { src }, getAttribute: key => settings[key] };
    win.document.getElementById = key => key === 'hardalanalytics-tracker' ? tag : null;
    win.document.createElement = name => ({
      name, attributes: {},
      setAttribute(key, value) { this.attributes[key] = value; },
      getAttribute(key) { return this.attributes[key]; },
    });
    win.document.head = { appendChild(node) { insert(win, node); } };
    return win;
  }

  const seen = [];
  const bodies = [];
  const win = storefront(original, (window, script) => {
    check(script.name === 'script' && script.async && script.src === src, 'async tracker inserted in storefront head');
    checkDeep(script.attributes, { ...settings, 'data-consent': 'denied' }, 'saved consent and settings present at insertion');
    if (process.argv[2]) {
      window.document.currentScript = script;
      window.clearTimeout = () => {};
      const navigator = { sendBeacon(url, blob) { bodies.push(blob); return true; } };
      vm.runInNewContext(fs.readFileSync(process.argv[2], 'utf8'), {
        window, document: window.document, navigator, Blob, URL, Intl,
      });
    } else {
      seen.push(['page_view', window.location.href]);
      window.hrd = { consent() {}, track(name) { seen.push([name, window.location.href]); } };
    }
  });
  const forms = ['', null, '#register', '/other'].map(action => ({
    action, getAttribute() { return this.action; }, setAttribute(key, value) { this[key] = value; },
  }));
  win.document.forms = forms;
  const purchase = { name: 'purchase', id: 'id', receipt: 'opaque', ttl: 58, payload: { transaction_id: 'ORDER' } };
  const http = async () => ({ ok: true, events: [purchase] });
  hardal.createBrowserApi(win, { http }).boot({ ready: true, page: 'order-confirmation', authUrl: '/auth' });
  await new Promise(resolve => setImmediate(resolve));
  win._flush();
  for (const body of bodies) {
    const payload = JSON.parse(await body.text());
    check(payload.consentStatus === 'denied', 'Virgo respects initial denial');
    for (const event of payload.events) seen.push([event.eventName, event.payload.url]);
  }
  checkDeep(seen, [['page_view', clean], ['purchase', clean]], 'page view and private purchase see only the cleaned confirmation URL');
  checkDeep(win.history.state, { step: 3 }, 'confirmation preserves history state');

  checkDeep(forms.map(f => f.action), [original, original, original.replace('#thanks', '#register'), '/other'], 'current URL form actions preserved');
  const reset = 'https://shop.example/password?reset_token=x&id_customer=9&key=k';
  for (const href of [reset, 'https://shop.example/']) {
    const sensitive = storefront(href, () => check(false, 'credential URL or referrer exposed'));
    if (href !== reset) sensitive.document.referrer = reset;
    hardal.createBrowserApi(sensitive).boot({ ready: true });
    check(!sensitive.document.getElementById('hardalanalytics-tracker').dataset.loaded, 'sensitive page or referrer skips tracker');
  }
  const product = 'https://shop.example/p?utm_campaign=summer%20sale&utm_medium=cpc&key=a&id_cart=7#size';
  const urls = [];
  const other = storefront(product, window => urls.push(window.location.href));
  other.history.replaceState = () => check(false, 'unexpected history change');
  hardal.createBrowserApi(other).boot({ ready: true, page: 'product' });
  check(!urls.length && other.location.href === product, 'credential URL left intact with tracker suppressed');

  const blocked = storefront(original, () => check(false, 'tracker loaded with sensitive URL'));
  blocked.history.replaceState = () => { throw new Error('blocked'); };
  check(hardal.createBrowserApi(blocked).boot({ ready: true, page: 'order-confirmation' }),
    'blocked history update leaves storefront running');
};
