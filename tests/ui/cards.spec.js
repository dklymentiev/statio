const { test, expect } = require('@playwright/test'), world = require('./world')
let w, errors
test.beforeEach(async ({ page }) => { w = await world(); errors = []; page.on('pageerror', e => errors.push(e.message)); await page.emulateMedia({ colorScheme: 'light', reducedMotion: 'reduce' }) })
test.afterEach(async () => { await w.stop(); expect(errors).toEqual([]) })
const settled = async page => { await page.locator('.st-onoff').waitFor(); await page.waitForFunction(() => !document.querySelector('.is-waiting')) }
const cards = page => page.locator('.st-cols > section').evaluateAll(l => l.map(c => c.dataset.id.replace('overview:', '')))

test('a card is dragged to another place, and the account remembers it for every site', async ({ page }) => {
  await page.setViewportSize({ width: 1360, height: 850 }); await page.goto(w.url + '#shop'); await settled(page)
  const usual = await cards(page), from = await page.getByRole('button', { name: 'Move Day by day' }).boundingBox()
  await page.mouse.move(from.x + 10, from.y + 10); await page.mouse.down(); await page.mouse.move(from.x + 10, from.y + 30, { steps: 4 })
  const to = await page.locator('[data-id="overview:Recent visits"]').boundingBox()
  await page.mouse.move(to.x + 200, to.y + to.height - 4, { steps: 8 }); await page.mouse.up()
  const now = await cards(page)
  expect(now.indexOf('Day by day')).toBe(now.indexOf('Recent visits') + 1)
  await expect.poll(() => w.tell().order?.overview?.length).toBe(9)
  await page.goto('about:blank'); await page.goto(w.url + '#quiet'); await settled(page)
  expect(await cards(page)).toEqual(now)
  await page.locator('#usual').click()
  expect(await cards(page)).toEqual(usual)
  await page.locator('.sn-toast button').click()
  expect(await cards(page)).toEqual(now)
})

test('Back from another page returns to the same rows of a table', async ({ page }) => {
  await page.setViewportSize({ width: 1360, height: 850 }); await page.goto(w.url + '#shop'); await settled(page)
  const visits = page.locator('[data-id="overview:Recent visits"]')
  await visits.getByRole('button', { name: 'Next page' }).click(); await visits.locator('a').nth(3).click()
  await expect(page.locator('h1')).toHaveText('Visit 1013')
  await page.goBack(); await settled(page)
  await expect(visits.locator('.sn-pager__n')).toHaveText('11-20 of 30'); await expect(visits.locator('a').nth(3)).toBeInViewport()
  await page.getByRole('button', { name: '7 days' }).click(); await expect(page.locator('.st-sub')).toContainText('Last 7 days'); await settled(page)
  await expect(visits.locator('.sn-pager__n')).toHaveText('1-10 of 30')
})

test('Escape puts a dragged card back', async ({ page }) => {
  await page.setViewportSize({ width: 1360, height: 850 }); await page.goto(w.url + '#shop'); await settled(page)
  const usual = await cards(page), from = await page.getByRole('button', { name: 'Move Day by day' }).boundingBox()
  await page.mouse.move(from.x + 10, from.y + 10); await page.mouse.down(); await page.mouse.move(from.x + 10, from.y + 120, { steps: 6 })
  await page.keyboard.press('Escape'); await page.mouse.up()
  expect(await cards(page)).toEqual(usual)
  expect(w.tell().order).toBeUndefined()
})

test('a card that is switched off waits in Inactive, and asks the server for nothing', async ({ page }) => {
  await page.goto(w.url + '#shop'); await settled(page)
  await page.getByRole('switch', { name: 'Show Countries' }).click()
  await expect(page.locator('[data-id="overview:Countries"]')).toHaveCount(0)
  await expect.poll(() => w.tell().cards).toEqual({ 'overview:Countries': false })
  w.asked.length = 0
  await page.goto('about:blank'); await page.goto(w.url + '#shop'); await settled(page)
  expect(w.asked.filter(a => a.startsWith('countries'))).toEqual([])
  await page.getByRole('button', { name: 'Inactive 1' }).click()
  await page.getByRole('switch', { name: 'Show Countries' }).click()
  await page.getByRole('button', { name: 'Active 9' }).click()
  await expect(page.locator('[data-id="overview:Countries"]')).toBeVisible()
})

