import { daysInMonth, shiftMonth } from './dates.js'

// A purchase counts net of the refunds tied to it and of what others paid you back for it, and never below nothing.
// Neither a refund nor the part of an income that paid you back counts as income.
const net = t => Math.max(0,Number(t.amount_cents)-Number(t.refunded_cents||0)-Number(t.paid_back_cents||0))
const earned = t => Number(t.amount_cents)-Number(t.payback_cents||0)
const total = rows => rows.reduce((sum,t)=>sum+net(t),0)
const dayToDay = t => t.type==='expense'&&t.spending_scope!=='one_off'
const oneOff = t => t.type==='expense'&&t.spending_scope==='one_off'

// What the Overview shows for one month, from that month's and the previous month's transactions.
// Transactions hidden from insights count here, because the Overview follows the ledger. One-off purchases are kept apart,
// and a purchase refunded in full isn't counted as an expense.
export function monthSummary(rows, month, today) {
  const previous=shiftMonth(month,-1); const inMonth=key=>rows.filter(t=>t.occurred_on.startsWith(key)); const current=inMonth(month)
  const spent=current.filter(dayToDay); const earlier=inMonth(previous).filter(dayToDay)
  const byCategory={}; for (const t of spent) { const name=t.category_name||'Uncategorized'; byCategory[name]=(byCategory[name]||0)+net(t) }
  // A month in progress is compared day for day with the one before. A finished month is compared whole.
  const inProgress=today.startsWith(month); const cutoff=Math.min(Number(today.slice(8)),daysInMonth(previous))
  const soFar=total(inProgress?spent.filter(t=>t.occurred_on<=today):spent); const before=total(inProgress?earlier.filter(t=>Number(t.occurred_on.slice(8))<=cutoff):earlier)
  return { spent:total(spent), income:current.filter(t=>t.type==='income'&&!t.refund_of_id).reduce((sum,t)=>sum+earned(t),0), paidBack:spent.reduce((sum,t)=>sum+Number(t.paid_back_cents||0),0), oneOff:total(current.filter(oneOff)), count:spent.filter(t=>net(t)>0).length, categories:Object.entries(byCategory).filter(([,cents])=>cents>0).map(([name,cents])=>({name,cents})).sort((a,b)=>b.cents-a.cents), change:earlier.length?{cents:soFar-before,month:previous,sameDay:inProgress}:null }
}
