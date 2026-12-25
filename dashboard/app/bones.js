// What stands in the place of a card while it loads: the same card, as high as it is going to be, with grey bars.
import { app } from './data.js'
import { h, shape } from './ui.js'

const screen = () => innerWidth <= 760 ? 2 : innerWidth <= 1150 ? 1 : 0
// The cards that are a table: as many rows as are chosen for it, the same as when it is full.
const TABLES = {
  'overview:Top pages': 'overview:pages', 'overview:Top sources': 'overview:sources', 'overview:Channels': 'overview:channels', 'overview:Recent visits': 'visits', 'overview:Countries': 'overview:countries', 'overview:What people do in a row': 'overview:row', 'sites:list': 'sites',
  ...Object.fromEntries(['pages', 'sources:channels', 'sources:domains', 'sources:tags', 'results:did', 'results:channels', 'results:events', 'results:feed', 'outbound:sites', 'outbound:pages', 'visits:all', 'visit:steps', 'traffic:who', 'traffic:networks', 'traffic:why', 'traffic:signs', 'traffic:bots', 'traffic:longest', 'leads'].map(n => [n, n])),
}
// Of the others, the usual height of a full card on a wide screen, a narrow one and a phone, and of the note under it. It is
// used until the site has been seen once; after that its own heights are known.
const USUAL = {
  'overview:Day by day': [429, 429, 354], 'overview:Where from and where to': [520, 520, 1444], 'overview:What changed': [332, 332, 411], 'page:line': [461, 565, 492], 'page:way': [546, 546, 1036], 'sites:figures': [116, 220, 266], 'traffic:chart': [429, 429, 460], 'traffic:back': [429, 429, 438], 'visit:figures': [86, 86, 144], 'lead:facts': [152, 152, 250], 'lead:from': [214, 214, 380], 'results:way': [195, 195, 347], 'results:own': [220, 220, 309],
}
// And of the notes under a table: on a wide screen, and on a phone when they take more lines there.
const NOTES = { 'overview:Recent visits': 32, 'overview:Top pages': 32, 'overview:Top sources': 32, 'sources:channels': [65, 105], 'sources:domains': [32, 53], 'sources:tags': [32, 53], 'results:did': 32, 'results:feed': [32, 53] }
const notes = id => { const n = NOTES[id] ?? 0; return n.length ? n[screen() === 2 ? 1 : 0] : n }
const usual = id => [USUAL[id]?.[screen()] ?? 300, notes(id)]

const STORE = 'statio-heights'
let known = {}
try { known = JSON.parse(localStorage.getItem(STORE)) || {} } catch { /* a broken store is an empty one */ }
// A quiet day has fewer rows than a month, so the period counts too; one not seen yet takes the last heights of the site.
const place = () => app.site + '|' + screen(), now = () => place() + '|' + app.period
const last = id => known[now()]?.[id] || known[place()]?.[id] || usual(id)
/** Remembers how high the cards of this site are, so the next time they load at that height. */
export function learnHeights() {
  if (document.querySelector('.is-waiting')) return
  const seen = {}
  document.querySelectorAll('[data-keep]').forEach(e => {
    const all = e.getBoundingClientRect().height, body = TABLES[e.dataset.keep] ? e.querySelector('.st-table') : e.matches('.st-part') && e.firstElementChild, inner = body ? body.getBoundingClientRect().height : all
    seen[e.dataset.keep] = [Math.round(all * 10) / 10, Math.round((all - inner) * 10) / 10]
  })
  if (!Object.keys(seen).length) return
  for (const key of [place(), now()]) known[key] = { ...known[key], ...seen }
  try { localStorage.setItem(STORE, JSON.stringify(known)) } catch { /* no room: the usual heights serve */ }
}

const row = () => h('div', { class: 'st-bone' }, h('i'), h('i'))
/** The bars of one card. The light in all of them runs in step, whenever each was made. */
export function bones(id) {
  const [all, under] = last(id), high = all - under, name = TABLES[id], box = h('div', { class: 'st-bones', 'aria-hidden': 'true' })
  if (name) {
    const { kind, rows, paged } = shape(name)
    box.className = `st-bones is-table ${kind}`
    box.append(h('div', { class: 'st-bone is-head' }, h('i'), h('i')), ...[...Array(rows)].map(row), paged ? h('div', { class: 'st-bone is-pager' }) : '')
    inStep(box)
    return { box, all: 0, under }
  }
  box.style.height = high + 'px'
  if (id === 'overview:Day by day' || id === 'page:line' || id === 'traffic:chart' || id === 'traffic:back') box.append(h('div', { class: 'st-bone is-figures' }, [...Array(5)].map(() => h('i'))), h('div', { class: 'st-bone is-chart' }, [...Array(5)].map(() => h('i'))))
  else if (id === 'sites:figures' || id === 'visit:figures') box.append(h('div', { class: 'st-bone is-figures' }, [...Array(5)].map(() => h('i'))))
  else box.append(...[...Array(Math.ceil(high / 36))].map(row))
  inStep(box)
  return { box, all }
}
// All the bars put on the page in one go take one and the same moment: building them takes some milliseconds.
let moment
export const inStep = e => {
  moment ??= (queueMicrotask(() => { moment = undefined }), performance.now() % 1500)
  e.style.setProperty('--at', -moment + 'ms')
}
export function waiting(id) {
  const { box, all, under } = bones(id), part = h('div', { class: 'st-part is-waiting', 'data-keep': id, 'aria-busy': 'true' }, box)
  if (all) part.style.minHeight = all + 'px'
  else if (under > 1) part.append(h('div', { style: `flex:none;height:${under}px` }))
  return part
}
