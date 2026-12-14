(function (factory) {
  if (typeof module === 'object' && module.exports) module.exports = factory();
  else window.HardalCatalog = factory();
}(function () {
  var LIST_LIMIT = 48;

  function selection(location, config) {
    var query = new URLSearchParams(location.search || '');
    var groups = [];
    query.forEach(function (value, key) {
      if (/^group\[\d+\]$/.test(key) && /^\d+$/.test(value)) groups.push(value);
    });
    var hash = (location.hash || '').split('/').map(function (part) {
      return (/^(\d+)-/.exec(part) || [])[1];
    }).filter(Boolean);
    return {
      idProduct: config.productId, quantity: 1,
      attributes: (hash.length ? hash : groups).join(','),
      idProductAttribute: Number(query.get('id_product_attribute') || config.attribute || 0),
    };
  }

  function promotions(win, send) {
    var selector = '[data-promotion-id]';
    function fields(node) {
      var data = node.dataset;
      var payload = { promotion_id: data.promotionId };
      if (data.promotionName) payload.promotion_name = data.promotionName;
      if (data.creativeName) payload.creative_name = data.creativeName;
      if (data.creativeSlot) payload.creative_slot = data.creativeSlot;
      return payload;
    }
    if (win.IntersectionObserver && win.document.querySelectorAll) {
      var seen = new WeakSet();
      var observer = new win.IntersectionObserver(function (entries) {
        entries.forEach(function (entry) {
          if (!entry.isIntersecting || seen.has(entry.target)) return;
          seen.add(entry.target);
          observer.unobserve(entry.target);
          send('view_promotion', fields(entry.target));
        });
      });
      win.document.querySelectorAll(selector).forEach(function (node) { observer.observe(node); });
    }
    return function (target) {
      var offer = target && target.closest && target.closest(selector);
      if (offer && offer.dataset && offer.dataset.promotionId) send('select_promotion', fields(offer));
    };
  }

  function bind(win, config, http, send, start, ready, cart) {
    var doc = win.document;
    var list = config.list;
    var initial = (config.events || []).find(function (e) { return e.name === 'view_item_list'; });
    var payload = initial && initial.payload;
    var signature;
    var revision = 0;
    var selected = '';
    var viewRevision = 0;
    var resolved;
    var lastQuick;
    var wishes = new Set();
    var WISH_WINDOW_MS = 1000;

    function view(parsed) {
      if (!parsed.idProduct || !config.snapshotUrl) return;
      var key = JSON.stringify(parsed);
      if (selected === key) return;
      selected = key;
      var version = ++viewRevision;
      parsed.resolved = function (attr) { parsed.attribute = attr; };
      start({
        name: 'view_item', line: parsed,
        current: function () { return version === viewRevision; },
        failed: function () { if (version === viewRevision) selected = ''; },
        update: function () {
          if (version !== viewRevision) return false;
          var variant = String(parsed.attribute || parsed.idProductAttribute || parsed.attributes || 0);
          if (variant === resolved) return false;
          resolved = variant;
          return true;
        },
      });
    }

    function current() { view(selection(win.location || {}, config)); }

    function refresh() {
      if (!list || !doc || !doc.querySelectorAll) return;
      var ids = [];
      var nodes = doc.querySelectorAll('#js-product-list [data-id-product], #products .product-miniature[data-id-product]');
      for (var i = 0; i < nodes.length && ids.length < LIST_LIMIT; i++) {
        var found = productIds(nodes[i]);
        if (!found) continue;
        var pair = found.id + '-' + found.attr;
        if (ids.indexOf(pair) < 0) ids.push(pair);
      }
      if (!ids.length && signature === undefined && list.products) ids = list.products;
      var next = ids.join(',');
      if (signature === next) return;
      signature = next;
      var version = ++revision;
      list.map = {};
      payload = null;
      ids.forEach(function (id, index) { list.map[id.replace('-', ':')] = index; });
      if (!next) return;
      var query = 'scope=list&ajax=1&item_list_id=' + encodeURIComponent(list.item_list_id)
        + '&item_list_name=' + encodeURIComponent(list.item_list_name)
        + '&products=' + encodeURIComponent(next);
      start({
        name: 'view_item_list', listQuery: query,
        current: function () { return version === revision; },
        failed: function () { if (version === revision) signature = ''; },
        update: function (body) {
          if (version !== revision) return false;
          var keys = body.productKeys || ids;
          list.map = {};
          payload = body.payload;
          payload.items.forEach(function (item, index) {
            if (keys[index]) list.map[keys[index].replace('-', ':')] = index;
          });
          return true;
        },
      });
    }

    function select(found) {
      if (!found || !list || !list.map) return;
      var index = list.map[found.id + ':' + found.attr];
      if (index == null) index = list.map[found.id + ':0'];
      if (index == null) return;
      var item = selectItemPayload(payload, index);
      if (item) send('select_item', item);
      else if (!payload) start({ name: 'select_item', line: {
        idProduct: found.id, idProductAttribute: found.attr, quantity: 1,
      }, list: { item_list_id: list.item_list_id, item_list_name: list.item_list_name, index: index } });
    }

    function wishlist(event) {
      if (!event || event.success === false || event.error || event.hasError) return;
      var found = productIds(event.product || event.reason || event);
      if (!found) return;
      var key = found.id + ':' + found.attr;
      if (wishes.has(key)) return;
      wishes.add(key);
      win.setTimeout(function () { wishes.delete(key); }, WISH_WINDOW_MS);
      start({ name: 'add_to_wishlist', line: { idProduct: found.id, idProductAttribute: found.attr, quantity: 1 } });
    }

    if (config.page === 'product') {
      current();
      win.addEventListener('hashchange', current);
    }
    if (config.page === 'search') {
      var term = new URLSearchParams((win.location || {}).search || '').get('s');
      if (term && term.trim() && !/@|(?:token|key)=/i.test(term)) send('search', { search_term: term.trim() });
    }
    if (list && !payload) refresh();
    ready(function (ps) {
      ps.on('updateProductList', function () {
        if (win.requestAnimationFrame) win.requestAnimationFrame(refresh);
        else refresh();
      });
      ps.on('updatedProduct', function (event) {
        if (config.page !== 'product') return;
        var ids = productIds(event);
        if (ids && Number(ids.id) !== Number(config.productId)) return;
        var attr = event && (event.id_product_attribute || event.idProductAttribute);
        if (attr) view({ idProduct: config.productId, quantity: 1, idProductAttribute: Number(attr) });
        else current();
      });
      ps.on('clickQuickView', function (source) {
        var trigger = source;
        if (source && source.jquery) source = source[0];
        if (source && source.closest) source = source.closest('[data-id-product]') || source;
        var found = productIds(source);
        if (!found || lastQuick === trigger) return;
        lastQuick = trigger;
        Promise.resolve().then(function () { lastQuick = null; });
        select(found);
      });
      if (!config.nativeWishlist) {
        ps.on('addToWishlist', wishlist);
        ps.on('addedToWishlist', wishlist);
      }
    });
    var selectPromotion = promotions(win, send);
    return function (target) {
      selectPromotion(target);
      select(productFromClick(target, doc));
    };
  }

  function selectItemPayload(listPayload, index) {
    if (!listPayload || !Array.isArray(listPayload.items) || listPayload.items[index] == null) {
      return null;
    }
    return {
      item_list_id: listPayload.item_list_id,
      item_list_name: listPayload.item_list_name,
      items: [listPayload.items[index]],
    };
  }

  function productIds(source) {
    if (!source) {
      return null;
    }
    var data = source.dataset || source;
    var id = data.idProduct || data.id_product;
    var attr = data.idProductAttribute || data.id_product_attribute;
    if (source.getAttribute) {
      id = id || source.getAttribute('data-id-product');
      attr = attr || source.getAttribute('data-id-product-attribute');
    }
    return id ? { id: id, attr: attr || 0 } : null;
  }

  function productFromClick(node, doc) {
    var clickable = false;
    var current = node;
    while (current && current !== doc) {
      var tag = current.tagName ? String(current.tagName).toUpperCase() : '';
      // Classic may emit clickQuickView after our document listener runs.
      if (current.getAttribute && current.getAttribute('data-link-action') === 'quickview') {
        return null;
      }
      if (tag === 'A') {
        clickable = true;
      }
      var found = clickable && productIds(current);
      if (found) {
        return found;
      }
      current = current.parentNode;
    }
    return null;
  }

  return { bind, selectItemPayload };
}));
