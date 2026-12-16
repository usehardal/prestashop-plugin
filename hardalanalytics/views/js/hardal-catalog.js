window.HardalCatalog = (function () {

  function selection(location) {
    var query = new URLSearchParams(location.search || '');
    var groups = [];
    query.forEach(function (value, key) {
      if (/^group\[\d+\]$/.test(key) && /^\d+$/.test(value)) groups.push(value);
    });
    var hash = (location.hash || '').split('/').map(function (part) {
      return (/^(\d+)-/.exec(part) || [])[1];
    }).filter(Boolean);
    return {
      attributes: (hash.length ? hash : groups).join(','),
      idProductAttribute: Number(query.get('id_product_attribute') || 0),
    };
  }

  function promotions(win, send, ready, impressions) {
    var selector = '[data-promotion-id]';
    function fields(node) {
      var data = node.dataset;
      var payload = { promotion_id: data.promotionId };
      if (data.promotionName) payload.promotion_name = data.promotionName;
      if (data.creativeName) payload.creative_name = data.creativeName;
      if (data.creativeSlot) payload.creative_slot = data.creativeSlot;
      return payload;
    }
    if (impressions && win.IntersectionObserver && win.document.querySelectorAll) {
      var seen = new WeakSet();
      var observer = new win.IntersectionObserver(function (entries) {
        entries.forEach(function (entry) {
          if (!entry.isIntersecting || seen.has(entry.target)) return;
          seen.add(entry.target);
          observer.unobserve(entry.target);
          send('view_promotion', fields(entry.target));
        });
      });
      function scan() {
        win.document.querySelectorAll(selector).forEach(function (node) {
          if (!seen.has(node)) observer.observe(node);
        });
      }
      scan();
      ready(function (ps) { ps.on('updateProductList', scan); });
      if (win.MutationObserver) {
        new win.MutationObserver(scan).observe(win.document, { childList: true, subtree: true });
      }
    }
    return function (target) {
      var offer = target && target.closest && target.closest(selector);
      if (offer && offer.dataset && offer.dataset.promotionId) send('select_promotion', fields(offer));
    };
  }

  function bind(win, config, send, ready, impressions) {
    var doc = win.document;
    var list = config.list;
    var product = config.product;
    var lastQuick;
    var wishes = new Set();
    var WISH_WINDOW_MS = 1000;

    function select(found) {
      if (!found || !list) return;
      var index = list.keys.indexOf(found.id + ':' + found.attr);
      var item = selectItemPayload(list.payload, index);
      if (item) send('select_item', item);
    }

    function wishlist(event) {
      if (!event || event.success === false || event.error || event.hasError) return;
      var found = productIds(event.product || event.reason || event);
      if (!found) return;
      var key = found.id + ':' + found.attr;
      var payload;
      if (product && product.id === Number(found.id) && (!Number(found.attr) || product.attribute === Number(found.attr))) {
        payload = product.payload;
      } else if (list) {
        var index = list.keys.indexOf(key);
        if (index < 0 && !Number(found.attr)) {
          var matches = list.keys.filter(function (pair) { return pair.split(':')[0] === String(found.id); });
          if (matches.length === 1) index = list.keys.indexOf(matches[0]);
        }
        if (index < 0) return;
        var item = Object.assign({}, list.payload.items[index]);
        delete item.index;
        payload = { currency: list.currency, value: item.price, items: [item] };
      }
      if (!payload || wishes.has(payload.items[0].item_id)) return;
      var sku = payload.items[0].item_id;
      wishes.add(sku);
      win.setTimeout(function () { wishes.delete(sku); }, WISH_WINDOW_MS);
      send('add_to_wishlist', payload);
    }

    if (impressions && product) send('view_item', product.payload);
    if (impressions && config.page === 'search') {
      var term = new URLSearchParams((win.location || {}).search || '').get('s');
      if (term && term.trim() && !/@|(?:token|key)=/i.test(term)) send('search', { search_term: term.trim() });
    }
    if (impressions && list) send('view_item_list', list.payload);
    ready(function (ps) {
      ps.on('updateProductList', function (event) {
        var next = event && event.hardal;
        var changed = next && (!list || list.keys.join() !== next.keys.join());
        list = next;
        if (changed) send('view_item_list', list.payload);
      });
      ps.on('updatedProduct', function (event) {
        var next = event && event.hardal;
        if (config.page !== 'product' || !next || (product && product.id !== next.id)) return;
        var changed = !product || product.attribute !== next.attribute;
        product = next;
        if (changed) send('view_item', product.payload);
      });
      ps.on('clickQuickView', function (source) {
        if (source && typeof source.target === 'object') source = source.target;
        if (source && source.jquery) source = source[0];
        if (source && source.closest) source = source.closest('[data-id-product]') || source;
        var found = productIds(source);
        if (!found) return;
        var trigger = found.id + ':' + found.attr;
        if (lastQuick === trigger) return;
        lastQuick = trigger;
        Promise.resolve().then(function () { lastQuick = null; });
        select(found);
      });
      var boundBus;
      function bindWishlist() {
        var bus = win.WishlistEventBus;
        if (!bus || bus === boundBus || typeof bus.$on !== 'function') return;
        boundBus = bus;
        // blockwishlist emits addedToWishlist even on failure, immediately after showToast.
        var saved = false;
        bus.$on('showToast', function (event) {
          saved = !!(event && event.detail && event.detail.type === 'success');
          Promise.resolve().then(function () { saved = false; });
        });
        bus.$on('addedToWishlist', function (event) {
          if (!saved) return;
          saved = false;
          var detail = event && event.detail;
          if (detail) wishlist({ idProduct: detail.productId, idProductAttribute: detail.productAttributeId });
        });
      }
      ps.on('wishlistEventBusInit', bindWishlist);
      bindWishlist();
      ps.on('addToWishlist', wishlist);
      ps.on('addedToWishlist', wishlist);
    });
    var selectPromotion = promotions(win, send, ready, impressions);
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
    var linked;
    var current = node;
    while (current && current !== doc) {
      var tag = current.tagName ? String(current.tagName).toUpperCase() : '';
      // Classic may emit clickQuickView after our document listener runs.
      if (current.getAttribute && current.getAttribute('data-link-action') === 'quickview') {
        return null;
      }
      if (tag === 'A') {
        // Classic swatches link to another combination without its dataset.
        if (current.matches && current.matches('.variant-links a, .color, .texture')) {
          if (!current.href) return null;
          linked = selection(new URL(current.href, doc.baseURI));
          if (linked.attributes || !(linked.idProductAttribute > 0)) return null;
        }
        clickable = true;
      }
      var found = clickable && productIds(current);
      if (found) {
        if (linked) found.attr = linked.idProductAttribute;
        return found;
      }
      current = current.parentNode;
    }
    return null;
  }

  return bind;
})();
