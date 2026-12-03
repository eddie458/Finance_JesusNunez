import { useEffect, useState } from 'react'
import { SAMPLE_CATEGORIES, SAMPLE_MONTHS, pieShares } from '../lib/loginPie'

const RADIUS = 70, CIRCLE = 2 * Math.PI * RADIUS, GAP = 2 // GAP parts neighbouring slices, measured halfway out
const SWEEP = 1200, MORPH = 900, EVERY = 4000 // ms: drawing the first month, moving to the next, and how often it moves
const MORPH_EASE = 'cubic-bezier(.65, 0, .35, 1)'
const SHARES = SAMPLE_MONTHS.map(m => pieShares(m.amounts))
const money = n => `$${n.toLocaleString('en-US')}`

// The sign-in page's decoration. The first month draws itself clockwise, then the pie moves to the next month every few seconds.
// Each slice is a thick circle stroke: its dash is the slice and its offset is where the slice starts.
export function LoginPie() {
  const [phase, setPhase] = useState('empty'); const [month, setMonth] = useState(0)
  useEffect(() => {
    // With reduced motion the first month simply shows, and stays.
    if (window.matchMedia?.('(prefers-reduced-motion: reduce)').matches) { setPhase('still'); return }
    // Two frames, so the empty pie is on screen before the sweep starts.
    let frame = requestAnimationFrame(() => { frame = requestAnimationFrame(() => setPhase('sweep')) })
    const timer = setInterval(() => { setPhase('morph'); setMonth(m => (m + 1) % SAMPLE_MONTHS.length) }, EVERY)
    return () => { cancelAnimationFrame(frame); clearInterval(timer) }
  }, [])
  const { name, amounts } = SAMPLE_MONTHS[month]; const total = amounts.reduce((sum, n) => sum + n, 0)
  return <div className="login-pie" aria-hidden="true">
    <svg viewBox="0 0 280 280"><g transform="rotate(-90 140 140)">{SHARES[month].map((share, i) => {
      const length = phase === 'empty' ? 0 : Math.max(0, share.length * CIRCLE - GAP)
      const transition = phase === 'sweep' ? `stroke-dasharray ${share.length * SWEEP}ms linear ${share.start * SWEEP}ms` : phase === 'morph' ? `stroke-dasharray ${MORPH}ms ${MORPH_EASE}, stroke-dashoffset ${MORPH}ms ${MORPH_EASE}` : 'none'
      return <circle key={SAMPLE_CATEGORIES[i].name} cx="140" cy="140" r={RADIUS} style={{ stroke: SAMPLE_CATEGORIES[i].color, strokeDasharray: `${length} ${CIRCLE}`, strokeDashoffset: -(share.start * CIRCLE + GAP / 2), transition }}/>
    })}</g></svg>
    <div className="login-pie-legend">
      <div className="login-pie-month">Spent in <span className="swap" key={`month-${month}`}>{name}</span></div>
      <div className="login-pie-total"><span className="swap" key={`total-${month}`}>{money(total)}</span></div>
      <ul>{SAMPLE_CATEGORIES.map((category, i) => <li key={category.name}><span className="dot" style={{ '--key': category.color }}/><span className="name">{category.name}</span><span className="value swap" key={`value-${month}`}>{money(amounts[i])}</span></li>)}</ul>
    </div>
  </div>
}
