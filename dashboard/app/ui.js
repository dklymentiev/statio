// The parts every page is made of. Colours, radii and type come from the shared kit.
import { ICONS } from './icons.js'
import { app, report, ready, save, settings, sites, zone } from './data.js'

export const $ = s => document.querySelector(s)
const put = (e, props, kids) => { for (const [k, v] of Object.entries(props)) set(e, k, v); e.append(...kids.flat(9).filter(x => x != null && x !== false)); return e }
function set(e, k, v) {
  if (k.startsWith('aria-') && v != null) return e.setAttribute(k, String(v))
  if (v == null || v === false) return
  if (k.startsWith('on')) e.addEventListener(k.slice(2), v)
  else e.setAttribute(k, v === true ? '' : v)
}
export const h = (tag, props = {}, ...kids) => put(document.createElement(tag), props, kids)
export const svg = (tag, props = {}, ...kids) => put(document.createElementNS('http://www.w3.org/2000/svg', tag), props, kids)
export const ico = name => svg('svg', { class: 'st-ico', viewBox: '0 0 24 24', fill: 'none', stroke: 'currentColor', 'stroke-width': 2, 'stroke-linecap': 'round', 'stroke-linejoin': 'round', 'aria-hidden': 'true' }, ICONS[name].map(([t, a]) => svg(t, a)))
export const say = text => { $('#said').textContent = text }

/** A short message at the bottom, with a way back when something was put away. */
let toastTimer
export function toast(text, undo) {
  $('.sn-toast')?.remove()
  const t = h('div', { class: 'sn-toast st-toast', role: 'status' }, text, undo && h('button', { onclick: () => { t.remove(); undo() } }, 'Undo'))
  document.body.append(t)
  requestAnimationFrame(() => t.classList.add('is-on'))
  clearTimeout(toastTimer)
  toastTimer = setTimeout(() => t.remove(), 6000)
}

export const num = n => Math.round(n).toLocaleString('en-US')
/** The word for so many: 1 visit, 2 visits. */
export const word = (n, one, more = one + 's') => Math.round(n) === 1 ? one : more
export const usd = n => '$' + num(n)
export const pct = (a, b, d = 1) => b ? !a ? '0%' : (100 * a / b).toFixed(100 * a / b < 10 ? d : 0) + '%' : ''
export const dur = ms => {
  const s = Math.round(ms / 1000)
  if (s >= 5400) return Math.round(s / 3600) + ' h'
  return s < 60 ? s + ' s' : Math.floor(s / 60) + ' min' + (s % 60 ? ' ' + s % 60 + ' s' : '')
}
/** A point of a line: an hour, a day, or a week by its first day. It comes in the time of the report already, so it is not moved again. */
export function point(p, long) {
  if (p.includes('T')) return new Date(p + ':00Z').toLocaleTimeString('en-US', { hour: 'numeric', timeZone: 'UTC' })
  const d = new Date(p + 'T12:00')
  if (!long) return d.toLocaleDateString('en-US', { month: 'short', day: 'numeric' })
  return app.meta.unit === 'week' ? 'week of ' + point(p) : d.toLocaleDateString('en-US', { weekday: 'short', month: 'short', day: 'numeric' })
}
const time = parts => t => new Date(t).toLocaleString('en-US', { ...parts, timeZone: zone })
export const moment = time({ month: 'short', day: 'numeric', hour: 'numeric', minute: '2-digit' })
export const dayOf = time({ month: 'short', day: 'numeric', year: 'numeric' })
export const clock = time({ hour: 'numeric', minute: '2-digit', second: '2-digit' })
export const fullMoment = time({ weekday: 'long', month: 'long', day: 'numeric', year: 'numeric', hour: 'numeric', minute: '2-digit' })
const regions = new Intl.DisplayNames(['en'], { type: 'region' })
export const country = code => { try { return regions.of(code) } catch { return code } }

