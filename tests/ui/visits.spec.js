const { test, expect } = require('@playwright/test'), world = require('./world')
let w, errors
test.beforeEach(async ({ page }) => { w = await world(); errors = []; page.on('pageerror', e => errors.push(e.message)); await page.emulateMedia({ colorScheme: 'light', reducedMotion: 'reduce' }) })
test.afterEach(async () => { await w.stop(); expect(errors).toEqual([]) })
const open = async page => { await page.goto(w.url + '#shop/visits'); await page.locator('.st-list tbody a').first().waitFor() }
const next = page => page.getByRole('button', { name: 'Next page' }), count = page => page.locator('.sn-pager__n')

test('the rows come from the server a page at a time, and the focus stays on the button', async ({ page }) => {
  await open(page); await expect(count(page)).toHaveText('1-25 of 400'); w.slow(300); const high = () => page.locator('.st-list').evaluate(e => e.offsetHeight), was = await high()
  await next(page).click(); await expect(page.locator('.st-list table')).toHaveAttribute('aria-busy', 'true'); await expect(page.locator('.st-list tbody a')).toHaveCount(25); expect(await high()).toBe(was)
  await expect(count(page)).toHaveText('26-50 of 400'); await expect(page.locator('.st-list tbody a').first()).toHaveAttribute('href', '#shop/visits/1025'); await expect(next(page)).toBeFocused(); expect(await high()).toBe(was)
})
test('the card is as high while another kind of visits is loading', async ({ page }) => {
  await open(page); w.slow(400); const high = () => page.locator('.st-list').evaluate(e => e.offsetHeight), was = await high(); await page.getByRole('button', { name: /^Automation/ }).click(); await expect(page.locator('.st-list tbody tr')).toHaveCount(0); expect(await high()).toBe(was); await expect(count(page)).toHaveText('1-7 of 7'); expect(await high()).toBe(was)
})
test('a page of rows that did not come can be asked for again', async ({ page }) => {
  await open(page); w.fail('visitList'); await next(page).click(); await expect(page.locator('.st-list')).toContainText('Could not load this.'); w.fail(null)
  await page.getByRole('button', { name: 'Try again' }).click(); await expect(count(page)).toHaveText('26-50 of 400')
})
test('Back from a visit returns to the same kind, rows and place', async ({ page }) => {
  await open(page); await page.getByRole('button', { name: /^Unclear/ }).click(); await expect(count(page)).toHaveText('1-25 of 60'); await next(page).click(); await expect(count(page)).toHaveText('26-50 of 60')
  const it = page.locator('.st-list tbody a').nth(20); await it.scrollIntoViewIfNeeded(); const y = await page.evaluate(() => scrollY); await it.click(); await expect(page.locator('h1')).toHaveText('Visit 1045'); await page.locator('.st-back').click()
  await expect(count(page)).toHaveText('26-50 of 60'); await expect(page.locator('.st-tools .is-on')).toContainText('Unclear'); await expect.poll(async () => Math.abs(await page.evaluate(() => scrollY) - y)).toBeLessThan(10)
})
test('a visit says where it was opened from and goes back there', async ({ page }) => {
  await page.goto(w.url + '#shop/results'); await page.locator('.st-feed a').first().click(); await expect(page.locator('.st-back')).toHaveText('Back to Results'); await page.locator('.st-back').click(); await expect(page.locator('h1')).toHaveText('Results')
  await page.goto('about:blank'); await page.goto(w.url + '#shop/visits/1000'); await expect(page.locator('.st-back')).toHaveText('All visits'); await page.locator('.st-back').click(); await expect(page.locator('h1')).toHaveText('Visits')
})
test('the steps stand in their order, an event under its page', async ({ page }) => {
  await page.goto(w.url + '#shop/visits/1000'); const rows = page.locator('.st-steps tbody tr:visible'); await expect(rows.nth(0)).toContainText('A rather long title'); await expect(rows.nth(1)).toContainText('Added to cart, $49.5'); await expect(rows.nth(2)).toContainText('Form submit'); await expect(rows.nth(3)).toContainText('/a-rather-long-address-of-a-page-1')
  await expect(page.locator('.st-sub')).toContainText('Person: clicked, scrolled, touched or typed; has bought something.'); await expect(count(page).first()).toHaveText('1-10 of 15')
})
test('a visit that is not there says so', async ({ page }) => { await page.goto(w.url + '#shop/visits/404'); await expect(page.locator('.st-sub')).toHaveText('There is no such visit on this site.'); await expect(page.locator('.st-back')).toBeVisible() })
test('the list speaks of visits, not of people compared', async ({ page }) => { await open(page); await expect(page.locator('.st-sub')).toHaveText('Last 30 days. Every visit on its own, press one to open it.') })
