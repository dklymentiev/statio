// The Dashboard of one site, and of all sites together.
import { card, grid } from './cards.js'
import { address, app, isGuest } from './data.js'
import { pageLink } from './pages.js'
import { sourceName } from './sources.js'
import { visitTable } from './visits.js'
import { cell, channel, country, delta, empty, h, hideTip, ico, kindName, later, lines, named, note, noChange, num, pct, period, point, said, showTip, spark, svg, table, usd, word } from './ui.js'

const CHANGE = ['Change', 'is-change']
// A figure once shown for a site stays while other periods are looked at, even when it is zero there.
const seen = {}
const keep = (name, has) => { const l = seen[app.site] ||= new Set(); if (has) l.add(name); return l.has(name) }
const byUnit = () => ({ hour: 'Hour by hour', day: 'Day by day', week: 'Week by week' })[app.meta?.unit || 'day']
const mainHead = () => app.main ? [[kindName[app.main][0]]] : []
const mainCell = r => app.main && cell(r[app.main]?.[0] ? num(r[app.main][0]) : h('span', { class: 'st-delta is-none' }, '0'))
const changeCell = r => cell(delta(r.people), 'is-change')

const whole = view => note(h('a', { class: 'st-more-link', href: address(app.site, view) }, 'The whole report'))

let chosen = 'people'
function days(o, redraw) {
  const t = o.totals, compare = app.meta.compare
  const kpis = [['people', 'People', num], ['visits', 'Visits', num], ...Object.keys(kindName).filter(k => keep(k, t[k][0] + t[k][1])).map(k => [k, kindName[k][0], num]), ...(keep('money', app.money) ? [['money', 'Money', usd]] : [])]
  const [key, label, show] = kpis.find(k => k[0] === chosen) || kpis[0], points = app.meta.points, begun = app.meta.begun
  const now = o.days.map(d => d.now[key] || 0), was = o.days.map(d => d.was[key] || 0)
  const tip = i => [[i < begun ? h('b', {}, show(now[i])) : 'Not yet', ' ' + point(points[i], true)], compare && i < begun && show(was[i]) + ' ' + period().ago]
  const unit = { hour: 'Hour', day: 'Day', week: 'Week from' }[app.meta.unit]
  return h('div', { class: 'st-panel' },
    h('div', { class: 'st-kpis' }, kpis.map(([k, l, f]) => h('button', { class: 'st-kpi' + (k === key ? ' is-on' : ''), 'aria-pressed': k === key, onclick: () => { chosen = k; redraw(k) } },
      h('small', {}, l), h('b', {}, f(t[k][0])), delta(t[k], k === 'money'), compare && h('i', {}, ' was ' + f(t[k][1]))))),
    lines(points, [...(compare ? [{ values: was.slice(0, begun), color: 'var(--sn-data-rest)' }] : []), { values: now.slice(0, begun), color: 'var(--sn-data)' }], show, tip),
    h('div', { class: 'st-legend' }, h('span', { style: '--c:var(--sn-data)' }, period().last), compare && h('span', { style: '--c:var(--sn-data-rest)' }, period().before[0].toUpperCase() + period().before.slice(1))),
    h('details', {}, h('summary', {}, 'The same in figures'), table('overview:days', [[unit], [label], ...(compare ? [['Before']] : [])], points.slice(0, begun).map((p, i) => [p, now[i], was[i]]).reverse(), ([p, a, b]) => h('tr', {}, cell(point(p)), cell(show(a)), compare && cell(show(b))))))
}
/** The first card keeps its place while another figure is chosen: only the card is drawn again. */
function dayCard(o) {
  const box = h('div', { class: 'st-part' }), fill = k => { box.replaceChildren(days(o, fill)); if (k) box.querySelector('.st-kpi.is-on').focus({ preventScroll: true }) }
  fill()
  return box
}