export const PERIODS = {
  today: { name: 'Today', last: 'Today', before: 'yesterday by this time', ago: 'yesterday' },
  '7d': { name: '7 days', last: 'Last 7 days', before: 'the 7 days before', ago: '7 days earlier' },
  '30d': { name: '30 days', last: 'Last 30 days', before: 'the 30 days before', ago: '30 days earlier' },
  '90d': { name: '90 days', last: 'Last 90 days', before: 'the 90 days before', ago: '90 days earlier' },
  '180d': { name: '180 days', last: 'Last 180 days', before: 'the 180 days before', ago: '180 days earlier' },
  '12m': { name: '12 months', last: 'Last 12 months', before: 'the 12 months before', ago: 'a year earlier' },
  all: { name: 'All time', last: 'All time' },
}
export const period = () => PERIODS[app.period]
export const kindName = { order: ['Orders', 'ordered'], signup: ['Sign-ups', 'signed up'], lead: ['Leads', 'left a lead'], contact: ['Contacts', 'got in touch'] }
export const channel = { search: 'Search', direct: 'Direct', ads: 'Ads', ai: 'AI chats', social: 'Social', email: 'Email', referral: 'Other sites', unknown: 'Not known' }
const DID = { purchase: 'ordered', add_to_cart: 'added to cart', checkout_start: 'started checkout', checkout_opened: 'started checkout', outbound_click: 'left by a link', phone_click: 'tapped the phone', email_click: 'clicked the email', sign_up: 'signed up', signup: 'signed up' }
export const said = event => DID[event] || event.replace(/_/g, ' ')

/** Stands where a change would: the place is always taken, so the page does not jump from period to period. */
export const noChange = () => h('span', { class: 'st-delta is-none', title: 'There is no whole period before this one to compare with' }, 'n/a')
/** A percentage of a handful says nothing: below twenty the change is given as a number. */
export function delta([now, was], money) {
  if (!app.meta.compare) return noChange()
  const show = money ? usd : num, d = now - was
  if (!d) return h('span', { class: 'st-delta is-none' }, 'same')
  const size = was < 20 ? show(Math.abs(d)) : now >= 10 * was ? Math.round(now / was) + ' times' : Math.abs(100 * d / was).toFixed(0) + '%'
  return h('span', { class: 'st-delta', title: 'was ' + show(was) }, ico(d > 0 ? 'ArrowUpRight' : 'ArrowDownRight'), h('span', { class: 'st-said' }, d > 0 ? 'up ' : 'down '), size)
}

const tip = $('#tip')
export function showTip(x, y, rows) {
  tip.replaceChildren(...rows.filter(Boolean).map(r => h('div', {}, r)))
  tip.hidden = false
  const w = tip.offsetWidth
  tip.style.left = Math.max(8, Math.min(innerWidth - w - 8, x - w / 2)) + 'px'
  tip.style.top = Math.max(8, y - tip.offsetHeight - 14) + 'px'
}
export const hideTip = () => { tip.hidden = true }

export const seg = (items, on, pick, label) => h('div', { class: 'sn-seg', role: 'group', 'aria-label': label }, items.map(([k, l]) => h('button', { class: k === on ? 'is-on' : null, 'aria-pressed': k === on, onclick: () => pick(k) }, l)))
export const empty = text => h('p', { class: 'sn-empty st-empty' }, text)
export const note = (...kids) => h('p', { class: 'st-note' }, kids)

