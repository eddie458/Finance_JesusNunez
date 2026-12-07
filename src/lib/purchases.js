// The API sends numbers as strings, so everything here reads them with Number().

export const STATUS_LABELS = { completed:'Completed', pending:'Pending', cancelled:'Cancelled', returned:'Returned', refunded:'Refunded' }
export const ITEM_STATUS_LABELS = { delivered:'Delivered', pending:'Pending', cancelled:'Cancelled', returned:'Returned', refunded:'Refunded' }
export const LINK_LABELS = { linked:'Linked to a charge', partial:'Partly linked', unlinked:'No charge linked' }

// Accents and capitals don't matter to search, or to telling stores apart.
export const fold = text => String(text??'').normalize('NFD').replace(/[̀-ͯ]/g,'').toLowerCase().trim()
export const storeKey = store => fold(store).replace(/\s+/g,' ')
export const purchaseYear = p => String(p.ordered_on).slice(0,4)

// What a purchase cost in the end: nothing if it was cancelled, and less whatever was refunded.
export const purchaseNet = p => p.status==='cancelled'?0:Math.max(0,Number(p.total_cents)-Number(p.refunded_cents||0))
export const linkedCents = p => (p.payments??[]).reduce((sum,pay)=>sum+Number(pay.amount_cents),0)
// The part of a purchase that no linked charge covers yet.
export const unpaidCents = p => Math.max(0,purchaseNet(p)-linkedCents(p))

// "none" is a purchase that needs no charge: cancelled before it was charged, or refunded with nothing linked.
export function linkState(p) {
  const net=purchaseNet(p), linked=linkedCents(p)
  if (linked>0&&linked>=net) return 'linked'
  if (net===0) return 'none'
  return linked>0?'partial':'unlinked'
}

// The item a purchase goes by: its priciest one that wasn't cancelled, which is also how the ledger names the charge for it.
export function mainItem(p) {
  const items=p.items??[]; const kept=items.filter(i=>i.status!=='cancelled'); const pool=kept.length?kept:items
  return pool.reduce((best,i)=>best===null||Number(i.total_cents)>Number(best.total_cents)?i:best,null)
}

// Who each item was bought for. A share is their part of what the item cost, and what they've paid back is part of that.
export const sharesOf = p => (p.items??[]).flatMap(i=>(i.shares??[]).map(s=>({...s,item:i,purchase:p})))
export const owedCents = s => Math.max(0,Number(s.share_cents)-Number(s.paid_cents))
export const paidBackCents = p => sharesOf(p).reduce((sum,s)=>sum+Number(s.paid_cents),0)
export const owedOnPurchase = p => sharesOf(p).reduce((sum,s)=>sum+owedCents(s),0)
// Your part: what the purchase cost in the end, less what was bought for other people.
export const ownCents = p => Math.max(0,purchaseNet(p)-sharesOf(p).reduce((sum,s)=>sum+Number(s.share_cents),0))
// The people a purchase was bought for, each once, in the order its items name them.
export const peopleFor = p => [...new Map(sharesOf(p).map(s=>[String(s.person_id),s.person_name])).values()]

export const purchaseText = p => fold([p.store,p.order_ref,p.seller,p.note,...(p.items??[]).flatMap(i=>[i.name,i.variant,i.product_ref,...(i.shares??[]).flatMap(s=>[s.person_name,s.note])])].filter(Boolean).join(' '))

// "self" is a purchase bought only for you. Any other person is an id: purchases with an item bought for them.
const boughtFor = (p, person) => person==='self'?!sharesOf(p).length:sharesOf(p).some(s=>String(s.person_id)===person)

// Every word of the search has to appear somewhere in the purchase: its store, order number, seller, note, items or the people they were for.
export function filterPurchases(purchases, { store='', year='', status='', link='', person='', query='' }={}, textOf=purchaseText) {
  const words=fold(query).split(/\s+/).filter(Boolean)
  return purchases.filter(p=>(!store||storeKey(p.store)===store)&&(!year||purchaseYear(p)===year)&&(!status||p.status===status)&&(!link||linkState(p)===link)&&(!person||boughtFor(p,person))&&(!words.length||words.every(w=>textOf(p).includes(w))))
}

