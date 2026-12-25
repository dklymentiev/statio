// The settings: pages written by the server, in the same frame. Here is only what a form cannot do by itself.
import { ALL, app, isGuest, save, settings } from './data.js'
import { closeMenu, frame, settingsOf } from './frame.js'
import { dayOf, h, ico, moment, toast } from './ui.js'

const all = s => [...document.querySelectorAll(s)]
frame(id => {
  closeMenu()
  if (id === app.site) return
  save({ site: id })
  location.href = settingsOf(id) + (id !== ALL && !isGuest(id) && location.pathname.endsWith('/team') ? '/team' : '')
})
all('.st-back').forEach(a => a.prepend(ico('ChevronLeft')))
all('time').forEach(t => { t.textContent = t.dataset.day ? dayOf(t.dateTime) : moment(t.dateTime) })
// What has been said once is not said again when the page is loaded anew.
if (/[?&](notice|error)=/.test(location.search)) history.replaceState(null, '', location.pathname)

/** A question before what cannot be taken back. Such a form does not send itself: see ask() in views/_settings.php. */
addEventListener('submit', e => {
  const form = e.target, { ask, note, go } = form.dataset
  if (!ask) return
  e.preventDefault()
  const box = h('dialog', { class: 'sn-dialog', 'aria-labelledby': 'question', onclose: () => box.remove() }, h('h2', { class: 'sn-dialog__q', id: 'question' }, ask), note && h('p', { class: 'sn-dialog__note' }, note),
    h('div', { class: 'sn-dialog__row' }, h('button', { class: 'sn-btn sn-btn--ghost', onclick: () => box.close() }, 'Cancel'), h('button', { class: 'sn-btn ' + ('mild' in form.dataset ? 'sn-btn--primary' : 'sn-btn--danger'), onclick: () => form.submit() }, go)))
  document.body.append(box)
  box.showModal()
})
addEventListener('change', e => {
  if (e.target.matches('[data-now]')) e.target.form.requestSubmit()
  if (e.target.matches('[data-guest]')) guest(e.target)
  if (e.target === zones) keepZone(zones.value)
})
// The time zone, on the page of the account.
const zones = document.getElementById('zone')
if (zones) zones.value = settings.zone || ''
let kept = zones?.value
function keepZone(to) {
  const was = kept
  kept = zones.value = to
  save({ zone: to })
  toast('Saved', to === was ? null : () => keepZone(was))
}
/** A guest is let in until a day, the others are not. */
function guest(role) {
  const until = document.getElementById('until')
  until.hidden = role.value !== 'guest'
  until.querySelector('input').disabled = until.hidden
}
all('[data-guest]').forEach(guest)

addEventListener('click', async e => {
  const button = e.target.closest('[data-copy]')
  if (!button) return
  const from = document.getElementById(button.dataset.copy)
  try { await navigator.clipboard.writeText(from.textContent) } catch { // not over plain http
    getSelection().selectAllChildren(from)
    if (!document.execCommand('copy')) return toast('Could not copy. The text is selected, copy it by hand.')
  }
  toast('Copied')
})