const topPages = (all, line, pages = all.filter(p => p.people[0])) => [h('div', { class: 'sn-group' }, table('overview:pages', [['Page'], ['People'], CHANGE, [byUnit(), 'is-line']], pages, p => h('tr', {}, cell(pageLink(p.page)), cell(num(p.people[0])), changeCell(p), cell(spark(line.days, line.pages[p.page]), 'is-line')), { none: 'Nobody opened a page in this period.' })), whole('pages')]
const topSources = s => {
  const l = s.domains.filter(d => d.people[0])
  return [h('div', { class: 'sn-group' }, table('overview:sources', [['Source'], ['People'], CHANGE, ...mainHead()], l, d => h('tr', {}, cell(sourceName(d.domain)), cell(num(d.people[0])), changeCell(d), mainCell(d)), { none: 'Nobody came in this period.' })), whole('sources')]
}
const channels = s => {
  const l = s.channels.filter(c => c.people[0] || (app.main && c[app.main]?.[0])), most = Math.max(1, ...l.map(c => c.people[0]))
  return h('div', { class: 'sn-group' }, table('overview:channels', [['Channel'], ['People'], CHANGE, ...mainHead()], l, c => h('tr', {}, named(channel[c.channel] || c.channel, c.people[0] / most), cell(num(c.people[0])), changeCell(c), mainCell(c)), { none: 'Nobody came in this period.' }))
}

function changes(o) {
  const words = c => {
    const n = `${num(Math.abs(c.n - c.was))} ${c.n > c.was ? 'more' : 'fewer'} ${word(Math.abs(c.n - c.was), ...(c.of === 'people' ? ['person', 'people'] : [kindName[c.of][0].toLowerCase().slice(0, -1)]))}`
    if (c.by === 'page') return [n + ' came in on ', h('b', {}, c.name)]
    if (c.by === 'country') return [n + ' from ', h('b', {}, country(c.name))]
    return [h('b', {}, c.name === 'Direct' ? 'Direct visits' : c.name), ' brought ' + n]
  }
  if (!app.meta.compare) return h('div', { class: 'sn-group st-five' }, empty('There is no whole period before this one to compare with.'))
  return h('div', { class: 'sn-group st-five' }, o.changes.length ? o.changes.slice(0, 5).map(c => h('a', { class: 'sn-row', href: c.by === 'page' ? address(app.site, 'pages', c.name) : c.by === 'country' ? address(app.site, isGuest() ? '' : 'traffic') : address(app.site, 'sources') },
    h('span', { class: 'sn-row__icon' }, ico(c.n > c.was ? 'TrendingUp' : 'TrendingDown')),
    h('span', { class: 'sn-row__main' }, h('span', { class: 'st-say', title: words(c).flat().map(x => x.textContent ?? x).join('') }, words(c)), h('span', { class: 'sn-row__sub' }, `${num(c.n)}, was ${num(c.was)}`)), h('span', { class: 'sn-row__chev' }))) : empty('Nothing moved more than chance would.'))
}

const visits = l => h('div', { class: 'sn-group' }, visitTable('visits', l.rows))

