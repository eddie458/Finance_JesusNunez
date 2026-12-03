import { OTHER, SERIES } from './palette.js'

// The sign-in page's decoration: one made-up month of income and where it went, not anyone's data.
// coins is how many pesos travel each stream at once, roughly in step with its size.
export const SAMPLE_FLOW = [['Rent', 12000, 4], ['Groceries', 4400, 2], ['Transport', 1900, 1], ['Dining', 1600, 1], ['Bills', 1100, 1], ['Saved', 9000, 3]]
  .map(([name, amount, coins], i) => ({ name, amount, coins, color: [...SERIES, OTHER][i] }))

// In the drawing's own units: income leaves a bar on the left, and each stream lands on its category's bar on the right.
export const FLOW_BOX = { width: 560, height: 380 }
export const INCOME = { x: 0, width: 24, top: 50, height: 280 }
const LANDING = 388, FIRST = 20, GAP = 14
const round = v => Math.round(v * 100) / 100

// Each stream keeps its width from end to end: its share of the income bar on the left, the same height on its category's bar.
export function flowStreams(items) {
  const total = items.reduce((sum, i) => sum + i.amount, 0); const scale = INCOME.height / total
  const from = INCOME.x + INCOME.width, bend = (from + LANDING) / 2
  let a = INCOME.top, b = FIRST
  return items.map(item => {
    const h = item.amount * scale; const a0 = a, a1 = a + h, b0 = b, b1 = b + h; a += h; b += h + GAP
    const d = `M${from} ${round(a0)}C${bend} ${round(a0)} ${bend} ${round(b0)} ${LANDING} ${round(b0)}L${LANDING} ${round(b1)}C${bend} ${round(b1)} ${bend} ${round(a1)} ${from} ${round(a1)}Z`
    return { ...item, a0, a1, b0, b1, to: LANDING, d, line: [[from, (a0 + a1) / 2], [bend, (a0 + a1) / 2], [bend, (b0 + b1) / 2], [LANDING, (b0 + b1) / 2]] }
  })
}

// A point on a stream's middle line, t running from 0 at the income bar to 1 at the category.
export function streamPoint([[x0, y0], [x1, y1], [x2, y2], [x3, y3]], t) {
  const u = 1 - t, a = u * u * u, b = 3 * u * u * t, c = 3 * u * t * t, d = t * t * t
  return [a * x0 + b * x1 + c * x2 + d * x3, a * y0 + b * y1 + c * y2 + d * y3]
}
