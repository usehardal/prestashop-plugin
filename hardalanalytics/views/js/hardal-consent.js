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

  function savedConsent(win) {
    try {
      var value = win.hardalAnalyticsConsent;
      return normalizeConsent(typeof value === 'function' ? value() : value);
    } catch (error) { return 'denied'; }
  }

  function loadTracker(win, config, bridge) {
    var doc = win.document;
    var tag = doc && doc.getElementById && doc.getElementById('hardalanalytics-tracker');
    if (!tag || tag.dataset.loaded) return;

    function sensitive(key) {
      return /(?:key|token)$|^(?:id_cart|id_customer|email|password|passwd|reset_token.*|token_.+)$/i.test(key);
    }
    function credentials(url) {
      return url.username || url.password || Array.from(url.searchParams.keys()).some(sensitive)
        || Array.from(new URLSearchParams(url.hash.slice(1).split('?').pop()).keys()).some(sensitive);
    }
    try {
      if (doc.referrer && credentials(new URL(doc.referrer))) return false;
      var url = new URL(win.location.href);
      if (credentials(url)) {
        if (config.page !== 'order-confirmation') return false;
        if (doc.readyState === 'loading') {
          doc.addEventListener('DOMContentLoaded', function () { loadTracker(win, config, bridge); }, { once: true });
          return;
        }
        Array.from(doc.forms || []).forEach(function (form) {
          var action = (form.getAttribute('action') || '').trim();
          if (!action || action.charAt(0) === '#') form.setAttribute('action', action ? new URL(action, url).href : url.href);
        });
        Array.from(url.searchParams.keys()).forEach(function (key) {
          if (sensitive(key)) url.searchParams.delete(key);
        });
        if (credentials(url)) return false;
        win.history.replaceState(win.history.state, '', url.href);
        if (credentials(new URL(win.location.href))) return false;
      }
    } catch (error) { return false; }

    var script = doc.createElement('script');
    script.async = true;
    ['tenant-id', 'source-id', 'auto-track', 'spa'].forEach(function (name) {
      script.setAttribute('data-' + name, tag.getAttribute('data-' + name));
    });
    bridge.prepare(script);
    script.src = tag.dataset.src;
    tag.dataset.loaded = '1';
    doc.head.appendChild(script);
  }

  function bridge(win, getHrd, http, schedule, options, delivery) {
    var config;
    var decision = savedConsent(win);
    var pending = decision;
    var generation = 0;
    var started = false;
    var polling = false;
    var attempts = 0;
    var observed;
    var active = true;
    var loading;
    var failures = 0;

    function prepare(script) {
      loading = script;
      if (savedConsent(win) === 'denied') decision = pending = 'denied';
      if (decision) script.setAttribute('data-consent', decision);
    }

    function reconcile(hrd) {
      if (!active || getHrd() !== hrd) return;
      if (decision === 'denied' && readConsent(hrd) === 'granted') {
        pending = 'denied';
        poll();
      } else if (decision === 'granted' && !started) poll();
    }

    function identify(hrd) {
      if (!active || started || decision === 'denied' || pending || !config || !config.identify
          || !config.identityUrl || typeof hrd.identify !== 'function' || readConsent(hrd) !== 'granted') return;
      var token = generation;
      started = true;
      function retry() {
        if (token !== generation || ++failures >= 3) return;
        started = false;
        schedule(function () { if (active && token === generation) poll(); }, delivery.SLOW_MS);
      }
      http(config.identityUrl, { consent: 'granted' }).then(function (body) {
        if (token !== generation) return;
        if (body && body.ok === false && !body.error) return;
        if (!body || !body.ok || !body.userId || getHrd() !== hrd || readConsent(hrd) !== 'granted') {
          retry();
          return;
        }
        return Promise.resolve(hrd.identify(String(body.userId), nonEmptyTraits(body.traits))).then(function (result) {
          reconcile(hrd);
          if (result === false || (result && result.success === false)) retry();
        });
      }).catch(function () { reconcile(hrd); retry(); });
    }

    function invalidate() {
      generation++;
      failures = 0;
      started = false;
    }

    function tracker() {
      if (!active) return null;
      var hrd = getHrd();
      if (!hrd || typeof hrd.track !== 'function') return null;
      if (observed !== hrd && typeof hrd.consent === 'function') {
        if (pending === 'granted' && readConsent(hrd) === 'denied') {
          decision = 'denied';
          pending = null;
        }
        observed = hrd;
        var original = hrd.consent;
        hrd.consent = function (state) {
          decision = normalizeConsent(state);
          if (decision !== 'granted') invalidate();
          var result = original.apply(hrd, arguments);
          if (result && typeof result.then === 'function') {
            result.then(function () { reconcile(hrd); }, function () { reconcile(hrd); });
          }
          if (decision === 'granted' && !pending) poll();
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
      if (!active) return;
      var hrd;
      try { hrd = tracker(); } catch (error) { hrd = null; }
      if (hrd) {
        identify(hrd);
        if (started || !config || !config.identify || !config.identityUrl || decision === 'denied'
            || (!decision && readConsent(hrd) === 'denied')) return;
      }
      if (polling) return;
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
        if (loading) loading.setAttribute('data-consent', next);
        if (next === 'denied') invalidate();
        poll();
      }
      return true;
    }

    function resume(changed) {
      if (changed) {
        invalidate();
        var hrd = getHrd();
        var choice = decision;
        // Virgo clears userId synchronously on denial.
        if (hrd && typeof hrd.consent === 'function') hrd.consent('denied');
        decision = pending = choice;
      }
      if (active && !changed) return;
      active = true;
      polling = false;
      poll();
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
        if (event.persisted) {
          // A literal captured when this document loaded cannot prove a
          // current grant after another page changed the CMP decision.
          var source = Object.getOwnPropertyDescriptor(win, 'hardalAnalyticsConsent');
          var live = source && (source.get || typeof source.value === 'function');
          decision = pending = live ? savedConsent(win) || 'denied' : 'denied';
          if (loading) loading.setAttribute('data-consent', decision);
          if (decision === 'denied') resume(false);
        }
      });
    }
    return { tracker, consent, prepare, resume, boot: function (settings) { config = settings; poll(); } };
  }
  return { loadTracker, bridge, normalizeConsent, readConsent, accountPayload, nonEmptyTraits };
}));
