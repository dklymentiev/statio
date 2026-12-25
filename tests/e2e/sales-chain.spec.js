// THE SALES CHAIN ACROSS DOMAINS. An ad click lands on the shop's site, the cart opens on
// another domain, the shop platform reports the order, and Statio must give the order to the visitor
// who clicked the ad. Real browser, real beacons, three host names; the browser's proxy is this
// test, so nothing leaves the machine. Run with tests/e2e/run.sh.
//
//   STOREFRONT_JS=/path/tracking.js SHOP_HOSTS=www.a.com,cart.a.com,statio.host SITE_GUID=st_x
//       walks a customer's own script instead of fixtures/storefront.js
const { test, expect } = require('@playwright/test');
const http = require('http'), fs = require('fs'), path = require('path');
const { execFileSync } = require('child_process');

const here = (f) => path.join(__dirname, f);
const [WWW, CART, STATIO] = (process.env.SHOP_HOSTS || 'www.shop.test,delivery.shop.test,statio.test').split(',');
const GUID = process.env.SITE_GUID || 'chain-guid';
const STOREFRONT = fs.readFileSync(process.env.STOREFRONT_JS || here('fixtures/storefront.js'), 'utf8').replaceAll('https://', 'http://');
const NOW = process.env.PIXEL || here('../../widget/pixel.js');   // the pixel under test
const LIVE = here('fixtures/pixel-0.17.3.js');                    // the one browsers may still have cached
const UUID = /^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/;

// The shop platform's pixel is the one we tell customers to paste, taken from the document itself.
const CUSTOM_PIXEL = fs.readFileSync(here('../../docs/integrations/shopify-custom-pixel.md'), 'utf8')
  .match(/```js\n(\/\/ Statio Custom Pixel[\s\S]*?)```/)[1]
  .replace('https://your-statio-host', `http://${STATIO}`).replace('st_xxxxxxxxxxxxxxxx', GUID);

const PAGE = `<!doctype html><title>Shop</title><body style="height:4000px"><script>window.gtag=function(){}</script>
  <script src="/tracking.js"></script><a id="next" href="/tea">Tea</a>
  <button id="checkout" onclick="window.open('http://${CART}/cart/1:1', '_blank')">Checkout</button></body>`;
const CHECKOUT = `<!doctype html><title>Checkout</title><script>window.gtag=function(){}</script><script src="/tracking.js"></script>
  <script>var subs={}; var analytics={subscribe:function(n,f){subs[n]=f}};${CUSTOM_PIXEL}
  function fire(name, order){
    var a=[]; new URLSearchParams(location.search).forEach(function(v,k){ var m=/^attributes\\[(.+)\\]$/.exec(k); if(m) a.push({key:m[1],value:v}); });
    subs[name]({data:{checkout:{attributes:a,order:order&&{id:order},totalPrice:{amount:42.98,currencyCode:'USD'},lineItems:[1]}}});
  }</script>`;

let server, port, pixel, checkouts = 0;
const blocked = [];   // what an ad blocker in the browser would stop
const DOCKER = (process.env.DOCKER || 'docker').split(' ');   // run.sh passes its own
const sql = (q) => execFileSync(DOCKER[0], [...DOCKER.slice(1), 'exec', '-i', process.env.DB_CONTAINER, 'psql', '-U', 'statio', '-d', 'statio', '-At'], { input: q }).toString().trim();
const soon = (q, want) => expect.poll(() => sql(q), { timeout: 8000, message: q }).toBe(want);

