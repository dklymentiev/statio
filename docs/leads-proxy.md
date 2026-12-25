# Lead Proxy API

Server-to-server lead ingest from a site's own backend: any platform
that can sign HMAC. A form posts to a small script on your server, and
that script signs the lead and sends it here.

For external SaaS lead sources (chat platforms, form builders,
automation tools, custom bots) use `/api/leads/inbox` (Bearer auth)
instead, see
[`lead-inbox.md`](lead-inbox.md). The two endpoints land in the same
`leads` table and fire the same `form_submit` event; they differ only
in auth shape and idempotency mechanics.

## Endpoint

```
POST https://your-statio-host/api/leads
Content-Type: application/json
X-Statio-Signature: sha256=<hex>
```

## Authentication

HMAC-SHA256 of the **raw request body** with the per-site `api_secret`,
hex-encoded, prefixed `sha256=`. Same signing scheme as
`/api/ingest/server`.

```
signature = "sha256=" + hex(HMAC_SHA256(raw_body, api_secret))
```

The current secret OR the previous secret (within a 24h grace window
after rotation) is accepted, so rotations don't drop in-flight
requests. Successful requests signed with the previous secret are
tagged `secret_used=previous` in the audit log.

If your secret leaks, rotate it from the Statio dashboard (`/sites/{id}` →
**API secret** → Make a new one) and update your proxy. You have 24h of overlap.

## Payload contract

```json
{
  "site_guid":  "st_xxxxxxxxxxxx",
  "request_id": "550e8400-e29b-41d4-a716-446655440000",
  "consent":    true,
  "name":       "Jane Doe",
  "email":      "jane@example.com",
  "phone":      "+15551234567",
  "message":    "Asked about pricing for a 6-person team.",
  "source":     "footer_form",
  "session_token": "<token from localStorage>",
  "metadata":   { "form": "contact-us", "page": "/pricing" },
  "_h":         "<honeypot field, must be empty>"
}
```

| Field          | Required | Notes |
|----------------|----------|-------|
| `site_guid`    | yes      | Statio site identifier (`st_…`). |
| `request_id`   | yes      | UUID v4. **Idempotency key.** Resending the same `request_id` returns the original `lead_id` with `duplicate: true` and does not re-fire notifications. |
| `consent`      | yes      | Must be `true`. The site is responsible for capturing the consent checkbox. Without it the request is rejected `400 consent required`. |
| `email` or `phone` | yes (at least one) | Email is RFC-validated; phone stored as-is (≤ 32 chars). |
| `name`         | no       | ≤ 200 chars. |
| `message`      | no       | ≤ 4000 chars. |
| `source`       | no       | Free string `^[a-z][a-z0-9_]*$`, ≤ 64 chars. Shown in Leads. Examples: `footer_form`, `pricing_cta`, `popup_v2`. |
| `session_token`| no       | If present and matches an active Statio session for this site, the lead inherits the session's UTM / referrer / landing page / keyword / device / country. Without it the lead lands in the "direct / no session" bucket. |
| `metadata`     | no       | Free JSON object, stored as-is. Use for form-specific context. |
| `_h`           | no       | Honeypot field. If non-empty, request is silently accepted (`200 OK`) but no lead is stored: bots that auto-fill every input fall through. |

Body limit: **16 KB**. Anything bigger is rejected with `413`.

## Idempotency

Idempotency lives in the client-supplied `request_id` (UUID v4). The
server enforces uniqueness on `(site_id, request_id)`. Resending the
same `request_id` returns `200 { duplicate: true, lead_id: <existing> }`
and does **not** re-fire notifications.

This is what you want for "proxy retried because Statio returned 5xx":
generate the `request_id` on the originating browser session (e.g. on
form mount), keep it stable across retries.

## Session attribution

If the originating browser has the Statio pixel loaded, your form
submission script should read the session token from the pixel's
`localStorage` and forward it as `session_token` in the JSON body to
your proxy, then on to Statio.

The pixel stores the session under the key `statio-s` as JSON of the
shape `{"token": "<uuid>", "ts": <epoch ms>}`. Read with:

```js
function statioSession() {
  try {
    const raw = localStorage.getItem('statio-s');
    if (!raw) return '';
    const parsed = JSON.parse(raw);
    return parsed && parsed.token ? parsed.token : '';
  } catch (_) { return ''; }
}
```

