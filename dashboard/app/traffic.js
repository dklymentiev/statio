// Traffic: who the visits were, people and programs, and how one was told from the other.
import { waiting } from './bones.js'
import { app } from './data.js'
import { cell, country, delta, dur, h, help, lines, named, note, num, openable, pct, point, seg, table, turned, word } from './ui.js'
import { pageName } from './pages.js'
import { KIND, NETWORK, SIGNS, visitLink, WHY } from './visits.js'

const ABOUT_NETS = 'The network is the company that gives the connection, found by the address. A VPN hides the real one.'
const KINDS = [['person', 'People', 'var(--sn-data)'], ['likely', 'Probably people', 'var(--sn-data-2)'], ['unclear', 'Unclear', 'var(--sn-data-rest)'], ['automation', 'Automation', 'var(--sn-data-apart)']]
const LESS = { unclear: 'is-wide' }   // what a phone has no room for in the figures by day
const LIKELY = () => help('Probably people', 'They came from a search, an AI answer, an ad or a link, and left without touching the page.', 'For example, somebody opens your article from Google, sees that it is not what they need and closes it in three seconds.', 'The reports count only those who did something on the page, so these are not in them.')
const CUTS = { country: 'Country', city: 'City', device: 'Device', browser: 'Browser', screen: 'Screen', language: 'Language', organization: 'Company' }
const title = (name, text) => h('h2', { class: 'sn-section__title st-over' }, name, text && h('small', {}, text))
const upper = t => t.replace(/^./, c => c.toUpperCase())
const group = (id, ...kids) => h('div', { class: 'sn-group', 'data-keep': 'traffic:' + id }, kids)
const pick = (label, items, on, change) => h('label', { class: 'st-pick' }, label + ' ', h('select', { onchange: e => change(e.target.value) }, items.map(([k, l]) => h('option', { value: k, selected: k === on }, l))))
const languages = new Intl.DisplayNames(['en'], { type: 'language' })
const nameOf = { country, device: upper, screen: upper, language: x => { try { return languages.of(x) } catch { return x } } }

