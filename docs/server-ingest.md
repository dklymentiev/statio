# Server-side Ingest API

Platform-agnostic HMAC-authenticated endpoint for events that originate
outside the browser: webhooks from Shopify / Stripe / Paddle / WooCommerce,
or anything else on your own backend. Statio deliberately does **not**
ship per-platform integrations; you translate your platform's payload to
the single Statio contract on your side and POST.

## Why this exists

Browser pixel (`pixel.js`) handles client-side events (pageviews, clicks,
form submits). Server-side events, especially **purchase confirmations**
from payment providers, arrive via webhook, after the browser has closed
the tab. This endpoint accepts them without depending on any browser cookie.

## Endpoint

```
POST https://your-statio-host/api/ingest/server
Content-Type: application/json
X-Statio-Signature: sha256=<hex>
User-Agent: your-app/1.0
```

**Send a real User-Agent.** If Statio sits behind Cloudflare, that may reject the default
agents of common HTTP clients (Python's `urllib`, some SDK defaults) with `403` and Cloudflare
error `1010` before the request ever reaches Statio. The signature is fine in that case -- the
request simply never arrives, and the 403 body says nothing about signing. Set any honest
identifier and it goes through.

## Authentication

Each site has an `api_secret` (256 bits, shown once when you generate or
rotate it). You sign the **raw request body** with HMAC-SHA256 using this
secret, and put the hex-encoded digest in `X-Statio-Signature` prefixed
with `sha256=`.

```
signature = "sha256=" + hex(HMAC_SHA256(raw_body, api_secret))
```

Signing the raw body (not the parsed JSON) means reformatting the body
breaks the signature, which is what you want.

### Getting an api_secret

Statio admin → site list → click your site → **API secret** → Generate.
The plaintext is shown exactly once. Store it as an environment variable
in your webhook handler (never commit it to git).

### Rotating

Same place → Make a new one. The new secret becomes primary immediately; the
previous one keeps working for **24 hours** so you can roll out the new
credential without downtime. Every request signed with the previous
secret is tagged `secret_used=previous` in the audit log, so forensics
can see the cutover point.

If your secret leaks (committed to git, posted in a ticket, anything),
rotate **now**, then update your webhook handler as fast as you can.
You have 24h of overlap.

## Payload contract

```json
{
  "site_guid":  "st_xxxxxxxxxxxx",
  "event_type": "purchase",
  "timestamp":  "2026-04-22T12:34:56Z",
  "bridge_id":  "<browser session token>",
  "metadata":   { "revenue": 49.99, "order_id": "A123", "currency": "USD" }
}
```

| Field | Required | Notes |
|---|---|---|
| `site_guid` | yes | The same guid you put in `<script src="pixel.js?s=...">` |
| `event_type` | yes | Lowercase alphanumeric + underscore, max 64 chars. `/^[a-z][a-z0-9_]{0,63}$/` |
| `timestamp` | no | ISO-8601 UTC. Must be within ±10 min of server clock. Defaults to `NOW` |
| `bridge_id` | no | A string identifying the browser session this event belongs to, typically the Statio `session_token` you propagated via your checkout flow. See *Bridging* below |
| `metadata` | no | Free-form object, ≤8KB, ≤50 keys, ≤5 levels deep, strings ≤1024 chars. `email`, `name`, `phone`, `address` are **rejected**: don't send PII |

### Responses

| Status | Meaning |
|---|---|
| 202 | Accepted. Body: `{ok:true, event_id, bridge_matched, anomaly, events_today}` |
| 400 | Malformed payload (bad JSON, out-of-window timestamp, PII field, metadata too large) |
| 401 | Signature invalid OR unknown `site_guid`. Uniform response: don't try to distinguish |
| 409 | Replay. Same body already accepted within the replay window (20 min) |
| 413 | Body larger than 8 KB |
| 429 | Rate limit. Daily event cap or hourly revenue cap exceeded for this site |

## Bridging browser sessions to server events

For purchase attribution ("this conversion came from that ad click")
the server event needs to be linked to the original browser session.
Statio doesn't do this automatically because the payment happens on a
different domain (Shopify checkout, Stripe hosted, etc.) where the
`localStorage` of your site isn't accessible.

**Your job:** pass the browser's `session_token` (from `localStorage.statio-s`)
through to your payment provider's cart/order, then include it back as
`bridge_id` in the ingest call.

Concretely:

1. On the site where Statio pixel runs, when the user clicks "Checkout":
   ```js
   var sid = JSON.parse(localStorage.getItem('statio-s') || '{}').token;
   // Store sid somewhere the webhook will see, typically cart attributes
   // or a checkout metadata field. See platform recipes below.
   ```
2. In the webhook handler (server-side), extract `sid` and include as
   `bridge_id`.
3. Statio looks up the session; if it exists **for this site**, the
   event links to it. If the token is from a different site, or doesn't
   exist, `bridge_matched=false` and the event is stored as standalone.

Session tokens from a different site are never cross-attributed: the
lookup is always site-scoped.

## Recipes

### Recipe 1: Shopify `orders/paid` webhook

Shopify Admin → Settings → Notifications → Webhooks → Create webhook.

- Event: `Order creation` (or `Order paid`)
- Format: JSON
- URL: your backend, e.g. `https://yourbackend/webhooks/shopify-order`

Your handler (PHP example):

```php
<?php
// /webhooks/shopify-order
$rawBody = file_get_contents('php://input');

// 1. Verify Shopify's HMAC (so random POSTs don't spoof orders).
$shopifyHmac = $_SERVER['HTTP_X_SHOPIFY_HMAC_SHA256'] ?? '';
$expected = base64_encode(hash_hmac('sha256', $rawBody, $_ENV['SHOPIFY_SECRET'], true));
if (!hash_equals($expected, $shopifyHmac)) { http_response_code(401); exit; }

// 2. Parse Shopify's payload.
$order = json_decode($rawBody, true);

// 3. Extract bridge from cart attributes (you passed statio_sid through
//    checkout on the storefront side, see JS snippet in "Bridging").
$bridgeId = null;
foreach (($order['note_attributes'] ?? []) as $a) {
    if ($a['name'] === 'statio_sid') { $bridgeId = $a['value']; break; }
}

// 4. Build Statio payload.
$statioBody = json_encode([
    'site_guid'   => $_ENV['STATIO_SITE_GUID'],
    'event_type'  => 'purchase',
    'timestamp'   => gmdate('Y-m-d\TH:i:s\Z'),
    'bridge_id'   => $bridgeId,
    'metadata'    => [
        'revenue'     => (float) $order['total_price'],
        'currency'    => $order['currency'],
        'order_id'    => (string) $order['id'],
        'items_count' => count($order['line_items']),
    ],
], JSON_UNESCAPED_SLASHES);

// 5. Sign and POST.
$statioSig = 'sha256=' . hash_hmac('sha256', $statioBody, $_ENV['STATIO_SECRET']);

$ch = curl_init('https://your-statio-host/api/ingest/server');
curl_setopt_array($ch, [
    CURLOPT_POST => true,
    CURLOPT_HTTPHEADER => [
        'Content-Type: application/json',
        'X-Statio-Signature: ' . $statioSig,
    ],
    CURLOPT_POSTFIELDS => $statioBody,
    CURLOPT_RETURNTRANSFER => true,
]);
curl_exec($ch);
curl_close($ch);
```

### Recipe 2: Stripe `checkout.session.completed` webhook

```js
// /webhooks/stripe.js  (Node)
import express from 'express';
import crypto from 'crypto';

const app = express();

app.post('/webhooks/stripe',
    express.raw({type: 'application/json'}),
    async (req, res) => {
        // 1. Verify Stripe signature.
        const stripeSig = req.headers['stripe-signature'];
        // ... use stripe.webhooks.constructEvent, omitted

        const event = JSON.parse(req.body.toString());
        if (event.type !== 'checkout.session.completed') {
            return res.json({received: true});
        }

        const session = event.data.object;

        // 2. Build Statio payload. Stripe keeps your passed-through
        //    session id in `client_reference_id`.
        const body = JSON.stringify({
            site_guid:  process.env.STATIO_SITE_GUID,
            event_type: 'purchase',
            timestamp:  new Date().toISOString(),
            bridge_id:  session.client_reference_id,
            metadata: {
                revenue:     session.amount_total / 100,
                currency:    session.currency.toUpperCase(),
                order_id:    session.id,
                items_count: session.line_items?.data?.length,
            },
        });

        // 3. Sign.
        const sig = 'sha256=' + crypto
            .createHmac('sha256', process.env.STATIO_SECRET)
            .update(body)
            .digest('hex');

        // 4. POST.
        await fetch('https://your-statio-host/api/ingest/server', {
            method:  'POST',
            headers: {
                'Content-Type': 'application/json',
                'X-Statio-Signature': sig,
            },
            body,
        });
        res.json({received: true});
    }
);
```

### Recipe 3: Generic cURL (any platform, any shell)

Handy for Make.com / Zapier / n8n pipelines or testing:

```bash
SECRET="your-site-api-secret"
GUID="st_yourSiteGuidHere"
BODY='{"site_guid":"'$GUID'","event_type":"purchase","timestamp":"'$(date -u +%Y-%m-%dT%H:%M:%SZ)'","metadata":{"revenue":49.99,"order_id":"A-001"}}'
SIG="sha256=$(printf '%s' "$BODY" | openssl dgst -sha256 -hmac "$SECRET" -hex | awk '{print $NF}')"

curl -sS -X POST https://your-statio-host/api/ingest/server \
    -H "Content-Type: application/json" \
    -H "X-Statio-Signature: $SIG" \
    -d "$BODY"
```

## Blast-radius limits (leaked secret scenarios)

Even with a stolen secret, damage is bounded:

- **Daily event cap** per site (default 10,000; configurable). Extra requests return 429.
- **Hourly revenue cap** per site (default $10,000). Cumulative absolute revenue across accepted events.
- **Per-request anomaly flag**: individual `revenue` values that look way off the site's baseline are accepted, with `anomaly: true` in the answer and in the audit log.
- **Audit log** records every accept and reject with `body_sha256`, `ip_bucket`, `secret_used`, `timestamp_skew_ms`: when the secret DID get abused, forensics is cheap.

If abuse is active, rotate. The old secret dies 24h later.

## Limits summary

| Limit | Value |
|---|---|
| Request body | ≤ 8 KB |
| Metadata depth | ≤ 5 levels |
| Metadata top-level + recursive key count | ≤ 50 |
| Metadata string values | ≤ 1024 chars |
| `bridge_id` | ≤ 128 chars, charset `[A-Za-z0-9_-]` |
| `event_type` | ≤ 64 chars, regex `[a-z][a-z0-9_]*` |
| Timestamp window | ±10 min from server clock |
| Replay cache window | 20 min (2× timestamp window) |
| Per-site daily events | configurable, default 10,000 |
| Per-site hourly revenue | configurable, default $10,000 equivalent |

## Reserved metadata keys (rejected)

To prevent accidental PII leakage: `email`, `name`, `phone`, `address`.
Use IDs and amounts instead; human-readable info belongs in your own CRM,
not in analytics payloads.
