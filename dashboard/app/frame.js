// The frame around every page: the menu, the site and the theme. The reports (main.js) and the settings (settings.js) stand in it.
import { ALL, address, app, guestMay, isGuest, onlyGuest, siteName, sites } from './data.js'
import { $, h, ico } from './ui.js'

// '#name' is a report, the rest is a page of its own.
const NAV = [['Dashboard', 'LayoutDashboard', '#'], ['Pages', 'FileText', '#pages'], ['Sources', 'Signpost', '#sources'], ['Results', 'Target', '#results'], ['Outbound', 'ExternalLink', '#outbound'], ['Visits', 'Footprints', '#visits'], ['Traffic', 'Users', '#traffic']]
const LOW = [['Leads', 'Inbox', '#leads'], ['Settings', 'Settings', '/sites']]
const ON_PHONE = 4 // and the rest under More

export const settingsOf = site => onlyGuest || site && site !== ALL && isGuest(site) ? '/account' : '/sites' + (site && site !== ALL ? '/' + encodeURIComponent(site) : '')
const isOn = ([, , to]) => to === (app.view === 'settings' ? '/sites' : '#' + app.view)
function link(n, cls) {
  const [label, icon, to] = n, on = isOn(n)
  return h('a', { class: cls + (on ? ' is-on is-active' : ''), href: to[0] === '#' ? address(app.site, to.slice(1)) : settingsOf(app.site), 'aria-current': on ? 'page' : null }, ico(icon), label)
}
const THEMES = [['light', 'Light'], ['dark', 'Dark'], ['blue', 'White and blue']]
/** On a phone the list opens in place of More, over the same button. */
function themeButton(over) {
  const root = document.documentElement
  const pick = id => { root.dataset.theme = id; localStorage.setItem('statio-theme', id); const b = $('[aria-haspopup][aria-expanded=true]'); closeMenu(); b?.focus() }
  const b = h('button', { class: 'sn-nav-it', 'aria-haspopup': 'true', 'aria-expanded': 'false', onclick: () => {
    if (over) closeMenu()
    menu(over || b, THEMES.map(([id, label]) => { const on = root.dataset.theme === id; return h('button', { class: 'sn-nav-it' + (on ? ' is-on' : ''), 'aria-current': on ? 'true' : null, onclick: () => pick(id) }, label) }), true)
  } }, ico('Moon'), 'Theme')
  return b
}

/** A small list over the page: closes by Escape, by a press outside, and gives the focus back. */
export let closeMenu = () => {}
function menu(button, items, above) {
  const was = button.getAttribute('aria-expanded') === 'true'
  closeMenu()
  if (was) return
  const r = button.getBoundingClientRect(), m = h('div', { class: 'st-menu' }, items)
  document.body.append(m)
  m.style.left = Math.max(8, Math.min(r.left, innerWidth - m.offsetWidth - 8)) + 'px'
  if (above) m.style.bottom = innerHeight - r.top + 8 + 'px'
  else m.style.top = r.bottom + 6 + 'px'
  button.setAttribute('aria-expanded', 'true')
  closeMenu = () => { m.remove(); button.setAttribute('aria-expanded', 'false'); closeMenu = () => {} }
  ;(m.querySelector('.is-on') || m.querySelector('a, button')).focus({ preventScroll: true })
}
addEventListener('click', e => { if (!e.target.closest('.st-menu, [aria-haspopup]')) closeMenu() })
addEventListener('keydown', e => {
  const m = $('.st-menu')
  if (!m) return
  if (e.key === 'Escape') { const b = $('[aria-haspopup][aria-expanded=true]'); closeMenu(); b?.focus() }
  const step = { ArrowDown: 1, ArrowUp: -1 }[e.key]
  if (step) { e.preventDefault(); const l = [...m.querySelectorAll('a, button')]; l[(l.indexOf(document.activeElement) + step + l.length) % l.length].focus() }
})

export function frame(openSite) {
  const may = n => n[2][0] !== '#' || !isGuest() || !sites.length || guestMay(n[2].slice(1)), nav = NAV.filter(may), low = LOW.filter(may)
  $('#nav').replaceChildren(...nav.map(n => link(n, 'sn-nav-it')))
  $('#nav2').replaceChildren(...low.map(n => link(n, 'sn-nav-it')), themeButton())
  const rest = [...nav.slice(ON_PHONE), ...low], more = h('button', { class: 'sn-tabbar__i' + (rest.some(isOn) ? ' is-on' : ''), 'aria-haspopup': 'true', 'aria-expanded': 'false', onclick: () => menu(more, rest.map(n => link(n, 'sn-nav-it')).concat(themeButton(more)), true) }, ico('Ellipsis'), 'More')
  $('#tabs').replaceChildren(...nav.slice(0, ON_PHONE).map(n => link(n, 'sn-tabbar__i')), more)
  const site = $('#site')
  site.replaceChildren(ico('Globe'), h('span', {}, siteName() || 'No sites yet'), ico('ChevronsUpDown'))
  site.disabled = !sites.length
  site.onclick = () => menu(site, [...(sites.length > 1 ? [{ id: ALL, domain: 'All sites' }] : []), ...sites].map(s => h('button', { class: 'sn-nav-it' + (s.id === app.site ? ' is-on' : ''), 'aria-current': s.id === app.site ? 'true' : null, onclick: () => openSite(s.id) }, s.domain)))
}