test('the site and the period come back on the next visit; Back returns to the site before', async ({ page }) => {
  await page.goto(w.url); await page.locator('.st-sites').waitFor()
  await page.locator('#site').click(); await page.locator('.st-menu').getByText('shop.example', { exact: true }).click(); await settled(page)
  await page.getByRole('button', { name: '180 days' }).click(); await expect(page.locator('.st-sub')).toContainText('Last 180 days'); await settled(page)
  await expect(page.locator('[data-id="overview:Day by day"] h2')).toHaveText('Week by week')
  await expect.poll(() => [w.tell().site, w.tell().period]).toEqual(['shop', '180d'])
  await page.goBack(); await expect(page.locator('h1')).toHaveText('All sites'); await expect(page.locator('#site')).toHaveText('All sites')
  await page.goForward(); await settled(page); await expect(page.locator('#site')).toHaveText('shop.example')
})

test('every report is asked for the chosen site only', async ({ page }) => {
  await page.goto(w.url + '#shop'); await settled(page)
  expect(w.asked.length).toBeGreaterThan(6)
  expect(w.asked.filter(a => !a.includes('|shop|30d'))).toEqual([])
  expect(new Set(w.asked).size, 'nothing is asked twice').toBe(w.asked.length)
})

test('all time has nothing to compare with and does not pretend to', async ({ page }) => {
  await page.goto(w.url + '#shop'); await settled(page)
  await page.getByRole('button', { name: 'All time' }).click(); await expect(page.locator('.st-sub')).toContainText('since December 19, 2026'); await settled(page)
  await expect(page.locator('.st-kpi .st-delta').first()).toHaveText('n/a')
  await expect(page.locator('.st-legend span')).toHaveCount(1)
  await expect(page.getByText('no whole period before this one')).toBeVisible()
})

test('the page waits for no other server', async ({ page }) => {
  const asked = []; page.on('request', r => asked.push(new URL(r.url()).host)); await page.goto(w.url + '#shop'); await settled(page); await page.goto(new URL('/sites/shop', w.url).href); await page.locator("#site svg").first().waitFor()
  expect([...new Set(asked)]).toEqual([new URL(w.url).host]); expect(await page.evaluate(() => document.fonts.check('14px Inter'))).toBe(true)
})
test('a line stops where the measuring stops, and says when it began', async ({ page }) => {
  await page.goto(w.url + '#shop'); await settled(page)
  await page.getByRole('button', { name: 'Today' }).click(); await expect(page.locator('.st-sub')).toContainText('Today against'); await settled(page)
  const ends = () => page.locator('.st-chart polyline').evaluateAll(l => l.map(x => x.getAttribute('points').split(' ').length))
  await expect.poll(ends, 'both lines end with the present hour').toEqual([15, 15])
  await expect(page.locator('[data-id="overview:Top pages"] th').last()).toHaveText('Hour by hour')
  await page.goto('about:blank'); await page.goto(w.url + '#quiet'); await settled(page)
  await expect(page.locator('.st-sub')).toContainText('Today, measured since December 24, 2026')
})

test('a report that fails says so and loads on the second try; the others stay', async ({ page }) => {
  w.fail('countries'); await page.goto(w.url + '#shop'); const again = page.getByRole('button', { name: 'Try again' })
  await expect(again).toHaveCount(1); await expect(page.locator('#whole')).toBeVisible()
  w.fail(null); await again.click(); await expect(page.getByText('United States')).toBeVisible()
})

