const { test, expect } = require('@playwright/test'), world = require('./world')
let w, errors
test.beforeEach(async ({ page }) => { w = await world(); errors = []; page.on('pageerror', e => errors.push(e.message)); await page.emulateMedia({ colorScheme: 'light', reducedMotion: 'reduce' }) })
test.afterEach(async () => { await w.stop(); expect(errors).toEqual([]) })
const open = async page => { await page.goto(w.url + '#shop/traffic'); await page.locator('[data-keep="traffic:longest"]').waitFor() }, box = (page, id) => page.locator(`[data-keep="traffic:${id}"]`)

test('people and programs stand side by side, with their share', async ({ page }) => {
  await open(page); await expect(box(page, 'chart').locator('.st-kpi b')).toHaveText(['500', '100', '200', '200']); await expect(box(page, 'chart').locator('.st-share')).toHaveText(['50% of visits', '10% of visits', '20% of visits', '20% of visits']); await expect(box(page, 'chart').locator('.st-legend span')).toHaveText(['People', 'Probably people', 'Unclear', 'Automation'])
  const ask = page.getByRole('button', { name: 'What is this: Probably people' }); await ask.click(); await expect(page.locator('.st-help:popover-open')).toContainText('For example, somebody opens your article from Google'); await page.keyboard.press('Escape'); await expect(ask).toBeFocused()
  await expect(box(page, 'why').locator('tbody tr').first()).toHaveText('Clicked, scrolled, touched or typedPerson500'); await expect(box(page, 'signs').locator('tbody tr').nth(1)).toContainText('something_new')
})
test('those who came back have a card and a line of their own', async ({ page }) => {
  await open(page); const card = box(page, 'back'); await expect(card.locator('.st-kpi b')).toHaveText(['100', '180', '420', '4.2']); await expect(card.locator('.st-share')).toHaveText(['25% of all', '36% of all', '52% of all', '1.3 for the first time']); await expect(card.locator('polyline')).toHaveCount(2); await expect(card.locator('.st-legend span')).toHaveText(['Came back', 'First time'])
  await card.locator('summary').click(); await expect(card.locator('th')).toHaveText(['Day', 'Came back', 'First time']); const ask = page.getByRole('button', { name: 'What is this: New and returning' }); await ask.click(); await expect(page.locator('.st-help:popover-open')).toContainText('A browser is recognized, not a person'); await page.keyboard.press('Escape'); await expect(ask).toBeFocused()
  await expect(box(page, 'why').locator('tbody tr').nth(1)).toHaveText('From a search on a Linux computer, touched nothingUnclear200')
  await page.goto(w.url + '#quiet/traffic'); await expect(card.locator('.st-kpi b')).toHaveText(['0', '0', '0', '0'])
})
test('codes are read out as names', async ({ page }) => {
  await open(page); const first = box(page, 'who').locator('tbody td').first(), by = page.locator('.st-pick select').first(); await expect(first).toHaveText('United States'); await by.selectOption('language'); await expect(first).toHaveText('English'); await by.selectOption('device'); await expect(first).toHaveText('Phone')
  await by.selectOption('organization'); await expect(page.getByText('Only those with a network of their own.')).toBeVisible()
})
test('networks of one kind, and Back from a visit returns to them', async ({ page }) => {
  await open(page); await page.getByRole('button', { name: 'By name' }).click(); await expect(page.getByRole('button', { name: 'By name' })).toBeFocused(); await page.locator('.st-pick select').nth(1).selectOption('cloud'); await expect(box(page, 'networks').locator('.sn-pager__n')).toHaveText('1-5 of 5')
  await box(page, 'longest').locator('a').first().click(); await expect(page.locator('.st-back')).toHaveText('Back to Traffic'); await page.locator('.st-back').click(); await expect(box(page, 'networks').locator('.sn-pager__n')).toHaveText('1-5 of 5'); await expect(page.locator('.st-pick select').nth(1)).toHaveValue('cloud')
})
test('a program goes by its short name and opens to the full ones', async ({ page }) => {
  await page.route('**/app/data/automation**', r => r.fulfill({ json: { meta: {}, data: { signs: [], names: [{ name: 'Mozilla/5.0 (compatible; AhrefsBot/7.0; +http://ahrefs.com/robot/)', visits: 6 }, { name: 'Mozilla/5.0 (compatible; AhrefsBot/6.1)', visits: 5 }, { name: 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/159.0.0.0 Safari/537.36', visits: 9 }] } } }))
  await open(page); const rows = box(page, 'bots').locator('tbody tr:visible'); await expect(rows).toHaveText(['AhrefsBot11', 'A plain Chrome, Windows9']); await rows.first().click(); await expect(rows).toHaveCount(4); await expect(rows.nth(1)).toContainText('+http://ahrefs.com/robot/')
})
