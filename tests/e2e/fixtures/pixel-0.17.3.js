/*
 * Statio — client collector (pixel.js).
 *
 * Privacy model:
 *   - NO fingerprinting (no canvas, webgl, audio, plugins, fonts probing).
 *   - Visitor identity = a random UUID stored in localStorage (first-party only).
 *   - Session identity = a random UUID with 30-min idle TTL, same storage.
 *   - Bot "signals" are booleans we observe in-browser (webdriver, zero screen
 *     size, etc.) and send as hints. The server does NOT trust them alone --
 *     it recomputes the verdict server-side. See core/Domain/BotScorer.php.
 *
 * Embed:
 *   <script async src="https://statio.example/pixel.js?s=YOUR_SITE_GUID"></script>
 *
 * API (optional):
 *   window.statio("event", "add_to_cart", { item: "Widget", price: 29 });
 */

(function () {
    "use strict";

    // Extract site GUID from the current <script> tag
    var scriptEl = document.currentScript;
    if (!scriptEl) {
        // Async loaders may not set currentScript -- fall back to scanning
        var all = document.getElementsByTagName("script");
        for (var i = 0; i < all.length; i++) {
            if (all[i].src && all[i].src.indexOf("pixel.js") !== -1) {
                scriptEl = all[i];
                break;
            }
        }
    }
    if (!scriptEl) return;

    var src = scriptEl.src;
    var m = /[?&]s=([A-Za-z0-9_-]+)/.exec(src);
    var siteGuid = m ? m[1] : null;
    if (!siteGuid) return;

    // Endpoint is the same origin as the script
    var origin = new URL(src).origin;
    var endpoint = origin + "/api/collect";

    // ---- Storage -------------------------------------------------------
    var VISITOR_KEY = "statio-v";
    var SESSION_KEY = "statio-s";
    var SESSION_TTL_MS = 30 * 60 * 1000;

    function uuid() {
        if (window.crypto && window.crypto.randomUUID) {
            return window.crypto.randomUUID();
        }
        // Fallback
        return "xxxxxxxx-xxxx-4xxx-yxxx-xxxxxxxxxxxx".replace(/[xy]/g, function (c) {
            var r = Math.random() * 16 | 0;
            var v = c === "x" ? r : (r & 0x3 | 0x8);
            return v.toString(16);
        });
    }

    function lsGet(k) { try { return localStorage.getItem(k); } catch (_) { return null; } }
    function lsSet(k, v) { try { localStorage.setItem(k, v); } catch (_) {} }

    function getVisitorToken() {
        var t = lsGet(VISITOR_KEY);
        if (!t) { t = uuid(); lsSet(VISITOR_KEY, t); }
        return t;
    }

    function getSessionToken() {
        var raw = lsGet(SESSION_KEY);
        var now = Date.now();
        if (raw) {
            try {
                var parsed = JSON.parse(raw);
                if (parsed && parsed.token && (now - parsed.ts < SESSION_TTL_MS)) {
                    parsed.ts = now;
                    lsSet(SESSION_KEY, JSON.stringify(parsed));
                    return parsed.token;
                }
            } catch (_) {}
        }
        var fresh = { token: uuid(), ts: now };
        lsSet(SESSION_KEY, JSON.stringify(fresh));
        return fresh.token;
    }

    // ---- Bot signal observation (hints, not verdict) ------------------
    function collectBotSignals() {
        var s = {};
        try {
            if (navigator.webdriver) s.webdriver = true;
            if (window.phantom || window._phantom) s.phantom = true;
            if (window.__selenium_unwrapped || window.__webdriver_evaluate) s.selenium = true;
            if (window.chrome && window.chrome.runtime && navigator.webdriver) s.chrome_automation = true;
            if (navigator.plugins && navigator.plugins.length === 0) s.no_plugins = true;
            if (!navigator.languages || navigator.languages.length === 0) s.no_languages = true;
            if (screen.width === 0 || screen.height === 0) s.zero_screen = true;
            if (screen.width < 200 || screen.height < 200) s.impossible_screen = true;
            if (/headless/i.test(navigator.userAgent)) s.headless_ua = true;
        } catch (_) { /* hostile environment, report what we have */ }
        return s;
    }

    // ---- Sender --------------------------------------------------------
    function send(path, payload) {
        payload.site_guid = siteGuid;
        payload.visitor_token = getVisitorToken();
        payload.session_token = getSessionToken();
        payload.ts = Date.now();

        var url = origin + path;
        var body = JSON.stringify(payload);

        // sendBeacon when available -- survives page unload.
        // Use text/plain Blob so the request stays CORS-safe (no preflight).
        // The body is still JSON; the server parses php://input regardless.
        if (navigator.sendBeacon) {
            try {
                var blob = new Blob([body], { type: "text/plain;charset=UTF-8" });
                if (navigator.sendBeacon(url, blob)) return;
            } catch (_) {}
        }
        // Fallback fetch (keepalive for unload robustness). Same text/plain
        // trick avoids preflight here too.
        try {
            fetch(url, {
                method: "POST",
                headers: { "Content-Type": "text/plain;charset=UTF-8" },
                body: body,
                keepalive: true,
                credentials: "omit",
                mode: "cors",
            });
        } catch (_) { /* offline / blocked */ }
    }

    // ---- Collectors ----------------------------------------------------
    function collectPageview() {
        send("/api/collect", {
            kind: "pageview",
            url: location.href,
            path: location.pathname,
            query: location.search || null,
            title: document.title || null,
            referrer: document.referrer || null,
            screen_width: screen.width || null,
            screen_height: screen.height || null,
            viewport_width: window.innerWidth || null,
            viewport_height: window.innerHeight || null,
            timezone: Intl && Intl.DateTimeFormat ? Intl.DateTimeFormat().resolvedOptions().timeZone : null,
            language: navigator.language || null,
            bot_signals: collectBotSignals(),
        });
    }

    function collectEvent(name, metadata) {
        send("/api/event", {
            kind: "event",
            event_type: String(name).slice(0, 64),
            metadata: metadata || null,
        });
    }

    // ---- Public API ----------------------------------------------------
    window.statio = function () {
        var args = Array.prototype.slice.call(arguments);
        var cmd = args.shift();
        if (cmd === "event") {
            return collectEvent(args[0], args[1] || null);
        }
        if (cmd === "pageview") {
            return collectPageview();
        }
    };

    // ---- Auto pageview on load ----------------------------------------
    if (document.readyState === "loading") {
        document.addEventListener("DOMContentLoaded", collectPageview);
    } else {
        collectPageview();
    }

    // ---- Behavior tracking (aggregate only, no raw coordinates) -------
    // Collects: scroll depth, mouse distance, click count, direction
    // changes, time-to-first interactions. Sent as a single beacon on
    // page unload (or after 60s idle). NO x/y coordinate arrays stored.
    var beh = {
        scrollMax: 0, scrollChanges: 0, lastScrollDir: 0,
        mouseDistance: 0, mouseChanges: 0, lastMouseDir: 0,
        lastMx: -1, lastMy: -1, mouseStraight: 0, mouseTotal: 0,
        clicks: 0, keystrokes: 0,
        firstMoveMs: 0, firstClickMs: 0, firstScrollMs: 0,
        startTime: Date.now(), sent: false
    };

    document.addEventListener("scroll", function () {
        var pct = Math.round(
            (window.scrollY / (Math.max(1, document.documentElement.scrollHeight - window.innerHeight))) * 100
        );
        if (pct > beh.scrollMax) beh.scrollMax = pct;
        var dir = pct > (beh._lastPct || 0) ? 1 : -1;
        if (beh.lastScrollDir !== 0 && dir !== beh.lastScrollDir) beh.scrollChanges++;
        beh.lastScrollDir = dir;
        beh._lastPct = pct;
        if (!beh.firstScrollMs) beh.firstScrollMs = Date.now() - beh.startTime;
    }, { passive: true });

    document.addEventListener("mousemove", function (e) {
        if (beh.lastMx >= 0) {
            var dx = e.clientX - beh.lastMx, dy = e.clientY - beh.lastMy;
            var dist = Math.sqrt(dx * dx + dy * dy);
            beh.mouseDistance += dist;
            beh.mouseTotal++;
            // Straight-line detection: angle change > 30deg = direction change
            var angle = Math.atan2(dy, dx);
            if (beh._lastAngle !== undefined) {
                var diff = Math.abs(angle - beh._lastAngle);
                if (diff > 0.52) { beh.mouseChanges++; } // ~30 degrees
                else { beh.mouseStraight++; }
            }
            beh._lastAngle = angle;
        }
        beh.lastMx = e.clientX;
        beh.lastMy = e.clientY;
        if (!beh.firstMoveMs) beh.firstMoveMs = Date.now() - beh.startTime;
    }, { passive: true });

    document.addEventListener("click", function () {
        beh.clicks++;
        if (!beh.firstClickMs) beh.firstClickMs = Date.now() - beh.startTime;
    }, true);

    document.addEventListener("keydown", function () {
        beh.keystrokes++;
    }, true);

    function sendBehavior() {
        if (beh.sent) return;
        beh.sent = true;
        var elapsed = Date.now() - beh.startTime;
        var straightRatio = beh.mouseTotal > 10
            ? Math.round((beh.mouseStraight / beh.mouseTotal) * 100) : null;
        send("/api/behavior", {
            kind: "behavior",
            scroll_depth: beh.scrollMax,
            scroll_direction_changes: beh.scrollChanges,
            mouse_distance_px: Math.round(beh.mouseDistance),
            mouse_direction_changes: beh.mouseChanges,
            mouse_straight_line_ratio: straightRatio,
            clicks: beh.clicks,
            keystrokes: beh.keystrokes,
            time_to_first_move_ms: beh.firstMoveMs || null,
            time_to_first_click_ms: beh.firstClickMs || null,
            time_to_first_scroll_ms: beh.firstScrollMs || null,
            time_on_page_ms: elapsed,
        });
    }

    // Send on unload (or visibilitychange hidden for mobile)
    window.addEventListener("pagehide", sendBehavior);
    document.addEventListener("visibilitychange", function () {
        if (document.visibilityState === "hidden") sendBehavior();
    });

    // ---- Auto-track interactions --------------------------------------
    // Conventions this catches, zero markup required:
    //   <a href="tel:...">          -> phone_click
    //   <a href="mailto:...">       -> email_click
    //   <a href="sms:...">          -> sms_click
    //   <a href="https://OTHER/...">-> outbound_click (href to a different host)
    //   <form>                      -> form_submit (on submit)
    // Any element with data-statio="event_name" overrides auto-detection and
    // uses that event name. data-label, data-value, data-category, data-action
    // are read if present and passed as metadata.
    function parseDataAttrs(el) {
        var meta = {};
        if (el.dataset) {
            if (el.dataset.label)    meta.label    = el.dataset.label;
            if (el.dataset.value)    meta.value    = parseFloat(el.dataset.value);
            if (el.dataset.category) meta.category = el.dataset.category;
            if (el.dataset.action)   meta.action   = el.dataset.action;
        }
        return meta;
    }

    function closestLink(el) {
        while (el && el !== document) {
            if (el.tagName === "A" && el.href) return el;
            el = el.parentNode;
        }
        return null;
    }

    function closestTracked(el) {
        while (el && el !== document) {
            if (el.dataset && el.dataset.statio) return el;
            el = el.parentNode;
        }
        return null;
    }

    document.addEventListener("click", function (ev) {
        // Explicit data-statio="name" takes priority
        var tracked = closestTracked(ev.target);
        if (tracked) {
            var name = tracked.dataset.statio;
            collectEvent(name, parseDataAttrs(tracked));
            return;
        }

        // Auto-detect on anchor clicks
        var a = closestLink(ev.target);
        if (!a) return;
        var href = a.getAttribute("href") || "";
        var meta = parseDataAttrs(a);

        if (/^tel:/i.test(href)) {
            meta.number = href.replace(/^tel:/i, "");
            collectEvent("phone_click", meta);
            return;
        }
        if (/^mailto:/i.test(href)) {
            meta.address = href.replace(/^mailto:/i, "").split("?")[0];
            collectEvent("email_click", meta);
            return;
        }
        if (/^sms:/i.test(href)) {
            meta.number = href.replace(/^sms:/i, "");
            collectEvent("sms_click", meta);
            return;
        }

        // Outbound = absolute URL to a different host
        if (/^https?:\/\//i.test(href)) {
            try {
                var u = new URL(href);
                if (u.host && u.host !== location.host) {
                    meta.href = href;
                    meta.host = u.host;
                    collectEvent("outbound_click", meta);
                }
            } catch (_) { /* bad href, ignore */ }
        }
    }, true);

    document.addEventListener("submit", function (ev) {
        var f = ev.target;
        if (!f || f.tagName !== "FORM") return;
        var meta = parseDataAttrs(f);
        if (f.id)   meta.form   = f.id;
        if (f.name) meta.form   = meta.form || f.name;
        if (f.action) meta.action_url = f.action;
        collectEvent("form_submit", meta);
    }, true);
})();
