// Which report is drawn, for which site and period, and the way back.
import { learnHeights, waiting } from './bones.js'
import { begin, hold, lay } from './cards.js'
import { ALL, address, app, guestMay, isGuest, onlyGuest, ready, report, save, siteName, sites, zoneNote } from './data.js'
import { allSites, dashboard } from './dashboard.js'
import { outbound, outboundBlank } from './outbound.js'
import { firstVisits, noVisit, visit, visitBlank, visits, visitsBlank } from './visits.js'
import { closeMenu, frame } from './frame.js'
import { lead, leadBlank, leads, leadsBlank, noLead } from './leads.js'
import { traffic, trafficBlank } from './traffic.js'
import { onePage, onePageBlank, pages, pagesBlank } from './pages.js'
import { results, resultsBlank } from './results.js'
import { sources, sourcesBlank } from './sources.js'
import { $, PERIODS, h, hideTip, later, period, seg, turned } from './ui.js'

const page = $('#page')
// The site is in the address, so Back returns to the site before and a link opens the same one.
const VIEWS = { '': 'Dashboard', pages: 'Pages', sources: 'Sources', results: 'Results', outbound: 'Outbound', visits: 'Visits', traffic: 'Traffic', leads: 'Leads' }
const CARDS = { visits: 'visitCard', leads: 'leadCard' } // reports with a list whose rows open by a number
function fromAddress() {
  let parts
  try { parts = location.hash.slice(1).split('/').map(decodeURIComponent) } catch { return null }
  let [site, view = '', item = ''] = parts
  if (!guestMay(view) && isGuest(site)) view = item = ''
  return (site === ALL ? sites.length > 1 : sites.some(s => s.id === site)) && Object.hasOwn(VIEWS, view) ? { site, view, item: view === 'pages' || ((view === 'visits' || view === 'leads' && site !== ALL) && /^\d{1,18}$/.test(item)) ? item : '' } : null
}
// Back must return to the same place, but the page is drawn after the browser has tried to scroll. So the place
// is kept with the entry of the history and taken again once the cards are in.
history.scrollRestoration = 'manual'
const remember = () => {
  learnHeights()
  history.replaceState({ y: scrollY, turned: { ...turned }, fromList }, '')
}
addEventListener('click', remember, true)
addEventListener('pagehide', remember)
function turnTo(places) {
  for (const k of Object.keys(turned)) delete turned[k]
  Object.assign(turned, places)
}
function returnTo(y) {
  if (!y) return
  const go = () => {
    scrollTo({ top: y, behavior: 'instant' })
    if (!page.querySelector('.is-waiting')) stop()
  }
  const watch = new ResizeObserver(go), hands = ['wheel', 'touchstart', 'keydown', 'pointerdown']
  const stop = () => { watch.disconnect(); hands.forEach(n => removeEventListener(n, stop)) }
  hands.forEach(n => addEventListener(n, stop, { passive: true }))
  watch.observe(page)
}
function openSite(id) {
  closeMenu()
  if (id !== app.site) location.hash = address(id, isGuest(id) && !guestMay(app.view) ? '' : app.view)
  $('#site').focus({ preventScroll: true })
}
// A page opened from the list goes back to the list as it was: the same rows, the same place.
let fromList = false
const back = e => { if (fromList) { e.preventDefault(); history.back() } }
const way = () => ({ go: back, name: fromList && fromList !== 'Visits' ? fromList : '' })
function show(to, place) {
  // A visit is opened from many reports, and goes back to the one it was opened from.
  fromList = place ? place.fromList : to.item !== '' && (to.view === 'leads' ? app.view === 'leads' && !app.item : app.site === to.site && (to.view === 'visits' && app.view === 'leads' ? 'the lead' : !app.item && (to.view === 'visits' ? VIEWS[app.view] : app.view === to.view)))
  turnTo(place?.turned)
  if (to.site !== app.site) save({ site: to.site })
  Object.assign(app, to)
  frame(openSite)
  scrollTo({ top: 0, behavior: 'instant' })
  draw().then(() => returnTo(place?.y))
}
// Every link of the menu and of the tables is a plain one, so this is the only way into a report.
addEventListener('popstate', e => {
  const to = fromAddress()
  closeMenu()
  if (!to) return
  if (address(to.site, to.view, to.item) === address(app.site, app.view, app.item)) scrollTo({ top: 0, behavior: 'instant' })
  else show(to, e.state)
})

function setPeriod(p) {
  app.period = p
  save({ period: p })
  // The rows start anew, what is looked for stays.
  turnTo(Object.fromEntries(Object.entries(turned).filter(([, v]) => typeof v === 'string')))
  frame(openSite)
  page.querySelector('.st-head .sn-seg').replaceWith(periods())
  const focus = () => page.querySelector('.st-head .is-on').focus({ preventScroll: true })
  focus()
  draw().then(focus)
}
const since = day => new Date(day + 'T12:00').toLocaleDateString('en-US', { month: 'long', day: 'numeric', year: 'numeric' })
const names = Object.entries(PERIODS).map(([k, p]) => [k, p.name])
const periods = () => seg(names, app.period, setPeriod, 'Period')
function head(title) {
  const m = app.meta, span = period().last + (m && (m.late || app.period === 'all') ? (m.late ? ', measured since ' : ', since ') + since(m.from) : '')
  return h('header', { class: 'st-head' }, h('h1', {}, title), periods(),
    h('select', { class: 'st-period', 'aria-label': 'Period', onchange: e => setPeriod(e.target.value) }, names.map(([k, l]) => h('option', { value: k, selected: k === app.period }, l))),
    h('p', { class: 'st-sub' }, app.view === 'leads' ? period().last + '. Everybody who left a way to answer them.' : !m ? 'Loading' : app.view === 'visits' ? span + '. Every visit on its own, press one to open it.' : span + (m.compare ? ' against ' + period().before : '') + (app.view === 'traffic' ? '. Programs are counted here too.' : '. Only people are counted.'), app.site === ALL && app.view && !isGuest() && sites.some(s => s.guest) && ' Sites you are a guest of are not counted here.', zoneNote && ` ${zoneNote}.`))
}

