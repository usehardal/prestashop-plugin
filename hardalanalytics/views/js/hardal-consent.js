window.HardalConsent = function (win, config, post, changed) {
  function normalizeConsent(value) {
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

  var decision = savedConsent(win) || 'denied';
  var version = 1;
  var applied = 0;
  var requested = 0;
  var tracker;
  var original;
  var active = true;
  var script;
  var inFlight = 0;

  function granted() { return active && decision === 'granted'; }

  function consent(value) {
    var next = normalizeConsent(value);
    if (!next) return;
    if (active && next === decision && !inFlight && readConsent(tracker) === next) return sync();
    decision = next;
    version++;
    if (script) script.setAttribute('data-consent', decision);
    return sync();
  }

  // The tracker may update its own consent from any delayed response.
  // Check both directions, including completions from a previous decision.
  function settled(stamp) {
    if (stamp !== version && readConsent(tracker) !== decision) applied = 0;
    if (stamp !== version || readConsent(tracker) !== decision) sync();
  }

  function sync() {
    if (!win.hrd) return;
    if (!original && typeof win.hrd.consent === 'function') {
      tracker = win.hrd;
      original = tracker.consent.bind(tracker);
      tracker.consent = consent;
    }
    var stamp = version;
    if (original && (applied !== stamp || (!inFlight && tracker.consentStatus && readConsent(tracker) !== decision))) {
      applied = stamp;
      inFlight++;
      var result;
      try { result = original(decision); } catch (error) { inFlight--; applied = 0; return; }
      return Promise.resolve(result).then(function (response) {
        inFlight--;
        if (stamp !== version) settled(stamp);
        else if (!tracker.consentStatus || readConsent(tracker) === decision) changed();
        return response;
      }, function () {
        inFlight--;
        if (stamp === version) applied = 0;
        else settled(stamp);
      });
    }
    if (active) changed();
  }

  function allowed() {
    if (!active) return false;
    if (!win.hrd || !win.hrd.consentStatus) return true;
    return readConsent(win.hrd) === decision;
  }

  function identify() {
    if (!config.identityUrl || !granted() || requested === version || !tracker ||
        readConsent(tracker) !== 'granted' || typeof tracker.identify !== 'function') return;
    var stamp = requested = version;
    post(config.identityUrl, { consent: decision }).then(function (body) {
      if (stamp !== version || !granted() || !allowed() || !body.ok || !body.userId) return;
      return tracker.identify(String(body.userId), nonEmptyTraits(body.traits));
    }).catch(function () {
      if (stamp === version) requested = 0;
    }).then(function () { settled(stamp); });
  }

  function insert(tag) {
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
    target.addEventListener('cookieConsent', consent);
  });
  win.document.addEventListener('change', function (event) {
    if (config.moduleId && event.target.id === 'psgdpr_consent_checkbox_' + config.moduleId) {
      consent(event.target.checked);
    }
  });
  return {
    consent, insert, sync, identify, allowed, granted,
    confirmed: function () { return granted() && readConsent(tracker) === 'granted'; },
    version: function () { return version; },
    pause: function () { active = false; consent('denied'); },
    resume: function (stamp) {
      active = true;
      if (stamp !== version) return sync();
      var live;
      try { live = typeof win.hardalAnalyticsConsent === 'function' && savedConsent(win); } catch (error) {}
      consent(live || 'denied');
    },
  };
};
