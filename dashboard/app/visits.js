// Visits: every visit of a site in one list, and one visit step by step.
import { waiting } from './bones.js'
import { address, app, zoneNote } from './data.js'
import { pageLink, pageName } from './pages.js'
import { cell, channel, clock, country, dur, fullMoment, h, ico, moment, named, note, num, openable, said, seg, shape, table, turned, usd } from './ui.js'

export const visitLink = id => address(app.site, 'visits', String(id))
export const KIND = { person: 'Person', likely: 'Probably a person', unclear: 'Unclear', automation: 'Automation' }
const LABELS = { person: 'People', likely: 'Probably people', unclear: 'Unclear', automation: 'Automation' }
const ABOUT = { person: 'Did something on the page or bought something. Only these are counted in the reports.', likely: 'Came from a search, an AI, an ad or a link and touched nothing: most likely a person who left at once.', unclear: 'Opened a page directly, or from a search on a Linux computer, and touched nothing: a person who left at once, or a program.', automation: 'Programs: search engines, AI services, monitoring, and crowds of silent visits from one network.' }
export const WHY = { acted: 'clicked, scrolled, touched or typed', order: 'has bought something', came_by_link: 'came by a link or a search, touched nothing', linux_search: 'from a search on a Linux computer, touched nothing', no_action: 'opened a page, touched nothing', crowd: 'many silent visits from one network', server_network: 'came from a data centre', says_bot: 'says itself that it is a bot', driven_browser: 'a browser driven by a program', bot_score: 'several weaker signs together' }
export const NETWORK = { home: 'home internet', mobile: 'mobile carrier', cloud: 'data centre or cloud', relay: 'VPN or private relay', organization: 'organisation' }
export const SIGNS = { ua_bot_pattern: 'The browser name is one bots use', tiny_ua: 'The browser name is too short', client_webdriver: 'The browser is driven by a program', client_phantom: 'PhantomJS, a browser without a screen', client_selenium: 'Traces of Selenium', client_chrome_automation: 'Chrome run by a program', client_headless_ua: 'Calls itself a browser without a screen', client_zero_screen: 'The screen has no size', client_impossible_screen: 'No real device has such a screen', client_no_languages: 'The browser names no language', client_missing_canvas: 'The browser cannot draw', client_no_plugins: 'No plugins, usual on a phone', rate_suspicious: 'Too many requests in a short time', screen_tiny: 'The screen is too small to be real', screen_huge: 'The screen is too large to be real' }
const title = t => h('h2', { class: 'sn-section__title st-over' }, t)
const some = n => n ? num(n) : ''
const town = v => [v.city, v.country].filter(Boolean).join(', ')
const didOf = v => [v.did.map(said).join(', '), v.money > 0 && usd(v.money)].filter(Boolean).join(' ')

/** A list of visits; name is that of the table, more may ask a server for its rows. */
export const visitTable = (name, rows, more) => table(name, [['Came in on, and did'], ['When'], ['From', 'is-wide'], ['Place', 'is-wide is-extra'], ['Device', 'is-wide is-extra'], ['Pages', 'is-wide'], ['Time', 'is-wide'], ['Clicks', 'is-wide is-extra'], ['Mouse, px', 'is-wide is-extra']], rows, v => {
  const href = visitLink(v.id)
  return h('tr', { class: 'is-open-able', onclick: e => { if (!e.target.closest('a')) location.hash = href } },
    h('td', {}, h('div', { class: 'st-came' }, h('a', { class: 'st-name st-link st-cut', href }, v.page ? pageName(v.page) : 'No page opened'), didOf(v) && h('small', { class: 'is-wide' }, didOf(v))), h('small', { class: 'st-under' }, [didOf(v), v.ms > 0 && dur(v.ms), v.origin, town(v)].filter(Boolean).join(', '))),
    cell(moment(v.at)), cell(v.origin || '', 'is-wide'), cell(town(v), 'is-wide is-cut is-extra'), cell(v.device || '', 'is-wide is-extra'), cell(num(v.pages), 'is-wide'), cell(v.ms ? dur(v.ms) : '', 'is-wide'), cell(some(v.clicks), 'is-wide is-extra'), cell(some(v.mouse), 'is-wide is-extra'))
}, { extra: 'st-visits', none: 'Nobody came in this period.', ...more })

// Which visits are shown is kept with the place in the history. The first rows are asked for with the page itself.
const label = () => Object.hasOwn(LABELS, turned['visits:label'] || '') ? turned['visits:label'] : 'person'
const ask = (from, size) => 'visitList?' + new URLSearchParams({ label: label(), offset: from, limit: size })
export const firstVisits = () => ask(turned['visits:all'] || 0, shape('visits:all').rows)

