// Pages: every page of a site in one table, and one page on its own.
import { waiting } from './bones.js'
import { ALL, address, app, isGuest, siteName, sites } from './data.js'
import { cell, delta, dur, empty, h, hideTip, ico, lines, note, num, pct, period, point, seg, showTip, spark, svg, table, turned, word } from './ui.js'

/** A page as a row names it. Of all sites the address goes first and its site after it: cut short, the address still tells one page from another. */
export const pageName = page => {
  const at = page.indexOf('/')
  return app.site === ALL && at > 0 ? [page.slice(at), h('small', { class: 'st-of' }, page.slice(0, at))] : page
}
export const pageLink = path => h('a', { class: 'st-name st-link', title: path, href: address(app.site, 'pages', path) }, pageName(path))
const DONE = { order: 'Ordered', signup: 'Signed up', lead: 'Left a lead', contact: 'Got in touch' }
const ENOUGH = 10 // openings measured to the end; a median of fewer says nothing
/** Time and scroll that held the reader are green, those that lost them at once are red. */
const held = (v, good, weak, text) => h('span', { class: v >= good ? 'st-held' : v < weak ? 'st-held is-weak' : null }, text)
const time = p => p.measured[0] >= ENOUGH ? held(p.ms[0], 20000, 8000, dur(p.ms[0])) : ''
const scroll = p => p.measured[0] >= ENOUGH ? held(p.scroll[0], 30, 5, p.scroll[0] + '%') : ''
const byUnit = () => ({ hour: 'Hour by hour', day: 'Day by day', week: 'Week by week' })[app.meta.unit]

export function pages(list, line) {
  const compare = app.meta.compare, main = app.main
  const sorts = { people: ['Most seen', p => p.people[0]], ...(compare ? { up: ['Growing', p => p.people[0] - p.people[1]], down: ['Falling', p => p.people[1] - p.people[0]] } : {}), ...(main ? { got: [DONE[main], p => p[main][0]] } : {}) }
  // What is looked for and the order are kept with the place in the history, so Back returns to them.
  const sort = () => sorts[turned['pages:sort']] ? turned['pages:sort'] : 'people'
  const body = h('div', { class: 'sn-group st-pages', 'data-keep': 'pages' }), tools = h('div', { class: 'st-tools' })
  const again = change => { change(); delete turned.pages; fill() }
  const find = h('input', { type: 'search', placeholder: 'Find a page', 'aria-label': 'Find a page', value: turned['pages:find'] || '', oninput: e => again(() => { turned['pages:find'] = e.target.value }) })
  const order = () => seg(Object.entries(sorts).map(([k, [name]]) => [k, name]), sort(), k => { again(() => { turned['pages:sort'] = k }); tools.lastChild.replaceWith(order()); tools.querySelector('.is-on').focus({ preventScroll: true }) }, 'Order')
  function fill() {
    const by = sorts[sort()][1], q = find.value.trim().toLowerCase()
    // A page nobody opens any more has fallen the most, so there it is shown.
    const shown = list.filter(p => (p.people[0] || sort() === 'down') && p.page.toLowerCase().includes(q)).sort((a, b) => by(b) - by(a) || b.people[0] - a.people[0])
    body.replaceChildren(table('pages', [['Page'], ['Views', 'is-wide'], ['People'], ['Change', 'is-change'], ['Time', 'is-wide is-extra'], ['Scrolled', 'is-wide is-extra'], ['From AI', 'is-wide is-extra'], ...(main ? [[DONE[main]]] : []), [byUnit(), 'is-line']], shown, p => h('tr', {},
      h('td', {}, pageLink(p.page), spark(line.days, line.pages[p.page], 'is-narrow')), cell(num(p.views[0]), 'is-wide'), cell(num(p.people[0])), cell(delta(p.people), 'is-change'), cell(time(p), 'is-wide is-extra'), cell(scroll(p), 'is-wide is-extra'),
      cell(!p.ai[0] ? '' : p.ai[0] / p.views[0] < .01 ? '<1%' : pct(p.ai[0], p.views[0], 0), 'is-wide is-extra'), main && cell(p[main][0] ? num(p[main][0]) : h('span', { class: 'st-delta is-none' }, '0')), cell(spark(line.days, line.pages[p.page]), 'is-line')), { none: q ? 'No page has this in its address.' : 'Nobody opened a page in this period.' }))
  }
  tools.append(find, order())
  fill()
  return [tools, body, isGuest() ? note('Green time and scroll held the reader, red lost them at once.') : note(`A green dot is a goal event on the page: a cart, a checkout, a lead, a tap on the phone. Green time and scroll held the reader, red lost them at once.${main ? ` ${DONE[main]} means after this page, on whatever page it happened.` : ''}`)]
}