test('when the first report fails the page can be tried again', async ({ page }) => {
  w.fail('overview'); await page.goto(w.url + '#shop'); await expect(page.getByRole('button', { name: 'Try again' })).toBeVisible()
  w.fail(null); await page.getByRole('button', { name: 'Try again' }).click(); await settled(page); await expect(page.locator('.st-kpi').first()).toBeVisible()
})

test('a session that has ended leads to the sign-in page', async ({ page }) => {
  await page.goto(w.url + '#shop'); await settled(page); w.signOut()
  await page.getByRole('button', { name: '7 days' }).click(); await expect(page.locator('h1')).toHaveText('Sign in to Statio')
})

for (const width of [1360, 390]) for (const site of ['all', 'shop']) test(`nothing jumps when the period changes: ${site}, ${width}`, async ({ page }) => {
  // Where every figure, card, table and column stands. "All time" has nothing to compare with, "7 days" has.
  const places = () => page.evaluate(() => [...document.querySelectorAll('.st-head, .st-sub, .st-kpi, .st-chart, .st-table thead, .st-cols > section, .st-sites th')].filter(e => e.offsetWidth && !e.closest('details')).map(e => { const r = e.getBoundingClientRect(); return [e.dataset.id || e.className || e.textContent, Math.round(r.left), Math.round(r.top + scrollY)].join(' ') }))
  const choose = async (key, words) => { if (width === 390) await page.locator('.st-period').selectOption(key); else await page.locator('.st-head .sn-seg').getByRole('button', { name: words }).click(); await expect(page.locator('.st-sub')).toContainText(key === 'all' ? 'All time' : 'Last ' + words) }
  // On a phone the cards stand in one column, and "What changed" is as long as what there is to say.
  const above = l => width === 390 && site === 'shop' ? l.slice(0, l.findIndex(p => p.startsWith('overview:What changed')) + 1) : l
  const calm = async () => { await page.locator(site === 'all' ? '.st-sites' : '.st-onoff').waitFor(); await page.waitForFunction(() => !document.querySelector('.is-waiting')) }
  await page.setViewportSize({ width, height: 850 }); await page.goto(w.url + '#' + site); await calm()
  await choose('7d', '7 days'); await calm()
  const before = await places()
  w.slow(400); await choose('all', 'All time')
  if (site === 'shop') { await expect(page.locator('.st-part.is-waiting').first()).toBeAttached(); const now = await places(); expect(above(now).filter(p => p.startsWith('overview:')), 'while the cards load').toEqual(above(before).filter(p => p.startsWith('overview:'))) }
  await calm()
  expect(above(await places()), 'when they are in').toEqual(above(before))
})

test('a press on a figure puts the sites in its order', async ({ page }) => {
  await page.goto(w.url + '#all'); const first = page.locator('.st-sites tbody tr').first(); await expect(first).toContainText('shop.example')
  await page.getByRole('button', { name: 'Contacts' }).click(); await expect(first).toContainText('a-quiet-site')
  await page.getByRole('button', { name: 'People' }).click(); await expect(first).toContainText('shop.example')
})

for (const theme of ['light', 'dark', 'blue']) test(`what can be pressed is seen under the mouse, ${theme}`, async ({ page }) => {
  await page.addInitScript(t => { if (location.protocol !== 'about:') localStorage.setItem('statio-theme', t) }, theme); await page.emulateMedia({ reducedMotion: 'reduce' }); await page.setViewportSize({ width: 1360, height: 850 })
  // How far the shade under the mouse is from the one without it, out of 255, as it is painted.
  const shade = async at => { const b = await at.boundingBox(), png = await page.screenshot({ clip: { x: b.x + 5, y: b.y + b.height / 2, width: 2, height: 2 } }); return page.evaluate(async d => { const i = new Image(); i.src = 'data:image/png;base64,' + d; await i.decode(); const c = document.createElement('canvas').getContext('2d'); c.drawImage(i, 0, 0); return c.getImageData(0, 0, 1, 1).data[1] }, png.toString('base64')) }
  for (const [open, sel] of [['#all', '.st-kpi:not(.is-on)'], ['#all', '.st-sites tbody tr'], ['#shop', '.st-kpi:not(.is-on)'], ['#shop', 'a.sn-row'], ['#shop', '.st-visits tbody tr']]) {
    await page.goto('about:blank'); await page.goto(w.url + open); const it = page.locator(sel).first(); await it.scrollIntoViewIfNeeded(); await page.waitForFunction(() => !document.querySelector('.is-waiting')); await it.scrollIntoViewIfNeeded()
    await page.mouse.move(0, 0); const off = await shade(it); await it.hover(); await page.waitForTimeout(250)
    expect(Math.abs(await shade(it) - off), sel).toBeGreaterThanOrEqual(8)
  }
})

