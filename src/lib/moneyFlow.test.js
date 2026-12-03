import test from 'node:test'
import assert from 'node:assert/strict'
import { FLOW_BOX, INCOME, SAMPLE_FLOW, flowStreams, streamPoint } from './moneyFlow.js'

const near = (a, b) => Math.abs(a - b) < 1e-9

test('stacks every stream on the income bar and keeps its width all the way across', () => {
  const streams = flowStreams(SAMPLE_FLOW)
  assert.equal(streams[0].a0, INCOME.top); assert.ok(near(streams.at(-1).a1, INCOME.top + INCOME.height))
  for (const s of streams) assert.ok(near(s.a1 - s.a0, s.b1 - s.b0))
  assert.ok(streams.slice(1).every((s, i) => near(s.a0, streams[i].a1)))
})

test('spaces the categories apart inside the drawing', () => {
  const streams = flowStreams(SAMPLE_FLOW)
  assert.ok(streams[0].b0 >= 0 && streams.at(-1).b1 <= FLOW_BOX.height)
  assert.ok(streams.slice(1).every((s, i) => s.b0 > streams[i].b1))
  assert.equal(new Set(SAMPLE_FLOW.map(f => f.color)).size, SAMPLE_FLOW.length)
})

test('follows a stream from the income bar to its category', () => {
  const [rent] = flowStreams(SAMPLE_FLOW)
  assert.deepEqual(streamPoint(rent.line, 0), rent.line[0]); assert.deepEqual(streamPoint(rent.line, 1), rent.line[3])
  const [x, y] = streamPoint(rent.line, 0.5)
  assert.ok(near(x, rent.line[1][0])); assert.ok(near(y, (rent.line[0][1] + rent.line[3][1]) / 2))
})
