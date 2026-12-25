# Events

How Statio records user actions beyond pageviews: auto-tracked interactions, custom events from your code, metadata conventions, and the standard names.

---

## 1. Auto-tracked events (no code required)

Once `pixel.js` is on the page, the widget listens globally and emits these events without any markup on your side:

| Trigger | event_type | metadata |
|---|---|---|
| Click on `<a href="tel:…">`    | `phone_click`    | `number` |
| Click on `<a href="mailto:…">` | `email_click`    | `address` |
| Click on `<a href="sms:…">`    | `sms_click`      | `number` |
| Click on `<a href>` to a different host | `outbound_click` | `href` |
| Any `<form>` submit | `form_submit` | `form` (id/name), `action_url` |

Source: `widget/pixel.js`.

## 2. The `data-statio` attribute

For any element you want tracked that isn't covered by auto-detection, add a `data-statio` attribute. The pixel attaches a delegated click listener and fires the named event:

```html
<button data-statio="cta_click" data-label="hero_book" data-category="sales">
  Book a call
</button>
```

Promoted metadata attributes read from the element:

| HTML attribute | becomes metadata key | becomes DB column |
|---|---|---|
| `data-label`    | `label`    | `event_label`    |
| `data-value`    | `value`    | `event_value`    |
| `data-category` | `category` | `event_category` |
| `data-action`   | `action`   | `event_action`   |

`data-statio` takes priority over auto-detection: putting it on an anchor overrides the phone/mailto/outbound detection for that anchor.

## 3. The JS API

For everything else (form-success callbacks, video progress, dynamic SPAs):

```js
statio('event', 'purchase', {
    value: 59.98,
    currency: 'USD',
    order_id: 'ord_123',
    items: 2,
});
```

Signature:

```
statio('event', <event_type>, <metadata?>)
```

- `event_type`: string, ≤64 chars. `snake_case`. Prefer names from the catalogue below.
- `metadata`: any object. Serialised to JSON into `events.metadata` (jsonb). Four keys auto-promote to their own indexed columns for fast aggregation; the rest stay in metadata but are still queryable.

| metadata key | promoted column  | column type    | purpose |
|---|---|---|---|
| `value`    | `event_value`    | numeric        | revenue, conversion amounts |
| `category` | `event_category` | varchar(64)    | GA-style category bucket |
| `action`   | `event_action`   | varchar(128)   | GA-style action verb |
| `label`    | `event_label`    | varchar(255)   | human-readable descriptor |

The full metadata object is always preserved regardless of promotion.

## 4. Standard event catalogue

Any name is tracked. The ones the admin has words for are in `DID` in `dashboard/app/ui.js`; others are shown as they are, with spaces for underscores.

### 4.1 Contact / lead

| event_type | metadata example |
| --- | --- |
| `phone_click` | `{number, placement:'hero'}`, auto on `tel:` |
| `email_click` | `{address, placement:'footer'}`, auto on `mailto:` |
| `sms_click` | `{number}`, auto on `sms:` |
| `whatsapp_click` | `{number}` |
| `cta_click` | `{label:'Book now', placement:'hero'}` |
| `form_submit` | `{form:'contact', label:'lead'}`, auto on `<form>` |
| `form_success` | `{form:'contact'}` |
| `form_error` | `{form:'contact', field:'email'}` |

### 4.2 Ecommerce

| event_type | metadata example |
| --- | --- |
| `product_view` | `{item, category:'tools', value:29.99}` |
| `view_item` | alias for `product_view`: prefer `product_view` |
| `cart_view` | `{}` |
| `add_to_cart` | `{item, value:29.99, currency:'USD'}` |
| `remove_from_cart` | `{item}` |
| `checkout_start` | `{value:59.98, items:2}` |
| `purchase` | `{order_id, value:59.98, currency:'USD', items:2}` |
| `refund` | `{order_id, value:59.98}` |

`checkout_start` is canonical; avoid `begin_checkout`. 

### 4.3 Engagement

| event_type | metadata example |
| --- | --- |
| `outbound_click` | `{href, label:'affiliate'}`, auto on cross-host `<a>` |
| `download` | `{href:'/file.pdf', filename:'file.pdf'}` |
| `video_play` | `{src:'intro.mp4', duration:90}` |
| `video_complete` | `{src:'intro.mp4'}` |
| `search` | `{query}` |
| `share` | `{platform:'twitter', url}` |
| `chat_widget_click` | `{provider:'intercom'}` |

### 4.4 Funnel checkpoints

These names cover the engagement signals between landing and conversion.