test('back from a page: the same search, order, rows and place in the list', async ({ page }) => {
  await page.setViewportSize({ width: 1360, height: 850 }); await page.goto(w.url + '#shop/pages'); const list = page.locator('.st-pages'); await list.locator('a').first().waitFor()
  await page.getByRole('button', { name: 'Falling' }).click(); await page.getByRole('searchbox').fill('a-rather')
  await list.getByRole('button', { name: 'Next page' }).click(); const it = list.locator('a').nth(6), name = await it.textContent(); await it.scrollIntoViewIfNeeded()
  const y = await page.evaluate(() => scrollY)
  for (const way of ['link', 'browser']) {
    await it.click(); await expect(page.locator('h1')).toHaveText(name); await expect(page.locator('.st-back')).toBeVisible(); expect(await page.evaluate(() => scrollY)).toBe(0)
    if (way === 'link') await page.locator('.st-back').click(); else await page.goBack()
    await expect(page.locator('h1')).toHaveText('Pages'); await expect(page.getByRole('searchbox')).toHaveValue('a-rather'); await expect(page.locator('.st-tools .is-on')).toHaveText('Falling')
    await expect(list.locator('.sn-pager__n')).toHaveText('26-36 of 36'); await expect(it).toHaveText(name); await expect.poll(async () => Math.abs(await page.evaluate(() => scrollY) - y)).toBeLessThan(10)
  }
})

test('a page opened by its own link goes to the list, not out of the admin', async ({ page }) => {
  await page.goto(w.url + '#shop/pages/%2F'); await page.locator('#way').waitFor(); await page.locator('.st-back').click()
  await expect(page.locator('h1')).toHaveText('Pages'); expect(w.asked.filter(a => a.startsWith('flow')).length).toBe(1)
})

test('while a period loads the line runs and the figures stay; those of another site do not', async ({ page }) => {
  await page.setViewportSize({ width: 1360, height: 850 }); await page.goto(w.url + '#shop'); await settled(page)
  const line = () => page.evaluate(() => Number(getComputedStyle(document.body, '::before').opacity)), pages = page.locator('[data-id="overview:Top pages"]')
  await expect.poll(line).toBe(0)
  w.slow(1500); await page.getByRole('button', { name: '7 days' }).click()
  await expect(page.locator('.st-head .is-on')).toHaveText('7 days'); await expect(page.locator('.st-sub')).toContainText('Last 7 days')
  await expect.poll(line).toBe(1); await expect(pages.locator('tbody tr')).toHaveCount(10); expect(await page.evaluate(() => getComputedStyle(document.getElementById('page')).opacity)).toBe('1')
  await settled(page); await expect.poll(line).toBe(0)
  await page.locator('#site').click(); await page.locator('.st-menu').getByText('a-quiet-site').click()
  await expect(page.locator('.st-sub')).toContainText('measured since'); await expect(pages.locator('tbody a')).toHaveCount(0)
})

test('a page nobody opens any more is the first among the falling, and not among the seen', async ({ page }) => {
  await page.goto(w.url + '#shop/pages'); const list = page.locator('.st-pages'); await expect(list.locator('.sn-pager__n')).toHaveText('1-25 of 37')
  await page.getByRole('button', { name: 'Falling' }).click(); await expect(list.locator('a').first()).toHaveText('/forgotten')
})

