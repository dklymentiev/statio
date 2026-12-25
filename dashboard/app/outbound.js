// Outbound: where people go from this site by its links, for partners and advertisers.
import { waiting } from './bones.js'
import { app } from './data.js'
import { pageLink } from './pages.js'
import { cell, delta, h, num, openable, pct, table, word } from './ui.js'

const INSIDE = 10 // links and pages shown inside an open site
const HEADS = [['People'], ['Change', 'is-change'], ['Clicks', 'is-wide']]
const figures = r => [cell(num(r.people[0])), cell(delta(r.people), 'is-change'), cell(num(r.clicks[0]), 'is-wide')]
const title = name => h('h2', { class: 'sn-section__title st-over' }, name)
const from = p => p.page === 'unknown' ? 'No page known' : pageLink(p.page)

function sites(o) {
  const list = o.hosts, most = Math.max(1, ...list.map(x => x.people[0]))
  const sub = (name, cells) => h('tr', { class: 'is-sub' }, h('td', { colspan: cells ? null : 1 + HEADS.length }, h('span', { class: 'st-name' }, name)), cells)
  const some = (rows, name, what) => [...rows.slice(0, INSIDE).map(r => sub(name(r), figures(r))), rows.length > INSIDE && sub(`${num(rows.length - INSIDE)} more ${what}`)].filter(Boolean)
  return table('outbound:sites', [['Site'], ...HEADS], list, x => openable('outbound:open', x.host, x.host, figures(x), [...some(x.links, l => l.href, 'links'), ...some(x.pages, p => ['from ', from(p)], 'pages')], x.people[0] / most), { none: 'Nobody left by a link in this period.' })
}
export function outbound(o) {
  const { people, clicks } = o.total
  return [
    h('p', { class: 'st-sum' }, h('b', {}, num(people[0])), ` ${word(people[0], 'person', 'people')} left by a link, ${pct(people[0], app.people[0]) || '0%'} of all, ${num(clicks[0])} ${word(clicks[0], 'click')}.`, app.meta.compare && ` Before: ${num(people[1])} ${word(people[1], 'person', 'people')}.`),
    title('Sites they go to'), h('div', { class: 'sn-group st-outbound', 'data-keep': 'outbound:sites' }, sites(o)),
    title('Pages they leave from'), h('div', { class: 'sn-group', 'data-keep': 'outbound:pages' }, table('outbound:pages', [['Page'], ...HEADS], o.pages, p => h('tr', {}, cell(from(p)), figures(p)), { none: 'Nobody left by a link in this period.' })),
  ]
}
/** The same screen before its figures are here. */
export const outboundBlank = () => [h('p', { class: 'st-sum' }, '\u00a0'), title('Sites they go to'), waiting('outbound:sites'), title('Pages they leave from'), waiting('outbound:pages')]