/** Three columns with bands between them: the source, the page they came in on, how the visit ended. */
function flow(F) {
  const all = F.reduce((a, r) => a + r.n, 0), H = 46, top = 34, KEEP = 8
  if (!all) return h('div', { class: 'sn-group is-way' }, empty('Nobody opened a page in this period.'))
  const tint = k => k === 'page' ? 'var(--sn-data)' : k === 'site' ? 'var(--sn-data-apart)' : 'var(--sn-data-rest)'
  const parts = [
    ['Came from', r => r.origin === 'Direct' ? 'Direct visit' : r.origin, () => 'site'],
    ['Came in on', r => r.page, () => 'page'],
    ['And then', r => r.end === 'one' ? 'Left after one page' : r.end === 'more' ? 'Saw more pages' : r.host, r => r.end === 'site' ? 'site' : 'left'],
  ]
  const cols = parts.map(([title, name, kind]) => {
    const sum = new Map()
    for (const r of F) { const k = name(r), x = sum.get(k) || { name: k, kind: kind(r), n: 0 }; x.n += r.n; sum.set(k, x) }
    const l = [...sum.values()].sort((a, b) => b.n - a.n), rows = l.slice(0, KEEP), rest = l.slice(KEEP), place = new Map(rows.map((x, i) => [x.name, i]))
    if (rest.length) rows.push({ name: `${num(rest.length)} more`, kind: 'rest', n: rest.reduce((a, x) => a + x.n, 0) })
    return { title, rows, of: r => place.get(name(r)) ?? KEEP }
  })
  const column = c => h('div', { class: 'st-flow__col' }, h('h3', {}, c.title), c.rows.map(x => h('div', { class: 'st-node', title: x.name, style: '--c:' + tint(x.kind) },
    h('span', { class: 'st-node__name' }, x.name), h('b', {}, num(x.n)), h('small', {}, x.n / all < .01 ? '<1%' : pct(x.n, all, 0)), h('i', { style: `width:${100 * x.n / c.rows.reduce((a, y) => Math.max(a, y.n), 1)}%` }))))
  const bands = (A, B) => {
    const box = h('div', { class: 'st-flow__mid', 'aria-hidden': 'true' }), sum = new Map()
    for (const r of F) { const k = A.of(r) * 100 + B.of(r); sum.set(k, (sum.get(k) || 0) + r.n) }
    const links = [...sum].map(([k, n]) => ({ a: Math.floor(k / 100), b: k % 100, n })).sort((x, y) => x.a - y.a || x.b - y.b)
    const k = (H - 8) / Math.max(...A.rows.map(x => x.n), ...B.rows.map(x => x.n)), starts = c => c.rows.map((x, i) => top + i * H + (H - x.n * k) / 2)
    const paint = () => {
      const W = box.clientWidth, tall = top + Math.max(A.rows.length, B.rows.length) * H, c = W / 2
      if (!W) return
      const ya = starts(A), yb = starts(B), s = svg('svg', { viewBox: `0 0 ${W} ${tall}`, width: W, height: tall }), into = new Map()
      for (const l of [...links].sort((x, y) => x.b - y.b || x.a - y.a)) { into.set(l, yb[l.b]); yb[l.b] += l.n * k }
      for (const l of links) {
        const t = Math.max(.6, l.n * k), y0 = ya[l.a], y1 = into.get(l)
        ya[l.a] += l.n * k
        const p = svg('path', { d: `M0 ${y0}C${c} ${y0} ${c} ${y1} ${W} ${y1}V${y1 + t}C${c} ${y1 + t} ${c} ${y0 + t} 0 ${y0 + t}Z`, fill: tint(A.rows[l.a].kind), opacity: .22 })
        p.addEventListener('pointermove', e => { p.setAttribute('opacity', .55); showTip(e.clientX, e.clientY, [h('b', {}, num(l.n) + ' ' + word(l.n, 'visit')), A.rows[l.a].name, 'to ' + B.rows[l.b].name]) })
        p.addEventListener('pointerleave', () => { p.setAttribute('opacity', .22); hideTip() })
        s.append(p)
      }
      box.replaceChildren(s)
    }
    new ResizeObserver(paint).observe(box)
    return box
  }
  return h('div', { class: 'st-panel', id: 'whole' }, h('div', { class: 'st-flow st-flow--3' }, column(cols[0]), bands(cols[0], cols[1]), column(cols[1]), bands(cols[1], cols[2]), column(cols[2])), h('p', { class: 'st-note' }, 'A visit that left by a link counts under the last site it went to.'))
}

const countries = l => h('div', { class: 'sn-group' }, table('overview:countries', [['Country'], ['People'], CHANGE], l, r => h('tr', {}, cell(country(r.name)), cell(num(r.people[0])), changeCell(r)), { none: 'No country is known in this period.' }))
const inARow = l => h('div', { class: 'sn-group' }, table('overview:row', [['Steps'], ['Visits']], l, q => h('tr', {}, h('td', {}, q.steps.map((x, i) => [i > 0 && ico('ChevronRight'), said(x)]), q.more && [ico('ChevronRight'), 'and more']), cell(num(q.visits))), { none: 'Nobody did anything but look in this period.' }))

