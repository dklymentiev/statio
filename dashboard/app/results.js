// Results: what people did that matters to the site, where they stop on the way, and every event behind it.
import { waiting } from './bones.js'
import { ALL, app, save, settings, siteName } from './data.js'
import { pageLink } from './pages.js'
import { visitLink } from './visits.js'
import { cell, channel, delta, h, help, ico, kindName, later, moment, named, note, num, openable, pct, spark, table, turned, usd, word } from './ui.js'

const NAMES = { newsletter_subscribe: 'Newsletter', contact_form: 'Contact form', phone_click: 'Tapped the phone number', email_click: 'Clicked the email', reveal_contact: 'Opened the contacts', macos_waitlist: 'Waitlist' }
const EVENTS = { add_to_cart: 'Added to cart', checkout_start: 'Started checkout', checkout_opened: 'Opened the checkout', purchase: 'Ordered', sign_up: 'Signed up', signup: 'Signed up', outbound_click: 'Left for another site', form_submit: 'Sent a form', phone_click: 'Tapped the phone number', email_click: 'Clicked the email' }
const title = (name, text, more) => h('h2', { class: 'sn-section__title st-over' }, name, more, text && h('small', {}, text))
const group = (...kids) => h('div', { class: 'sn-group' }, kids)
const part = (id, ...kids) => h('div', { class: 'st-part', 'data-keep': 'results:' + id }, kids)
const code = t => h('code', { class: 'st-code' }, t)
const zero = n => n ? num(n) : h('span', { class: 'st-delta is-none' }, '0')

// While a part is counted again it shows what it had.
const keepOld = (box, next) => { const old = box.querySelector('.st-part'); if (old && next.matches('.is-waiting')) next.replaceChildren(...old.childNodes) }

/** Steps one under another: each with its bar, its number and its share of the step before. */
const steps = rows => h('div', { class: 'st-panel is-steps' }, rows.map((s, i) => h('div', { class: 'st-step' }, h('span', {}, s.name), h('div', { class: 'st-bar' }, s.n[0] > 0 && h('i', { style: `width:${Math.min(100, 100 * s.n[0] / rows[0].n[0])}%` })), h('b', {}, num(s.n[0])),
  h('small', {}, i > 0 && (rows[i - 1].n[0] ? '' : '\u00a0'), i > 0 && rows[i - 1].n[0] > 0 && (pct(...[s, rows[i - 1]].map(x => x.n[0])) + ' of the step before' + (app.meta.compare && rows[i - 1].n[1] ? ', was ' + pct(s.n[1], rows[i - 1].n[1]) : ''))), s.tools)))

function did(o) {
  const n = o.not_counted, left = [[n.test_orders, 'test orders'], [n.zero_orders, 'orders for $0'], [n.automation_leads, 'leads left by automation']].filter(([x]) => x).map(([x, what]) => `${num(x)} ${what}`)
  const rows = o.results.filter(r => r.n[0] || r.n[1])
  return part('did', group(table('results:did', [['Result'], ['Count'], ['Change', 'is-change'], ...(app.money ? [['Money']] : [])], rows, r => h('tr', {}, cell(NAMES[r.detail] || r.detail.replace(/_/g, ' ') || kindName[r.kind][0]), cell(zero(r.n[0])), cell(delta(r.n), 'is-change'), app.money && cell(r.money[0] ? usd(r.money[0]) : '')), { none: 'No results in this period.' })), note(left.length ? 'Not counted: ' + left.join(', ') + '.' : '\u00a0'))
}
function byChannel(channels) {
  const kind = app.main, rows = kind ? channels.filter(c => c[kind][0]).sort((a, b) => b[kind][0] - a[kind][0]) : []
  return part('channels', group(table('results:channels', [['Channel'], [kind ? kindName[kind][0] : 'Results'], ['Change', 'is-change'], ...(app.money ? [['Money']] : [])], rows, c => h('tr', {}, named(channel[c.channel] || c.channel, c[kind][0] / rows[0][kind][0]), cell(num(c[kind][0])), cell(delta(c[kind]), 'is-change'), app.money && cell(c.money[0] ? usd(c.money[0]) : '')), { none: 'No results in this period.' })))
}

