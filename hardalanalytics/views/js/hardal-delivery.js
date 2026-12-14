(function (factory) {
  if (typeof module === 'object' && module.exports) module.exports = factory();
  else window.HardalDelivery = factory();
}(function () {
  var LIMIT = 100;
  var FAST_ATTEMPTS = 200;
  var CLAIM_RETRIES = 3;
  var FAST_MS = 50;
  var SLOW_MS = 2000;
  var REPLAY_MS = 5 * 60 * 1000;

  function storageKey(id) {
    return 'hardalanalytics:purchase:' + id;
  }

  function storage(win, area, key, value) {
    try {
      var store = win[area];
      if (value === undefined) return store.getItem(key);
      store.setItem(key, value);
      return true;
    } catch (error) {
      return null;
    }
  }

  function createPurchaseGuard(win) {
    var recent = [];
    return {
      alreadySent: function (id) {
        return recent.indexOf(id) >= 0 || storage(win, 'localStorage', storageKey(id)) === '1'
          || storage(win, 'sessionStorage', storageKey(id)) === '1';
      },
      markSent: function (id) {
        recent.push(id);
        if (recent.length > LIMIT) recent.shift();
        ['localStorage', 'sessionStorage'].forEach(function (area) {
          try {
            var store = win[area];
            var key = 'hardalanalytics:recent';
            var ids = JSON.parse(store.getItem(key) || '[]');
            if (!Array.isArray(ids)) ids = [];
            if (ids.indexOf(id) < 0) ids.push(id);
            if (ids.length > LIMIT) store.removeItem(storageKey(ids.shift()));
            store.setItem(key, JSON.stringify(ids));
            store.setItem(storageKey(id), '1');
          } catch (error) {
            // The in-memory guard is still active.
          }
        });
      },
    };
  }

  function createQueue(options) {
    var items = [];
    var jobs = new Set();
    var waiting = false;
    var attempts = 0;
    var schedule = options.schedule || setTimeout;

    function priority(entry) {
      if (entry.receipt || entry.name === 'purchase') return 3;
      if (['begin_checkout', 'add_shipping_info', 'add_payment_info', 'refund'].includes(entry.name)) return 2;
      return entry.name.indexOf('view_') === 0 ? 0 : 1;
    }

    function release(entry) {
      if (entry.failed) entry.failed();
      if (options.failed) options.failed(entry);
    }

    function reserve(entry) {
      if (items.length + jobs.size < LIMIT) return true;
      var victim;
      items.concat(Array.from(jobs)).forEach(function (candidate) {
        if (!candidate.inFlight && (!victim || priority(candidate) < priority(victim))) victim = candidate;
      });
      if (!victim || priority(victim) > priority(entry)) {
        release(entry);
        return false;
      }
      if (!jobs.delete(victim)) items.splice(items.indexOf(victim), 1);
      release(victim);
      return true;
    }

    function retry() {
      if (waiting) return;
      waiting = true;
      schedule(function () {
        waiting = false;
        pump();
      }, ++attempts < (options.maxAttempts || FAST_ATTEMPTS) ? FAST_MS : SLOW_MS);
    }

    function accepted(body) {
      return !!body && body.success === true && !(body.data && (body.data.accepted === false || body.data.skipped));
    }

    function finish(event, accepted) {
      var index = items.indexOf(event);
      if (index < 0) return;
      event.inFlight = false;
      items.splice(index, 1);
      if (accepted) {
        if (options.sent) options.sent(event);
      } else if (++event.failures < 5) {
        items.push(event);
        retry();
      } else release(event);
    }

    function pump() {
      if (waiting || !items.length) return;
      items = items.filter(function (entry) {
        if (entry.inFlight || entry.until > Date.now()) return true;
        release(entry);
        return false;
      });
      if (!items.length) return;
      var tracker;
      try { tracker = options.getHrd(); } catch (error) { return retry(); }
      if (!tracker || typeof tracker.track !== 'function') return retry();
      attempts = 0;
      items.slice().forEach(function (event) {
        if (event.inFlight || items.indexOf(event) < 0) return;
        event.inFlight = true;
        try {
          var result = tracker.track(event.name, event.payload);
          if (result && typeof result.then === 'function') {
            result.then(function (body) { finish(event, accepted(body)); },
              function () { finish(event, false); });
          } else finish(event, typeof result === 'object' ? accepted(result) : result !== false);
        } catch (error) { finish(event, false); }
      });
    }

    return {
      jobs, reserve, release, pump,
      enqueue: function (name, payload, meta) {
        var entry = Object.assign({ until: Date.now() + REPLAY_MS, failures: 0 }, meta,
          { name: name, payload: payload, inFlight: false });
        if (!reserve(entry)) return false;
        items.push(entry);
        pump();
        return true;
      },
      pending: function () { return items.slice(); },
      drain: function () { items = items.filter(function (entry) { return entry.inFlight; }); },
    };
  }

  function navigation(win, config, queue, run, send, reclaim, bootstrap) {
    var key = 'hardalanalytics:pending:' + config.scope;
    var jobs = queue.jobs;
    var hidden = false;
    var owner;
    var generation = 0;
    function start(job) {
      if (hidden || !queue.reserve(job)) return;
      if (!job.until) job.until = Date.now() + REPLAY_MS;
      jobs.add(job);
      function fail() {
        if (jobs.delete(job)) queue.release(job);
      }
      function attempt() {
        if (!jobs.has(job) || hidden) return;
        run(job).then(function (payload) {
          if (!payload) return fail();
          if (jobs.delete(job)) send(job.name, payload, job);
        }).catch(function () {
          job.tries = (job.tries || 0) + 1;
          if (job.tries < 3 && jobs.has(job) && !job.extra) win.setTimeout(attempt, SLOW_MS);
          else fail();
        });
      }
      attempt();
    }
    function resume(ready, attempt) {
      attempt = attempt || 0;
      hidden = false;
      var current = ++generation;
      function complete(session) {
        if (hidden || current !== generation) return;
        restore(session && session.owner);
        if (ready) ready();
      }
      if (!bootstrap) return complete();
      bootstrap().then(complete, function () {
        if (attempt >= CLAIM_RETRIES) return;
        win.setTimeout(function () {
          if (!hidden && current === generation) resume(ready, attempt + 1);
        }, SLOW_MS);
      });
    }
    function restore(fingerprint) {
      owner = typeof fingerprint === 'string' ? fingerprint : '';
      queue.pump();
      var raw = storage(win, 'sessionStorage', key);
      if (!raw || !storage(win, 'sessionStorage', key, '')) return;
      try {
        var saved = JSON.parse(raw);
        if (!owner || owner !== saved.owner || !(saved.until > Date.now()) || !Array.isArray(saved.entries)) return;
        saved.entries.slice(0, LIMIT).forEach(function (entry) {
          if (entry.until <= Date.now()) return;
          if (entry.receipt) reclaim(0, entry.receipt);
          else if (entry.payload) send(entry.name, entry.payload, entry);
          // Without an original snapshot only checkout arrival can establish the cart.
          else if (!entry.extra && (entry.name !== 'begin_checkout' || config.page === 'order')) start(entry);
        });
      } catch (error) {
        // Ignore a damaged tab cache.
      }
    }
    if (win.addEventListener) {
      win.addEventListener('pagehide', function () {
        hidden = true;
        generation++;
        var entries = queue.pending().concat(Array.from(jobs)).filter(function (entry) {
          return !entry.inFlight && (entry.payload || !entry.current || entry.current());
        }).map(function (entry) {
          return entry.receipt ? { receipt: entry.receipt } : entry;
        });
        if (storage(win, 'sessionStorage', key, JSON.stringify({
          owner: owner, until: Date.now() + REPLAY_MS, entries: owner ? entries : [],
        }))) {
          queue.drain();
          jobs.clear();
          owner = null;
        }
      });
      win.addEventListener('pageshow', function (event) {
        if (event.persisted) resume();
      });
    }
    return { start, resume, active: function () { return !hidden; } };
  }

  // Store one fingerprint per page event, never the search term or cart.
  function pageGuard(win, config) {
    var prefix = 'hardalanalytics:page:' + config.scope + ':';
    var navigation = win.performance && win.performance.getEntriesByType
      && win.performance.getEntriesByType('navigation')[0];
    var reload = navigation && ['reload', 'back_forward'].includes(navigation.type);
    var previous = {};
    var checkoutKey = prefix + 'checkout-click';
    if (config.page === 'order-confirmation') {
      [checkoutKey, prefix + 'add_shipping_info', prefix + 'add_payment_info'].forEach(function (key) {
        storage(win, 'sessionStorage', key, '');
      });
    }
    var pageEvents = ['view_item', 'view_item_list', 'view_cart', 'search', 'begin_checkout'];
    return {
      accept: function (name, payload, meta) {
        if (name === 'begin_checkout') {
          return storage(win, 'sessionStorage', checkoutKey) !== String(meta.cartId || 'current');
        }
        if (!config.scope || (!meta.extra && pageEvents.indexOf(name) < 0)) return true;
        var key = prefix + name;
        var serialized = JSON.stringify(meta.extra ? [meta.cartId, meta.label || meta.extra] : payload);
        var hash = 0;
        for (var i = 0; i < serialized.length; i++) hash = (Math.imul(31, hash) + serialized.charCodeAt(i)) | 0;
        var signature = String(hash);
        meta.signature = signature;
        if (meta.extra) return storage(win, 'sessionStorage', key) !== signature;
        var last = previous[name] || (reload && storage(win, 'sessionStorage', key));
        previous[name] = signature;
        return last !== signature;
      },
      sent: function (name, meta) {
        if (meta.signature) storage(win, 'sessionStorage', prefix + name, meta.signature);
        if (name === 'begin_checkout') {
          storage(win, 'sessionStorage', checkoutKey, String(meta.cartId || 'current'));
        }
      },
    };
  }

  return { pageGuard, storage, storageKey, createPurchaseGuard, createQueue, navigation, FAST_MS, SLOW_MS, FAST_ATTEMPTS, CLAIM_RETRIES, LIMIT };
}));
