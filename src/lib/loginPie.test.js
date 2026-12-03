import test from 'node:test'
import assert from 'node:assert/strict'
import { SAMPLE_CATEGORIES, SAMPLE_MONTHS, pieShares } from './loginPie.js'

test('splits a month into slices that go round the circle once, in order', () => {
  assert.deepEqual(pieShares([3, 1]), [{ start: 0, length: 0.75 }, { start: 0.75, length: 0.25 }])
  for (const month of SAMPLE_MONTHS) {
    const shares = pieShares(month.amounts); const last = shares.at(-1)
    assert.ok(Math.abs(last.start + last.length - 1) < 1e-9)
    assert.ok(shares.every(s => s.length > 0))
  }
})

test('gives every sample month one amount per category, each category its own color', () => {
  for (const month of SAMPLE_MONTHS) assert.equal(month.amounts.length, SAMPLE_CATEGORIES.length)
  assert.equal(new Set(SAMPLE_CATEGORIES.map(c => c.color)).size, SAMPLE_CATEGORIES.length)
  assert.ok(SAMPLE_CATEGORIES.every(c => /^#[0-9a-f]{6}$/.test(c.color)))
})