| event_type        | metadata example |
|---|---|
| `cta_impression`  | `{label:'hero_book', placement:'hero'}`, CTA scrolled into view |
| `cta_click`       | `{label:'hero_book', placement:'hero'}`, see §5.5 |
| `modal_open`      | `{modal:'lead_cta', source:'header'}` |
| `modal_close`     | `{modal:'lead_cta', dwell_ms:12000, reason:'overlay'}` |
| `form_focus`      | `{form:'contact', field:'email'}`, first interaction with a form field |
| `form_error`      | `{form:'contact', field:'email', reason:'invalid'}` |
| `form_success`    | `{form:'contact', lead_id:42}` |
| `scroll_depth`    | `{depth:75}`, fire once per page at 25 / 50 / 75 / 100 |
| `reveal_contact`  | `{channel:'email', placement:'success_panel'}`, direct contact shown after lead-submit |
| `read_time`       | `{seconds:60}`, fire at 30 / 60 / 120 / 300 second milestones |

### 4.5 Account

| event_type | metadata example |
| --- | --- |
| `sign_up` | `{method:'email'}` |
| `sign_in` | `{method:'email'}` |
| `sign_out` | `{}` |
| `subscribe` | `{plan:'pro', value:9}` |
| `unsubscribe` | `{reason:'too_expensive'}` |

## 5. Funnel-event recipes (vanilla JS)

Copy-paste-ready snippets for the names in §4.4. None of them depend on a
framework or CMS: drop them into any page after the Statio pixel script.

### 5.1 Modal open / close

Wrap the open/close pair so dwell time is captured. Works for any modal
toggle that exposes a known DOM hook (`<dialog>`, `[role=dialog]`, your
own class).

```html
<button data-cta-open data-cta-modal="lead_cta">Book a discovery call</button>

<script>
(function () {
    let openedAt = null;
    document.addEventListener('click', function (ev) {
        const opener = ev.target.closest('[data-cta-open]');
        if (!opener) return;
        const modal = opener.getAttribute('data-cta-modal') || 'modal';
        openedAt = Date.now();
        statio('event', 'modal_open', {
            modal:  modal,
            source: opener.getAttribute('data-placement') || 'unknown',
        });
    });
    document.addEventListener('click', function (ev) {
        const closer = ev.target.closest('[data-cta-close]');
        if (!closer || openedAt === null) return;
        const modal = closer.closest('[data-cta-modal-name]')?.dataset.ctaModalName || 'modal';
        statio('event', 'modal_close', {
            modal:    modal,
            dwell_ms: Date.now() - openedAt,
            reason:   closer.getAttribute('data-close-reason') || 'click',
        });
        openedAt = null;
    });
})();
</script>
```

### 5.2 Scroll depth

Fires once per page at 25 / 50 / 75 / 100% milestones. Throttled with
`requestAnimationFrame` so it's cheap.

```html
<script>
(function () {
    const milestones = [25, 50, 75, 100];
    const fired = new Set();
    let ticking = false;
    function check() {
        ticking = false;
        const doc   = document.documentElement;
        const total = doc.scrollHeight - doc.clientHeight;
        if (total <= 0) return;
        const pct = Math.round((doc.scrollTop / total) * 100);
        for (const m of milestones) {
            if (pct >= m && !fired.has(m)) {
                fired.add(m);
                statio('event', 'scroll_depth', { depth: m });
            }
        }
    }
    window.addEventListener('scroll', function () {
        if (ticking) return;
        ticking = true;
        requestAnimationFrame(check);
    }, { passive: true });
})();
</script>
```

### 5.3 Form engagement (focus / error / success)

`form_submit` fires automatically on submit (§1). The recipes below add
the *engagement* layer: does the visitor even start the form, and does
their submit succeed.

```html
<form id="contact-form" action="/lead-proxy.php" method="post">
    <input name="email" type="email" required>
    <textarea name="message" required></textarea>
    <button type="submit">Send</button>
</form>

<script>
(function () {
    const form    = document.getElementById('contact-form');
    if (!form) return;
    let focused   = false;

    form.addEventListener('focusin', function (ev) {
        if (focused) return;
        focused = true;
        statio('event', 'form_focus', {
            form:  form.id,
            field: ev.target.name || ev.target.id || '',
        });
    });

    form.addEventListener('invalid', function (ev) {
        statio('event', 'form_error', {
            form:   form.id,
            field:  ev.target.name || '',
            reason: ev.target.validationMessage || 'invalid',
        });
    }, true);

    // Fire form_success from your AJAX success path; if the form is a plain
    // POST with redirect to /thanks, fire it from /thanks instead.
    form.addEventListener('statio:lead-success', function (ev) {
        statio('event', 'form_success', {
            form:    form.id,
            lead_id: ev.detail && ev.detail.lead_id,
        });
    });
})();
</script>
```

### 5.4 Reveal contact (after lead submit)

Pairs with a "thanks, here are direct lines" panel that appears once the
visitor has submitted a lead. Fire one event per channel revealed: that
way you can tell in the dashboard which channel each visitor preferred.

