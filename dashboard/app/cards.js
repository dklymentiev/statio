// The cards of a page. Each can be switched off, which moves it to the Inactive tab, and dragged to another
// place. Both are kept in the account, one set for all sites.
import { save, settings } from './data.js'
import { inStep, waiting } from './bones.js'
import { $, h, hideTip, ico, say, seg, toast } from './ui.js'

let page = '', blank = false, tab = true, ids = [], count, redraw = () => {}
/** Starts a page; draw is called when a card moves between the tabs. A blank page has every card in its place, but no figures yet. */
export function begin(name, draw, empty = false) {
  blank = empty
  if (name !== page) tab = true
  page = name
  ids = []
  count = { on: 0, off: 0 }
  redraw = draw
}
const isOn = id => settings.cards[id] ?? true
const still = change => { const y = scrollY; change(); scrollTo({ top: y, behavior: 'instant' }) }
function flip(id, title, undoing) {
  save({ cards: { ...settings.cards, [id]: !isOn(id) } })
  still(redraw)
  $('.st-onoff .is-on')?.focus({ preventScroll: true })
  if (!undoing) toast(title + (isOn(id) ? ' is back on the page' : ' moved to Inactive'), () => flip(id, title, true))
}

// A card the saved order does not know yet stands after its usual neighbour; a card this site does not
// have keeps its place in the order.
function order() {
  const l = [...(settings.order[page] || [])]
  ids.forEach((id, i) => { if (!l.includes(id)) l.splice(i ? l.indexOf(ids[i - 1]) + 1 : 0, 0, id) })
  return l
}
const twoColumns = () => innerWidth > 1150
/** Puts the cards in order. A half card with no half card next to it takes the whole row, so there are no holes. */
export function lay(grid) {
  const l = order(), cards = [...grid.children].sort((a, b) => l.indexOf(a.dataset.id) - l.indexOf(b.dataset.id)), half = c => c?.classList.contains('is-half')
  grid.append(...cards)
  for (let i = 0; i < cards.length; i++) {
    const pair = half(cards[i]) && half(cards[i + 1])
    cards[i].classList.toggle('is-lone', !pair)
    if (pair) cards[++i].classList.remove('is-lone')
  }
  $('#usual')?.toggleAttribute('hidden', !settings.order[page])
}
function place(id, target, after) {
  const l = order().filter(x => x !== id)
  l.splice(l.indexOf(target) + (after ? 1 : 0), 0, id)
  save({ order: { ...settings.order, [page]: l } })
  lay($('.st-cols'))
}
function usual() {
  const { [page]: old, ...rest } = settings.order
  save({ order: rest })
  lay($('.st-cols'))
  $('.st-onoff .is-on')?.focus({ preventScroll: true })
  toast('The cards are back in the usual order', () => { save({ order: { ...settings.order, [page]: old } }); lay($('.st-cols')) })
}

