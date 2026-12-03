import { useEffect, useMemo, useRef } from 'react'
import { FLOW_BOX, INCOME, SAMPLE_FLOW, flowStreams, streamPoint } from '../lib/moneyFlow'

const STREAMS = flowStreams(SAMPLE_FLOW)
const TOTAL = SAMPLE_FLOW.reduce((sum, s) => sum + s.amount, 0)
const POUR_AT = 350, POUR = 1500 // ms: when the income starts pouring out, and how long it takes to reach every category
const COINS_AT = 1800, TRIP = 3400 // ms: when the first peso sets off, and how long each trip takes
// The pesos on one stream travel evenly spaced, and each stream starts a little after the one above it.
const COINS = STREAMS.flatMap((stream, k) => Array.from({ length: stream.coins }, (_, j) => ({ stream, delay: COINS_AT + k * 210 + j * TRIP / stream.coins })))
const money = n => `$${n.toLocaleString('en-US')}`
const easeInOut = t => t < 0.5 ? 4 * t * t * t : 1 - (-2 * t + 2) ** 3 / 2

// The sign-in page's decoration. The income pours out into a stream per category, and then pesos keep flowing along them.
// The pour and the pesos move frame by frame on the drawing itself, so React never re-renders while they run.
export function MoneyFlow() {
  const still = useMemo(() => Boolean(window.matchMedia?.('(prefers-reduced-motion: reduce)').matches), [])
  const pour = useRef(null); const coins = useRef([])
  useEffect(() => {
    if (still) return
    const hidden = window.matchMedia?.('(max-width: 860px)') // phones hide the panel's art, so nothing needs to move
    const start = performance.now(); let frame, poured = false
    const tick = now => {
      frame = requestAnimationFrame(tick)
      if (hidden?.matches) return
      const t = now - start
      // Until it is done, whenever the next frame comes: a page opened in a background tab gets no frames until it is shown.
      if (!poured) { const p = Math.min(1, Math.max(0, (t - POUR_AT) / POUR)); pour.current?.setAttribute('width', (FLOW_BOX.width * easeInOut(p)).toFixed(1)); poured = p === 1 }
      COINS.forEach((coin, n) => {
        const el = coins.current[n]; const since = t - coin.delay
        if (!el || since < 0) return
        const p = since % TRIP / TRIP; const [x, y] = streamPoint(coin.stream.line, easeInOut(p))
        el.setAttribute('cx', x.toFixed(1)); el.setAttribute('cy', y.toFixed(1))
        el.setAttribute('opacity', p < 0.1 ? (p / 0.1).toFixed(2) : p > 0.88 ? ((1 - p) / 0.12).toFixed(2) : '1')
      })
    }
    frame = requestAnimationFrame(tick)
    return () => cancelAnimationFrame(frame)
  }, [still])
  return <svg className="money-flow" viewBox={`0 0 ${FLOW_BOX.width} ${FLOW_BOX.height}`} aria-hidden="true">
    <defs><clipPath id="money-flow-pour"><rect ref={pour} x="0" y="0" width={still ? FLOW_BOX.width : 0} height={FLOW_BOX.height}/></clipPath></defs>
    <g className="money-flow-in">
      <text className="money-flow-caption" x={INCOME.x} y="12">Income</text>
      <text className="money-flow-income" x={INCOME.x} y="38">{money(TOTAL)}</text>
      <rect x={INCOME.x} y={INCOME.top} width={INCOME.width} height={INCOME.height} rx="8" fill="#a6edc4"/>
    </g>
    <g clipPath="url(#money-flow-pour)">{STREAMS.map(s => <path key={s.name} d={s.d} fill={s.color} opacity="0.55"/>)}</g>
    {STREAMS.map((s, k) => <g key={s.name} className="money-flow-arrive" style={{ animationDelay: `${1200 + k * 70}ms` }}>
      <rect x={s.to} y={s.b0} width="16" height={s.b1 - s.b0} rx="5" fill={s.color}/>
      <text x={s.to + 26} y={(s.b0 + s.b1) / 2} dominantBaseline="central"><tspan className="money-flow-name">{s.name}</tspan><tspan className="money-flow-amount" dx="7">{money(s.amount)}</tspan></text>
    </g>)}
    {!still && COINS.map((coin, n) => <circle key={n} ref={el => { coins.current[n] = el }} className="money-flow-coin" r="4" opacity="0"/>)}
  </svg>
}
