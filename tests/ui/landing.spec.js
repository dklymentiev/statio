// The pages before the login wear the themes of the admin.
const { test, expect } = require('@playwright/test'), world = require('./world')
const HOME = require('fs').existsSync(__dirname + '/../../landing/views/home.php') ? ['/', '/getting-started'] : [] // not in every copy
const PAGES = [...HOME, '/login', '/login?sent', '/login?expired', '/auth/2fa'], THEMES = ['light', 'dark', 'blue']
let w, errors, asked
test.beforeEach(async ({ page }) => { w = await world(); errors = []; asked = []; page.on('pageerror', e => errors.push(e.message)); page.on('request', r => asked.push(r.url())); await page.emulateMedia({ colorScheme: 'light', reducedMotion: 'reduce' }) })
test.afterEach(async () => { await w.stop(); expect(errors).toEqual([]) })
const theme = page => page.evaluate(() => document.documentElement.dataset.theme)

/** Words that are too pale for what is behind them. */
const pale = () => {
  const c = document.createElement('canvas'); c.width = c.height = 1
  const g = c.getContext('2d', { willReadFrequently: true })
  const paint = list => { g.clearRect(0, 0, 1, 1); for (const v of list) { g.fillStyle = v; g.fillRect(0, 0, 1, 1) } return [...g.getImageData(0, 0, 1, 1).data].slice(0, 3) }
  const light = v => { const [r, q, b] = v.map(x => (x /= 255) <= 0.04045 ? x / 12.92 : ((x + 0.055) / 1.055) ** 2.4); return 0.2126 * r + 0.7152 * q + 0.0722 * b }
  const out = new Set()
  for (const e of document.querySelectorAll('body *')) {
    if (![...e.childNodes].some(n => n.nodeType === 3 && n.data.trim()) || !e.checkVisibility() || e.closest('svg, script')) continue
    const under = []; for (let p = e; p; p = p.parentElement) under.unshift(getComputedStyle(p).backgroundColor)
    const [x, y] = [light(paint(under)), light(paint([...under, getComputedStyle(e).color]))].sort((a, b) => b - a), k = (x + 0.05) / (y + 0.05)
    // The accent of the big heading and the like is large print: 3 is enough there.
    if (k < (parseFloat(getComputedStyle(e).fontSize) >= 24 ? 3 : 4)) out.add(`${e.className || e.tagName}: ${e.textContent.trim().slice(0, 30)} ${k.toFixed(1)}`)
  }
  return [...out]
}

for (const at of PAGES) test(`${at} holds together and can be read in every theme`, async ({ page }) => {
  for (const width of [1360, 1000, 390]) {
    await page.setViewportSize({ width, height: 850 }); await page.goto(new URL(at, w.url).href)
    for (const t of THEMES) {
      await page.locator('#theme').selectOption(t); expect(await theme(page)).toBe(t)
      expect(await page.evaluate(() => document.documentElement.scrollWidth - innerWidth), `${t} ${width}: wider than the screen`).toBeLessThanOrEqual(0)
      await page.waitForFunction(() => document.getAnimations().every(a => a.playState !== 'running'))
      expect(await page.evaluate(pale), `${t} ${width}`).toEqual([])
    }
  }
  expect([...new Set(asked.map(u => new URL(u).host))], 'nothing is asked of another server').toEqual([new URL(w.url).host])
})

if (HOME.length) test('a theme chosen on the landing holds on the login and in the admin, and back', async ({ page }) => {
  await page.goto(new URL('/', w.url).href); expect(await theme(page)).toBe('light')
  await page.locator('#theme').selectOption('blue')
  await page.goto(new URL('/login', w.url).href); expect(await theme(page)).toBe('blue'); await expect(page.locator('#theme')).toHaveValue('blue')
  await page.goto(w.url + '#shop'); await page.locator('h1').waitFor(); expect(await theme(page)).toBe('blue')
  await page.getByRole('button', { name: 'Theme', exact: true }).click(); await page.getByRole('button', { name: 'Dark', exact: true }).click()
  await page.goto(new URL('/', w.url).href); await expect(page.locator('#theme')).toHaveValue('dark')
})

test('who chose the dark theme under its old name still has it', async ({ page }) => {
  await page.goto(new URL('/login', w.url).href); await page.evaluate(() => localStorage.setItem('statio-theme', 'mesh'))
  for (const at of ['/login', '/app#shop']) { await page.goto('about:blank'); await page.goto(new URL(at, w.url).href); expect(await theme(page)).toBe('dark') }
})

test('plain words: no arrows, long dashes, dots in the middle or numbers as ornament', async ({ page }) => {
  for (const at of PAGES) { await page.goto(new URL(at, w.url).href); expect((await page.title() + await page.locator('body').innerText()).match(/.{0,20}[\u2190-\u21ff\u2012-\u2015\u00b7\u2022\u2026\u2794-\u27bf\u2600-\u26ff].{0,20}/g), at).toBeNull() }
})

test('search engines may show the landing and Getting started, and nothing else', async ({ page }) => {
  for (const at of PAGES) { await page.goto(new URL(at, w.url).href); await expect(page.locator('meta[name=robots]'), at).toHaveCount(['/', '/getting-started'].includes(at) ? 0 : 1) }
})
