const { test, expect } = require('@playwright/test'), world = require('./world')
let w, errors
test.beforeEach(async ({ page }) => { w = await world(); errors = []; page.on('pageerror', e => errors.push(e.message)); await page.emulateMedia({ colorScheme: 'light', reducedMotion: 'reduce' }) })
test.afterEach(async () => { await w.stop(); expect(errors).toEqual([]) })
const open = async (page, site = 'shop') => { await page.goto(w.url + `#${site}/leads`); await page.locator('.st-leads tbody a').first().waitFor() }
const count = page => page.locator('.sn-pager__n'), rows = page => page.locator('.st-leads tbody tr')

test('a lead shows its name, what was written, and only once how to answer', async ({ page }) => {
  await open(page); await expect(rows(page).nth(0)).toContainText('Ann Example'); await expect(rows(page).nth(0)).toContainText('ann0@example.com'); await expect(rows(page).nth(0)).toContainText('Hello, I would like')
  await expect(rows(page).nth(1).locator('td').first()).toContainText('ann1@example.com'); expect((await rows(page).nth(1).innerText()).match(/ann1@example/g).length).toBe(1); await expect(rows(page).nth(2)).toContainText('Not known')
})
test('the choices work together, and the file has the same ones', async ({ page }) => {
  await open(page); await expect(count(page)).toHaveText('1-25 of 40'); await page.getByRole('button', { name: /^Without a visit/ }).click(); await expect(count(page)).toHaveText('1-13 of 13')
  await page.locator('.st-pick select').selectOption('contact_form'); await expect(count(page)).toHaveText('1-7 of 7'); const file = new URL(await page.locator('.st-file').getAttribute('href'), 'http://x').searchParams
  expect([file.get('site'), file.get('period'), file.get('visit'), file.get('source'), file.get('clean')]).toEqual(['shop', '30d', 'no', 'contact_form', '0'])
})
test('suspect leads are shown until they are hidden', async ({ page }) => {
  await open(page); await expect(rows(page).nth(5)).toContainText('suspect'); await page.getByLabel('Hide suspect').check(); await expect(count(page)).toHaveText('1-25 of 39'); await expect(page.getByLabel('Hide suspect')).toBeFocused(); await page.getByLabel('Hide suspect').uncheck(); await expect(count(page)).toHaveText('1-25 of 40')
})
test('Back from a lead returns to the same choice and rows', async ({ page }) => {
  await open(page); await page.getByRole('button', { name: /^With a visit/ }).click(); await expect(count(page)).toHaveText('1-25 of 27'); await page.getByRole('button', { name: 'Next page' }).click(); await expect(count(page)).toHaveText('26-27 of 27')
  await rows(page).locator('a').first().click(); await expect(page.locator('.st-back')).toHaveText('All leads'); await page.locator('.st-back').click(); await expect(count(page)).toHaveText('26-27 of 27'); await expect(page.locator('.st-tools .is-on')).toContainText('With a visit')
})
test('one lead: how to answer, what was sent, and the visit and back', async ({ page }) => {
  await page.goto(w.url + '#shop/leads/500'); await expect(page.locator('h1')).toHaveText('Ann Example'); await expect(page.locator('a[href="mailto:ann@example.com"]')).toBeVisible(); await expect(page.locator('a[href="tel:+13125550100"]')).toHaveText('+1 (312) 555-0100')
  await expect(page.locator('.st-words')).toHaveText('First line\n<b>second</b> line'); await expect(page.locator('#page')).toContainText('company size'); await page.getByRole('link', { name: 'Step by step' }).click(); await expect(page.locator('.st-back')).toHaveText('Back to the lead'); await page.locator('.st-back').click(); await expect(page.locator('h1')).toHaveText('Ann Example')
})
test('leads of all sites name their site, and one opens on it', async ({ page }) => {
  await open(page, 'all'); await expect(page.locator('.st-leads th').nth(2)).toHaveText('Site'); await expect(rows(page).first()).toContainText('shop.example'); await rows(page).locator('a').first().click(); await expect(page.locator('#site')).toContainText('shop.example')
  await page.locator('.st-back').click(); await expect(page.locator('#site')).toContainText('All sites'); await expect(page.locator('h1')).toHaveText('Leads')
})
test('a lead that is not there says so', async ({ page }) => { await page.goto(w.url + '#shop/leads/404'); await expect(page.locator('.st-sub')).toHaveText('There is no such lead on this site.') })
test('leads that did not load can be asked for again', async ({ page }) => { w.fail('leads'); await page.goto(w.url + '#shop/leads'); await expect(page.locator('#page')).toContainText('This did not load.'); w.fail(null); await page.getByRole('button', { name: 'Try again' }).click(); await expect(count(page)).toHaveText('1-25 of 40') })
