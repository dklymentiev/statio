// Three themes: the choice, how it is kept, and that every one of them can be read.
const { test, expect } = require('@playwright/test'), world = require('./world')
let w
test.beforeEach(async ({ page }) => { w = await world(); await page.emulateMedia({ colorScheme: 'light', reducedMotion: 'reduce' }) })
test.afterEach(() => w.stop())
const theme = page => page.evaluate(() => document.documentElement.dataset.theme)

for (const [size, width] of [['desktop', 1360], ['phone', 390]]) test(`a theme is chosen, kept and changed back, ${size}`, async ({ page }) => {
  await page.setViewportSize({ width, height: 850 }); await page.goto(w.url + '#shop'); await page.locator('h1').waitFor()
  const open = async () => { if (size === 'phone') await page.locator('#tabs button').click(); await page.getByRole('button', { name: 'Theme', exact: true }).click() }
  expect(await theme(page)).toBe('light')
  for (const [name, id] of [['White and blue', 'blue'], ['Dark', 'dark'], ['Light', 'light']]) {
    await open(); await expect(page.locator('.st-menu [aria-current]')).toHaveCount(1)
    await page.getByRole('button', { name, exact: true }).click()
    expect(await theme(page)).toBe(id); await expect(page.locator('.st-menu')).toHaveCount(0)
    expect(await page.evaluate(() => document.activeElement.getAttribute('aria-haspopup')), 'the focus is back on the button').toBe('true')
    await page.reload(); await page.locator('h1').waitFor(); expect(await theme(page), 'after a reload').toBe(id)
    await open(); await expect(page.locator('.st-menu [aria-current]')).toHaveText(name); await page.keyboard.press('Escape')
  }
})

test('words can be read in every theme, and the kinds of visits differ', async ({ page }) => {
  await page.goto(w.url + '#shop'); await page.locator('h1').waitFor()
  for (const t of ['light', 'dark', 'blue']) {
    const got = await page.evaluate(t => {
      document.documentElement.dataset.theme = t
      const c = document.createElement('canvas').getContext('2d', { willReadFrequently: true })
      const rgb = name => { c.fillStyle = getComputedStyle(document.documentElement).getPropertyValue(name); c.fillRect(0, 0, 1, 1); return [...c.getImageData(0, 0, 1, 1).data].slice(0, 3) }
      const light = v => { const [r, g, b] = v.map(x => (x /= 255) <= 0.04045 ? x / 12.92 : ((x + 0.055) / 1.055) ** 2.4); return 0.2126 * r + 0.7152 * g + 0.0722 * b }
      const contrast = (a, b) => { const [x, y] = [light(rgb(a)), light(rgb(b))].sort((p, q) => q - p); return (x + 0.05) / (y + 0.05) }
      return { ink: contrast('--sn-ink', '--sn-surface'), mute: contrast('--sn-ink-mute', '--sn-surface'), button: contrast('--sn-on-send', '--sn-send'), here: t === 'blue' ? contrast('--sn-send', '--sn-inset') : 9, kinds: new Set(['--sn-data', '--sn-data-2', '--sn-data-rest', '--sn-data-apart'].map(n => String(rgb(n)))).size }
    }, t)
    expect(got.ink, t).toBeGreaterThan(7); for (const k of ['mute', 'button', 'here']) expect(got[k], t + ' ' + k).toBeGreaterThanOrEqual(4.5)
    expect(got.kinds, t).toBe(4)
  }
})
