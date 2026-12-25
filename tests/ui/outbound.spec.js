const { test, expect } = require('@playwright/test'), world = require('./world'), faults = require('./faults')
let w, errors
test.beforeEach(async ({ page }) => { w = await world(); errors = []; page.on('pageerror', e => errors.push(e.message)); await page.emulateMedia({ colorScheme: 'light', reducedMotion: 'reduce' }) })
test.afterEach(async () => { await w.stop(); expect(errors).toEqual([]) })
const open = async page => { await page.goto(w.url + '#shop/outbound'); await page.locator('.st-outbound').waitFor() }

test('the sum, a site with its links and pages, and the rest that is not shown', async ({ page }) => {
  await open(page); await expect(page.locator('.st-sum')).toHaveText('48 people left by a link, 12% of all, 90 clicks. Before: 30 people.')
  await page.locator('.st-outbound button[aria-expanded]').first().click(); const inside = page.locator('.st-outbound .is-sub:visible'); await expect(inside).toHaveCount(13); await expect(inside.nth(10)).toHaveText('2 more links'); await expect(inside.nth(12)).toContainText('from No page known')
})
test('one is one person and one visit, not one people', async ({ page }) => {
  await open(page); const src = await page.locator('script[type=module]').getAttribute('src')
  expect(await page.evaluate(async src => { const { word } = await import(new URL('ui.js', new URL(src, location.href)).href); return [word(1, 'visit'), word(0, 'visit'), word(2, 'visit'), word(1, 'person', 'people'), word(7, 'person', 'people')] }, src)).toEqual(['visit', 'visits', 'visits', 'person', 'people'])
})
test('from an open site to a page, and Back returns to it open', async ({ page }) => {
  await open(page); await page.locator('.st-outbound button[aria-expanded]').first().click(); await page.locator('.is-sub a').first().click(); await expect(page.locator('h1')).toHaveText('/')
  await page.goBack(); await expect(page.locator('h1')).toHaveText('Outbound'); await expect(page.locator('.st-outbound .is-sub:visible')).toHaveCount(13)
})
for (const width of [1360, 1000, 390]) test(`an open site holds together at ${width}`, async ({ page }) => { await page.setViewportSize({ width, height: 850 }); await open(page); await page.locator('.st-outbound button[aria-expanded]').first().click(); expect(await page.evaluate(faults)).toEqual([]) })
test('on a phone a page that is under More lights More', async ({ page }) => { await page.setViewportSize({ width: 390, height: 850 }); await open(page); await expect(page.locator('#tabs button')).toHaveClass(/is-on/); await page.locator('#tabs a').nth(3).click(); await expect(page.locator('h1')).toHaveText('Results'); await expect(page.locator('#tabs button')).not.toHaveClass(/is-on/) })