test('a card with nothing to show has bars that shine, a card with old figures has the light over them', async ({ page }) => {
  await page.emulateMedia({ reducedMotion: 'no-preference' }); await page.setViewportSize({ width: 1360, height: 850 }); w.slow(1200); await page.goto(w.url + '#shop')
  const card = page.locator('[data-id="overview:Top pages"]'), light = s => card.locator(s).first().evaluate(e => getComputedStyle(e, '::after').animationName)
  await expect(card.locator('.st-bone').first()).toBeAttached()
  expect(await card.locator('.st-bone i').first().evaluate(e => getComputedStyle(e).animationName)).toBe('st-shine'); expect(await light('.st-part'), 'the card itself stands still').toBe('none')
  await settled(page); await expect(page.locator('.st-bone')).toHaveCount(0); expect(await light('.sn-group')).toBe('none')
  await page.getByRole('button', { name: '7 days' }).click(); await expect(page.locator('.st-sub')).toContainText('Last 7 days')
  expect(await light('.sn-group')).toBe('st-shine'); await expect(card.locator('.st-bone')).toHaveCount(0); await expect(card.locator('tbody tr')).toHaveCount(10)
})

for (const width of [1360, 1000, 390]) for (const [open, ready] of [['#shop', '.st-onoff'], ['#all', '.st-sites'], ['#shop/pages', '.st-pages'], ['#shop/sources', '.st-tagged'], ['#shop/results', '.st-feed'], ['#shop/outbound', '.st-outbound'], ['#shop/visits', '.st-list'], ['#shop/traffic', '[data-keep="traffic:longest"]'], ['#shop/pages/%2F', '#way']]) test(`a site seen before loads into cards of their final height: ${open}, ${width}`, async ({ page }) => {
  const places = () => page.evaluate(() => [...document.querySelectorAll('[data-keep]')].map(e => { const r = e.getBoundingClientRect(); return { id: e.dataset.keep, top: r.top + scrollY, height: r.height } }))
  await page.setViewportSize({ width, height: 850 }); await page.goto(w.url + open); await page.locator(ready).waitFor(); await page.waitForFunction(() => !document.querySelector('.is-waiting')); await page.evaluate(() => document.fonts.ready)
  const last = await places(); await page.goto('about:blank')
  w.slow(500, true); await page.goto(w.url + open)
  const stages = []; await page.locator('.st-bones').first().waitFor(); stages.push(await places())
  if (open === '#shop') { await expect(page.locator('.st-kpi').first()).toBeVisible(); expect(await page.locator('.st-bones').count()).toBeGreaterThan(0); stages.push(await places()) }
  await page.locator(ready).waitFor(); await page.waitForFunction(() => !document.querySelector('.is-waiting')); stages.push(await places())
  for (const now of stages) { expect(now.map(p => p.id)).toEqual(last.map(p => p.id)); now.forEach((p, i) => { expect(Math.abs(p.top - last[i].top), p.id + ' stands still').toBeLessThan(2); expect(Math.abs(p.height - last[i].height), p.id + ' keeps its height').toBeLessThan(2) }) }
})

test('from the first moment every card is in its place and shines in step with the others', async ({ page }) => {
  await page.emulateMedia({ reducedMotion: 'no-preference' }); w.slow(900, true); await page.goto(w.url + '#shop'); await page.locator('.st-bones').first().waitFor()
  const light = () => page.evaluate(() => { const all = [...document.querySelectorAll('.st-cols > section')], at = all.map(c => { const i = c.querySelector('.st-bone i'); return i && parseFloat(getComputedStyle(i).backgroundPositionX) }); return { cards: all.length, dark: at.filter(x => x == null || isNaN(x)).length, spread: Math.max(...at) - Math.min(...at) } })
  expect(await light()).toEqual({ cards: 9, dark: 0, spread: expect.any(Number) }); expect((await light()).spread).toBeLessThan(5)
})