// What each report is made of.
const REPORTS = {
  '': ['overview'],
  pages: ['overview', 'pages', 'pageDays'],
  page: ['overview', 'pages', 'pageDays', 'flow'],
  sources: ['overview', 'sources', 'tags'],
  results: ['overview', 'outcomes', 'sources', 'events'],
  outbound: ['overview', 'outbound'],
  visits: ['overview', 'visitCounts'],
  traffic: ['overview', 'traffic', 'automation', 'longest'],
}
const DRAW = { pages: [pages, pagesBlank], sources: [sources, sourcesBlank], results: [results, resultsBlank], outbound: [outbound, outboundBlank], visits: [visits, visitsBlank], traffic: [traffic, trafficBlank] }
let turn = 0, drawn = ''
/** The page as it is going to be, with grey bars for the figures: nothing moves when they come. */
function drawBlank(title, all) {
  if (app.view === 'leads') return page.replaceChildren(...(app.item ? leadBlank(way()) : [head(title), ...leadsBlank()]).flat(9))
  if (all) return page.replaceChildren(head(title), waiting('sites:figures'), waiting('sites:list'))
  if (app.view === 'visits' && app.item) return page.replaceChildren(...visitBlank(app.item, way()).flat(9))
  if (app.item) {
    const one = onePageBlank(back)
    return page.replaceChildren(...one.top, head(title), ...one.body)
  }
  if (app.view) return page.replaceChildren(head(title), ...DRAW[app.view][1]().flat(9))
  begin('overview', draw, true)
  page.replaceChildren(head(title), ...dashboard(null).flat(9))
  settle()
}
const settle = () => { const box = page.querySelector('.st-cols'); if (box) lay(box) }
async function draw() {
  hideTip()
  if (!app.site) return page.replaceChildren(h('header', { class: 'st-head' }, h('h1', {}, 'No sites yet')), h('p', { class: 'sn-empty' }, onlyGuest ? 'Your access has ended. The owner of the site can open it again.' : 'Add your first site and its figures will show up here.', ' ', !onlyGuest && h('a', { class: 'st-more-link', href: '/sites/new' }, 'Add a site')))
  const mine = ++turn, all = app.site === ALL && !app.view, here = address(app.site, app.view, app.item), one = CARDS[app.view] && app.item !== '', people = app.view === 'leads'
  const names = one ? [CARDS[app.view] + '?id=' + app.item] : people ? ['leads'] : all ? ['sites'] : app.view === 'visits' ? [...REPORTS.visits, firstVisits()] : REPORTS[app.item ? 'page' : app.view].filter(n => !isGuest() || !['flow', 'tags'].includes(n)), title = one ? (people ? 'Lead ' : 'Visit ') + app.item : app.item || (all ? 'All sites' : VIEWS[app.view])
  document.title = (one ? title : app.item || VIEWS[app.view]) + ', ' + siteName()
  // While another period loads the figures stay where they are. Those of another site or report do not: they
  // would stand under a name that is not theirs.
  if (here !== drawn && !names.every(ready)) {
    app.meta = null
    app.main = null
    drawBlank(title, all)
    drawn = here
  }
  page.classList.add('is-waiting')
  page.setAttribute('aria-busy', 'true')
  let got, failed
  try { got = await Promise.all(names.map(report)) } catch (e) { failed = e }
  if (mine !== turn) return
  page.classList.remove('is-waiting')
  page.removeAttribute('aria-busy')
  if (failed) {
    app.meta = null
    drawn = ''
    if (one && failed.status === 404) return page.replaceChildren(...(people ? noLead(way()) : noVisit(app.item, way())).flat(9))
    page.replaceChildren(head(title), later(names, () => { draw(); return [] }))
    return
  }
  const [first, ...rest] = got.map(r => r.data)
  app.meta = got[0].meta
  hold(here === drawn)
  drawn = here
  if (one) return page.replaceChildren(...(people ? lead : visit)(first, way()).flat(9).filter(Boolean))
  if (people) return page.replaceChildren(head(title), ...leads(first).flat(9))
  if (all) return page.replaceChildren(head(title), ...allSites(first, openSite).flat(9))
  app.main = first.main
  app.people = first.totals.people
  app.money = first.totals.money[0] + first.totals.money[1] > 0
  if (app.item) {
    const one = onePage(app.item, rest[0], rest[1], rest[2], back)
    return page.replaceChildren(...one.top, head(title), ...one.body.flat(9))
  }
  if (app.view) return page.replaceChildren(head(title), ...DRAW[app.view][0](...rest).flat(9).filter(Boolean))
  begin('overview', draw)
  page.replaceChildren(head(title), ...dashboard(first).flat(9))
  settle()
}

const asked = fromAddress()
if (asked) Object.assign(app, asked)
if (app.site) history.replaceState(history.state, '', address(app.site, app.view, app.item))
fromList = !!history.state?.fromList
turnTo(history.state?.turned)
frame(openSite)
draw().then(() => returnTo(history.state?.y))
