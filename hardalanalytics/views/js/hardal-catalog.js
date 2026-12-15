window.HardalCatalog = (function () {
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

  function bind(win, config, snapshot, send, ready, impressions, consentVersion) {
    var doc = win.document;
    var list = config.list;
    var payload;
    var signature;
    var revision = 0;
    var selected = '';
    var viewRevision = 0;
    var resolved;
    var lastQuick;
    var pendingClicks = [];
    var heartObservers = new WeakMap();
    var currentProduct;
    var wishes = new Set();
    var clickedHearts = new Set();
    var WISH_WINDOW_MS = 1000;
    var WISH_DIALOG_MS = 120000; // Bound observation when the shopper dismisses the picker.

    function view(parsed) {
      if (!parsed.idProduct || !config.snapshotUrl) return;
      var key = JSON.stringify(parsed);
      if (selected === key) return;
      selected = key;
      currentProduct = parsed;
      var version = ++viewRevision;
      product(parsed.idProduct, parsed.idProductAttribute, parsed.attributes).then(function (body) {
        if (version !== viewRevision) return;
        if (!body.ok) { selected = ''; return; }
        currentProduct = { idProduct: parsed.idProduct, idProductAttribute: body.attribute };
        if (resolved === body.attribute) return;
        resolved = body.attribute;
        if (impressions || version > 1) send('view_item', body.payload);
      });
    }

    function product(id, attr, groups) {
      var data = { id_product: id, id_product_attribute: attr || 0, quantity: 1 };
      if (groups) data.attributes = groups;
      return snapshot(data);
    }

    function current() { view(selection(win.location || {}, config)); }

    function refresh(silent) {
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
      pendingClicks.length = 0;
      if (!next) return;
      snapshot({ scope: 'list', item_list_id: list.item_list_id, item_list_name: list.item_list_name,
        products: next }).then(function (body) {
        if (version !== revision) return;
        if (!body.ok) { signature = ''; return; }
        payload = body.payload;
        body.productKeys.forEach(function (key, index) { list.map[key] = index; });
        if (silent !== true && (impressions || version > 1)) send('view_item_list', payload);
        pendingClicks.splice(0).forEach(function (click) {
          if (click.version === consentVersion()) select(click.found);
        });
      });
    }

    function select(found) {
      if (!found || !list || !list.map) return;
      var index = list.map[found.id + ':' + found.attr];
      if (index == null) return;
      var item = selectItemPayload(payload, index);
      if (item) send('select_item', item);
    }

    function wishlist(event) {
      if (!event || event.success === false || event.error || event.hasError) return;
      var found = productIds(event.product || event.reason || event);
      if (!found) return;
      // Some themes confirm only the product, even for a non-default combination.
      var candidates = Array.from(clickedHearts).filter(function (heart) {
        return heart.version === consentVersion() && String(heart.id) === String(found.id) && heart.current();
      });
      if (!Number(found.attr) && candidates.length) {
        // A product-only signal has no variant to match. Use the most recent click.
        fallbackWish(candidates[candidates.length - 1]);
        return;
      }
      if (wishes.has(wishKey(found))) return;
      // The newest click may receive theme success before its observer runs.
      var latest = candidates[candidates.length - 1];
      var clicked = candidates.reverse().find(function (heart) {
        return (heart === latest || heart.waiting) && Number(heart.attr) === Number(found.attr);
      }) || latest;
      if (clicked && !clicked.confirmed) {
        if (clicked.groups || Number(clicked.attr) !== Number(found.attr)) {
          clicked.snapshot = clicked.result = null;
        }
        clicked.attr = found.attr;
        clicked.groups = '';
        found = clicked;
      }
      sendWish(found);
    }

    function fallbackWish(found) {
      // Prefer an explicit theme confirmation over potentially stale button data.
      if (found.waiting || found.confirmed) return;
      found.waiting = true;
      found.snapshot = product(found.id, found.attr, found.groups);
      found.snapshot.then(function (body) { found.result = body; });
      win.setTimeout(function () {
        found.waiting = false;
        if (found.version !== consentVersion()) return;
        sendWish(found);
      }, WISH_WINDOW_MS);
    }

    function wishKey(found) {
      return consentVersion() + ':' + found.id + ':' + (found.groups || '') + ':' + found.attr;
    }

    function sendWish(found) {
      var version = consentVersion();
      var key = wishKey(found);
      if (found.confirmed) return;
      found.confirmed = true;
      if (clickedHearts.has(found)) win.setTimeout(function () { clickedHearts.delete(found); }, WISH_WINDOW_MS);
      if (wishes.has(key)) return;
      wishes.add(key);
      win.setTimeout(function () { wishes.delete(key); }, WISH_WINDOW_MS);
      function deliver(body) {
        if (body.ok && version === consentVersion()) send('add_to_wishlist', body.payload);
      }
      if (found.result) deliver(found.result);
      else (found.snapshot || product(found.id, found.attr, found.groups)).then(deliver);
    }

    win.addEventListener('pagehide', function () {
      clickedHearts.forEach(function (heart) {
        if (heart.result && heart.version === consentVersion()) sendWish(heart);
      });
    });

    // blockwishlist uses a private Vue bus. Watch only the empty heart the shopper clicked.
    function watchHeart(target) {
      var button = target && target.closest && target.closest('.wishlist-button-add');
      if (!button || !button.querySelector || !win.MutationObserver) return;
      var previous = heartObservers.get(button);
      if (previous) {
        previous.observer.disconnect();
        clickedHearts.delete(previous.found);
      }
      function icon() {
        var node = button.querySelector('i');
        return node && node.textContent.trim();
      }
      if (icon() !== 'favorite_border') return;
      function buttonProduct() { return productIds(button.closest('[data-id-product]')); }
      var found = buttonProduct();
      var original = JSON.stringify(found);
      var viewAtClick = viewRevision;
      if (currentProduct && (!found || (!Number(found.attr) && String(found.id) === String(currentProduct.idProduct)))) {
        found = { id: currentProduct.idProduct, attr: currentProduct.idProductAttribute, groups: currentProduct.attributes };
      }
      if (!found) return;
      found.current = function () {
        return original === JSON.stringify(buttonProduct()) &&
          (String(found.id) !== String(config.productId) || viewAtClick === viewRevision);
      };
      found.version = consentVersion();
      clickedHearts.forEach(function (earlier) {
        if (String(earlier.id) === String(found.id) && Number(earlier.attr) === Number(found.attr) &&
            earlier.groups === found.groups) {
          earlier.observer.disconnect();
          clickedHearts.delete(earlier);
        }
      });
      clickedHearts.add(found);
      var observer = new win.MutationObserver(function () {
        if (icon() !== 'favorite') return;
        observer.disconnect();
        heartObservers.delete(button);
        // A reused button can reflect a different, already saved combination.
        if (!found.current() || found.version !== consentVersion()) {
          clickedHearts.delete(found);
          return;
        }
        fallbackWish(found);
      });
      found.observer = observer;
      var watch = { observer, found };
      heartObservers.set(button, watch);
      win.setTimeout(function () {
        clickedHearts.delete(found);
        if (heartObservers.get(button) !== watch) return;
        observer.disconnect();
        heartObservers.delete(button);
      }, WISH_DIALOG_MS);
      observer.observe(button, { childList: true, subtree: true, characterData: true });
    }

    doc.addEventListener('click', function (event) { watchHeart(event.target); }, true);
    if (config.page === 'product') {
      current();
      win.addEventListener('hashchange', current);
    }
    if (impressions && config.page === 'search') {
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
      ps.on('addToWishlist', wishlist);
      ps.on('addedToWishlist', wishlist);
    });
    var selectPromotion = promotions(win, send, ready, impressions);
    return {
      click: function (target) {
        selectPromotion(target);
        var found = productFromClick(target, doc);
        if (found && list && signature && !payload) {
          if (pendingClicks.length === LIST_LIMIT) pendingClicks.shift();
          pendingClicks.push({ found, version: consentVersion() });
        } else select(found);
      },
      restore: function () {
        if (!list) return;
        // Invalidate prices without counting another impression or reviving an empty list.
        var pairs = signature;
        signature = null;
        if (pairs && !doc.querySelector('#js-product-list, #products')) {
          list.products = pairs.split(',');
          signature = undefined;
        }
        refresh(true);
      },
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
          linked = selection(new URL(current.href, doc.baseURI), {});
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
