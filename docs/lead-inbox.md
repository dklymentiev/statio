# Lead Inbox API

Agnostic webhook endpoint for external lead sources: chat platforms,
Tally / Typeform forms, Crisp / Intercom, Calendly, n8n flows, custom
Telegram bots, anything that captures contact info and can POST JSON.

Statio is the single inbox; the source decides only what to send.

## Why a separate endpoint from `/api/leads`

`/api/leads` is the server-to-server path for first-party CMS / backend
proxies: it
expects a Statio HMAC signature over the raw body, plus a Statio-issued
`request_id` for idempotency. That contract works when the caller is
code you control end-to-end.

External SaaS rarely lets you sign a payload before it leaves their box:
they offer a static header (Bearer / API key) and their own retry scheme
keyed off their own primary key. `/api/leads/inbox` matches that shape:

- Bearer token in `Authorization` instead of HMAC over the body.
- No Statio `request_id`: idempotency lives in the source's own
  `external_id` (e.g. the upstream platform's primary key for the lead).
- No `consent` field: consent is the source's responsibility (the
  upstream platform owns its own consent UI). Document this on your
  side, don't use the inbox to launder consent.

Both endpoints land in the same `leads` table, fire the same
`form_submit` event, and notify through the same email + Telegram
router. From the dashboard's perspective an inbox lead is
indistinguishable from a proxy lead, except for the `external_source`
column, which is technical.

## Endpoint

```
POST https://your-statio-host/api/leads/inbox
Authorization: Bearer <site api_secret>
Content-Type: application/json
```

The same `api_secret` powers `/api/leads` HMAC and `/api/leads/inbox`
Bearer. One secret per site, rotate in one place, hot 24h grace window
on rotation.

Send the secret in the **`Authorization` header**, never in the URL:
query strings hit access logs and reverse-proxy caches.

## Payload contract

```json
{
  "source":          "support_chat",
  "name":            "Jane Doe",
  "email":           "jane@example.com",
  "phone":           "+15551234567",
  "message":         "Asked about pricing for a 6-person team.",
  "external_id":     "lead_42",
  "external_source": "chat",
  "session_token":   "<token from localStorage>",
  "metadata":        { "chat_id": 9173, "agent": "bot" },
  "site":            "site_xxxxxxxx"
}
```

| Field             | Required | Notes |
|-------------------|----------|-------|
| `source`          | yes      | Free string, `^[a-z][a-z0-9_]*$`, ≤ 64 chars. Shown in Leads. Examples: `support_chat`, `tally_pricing_form`, `telegram_bot`. |
| `email` or `phone`| at least one | At least one identifier. Email is validated; phone is stored as-is (≤ 32 chars). |
| `name`            | no       | ≤ 200 chars. |
| `message`         | no       | ≤ 4000 chars. |
| `external_id`     | no, but recommended | Source's own primary key for the lead. Used for idempotency. Without it every retry from the source creates a new lead. |
| `external_source` | no       | Defaults to `source` if omitted. Disambiguates two systems that happen to use the same `external_id` numbering. |
| `session_token`   | no       | If present and matches an active Statio session for this site, the lead inherits the session's UTM / referrer / landing page / keyword. Without it those columns are NULL. |
| `metadata`        | no       | Free JSON object, stored as-is. Use for source-specific context. |
| `site`            | no       | If present, must match the bearer's site. Used as a defensive check in case a secret leaks to the wrong tenant config. |

Body limit: **16 KB**. Anything bigger is rejected with `413`.

## Idempotency

If you send `external_id`, the endpoint enforces uniqueness on
`(site_id, external_source, external_id)`. Resending the exact same
`external_id` returns `200 { duplicate: true, lead_id: <existing> }` and
**does not** re-fire notifications. This is what you want for
"webhook retried because our box returned 5xx".

Without `external_id` there is no idempotency on Statio's side: the
source is responsible for not double-firing.

## Session attribution

If your widget is on a Statio-pixel-instrumented page, read the session
token from the pixel's localStorage and forward it as `session_token`.
The pixel stores the session under the key `statio-s` as JSON of the
shape `{"token": "<uuid>", "ts": <epoch ms>}`. The lead then shows up
in Leads with the full attribution chain: UTM source /
medium / campaign, referrer, landing page, keyword, device, country.

Without a session token the lead is still saved: it just lands in the
"direct / no session" bucket of the dashboard.

In the browser, read the session and send it to **your own** backend with the lead:

```js
function statioSession() {
  try {
    const parsed = JSON.parse(localStorage.getItem('statio-s') || 'null');
    return parsed && parsed.token ? parsed.token : undefined;
  } catch (_) { return undefined; }
}
```

On your backend, send the lead to Statio. The secret stays there and never reaches a browser:

```js
await fetch('https://your-statio-host/api/leads/inbox', {
  method: 'POST',
  headers: {
    'Authorization': 'Bearer ' + process.env.STATIO_SECRET,   // the api_secret of the site
    'Content-Type':  'application/json',
  },
  body: JSON.stringify({
    source:          'support_chat',
    email:           lead.email,
    name:            lead.name,
    message:         lead.message,
    external_id:     String(lead.id),
    external_source: 'chat',
    session_token:   lead.statioSession,
  }),
});
```

## Responses

| Status | Body | Meaning |
|--------|------|---------|
| 200    | `{ ok: true, lead_id, duplicate: false, session_matched, is_suspect }` | Lead saved, notifications dispatched. |
| 200    | `{ ok: true, lead_id, duplicate: true,  session_matched, is_suspect }` | Idempotent retry, existing lead, no extra notifications. |
| 400    | `{ error: "<reason>" }` | Validation: bad JSON, missing email + phone, invalid email, invalid `source` shape. |
| 401    | `{ error: "invalid" }` | Bearer missing or doesn't match any current/previous secret. |
| 403    | `{ error: "site mismatch" }` | `body.site` or `?site=` doesn't match the bearer's site. |
| 413    | `{ error: "body too large" }` | Body > 16 KB. |
| 429    | `{ error: "too many requests" }` | > 30 inbox calls/min from one masked IP. Back off and retry. |

## Rate limit

Per masked IP: **30 requests / minute**. The masking is the same
Statio-wide IP truncation (last octet for IPv4, last 80 bits for IPv6):
so a corporate NAT shares one bucket.

## Security notes

- The bearer is the same secret as HMAC `/api/leads`. Make a new one
  on the page of the site; the previous value works for 24h after rotation.
- Bot-score check from the linked session feeds `is_suspect`. Suspect
  leads are still saved and notified: the flag is for triage, not
  rejection.
- `session_token` is single-tenant: a token from site A cannot attach a
  lead to site B because the lookup is scoped by the bearer's site.

## A webhook of a chat platform, for example

- URL: `https://your-statio-host/api/leads/inbox`
- Header: `Authorization: Bearer <site api_secret>`
- Event: `lead.created`
- Payload template:

```json
{
  "source":          "support_chat",
  "external_source": "chat",
  "external_id":     "{{lead.id}}",
  "name":            "{{lead.name}}",
  "email":           "{{lead.email}}",
  "phone":           "{{lead.phone}}",
  "message":         "{{lead.message}}",
  "session_token":   "{{lead.metadata.statio_session}}",
  "metadata":        { "chat_id": "{{chat.id}}" }
}
```

To fill `lead.metadata.statio_session`, have the chat widget on your page call
`statioSession()` from above and keep the answer with the lead.
