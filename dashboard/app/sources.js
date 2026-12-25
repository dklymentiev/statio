// Sources: where people come from, by channel or by domain, and what the tagged links brought.
import { waiting } from './bones.js'
import { app, isGuest } from './data.js'
import { cell, channel, delta, dur, h, kindName, named, note, num, openable, pct, seg, table, turned, usd } from './ui.js'

const ENOUGH = 20 // people; a share of fewer says nothing
const ORIGINS = 25 // shown inside an open channel, the rest are one press away under Domains
const ABOUT = { direct: 'Typed the address, a bookmark, or the source was hidden', unknown: 'The result was reported by a server and cannot be tied to a visit. Often an ad blocker' }
export const sourceName = d => d === '(direct)' ? 'Direct visit' : d === 'unknown' ? 'Not known' : d

const stored = (key, value) => { try { if (value !== undefined) localStorage.setItem(key, value); return localStorage.getItem(key) } catch { return null } }
const by = () => stored('statio-sources') === 'domains' ? 'domains' : 'channels'
const cut = pick => seg([['channels', 'Channels'], ['domains', 'Domains']], by(), pick, 'Channels or domains')
const share = (n, of) => of >= ENOUGH && n ? pct(n, of) : ''
const count = n => n ? num(n) : h('span', { class: 'st-delta is-none' }, '0')

const heads = first => [[first], ['People'], ['Change', 'is-change'], ['Visits', 'is-wide is-extra'], ['Pages a visit', 'is-wide is-extra'], ...(app.main ? [[kindName[app.main][0]], ['Of people', 'is-wide']] : []), ...(app.money ? [['Money', 'is-wide']] : [])]
// What a server reported has no opened pages, and a share of such people would be a share of the buyers only.
const figures = r => [cell(num(r.people[0])), cell(delta(r.people), 'is-change'), cell(r.visits[0] ? num(r.visits[0]) : '', 'is-wide is-extra'), cell(r.views[0] ? (r.views[0] / r.visits[0]).toFixed(1) : '', 'is-wide is-extra'),
  app.main && [cell(count(r[app.main][0])), cell(r.channel === 'unknown' ? '' : share(r[app.main][0], r.people[0]), 'is-wide')], app.money && cell(r.money[0] ? usd(r.money[0]) : '', 'is-wide')]

/** A channel, and under it the names it is made of. */
function channelRows(c, most, toDomains) {
  const name = channel[c.channel] || c.channel, inside = ABOUT[c.channel] ? [] : c.origins.filter(o => o.people[0] || (app.main && o[app.main][0]))
  if (!inside.length) return h('tr', { class: 'is-flat' }, named(name, c.people[0] / most), figures(c))
  const rest = inside.length - ORIGINS
  const more = inside.slice(0, ORIGINS).map(o => h('tr', { class: 'is-sub' }, cell(h('span', { class: 'st-name' }, o.origin)), figures(o)))
  if (rest > 0) more.push(h('tr', { class: 'is-sub' }, h('td', { colspan: heads('').length }, h('button', { class: 'st-link', onclick: toDomains }, `${num(rest)} more, see Domains`))))
  return openable('sources:open', c.channel, name, figures(c), more, c.people[0] / most)
}
const came = r => r.people[0] || (app.main && r[app.main][0])
function byChannel(all, toDomains) {
  const list = all.filter(came), most = Math.max(1, ...list.map(c => c.people[0]))
  return [h('div', { class: 'sn-group' }, table('sources:channels', heads('Channel'), list, c => channelRows(c, most, toDomains), { none: 'Nobody came in this period.' })),
    Object.keys(ABOUT).filter(c => c !== 'unknown' || !isGuest()).map(c => note(h('b', {}, channel[c] + '. '), ABOUT[c] + '.'))]
}
function byDomain(all) {
  const list = all.filter(came), most = Math.max(1, ...list.map(d => d.people[0]))
  return [h('div', { class: 'sn-group' }, table('sources:domains', [...heads('Domain').slice(0, 1), ['Channel', 'is-wide is-extra'], ...heads('').slice(1)], list, d => h('tr', {}, named(sourceName(d.domain), d.people[0] / most), cell(sourceName(d.domain) === d.domain ? channel[d.channel] || d.channel : '', 'is-wide is-extra'), figures(d)), { none: 'Nobody came in this period.' })),
    note('A name without a dot, google for one, is the tag in the link they pressed, not an address.')]
}