/** A question mark that opens an explanation. Esc, a press outside and scrolling close it; the browser does the first two. */
export function help(about, ...lines) {
  const box = h('div', { class: 'st-help', popover: 'auto', role: 'note' }, lines.map(l => h('p', {}, l)))
  const button = h('button', { class: 'st-ask', type: 'button', 'aria-label': 'What is this: ' + about, 'aria-expanded': 'false' }, ico('CircleHelp'))
  const close = () => box.hidePopover()
  button.popoverTargetElement = box
  box.addEventListener('toggle', e => {
    const open = e.newState === 'open'
    button.setAttribute('aria-expanded', open)
    if (!open) return removeEventListener('scroll', close)
    const at = button.getBoundingClientRect()
    box.style.left = Math.max(12, Math.min(at.left - 12, innerWidth - box.offsetWidth - 12)) + 'px'
    box.style.top = (at.bottom + 8 + box.offsetHeight > innerHeight ? Math.max(12, at.top - 8 - box.offsetHeight) : at.bottom + 8) + 'px'
    addEventListener('scroll', close, { once: true, passive: true })
  })
  return [button, box]
}

/** A part of the page that needs reports: drawn at once when they are here, otherwise when they come. */
export function later(names, draw) {
  const have = names.map(ready)
  if (have.every(Boolean)) return h('div', { class: 'st-part' }, draw(...have.map(r => r.data)))
  const box = h('div', { class: 'st-part is-waiting', 'aria-busy': 'true' })
  const load = () => Promise.all(names.map(report)).then(all => {
    box.classList.remove('is-waiting')
    box.removeAttribute('aria-busy')
    box.style.minHeight = ''
    if (box.isConnected) box.replaceChildren(...[draw(...all.map(r => r.data))].flat(9).filter(Boolean))
  }).catch(e => {
    console.error(e)
    box.classList.remove('is-waiting')
    box.replaceChildren(h('div', { class: 'sn-group' }, h('p', { class: 'sn-empty st-empty' }, 'This did not load. ', h('button', { class: 'sn-btn sn-btn--ghost', onclick: () => { box.classList.add('is-waiting'); load() } }, 'Try again'))))
  })
  load()
  return box
}

// What does not fit in its line: the whole text on hover, and the row opens by a press.
const isCut = td => [td, ...td.querySelectorAll('.st-cut, .st-under')].some(x => x.offsetWidth && getComputedStyle(x).display !== 'inline' && x.scrollWidth > x.clientWidth + 1)
addEventListener('pointerover', e => { const td = e.target.closest?.('.st-t td'); if (td && isCut(td)) td.title = td.innerText.replace(/\s+/g, ' ').trim() })
addEventListener('click', e => {
  const td = e.target.closest?.('.st-t td')
  if (!td || e.target.closest('a, button') || td.parentNode.matches('.is-open-able')) return
  const tr = td.parentNode
  if (tr.matches('.is-full') || [...tr.children].some(isCut)) tr.classList.toggle('is-full')
})

export const cell = (v, c) => h('td', { class: c }, v)
/** The name and its bar share one line; on a phone the bar is a thin line along the bottom of the row. */
export const named = (name, share) => h('td', { class: 'st-b' }, h('div', { class: 'st-in' }, h('span', { class: 'st-name' }, name.nodeType ? name : h('span', { class: 'st-cut' }, name)), share != null && h('div', { class: 'st-bar' }, h('i', { style: `width:${Math.max(1, 100 * share)}%` }))))

