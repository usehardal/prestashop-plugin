window.HardalConsent = function (win, config) {
  function normalizeConsent(value) {
    if (value === 'granted' || value === 'denied') return value;
    if (!value || typeof value !== 'object') return null;
    var analytics = value.analytics_storage != null ? value.analytics_storage : value.analytics;
    if (analytics == null) analytics = value.statistics;
    if (typeof analytics === 'boolean') return analytics ? 'granted' : 'denied';
    if (analytics != null) return normalizeConsent(analytics);
    var nested = value.detail || value.consent;
    if (nested === 'denied') return 'denied';
    var category = typeof nested === 'object' && normalizeConsent(nested);
    return category || (value.accepted === false ? 'denied' : null);
  }

  function hardalConsent(value) {
    var decision = normalizeConsent(value);
    if (!decision && value && typeof value === 'object' && value.consent === 'granted' &&
        !('analytics_storage' in value) && !('analytics' in value) && !('statistics' in value) &&
        !('accepted' in value) && !('detail' in value)) return 'granted';
    return decision;
  }

  function confirmed() {
    return active && decision === 'granted' && readConsent(tracker) === 'granted';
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

  function savedConsent(win) {
    try {
      var value = win.hardalAnalyticsConsent;
      if (typeof value === 'function') return hardalConsent(value());
      return hardalConsent(value);
    } catch (error) { return null; }
  }

  var decision = savedConsent(win) || (config.savedGrant ? 'granted' : null);
  var version = 1;
  var applied = 0;
  var tracker = win.hrd;
  var identity = config.accountEvent === 'login' || config.accountEvent === 'sign_up' ? config.identity : null;
  var active = true;
  var attempt = 0;
  var retrying = 0;
  var RETRY_MS = 2000;

  function consentEvent(value) {
    // A bare grant on a shared event bus has no analytics category.
    if (value !== 'granted') return applyConsent(normalizeConsent(value));
  }

  function consent(value) {
    return applyConsent(hardalConsent(value));
  }

  function applyConsent(next) {
    if (!next) return;
    if (next === decision) return;
    decision = next;
    version++;
    return sync();
  }

  // The tracker may update its own consent from any delayed response.
  // Check both directions, including completions from a previous decision.
  function settled() {
    if (readConsent(tracker) === decision) return;
    // A stale response can overwrite even an optimistic, still pending decision.
    applied = retrying = 0;
    sync();
  }

  function sync() {
    if (!active || !tracker || typeof tracker.consent !== 'function') return;
    var stamp = version;
    // The tag already started the tracker with this choice. Only before any consent call:
    // later a matching status can be an optimistic one awaiting its response.
    if (decision && !attempt && applied !== stamp && readConsent(tracker) === decision) {
      applied = stamp;
      identify();
      return;
    }
    if (decision && retrying !== stamp && applied !== stamp) {
      applied = stamp;
      var current = ++attempt;
      function failed() {
        if (stamp !== version || current !== attempt) return settled();
        applied = 0;
        retrying = stamp;
        win.setTimeout(function () {
          if (retrying !== stamp || version !== stamp) return;
          if (decision === 'granted' && readConsent(tracker) === 'denied') {
            decision = 'denied';
            version++;
            return;
          }
          retrying = 0;
          sync();
        }, RETRY_MS);
      }
      var result;
      try { result = tracker.consent(decision); } catch (error) { failed(); return; }
      return Promise.resolve(result).then(function (response) {
        if (stamp !== version || current !== attempt) settled();
        else if (response && response.success === true && readConsent(tracker) === decision) {
          identify();
        } else if (decision === 'granted' && readConsent(tracker) === 'denied') {
          // A direct tracker revocation takes precedence over an outstanding grant.
          decision = 'denied';
          version++;
        } else failed();
        return response;
      }, failed);
    }
  }

  function allowed() {
    if (!active) return false;
    if (!decision || !win.hrd || !win.hrd.consentStatus) return true;
    return readConsent(win.hrd) === decision;
  }

  function identify() {
    if (!identity || !identity.userId || !confirmed() || typeof tracker.identify !== 'function') return;
    var customer = identity;
    identity = null;
    try {
      Promise.resolve(tracker.identify(String(customer.userId), nonEmptyTraits(customer.traits)))
        .catch(function () {});
    } catch (error) {}
  }

  [win, win.document].forEach(function (target) {
    target.addEventListener('cookieConsent', consentEvent);
    target.addEventListener('updateConsent', consentEvent);
  });
  var grantSent = false;
  var choice = 0;
  function beacon(url) {
    if (!url || !win.navigator || !win.navigator.sendBeacon) return false;
    try { return win.navigator.sendBeacon(url); } catch (error) { return false; }
  }
  win.document.addEventListener('change', function (event) {
    if (config.moduleId && event.target.id === 'psgdpr_consent_checkbox_' + config.moduleId) {
      var current = ++choice;
      consent(event.target.checked ? 'granted' : 'denied');
      // psgdpr never records a refusal; record it so the stored grant does not return.
      if (!event.target.checked && beacon(config.withdrawUrl) && grantSent) {
        // The server times both requests on arrival. A grant from this page may still
        // be in flight, so record the withdrawal again once it has surely landed.
        win.setTimeout(function () {
          if (current === choice) beacon(config.withdrawUrl);
        }, 2000);
      }
    }
  });
  // psgdpr 1.4.4 loses its own log request, so record the grant when the form is submitted.
  win.document.addEventListener('submit', function (event) {
    var form = event.target;
    var box = config.moduleId && form && form.querySelector &&
      form.querySelector('#psgdpr_consent_checkbox_' + config.moduleId);
    if (box && box.checked && beacon(config.grantUrl)) {
      choice++;
      grantSent = true;
    }
  }, true);
  return {
    consent, consentEvent, sync, allowed,
    pause: function () {
      active = false;
      identity = null;
      version++;
    },
    resume: function () {
      active = true;
      consent(savedConsent(win));
      sync();
    },
  };
};