test.beforeAll(async () => {
  server = http.createServer((req, res) => {
    const url = new URL(req.url), host = url.host, p = url.pathname;
    if (blocked.includes(p)) return req.socket.destroy();
    const send = (type, body) => { res.writeHead(200, { 'Content-Type': type }); res.end(body); };
    if (p === '/tracking.js') return send('application/javascript', STOREFRONT);
    if (host === STATIO && p === '/pixel.js') return send('application/javascript', fs.readFileSync(pixel));
    if (host === STATIO) {
      return req.pipe(http.request(process.env.APP + p + url.search, { method: req.method, headers: { ...req.headers, connection: 'close' }, agent: false }, (r) => {
        res.writeHead(r.statusCode, r.headers); r.pipe(res);
        if (p === '/api/checkout') checkouts += 1;   // not on 'end': a browser may drop a beacon's answer unread
      }));
    }
    if (host === WWW) return send('text/html', PAGE);
    if (host === CART) return send('text/html', CHECKOUT);
    res.writeHead(404); res.end();
  });
  await new Promise((ok) => server.listen(0, '127.0.0.1', ok));
  port = server.address().port;
});
test.afterAll(() => server.close());
const open = async (browser) => (await browser.newContext({ proxy: { server: `http://127.0.0.1:${port}` } })).newPage();
// The limit of requests a minute from one address is cleared too: --repeat-each runs into it.
test.beforeEach(() => { blocked.length = 0; sql(`DELETE FROM statio.rate_limits; DELETE FROM statio.checkout_orders; DELETE FROM statio.pageviews; DELETE FROM statio.events; DELETE FROM statio.behavior; DELETE FROM statio.sessions; DELETE FROM statio.visitors;`); });

const storage = (page) => page.evaluate(() => ({ v: localStorage.getItem('statio-v'), s: localStorage.getItem('statio-s') }));
async function land(page, url = '/mugs?utm_source=google&utm_medium=cpc&utm_campaign=spring&gclid=click1') {
  await page.goto(`http://${WWW}${url}`);
  await expect.poll(async () => (await storage(page)).v).toMatch(UUID);
  return storage(page);
}
async function buy(page, order) {
  const before = checkouts;
  await page.evaluate(() => { gtag('event', 'add_to_cart', { value: 42.98 }); gtag('event', 'begin_checkout', { value: 42.98 }); });
  const [cart] = await Promise.all([page.context().waitForEvent('page'), page.click('#checkout')]);
  await cart.waitForFunction(() => window.subs && window.subs.checkout_completed);
  await cart.evaluate((o) => { fire('checkout_started'); fire('checkout_completed', o); fire('checkout_completed', o); }, order);
  // All three answered, or a late one would land in the next test.
  await expect.poll(() => checkouts - before, { timeout: 8000 }).toBe(3);
}

for (const [name, file] of [['this version of the pixel', NOW], ['the pixel of 0.17.3, still in browser caches', LIVE]]) {
  test(`an order goes to the visitor who clicked the ad: ${name}`, async ({ browser }) => {
    pixel = file;
    const page = await open(browser);
    const id = await land(page);
    const session = JSON.parse(id.s);
    expect(session.token).toMatch(UUID);
    expect(typeof session.ts).toBe('number');
    await soon(`SELECT concat_ws('/', v.visitor_token, s.session_token, s.ad_platform, s.utm_source, s.utm_campaign, s.click_id)
                  FROM statio.sessions s JOIN statio.visitors v ON v.id = s.visitor_id`, `${id.v}/${session.token}/google_ads/google/spring/click1`);

    // Same person, same visit on the next page.
    await page.click('#next'); await page.waitForURL('**/tea');
    await soon(`SELECT count(*) || '/' || count(DISTINCT session_id) FROM statio.pageviews`, '2/1');
    expect((await storage(page)).v).toBe(id.v);
    expect(JSON.parse((await storage(page)).s).token).toBe(session.token);

    await buy(page, 'ORDER-1');
    // Funnel events of the site itself stay on the visit that made them.
    await soon(`SELECT string_agg(e.event_type || ':' || e.event_value, ',' ORDER BY e.event_type) FROM statio.events e
                  JOIN statio.sessions s ON s.id = e.session_id WHERE s.session_token = '${session.token}'`, 'add_to_cart:42.98,checkout_start:42.98');
    expect(sql(`SELECT DISTINCT metadata->>'statio_sid' FROM statio.events WHERE metadata ? 'statio_sid'`)).toBe(session.token);
    // The order, sent twice, is one order and it is this visitor's.
    await soon(`SELECT string_agg(v.visitor_token || ':' || e.event_type || ':' || e.event_value, ',') FROM statio.events e
                  JOIN statio.sessions s ON s.id = e.session_id JOIN statio.visitors v ON v.id = s.visitor_id WHERE e.event_type = 'purchase'`, `${id.v}:purchase:42.98`);
    await soon(`SELECT string_agg(event_type || ':' || (visitor_token = '${id.v}'), ',' ORDER BY event_type) FROM statio.checkout_orders`, 'checkout_start:true,purchase:true');
    expect(sql(`SELECT count(*) FROM statio.visitors WHERE visitor_token LIKE 'ck-%'`)).toBe('0');
  });
}

