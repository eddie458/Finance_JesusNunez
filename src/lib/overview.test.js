import { test } from 'node:test'
import assert from 'node:assert/strict'
import { monthSummary } from './monthSummary.js'
import { netWorthPoints } from './netWorth.js'
import { categoryColors, foldCategories, OTHER, SERIES } from './palette.js'
import { shareLabel, slices } from './pie.js'
import { plainMoney } from './money.js'
import { dayHeading } from './dates.js'

const row = (type, amount_cents, occurred_on, category_name=null, more={}) => ({ type, amount_cents, occurred_on, category_name, ...more })

test('adds up the month and leaves transfers and other months out', () => {
  const rows=[row('expense',1000,'2026-11-02','Food'),row('expense','250','2026-11-03'),row('income',5000,'2026-11-01'),row('transfer',9000,'2026-11-01'),row('expense',700,'2026-10-20','Food')]
  const s=monthSummary(rows,'2026-11','2026-11-06')
  assert.equal(s.spent,1250); assert.equal(s.income,5000); assert.equal(s.count,2)
  assert.deepEqual(s.categories,[{name:'Food',cents:1000},{name:'Uncategorized',cents:250}])
})

test('compares a month in progress day for day', () => {
  const rows=[row('expense',100,'2026-11-05'),row('expense',900,'2026-11-20'),row('expense',300,'2026-10-05'),row('expense',5000,'2026-10-06'),row('expense',7000,'2026-10-07')]
  const {change}=monthSummary(rows,'2026-11','2026-11-06')
  assert.deepEqual(change,{cents:100-5300,month:'2026-10',sameDay:true})
})

test('stops at the last day of a shorter previous month', () => {
  const rows=[row('expense',100,'2026-03-31'),row('expense',400,'2026-02-28')]
  assert.equal(monthSummary(rows,'2026-03','2026-03-31').change.cents,-300)
})

test('compares a finished month whole, and skips the comparison with nothing before it', () => {
  const rows=[row('expense',100,'2026-10-05'),row('expense',400,'2026-09-30')]
  assert.deepEqual(monthSummary(rows,'2026-10','2026-11-06').change,{cents:-300,month:'2026-09',sameDay:false})
  assert.equal(monthSummary([row('expense',100,'2026-11-05')],'2026-11','2026-11-06').change,null)
})

test('runs net worth forward and keeps the last 12 months', () => {
  const points=netWorthPoints({opening_cents:1000,months:[{month:'2025-01',net_cents:'500'},{month:'2026-11',net_cents:'-200'}]},'2026-11')
  assert.equal(points.length,12); assert.equal(points[0].month,'2025-12'); assert.equal(points[0].cents,1500); assert.equal(points.at(-1).cents,1300)
  assert.deepEqual(netWorthPoints(undefined,'2026-11'),[{month:'2026-11',cents:0,value:0}])
})

test('keeps a category on its color whatever the month holds', () => {
  const colors=categoryColors([{category:'Rent',total_cents:'9000'},{category:'Food',total_cents:'5000'},{category:'Food',total_cents:'5000'},...['a','b','c','d','e'].map(category=>({category,total_cents:10}))])
  assert.equal(colors.colorOf('Food'),SERIES[0]); assert.equal(colors.colorOf('Rent'),SERIES[1]); assert.equal(colors.colorOf('Unknown'),OTHER)
  const folded=foldCategories([{name:'Rent',cents:100},{name:'e',cents:40},{name:'Pets',cents:30}],colors)
  assert.deepEqual(folded.map(c=>c.name),['Rent','Other'])
  assert.equal(folded.reduce((s,c)=>s+c.cents,0),170)
})

test('folds a category called Other into the shared Other', () => {
  const colors=categoryColors([{category:'Other',total_cents:900},{category:'Food',total_cents:100}])
  assert.deepEqual(colors.top,['Food']); assert.equal(colors.colorOf('Other'),OTHER)
  assert.deepEqual(foldCategories([{name:'Other',cents:90},{name:'Food',cents:10},{name:'Pets',cents:5}],colors).map(c=>[c.name,c.cents]),[['Other',95],['Food',10]])
})

