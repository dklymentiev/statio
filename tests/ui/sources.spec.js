const { test, expect } = require('@playwright/test'), world = require('./world'), faults = require('./faults')
let w, errors
test.beforeEach(async ({ page }) => { w = await world(); errors = []; page.on('pageerror', e => errors.push(e.message)); await page.emulateMedia({ colorScheme: 'light', reducedMotion: 'reduce' }) })
test.afterEach(async () => { await w.stop(); expect(errors).toEqual([]) })
const open = async page => { await page.goto(w.url + '#shop/sources'); await page.locator('.st-tagged tbody').waitFor() }
const row = (page, box, name) => page.locator(`${box} tbody tr`).filter({ hasText: name }).first()
const cells = r => r.locator('td').allInnerTexts()

test('a channel tells its people, visits, pages, results, their share and money', async ({ page }) => {
  await open(page)
  const all = (await cells(row(page, '.st-sources', 'Search'))).map(t => t.replace(/\s+/g, ' ').trim())
  expect([all[0], all[1], all[3], all[4], all[5], all[6], all[7]]).toEqual(['Search', '300', '320', '3.0', '8', '2.7%', '$400'])
  expect((await cells(row(page, '.st-sources', 'something-new')))[6], 'a share of nine people says nothing').toBe('')
  const unknown = await cells(row(page, '.st-sources', 'Not known')); expect([unknown[4], unknown[5], unknown[6]], 'what a server reported has no pages and no share').toEqual(['', '5', ''])
})
test('open channels stay open after another page and Back, and in another period', async ({ page }) => {
  await open(page); await page.locator('.st-sources button[aria-expanded]').first().click()
  const inside = page.locator('.st-sources .is-sub:visible'); await expect(inside).toHaveCount(26)
  await page.locator('#nav a[href$="/pages"]').click(); await page.locator('.st-pages').waitFor(); await page.goBack(); await expect(inside).toHaveCount(26)
  await page.locator('.st-head .sn-seg button', { hasText: '7 days' }).click(); await expect(page.locator('.st-sub')).toContainText('Last 7 days'); await expect(inside).toHaveCount(26)
})
test('the rest of a long channel is under Domains, and the choice is remembered', async ({ page }) => {
  await open(page); await page.locator('.st-sources button[aria-expanded]').first().click(); await page.getByRole('button', { name: '6 more, see Domains' }).click()
  await expect(page.locator('.st-sources .sn-pager__n')).toHaveText('1-10 of 44'); await expect(page.locator('.st-tools .is-on')).toBeFocused()
  await page.reload(); await expect(page.locator('.st-sources .sn-pager__n')).toHaveText('1-10 of 44')
})
test('tagged links are ordered by the chosen event, which is remembered for the site', async ({ page }) => {
  await open(page); const first = page.locator('.st-tagged tbody tr').first()
  await expect(page.locator('.st-pick select')).toHaveValue('purchase'); await expect(first).toContainText('news / email'); await expect(first).toContainText('10%'); await expect(first).toContainText('$400')
  await page.locator('.st-pick select').selectOption('phone_click'); await expect(first).toContainText('partner'); await page.reload(); await expect(first).toContainText('partner'); await expect(page.locator('.st-pick select')).toHaveValue('phone_click')
})
test('an address with something after sources is still the report', async ({ page }) => { await page.goto(w.url + '#shop/sources/more'); await expect(page.locator('h1')).toHaveText('Sources') })
for (const width of [1360, 1000, 390]) test(`domains, and an open channel, hold together at ${width}`, async ({ page }) => {
  await page.setViewportSize({ width, height: 850 }); await open(page); await page.locator('.st-sources button[aria-expanded]').first().click(); expect(await page.evaluate(faults)).toEqual([])
  await page.locator('.st-tools .sn-seg button', { hasText: 'Domains' }).click(); expect(await page.evaluate(faults)).toEqual([])
})
