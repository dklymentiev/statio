// What the pixel notices by itself on a page: clicks, forms, behaviour, visits. Real Chrome,
// one local server that plays both the site and Statio and keeps everything the pixel sends.
const { test, expect } = require('@playwright/test');
const http = require('http'), fs = require('fs'), path = require('path');

const PIXEL = process.env.PIXEL || path.join(__dirname, '../../widget/pixel.js');
const PAGE = `<!doctype html><title>Page</title><body style="height:3000px">
  <a id="tel" href="tel:+13125550100"><b>Call</b></a> <a id="mail" href="mailto:hi@shop.test?subject=x">Mail</a>
  <a id="sms" href="sms:+13125550100">Text</a> <a id="out" href="https://other.test/page" data-label="partner">Out</a>
  <a id="own" href="/next">Own</a> <button id="plain">Plain</button>
  <a href="tel:1"><i id="named" data-statio="book_tour" data-value="25.5" data-category="tours" data-action="click">Book</i></a>
  <form id="signup" action="/join"><input id="field"><button id="send">Send</button></form>
  <script>addEventListener('click', e => { if (e.target.id !== 'send') e.preventDefault(); }); addEventListener('submit', e => e.preventDefault());</script>
  <script async src="/pixel.js?s=guid-1"></script></body>`;

let server, base, got;
test.beforeAll(async () => {
  server = http.createServer((req, res) => {
    if (req.method === 'POST') {
      let body = ''; req.on('data', (d) => { body += d; });
      req.on('end', () => { got.push({ to: req.url, ...JSON.parse(body) }); res.end('{}'); });
      return;
    }
    const js = req.url.startsWith('/pixel.js');
    res.setHeader('Content-Type', js ? 'application/javascript' : 'text/html');
    res.end(js ? fs.readFileSync(PIXEL) : PAGE);
  });
  await new Promise((ok) => server.listen(0, '127.0.0.1', ok));
  base = `http://localhost:${server.address().port}`;
});
test.afterAll(() => server.close());
test.beforeEach(async ({ page }) => { got = []; await page.goto(base + '/?utm_source=x'); await sent('/api/collect', 1); });

const of = (p) => got.filter((g) => g.to === p);
async function sent(p, n) { await expect.poll(() => of(p).length, { message: p }).toBe(n); return of(p); }

test('a page view says where and on what', async ({ page }) => {
  const [v] = of('/api/collect');
  expect(v).toMatchObject({ kind: 'pageview', site_guid: 'guid-1', url: base + '/?utm_source=x', path: '/', query: '?utm_source=x', title: 'Page', referrer: null });
  const seen = await page.evaluate(() => [screen.width, screen.height, innerWidth, innerHeight, navigator.language, Intl.DateTimeFormat().resolvedOptions().timeZone]);
  expect([v.screen_width, v.screen_height, v.viewport_width, v.viewport_height, v.language, v.timezone]).toEqual(seen);
  expect(v.bot_signals.webdriver).toBe(true);
});

test('clicks and forms become events without any markup', async ({ page }) => {
  for (const id of ['tel', 'mail', 'sms', 'out', 'own', 'plain', 'named', 'send']) await page.click('#' + id);
  const events = await sent('/api/event', 6);
  expect(events.map((e) => [e.event_type, e.metadata]).sort()).toEqual([
    ['book_tour', { value: 25.5, category: 'tours', action: 'click' }],
    ['email_click', { address: 'hi@shop.test' }],
    ['form_submit', { form: 'signup', action_url: base + '/join' }],
    ['outbound_click', { label: 'partner', href: 'https://other.test/page', host: 'other.test' }],
    ['phone_click', { number: '+13125550100' }],
    ['sms_click', { number: '+13125550100' }],
  ]);
  const [v] = of('/api/collect');
  for (const e of events) expect([e.visitor_token, e.session_token]).toEqual([v.visitor_token, v.session_token]);
});

