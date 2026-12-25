const { test, expect } = require('@playwright/test'), world = require('./world'), MAP = require('./map'), faults = require('./faults')
const SIZES = { desktop: { width: 1360, height: 850 }, narrow: { width: 1000, height: 800 }, phone: { width: 390, height: 844 } }
let w, errors
test.beforeEach(async ({ page }) => { w = await world(); errors = []; await page.addInitScript(() => { window.shown = s => [...document.querySelectorAll(s)].find(e => e.checkVisibility({ visibilityProperty: true })); window.text = s => shown(s)?.textContent }); page.on('pageerror', e => errors.push(e.message)) })
test.afterEach(async () => { await w.stop(); expect(errors).toEqual([]) })
const open = async (page, s, size) => { await page.setViewportSize(SIZES[size]); await page.emulateMedia({ colorScheme: 'light', reducedMotion: 'reduce' }); await page.goto(s.open[0] === '/' ? new URL(s.open, w.url).href : w.url + s.open); await settled(page, s.ready) }
const settled = async (page, ready) => { await page.locator(ready).first().waitFor(); await page.waitForFunction(() => !document.querySelector('.is-waiting')) }

for (const s of MAP) for (const size of Object.keys(SIZES)) {
  test(`${s.screen} holds together, ${size}`, async ({ page }) => {
    await open(page, s, size)
    for (const theme of ['light', 'dark', 'blue']) { await page.evaluate(t => { document.documentElement.dataset.theme = t }, theme); expect(await page.evaluate(faults)).toEqual([]) }
    if (!s.controls) return
    const here = s.controls.filter(c => !c.on || c.on === (size === 'phone' ? 'phone' : 'desktop'))
    const strangers = await page.evaluate(known => [...document.querySelectorAll('button, a, select, input, summary')].filter(e => e.checkVisibility() && !known.some(k => e.matches(k))).map(e => e.outerHTML.slice(0, 120)),
      // A pressed state is part of a choice, so the choice is matched without it.
      here.map(c => c.at.replaceAll(':not(.is-on)', '').replaceAll(':not(:disabled)', '')))
    expect(strangers, 'controls that are not on the map').toEqual([])
  })
}

for (const s of MAP.filter(s => s.controls)) for (const size of ['desktop', 'phone']) for (const c of s.controls.filter(c => (!c.on || c.on === size) && !c.skip && !c.idle)) {
  test(`${s.screen}, ${size}: ${c.name}, there and back`, async ({ page }) => {
    await open(page, s, size)
    const it = page.locator(c.at).filter({ visible: true }).first(), before = await page.evaluate(() => location.href)
    await it.scrollIntoViewIfNeeded()
    const y = await page.evaluate(() => scrollY)
    if (c.choose) await it.selectOption(c.choose)
    else if (c.key) await it.press(c.key)
    else if (c.type) await it.fill(c.type)
    else await it.click()
    if (c.leaves) { await expect(page.locator('h1')).toHaveText(new RegExp('^(' + c.leaves + ')$')); await page.waitForLoadState('networkidle') } else await page.waitForFunction(c.gives)
    if (c.back === 'browser') {
      await page.goBack()
      await settled(page, s.ready)
      expect(await page.evaluate(() => location.href)).toBe(before)
      if (c.leaves) await expect.poll(async () => Math.abs(await page.evaluate(() => scrollY) - y), { message: 'back in the same place' }).toBeLessThan(60)
      return
    }
    if (c.back === 'escape') { await page.keyboard.press('Escape'); await expect(page.locator('.st-menu')).toHaveCount(0); await expect(it).toBeFocused() }
    if (c.back === 'zone') { await page.locator('.sn-toast button').click(); await expect(it).toHaveValue(''); return }
    if (c.back === 'clear') await it.fill('')
    if (c.back === 'undo') await page.locator('.sn-toast button').click()
    if (c.back === 'again') await page.locator(c.again || c.at).filter({ visible: true }).first().click()
    if (c.back) await expect.poll(() => page.evaluate(c.gives)).toBe(false)
    expect(await page.evaluate(() => location.href)).toBe(before)
  })
}
