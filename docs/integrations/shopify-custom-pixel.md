# Shopify Custom Pixel Integration

This guide shows how to track `purchase` and `checkout_start` events in
Statio from a Shopify storefront using the platform's Custom Pixel feature
(Shopify Admin -> Settings -> Customer events).

## Why a dedicated endpoint

The standard `pixel.js` SDK can't run inside Shopify's Custom Pixel sandbox:

- The sandbox is an isolated iframe with no shared `localStorage` with the
  storefront, so the SDK cannot reuse the visitor's pixel session.
- Shopify checkout often runs on a different subdomain than the storefront
  (e.g. `delivery.example.com` vs `www.example.com`), which Statio treats
  as a separate site.
- In-app browsers (iPhone GSA, Facebook in-app) frequently tear down the
  sandbox iframe before async network calls flush, so any transport that
  isn't synchronously dispatched is lost.

The `/api/checkout` endpoint accepts purchase events directly with the
public `site_guid` -- no SDK, no session bridging required, with five
independent rate-limit layers protecting against abuse.

## Endpoint

```
POST https://your-statio-host/api/checkout
Content-Type: text/plain;charset=UTF-8   (CORS-safe; body is JSON)
```

### Request body

```json
{
  "site_guid":     "st_xxxxxxxxxxxxxxxx",   // your public site guid
  "event_type":    "purchase",              // or "checkout_start"
  "order_id":      "1234567890123",         // required for purchase
  "value":         79.97,                   // numeric, optional for checkout_start
  "currency":      "USD",                   // ISO-4217, optional
  "items":         1,                       // integer, optional
  "visitor_token": "abc123..."              // optional; see "Cross-subdomain visitor linking"
}
```

### Response

```json
{
  "ok":           true,
  "event_id":     12345,
  "idempotent":   false,
  "events_today": 42
}
```

`idempotent: true` means an event with the same `(site_guid, order_id, event_type)`
was already accepted -- the client can stop retrying.

### Rate limits / safety

- Per-IP: 120 requests/minute (configurable via `RATE_BLOCK` env)
- Per-site: 10000 events/day, $10000 revenue/hour (configurable per site)
- Single order: max `hourly_cap / 5` (default $2000) per request
- Idempotency: one event per `(site_id, order_id, event_type)` -- safe to retry

## Custom Pixel JS

Paste this into Shopify Admin -> Settings -> Customer events -> Add custom
pixel. Set Permission to **Marketing + Analytics**.

```js
// Statio Custom Pixel: purchase + checkout_start tracker.
// Posts JSON to /api/checkout via sendBeacon (POST), with an Image-beacon
// tail-fallback for in-app browsers where the sandbox iframe is destroyed
// before sendBeacon flushes (iPhone GSA, Facebook in-app, etc.).

var STATIO_HOST = "https://your-statio-host";
var SITE_GUID   = "st_xxxxxxxxxxxxxxxx";

function readVisitorToken(checkout) {
  // Optional: storefront wrote statio_sid to cart attribute (see below).
  try {
    var attrs = (checkout && checkout.attributes) || [];
    for (var i = 0; i < attrs.length; i++) {
      if (attrs[i].key === "_statio_sid" || attrs[i].key === "statio_sid") {
        return String(attrs[i].value).slice(0, 64);
      }
    }
  } catch (_) {}
  return null;
}

function sendStatio(payload) {
  var url  = STATIO_HOST + "/api/checkout";
  var body = JSON.stringify(payload);

  // Primary: sendBeacon with text/plain blob (CORS-safe, no preflight).
  if (typeof navigator !== "undefined" && navigator.sendBeacon) {
    try {
      var blob = new Blob([body], { type: "text/plain;charset=UTF-8" });
      if (navigator.sendBeacon(url, blob)) return;
    } catch (_) { /* fall through */ }
  }

  // Fallback: keepalive fetch (synchronously starts the request before the
  // sandbox iframe is torn down on confirmation-page redirect).
  try {
    fetch(url, {
      method: "POST",
      headers: { "Content-Type": "text/plain;charset=UTF-8" },
      body: body,
      keepalive: true,
      credentials: "omit",
      mode: "cors",
    });
  } catch (_) {}
}

analytics.subscribe("checkout_completed", function (event) {
  var c = event && event.data && event.data.checkout;
  if (!c) return;
  sendStatio({
    site_guid:     SITE_GUID,
    event_type:    "purchase",
    order_id:      (c.order && c.order.id) ? String(c.order.id) : "",
    value:         (c.totalPrice && typeof c.totalPrice.amount === "number") ? c.totalPrice.amount : 0,
    currency:      (c.totalPrice && c.totalPrice.currencyCode) ? c.totalPrice.currencyCode : "USD",
    items:         (c.lineItems && c.lineItems.length) ? c.lineItems.length : 0,
    visitor_token: readVisitorToken(c),
  });
});

analytics.subscribe("checkout_started", function (event) {
  var c = event && event.data && event.data.checkout;
  if (!c) return;
  sendStatio({
    site_guid:     SITE_GUID,
    event_type:    "checkout_start",
    value:         (c.totalPrice && typeof c.totalPrice.amount === "number") ? c.totalPrice.amount : 0,
    currency:      (c.totalPrice && c.totalPrice.currencyCode) ? c.totalPrice.currencyCode : "USD",
    visitor_token: readVisitorToken(c),
  });
});
```

Replace `your-statio-host` and `SITE_GUID` with your values.

## Cross-subdomain visitor linking (optional)

If your storefront runs on `www.example.com` and checkout on `delivery.example.com`,
the Custom Pixel sandbox can't see who the visitor is. To link
a checkout event back to the original visitor, write the visitor token of the
pixel to a Shopify cart attribute when the user adds something to
cart, then read it inside the Custom Pixel:

**Storefront `tracking.js` (or `theme.liquid` snippet):**

```js
function statioBridgeToCart() {
  var visitor = localStorage.getItem("statio-v");   // a plain UUID
  if (!visitor) return;
  fetch("/cart/update.js", {
    method: "POST",
    headers: { "Content-Type": "application/json" },
    body: JSON.stringify({ attributes: { _statio_sid: visitor } }),
    credentials: "same-origin",
  }).catch(function () { /* non-fatal */ });
}

document.addEventListener("submit", function (e) {
  if (e.target && e.target.action && e.target.action.indexOf("/cart/add") !== -1) {
    statioBridgeToCart();
  }
}, true);
```

The Custom Pixel's `readVisitorToken()` function above reads it back via
`event.data.checkout.attributes` and includes it in the POST. The server
then links the checkout event to the existing visitor.

## Verification

```bash
curl -X POST https://your-statio-host/api/checkout \
  -H "Content-Type: text/plain" \
  -d '{
    "site_guid":  "st_xxxxxxxxxxxxxxxx",
    "event_type": "purchase",
    "order_id":   "TEST-001",
    "value":      9.99,
    "currency":   "USD",
    "items":      1
  }'
# => {"ok":true,"event_id":...,"idempotent":false,"events_today":1}

# Repeat the same request -- expect idempotent:true:
curl -X POST ... # same body
# => {"ok":true,"event_id":null,"idempotent":true,...}
```

Then check the dashboard: a `purchase` event should appear under your
site's events feed within seconds.