test('gives each slice its share of the circle, clockwise from 12 o’clock', () => {
  const [big,small]=slices([{name:'a',cents:300},{name:'b',cents:100}])
  assert.equal(big.sweep,270); assert.equal(small.sweep,90)
  assert.equal(big.d,'M0 0L0 -100A100 100 0 1 1 -100 0Z'); assert.equal(small.d,'M0 0L-100 0A100 100 0 0 1 0 -100Z')
  assert.equal(big.label,'75%'); assert.equal(big.labelled,true)
})

test('keeps tiny categories visible and the circle whole', () => {
  const pie=slices([{name:'a',cents:1000000},{name:'b',cents:1},{name:'c',cents:1}])
  assert.equal(pie[1].sweep,4); assert.equal(pie[1].labelled,false); assert.equal(pie[1].label,'<1%')
  assert.ok(Math.abs(pie.reduce((sum,s)=>sum+s.sweep,0)-360)<1e-9)
})

test('draws a lone category as a whole circle with its label in the middle', () => {
  const [only]=slices([{name:'only',cents:5}])
  assert.ok(only.d.startsWith('M0 -100A')); assert.equal(only.label,'100%'); assert.ok(Math.abs(only.labelX)<1&&Math.abs(only.labelY)<1)
})

test('never rounds a share into looking like all or nothing', () => {
  assert.equal(shareLabel(.47),'<1%'); assert.equal(shareLabel(99.53),'>99%'); assert.equal(shareLabel(100),'100%'); assert.equal(shareLabel(33.4),'33%')
})

test('shows the symbol without the currency code', () => {
  assert.equal(plainMoney(-1248075,'MXN'),'−$12,480.75'); assert.equal(plainMoney(5000,'EUR'),'€50.00'); assert.equal(plainMoney(5000,'GBP'),'50.00 GBP')
})

test('names recent days', () => {
  assert.equal(dayHeading('2026-11-06','2026-11-06'),'Today'); assert.equal(dayHeading('2026-11-05','2026-11-06'),'Yesterday'); assert.equal(dayHeading('2026-10-30','2026-11-06'),'Oct 30'); assert.equal(dayHeading('2025-12-30','2026-01-02'),'Dec 30, 2025')
})

test('counts a purchase net of its refunds, never a refund as income, and keeps one-offs apart', () => {
  // The Food purchase was refunded in full, so only Home is counted as an expense.
  const rows=[row('expense',10000,'2026-11-02','Home',{refunded_cents:'2500'}),row('expense',4000,'2026-11-03','Food',{refunded_cents:4000}),row('income',2500,'2026-11-20',null,{refund_of_id:1}),row('income',9000,'2026-11-01'),row('expense',12340000,'2026-11-04','Car',{spending_scope:'one_off'}),row('expense',300,'2026-10-02','Food')]
  const s=monthSummary(rows,'2026-11','2026-11-30')
  assert.equal(s.spent,7500); assert.equal(s.income,9000); assert.equal(s.oneOff,12340000); assert.equal(s.count,1)
  assert.deepEqual(s.categories,[{name:'Home',cents:7500}])
  assert.equal(s.change.cents,7500-300)
})

test('counts a purchase net of what others paid you back, and never the payback as income', () => {
  const rows=[row('expense',118680,'2026-11-02','Gifts',{paid_back_cents:'59340'}),row('income',150000,'2026-11-04',null,{payback_cents:'59340'}),row('income',60000,'2026-11-05',null,{payback_cents:'60000'}),
    row('expense',352460,'2026-11-06','Home',{refunded_cents:'352460',paid_back_cents:'335990'})]
  const s=monthSummary(rows,'2026-11','2026-11-30')
  assert.equal(s.spent,59340); assert.equal(s.income,90660); assert.equal(s.paidBack,395330)
  assert.deepEqual(s.categories,[{name:'Gifts',cents:59340}],'a charge refunded and also paid back costs nothing, never less')
})