const toList = back => h('a', { class: 'st-back', href: address(app.site, 'pages'), onclick: back }, ico('ChevronLeft'), 'All pages')
const overWay = () => h('h2', { class: 'sn-section__title st-over' }, 'Where from and where to')
/** The same two screens before their figures are here. */
export const pagesBlank = () => [h('div', { class: 'st-tools is-blank' }), waiting('pages')]
export const onePageBlank = back => ({ top: [toList(back)], body: [waiting('page:line'), ...(isGuest() ? [] : [overWay(), waiting('page:way')])] })
export function onePage(path, list, line, flows, back) {
  const p = list.find(x => x.page === path), l = line.pages[path], domain = siteName()
  const top = [toList(back)]
  // Anybody can send a view of a page elsewhere: only the pages of the site itself are opened.
  const host = path[0] === '/' ? domain : path.split('/')[0]
  const own = sites.some(s => { const base = s.domain.replace(/^www\./, ''); return (app.site === ALL || app.site === s.id) && (host === base || host.endsWith('.' + base)) })
  const visit = own && h('a', { class: 'st-open', href: 'https://' + (path[0] === '/' ? domain : '') + path, target: '_blank', rel: 'noopener noreferrer' }, 'Open the page', ico('ExternalLink'))
  if (!p?.people[0]) return { top, body: [h('div', { class: 'sn-group' }, empty('Nobody opened this page in this period.'))] }
  const enough = p.measured[0] >= ENOUGH, few = 'too few'
  const facts = [['People', num(p.people[0]), delta(p.people)], ['Views', num(p.views[0]), delta(p.views)], ['Came in here', num(p.entered[0]), delta(p.entered)],
    ['Read to the end', enough ? pct(p.finished[0], p.measured[0], 0) || '0%' : few], ['Time on page', enough ? dur(p.ms[0]) : few], ...(app.main ? [[DONE[app.main], num(p[app.main][0]), delta(p[app.main])]] : [])]
  return { top, body: [
    h('div', { class: 'st-panel', 'data-keep': 'page:line' },
      h('div', { class: 'st-kpis' }, facts.map(([name, value, change]) => h('div', { class: 'st-kpi' }, h('small', {}, name), h('b', { class: value === few ? 'is-few' : null }, value), change))),
      l && dayLine(l), h('div', { class: 'st-note' }, visit)),
    ...(flows ? [overWay(), way(flows[path] || { from: [], to: [] })] : []),
  ] }
}

function dayLine(l) {
  const { points, begun, compare } = app.meta, now = l.now.slice(0, begun), was = l.was.slice(0, begun), got = l.got.slice(0, begun), goals = got.some(Boolean)
  const tip = i => [[i < begun ? h('b', {}, num(now[i])) : 'Not yet', ` ${word(now[i], 'person', 'people')}, ` + point(points[i], true)], compare && i < begun && num(was[i]) + ' ' + period().ago, got[i] > 0 && [h('b', {}, num(got[i])), got[i] > 1 ? ' goal events' : ' goal event']]
  return [lines(points, [...(compare ? [{ values: was, color: 'var(--sn-data-rest)' }] : []), { values: now, color: 'var(--sn-data)', dots: got }], num, tip),
    h('div', { class: 'st-legend' }, h('span', { style: '--c:var(--sn-data)' }, 'People, ' + period().last.toLowerCase()), compare && h('span', { style: '--c:var(--sn-data-rest)' }, period().before[0].toUpperCase() + period().before.slice(1)), goals && h('span', { class: 'is-box', style: '--c:var(--sn-on)' }, 'A goal event on this page')),
    h('details', {}, h('summary', {}, 'The same in figures'), table('page:days', [[{ hour: 'Hour', day: 'Day', week: 'Week from' }[app.meta.unit]], ['People'], ...(compare ? [['Before']] : []), ...(goals ? [['Goal events']] : [])], now.map((v, i) => [points[i], v, was[i], got[i]]).reverse(), ([d, a, b, g]) => h('tr', {}, cell(point(d)), cell(num(a)), compare && cell(num(b)), goals && cell(num(g)))))]
}