const tell = (card, name) => { const l = [...card.parentNode.children]; say(`${name}: place ${l.indexOf(card) + 1} of ${l.length}`) }
function grip(name) {
  const b = h('button', { class: 'st-grip', 'aria-label': 'Move ' + name, title: 'Drag to move, or use the arrow keys' }, ico('GripVertical'))
  const card = () => b.closest('section')
  let d = null
  const unmark = () => d.grid.querySelectorAll('.is-before, .is-after').forEach(x => x.classList.remove('is-before', 'is-after'))
  const over = e => {
    const t = document.elementFromPoint(e.clientX, e.clientY)?.closest('.st-cols > section')
    if (!t || t.parentNode !== d.grid) return
    unmark()
    d.to = null
    if (t === card()) return
    const q = t.getBoundingClientRect(), side = twoColumns() && !t.classList.contains('is-lone'), after = side ? e.clientX > q.left + q.width / 2 : e.clientY > q.top + q.height / 2
    d.to = [t.dataset.id, after]
    t.classList.add(after ? 'is-after' : 'is-before')
  }
  const stop = keep => {
    if (!d) return
    const { grid, ghost, to, y, on, key, timer } = d
    removeEventListener('keydown', key, true)
    clearInterval(timer)
    if (on) { unmark(); ghost.remove(); grid.classList.remove('is-moving'); card().classList.remove('is-held') }
    d = null
    if (!on) return
    if (keep && to) { place(card().dataset.id, ...to); tell(card(), name); scrollTo({ top: card().getBoundingClientRect().top + scrollY - 90, behavior: 'instant' }) } else scrollTo({ top: y, behavior: 'instant' })
    b.focus({ preventScroll: true })
  }
  // While a card moves, the cards shrink to their titles, so the whole page is in reach.
  const start = e => {
    d.on = true
    hideTip()
    d.grid.classList.add('is-moving')
    card().classList.add('is-held')
    d.ghost = h('div', { class: 'st-ghost' }, name)
    document.body.append(d.ghost)
    const q = card().getBoundingClientRect()
    scrollBy({ top: q.top + q.height / 2 - e.clientY, behavior: 'instant' })
    d.last = e
    d.timer = setInterval(() => { const y = d.last.clientY, edge = y < 70 ? -8 : y > innerHeight - 100 ? 8 : 0; if (edge) { scrollBy({ top: edge, behavior: 'instant' }); over(d.last) } }, 16)
  }
  b.addEventListener('pointerdown', e => {
    if (e.button) return
    b.setPointerCapture(e.pointerId)
    const key = k => { if (k.key === 'Escape') { k.preventDefault(); k.stopPropagation(); stop(false) } }
    d = { grid: card().parentNode, x0: e.clientX, y0: e.clientY, y: scrollY, on: false, key }
    addEventListener('keydown', key, true)
  })
  b.addEventListener('pointermove', e => {
    if (!d) return
    if (!d.on) { if (Math.hypot(e.clientX - d.x0, e.clientY - d.y0) < 6) return; start(e) }
    d.ghost.style.transform = `translate(${Math.min(e.clientX + 12, innerWidth - d.ghost.offsetWidth - 8)}px, ${e.clientY - 20}px)`
    d.last = e
    over(e)
  })
  b.addEventListener('pointerup', () => stop(true))
  b.addEventListener('pointercancel', () => stop(false))
  b.addEventListener('keydown', e => {
    const step = { ArrowUp: -1, ArrowLeft: -1, ArrowDown: 1, ArrowRight: 1 }[e.key]
    if (!step || d) return
    e.preventDefault()
    const c = card(), t = step < 0 ? c.previousElementSibling : c.nextElementSibling
    if (!t) return
    place(c.dataset.id, t.dataset.id, step > 0)
    tell(c, name)
    b.focus({ preventScroll: true })
    c.scrollIntoView({ block: 'nearest', behavior: 'instant' })
  })
  return b
}

// While a card loads it is as high as it was before, so what stands below it does not jump up and down.
// What it shows stays in it, the figures of the period before or the grey bars, but never another site's.
let held = {}
export function hold(sameSite) {
  held = {}
  document.querySelectorAll('.st-cols [data-keep]').forEach(p => { held[p.dataset.keep] = { height: p.getBoundingClientRect().height, old: sameSite ? [...p.childNodes] : [] } })
}
/** A card, or nothing when it belongs to the other tab. fill gives its content and runs only when shown. */
export function card(key, name, { note, half } = {}, fill) {
  const id = page + ':' + key, on = isOn(id)
  count[on ? 'on' : 'off']++
  ids.push(id)
  if (on !== tab) return null
  const body = blank ? waiting(id) : fill()
  body.dataset.keep = id
  if (!blank && body.matches('.is-waiting')) {
    const like = waiting(id), old = held[id]?.old || []
    body.style.minHeight = held[id] ? held[id].height + 'px' : like.style.minHeight
    body.replaceChildren(...(old.length ? old : like.childNodes))
    body.querySelectorAll('.st-bones').forEach(inStep)
  }
  return h('section', { class: 'sn-section' + (half ? ' is-half' : ''), 'data-id': id },
    h('div', { class: 'st-card' }, h('h2', { class: 'sn-section__title' }, name, note && h('small', {}, note)), grip(name),
      h('label', { class: 'sn-switch', title: on ? 'Move to Inactive' : 'Put back on the page' }, h('input', { type: 'checkbox', role: 'switch', checked: on, 'aria-label': 'Show ' + name, onchange: () => flip(id, name) }))),
    body)
}
/** The two tabs and the cards of the open one. */
export function grid(cards) {
  const shown = cards.filter(Boolean), box = h('div', { class: 'st-cols' }, shown)
  return [
    h('div', { class: 'st-tools st-onoff' }, seg([[true, 'Active ' + count.on], [false, 'Inactive ' + count.off]], tab, k => { tab = k; still(redraw) }, 'Cards'), h('button', { id: 'usual', class: 'st-usual', hidden: true, onclick: usual }, ico('Undo2'), 'Usual order')),
    shown.length ? box : h('p', { class: 'sn-empty' }, tab ? 'Every card of this page is in Inactive.' : 'Every card is on the page.'),
  ]
}