export const dashboard = o => grid([
  card('Day by day', byUnit(), {}, () => dayCard(o)),
  card('Top pages', 'Top pages', { half: true, note: isGuest() ? null : 'a green dot is a goal event' }, () => later(['pages', 'pageDays'], topPages)),
  card('Top sources', 'Top sources', { half: true }, () => later(['sources'], topSources)),
  !isGuest() && card('Where from and where to', 'Where from and where to', { note: 'the whole site, visits' }, () => later(['siteFlow'], flow)),
  card('What changed', 'What changed', { half: true, note: 'the biggest first' }, () => changes(o)),
  card('Channels', 'Channels', { half: true, note: app.main ? 'people and ' + kindName[app.main][0].toLowerCase() : 'people' }, () => later(['sources'], channels)),
  !isGuest() && card('Recent visits', 'Recent visits', { note: 'people only, press one to open it' }, () => later(['visitList'], l => [visits(l), whole('visits')])),
  card('Countries', 'Countries', { half: true }, () => later(['countries'], countries)),
  !isGuest() && card('What people do in a row', 'What people do in a row', { half: true, note: 'visits' }, () => later(['inARow'], inARow)),
].filter(Boolean))

let orderBy = 'people'
/** Every site in one table: a figure puts the sites in its order, a press on a site opens its Dashboard. */
export function allSites(list, open) {
  const box = h('div'), fill = k => { orderBy = k || orderBy; box.replaceChildren(...sitesBy(list, open, fill)); if (k) box.querySelector('.st-kpi.is-on').focus({ preventScroll: true }) }
  fill()
  return [box]
}
function sitesBy(all, open, order) {
  const list = all.toSorted((a, b) => b[orderBy][0] - a[orderBy][0] || b.people[0] - a.people[0])
  const money = keep('money', list.some(s => s.money[0])), kinds = Object.keys(kindName).filter(k => keep(k, list.some(s => s[k][0])))
  const total = f => list.reduce((a, s) => [a[0] + s[f][0], a[1] + s[f][1]], [0, 0])
  const cards = [['People', 'people', num], ['Visits', 'visits', num], ...kinds.map(k => [kindName[k][0], k, num]), ...(money ? [['Money', 'money', usd]] : [])]
  return [
    h('div', { class: 'st-panel is-figures', 'data-keep': 'sites:figures' }, h('div', { class: 'st-kpis is-alone' }, cards.map(([l, f, show]) => h('button', { class: 'st-kpi' + (f === orderBy ? ' is-on' : ''), 'aria-pressed': f === orderBy, title: 'Put the sites in order of ' + l.toLowerCase(), onclick: () => order(f) }, h('small', {}, l), h('b', {}, show(total(f)[0])), delta(total(f), f === 'money'))))),
    h('div', { class: 'sn-group', 'data-keep': 'sites:list' }, table('sites', [['Site'], ['People'], CHANGE, ...kinds.map(k => [kindName[k][0], 'is-wide is-extra']), ...(money ? [['Money', 'is-wide']] : []), [byUnit(), 'is-line']], list, s => h('tr', { class: 'is-open-able', onclick: () => open(s.id) },
      h('td', {}, h('button', { class: 'st-link' }, h('span', { class: 'st-cut' }, s.domain)), spark(app.meta.points, { now: s.line }, 'is-narrow')), cell(num(s.people[0])), cell(s.compare ? delta(s.people) : noChange(), 'is-change'),
      kinds.map(k => cell(s[k][0] ? num(s[k][0]) : '', 'is-wide is-extra')), money && cell(s.money[0] ? usd(s.money[0]) : '', 'is-wide'), cell(spark(app.meta.points, { now: s.line }), 'is-line')), { extra: 'st-sites' })),
    note('Press a site to open it. A person who was on two sites counts on both.'),
  ]
}