export function visits(counts) {
  const box = h('div', { class: 'sn-group st-list', 'data-keep': 'visits:all' }), about = h('p', { class: 'st-note is-long' })
  const pick = () => seg(Object.entries(LABELS).map(([k, l]) => [k, [l + ' ', h('small', {}, num(counts[k]))]]), label(), k => {
    turned['visits:label'] = k
    delete turned['visits:all']
    tools.replaceChildren(pick())
    tools.querySelector('.is-on').focus({ preventScroll: true })
    fill()
  }, 'Which visits')
  const tools = h('div', { class: 'st-tools' }), fill = () => { box.replaceChildren(visitTable('visits:all', [], { ask, none: label() === 'person' ? 'Nobody came in this period.' : 'No such visits in this period.' })); about.textContent = ABOUT[label()] }
  tools.append(pick())
  fill()
  return [tools, box, about]
}
export const visitsBlank = () => [h('div', { class: 'st-tools' }, seg(Object.entries(LABELS), label(), () => {}, 'Which visits')), waiting('visits:all'), h('p', { class: 'st-note is-long' }, ABOUT[label()])]

const many = (n, what, end = 's') => num(n) + ' ' + what + (n === 1 ? '' : end)
const STEPS = [['Page, and what was done on it'], ['At'], ['On the page', 'is-wide'], ['Scrolled', 'is-wide'], ['Clicks', 'is-wide'], ['Touches', 'is-wide is-extra'], ['Keys', 'is-wide is-extra']]

