// What the admin knows: the sites, the user's settings, the chosen site and period, and the reports.
const boot = JSON.parse(document.getElementById('boot').textContent)

export const settings = { cards: {}, order: {}, rows: {}, steps: {}, ...boot.settings }
// PHP writes an empty object as a list.
for (const key of ['cards', 'order', 'rows', 'steps']) if (Array.isArray(settings[key])) settings[key] = {}

/** The time zone of the days and hours on the screen: the one chosen in the account, else that of this browser. */
const here = Intl.DateTimeFormat().resolvedOptions().timeZone || 'UTC'
// An old browser may not know a zone that was chosen in a newer one, and would then draw nothing at all.
const knows = timeZone => { try { return !!new Intl.DateTimeFormat('en-US', { timeZone }) } catch { return false } }
export const zone = settings.zone && knows(settings.zone) ? settings.zone : here
/** Said next to the times when they are not those of this browser. */
export const zoneNote = zone === here ? '' : zone.split('/').pop().replaceAll('_', ' ') + ' time'
export const sites = boot.sites
export const ALL = 'all'
const known = id => id === ALL ? sites.length > 1 : sites.some(s => s.id === id)
export const app = {
  site: known(boot.site ?? settings.site) ? boot.site ?? settings.site : sites.length > 1 ? ALL : sites[0]?.id,
  period: boot.periods.includes(settings.period) ? settings.period : '30d',
  view: boot.view || '', // the report: '' is the Dashboard; 'settings' on the pages of the settings
  item: '', // what is open in it: the address of a page
  meta: null, // of the period on the screen: see ReportService::meta()
  main: null, // the result this site is judged by
  money: false,
}
/** The address of a report: the site, the report and what is open in it, so Back and a sent link lead to the same place. */
export const address = (site, view, item) => (boot.view ? '/app#' : '#') + [site, view, item].filter(Boolean).map(encodeURIComponent).join('/')
/** One who is only a guest of the chosen site sees people, pages and sources: see GuestAccess on the server. */
export const onlyGuest = !!boot.guest
export const isGuest = (site = app.site) => site === ALL ? sites.every(s => s.guest) : !!sites.find(s => s.id === site)?.guest
export const guestMay = view => ['', 'pages', 'sources'].includes(view)
export const siteName = (id = app.site) => id === ALL ? 'All sites' : sites.find(s => s.id === id)?.domain

let timer, waiting = {}
/** Keeps a setting in the account, so it is the same on every device. */
export function save(changes) {
  Object.assign(settings, changes)
  Object.assign(waiting, changes)
  clearTimeout(timer)
  timer = setTimeout(send, 400)
}
function send() {
  if (!Object.keys(waiting).length) return
  const body = new URLSearchParams({ _csrf: boot.csrf, settings: JSON.stringify(waiting) })
  waiting = {}
  clearTimeout(timer)
  fetch('/app/settings', { method: 'POST', body, keepalive: true }).catch(() => {})
}
addEventListener('pagehide', send)

const kept = new Map(), FRESH = 5 * 60 * 1000
const keyOf = name => [name, app.site, app.period, name === 'flow' ? app.item : ''].join('|')

/** One report of the chosen site and period, 'name' or 'name?more=asked': asked for once, then kept for five minutes. */
export function report(name) {
  const key = keyOf(name), old = kept.get(key)
  if (old && Date.now() - old.at < FRESH) return old.promise
  const entry = { at: Date.now() }, [path, more] = name.split('?')
  entry.promise = fetch(`/app/data/${path}?` + new URLSearchParams({ site: app.site, period: app.period, tz: zone, ...(name === 'flow' ? { page: app.item } : {}) }) + (more ? '&' + more : '')).then(async r => {
    if (r.status === 401) { location.href = '/login'; return new Promise(() => {}) }
    if (!r.ok) throw Object.assign(new Error(`${name}: ${r.status}`), { status: r.status })
    return entry.value = await r.json()
  })
  entry.promise.catch(() => kept.delete(key))
  kept.set(key, entry)
  return entry.promise
}
/** The report if it is already here. */
export const ready = name => { const e = kept.get(keyOf(name)); return e && Date.now() - e.at < FRESH ? e.value : undefined }
