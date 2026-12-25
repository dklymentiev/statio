// Leads: everybody who left a way to answer them, of one site or of all, and one lead on its own.
import { waiting } from './bones.js'
import { address, app, sites, zone, zoneNote } from './data.js'
import { cell, channel, fullMoment, h, ico, moment, note, num, seg, table, turned } from './ui.js'
import { visitLink } from './visits.js'

const site = id => sites.find(s => s.id === id)?.domain || id
const contact = l => l.email || l.phone || 'No contact'
const from = l => [channel[l.channel], l.origin].filter((x, i, all) => x && all.indexOf(x) === i).join(', ')

// What is chosen above the list is kept with the place in the history.
const VISIT = { all: 'All', yes: 'With a visit', no: 'Without a visit' }
const chosen = () => ({ source: turned['leads:source'] || '', visit: Object.hasOwn(VISIT, turned['leads:visit'] || '') ? turned['leads:visit'] : 'all', clean: turned['leads:clean'] === 'yes' })
const fits = (l, c) => (!c.source || l.source === c.source) && (c.visit === 'all' || !!l.visit === (c.visit === 'yes')) && !(c.clean && l.suspect)

export function leads(list) {
  const all = app.site === 'all', box = h('div', { class: 'sn-group st-leads', 'data-keep': 'leads' }), tools = h('div', { class: 'st-tools' })
  const heads = [['Who, and what they wrote'], ['When'], ...(all ? [['Site', 'is-wide']] : []), ['Contact', 'is-wide'], ['Form', 'is-wide is-extra'], ['Came from', 'is-wide is-extra']]
  const row = l => {
    const href = address(l.site, 'leads', String(l.id)), name = l.name || contact(l)
    return h('tr', { class: 'is-open-able', onclick: e => { if (!e.target.closest('a')) location.hash = href } },
      h('td', {}, h('div', { class: 'st-came' }, h('a', { class: 'st-name st-link st-cut', href }, name), (l.suspect || l.message) && h('small', { class: 'is-wide' }, [l.suspect && 'suspect', l.message].filter(Boolean).join(', '))), h('small', { class: 'st-under' }, [all && site(l.site), l.name && contact(l), l.suspect && 'suspect', l.message].filter(Boolean).join(', '))),
      cell(moment(l.at)), all && cell(site(l.site), 'is-wide is-cut'), cell(l.name ? contact(l) : '', 'is-wide is-cut'), cell(l.source, 'is-wide is-cut is-extra'), cell(l.visit ? from(l) : 'Not known', 'is-wide is-cut is-extra'))
  }
  const choose = (key, value, focus) => {
    turned[key] = value
    delete turned.leads
    fill()
    tools.querySelector(focus).focus({ preventScroll: true })
  }
  function fill() {
    const c = chosen(), count = (k, v) => list.filter(l => fits(l, { ...c, [k]: v })).length, sources = [...new Set(list.map(l => l.source))].sort()
    if (c.source && !sources.includes(c.source)) sources.push(c.source)
    tools.replaceChildren(
      seg(Object.entries(VISIT).map(([k, l]) => [k, [l + ' ', h('small', {}, num(count('visit', k)))]]), c.visit, k => choose('leads:visit', k, '.is-on'), 'Which leads'),
      h('label', { class: 'st-pick' }, 'Form ', h('select', { onchange: e => choose('leads:source', e.target.value, 'select') }, [['', 'Any form'], ...sources.map(s => [s, s])].map(([v, l]) => h('option', { value: v, selected: v === c.source }, l)))),
      ...(c.clean || list.some(l => l.suspect) ? [h('label', { class: 'st-check' }, h('input', { type: 'checkbox', checked: c.clean, onchange: e => choose('leads:clean', e.target.checked ? 'yes' : '', 'input') }), 'Hide suspect')] : []),
      h('a', { class: 'sn-btn sn-btn--ghost st-file', href: '/app/leads.csv?' + new URLSearchParams({ site: app.site, period: app.period, tz: zone, source: c.source, visit: c.visit, clean: c.clean ? 1 : 0 }), download: '' }, 'Download CSV'))
    box.replaceChildren(table('leads', heads, list.filter(l => fits(l, c)), row, { extra: 'st-visits', none: list.length ? 'No such leads in this period.' : 'No leads in this period.' }))
  }
  fill()
  return [tools, box, note('A lead is suspect when its visit looked like a program. Where it came from is known only when the visit was measured.')]
}
export const leadsBlank = () => [h('div', { class: 'st-tools' }, seg(Object.entries(VISIT), chosen().visit, () => {}, 'Which leads')), waiting('leads'), note('\u00a0')]

const top = (title, text, back) => [
  h('a', { class: 'st-back', href: address(app.site, 'leads'), onclick: back.go }, ico('ChevronLeft'), 'All leads'),
  h('header', { class: 'st-head' }, h('h1', {}, title), h('p', { class: 'st-sub is-long' }, text)),
]
const over = t => h('h2', { class: 'sn-section__title st-over' }, t)
const facts = list => h('div', { class: 'sn-group' }, h('dl', { class: 'st-facts' }, list.filter(f => f[1]).map(([k, x]) => [h('dt', {}, k), h('dd', {}, x)])))
const link = (href, text) => h('a', { class: 'st-link', href }, text)

export function lead(l, back) {
  const day = fullMoment(l.at) + (zoneNote && ', ' + zoneNote), more = Object.entries(l.metadata).filter(([, x]) => x !== null && x !== '')
  return [top(l.name || contact(l), `${day}, ${site(l.site)}.` + (l.suspect ? ' Suspect: the visit looked like a program.' : ''), back),
    l.message && [over('What they wrote'), h('div', { class: 'st-panel st-words' }, l.message)],
    over('How to answer'), facts([['Email', l.email && link('mailto:' + l.email, l.email)], ['Phone', l.phone && link('tel:' + l.phone.replace(/[^\d+]/g, ''), l.phone)], ['Form', l.source], ['You were told', l.told ? moment(l.told) : 'No: the notifications of this site are off, or did not go through']]),
    over('Where they came from'), l.visit ? facts([['Came from', from(l)], ['First address', l.landing_page], ['Link they came by', l.referrer], ['Tags of the link', [l.utm_source, l.utm_medium, l.utm_campaign].filter(Boolean).join(' / ')], ['Keyword', l.utm_term], ['Ad', l.utm_content], ['Signs of a bot', num(l.bot_score || 0) + ' of 100'], ['The visit', link(visitLink(l.visit), 'Step by step')]])
      : h('div', { class: 'sn-group' }, h('p', { class: 'sn-empty st-empty' }, 'Not known: no visit was measured for this lead.')),
    more.length > 0 && [over('Also sent with the form'), facts(more.map(([k, x]) => [k.replace(/_/g, ' '), typeof x === 'object' ? JSON.stringify(x) : String(x)]))]]
}
export const leadBlank = back => [top('Lead', '\u00a0', back), over('How to answer'), waiting('lead:facts'), over('Where they came from'), waiting('lead:from')]
export const noLead = back => [top('Lead', 'There is no such lead on this site.', back)]