// EasyPrivacy, the list behind uBlock and the blockers built into browsers, stops /api/collect.
test('with an ad blocker the order is kept, without its source', async ({ browser }) => {
  pixel = NOW; blocked.push('/api/collect');
  const page = await open(browser);
  const { v } = await land(page);
  await buy(page, 'ORDER-3');
  await soon(`SELECT string_agg((v.visitor_token LIKE 'ck-%') || ':' || e.event_value, ',') FROM statio.events e JOIN statio.sessions s ON s.id = e.session_id
                JOIN statio.visitors v ON v.id = s.visitor_id WHERE e.event_type = 'purchase'`, 'true:42.98');
  expect(sql(`SELECT count(*) FROM statio.visitors WHERE visitor_token = '${v}'`)).toBe('0');
});

test('a visit that began with the old pixel goes on with the new one', async ({ browser }) => {
  const page = await open(browser);
  pixel = LIVE;
  const before = await land(page);
  await soon('SELECT count(*) FROM statio.pageviews', '1');
  pixel = NOW;
  const after = await land(page, '/tea');
  expect(after.v).toBe(before.v);
  expect(JSON.parse(after.s).token).toBe(JSON.parse(before.s).token);
  await buy(page, 'ORDER-2');
  await soon(`SELECT v.visitor_token FROM statio.events e JOIN statio.sessions s ON s.id = e.session_id
                JOIN statio.visitors v ON v.id = s.visitor_id WHERE e.event_type = 'purchase'`, before.v);
  await soon(`SELECT count(*) FROM statio.sessions WHERE session_token = '${JSON.parse(before.s).token}'`, '1');
});

test('leaving the page reports behaviour to the same visit', async ({ browser }) => {
  pixel = NOW;
  const page = await open(browser);
  const { s } = await land(page);
  await soon('SELECT count(*) FROM statio.pageviews', '1');
  await page.mouse.move(50, 50); await page.mouse.move(300, 200, { steps: 15 }); await page.mouse.wheel(0, 1500);
  await page.waitForFunction(() => window.scrollY > 0);
  await page.goto('about:blank');
  await soon(`SELECT count(*) || ':' || bool_and(b.scroll_depth > 0 AND b.mouse_distance_px > 0 AND b.engaged_time_ms > 0 AND b.load_ms > 0) FROM statio.behavior b
                JOIN statio.sessions s ON s.id = b.session_id WHERE s.session_token = '${JSON.parse(s).token}'`, '1:true');
  // Beacons that land at the same moment do not make two rows.
  const body = (clicks) => JSON.stringify({ site_guid: GUID, session_token: JSON.parse(s).token, page_key: 'race', clicks });
  await Promise.all([1, 2, 3, 4, 5, 6, 7, 8].map((n) => fetch(process.env.APP + '/api/behavior', { method: 'POST', body: body(n) })));
  expect(sql(`SELECT count(*) || ':' || max(clicks) FROM statio.behavior WHERE page_key = 'race'`)).toBe('1:8');
});
