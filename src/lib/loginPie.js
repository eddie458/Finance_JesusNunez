import { OTHER, SERIES } from './palette.js'

// The sign-in page's decoration: three made-up months, not anyone's data.
// The categories keep one order in every month, so each slice can move straight to its next size.
export const SAMPLE_CATEGORIES = ['Rent', 'Groceries', 'Transport', 'Dining', 'Bills', 'Other'].map((name, i) => ({ name, color: [...SERIES, OTHER][i] }))
export const SAMPLE_MONTHS = [
  { name: 'September', amounts: [12000, 4400, 1700, 1400, 900, 600] },
  { name: 'October', amounts: [12000, 3900, 2100, 1150, 950, 1200] },
  { name: 'November', amounts: [12000, 4800, 1500, 1900, 850, 450] },
]

// Where each slice starts and how much of the circle it takes, as fractions running clockwise from 12 o'clock.
export function pieShares(amounts) {
  const total = amounts.reduce((sum, n) => sum + n, 0); let start = 0
  return amounts.map(n => { const share = { start, length: n / total }; start += n / total; return share })
}
