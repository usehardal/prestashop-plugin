(function (factory) {
  if (typeof module === 'object' && module.exports) module.exports = factory();
  else window.HardalConsent = factory();
}(function () {
  function normalizeConsent(value) {
    if (value === 'granted' || value === 'denied') {
      return value;
    }
    if (value === true || value === 'accept' || value === 'accepted' || value === 'allow' || value === 'granted') {
      return 'granted';
    }
    if (value === false || value === 'deny' || value === 'rejected' || value === 'reject' || value === 'denied') {
      return 'denied';
    }
    if (value && typeof value === 'object') {
      if (value.analytics_storage != null) return normalizeConsent(value.analytics_storage);
      if (value.analytics != null) return normalizeConsent(value.analytics);
      if (value.consent != null) {
        return normalizeConsent(value.consent);
      }
      if (value.detail != null) {
        return normalizeConsent(value.detail);
      }
      if (value.accepted != null) {
        return typeof value.accepted === 'boolean' ? normalizeConsent(value.accepted) : null;
      }
    }
    return null;
  }

  function readConsent(hrd) {
    try {
      if (!hrd || typeof hrd.consentStatus !== 'function') {
        return null;
      }
      var status = hrd.consentStatus();
      if (status && status.data && typeof status.data.consent === 'string') {
        return status.data.consent === 'granted' || status.data.consent === 'denied' ? status.data.consent : null;
      }
    } catch (error) {
      return null;
    }
    return null;
  }

  function accountPayload(name) {
    if (name !== 'login' && name !== 'sign_up') {
      return null;
    }
    return { method: 'PrestaShop' };
  }

  function nonEmptyTraits(traits) {
    var clean = {};
    var keys = ['email', 'firstName', 'lastName', 'phone', 'city', 'state', 'zip', 'country'];
    var i;
    for (i = 0; i < keys.length; i += 1) {
      if (traits && traits[keys[i]]) {
        clean[keys[i]] = String(traits[keys[i]]);
      }
    }
    if (clean.phone) {
      var digits = clean.phone.replace(/[^0-9]/g, '');
      if (digits && Number.isSafeInteger(Number(digits))) clean.phone = Number(digits);
      else delete clean.phone;
    }
    return clean;
  }

  function bridge(win, getHrd, http, schedule, options, delivery) {
    var config;
    var decision = normalizeConsent(win.hardalAnalyticsConsent);
    var pending = decision;
    var generation = 0;
    var started = false;
    var polling = false;
    var attempts = 0;
    var observed;
    var active = true;

    function identify(hrd) {
      if (!active || started || decision === 'denied' || pending || !config || !config.identify
          || !config.identityUrl || typeof hrd.identify !== 'function' || readConsent(hrd) !== 'granted') return;
      var token = generation;
      started = true;
      http(config.identityUrl, { consent: 'granted' }).then(function (body) {
        if (token !== generation) return;
        if (!body || !body.ok || !body.userId || getHrd() !== hrd || readConsent(hrd) !== 'granted') {
          started = false;
          return;
        }
        hrd.identify(String(body.userId), nonEmptyTraits(body.traits));
      }).catch(function () { if (token === generation) started = false; });
    }

    function invalidate() {
      generation++;
      started = false;
    }

    function tracker() {
      var hrd = getHrd();
      if (!hrd || typeof hrd.track !== 'function') return null;
      if (observed !== hrd && typeof hrd.consent === 'function') {
        observed = hrd;
        var original = hrd.consent;
        hrd.consent = function (state) {
          decision = normalizeConsent(state);
          if (decision !== 'granted') invalidate();
          var result = original.apply(hrd, arguments);
          if (decision === 'granted') identify(hrd);
          return result;
        };
      }
      if (pending) {
        if (typeof hrd.consent !== 'function') return null;
        var choice = pending;
        hrd.consent(choice);
        pending = null;
      }
      if (decision === 'denied' && readConsent(hrd) === 'granted') {
        pending = decision;
        return null;
      }
      return hrd;
    }

    function poll() {
      if (polling) return;
      var hrd;
      try { hrd = tracker(); } catch (error) { hrd = null; }
      if (hrd) {
        identify(hrd);
        return;
      }
      polling = true;
      schedule(function () {
        polling = false;
        poll();
      }, ++attempts < (options.maxAttempts || delivery.FAST_ATTEMPTS) ? delivery.FAST_MS : delivery.SLOW_MS);
    }

    function consent(value) {
      var next = normalizeConsent(value);
      if (!next) return false;
      if (next !== decision || readConsent(getHrd()) !== next) {
        decision = pending = next;
        if (next === 'denied') invalidate();
        poll();
      }
      return true;
    }

    function signal(event) { consent(event.detail); }
    [win, win.document].forEach(function (target) {
      if (!target || !target.addEventListener) return;
      target.addEventListener('cookieConsent', signal);
      target.addEventListener('updateConsent', signal);
    });
    if (win.addEventListener) {
      win.addEventListener('pagehide', function () { active = false; invalidate(); });
      win.addEventListener('pageshow', function (event) {
        if (event.persisted) { active = true; poll(); }
      });
    }
    return { tracker, consent, boot: function (settings) { config = settings; poll(); } };
  }
  return { bridge, normalizeConsent, readConsent, accountPayload, nonEmptyTraits };
}));