/** What the links with UTM tags brought, against any event the site sends. */
function tagged(list) {
  const times = {}
  for (const t of list) for (const [k, d] of Object.entries(t.did)) times[k] = (times[k] || 0) + d.times[0] + d.times[1]
  const events = Object.keys(times).sort((a, b) => times[b] - times[a] || a.localeCompare(b)), key = 'statio-count-' + app.site, usual = { order: 'purchase', signup: 'sign_up' }[app.main]
  const on = () => [stored(key), usual, events[0]].find(k => events.includes(k))
  const body = h('div', { class: 'st-part st-tagged', 'data-keep': 'sources:tags' })
  function fill() {
    const did = t => t.did[on()] || { people: [0, 0], money: [0, 0], after: null }, paid = list.some(t => did(t).money[0])
    const any = list.some(t => (t.source || t.medium || t.campaign) && (t.people[0] || did(t).people[0])), rows = !any ? [] : list.filter(t => t.people[0] || did(t).people[0]).sort((a, b) => did(b).people[0] - did(a).people[0] || b.people[0] - a.people[0])
    body.replaceChildren(h('div', { class: 'sn-group' }, table('sources:tags', [['Link'], ['People'], ['Change', 'is-change is-wide'], ['Did it'], ['Of people', 'is-wide'], ['After', 'is-wide is-extra'], ...(paid ? [['Money', 'is-wide']] : [])], rows, t => h('tr', {},
      h('td', {}, h('span', { class: 'st-name' }, t.source || t.medium || t.campaign ? [t.source || 'no source', t.medium].filter(Boolean).join(' / ') : 'No tags'), t.campaign && h('span', { class: 'st-more' }, t.campaign)),
      cell(num(t.people[0])), cell(delta(t.people), 'is-change is-wide'), cell(count(did(t).people[0])), cell(share(did(t).people[0], t.people[0]), 'is-wide'), cell(did(t).after != null && did(t).people[0] ? dur(1000 * did(t).after) : '', 'is-wide is-extra'), paid && cell(did(t).money[0] ? usd(did(t).money[0]) : '', 'is-wide')), { none: 'Nobody came by a link with UTM tags in this period.' })),
    note('Did it is people, counted for the link that brought them even when they came back later on their own.', h('span', { class: 'is-wide is-extra' }, ' After is the average time from the visit to the event.')))
  }
  fill()
  const pick = h('select', { onchange: e => { stored(key, e.target.value); delete turned['sources:tags']; fill() } }, events.map(k => h('option', { value: k, selected: k === on() }, k)))
  return [over(), h('div', { class: 'st-tools is-one' }, events.length > 0 && h('label', { class: 'st-pick' }, 'Count ', pick)), body]
}
const over = () => h('h2', { class: 'sn-section__title st-over' }, 'Tagged links', h('small', {}, 'people, by the UTM tags of the link'))

export function sources(s, tags) {
  const tools = h('div', { class: 'st-tools is-one' }), body = h('div', { class: 'st-part st-sources' })
  const pick = k => { stored('statio-sources', k); fill(); tools.querySelector('.is-on').focus({ preventScroll: true }) }
  function fill() {
    tools.replaceChildren(cut(pick))
    body.dataset.keep = 'sources:' + by()
    body.replaceChildren(...[by() === 'domains' ? byDomain(s.domains) : byChannel(s.channels, () => pick('domains'))].flat(9))
  }
  fill()
  return [tools, body, tags ? tagged(tags) : []]
}
/** The same screen before its figures are here. */
export const sourcesBlank = () => [h('div', { class: 'st-tools is-one' }, cut(() => {})), waiting('sources:' + by()), ...(isGuest() ? [] : [over(), h('div', { class: 'st-tools is-one' }), waiting('sources:tags')])]