The lead then shows up in Leads with full attribution.
Without a session token the lead is still saved: it just lands in the
"direct / no session" bucket.

## Responses

| Status | Body | Meaning |
|--------|------|---------|
| 200 | `{ ok: true, lead_id, duplicate: false, session_matched, is_suspect }` | Lead saved, notifications dispatched. |
| 200 | `{ ok: true, lead_id, duplicate: true,  session_matched, is_suspect }` | Idempotent retry, existing lead, no extra notifications. |
| 200 | `{ ok: true, lead_id: null, duplicate: false }` | Honeypot field non-empty, silently dropped (no lead stored, looks success to the bot). |
| 400 | `{ error: "<reason>" }` | Validation: bad JSON, missing `site_guid` / `request_id`, `consent` not true, missing email and phone, invalid email, invalid `source` shape. |
| 401 | `{ error: "invalid" }` | Signature missing, malformed, or doesn't verify against current/previous secret. |
| 413 | `{ error: "body too large" }` | Body > 16 KB. |
| 429 | `{ error: "too many requests" }` | > 10 calls/min from one masked IP. Back off and retry. |

## Rate limit

Per masked IP: **10 requests / minute** (lower than `/api/leads/inbox`'s
30/min because legitimate human-paced form submissions don't burst).
Masking is `/24` for IPv4, last 80 bits for IPv6: corporate NAT shares
one bucket.

## Bot signal handling

If the bridged session has `bot_score >= 70` (set by client + server-side
pixel scoring), the lead is stored with `is_suspect: true`. It is still
saved and notifications still fire: the flag is for triage in
Leads, not rejection. Treat it as a hint, not a verdict.

## Security notes

- HMAC over the raw body (not parsed JSON). Reformatting the body breaks
  the signature.
- The proxy script holding the `api_secret` MUST NOT ship to the
  browser. Calls go: browser → your origin's `/lead-proxy.php` → Statio.
- The honeypot `_h` field is real: a bot that fills every input passes
  through the success path with no record kept. Don't include `_h` in
  legitimate clients' payloads (or always send it empty).
- The PII (email / phone / name / message) is the point of this
  endpoint. It is kept in the `leads` table as sent, never
  logged in plaintext, and never leaves the `leads` table to events.

## A proxy in PHP

The smallest script that does it, for a form with `email`, `name`, `message`, a checkbox `consent`, a
hidden `request_id` (a UUID made once per form) and a hidden `session_token` (see above):

```php
<?php // /lead-proxy.php on your site; the secret comes from the environment, never from the page
$body = json_encode([
    'site_guid'     => getenv('STATIO_SITE_GUID'),
    'request_id'    => $_POST['request_id'] ?? '',
    'consent'       => isset($_POST['consent']),
    'email'         => $_POST['email'] ?? '',
    'name'          => $_POST['name'] ?? '',
    'message'       => $_POST['message'] ?? '',
    'source'        => 'contact_form',
    'session_token' => $_POST['session_token'] ?? '',
]);
$ch = curl_init('https://your-statio-host/api/leads');
curl_setopt_array($ch, [
    CURLOPT_POST => true, CURLOPT_POSTFIELDS => $body, CURLOPT_RETURNTRANSFER => true,
    CURLOPT_HTTPHEADER => ['Content-Type: application/json',
        'X-Statio-Signature: sha256=' . hash_hmac('sha256', $body, getenv('STATIO_API_SECRET'))],
]);
curl_exec($ch);
http_response_code(curl_getinfo($ch, CURLINFO_RESPONSE_CODE) === 200 ? 200 : 502);
```

## Comparison with `/api/leads/inbox`

| Aspect | `/api/leads` (this doc) | `/api/leads/inbox` |
|--------|-------------------------|--------------------|
| Auth | HMAC-SHA256 over body | Bearer token (header) |
| Caller | Your own backend | External SaaS (chat platforms, form builders, etc.) |
| Idempotency key | `request_id` (UUID v4) | `external_id` (source's primary key, optional) |
| Consent field | required | not required (source owns consent) |
| Honeypot | yes (`_h`) | no |
| Rate limit | 10 / min / IP | 30 / min / IP |
| Use when | You write the calling code | Third-party can configure a webhook but not sign payloads |