/** Every event of the site; one opens to what it was about and where it happened. */
function events(list) {
  const row = e => {
    const figures = (r, line) => [cell(num(r.times[0])), cell(delta(r.times), 'is-change'), cell(num(r.people[0]), 'is-wide'), cell(line, 'is-line')]
    const sub = (name, r) => h('tr', { class: 'is-sub' }, h('td', {}, h('span', { class: 'st-name' }, name)), figures(r))
    const more = [...e.details.slice(0, 10).map(d => sub(d.detail, d)), ...e.pages.slice(0, 10).map(p => sub(p.page === 'unknown' ? 'No page known, sent by a server' : ['on ', pageLink(p.page)], p))]
    return openable('results:open', e.event, code(e.event), figures(e, spark(app.meta.points, { now: e.days, what: 'times' })), more)
  }
  return part('events', group(table('results:events', [['Event'], ['Times'], ['Change', 'is-change'], ['People', 'is-wide'], [{ hour: 'Hour by hour', day: 'Day by day', week: 'Week by week' }[app.meta.unit], 'is-line']], list, row, { none: 'No events in this period.' })))
}

// The steps one puts together: any page or any event after another, by the same person. What there is to choose
// from does not depend on the period. Kept in the account for each site.
const MOST = 8
function ownSteps(known) {
  // An example to start from: the home page, then the last thing the site is for. Links that lead away are on every site.
  const usual = [app.site === ALL ? 'page' : 'page:/', 'event:' + (known.at(-1) || 'outbound_click')]
  const mine = () => settings.steps[app.site] || usual, box = h('div', { class: 'st-own', 'data-keep': 'results:own' })
  const label = s => { const name = s.slice(s.indexOf(':') + 1); return s === 'page' ? 'Any page' : s === 'page:/' ? 'Home page' : s.startsWith('event:') ? EVENTS[name] || name.replace(/_/g, ' ') : name }
  const change = (next, focus) => { save({ steps: { ...settings.steps, [app.site]: next } }); draw(focus) }
  const choice = (value, i, { events, pages }) => {
    const option = v => h('option', { value: v, selected: v === value }, label(v)), does = events.map(e => 'event:' + e), opens = ['page', ...pages.map(p => 'page:' + p)]
    return h('label', {}, h('span', {}, i ? 'Then' : 'First'), h('select', { 'aria-label': `Step ${i + 1}`, onchange: e => change(mine().with(i, e.target.value), i) },
      !does.includes(value) && !opens.includes(value) && option(value), h('optgroup', { label: 'Did' }, does.map(option)), h('optgroup', { label: 'Opened a page' }, opens.map(option))))
  }
  function draw(focus) {
    const now = mine(), had = box.offsetHeight
    if (had) box.style.minHeight = had + 'px'
    const figures = later(['ownSteps?' + new URLSearchParams({ steps: JSON.stringify(now) }), 'stepChoices'], (rows, choices) => {
      box.style.minHeight = ''
      return [steps(rows.map((n, i) => ({ n, name: choice(now[i], i, choices), tools: now.length > 1 && h('button', { class: 'st-drop', 'aria-label': `Remove step ${i + 1}`, title: 'Remove', onclick: () => change(now.toSpliced(i, 1), Math.max(0, i - 1)) }, ico('X')) }))),
        h('p', { class: 'st-note is-long' }, !rows[0][0] ? 'Nobody made the first step in this period.' : rows.length > 1 ? `${num(rows[0][0])} ${word(rows[0][0], 'person', 'people')} made the first step, ${num(rows.at(-1)[0])} of them went on to the last one: ${pct(rows.at(-1)[0], rows[0][0])}.` : `${num(rows[0][0])} ${word(rows[0][0], 'person', 'people')} did this.`)]
    })
    keepOld(box, figures)
    box.replaceChildren(figures, h('div', { class: 'st-tools is-one is-under' }, now.length < MOST && h('button', { class: 'sn-btn sn-btn--ghost', id: 'more-steps', onclick: () => change([...now, 'page'], now.length) }, ico('Plus'), 'Add a step'),
      settings.steps[app.site] && h('button', { class: 'st-usual', id: 'usual-steps', onclick: () => { const { [app.site]: _, ...rest } = settings.steps; save({ steps: rest }); draw(0) } }, ico('Undo2'), 'Start over')))
    if (focus != null) { const set = () => box.querySelectorAll('select')[focus]?.focus({ preventScroll: true }); if (figures.matches('.is-waiting')) new MutationObserver((_, o) => { o.disconnect(); set() }).observe(figures, { childList: true }); else set() }
  }
  draw()
  return box
}

