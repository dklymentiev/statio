// What a storefront does around the Statio pixel, reduced to the calls it relies on. Customer sites
// run code like this that we do not control, so every name and format used here is a public
// contract of pixel.js: the ?s= address, window.statio('event', ...), and the two storage keys.
(function () {
  var queue = [], ready = false;
  function track(name, props) {
    if (ready) window.statio('event', name, props || {}); else queue.push([name, props || {}]);
  }
  var s = document.createElement('script');
  s.async = true;
  s.src = 'https://statio.test/pixel.js?s=chain-guid';
  s.onload = function () { ready = true; queue.forEach(function (q) { track(q[0], q[1]); }); queue = []; };
  document.head.appendChild(s);

  // The shop reports to GA4; its funnel events are mirrored to Statio.
  var names = { add_to_cart: 'add_to_cart', begin_checkout: 'checkout_start', purchase: 'purchase' };
  setTimeout(function () {
    var original = window.gtag;
    window.gtag = function () {
      original.apply(this, arguments);
      var name = arguments[0] === 'event' && names[arguments[1]], p = arguments[2] || {};
      if (!name) return;
      var props = { value: p.value || 0, currency: p.currency || 'USD' };
      if (name === 'checkout_start') props.statio_sid = JSON.parse(localStorage.getItem('statio-s')).token;
      track(name, props);
    };
  }, 0);

  // The checkout is on another domain: the visitor id travels in the cart link.
  var open = window.open;
  window.open = function (url, name, features) {
    var id = localStorage.getItem('statio-v');
    if (id && url.indexOf('/cart/') !== -1) url += '?attributes[_statio_sid]=' + encodeURIComponent(id);
    return open.call(this, url, name, features);
  };
})();