/** Every page and event in turn; an event opens to all that was sent with it. */
function steps(v) {
  const hollow = () => STEPS.slice(2).map(([, c]) => cell('', c))
  const page = p => h('tr', {}, h('td', {}, h('div', { class: 'st-came' }, h('span', { class: 'st-cut' }, pageLink(p.page)), p.title && h('small', { class: 'is-wide', title: p.title }, p.title)), h('small', { class: 'st-under' }, p.ms == null ? 'Not measured' : [dur(p.ms), Math.min(100, p.scroll || 0) + '% scrolled', p.clicks && many(p.clicks, 'click'), p.touches && many(p.touches, 'touch', 'es')].filter(Boolean).join(', '))),
    cell(clock(p.at)), cell(p.ms == null ? '' : dur(p.ms), 'is-wide'), cell(p.scroll == null ? '' : Math.min(100, p.scroll) + '%', 'is-wide'), cell(some(p.clicks), 'is-wide'), cell(some(p.touches), 'is-wide is-extra'), cell(some(p.keys), 'is-wide is-extra'))
  const event = (e, i) => {
    const what = said(e.event).replace(/^./, c => c.toUpperCase()) + (Number(e.value) ? ', $' + Number(e.value).toLocaleString('en-US') : ''), cells = [cell(clock(e.at)), hollow()]
    const more = [e.label && ['label', e.label], ...Object.entries(e.data).filter(([, x]) => x !== null && x !== '')].filter(Boolean)
    if (!more.length) return h('tr', { class: 'is-flat' }, named(what), cells)
    return openable('visit:open', 'e' + i, what, cells, more.map(([k, x]) => h('tr', { class: 'is-sub is-full' }, h('td', { colspan: STEPS.length }, k + ': ' + (typeof x === 'object' ? JSON.stringify(x) : x)))))
  }
  const own = new Set(v.pages.map(p => p.id)), at = r => r.at, events = v.events.map((e, i) => ({ at: e.at, page: e.page, rows: () => event(e, i) }))
  const list = [...v.pages.map(p => ({ at: p.at, rows: () => page(p), then: events.filter(e => e.page === p.id) })), ...events.filter(e => !own.has(e.page))].sort((a, b) => at(a) < at(b) ? -1 : at(a) > at(b) ? 1 : 0)
  return table('visit:steps', STEPS, list.flatMap(x => [x, ...(x.then || [])]), x => x.rows(), { none: 'Nothing was recorded.' })
}
function mouse(v) {
  const hand = v.pages.filter(p => p.mouse || p.turns), sec = x => x == null ? '' : (x / 1000).toFixed(1) + ' s'
  return [title('How the mouse moved'), hand.length > 0 && h('div', { class: 'sn-group' }, table('visit:mouse', [['Page'], ['Distance, px'], ['Turns'], ['Straight', 'is-wide'], ['First move', 'is-wide'], ['First click', 'is-wide'], ['First scroll', 'is-wide is-extra'], ['Scroll turns', 'is-wide is-extra']], hand,
    p => h('tr', {}, cell(pageLink(p.page)), cell(num(p.mouse || 0)), cell(num(p.turns || 0)), cell(p.straight == null ? '' : p.straight + '%', 'is-wide'), cell(sec(p.first_move), 'is-wide'), cell(sec(p.first_click), 'is-wide'), cell(sec(p.first_scroll), 'is-wide is-extra'), cell(some(p.scroll_turns), 'is-wide is-extra')))),
  note((hand.length ? 'Totals for each page where it moved. The path itself is not recorded.' : 'It did not move, or was not measured.') + (v.device === 'phone' ? ' This is a phone: a tap counts as a small move.' : ''))]
}
function facts(v) {
  const list = [['Came from', [channel[v.channel], v.origin].filter((x, i, l) => x && l.indexOf(x) === i).join(', ')], ['Link they came by', v.referrer], ['First address', v.landing_page], ['Tags of the link', [v.utm_source, v.utm_medium, v.utm_campaign].filter(Boolean).join(' / ')], ['Keyword', v.utm_term], ['Ad', v.utm_content],
    ['Place', [v.city, v.region, v.country && country(v.country)].filter(Boolean).join(', ')], ['Network', [v.network, NETWORK[v.network_type]].filter(Boolean).join(', ')], ['Address, shortened', v.ip?.replace(/\/\d+$/, '')], ['Device', [v.device, v.os, v.browser, v.app].filter(Boolean).join(', ')], ['Language and time zone', [v.language, v.timezone].filter(Boolean).join(', ')], ['Browser says', v.user_agent], ['First seen', v.first_seen && moment(v.first_seen)]]
  return [title('About the visit'), h('div', { class: 'sn-group' }, h('dl', { class: 'st-facts' }, list.filter(f => f[1]).map(([k, x]) => [h('dt', {}, k), h('dd', {}, x)])))]
}
const top = (id, text, back) => [
  h('a', { class: 'st-back', href: address(app.site, 'visits'), onclick: back.go }, ico('ChevronLeft'), back.name ? 'Back to ' + back.name : 'All visits'),
  h('header', { class: 'st-head' }, h('h1', {}, 'Visit ' + id), h('p', { class: 'st-sub is-long' }, text)),
]
/** One visit: every page and event in turn, how the hand moved, who it was, other visits of the same person. */
export function visit(v, back) {
  const sum = k => v.pages.reduce((a, p) => a + (p[k] || 0), 0), money = v.events.filter(e => e.event === 'purchase').reduce((a, e) => a + Number(e.value || 0), 0), measured = v.pages.some(p => p.ms != null)
  const day = fullMoment(v.at) + (zoneNote && ', ' + zoneNote), signs = Object.entries(v.bot_signals)
  return [top(v.id, `${day}. ${KIND[v.label]}${v.reasons.length ? ': ' + v.reasons.map(r => WHY[r] || r).join('; ') : ''}.`, back),
    h('div', { class: 'st-panel is-figures' }, h('div', { class: 'st-kpis is-alone' }, [['Pages', num(v.pages.length)], ['Time', measured ? dur(sum('ms')) : 'Not measured'], ['Clicks', num(sum('clicks'))], ['Mouse', num(sum('mouse')) + ' px'], ...(money > 0 ? [['Money', usd(money)]] : [])].map(([l, x]) => h('div', { class: 'st-kpi' }, h('small', {}, l), h('b', {}, x))))),
    title('Step by step'), h('div', { class: 'sn-group st-steps', 'data-keep': 'visit:steps' }, steps(v)), mouse(v), facts(v),
    signs.length > 0 && [title(`Signs of a bot, ${num(v.bot_score || 0)} of 100`), h('div', { class: 'sn-group' }, table('visit:signs', [['Sign'], ['Points']], signs, ([k, x]) => h('tr', {}, h('td', {}, h('span', { class: 'st-name', title: k }, SIGNS[k] || k)), cell(num(Number(x) || 0)))))],
    v.others.length > 0 && [title('Other visits of the same person'), h('div', { class: 'sn-group st-others' }, table('visit:others', [['When'], ['From'], ['Pages'], ['Counted as', 'is-wide']], v.others, o => h('tr', {}, cell(h('a', { class: 'st-link', href: visitLink(o.id) }, moment(o.at))), cell(o.origin || ''), cell(num(o.pages)), cell(KIND[o.label], 'is-wide'))))]]
}
export const visitBlank = (id, back) => [top(id, '\u00a0', back), waiting('visit:figures'), title('Step by step'), waiting('visit:steps')]
export const noVisit = (id, back) => [top(id, 'There is no such visit on this site.', back)]