test('the heights are remembered for each period of a site', async ({ page }) => {
  await page.setViewportSize({ width: 1360, height: 850 }); await page.goto(w.url + '#shop'); await settled(page)
  const tall = () => page.locator('[data-keep="overview:Day by day"]').evaluate(e => e.getBoundingClientRect().height), month = await tall()
  await page.evaluate(() => { const s = JSON.parse(localStorage.getItem('statio-heights') || '{}'); s['shop|0'] = { 'overview:Day by day': [700, 0] }; s['shop|0|30d'] = { 'overview:Day by day': [500, 0] }; localStorage.setItem('statio-heights', JSON.stringify(s)) })
  const kept = await page.evaluate(() => localStorage.getItem('statio-heights')); expect(month).toBeGreaterThan(300)
  await page.addInitScript(k => { if (location.protocol === 'http:' && !sessionStorage.once) { sessionStorage.once = 1; localStorage.setItem('statio-heights', k) } }, kept)
  w.slow(800, true); await page.goto('about:blank'); await page.goto(w.url + '#shop'); await page.locator('.st-bones').first().waitFor(); expect(Math.round(await tall())).toBe(500)
})

const still = page => page.waitForFunction(() => document.querySelector('[data-keep]') && !document.querySelector('.is-waiting'))
// The rule: a card is as high as the number of rows chosen for it, on a full day, on a quiet one, and while it loads.
for (const width of [1360, 1000, 390]) for (const open of ['#shop', '#shop/pages', '#shop/sources', '#shop/results', '#shop/outbound', '#shop/visits', '#shop/traffic']) test(`the cards have one height in every period, at the first loading too: ${open}, ${width}`, async ({ page }) => {
  const places = () => page.evaluate(() => [...document.querySelectorAll('[data-keep]')].map(e => { const r = e.getBoundingClientRect(); return [e.dataset.keep, r.top + scrollY, r.height] }))
  const same = (a, b, when) => { expect(a.map(p => p[0])).toEqual(b.map(p => p[0])); a.forEach((p, i) => { expect(Math.abs(p[2] - b[i][2]), `${p[0]} keeps its height, ${when}: ${b[i][2]} and ${p[2]}`).toBeLessThan(3) }) }
  const TABLES = /pages$|Top|Channels|Recent|Countries|row$|sources:|results:(did|channels|events|feed)|outbound:|visits:|traffic:(who|networks|why|signs|bots|longest)/, tables = l => l.filter(p => TABLES.test(p[0]))
  await page.setViewportSize({ width, height: 850 }); w.slow(400, true); await page.goto(w.url + open); await page.locator('.st-bones').first().waitFor(); await page.evaluate(() => document.fonts.ready); const first = await places()
  await still(page); const full = await places(); expect(tables(full).length).toBeGreaterThan(0); same(tables(first), tables(full), 'before the first figures'); w.slow(0)
  if (width > 760) await page.getByRole('button', { name: 'Today' }).click(); else await page.locator('.st-period').selectOption('today')
  await expect(page.locator('.st-sub')).toContainText('Today'); await still(page); same(await places(), full, 'on a quiet day')
})
test('a table takes the rows that are chosen, and says when there is nothing', async ({ page }) => {
  await page.goto(w.url + '#shop/sources'); const tags = page.locator('.st-tagged'), high = () => tags.locator('.st-table').evaluate(e => e.offsetHeight); await tags.locator('tbody tr').first().waitFor()
  const ten = await high(); await tags.locator('select').selectOption('25'); const more = await high(); expect(Math.abs(more - ten - 15 * 37)).toBeLessThan(3)
  await page.locator('.sn-seg').getByRole('button', { name: 'Today' }).click(); await expect(page.locator('.st-sub')).toContainText('Today'); await still(page); expect(Math.abs(await high() - more)).toBeLessThan(3)
  await page.goto(w.url + '#quiet/sources'); await expect(tags.locator('.st-none')).toHaveText('Nobody came by a link with UTM tags in this period.'); await expect(tags.locator('.sn-pager__n')).toHaveText('None'); expect(Math.abs(await high() - more)).toBeLessThan(3)
})