```html
<div data-reveal-panel hidden>
    <a data-reveal-channel="email" href="mailto:hi@example.com">hi@example.com</a>
    <a data-reveal-channel="phone" href="tel:+15551234567">+1 (555) 123-4567</a>
    <a data-reveal-channel="telegram" href="https://t.me/example">Open Telegram</a>
</div>

<script>
(function () {
    const panel = document.querySelector('[data-reveal-panel]');
    if (!panel) return;
    let fired = false;
    function reveal() {
        if (fired) return;
        fired = true;
        panel.hidden = false;
        panel.querySelectorAll('[data-reveal-channel]').forEach(function (el) {
            statio('event', 'reveal_contact', {
                channel:   el.dataset.revealChannel,
                placement: 'success_panel',
            });
        });
    }
    document.addEventListener('statio:lead-success', reveal);
})();
</script>
```

### 5.5 CTA click / impression

`cta_click` is just a `data-statio` attribute on the button, no JS
needed beyond §2:

```html
<button data-statio="cta_click"
        data-label="hero_book"
        data-category="primary">
    Book a discovery call
</button>
```

`cta_impression` (CTA scrolled into view) is a separate observation:
useful for measuring CTA visibility on long landing pages. Use
`IntersectionObserver`, fire once per CTA per page.

```html
<button data-cta-track="hero_book" data-cta-placement="hero">
    Book a discovery call
</button>

<script>
(function () {
    const targets = document.querySelectorAll('[data-cta-track]');
    if (!targets.length || !('IntersectionObserver' in window)) return;
    const seen = new WeakSet();
    const io = new IntersectionObserver(function (entries) {
        entries.forEach(function (e) {
            if (!e.isIntersecting || seen.has(e.target)) return;
            seen.add(e.target);
            statio('event', 'cta_impression', {
                label:     e.target.dataset.ctaTrack,
                placement: e.target.dataset.ctaPlacement || 'unknown',
            });
        });
    }, { threshold: 0.5 });
    targets.forEach(function (t) { io.observe(t); });
})();
</script>
```

### 5.6 Read time

Same pattern as scroll-depth but on time spent on page rather than
scroll position. Useful for content sites where engagement is reading,
not scrolling.

```html
<script>
(function () {
    const milestones = [30, 60, 120, 300];
    const fired = new Set();
    const start = Date.now();
    function check() {
        if (document.hidden) return;
        const seconds = Math.round((Date.now() - start) / 1000);
        for (const m of milestones) {
            if (seconds >= m && !fired.has(m)) {
                fired.add(m);
                statio('event', 'read_time', { seconds: m });
            }
        }
    }
    setInterval(check, 5000);
})();
</script>
```

### 5.7 Decision tree: which event when

| You want to know… | Fire this event |
|---|---|
| Did the visitor see the CTA? | `cta_impression` |
| Did the visitor click it? | `cta_click` (data-statio attribute) |
| Did they open the lead modal? | `modal_open` |
| How long did they stay in the modal? | `modal_close` with `dwell_ms` |
| Did they engage with the form at all? | `form_focus` (first focus on any field) |
| Did the form fail validation? | `form_error` (per failure) |
| Did the lead actually submit? | `form_submit` is auto + `form_success` after server-confirm |
| Did they look at direct contact info after submit? | `reveal_contact` per channel |
| How far did they scroll? | `scroll_depth` at 25/50/75/100 |
| How long did they read? | `read_time` at 30/60/120/300 seconds |

**Don't fire if:**
- The same event twice on a single pageview (use `Set` / `WeakSet` to
  deduplicate: examples above all do this).
- Inside hidden tabs (`document.hidden === true`): wastes the
  visitor's idle time as engagement signal.
- For private state (passwords, payment fields): Statio has no PII
  filtering at the event layer; the responsibility is on the caller.

## 6. Custom event names

Anything outside the catalogue works. Conventions that keep dashboards readable:

- Keep it `snake_case` and singular-action (`lead_submit` not `LeadSubmits`).
- Don't encode variable data in the name (`case_view` with `{case:'slug'}`, not `case_view_coaching_for_execs`).
- Don't mint near-duplicates (`signup` vs `sign_up` vs `signUp`, pick one).
- ≤64 chars. Longer values are silently truncated.

Custom names need no change anywhere: they appear in the admin as soon as the first one arrives.

## 7. Server-side behaviour

- `event_type` trimmed to 64 chars.
- `metadata` stored as jsonb; ~8KB per event is a practical ceiling (bigger payloads work but waste storage).
- Events of visits that are not people are stored; the reports leave them out.
- Money in the reports is the `value` of `purchase` events only.

## 8. Verify an event landed

```bash
docker compose exec postgres psql -U statio -c \
  "SELECT timestamp, event_type, event_value, metadata
     FROM statio.events
    WHERE site_id = 'your-site-id'
      AND timestamp > NOW() - INTERVAL '10 minutes'
 ORDER BY timestamp DESC LIMIT 20;"
```

Or, in the dashboard: one visit shows the full event timeline per session with metadata in tooltips.