function overTime(t) {
  const { points, begun } = app.meta, all = KINDS.reduce((a, [k]) => a + t.totals[k][0], 0), of = k => t.days.slice(0, begun).map(d => d.now[k] || 0), now = Object.fromEntries(KINDS.map(([k]) => [k, of(k)]))
  const tip = i => [[h('b', {}, point(points[i], true))], ...(i < begun ? KINDS.map(([k, l]) => [h('b', {}, num(now[k][i])), ' ' + l.toLowerCase()]) : [['Not yet']])]
  return h('div', { class: 'st-part', 'data-keep': 'traffic:chart' }, h('div', { class: 'st-panel' },
    h('div', { class: 'st-kpis is-four' }, KINDS.map(([k, l]) => h('div', { class: 'st-kpi' }, h('small', {}, { person: 'Visits of people', unclear: 'Unclear visits' }[k] || l, k === 'likely' && LIKELY()), h('b', {}, num(t.totals[k][0])), h('span', { class: 'st-share' }, (pct(t.totals[k][0], all, 0) || '0%') + ' of visits')))),
    lines(points, KINDS.map(([k, , color]) => ({ values: now[k], color })), num, tip),
    h('div', { class: 'st-legend' }, KINDS.map(([, l, c]) => h('span', { style: '--c:' + c }, l))),
    h('details', {}, h('summary', {}, 'The same in figures'), table('traffic:days', [[{ hour: 'Hour', day: 'Day', week: 'Week from' }[app.meta.unit]], ...KINDS.map(([k, l]) => [k === 'likely' ? 'Probably' : l, LESS[k]])], points.slice(0, begun).map((p, i) => [p, i]).reverse(), ([p, i]) => h('tr', {}, cell(point(p)), KINDS.map(([k]) => cell(num(now[k][i]), LESS[k]))))),
  ))
}
const COMERS = [['back', 'Came back', 'var(--sn-data)'], ['new', 'First time', 'var(--sn-data-rest)']]
/** People seen for the first time and those who came back, and how much of the reading each did. */
function returning({ back: b }) {
  const { points, begun, unit } = app.meta, now = Object.fromEntries(COMERS.map(([k]) => [k, b.days.slice(0, begun).map(d => d[k] || 0)])), each = k => b[k].people ? (b[k].views / b[k].people).toFixed(1) : '0'
  const tip = i => [[h('b', {}, point(points[i], true))], ...(i < begun ? COMERS.map(([k, l]) => [h('b', {}, num(now[k][i])), ' ' + l.toLowerCase()]) : [['Not yet']])]
  return h('div', { class: 'st-part', 'data-keep': 'traffic:back' }, h('div', { class: 'st-panel' },
    h('div', { class: 'st-kpis is-four' }, [['people', 'People who came back'], ['visits', 'Their visits'], ['views', 'Pages they opened']].map(([k, l]) => h('div', { class: 'st-kpi' }, h('small', {}, l), h('b', {}, num(b.back[k])), h('span', { class: 'st-share' }, (pct(b.back[k], b.back[k] + b.new[k], 0) || '0%') + ' of all'))),
      h('div', { class: 'st-kpi' }, h('small', {}, 'Pages each'), h('b', {}, each('back')), h('span', { class: 'st-share' }, each('new') + ' for the first time'))),
    lines(points, COMERS.map(([k, , color]) => ({ values: now[k], color })), num, tip),
    h('div', { class: 'st-legend' }, COMERS.map(([, l, c]) => h('span', { style: '--c:' + c }, l))),
    h('details', {}, h('summary', {}, 'The same in figures'), table('traffic:backdays', [[{ hour: 'Hour', day: 'Day', week: 'Week from' }[unit]], ...COMERS.map(([, l]) => [l])], points.slice(0, begun).map((p, i) => [p, i]).reverse(), ([p, i]) => h('tr', {}, cell(point(p)), COMERS.map(([k]) => cell(num(now[k][i])))))),
  ))
}
/** The people by one of their traits, which is kept with the place in the history. */
function people(t) {
  const box = group('who'), key = 'traffic:cut', on = () => CUTS[turned[key]] ? turned[key] : 'country', about = h('small', { class: 'st-share' })
  const fill = () => {
    const cut = on(), list = t.who[cut], most = Math.max(1, ...list.map(r => r.people[0]))
    box.replaceChildren(table('traffic:who', [[CUTS[cut]], ['People'], ['Change', 'is-change'], ['Visits', 'is-wide']], list, r => h('tr', {}, named((nameOf[cut] || String)(r.name), r.people[0] / most), cell(num(r.people[0])), cell(delta(r.people), 'is-change'), cell(num(r.visits[0]), 'is-wide')), { none: 'Nothing is known in this period.' }))
    about.textContent = cut === 'organization' ? 'Only those with a network of their own.' : ''
  }
  fill()
  return [h('div', { class: 'st-tools is-one' }, pick('By', Object.entries(CUTS), on(), v => { turned[key] = v; delete turned['traffic:who']; fill() }), about), box]
}
/** Every visit by the network it came through: by the kind of network, or one by one. */
const kindOf = n => n.name ? n.type || 'other' : 'none', KIND_NAMES = Object.entries({ ...NETWORK, other: 'kind not known', none: 'network not found' }).map(([k, l]) => [k, upper(l)])
const BY = [['kinds', 'By kind'], ['names', 'By name']]
function networks(all) {
  const names = Object.fromEntries(KIND_NAMES), by = {}, box = group('networks'), tools = h('div', { class: 'st-tools is-one' })
  for (const n of all) { const x = by[kindOf(n)] ||= { kind: kindOf(n), name: names[kindOf(n)], visits: [0, 0], person: [0, 0], likely: [0, 0], unclear: [0, 0], automation: [0, 0] }; for (const f of ['visits', 'person', 'likely', 'unclear', 'automation']) x[f] = x[f].map((v, i) => v + n[f][i]) }
  const change = (k, v) => { turned['traffic:' + k] = v; delete turned['traffic:networks']; fill() }
  function fill() {
    const each = turned['traffic:nets'] === 'names', only = turned['traffic:net'] || 'any', focus = tools.contains(document.activeElement) && document.activeElement.tagName
    const list = each ? all.filter(n => n.name && (only === 'any' || kindOf(n) === only)) : Object.values(by).sort((a, b) => b.visits[0] - a.visits[0]), most = Math.max(1, ...list.map(n => n.visits[0]))
    tools.replaceChildren(seg(BY, each ? 'names' : 'kinds', v => change('nets', v), 'Networks'), ...(each ? [pick('Kind', [['any', 'All'], ...KIND_NAMES.filter(k => k[0] !== 'none')], only, v => change('net', v))] : []))
    if (focus) tools.querySelector(focus === 'SELECT' ? 'select' : '.is-on')?.focus({ preventScroll: true })
    box.replaceChildren(table('traffic:networks', [[each ? 'Network' : 'Kind of network'], ...(each ? [['Kind', 'is-wide is-extra']] : []), ['Visits'], ['Change', 'is-wide is-change'], ['People'], ['Probably people', 'is-wide'], ['Unclear', 'is-wide'], ['Automation', 'is-wide']], list,
      n => h('tr', {}, named(n.name, n.visits[0] / most), each && cell(names[kindOf(n)], 'is-wide is-extra'), cell(num(n.visits[0])), cell(delta(n.visits), 'is-wide is-change'), cell(num(n.person[0])), cell(num(n.likely[0]), 'is-wide'), cell(num(n.unclear[0]), 'is-wide'), cell(num(n.automation[0]), 'is-wide')), { none: 'No such networks in this period.' }))
  }
  fill()
  return [tools, box, h('p', { class: 'st-note is-long' }, ABOUT_NETS)]
}
/** The short name in what a program calls itself: the word that says bot, or the browser it pretends to be. */
function short(name) {
  const own = name.match(/[\w.-]*(?:bot|crawler|spider|index|external|fetch|feed|preview|scan|monitor|headless|curl|python|wget|scrapy|axios|go-http|okhttp|java)[\w.-]*/i) || name.match(/(?<=compatible; )[^;)/]+/)
  if (own) return own[0]
  const browser = name.match(/(Edg|OPR|Firefox|Chrome|Safari)\/\d+/), system = name.match(/Windows|Android|iPhone|iPad|Mac OS X|Linux/)
  return browser ? `A plain ${{ Edg: 'Edge', OPR: 'Opera' }[browser[1]] || browser[1]}${system ? ', ' + system[0].replace('Mac OS X', 'Mac') : ''}` : name
}
/** Programs by their short names; one opens to the full names it came with. */
function programs(names) {
  const by = new Map()
  for (const n of names) { const k = short(n.name), x = by.get(k) || { name: k, visits: 0, full: [] }; x.visits += n.visits; x.full.push(n); by.set(k, x) }
  const list = [...by.values()].sort((a, b) => b.visits - a.visits)
  return table('traffic:bots', [['Name'], ['Visits']], list, b => openable('traffic:open', b.name.replaceAll(' ', '_'), b.name, cell(num(b.visits)), b.full.map(f => h('tr', { class: 'is-sub is-full' }, h('td', {}, f.name), cell(num(f.visits)))), b.visits / list[0].visits), { none: 'No automation in this period.' })
}
const t = { back: () => h('h2', { class: 'sn-section__title st-over' }, 'New and returning', help('New and returning', 'Somebody has come back when they visit on a later day than the first one we saw them.', 'For example, a person reads an article on Monday and opens another one on Thursday: on Thursday they came back.', 'A browser is recognized, not a person. A second device or a private window counts as somebody new, so the true share is higher.'), h('small', {}, 'people only')), who: () => title('Who the people were'), nets: () => title('Networks', 'every visit'), why: () => title('Why it was counted so', 'the sign that decided'), signs: () => title('Signs of a bot', 'every visit'), bots: () => title('Automation by the name it gives'), long: () => title('The longest visits', 'people only') }
export function traffic(d, bots, longest) {
  return [overTime(d), t.back(), returning(d), t.who(), people(d), t.nets(), networks(d.networks),
    h('div', { class: 'st-two' },
      h('div', {}, t.why(), group('why', table('traffic:why', [['Sign'], ['Counted as'], ['Visits']], d.reasons, r => h('tr', {}, cell(h('span', { class: 'st-name' }, upper(WHY[r.reason] || r.reason || 'Not known'))), cell(KIND[r.label]), cell(num(r.n)))))),
      h('div', {}, t.signs(), group('signs', table('traffic:signs', [['Sign'], ['Visits'], ['Points']], bots.signs, s => h('tr', {}, cell(h('span', { class: 'st-name', title: s.sign }, SIGNS[s.sign] || s.sign)), cell(num(s.visits)), cell(num(s.points))), { none: 'No signs in this period.' })))),
    t.bots(), group('bots', programs(bots.names)),
    t.long(), group('longest', table('traffic:longest', [['Visit'], ['Time'], ['Scrolled'], ['Clicks', 'is-wide'], ['Mouse, px', 'is-wide']], longest.visits, v => h('tr', {}, cell(h('a', { class: 'st-name st-link', href: visitLink(v.id) }, v.page ? pageName(v.page) : 'No page opened')), cell(dur(v.ms)), cell(Math.min(100, v.scroll || 0) + '%'), cell(num(v.clicks || 0), 'is-wide'), cell(num(v.mouse || 0), 'is-wide')), { none: 'Nothing was measured in this period.' })),
    note(longest.pages ? `On average ${dur(longest.ms)} on a page, ${num(longest.scroll)}% scrolled, ${num(longest.pages)} ${word(longest.pages, 'page')} measured.` : '\u00a0')]
}
export const trafficBlank = () => [waiting('traffic:chart'), t.back(), waiting('traffic:back'), t.who(), h('div', { class: 'st-tools is-one' }), waiting('traffic:who'), t.nets(), h('div', { class: 'st-tools is-one' }, seg(BY, turned['traffic:nets'] === 'names' ? 'names' : 'kinds', () => {}, 'Networks')), waiting('traffic:networks'), h('p', { class: 'st-note is-long' }, ABOUT_NETS),
  h('div', { class: 'st-two' }, h('div', {}, t.why(), waiting('traffic:why')), h('div', {}, t.signs(), waiting('traffic:signs'))), t.bots(), waiting('traffic:bots'), t.long(), waiting('traffic:longest'), note('\u00a0')]
