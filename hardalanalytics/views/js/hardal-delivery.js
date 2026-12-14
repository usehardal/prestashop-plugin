(function (factory) {
  if (typeof module === 'object' && module.exports) module.exports = factory();
  else window.HardalDelivery = factory();
}(function () {
  var LIMIT = 100;
  var FAST_ATTEMPTS = 200;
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
        storage(win, 'localStorage', storageKey(id), '1');
        storage(win, 'sessionStorage', storageKey(id), '1');
      },
    };
  }

  function createQueue(options) {
    var items = [];
    var waiting = false;
    var attempts = 0;
    var schedule = options.schedule || setTimeout;

    function pump() {
      if (waiting || !items.length) return;
      waiting = true;
      try {
        var tracker = options.getHrd();
        while (items.length && tracker && typeof tracker.track === 'function') {
          var event = items[0];
          tracker.track(event.name, event.payload);
          items.shift();
          if (options.sent) options.sent(event);
        }
      } catch (error) {
        // A tracker still initializing can throw. Keep only the unsent suffix.
      }
      if (!items.length) {
        attempts = 0;
        waiting = false;
        return;
      }
      attempts += 1;
      schedule(function () {
        waiting = false;
        pump();
      }, attempts < (options.maxAttempts || FAST_ATTEMPTS) ? FAST_MS : SLOW_MS);
    }

    return {
      enqueue: function (name, payload) {
        if (items.length >= LIMIT) {
          var index = items.findIndex(function (item) { return item.name !== 'purchase'; });
          if (index < 0) return;
          items.splice(index, 1);
        }
        items.push({ name: name, payload: payload });
        pump();
      },
      pending: function () { return items.slice(); },
      drain: function () { return items.splice(0); },
    };
  }

  // Only transfer work the tracker has not accepted. Its own pagehide listener
  // sends accepted events via beacon/keepalive. A restored page relinquishes
  // its old promises even when a request finished while the page was frozen.
  function navigation(win, config, queue, run, send) {
    var key = 'hardalanalytics:pending:' + config.scope;
    var jobs = new Set();
    var hidden = false;
    function start(job) {
      if (hidden || jobs.size >= LIMIT) return;
      jobs.add(job);
      return run(job).then(function (payload) {
        if (jobs.delete(job) && payload) send(job.name, payload);
      }).catch(function () { jobs.delete(job); });
    }
    function resume() {
      hidden = false;
      var raw = storage(win, 'sessionStorage', key);
      if (!raw || !storage(win, 'sessionStorage', key, '')) return;
      try {
        var saved = JSON.parse(raw);
        if (!(saved.until > Date.now()) || !Array.isArray(saved.entries)) return;
        saved.entries.slice(0, LIMIT).forEach(function (entry) {
          if (entry.payload) send(entry.name, entry.payload);
          else start(entry);
        });
      } catch (error) {
        // Ignore a damaged tab cache.
      }
    }
    if (win.addEventListener) {
      win.addEventListener('pagehide', function () {
        hidden = true;
        var entries = queue.pending().concat(Array.from(jobs)).slice(0, LIMIT);
        if (!entries.length) return;
        if (storage(win, 'sessionStorage', key, JSON.stringify({
          until: Date.now() + REPLAY_MS, entries: entries,
        }))) {
          queue.drain();
          jobs.clear();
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
    var arrival = config.page === 'order' && Number(storage(win, 'sessionStorage', checkoutKey)) > Date.now();
    storage(win, 'sessionStorage', checkoutKey, '');
    var pageEvents = ['view_item', 'view_item_list', 'view_cart', 'search', 'begin_checkout'];
    return {
      arrival: arrival,
      accept: function (name, payload) {
        if (!config.scope || pageEvents.indexOf(name) < 0) return true;
        var key = prefix + name;
        var serialized = JSON.stringify(payload);
        var hash = 0;
        for (var i = 0; i < serialized.length; i++) hash = (Math.imul(31, hash) + serialized.charCodeAt(i)) | 0;
        var signature = String(hash);
        var last = previous[name] || (reload && storage(win, 'sessionStorage', key));
        previous[name] = signature;
        return last !== signature;
      },
      sent: function (name) {
        if (previous[name]) storage(win, 'sessionStorage', prefix + name, previous[name]);
        if (name === 'begin_checkout' && config.page !== 'order') {
          storage(win, 'sessionStorage', checkoutKey, String(Date.now() + REPLAY_MS));
        }
      },
    };
  }

  return { pageGuard, storage, storageKey, createPurchaseGuard, createQueue, navigation, FAST_MS, SLOW_MS, FAST_ATTEMPTS, LIMIT };
}));