/** Events one by one, the newest first; one of them can be chosen. */
function feed(list) {
  const names = list.map(e => e.event), box = h('div', { 'data-keep': 'results:feed' }), key = 'results:event'
  const about = r => [app.site === ALL && siteName(r.site), r.label, ...Object.entries(r.data).map(([k, v]) => k + ': ' + (typeof v === 'object' ? JSON.stringify(v) : v))].filter(Boolean).join(', ')
  function draw() {
    const on = names.includes(turned[key]) ? turned[key] : '', had = box.offsetHeight
    if (had) box.style.minHeight = had + 'px'
    const rows = later(['eventList?' + new URLSearchParams({ event: on })], l => {
      box.style.minHeight = ''
      return [group(table('results:feed', [['Event'], ['When'], ['Value'], ['Details', 'is-wide is-text']], l.rows, r => {
        const href = r.visit && visitLink(r.visit)
        return h('tr', { class: href ? 'is-open-able' : null, onclick: e => { if (href && !e.target.closest('a')) location.hash = href } }, h('td', {}, href ? h('a', { class: 'st-link', href }, code(r.event)) : code(r.event)), cell(moment(r.at)), cell(r.value == null ? '' : r.value.toLocaleString('en-US')), cell(about(r), 'is-wide is-text'))
      }, { extra: 'st-feed', none: 'No events in this period.' })), h('p', { class: 'st-note is-long' }, l.total > l.rows.length ? `The last ${num(l.rows.length)} of ${num(l.total)}. ` : '', 'Test orders are here too. Press an event to see its visit.')]
    })
    keepOld(box, rows)
    box.replaceChildren(rows)
  }
  draw()
  const pick = h('select', { onchange: e => { turned[key] = e.target.value; delete turned['results:feed']; draw() } }, h('option', { value: '' }, 'All events'), names.map(e => h('option', { value: e, selected: e === turned[key] }, e)))
  return [h('div', { class: 'st-tools is-one' }, h('label', { class: 'st-pick' }, 'Show ', pick)), box]
}

const heads = () => ({ way: title('Where they stop', 'people'), did: title('What they did'), channels: title(app.main ? kindName[app.main][0] + ' by channel' : 'By channel'), own: title('Your own steps', 'how many did one thing and then another', help('Your own steps', 'Shows how many people did one thing and then another.',
    'Example: does a product page sell? First: choose that page. Then: choose Ordered. You see how many opened the page, and how many of them ordered later.',
    'Add a step to put something in between, such as Added to cart. Your choice is kept for this site.')), events: title('Events', 'people only, press one to see what and where'), feed: title('Event by event', 'the newest first') })
const two = (...sides) => h('div', { class: 'st-two' }, sides.map(s => h('div', {}, s)))
export function results(o, sources, list) {
  const t = heads(), way = o.steps.map(s => ({ name: s.name, n: s.people }))
  return [
    way.length > 1 && [t.way, part('way', steps([{ name: app.site === ALL ? 'Came to the sites' : 'Came to the site', n: app.people }, ...way]))],
    two([t.did, did(o)], [t.channels, byChannel(sources.channels)]),
    [t.own, ownSteps(o.steps.map(s => s.event))],
    t.events, events(list), t.feed, feed(list),
  ]
}
/** The same screen before its figures are here. */
export const resultsBlank = () => { const t = heads(), tools = () => h('div', { class: 'st-tools is-one' }); return [t.way, waiting('results:way'), two([t.did, waiting('results:did')], [t.channels, waiting('results:channels')]), t.own, waiting('results:own'), t.events, waiting('results:events'), t.feed, tools(), waiting('results:feed')] }
