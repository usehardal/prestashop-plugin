window.HardalCart = function (win, config, snapshot, send, ready, storage, impressions) {
  var doc = win.document;
  var previous;
  var hints = {};
  var revision = 0;
  var pending = [];
  var carrier;
  var choices = {};
  var initial = impressions && (config.page === 'order' || config.page === 'cart');

  if (config.page === 'order' && doc.referrer) {
    var referrer = new URL(doc.referrer);
    if (referrer.origin === win.location.origin && referrer.pathname === win.location.pathname &&
        referrer.searchParams.get('controller') === new URL(win.location.href).searchParams.get('controller')) initial = false;
  }

  function line(body, key) {
    var items = body.empty ? [] : body.payload.items.filter(function (_, i) { return body.keys[i] === key; });
    return { items, quantity: items.reduce(function (total, item) { return total + item.quantity; }, 0) };
  }

  // Theme responses are hints only. Compare the same customized line in two
  // private snapshots and require agreement with the resulting quantity.
  function remember(event) {
    var reason = event.reason || {};
    var resp = event.resp || {};
    var action = reason.linkAction;
    var id = resp.id_product || reason.idProduct || reason.id_product;
    if (!id) return;
    var attr = resp.id_product_attribute != null ? resp.id_product_attribute : reason.idProductAttribute || reason.id_product_attribute || 0;
    var custom = resp.id_customization != null ? resp.id_customization : reason.idCustomization || reason.id_customization || 0;
    var key = [id, attr, custom].join(':');
    hints[key] = { action, reason, resp };
  }

  function mutation(key, hint, before, after) {
    if (!before || (before.cartId && after.cartId && before.cartId !== after.cartId)) return;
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
    var unchanged = {};
    (delta > 0 ? old : current).items.forEach(function (item) {
      unchanged[item.price] = (unchanged[item.price] || 0) + item.quantity;
    });
    var items = [];
    var value = 0;
    var units = 0;
    (delta > 0 ? current : old).items.forEach(function (item) {
      var matched = Math.min(item.quantity, unchanged[item.price] || 0);
      if (matched) unchanged[item.price] -= matched;
      var quantity = item.quantity - matched;
      if (quantity) items.push(Object.assign({}, item, { quantity }));
      units += quantity;
      value += item.price * quantity;
    });
    if (units !== Math.abs(delta)) return;
    send(delta > 0 ? 'add_to_cart' : 'remove_from_cart', {
      currency: source.payload.currency, items, value: Number(value.toFixed(source.precision)),
    });
  }

  function checkout(name, id, fields) {
    var key = name + ':' + previous.cartId;
    if (choices[key] === id || (!choices[key] && storage(key) === id)) return;
    choices[key] = id;
    storage(key, id);
    send(name, Object.assign({}, previous.payload, fields));
  }

  function refresh(event) {
    var stamp = ++revision;
    var before = previous;
    if (event) remember(event);
    return snapshot({ scope: 'cart' }).then(function (body) {
      if (stamp !== revision) return;
      var changes = hints;
      hints = {};
      var selections = pending;
      pending = [];
      if (!body.ok && !body.empty) { previous = null; return; }
      previous = body;
      Object.keys(changes).forEach(function (key) { mutation(key, changes[key], before, body); });
      if (initial && body.ok) {
        initial = false;
        if (config.page === 'cart') {
          var payload = Object.assign({}, body.payload);
          delete payload.coupon;
          send('view_cart', payload);
        } else checkout('begin_checkout', 'started');
      }
      if (!body.ok) return;
      selections.forEach(function (entry) { checkout(entry.name, entry.id, entry.fields); });
    });
  }

  function choice(input, shipping, submit) {
    if (!input) return;
    var label = input.labels && input.labels[0];
    if (!label && /^[\w:-]+$/.test(input.id)) label = doc.querySelector('label[for="' + input.id + '"]');
    if (shipping && label) label = label.querySelector('.carrier-name, [data-carrier-name], .delivery-option__carrier-name') || label;
    var text = String(label && (label.textContent || label.innerText) || '').replace(/\s+/g, ' ').trim();
    var moduleName = input.dataset && input.dataset.moduleName;
    var id = shipping ? input.value || input.id : input.id || moduleName || input.value;
    if (!id || !text) return;
    var entry = shipping
      ? { name: 'add_shipping_info', id: String(id).replace(/,+$/, ''), fields: { shipping_tier: text } }
      : { name: 'add_payment_info', id: String(id), fields: { payment_type: text } };
    if (submit && previous && previous.ok) return checkout(entry.name, entry.id, entry.fields);
    pending.push(entry);
    refresh();
  }
  function payment() { choice(doc.querySelector('input[name="payment-option"]:checked'), false, true); }

  doc.addEventListener('change', function (event) {
    var input = event.target;
    var name = input.name || '';
    if (name.indexOf('delivery_option') === 0) carrier = input;
    if (name === 'payment-option') choice(input, false);
  });
  doc.addEventListener('click', function (event) {
    if (event.target.closest && event.target.closest('#payment-confirmation button')) payment();
  }, true);
  doc.addEventListener('submit', function (event) {
    if (event.target.id === 'js-delivery' && !carrier &&
        !pending.some(function (entry) { return entry.name === 'add_shipping_info'; })) {
      choice(doc.querySelector('input[name^="delivery_option"]:checked'), true, true);
    }
    if (event.target.closest && event.target.closest('#payment-confirmation, #checkout-payment-step')) payment();
  }, true);
  ready(function (ps) {
    ps.on('updatedDeliveryForm', function () {
      if (!carrier) return;
      var selected = carrier;
      carrier = null;
      choice(selected, true);
    });
    ps.on('updateCart', function (event) {
      var resp = event && event.resp;
      if (!event || (resp && (resp.success === false || resp.hasError || (resp.errors && resp.errors.length)))) return;
      refresh(event);
    });
  });
  refresh();
  return function () {
    pending = [];
    carrier = null;
    hints = {};
    previous = null;
    initial = false;
    refresh();
  };
};
