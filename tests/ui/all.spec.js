// All sites together: every item of the menu is a report of its own, not the list of sites under another name.
const { test, expect } = require('@playwright/test'), world = require('./world')
let w
test.beforeEach(async () => { w = await world() })
test.afterEach(async () => { await w.stop() })
const settled = page => page.waitForFunction(() => document.querySelector('#page h1') && !document.querySelector('.is-waiting'))

for (const width of [1360, 390]) test(`with all sites chosen each item of the menu opens its own report, ${width}`, async ({ page }) => {
  await page.setViewportSize({ width, height: 850 })
  await page.goto(w.url + '#all')
  await settled(page)
  const links = await page.evaluate(() => [...new Set([...document.querySelectorAll('#nav a, #nav2 a, #tabs a')].map(a => a.getAttribute('href')).filter(h => h.startsWith('#')))])
  expect(links).toEqual(['#all', '#all/pages', '#all/sources', '#all/results', '#all/outbound', '#all/visits', '#all/traffic', '#all/leads'])
  const seen = new Map()
  for (const link of links) {
    await page.evaluate(h => { location.hash = h }, link)
    await page.waitForFunction(h => document.querySelector('#nav a[aria-current], #nav2 a[aria-current]')?.getAttribute('href') === h, link)
    await settled(page)
    // The name of the report and the period say nothing: the body must differ.
    const body = await page.evaluate(() => { const c = document.querySelector('#page').cloneNode(true); c.querySelector('.st-head').remove(); return c.textContent })
    for (const [other, text] of seen) expect(body === text, `${link} is the same page as ${other}`).toBe(false)
    seen.set(link, body)
    expect(await page.locator('.st-sites').count(), link).toBe(link === '#all' ? 1 : 0)
  }
  expect(w.asked.filter(a => !a.includes('|all|'))).toEqual([])
})

test('a page of all sites is named by its host and opens on it, and Back returns', async ({ page }) => {
  await page.goto(w.url + '#all/pages')
  await settled(page)
  await expect(page.locator('.st-pages tbody a').first()).toHaveText('/shop.example')
  await page.locator('.st-pages tbody a').first().click()
  await expect(page.locator('h1')).toHaveText('shop.example/')
  await expect(page.locator('.st-open')).toHaveAttribute('href', 'https://shop.example/')
  await page.goBack()
  await expect(page.locator('h1')).toHaveText('Pages')
})

test('a visit opens from the list of all sites, and an event says its site', async ({ page }) => {
  await page.goto(w.url + '#all/visits')
  await settled(page)
  await page.locator('.st-visits tbody a').first().click()
  await expect(page.locator('h1')).toHaveText('Visit 1000')
  await page.locator('.st-back').click()
  await expect(page.locator('h1')).toHaveText('Visits')
  await page.goto(w.url + '#all/results')
  await expect(page.locator('.st-feed tbody tr').first()).toContainText('shop.example')
})

test('who is a guest of some of the sites is told that they are not counted', async ({ page }) => {
  await w.stop()
  w = await world([{ id: 'shop', domain: 'shop.example' }, { id: 'theirs', domain: 'theirs.example', guest: true }])
  await page.goto(w.url + '#all/pages')
  await expect(page.locator('.st-sub')).toContainText('Sites you are a guest of are not counted here.')
  await page.goto(w.url + '#all')
  await expect(page.locator('h1')).toHaveText('All sites')
  await expect(page.locator('.st-sub')).not.toContainText('guest')
})

/** Anybody can send a page view with an address of another site; the report must not lead there. */
test('a page that names another site has no link to it', async ({ page }) => {
  const at = async name => { await page.goto('about:blank'); await page.goto(w.url + '#shop/pages/' + encodeURIComponent(name)); await settled(page); return page.locator('.st-open').count() }
  expect([await at('/'), await at('evil.example/login')]).toEqual([1, 0])
})
