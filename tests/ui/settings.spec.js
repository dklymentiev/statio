const { test, expect } = require('@playwright/test'), world = require('./world')
let w, errors
test.beforeEach(async ({ page }) => { w = await world(); errors = []; page.on('pageerror', e => errors.push(e.message)); await page.emulateMedia({ colorScheme: 'light', reducedMotion: 'reduce' }) })
test.afterEach(async () => { await w.stop(); expect(errors).toEqual([]) })
const open = async (page, path) => { await page.goto(new URL(path, w.url).href); await page.locator('#site svg').first().waitFor() }

test('what cannot be undone is asked first, and Cancel sends nothing', async ({ page }) => {
  await open(page, '/sites/shop'); const box = page.locator('dialog'); await page.getByRole('button', { name: 'Delete', exact: true }).click(); await expect(box).toContainText('Delete shop.example?'); await expect(box.getByRole('button', { name: 'Cancel' })).toBeFocused()
  await box.getByRole('button', { name: 'Cancel' }).click(); await expect(box).toHaveCount(0); await page.getByRole('button', { name: 'Delete', exact: true }).click(); await page.keyboard.press('Escape'); await expect(box).toHaveCount(0); expect(w.sent).toEqual([])
  await page.getByRole('button', { name: 'Delete', exact: true }).click(); await box.getByRole('button', { name: 'Delete' }).click(); await expect.poll(() => w.sent).toEqual([['/sites/shop/delete', { _csrf: 'token' }]])
})
test('without the script a dangerous form sends nothing', async ({ page }) => {
  await page.route('**/settings.js', r => r.abort()); await page.goto(new URL('/sites/shop', w.url).href); await page.getByRole('button', { name: 'Delete', exact: true }).click(); await page.waitForTimeout(200); expect(w.sent).toEqual([]); expect(page.url()).toContain('/sites/shop')
})
test('every form that deletes, removes or switches off asks', async ({ page }) => {
  for (const path of ['/sites/shop', '/sites/shop/team', '/account', '/account/tokens', '/account/2fa?on', '/admin/users/7']) {
    await open(page, path); const bare = await page.locator('form:not([data-ask])').evaluateAll(l => l.map(f => f.getAttribute('action')).filter(a => /delete|remove|revoke|disable|api-secret/.test(a))); expect(bare, path).toEqual([])
    expect(await page.locator('form').evaluateAll(l => l.every(f => f.querySelector('[name=_csrf]')?.value === 'token')), path).toBe(true)
  }
})
test('the code at sign-in is switched off only with a code', async ({ page }) => {
  await open(page, '/account/2fa?on'); const off = page.getByRole('button', { name: 'Switch off', exact: true }), box = page.locator('dialog'); await off.click(); await expect(box).toHaveCount(0)
  await page.locator('[name=code]').fill('123456'); await off.click(); await expect(box).toContainText('Sign in without the code?'); expect(w.sent).toEqual([])
  await box.getByRole('button', { name: 'Switch off' }).click(); await expect.poll(() => w.sent).toEqual([['/account/2fa/disable', { _csrf: 'token', code: '123456' }]])
})
test('a word is said once, a new secret is not made by loading the page again', async ({ page }) => {
  await open(page, '/sites/shop?notice=notifications_saved'); await expect(page.locator('.st-notice')).toHaveText('Saved.'); await expect(page).toHaveURL(/\/sites\/shop$/)
  await page.getByRole('button', { name: 'Make a new one' }).click(); await page.locator('dialog').getByRole('button', { name: 'Make a new one' }).click(); await expect(page.locator('#secret')).toContainText('a-secret'); await expect(page).toHaveURL(/\/sites\/shop#api-secret$/); await expect(page.locator('#secret')).toBeInViewport()
  await page.reload(); await expect(page.locator('#secret')).toHaveCount(0); expect(w.sent.length).toBe(1)
})
test('Copy takes the whole text', async ({ page, context }) => { if (context.browser().browserType().name() === 'chromium') await context.grantPermissions(['clipboard-read', 'clipboard-write']); await open(page, '/sites/shop'); await page.getByRole('button', { name: 'Copy' }).click(); await expect(page.locator('.sn-toast')).toHaveText('Copied') })
test('a role is changed by choosing it; the last day is asked of a guest only', async ({ page }) => {
  await open(page, '/sites/shop/team'); await expect(page.locator('#until')).toBeHidden(); await page.locator('[data-guest]').selectOption('guest'); await expect(page.locator('#until input')).toBeEnabled(); await page.locator('[data-guest]').selectOption('viewer'); await expect(page.locator('#until input')).toBeDisabled()
  await page.getByLabel('Role of person2@example.com').selectOption('viewer'); await expect.poll(() => w.sent).toEqual([['/sites/shop/team/members/2/role', { _csrf: 'token', role: 'viewer' }]])
})
test('who may not change a site or a team sees no buttons for it', async ({ page }) => {
  await open(page, '/sites/quiet'); await expect(page.locator('form')).toHaveCount(0); await expect(page.locator('#page')).toContainText('Only the owner of the site can change it.'); await expect(page.locator('#snippet')).toBeVisible(); await open(page, '/sites/quiet/team'); await expect(page.locator('#page form')).toHaveCount(0); await expect(page.locator('#page')).toContainText('person2@example.com')
})
test('another site opens the same part of its settings, and the choice stays', async ({ page }) => {
  await open(page, '/sites/shop/team'); await page.locator('#site').click(); await page.locator('.st-menu button', { hasText: 'a-quiet-site' }).click(); await page.waitForURL('**/sites/quiet/team'); await expect(page.locator('#site')).toContainText('a-quiet-site'); await expect.poll(() => w.tell().site).toBe('quiet')
  await page.locator('#site').click(); await page.locator('.st-menu button', { hasText: 'All sites' }).click(); await page.waitForURL('**/sites'); await expect(page.locator('#site')).toContainText('All sites')
})
test('the time zone of the account moves the days, the hours and the file; without it they are those of the browser', async ({ page }) => {
  const asked = []; page.on('request', r => { const tz = new URL(r.url()).searchParams.get('tz'); if (tz) asked.push(tz) })
  await page.goto(w.url + '#shop/visits/1000'); await expect(page.locator('.st-sub')).toContainText('December 24, 2026 at 12:03 PM.'); expect(new Set(asked)).toEqual(new Set(['America/Chicago']))
  await open(page, '/account'); await page.locator('#zone').selectOption('Asia/Tokyo'); await expect.poll(() => w.tell().zone).toBe('Asia/Tokyo'); asked.length = 0
  await page.goto(w.url + '#shop/visits/1000'); await expect(page.locator('.st-sub')).toContainText('December 25, 2026 at 3:03 AM, Tokyo time.'); await expect(page.locator('.st-steps')).toContainText('3:03:00 AM'); expect(new Set(asked)).toEqual(new Set(['Asia/Tokyo']))
  await page.goto('about:blank'); await page.goto(w.url + '#shop/leads'); await expect(page.locator('.st-leads tbody')).toContainText('Dec 25, 3:03 AM'); expect(await page.locator('.st-file').getAttribute('href')).toContain('tz=Asia%2FTokyo'); await expect(page.locator('.st-sub')).toContainText('Tokyo time')
  await page.goto('about:blank'); await page.goto(w.url + '#shop'); await expect(page.locator('.st-sub')).toContainText('Only people are counted. Tokyo time.')
})
test('a zone this browser does not know leaves its own', async ({ page }) => {
  await open(page, '/account'); await page.evaluate(() => fetch('/app/settings', { method: 'POST', body: new URLSearchParams({ _csrf: 'token', settings: '{"zone":"Mars/Base"}' }) })); await page.goto(w.url + '#shop'); await expect(page.locator('.st-sub')).toContainText('Only people are counted.'); await expect(page.locator('.st-sub')).not.toContainText('time')
})
