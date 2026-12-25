const { test, expect } = require('@playwright/test'), world = require('./world'), faults = require('./faults')
let w, errors
test.beforeEach(async ({ page }) => { w = await world(); errors = []; page.on('pageerror', e => errors.push(e.message)); await page.emulateMedia({ colorScheme: 'light', reducedMotion: 'reduce' }) })
test.afterEach(async () => { await w.stop(); expect(errors).toEqual([]) })
const open = async page => { await page.goto(w.url + '#shop/results'); await page.locator('.st-feed').waitFor(); await page.locator('.st-own .st-step').first().waitFor() }
const step = (page, box, n) => page.locator(`${box} .st-step`).nth(n)

test('the way tells how many went on from each step, and what is left out is said', async ({ page }) => {
  await open(page); const way = '[data-keep="results:way"]'
  await expect(step(page, way, 0)).toContainText('Came to the site'); await expect(step(page, way, 0).locator('b')).toHaveText('400')
  await expect(step(page, way, 1).locator('small')).toHaveText('15% of the step before, was 13%'); await expect(page.getByText('Not counted: 2 test orders.')).toBeVisible()
})
test('own steps are asked for, kept in the account for this site, and can be put back', async ({ page }) => {
  await open(page); const picks = page.locator('.st-own select'); await expect(picks).toHaveCount(2); await expect(picks.nth(1)).toHaveValue('event:purchase')
  await picks.nth(0).selectOption('event:add_to_cart'); await expect(picks.nth(0)).toBeFocused(); await expect.poll(() => w.tell().steps).toEqual({ shop: ['event:add_to_cart', 'event:purchase'] })
  await page.reload(); await expect(picks.nth(0)).toHaveValue('event:add_to_cart'); await page.locator('#usual-steps').click(); await expect(picks.nth(0)).toHaveValue('page:/'); await expect.poll(() => w.tell().steps).toEqual({}); await expect(page.locator('#usual-steps')).toHaveCount(0)
})
test('eight steps are the most, one is the least', async ({ page }) => {
  await open(page); const picks = page.locator('.st-own select')
  for (let n = 3; n <= 8; n++) { await page.locator('#more-steps').click(); await expect(picks).toHaveCount(n) }
  await expect(page.locator('#more-steps')).toHaveCount(0); for (let n = 7; n >= 1; n--) { await page.locator('.st-drop').last().click(); await expect(picks).toHaveCount(n) }
  await expect(page.locator('.st-drop')).toHaveCount(0)
})
test('while a step is counted nothing below it moves', async ({ page }) => {
  await open(page); const below = () => page.locator('[data-keep="results:events"]').evaluate(e => e.getBoundingClientRect().top + scrollY), was = await below()
  w.slow(600); await page.locator('.st-own select').nth(1).selectOption('event:event_7'); await page.locator('.st-own .is-waiting').waitFor(); expect(Math.abs(await below() - was)).toBeLessThan(2)
  await page.locator('.st-own .st-step').first().waitFor(); expect(Math.abs(await below() - was)).toBeLessThan(2)
})
test('an open event leads to a page, and Back returns to it open', async ({ page }) => {
  await open(page); await page.getByRole('button', { name: 'outbound_click' }).click(); await expect(page.locator('.is-sub:visible')).toHaveCount(3); await page.locator('.is-sub a').first().click()
  await expect(page.locator('h1')).toHaveText('/'); await page.goBack(); await expect(page.locator('.is-sub:visible')).toHaveCount(3)
})
test('an event a server sent has no visit to open', async ({ page }) => { await open(page); const rows = page.locator('.st-feed tbody tr'); await expect(rows.nth(0).locator('a')).toHaveCount(0); await expect(rows.nth(1).locator('a')).toHaveCount(1) })
for (const width of [1360, 1000, 390]) test(`an open event and one more step hold together at ${width}`, async ({ page }) => {
  await page.setViewportSize({ width, height: 850 }); await open(page); await page.getByRole('button', { name: 'outbound_click' }).click(); await page.locator('#more-steps').click(); await expect(page.locator('.st-own select')).toHaveCount(3); expect(await page.evaluate(faults)).toEqual([])
})

test('a step nobody made has no bar and says 0%', async ({ page }) => {
  await page.route('**/app/data/ownSteps**', r => r.fulfill({ json: { meta: {}, data: [[5, 4], [0, 1], [0, 0]].slice(0, JSON.parse(new URL(r.request().url()).searchParams.get('steps')).length) } })); await open(page); await page.locator('#more-steps').click(); await expect(page.locator('.st-own .st-step')).toHaveCount(3); const own = '.st-own'
  await expect(step(page, own, 1).locator('small')).toHaveText('0% of the step before, was 25%'); await expect(step(page, own, 1).locator('.st-bar i')).toHaveCount(0); expect((await step(page, own, 2).locator('small').innerText()).trim()).toBe('')
})
test('the steps speak plainly, and there is something to choose on a quiet day too', async ({ page }) => {
  await open(page); const own = page.locator('.st-own'); await expect(own.locator('label span')).toHaveText(['First', 'Then']); await expect(own.locator('option:checked')).toHaveText(['Home page', 'Ordered'])
  const all = await own.locator('select').first().locator('option').count(); await page.locator('.sn-seg').getByRole('button', { name: 'Today' }).click(); await expect(page.locator('.st-sub')).toContainText('Today'); await own.locator('select').first().waitFor()
  expect(all).toBeGreaterThan(20); await expect(own.locator('select').first().locator('option')).toHaveCount(all)
})
for (const width of [1360, 390]) test(`the question mark explains the steps and closes at ${width}`, async ({ page }) => {
  await page.setViewportSize({ width, height: 850 }); await open(page); const ask = page.getByRole('button', { name: 'What is this: Your own steps' }), told = page.locator('.st-help')
  await expect(told).toBeHidden(); await ask.click(); await expect(told).toContainText('Example: does a product page sell?'); await expect(ask).toHaveAttribute('aria-expanded', 'true')
  const r = await told.boundingBox(); expect(r.x).toBeGreaterThanOrEqual(0); expect(r.x + r.width).toBeLessThanOrEqual(width); expect(r.y + r.height).toBeLessThanOrEqual(850)
  await page.keyboard.press('Escape'); await expect(told).toBeHidden(); await expect(ask).toBeFocused(); await ask.click(); await page.locator('h1').click({ force: true }); await expect(told).toBeHidden()
})
test('the sum of the steps is said in words', async ({ page }) => {
  await page.route('**/app/data/ownSteps**', r => r.fulfill({ json: { meta: {}, data: [[200, 4], [3, 1]] } })); await open(page)
  await expect(page.locator('.st-own .st-note')).toHaveText('200 people made the first step, 3 of them went on to the last one: 1.5%.')
})
