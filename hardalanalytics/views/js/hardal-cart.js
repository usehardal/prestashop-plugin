window.HardalCart = function (win, config, send, ready, impressions) {
  var doc = win.document;
  var previous = config.cart;
  var carrier;
  var choices = {};
  var updates = Promise.resolve();
  var waiting = 0;
  var initial = impressions && (config.page === 'order' || config.page === 'cart');

  if (config.page === 'order' && doc.referrer) {
    var referrer = new URL(doc.referrer);
    if (referrer.origin === win.location.origin && referrer.pathname === win.location.pathname &&
        referrer.searchParams.get('controller') === new URL(win.location.href).searchParams.get('controller')) initial = false;
  }

  function line(body, key) {
    var index = body.empty ? -1 : body.keys.indexOf(key);
    return index < 0 ? { quantity: 0 } : body.payload.items[index];
  }

  // Theme responses are hints only. Compare the same customized line in two
  // server payloads and require agreement with the resulting quantity.
  function update(event) {
    var reason = event.reason || {};
    var resp = event.resp || {};
    var action = reason.linkAction;
    var id = resp.id_product || reason.idProduct || reason.id_product;
    var before = previous;
    if (!id && !resp.hardal && !event.hardal) return;
    previous = resp.hardal || event.hardal;
    if (!previous || (!previous.ok && !previous.empty)) {
      previous = null;
      return;
    }
    if (!id || !before || (!before.ok && !before.empty)) return;
    var attr = resp.id_product_attribute != null ? resp.id_product_attribute : reason.idProductAttribute || reason.id_product_attribute || 0;
    var custom = resp.id_customization != null ? resp.id_customization : reason.idCustomization || reason.id_customization || 0;
    var key = [id, attr, custom].join(':');
    mutation(key, { action, reason, resp }, before, previous);
  }

  function mutation(key, hint, before, after) {
    if (before.cartId && after.cartId && before.cartId !== after.cartId) return;
    if (before.ok && after.ok && before.payload.currency !== after.payload.currency) return;
    var action = hint.action;
    var reason = hint.reason;
    var resp = hint.resp;
    var old = line(before, key);
    var current = line(after, key);
    var delta = current.quantity - old.quantity;
    if (!delta || (action === 'add-to-cart' && delta < 0) ||
        (/^(delete|remove)-from-cart$/.test(action) && delta > 0)) return;
    var result = resp.quantity;
    var cart = resp.cart || reason.cart;
    if (result == null && cart && Array.isArray(cart.products)) {
      var match = cart.products.find(function (p) {
        return [p.id_product || p.id, p.id_product_attribute || 0, p.id_customization || 0].join(':') === key;
      });
      if (match) result = match.quantity;
    }
    if (result == null && action === 'delete-from-cart') result = 0;
    if (result == null && action === 'add-to-cart' && Number(reason.quantity) === delta) result = current.quantity;
    if (result == null || Number(result) !== current.quantity) return;
    if (action === 'add-to-cart' && reason.quantity && Number(reason.quantity) !== delta) return;

    var source = delta > 0 ? after : before;
    var item = Object.assign({}, delta > 0 ? current : old, { quantity: Math.abs(delta) });
    send(delta > 0 ? 'add_to_cart' : 'remove_from_cart', {
      currency: source.payload.currency, items: [item],
      value: Number((item.price * item.quantity).toFixed(source.precision)),
    });
  }

  function checkout(name, id, fields) {
    var key = name + ':' + previous.cartId;
    if (choices[key] === id) return;
    choices[key] = id;
    send(name, Object.assign({}, previous.payload, fields));
  }

  if (initial && previous && previous.ok) {
    if (config.page === 'cart') {
      var payload = Object.assign({}, previous.payload);
      delete payload.coupon;
      send('view_cart', payload);
    } else checkout('begin_checkout', 'started');
  }

  function choice(input, shipping) {
    if (!input) return;
    var label = input.labels && input.labels[0];
    if (!label && /^[\w:-]+$/.test(input.id)) label = doc.querySelector('label[for="' + input.id + '"]');
    if (shipping && label) label = label.querySelector('.carrier-name, [data-carrier-name], .delivery-option__carrier-name') || label;
    var text = String(label && (label.textContent || label.innerText) || '').replace(/\s+/g, ' ').trim();
    var moduleName = input.dataset && input.dataset.moduleName;
    var id = shipping ? input.value || input.id : (moduleName || '') + ':' + text;
    if (!id || !text || (!shipping && text === moduleName)) return;
    var entry = shipping
      ? { name: 'add_shipping_info', id: String(id).replace(/,+$/, ''), fields: { shipping_tier: text } }
      : { name: 'add_payment_info', id: String(id), fields: { payment_type: text } };
    if (previous && previous.ok) checkout(entry.name, entry.id, entry.fields);
  }
  function payment() { choice(doc.querySelector('input[name="payment-option"]:checked'), false); }

  doc.addEventListener('change', function (event) {
    var input = event.target;
    var name = input.name || '';
    if (name.indexOf('delivery_option') === 0) {
      carrier = input;
    }
    if (name === 'payment-option') choice(input, false);
  });
  doc.addEventListener('click', function (event) {
    if (event.target.closest && event.target.closest('#payment-confirmation button')) payment();
  }, true);
  doc.addEventListener('submit', function (event) {
    if (event.target.id === 'js-delivery' && !carrier) {
      choice(doc.querySelector('input[name^="delivery_option"]:checked'), true);
    }
    if (event.target.closest && event.target.closest('#payment-confirmation, #checkout-payment-step')) payment();
  }, true);
  // A page restored from the back/forward cache holds the cart as it was when the visitor
  // left; it may have changed since. Measure from the next server snapshot instead.
  win.addEventListener('pageshow', function (event) {
    if (event.persisted) previous = null;
  });

  ready(function (ps) {
    ps.on('updatedDeliveryForm', function (event) {
      if (event && event.resp && event.resp.hardal) previous = event.resp.hardal;
      if (!carrier) return;
      var selected = carrier;
      carrier = null;
      choice(selected, true);
    });
    function cartUpdate(event, resp) {
      resp = resp || {};
      if (resp.success === false || resp.hasError) return;
      var warning = resp.success === true && typeof resp.errors === 'string';
      if (!warning && resp.errors && resp.errors.length) return;
      update(Object.assign({}, event, { resp }));
    }
    ps.on('updateCart', function (event) {
      if (!event) return;
      var resp = event.resp;
      // Hummingbird's line deletion passes its unread fetch Response, not the JSON body.
      if (resp && typeof resp.clone === 'function' && typeof resp.json === 'function') {
        try {
          resp = resp.ok ? resp.clone().json().catch(function () { return { success: false }; }) : { success: false };
        } catch (error) {
          // Another script read the body first: the cart changed, but not measurably.
          resp = {};
        }
      } else if (!waiting) return cartUpdate(event, resp);
      // Keep later theme updates in order while a deletion body is read.
      waiting++;
      updates = updates.then(function () { return resp; }).then(function (body) {
        waiting--;
        cartUpdate(event, body);
      }).catch(function () { /* One bad update must not stop the queue. */ });
    });
  });
};