// The one table of the admin. It draws only the rows of the open page; a table longer than the smallest
// size gets the pager by itself, and the chosen size is remembered for that table in the account.
const SIZES = [10, 25, 50, 100]
// The shape of a table that is not the plain one of ten rows: lined has a small line in each row, tall and under
// have a second line under the name on a phone. A table without pages (least) is never shorter than so many rows.
const CHANNELS = Object.keys(channel).length
const SHAPES = {
  pages: { kind: 'is-lined is-tall', size: 25 }, sites: { kind: 'is-lined is-tall', least: sites.length }, 'overview:pages': { kind: 'is-lined' }, visits: { kind: 'is-under' },
  'overview:channels': { least: CHANNELS }, 'sources:channels': { least: CHANNELS }, 'sources:tags': { kind: 'is-under' }, 'results:did': { least: CHANNELS }, 'results:channels': { least: CHANNELS }, 'results:events': { kind: 'is-lined' }, 'visits:all': { kind: 'is-under', size: 25 }, 'visit:steps': { kind: 'is-under' }, leads: { kind: 'is-under', size: 25 },
  // The parts of one visit do not change while they are looked at: a short one is as high as it is.
  'visit:mouse': { fit: true }, 'visit:signs': { fit: true }, 'visit:others': { fit: true },
}
/** A row that opens to the rows under it. Which are open is kept with the place in the history, under the key. */
export function openable(key, id, label, cells, more, share) {
  const opened = () => (turned[key] || '').split(' ').filter(Boolean), button = h('button', {}, ico('ChevronRight'), h('span', { class: 'st-cut' }, label))
  const draw = () => { const on = opened().includes(id); button.setAttribute('aria-expanded', on); more.forEach(r => { r.hidden = !on }) }
  const press = e => { if (e.target.closest('a')) return; const now = new Set(opened()); now.delete(id) || now.add(id); turned[key] = [...now].join(' '); draw() }
  draw()
  return [h('tr', { class: 'is-open-able', onclick: press }, named(button, share), cells), ...more]
}
/** How many rows a table takes, whether it has that many or not, so its height is known before its figures are. */
export function shape(name) {
  const { kind = '', size = 10, least, fit } = SHAPES[name] || {}
  return { kind, fit, paged: !least, rows: least || (SIZES.includes(settings.rows[name]) ? settings.rows[name] : size) }
}
// Where each table was turned to, so that Back returns to the same rows: see remember() in main.js.
export const turned = {}
export function table(name, heads, list, row, { extra = '', none = 'Nothing in this period.', ask } = {}) {
  const { kind, fit, rows, paged: pages } = shape(name), paged = pages && !(fit && list.length <= SIZES[0]), body = h('tbody'), rest = h('tr'), foot = h('div', { class: 'sn-pager' }), counted = () => ask ? all : list.length
  let all = 0, asked, size = paged || !fit ? rows : list.length, from = turned[name] < counted() || ask ? turned[name] || 0 : 0
  // The buttons stay under the finger when the page of the table changes its height.
  const go = to => { const y = foot.getBoundingClientRect().top; from = Math.max(0, to); fill(); scrollBy({ top: foot.getBoundingClientRect().top - y, behavior: 'instant' }) }
  const step = (icon, title, to, off) => h('button', { class: 'sn-pager__b', 'aria-label': title, title, disabled: off, onclick: () => { go(to); (foot.querySelector(`[aria-label="${title}"]:not(:disabled)`) || foot.querySelector('button:not(:disabled)'))?.focus({ preventScroll: true }) } }, ico(icon))
  const resize = e => { size = Number(e.target.value); save({ rows: { ...settings.rows, [name]: size } }); go(Math.floor(from / size) * size); foot.querySelector('select').focus({ preventScroll: true }) }
  // The rows of a long list come from the server a page at a time. Until they are here the old ones stay.
  function fetched() {
    const name = ask(from, size), have = ready(name)
    asked = name
    if (have) { list = have.data.rows; all = have.data.total; return true }
    const mine = () => asked === name && body.isConnected, where = () => foot.contains(document.activeElement) ? document.activeElement.getAttribute('aria-label') || 'select' : null
    body.parentNode?.setAttribute('aria-busy', 'true')
    report(name).then(() => { if (!mine()) return; const at = where(); fill(); if (at) (at !== 'select' && foot.querySelector(`[aria-label="${at}"]:not(:disabled)`) || foot.querySelector('select')).focus({ preventScroll: true }) },
      () => { if (mine()) { body.parentNode.removeAttribute('aria-busy'); body.replaceChildren(h('tr', {}, h('td', { class: 'st-none', colspan: heads.length }, 'Could not load this. ', h('button', { class: 'st-more-link', onclick: fill }, 'Try again')))); rest.hidden = false; rest.style.height = `calc(${size - 1} * var(--row))` } })
    return false
  }
  function fill() {
    hideTip()
    if (ask && !fetched()) { if (!body.rows.length) { rest.hidden = false; rest.style.height = `calc(${size} * var(--row))`; pager(0, 'Loading') } return }
    const total = counted()
    if (ask && total && from >= total) { from = Math.floor((total - 1) / size) * size; return fill() }
    body.parentNode?.removeAttribute('aria-busy')
    const shown = paged && !ask ? list.slice(from, from + size) : list, left = size - Math.max(1, shown.length)
    body.replaceChildren(...shown.map(row).flat(9).filter(Boolean))
    if (!total) body.append(h('tr', {}, h('td', { class: 'st-none', colspan: heads.length }, none)))
    // The rows that are not there keep their place, so the card is as high on a quiet day as on any other.
    rest.hidden = left < 1
    rest.style.height = `calc(${left} * var(--row))`
    if (!paged) return
    turned[name] = from
    pager(total)
  }
  function pager(total, instead) {
    foot.classList.toggle('is-stuck', size > SIZES[0])
    const last = Math.max(0, Math.ceil(total / size) - 1) * size
    foot.replaceChildren(
      h('span', { class: 'sn-pager__n', role: 'status' }, total ? `${num(from + 1)}-${num(Math.min(total, from + size))} of ${num(total)}` : instead || 'None'),
      h('label', {}, 'Rows ', h('select', { onchange: resize }, SIZES.map(x => h('option', { value: x, selected: x === size }, x)))),
      h('span', { class: 'sn-pager__s' }, step('ChevronsLeft', 'First page', 0, !from), step('ChevronLeft', 'Previous page', from - size, !from), step('ChevronRight', 'Next page', from + size, from >= last), step('ChevronsRight', 'Last page', last, from >= last)))
  }
  fill()
  return h('div', { class: 'st-table' }, h('table', { class: `st-t ${kind} ${extra}`.replace(/ +/g, ' ').trim() }, h('thead', {}, h('tr', {}, heads.map(([t, c]) => h('th', { class: c, scope: 'col' }, t)))), body, h('tfoot', { 'aria-hidden': 'true' }, rest)), paged && foot)
}

