window.HardalConsent = function (win, config, post, changed) {
  function normalizeConsent(value) {
    if (value === true || value === 'accept' || value === 'accepted' || value === 'allow' || value === 'granted') {
      return 'granted';
    }
    if (value === false || value === 'deny' || value === 'rejected' || value === 'reject' || value === 'denied') {
      return 'denied';
    }
    return null;
  }

  function cmp(value) {
    if (!value || typeof value !== 'object') return;
    if (value.analytics_storage != null) return consent(value.analytics_storage);
    if (value.analytics != null) return consent(value.analytics);
    return cmp(value.detail || value.consent);
  }

  function confirmed() {
    return granted() && successful === version && readConsent(tracker) === 'granted';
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
      return normalizeConsent(typeof value === 'function' ? value() : value);
    } catch (error) { return 'denied'; }
  }

  function liveConsent() {
    try {
      if (typeof win.hardalAnalyticsConsent === 'function') return savedConsent(win) || 'denied';
    } catch (error) {}
    return 'denied';
  }

  var decision = savedConsent(win) || 'denied';
  var version = 1;
  var applied = 0;
  var successful = 0;
  var requested = 0;
  var tracker;
  var original;
  var active = true;
  var recheck = false;
  var script;
  var attempt = 0;
  var retrying = 0;
  var RETRY_MS = 2000;

  function granted() { return active && decision === 'granted'; }

  function consent(value) {
    var next = normalizeConsent(value);
    if (!next) return;
    recheck = false;
    if (next === decision) return;
    decision = next;
    version++;
    if (script) script.setAttribute('data-consent', decision);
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
    if (!win.hrd) return;
    if (!original && typeof win.hrd.consent === 'function') {
      tracker = win.hrd;
      original = tracker.consent.bind(tracker);
      tracker.consent = consent;
    }
    var stamp = version;
    if (original && retrying !== stamp && (applied !== stamp ||
        (successful === stamp && readConsent(tracker) !== decision))) {
      successful = 0;
      applied = stamp;
      var current = ++attempt;
      function failed() {
        if (stamp !== version || current !== attempt) return settled();
        applied = 0;
        retrying = stamp;
        win.setTimeout(function () {
          if (retrying !== stamp || version !== stamp) return;
          retrying = 0;
          sync();
        }, RETRY_MS);
      }
      var result;
      try { result = original(decision); } catch (error) { failed(); return; }
      return Promise.resolve(result).then(function (response) {
        if (stamp !== version || current !== attempt) settled();
        else if (response && response.success === true && readConsent(tracker) === decision) {
          successful = stamp;
          changed();
        } else failed();
        return response;
      }, failed);
    }
    if (active) changed();
  }

  function allowed() {
    if (!active) return false;
    if (!win.hrd || !win.hrd.consentStatus) return true;
    return readConsent(win.hrd) === decision;
  }

  function identify() {
    if (!config.identityUrl || !confirmed() || requested === version || !tracker ||
        typeof tracker.identify !== 'function') return;
    var stamp = requested = version;
    post(config.identityUrl, { consent: decision }).then(function (body) {
      if (stamp !== version || !confirmed() || !body.ok || !body.userId) return;
      return tracker.identify(String(body.userId), nonEmptyTraits(body.traits));
    }).catch(function () {
      if (stamp === version) requested = 0;
    }).then(function () { settled(); });
  }

  function insert(tag) {
    if (script) return;
    script = win.document.createElement('script');
    script.async = true;
    ['tenant-id', 'source-id', 'auto-track', 'spa'].forEach(function (name) {
      script.setAttribute('data-' + name, tag.getAttribute('data-' + name));
    });
    script.setAttribute('data-consent', decision);
    script.src = tag.dataset.src;
    script.onload = sync;
    win.document.head.appendChild(script);
  }

  [win, win.document].forEach(function (target) {
    target.addEventListener('cookieConsent', cmp);
  });
  win.document.addEventListener('change', function (event) {
    if (config.moduleId && event.target.id === 'psgdpr_consent_checkbox_' + config.moduleId) {
      consent(event.target.checked);
    }
  });
  return {
    consent, insert, sync, identify, allowed, granted,
    cmp, confirmed,
    version: function () { return version; },
    pause: function (restore) {
      active = false;
      version++;
      // Only an expired session needs to clear the tracker's previous user.
      consent(restore ? liveConsent() : 'denied');
      recheck = !restore;
    },
    resume: function () {
      active = true;
      if (recheck) consent(liveConsent());
      sync();
    },
  };
};
