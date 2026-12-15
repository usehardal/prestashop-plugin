(function (win, doc) {
  var node = doc.getElementById('hardalanalytics-config');
  if (!node || win.HardalPrestashop) return;
  var config = JSON.parse(node.textContent);
  var navigation = win.performance && win.performance.getEntriesByType && win.performance.getEntriesByType('navigation')[0];
  var impressions = !navigation || navigation.type === 'navigate';
  var active = true;
  var listeners = [];
  var timer;
  var FAST_POLLS = 100;
  var FAST_MS = 50;
  var SLOW_MS = 2000;
  var polls = 0;
  var bridge = win.HardalConsent(win, config);
  win.HardalPrestashop = { consent: bridge.consent };
  bridge.sync();

  function send(name, payload) {
    if (!active || !payload || !win.hrd || !bridge.allowed()) return;
    try { Promise.resolve(win.hrd.track(name, payload)).catch(function () {}); } catch (error) {}
  }

  function ready(callback) { listeners.push(callback); }
  function bind() {
    if (!active || !listeners.length) return;
    if (win.prestashop && typeof win.prestashop.on === 'function') {
      listeners.splice(0).forEach(function (fn) { fn(win.prestashop); });
    } else {
      timer = win.setTimeout(bind, ++polls <= FAST_POLLS ? FAST_MS : SLOW_MS);
    }
  }

  if (config.accountEvent === 'login' || config.accountEvent === 'sign_up') {
    send(config.accountEvent, { method: 'PrestaShop' });
  }
  if (impressions && config.contactSent) send('generate_lead', { lead_source: 'PrestaShop contact form' });
  if (config.page === 'order-confirmation') send('purchase', config.purchase);

  ready(function (ps) {
    ps.on('cookieConsent', bridge.consentEvent);
    ps.on('updateConsent', bridge.consentEvent);
  });
  win.HardalCart(win, config, send, ready, impressions);
  var click = win.HardalCatalog(win, config, send, ready, impressions);
  doc.addEventListener('click', function (event) {
    if (!event.defaultPrevented) click(event.target);
  });
  win.addEventListener('pagehide', function () {
    active = false;
    bridge.pause();
    if (win.clearTimeout) win.clearTimeout(timer);
  });
  win.addEventListener('pageshow', function (event) {
    if (!event.persisted) return;
    active = true;
    bridge.resume();
    bind();
  });
  bind();
})(window, document);
