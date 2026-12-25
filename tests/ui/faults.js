/** What must hold on every screen at every width: nothing spills, no holes, a row is one line. */
module.exports = () => {
  const out = [], phone = innerWidth <= 760, W = document.documentElement
  if (W.scrollWidth > innerWidth) out.push('the page is wider than the screen by ' + (W.scrollWidth - innerWidth))
  for (const t of document.querySelectorAll('.st-t')) {
    if (!t.offsetWidth) continue
    const name = t.querySelector('th').textContent, edge = [...t.rows[0].cells].filter(c => c.offsetWidth).at(-1)
    if (parseFloat(getComputedStyle(edge).paddingRight) < 14) out.push(name + ': the last column touches the edge')
    if (t.offsetWidth > t.parentNode.clientWidth + 1) out.push(name + ': the table spills out')
    for (const r of t.tBodies[0].rows) {
      if (r.hidden) continue
      if (r.offsetHeight > (phone ? 78 : 49)) { out.push(name + ': a row of two lines'); break }
      const cut = [...r.cells].slice(1).find(c => c.offsetWidth && !c.matches('.is-cut, .is-line, .is-text') && c.scrollWidth > c.clientWidth + 1)
      if (cut) { out.push(name + ': a figure is cut: ' + cut.textContent); break }
      if (r.cells[0].offsetWidth < 110) { out.push(name + ': no room for the name'); break }
    }
  }
  const cards = [...document.querySelectorAll('.st-cols > section')]
  for (const c of cards) { const g = c.parentNode.getBoundingClientRect(), q = c.getBoundingClientRect(), alone = !cards.some(o => o !== c && Math.abs(o.getBoundingClientRect().top - q.top) < 2); if (alone && q.width < g.width - 2) out.push('a hole beside ' + c.dataset.id) }
  for (const b of document.querySelectorAll('button, a, select, input')) if (b.offsetWidth && !(b.textContent.trim() || b.getAttribute('aria-label') || b.labels?.length)) out.push('a control without a name: ' + b.className)
  return out
}