function ticks(max) {
  const p = 10 ** Math.floor(Math.log10(max || 1)), step = [1, 2, 5, 10].map(m => m * p / 2).find(s => max / s <= 4 && s >= 1) || Math.max(1, p), out = []
  for (let v = 0; v < max + step; v += step) out.push(v)
  return out
}
/** A chart of lines over the points of the period: [{ values, color }], and the words of the tooltip. */
export function lines(points, series, show, words) {
  const box = h('div', { class: 'st-chart' }), max = Math.max(1, ...series.flatMap(s => s.values))
  const paint = () => {
    const W = box.clientWidth, H = box.clientHeight
    if (!W) return
    const L = 44, B = 22, T = 6, t = ticks(max), top = t.at(-1), n = points.length
    const x = i => L + (W - L - 6) * (n < 2 ? .5 : i / (n - 1)), y = v => T + (H - B - T) * (1 - v / top)
    const s = svg('svg', { viewBox: `0 0 ${W} ${H}`, role: 'img', 'aria-label': 'A chart; the same figures are in the table below' })
    for (const v of t) s.append(svg('line', { x1: L, x2: W, y1: y(v), y2: y(v), stroke: 'var(--sn-rule-2)' }), svg('text', { x: L - 8, y: y(v) + 4, 'text-anchor': 'end' }, show(v)))
    const every = Math.ceil(n / (W < 500 ? 4 : 8))
    points.forEach((p, i) => i % every || s.append(svg('text', { x: x(i), y: H - 4, 'text-anchor': i ? 'middle' : 'start' }, point(p))))
    for (const { values, color } of series) {
      if (values.length === 1) s.append(svg('circle', { cx: x(0), cy: y(values[0]), r: 3.5, fill: color }))
      else s.append(svg('polyline', { points: values.map((v, i) => x(i) + ',' + y(v)).join(' '), fill: 'none', stroke: color, 'stroke-width': 2, 'stroke-linejoin': 'round', 'stroke-linecap': 'round' }))
    }
    for (const { values, dots } of series) dots?.forEach((d, i) => d > 0 && s.append(svg('circle', { cx: x(i), cy: y(values[i]), r: 4.5, fill: 'var(--sn-on)', stroke: 'var(--sn-surface)', 'stroke-width': 1.5 })))
    const cross = svg('line', { y1: T, y2: H - B, stroke: 'var(--sn-ink-faint)', visibility: 'hidden' })
    s.append(cross)
    const at = e => {
      const r = box.getBoundingClientRect(), i = Math.max(0, Math.min(n - 1, Math.round((e.clientX - r.left - L) / (W - L - 6) * (n - 1))))
      cross.setAttribute('x1', x(i)); cross.setAttribute('x2', x(i)); cross.setAttribute('visibility', 'visible')
      showTip(r.left + x(i), r.top + 20, words(i))
    }
    s.addEventListener('pointermove', at)
    s.addEventListener('pointerdown', at)
    s.addEventListener('pointerleave', () => { cross.setAttribute('visibility', 'hidden'); hideTip() })
    box.replaceChildren(s)
  }
  new ResizeObserver(paint).observe(box)
  return box
}

