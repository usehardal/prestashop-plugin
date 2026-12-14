(function (factory) {
  if (typeof module === 'object' && module.exports) module.exports = factory();
  else window.HardalCart = factory();
}(function () {
  function roundMoney(amount, precision) {
    var number = Number(amount);
    if (!isFinite(number)) {
      return 0;
    }
    var sign = number < 0 ? -1 : 1;
    var scale = Math.pow(10, precision == null ? 2 : precision);
    return sign * Math.round((Math.abs(number) * scale) + 1e-8) / scale;
  }

  function numeric(value) {
    if (typeof value === 'number' && isFinite(value)) {
      return value;
    }
    if (typeof value === 'string' && value.trim() !== '' && isFinite(Number(value))) {
      return Number(value);
    }
    return null;
  }

  function taxExcludedUnit(product) {
    if (!product || typeof product !== 'object') {
      return null;
    }
    var keys = ['price_tax_excl', 'price_with_reduction_without_tax', 'unit_price_tax_excl'];
    var i;
    for (i = 0; i < keys.length; i += 1) {
      var value = numeric(product[keys[i]]);
      if (value !== null) {
        return value;
      }
    }
    if (product.price_wt != null && numeric(product.price) !== null) {
      return numeric(product.price);
    }
    return null;
  }

  function itemIdFromProduct(product, fallbackId) {
    var reference = String(product.reference || product.product_reference || '').trim();
    if (reference) {
      return reference;
    }
    var attribute = Number(product.id_product_attribute || product.product_attribute_id || 0);
    if (attribute > 0) {
      return 'combination:' + attribute;
    }
    if (product.id_product != null && String(product.id_product) !== '') {
      return String(product.id_product);
    }
    if (product.product_id != null && String(product.product_id) !== '') {
      return String(product.product_id);
    }
    return String(fallbackId == null ? '' : fallbackId);
  }

  function buildCommercePayload(currency, items, extra, precision) {
    if (!currency || !/^[A-Za-z]{3}$/.test(String(currency))) {
      return null;
    }
    var normalized = [];
    var value = 0;
    var i;
    for (i = 0; i < items.length; i += 1) {
      var item = items[i];
      if (!item || item.item_id == null || String(item.item_id) === '' || !item.item_name) {
        continue;
      }
      var quantity = Math.round(Number(item.quantity));
      if (!isFinite(quantity) || quantity < 1) {
        continue;
      }
      var price = roundMoney(item.price, precision);
      value += roundMoney(price * quantity, precision);
      var built = {
        item_id: String(item.item_id),
        item_name: String(item.item_name),
        item_brand: item.item_brand ? String(item.item_brand) : '',
        item_category: item.item_category ? String(item.item_category) : '',
      };
      var optionalKeys = ['item_category2', 'item_category3', 'item_variant', 'item_sku', 'item_url'];
      var optionalIndex;
      for (optionalIndex = 0; optionalIndex < optionalKeys.length; optionalIndex += 1) {
        var optionalKey = optionalKeys[optionalIndex];
        if (item[optionalKey]) {
          built[optionalKey] = String(item[optionalKey]);
        }
      }
      built.price = price;
      if (numeric(item.discount) !== null && numeric(item.discount) > 0) {
        built.discount = roundMoney(item.discount, precision);
      }
      built.quantity = quantity;
      if (item.index != null && isFinite(Number(item.index))) {
        built.index = Math.round(Number(item.index));
      }
      normalized.push(built);
    }
    if (!normalized.length) {
      return null;
    }
    value = roundMoney(value, precision);
    var code = String(currency).toUpperCase();
    if (extra && extra.transaction_id) {
      return {
        transaction_id: String(extra.transaction_id),
        value: value,
        currency: code,
        items: normalized,
      };
    }
    return {
      currency: code,
      value: value,
      items: normalized,
    };
  }

  function cartProducts(cart) {
    if (!cart) {
      return null;
    }
    if (Array.isArray(cart)) {
      return cart;
    }
    if (Array.isArray(cart.products)) {
      return cart.products;
    }
    return null;
  }

  function findCartProduct(cart, idProduct, idAttribute, customization) {
    var products = cartProducts(cart);
    if (!products) {
      return null;
    }
    var targetAttr = Number(idAttribute || 0);
    var i;
    for (i = 0; i < products.length; i += 1) {
      var product = products[i];
      var productId = product.id_product != null ? product.id_product : product.product_id;
      if (String(productId) !== String(idProduct)) {
        continue;
      }
      var attr = product.id_product_attribute != null
        ? Number(product.id_product_attribute)
        : (product.product_attribute_id != null ? Number(product.product_attribute_id) : 0);
      if (attr === targetAttr && Number(product.id_customization || 0) === Number(customization || 0)) {
        return product;
      }
    }
    return null;
  }

  function lineAction(event) {
    if (!event || !event.reason) {
      return null;
    }
    if (event.reason.linkAction === 'add-to-cart') {
      return 'add_to_cart';
    }
    if (event.reason.linkAction === 'delete-from-cart' || event.reason.linkAction === 'remove-from-cart') {
      return 'remove_from_cart';
    }
    return null;
  }

  function copyProducts(products) {
    return products && products.map(function (line) { return Object.assign({}, line); });
  }

  function updatedProducts(event) {
    return cartProducts(event && event.resp && event.resp.cart)
      || cartProducts(event && event.reason && event.reason.cart);
  }

  function cartFailed(resp) {
    return resp && (resp.success === false || resp.ok === false || resp.hasError || (Array.isArray(resp.errors) && resp.errors.length));
  }

  function parseLine(event, currency, expected, previous, precision) {
    if (lineAction(event) !== expected || cartFailed(event.resp)) {
      return null;
    }
    var reason = event.reason;
    var idProduct = reason.idProduct || reason.id_product || (event.resp && event.resp.id_product);
    if (!(Number(idProduct) > 0)) return null;
    var idProductAttribute = reason.idProductAttribute || reason.id_product_attribute || (event.resp && event.resp.id_product_attribute) || 0;
    var products = updatedProducts(event);
    var customization = reason.idCustomization || reason.id_customization || (event.resp && event.resp.id_customization) || 0;
    var before = findCartProduct(previous, idProduct, idProductAttribute, customization);
    var product = findCartProduct(products, idProduct, idProductAttribute, customization);
    var adding = expected === 'add_to_cart';
    var oldQty = before ? Number(before.quantity) : 0;
    // CartController returns the resulting line total. A deleted line can be absent entirely.
    var newQty = NaN;
    if (event.resp && event.resp.quantity != null) {
      newQty = Number(event.resp.quantity);
    } else if (product) {
      newQty = Number(product.quantity);
    } else if (products || !adding) {
      newQty = 0;
    }
    var delta = adding ? newQty - oldQty : oldQty - newQty;
    if (previous && isFinite(delta) && delta <= 0) return null;
    var quantity = previous && delta > 0 ? delta : Number(reason.quantity);
    if (!(quantity > 0 && isFinite(quantity))) {
      quantity = adding && !previous && newQty > 0 && isFinite(newQty) ? newQty : 1;
    }
    quantity = Math.round(quantity);
    product = product || before;
    var fallback = null;
    if (product) {
      var unit = taxExcludedUnit(product);
      var name = product.name || product.product_name || '';
      if (unit !== null && name && currency && (product.show_price == null || Number(product.show_price))) {
        var draft = {
          item_id: itemIdFromProduct(product, idProduct),
          item_name: name,
          price: unit,
          quantity: quantity,
          item_category: product.category_name || product.category || '',
          item_brand: product.manufacturer_name || product.brand || '',
        };
        var reference = String(product.reference || product.product_reference || '').trim();
        if (reference) {
          draft.item_sku = reference;
        }
        if (product.attributes_small) {
          draft.item_variant = String(product.attributes_small);
        }
        if (product.url) {
          draft.item_url = String(product.url).split(/[?#]/)[0];
        }
        fallback = buildCommercePayload(currency, [draft], null, precision);
      }
    }
    return {
      idProduct: idProduct, idCustomization: customization,
      idProductAttribute: idProductAttribute,
      quantity: quantity,
      priceQuantity: (adding ? newQty : oldQty) || quantity,
      fallback: fallback,
    };
  }

  function parseAddedItem(event, currency) {
    return parseLine(event, currency, 'add_to_cart');
  }

  function parseRemovedItem(event, currency) {
    return parseLine(event, currency, 'remove_from_cart');
  }

  function isTrackablePayload(payload) {
    return !!(payload
      && typeof payload.currency === 'string'
      && typeof payload.value === 'number'
      && Array.isArray(payload.items)
      && payload.items.length);
  }

  function requestSnapshot(url, parsed, http) {
    var sep = url.indexOf('?') === -1 ? '?' : '&';
    var full = url + sep
      + 'id_product=' + encodeURIComponent(parsed.idProduct)
      + '&id_product_attribute=' + encodeURIComponent(parsed.idProductAttribute || 0)
      + '&quantity=' + encodeURIComponent(parsed.quantity)
      + '&ajax=1';
    if (parsed.idCustomization) full += '&id_customization=' + encodeURIComponent(parsed.idCustomization);
    if (parsed.priceQuantity) full += '&price_quantity=' + encodeURIComponent(parsed.priceQuantity);
    if (parsed.attributes) full += '&attributes=' + encodeURIComponent(parsed.attributes);
    return Promise.resolve(http(full)).then(function (body) {
      if (body && body.ok && isTrackablePayload(body.payload)) {
        if (parsed.resolved) parsed.resolved(body.attribute);
        return body.payload;
      }
      if (isTrackablePayload(body)) {
        return body;
      }
      var error = new Error('snapshot');
      error.denied = body && body.denied;
      throw error;
    });
  }

  function onUpdateCart(event, config, queue, http, previous) {
    var name = lineAction(event);
    var parsed = name && parseLine(event, config && config.currency, name, previous, config && config.precision);
    if (!name || !parsed) {
      return Promise.resolve(false);
    }
    if (queue.line) return queue.line(name, parsed);
    if (config && config.snapshotUrl && typeof http === 'function') {
      return requestSnapshot(config.snapshotUrl, parsed, http).then(function (payload) {
        queue.enqueue(name, payload);
        return true;
      }).catch(function (error) {
        if (!error.denied && parsed.fallback) {
          queue.enqueue(name, parsed.fallback);
          return true;
        }
        return false;
      });
    }
    if (parsed.fallback) {
      queue.enqueue(name, parsed.fallback);
      return Promise.resolve(true);
    }
    return Promise.resolve(false);
  }

  function bindCart(win, config, queue, http, bindWhenReady, schedule) {
    var cartBound = false;
    function attach() {
      if (cartBound) {
        return true;
      }
      var ps = win.prestashop;
      if (!ps || typeof ps.on !== 'function') {
        return false;
      }
      // Only private quantities can establish the baseline on a cached page.
      if (ps.currency && ps.currency.iso_code) {
        config.currency = ps.currency.iso_code;
        config.precision = ps.currency.precision;
      }
      var previous;
      var restoring;
      function refresh() {
        if (!config.snapshotUrl) return;
        var pending = restoring = [];
        http(config.snapshotUrl, { scope: 'quantities' }).then(function (body) {
          return body.ok && Array.isArray(body.products) ? body.products : null;
        }).catch(function () { return null; }).then(function (products) {
          if (restoring !== pending) return;
          restoring = null;
          var before = previous;
          previous = products;
          var seen = new Set();
          pending.forEach(function (event) { update(event, before, seen); });
        });
      }
      refresh();
      if (win.addEventListener) win.addEventListener('pageshow', function (event) {
        if (event.persisted) refresh();
      });
      ps.on('updateCart', function (event) {
        if (queue.changed) queue.changed();
        if (restoring) restoring.push(event);
        else update(event);
      });
      function update(event, before, seen) {
        if (!event || cartFailed(event.resp)) return;
        var reason = event.reason || {};
        var resp = event.resp || {};
        var action = reason.linkAction;
        var id = resp.id_product || reason.idProduct || reason.id_product;
        var attr = resp.id_product_attribute != null ? resp.id_product_attribute
          : reason.idProductAttribute || reason.id_product_attribute || 0;
        var custom = resp.id_customization != null ? resp.id_customization
          : reason.idCustomization || reason.id_customization || 0;
        if (!id) return;
        var line = findCartProduct(previous, id, attr, custom);
        // The refresh may already include the first mutation for this line.
        var baseline = previous;
        var key = [id, attr, custom].join(':');
        var result = resp.quantity == null && action === 'delete-from-cart' ? 0 : Number(resp.quantity);
        if (seen && !seen.has(key) && result === Number(line ? line.quantity : 0)) {
          var prior = findCartProduct(before, id, attr, custom);
          baseline = before;
          if (!before || result === Number(prior ? prior.quantity : 0)
              || (action !== 'delete-from-cart' && (reason.quantity || reason.downUrl || reason.upUrl))) {
            baseline = null;
            if (!action || action === 'update-quantity') action = reason.downUrl ? 'remove-from-cart' : 'add-to-cart';
            reason = Object.assign({ quantity: 1 }, reason);
          }
        }
        if (seen) seen.add(key);
        if ((!action || action === 'update-quantity') && baseline && resp.quantity != null) {
          line = findCartProduct(baseline, id, attr, custom);
          action = Number(resp.quantity) > Number(line ? line.quantity : 0) ? 'add-to-cart' : 'remove-from-cart';
        }
        event = { resp: resp, reason: Object.assign({}, reason, {
          idProduct: id, idProductAttribute: attr, idCustomization: custom, linkAction: action,
        }) };
        onUpdateCart(event, config, queue, http, baseline);
        line = findCartProduct(previous, id, attr, custom);
        var products = updatedProducts(event);
        if (products) {
          previous = copyProducts(products);
        } else if (event.reason && event.reason.idProduct != null) {
          // Hummingbird can emit a raw fetch Response for a deletion.
          if (line && (action === 'delete-from-cart' || (action === 'remove-from-cart' && !(event.resp && event.resp.quantity)))) {
            previous.splice(previous.indexOf(line), 1);
          } else if (event.resp && event.resp.quantity != null) {
            if (!line) {
              previous = previous || [];
              line = { id_product: id, id_product_attribute: attr, id_customization: custom };
              previous.push(line);
            }
            line.quantity = event.resp.quantity;
          }
        }
      }
      cartBound = true;
      return true;
    }
    bindWhenReady(win, schedule, attach);
  }

  return {
    roundMoney, numeric, taxExcludedUnit, buildCommercePayload, parseAddedItem, parseRemovedItem,
    lineAction, onUpdateCart, bindCart, requestSnapshot, isTrackablePayload,
  };
}));