/** One page between what led to it and what followed, in openings of the page. */
function way(f) {
  const KEEP = 8, H = 46, top = 34, all = f.from.reduce((a, r) => a + r.n[0], 0)
  if (!all) return h('div', { class: 'sn-group is-way is-two' }, empty('Nobody opened this page in this period.'))
  const side = rows => { const l = rows.filter(r => r.n[0]).sort((a, b) => b.n[0] - a.n[0]), rest = l.slice(KEEP); return [...l.slice(0, KEEP), ...(rest.length ? [{ kind: 'rest', name: num(rest.length) + ' more', n: [rest.reduce((a, r) => a + r.n[0], 0)] }] : [])] }
  const name = r => r.kind === 'left' ? 'Left the site' : r.name === 'Direct' ? 'Direct visit' : r.name
  const tint = k => k === 'page' ? 'var(--sn-data)' : k === 'site' ? 'var(--sn-data-apart)' : 'var(--sn-data-rest)'
  const column = (title, rows) => h('div', { class: 'st-flow__col' }, h('h3', {}, title), rows.map(r => h(r.kind === 'page' ? 'a' : 'div', { class: 'st-node', href: r.kind === 'page' ? address(app.site, 'pages', r.name) : null, title: name(r), style: '--c:' + tint(r.kind) },
    h('span', { class: 'st-node__name' }, name(r)), h('b', {}, num(r.n[0])), h('small', {}, r.n[0] / all < .01 ? '<1%' : pct(r.n[0], all, 0)), h('i', { style: `width:${100 * r.n[0] / Math.max(...rows.map(x => x.n[0]))}%` }))))
  const L = side(f.from), R = side(f.to), box = h('div', { class: 'st-flow__mid', 'aria-hidden': 'true' })
  const paint = () => {
    const W = box.clientWidth, n = Math.max(L.length, R.length), tall = top + n * H
    if (!W) return
    const most = Math.max(...[...L, ...R].map(r => r.n[0])), k = Math.min((H - 10) / most, (n * H - 12) / all), y0 = top + (n * H - all * k) / 2, mid = W / 2
    const s = svg('svg', { viewBox: `0 0 ${W} ${tall}`, width: W, height: tall })
    for (const [rows, x0, x1] of [[L, 0, mid - 5], [R, W, mid + 5]]) {
      let y = y0
      rows.forEach((r, i) => {
        const t = Math.max(1, r.n[0] * k), a = top + i * H + (H - t) / 2, c = (x0 + x1) / 2
        const band = svg('path', { d: `M${x0} ${a}C${c} ${a} ${c} ${y} ${x1} ${y}V${y + t}C${c} ${y + t} ${c} ${a + t} ${x0} ${a + t}Z`, fill: tint(r.kind), opacity: .22 })
        band.addEventListener('pointermove', e => { band.setAttribute('opacity', .5); showTip(e.clientX, e.clientY, [h('b', {}, num(r.n[0]) + ' ' + word(r.n[0], 'time')), name(r) + (rows === L ? ', then here' : ', from here')]) })
        band.addEventListener('pointerleave', () => { band.setAttribute('opacity', .22); hideTip() })
        s.append(band)
        y += r.n[0] * k
      })
    }
    s.append(svg('rect', { x: mid - 5, y: y0, width: 10, height: Math.max(4, all * k), rx: 3, fill: 'var(--sn-data)' }))
    box.replaceChildren(s)
  }
  new ResizeObserver(paint).observe(box)
  return h('div', { class: 'st-panel', id: 'way', 'data-keep': 'page:way' }, h('div', { class: 'st-flow' }, column('Came from', L), box, column('Went to', R)),
    h('div', { class: 'st-legend' }, h('span', { class: 'is-box', style: '--c:var(--sn-data)' }, 'A page of this site'), h('span', { class: 'is-box', style: '--c:var(--sn-data-apart)' }, 'Outside the site'), h('span', { class: 'is-box', style: '--c:var(--sn-data-rest)' }, 'Left, or all the rest')),
    h('p', { class: 'st-note' }, `Opened ${num(all)} ${word(all, 'time')}; opening it again right away counts once. Press a page to see the same for it.`))
}