test('behaviour is sent once, as totals and never as typed text', async ({ page }) => {
  await page.mouse.move(10, 10); await page.mouse.move(400, 300, { steps: 20 });
  await page.click('#plain'); await page.click('#field'); await page.keyboard.type('secret');
  await page.mouse.wheel(0, 1200); await page.waitForFunction(() => scrollY > 0);
  await page.waitForTimeout(500);   // the wheel scrolls on for a moment
  await page.evaluate(() => { dispatchEvent(new PageTransitionEvent('pagehide')); dispatchEvent(new PageTransitionEvent('pagehide')); });
  await page.goto('about:blank');
  const [b] = await sent('/api/behavior', 1);
  expect(b).toMatchObject({ clicks: 2, keystrokes: 6 });
  for (const k of ['scroll_depth', 'mouse_distance_px', 'time_on_page_ms', 'time_to_first_move_ms', 'time_to_first_click_ms', 'time_to_first_scroll_ms']) expect(b[k], k).toBeGreaterThan(0);
  expect(JSON.stringify(b)).not.toContain('secret');
});

// Playwright never really hides a tab, so the page is told what the browser would tell it.
const see = (page, state) => page.evaluate((s) => { Object.defineProperty(document, 'visibilityState', { value: s, configurable: true }); document.dispatchEvent(new Event('visibilitychange')); }, state);

test('what is done after coming back to the tab is added to the same page', async ({ page }) => {
  await page.click('#plain'); await see(page, 'hidden');
  const [first] = await sent('/api/behavior', 1);
  await page.waitForTimeout(1200);
  await see(page, 'visible'); await see(page, 'hidden');     // looked in, did nothing: nothing new to say
  await see(page, 'visible'); await page.click('#plain'); await page.click('#plain'); await see(page, 'hidden');
  const [, second] = await sent('/api/behavior', 2);
  expect(first.page_key).toMatch(/^[\w-]{36}$/);
  expect([second.page_key, first.clicks, second.clicks]).toEqual([first.page_key, 1, 3]);
  expect(second.time_on_page_ms).toBeGreaterThanOrEqual(first.time_on_page_ms);
  expect(second.time_on_page_ms - first.time_on_page_ms, 'the hidden 1.2 s are not counted').toBeLessThan(1100);
  expect(second.active_ms).toBeLessThanOrEqual(second.time_on_page_ms + 5);
  expect(second.load_ms).toBeGreaterThan(0);
});

test('touches count, and actions made by a script are told apart', async ({ browser }) => {
  const page = await (await browser.newContext({ hasTouch: true, viewport: { width: 390, height: 800 } })).newPage();
  got = []; await page.goto(base); await sent('/api/collect', 1);
  await page.tap('#plain'); await page.tap('#plain'); await see(page, 'hidden');
  const [hand] = await sent('/api/behavior', 1);
  expect([hand.touches, hand.clicks, hand.synthetic_events]).toEqual([2, 2, 0]);
  await see(page, 'visible'); await page.evaluate(() => { document.getElementById('plain').click(); }); await see(page, 'hidden');
  const [, script] = await sent('/api/behavior', 2);
  expect([script.touches, script.clicks, script.synthetic_events]).toEqual([2, 3, 1]);
});

test('a click after a long pause still belongs to the visit of the page', async ({ page }) => {
  const [v] = of('/api/collect');
  const age = (token) => page.evaluate((t) => { const s = JSON.parse(localStorage.getItem('statio-s')); s.ts = Date.now() - (t ? 0 : 45 * 60000); if (t) s.token = t; localStorage.setItem('statio-s', JSON.stringify(s)); }, token);
  await age(); await page.click('#tel');
  expect((await sent('/api/event', 1))[0].session_token).toBe(v.session_token);
  expect(await page.evaluate(() => JSON.parse(localStorage.getItem('statio-s')).token)).toBe(v.session_token);
  // Another tab has begun a new visit meanwhile: it is left alone.
  await age('new-visit'); await page.click('#tel');
  expect((await sent('/api/event', 2))[1].session_token).toBe(v.session_token);
  expect(await page.evaluate(() => JSON.parse(localStorage.getItem('statio-s')).token)).toBe('new-visit');
});

test('a visit ends after 30 idle minutes, the visitor stays', async ({ page }) => {
  const [first] = of('/api/collect');
  const idle = (min) => page.evaluate((m) => { const s = JSON.parse(localStorage.getItem('statio-s')); s.ts = Date.now() - m * 60000; localStorage.setItem('statio-s', JSON.stringify(s)); window.statio('pageview'); }, min);
  await idle(29); expect((await sent('/api/collect', 2))[1].session_token).toBe(first.session_token);
  await idle(31); const third = (await sent('/api/collect', 3))[2];
  expect(third.session_token).not.toBe(first.session_token);
  expect(third.visitor_token).toBe(first.visitor_token);
});
