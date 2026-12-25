const { test, expect } = require('@playwright/test'), world = require('./world'), faults = require('./faults')
let w, errors
const start = async (page, sites) => { w = await world(sites); errors = []; page.on('pageerror', e => errors.push(e.message)); await page.emulateMedia({ colorScheme: 'light', reducedMotion: 'reduce' }) }
test.afterEach(async () => { await w.stop(); expect(errors).toEqual([]) })
const settled = page => page.waitForFunction(() => document.querySelector('.st-t') && !document.querySelector('.is-waiting'))
const SHARED = { id: 'shop', domain: 'shop.example', guest: true }, OPEN = ['overview', 'pages', 'pageDays', 'sources', 'countries', 'sites']
const menu = page => page.locator('#nav a, #nav2 a').allInnerTexts()

test('a guest has three reports and asks for nothing else', async ({ page }) => {
  await start(page, [SHARED])
  for (const [hash, title] of [['', 'Dashboard'], ['/pages', 'Pages'], ['/pages/%2F', '/'], ['/sources', 'Sources']]) for (const [width, theme] of [[1360, 'light'], [1000, 'dark'], [390, 'light']]) {
    await page.setViewportSize({ width, height: 850 }); await page.goto('about:blank'); await page.goto(w.url + '#shop' + hash); await settled(page); await page.evaluate(t => { document.documentElement.dataset.theme = t }, theme)
    await expect(page.locator('h1')).toHaveText(title); expect(await page.evaluate(faults), title + width).toEqual([])
    expect(await page.locator('#page a[href^="#"]').evaluateAll(l => l.map(a => a.getAttribute('href')).filter(x => !/^#shop(\/(pages|sources)(\/.*)?)?$/.test(x))), 'links to what is closed').toEqual([])
  }
  expect(await menu(page)).toEqual(['Dashboard', 'Pages', 'Sources', 'Settings']); expect([...new Set(w.asked.map(a => a.split('|')[0]))].filter(n => !OPEN.includes(n))).toEqual([])
})
test('a closed report opened by its address is the Dashboard', async ({ page }) => {
  await start(page, [SHARED]); for (const view of ['visits/1000', 'results', 'leads', 'traffic']) { await page.goto('about:blank'); await page.goto(w.url + '#shop/' + view); await settled(page); await expect(page.locator('h1')).toHaveText('Dashboard') }
  expect(w.asked.map(a => a.split('|')[0]).filter(n => !OPEN.includes(n))).toEqual([])
})
test('who has a site of their own keeps everything there, and is a guest on the other', async ({ page }) => {
  await start(page, [SHARED, { id: 'own', domain: 'own.example' }]); await page.goto(w.url + '#own/visits'); await settled(page); expect((await menu(page)).length).toBe(9)
  await page.locator('#site').click(); await page.locator('.st-menu button', { hasText: 'shop.example' }).click(); await expect(page.locator('h1')).toHaveText('Dashboard'); expect(await menu(page)).toEqual(['Dashboard', 'Pages', 'Sources', 'Settings']); await expect(page.locator('#nav2 a')).toHaveAttribute('href', '/account')
  await page.goBack(); await expect(page.locator('h1')).toHaveText('Visits'); await expect(page.locator('#nav2 a').last()).toHaveAttribute('href', '/sites/own')
})
test('a guest whose access has ended is told so', async ({ page }) => { await start(page, []); w.guestOnly(); await page.goto(w.url); await expect(page.locator('#page')).toContainText('Your access has ended'); await expect(page.locator('#page a')).toHaveCount(0) })