// For each person: what was bought for them, what they still owe, and what they paid you back, whoever it was for.
// Paybacks with no one named count only in the total. The people who owe the most come first.
export function peopleTotals(purchases, people=[]) {
  const rows=new Map(); const row=(id,name)=>rows.get(String(id))??rows.set(String(id),{id:String(id),name,items:0,share:0,owed:0,paid:0}).get(String(id))
  for (const pe of people) row(pe.id,pe.name)
  let unnamed=0
  for (const s of purchases.flatMap(sharesOf)) {
    const r=row(s.person_id,s.person_name); r.items++; r.share+=Number(s.share_cents); r.owed+=owedCents(s)
    const paid=Number(s.paid_cents); if (!paid) continue
    if (s.paid_by_id==null) unnamed+=paid; else row(s.paid_by_id,s.paid_by_name).paid+=paid
  }
  const list=[...rows.values()].sort((a,b)=>b.owed-a.owed||(b.share+b.paid)-(a.share+a.paid)||a.name.localeCompare(b.name))
  const sum=key=>list.reduce((total,r)=>total+r[key],0)
  return { people:list, share:sum('share'), owed:sum('owed'), paid:sum('paid')+unnamed, unnamed }
}

const dayDistance = (a, b) => Math.abs(Date.parse(`${a}T12:00:00Z`)-Date.parse(`${b}T12:00:00Z`))/86400000

// Income that could have brought a payback: not a refund, with money not yet taken by other paybacks, the same amount
// first, then the closest day. The share's own payback is given back to the income it came in, so it stays a choice.
export function paybackCandidates(income, share, paidCents, day) {
  const own=t=>share&&String(share.payback_transaction_id)===String(t.id)?Number(share.paid_cents):0
  return income
    .filter(t=>t.type==='income'&&!t.refund_of_id)
    .map(t=>({...t,left:Number(t.amount_cents)-Number(t.payback_cents||0)+own(t),days:dayDistance(t.occurred_on,day)}))
    .filter(t=>t.left>0)
    .map(t=>({...t,exact:t.left===paidCents||Number(t.amount_cents)===paidCents}))
    .sort((a,b)=>Number(b.exact)-Number(a.exact)||a.days-b.days||Number(a.id)-Number(b.id))
}

// Each store once, spelled the way it first appears, the busiest first.
export function purchaseStores(purchases) {
  const stores=new Map(); for (const p of purchases) { const key=storeKey(p.store); const s=stores.get(key)??stores.set(key,{key,name:p.store.trim(),count:0}).get(key); s.count++ }
  return [...stores.values()].sort((a,b)=>b.count-a.count||a.name.localeCompare(b.name))
}

export const purchaseYears = purchases => [...new Set(purchases.map(purchaseYear))].sort().reverse()

// What each store cost each year, after refunds, with the costliest store first.
export function storeYearTotals(purchases) {
  const rows=new Map(); const byYear={}; let total=0
  for (const p of purchases) {
    const key=storeKey(p.store); const year=purchaseYear(p); const net=purchaseNet(p)
    const row=rows.get(key)??rows.set(key,{key,store:p.store.trim(),years:{},total:0,count:0}).get(key)
    row.years[year]=(row.years[year]??0)+net; row.total+=net; row.count++
    byYear[year]=(byYear[year]??0)+net; total+=net
  }
  return { years:purchaseYears(purchases), stores:[...rows.values()].sort((a,b)=>b.total-a.total||a.store.localeCompare(b.store)), byYear, total }
}

const dayNumber = day => Date.parse(`${day}T12:00:00Z`)/86400000

// Expenses that could have paid for a purchase: ones with money left to link, the same amount first, then ones from an
// account the order's card spends from, then the closest day.
export function chargeCandidates(expenses, purchase, cardAccountIds=[]) {
  const needs=unpaidCents(purchase); const linked=new Set((purchase.payments??[]).map(pay=>Number(pay.transaction_id))); const fromCard=new Set(cardAccountIds.map(Number))
  return expenses
    .map(t=>({...t,left:Number(t.amount_cents)-Number(t.purchase_linked_cents||0),days:Math.round(Math.abs(dayNumber(t.occurred_on)-dayNumber(purchase.ordered_on)))}))
    .filter(t=>t.type!=='income'&&t.type!=='transfer'&&t.left>0&&!linked.has(Number(t.id)))
    .map(t=>({...t,exact:t.left===needs,card:t.from_account_id!=null&&fromCard.has(Number(t.from_account_id))}))
    .sort((a,b)=>Number(b.exact)-Number(a.exact)||Number(b.card)-Number(a.card)||a.days-b.days||Math.abs(a.left-needs)-Math.abs(b.left-needs)||Number(a.id)-Number(b.id))
}

// The accounts a card ending spent from on a day, by the cards noted on each account and when each was in use.
export function cardAccounts(accounts, last4, day) {
  if (!last4) return []
  return accounts.filter(a=>(a.cards??[]).some(c=>c.last4===String(last4)&&(!c.active_from||c.active_from<=day)&&(!c.active_until||day<=c.active_until))).map(a=>Number(a.id))
}

// A quantity comes back as "2.000"; whole numbers lose their decimals.
export const quantityText = q => { const n=Number(q); return Number.isInteger(n)?String(n):String(Number(n.toFixed(3))) }