/** A small line in a table row: people point by point, a green dot where a goal event happened. */
export function spark(points, line, cls = '') {
  if (!line) return h('div', { class: 'st-spark ' + cls })
  const W = 200, H = 36, now = line.now.slice(0, app.meta.begun), n = now.length, top = Math.max(1, ...now)
  const x = i => 3 + (W - 6) * i / Math.max(1, n - 1), y = v => H - 4 - (H - 9) * v / top, dot = (i, color) => svg('path', { d: `M${x(i)} ${y(now[i])}h.01`, stroke: color, 'stroke-width': 6, 'stroke-linecap': 'round', 'vector-effect': 'non-scaling-stroke' })
  const path = now.map((v, i) => x(i) + ',' + y(v)).join(' ')
  const s = svg('svg', { viewBox: `0 0 ${W} ${H}`, preserveAspectRatio: 'none', role: 'img', 'aria-label': (line.what ? 'Times' : 'People') + ', from ' + num(now[0]) + ' to ' + num(now[n - 1]) + ', at most ' + num(top) },
    svg('polygon', { points: `${x(0)},${H - 2} ${path} ${x(n - 1)},${H - 2}`, fill: 'var(--sn-inset)' }),
    svg('polyline', { points: path, fill: 'none', stroke: 'var(--sn-data)', 'stroke-width': 1.5, 'stroke-linejoin': 'round', 'vector-effect': 'non-scaling-stroke' }),
    n === 1 && dot(0, 'var(--sn-data)'), now.map((_, i) => line.got?.[i] > 0 && dot(i, 'var(--sn-on)')))
  const box = h('div', { class: 'st-spark ' + cls }, s)
  const at = e => {
    const r = box.getBoundingClientRect(), i = Math.max(0, Math.min(n - 1, Math.round((e.clientX - r.left) / r.width * (n - 1)))), got = line.got?.[i]
    showTip(r.left + r.width * x(i) / W, r.top, [[h('b', {}, num(now[i])), ` ${line.what || 'people'}, ` + point(points[i], true)], got > 0 && [h('b', {}, num(got)), got > 1 ? ' goal events' : ' goal event']])
  }
  box.addEventListener('pointermove', at)
  box.addEventListener('pointerdown', at)
  box.addEventListener('pointerleave', hideTip)
  return box
}
