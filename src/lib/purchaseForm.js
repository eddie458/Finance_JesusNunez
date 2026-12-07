import { parseToCents } from './money.js'
import { today } from './dates.js'
import { fold, quantityText, storeKey } from './purchases.js'

// The purchase form holds text, the way its fields do, and turns it into whole cents only when it's saved.

const QUANTITY = /^\d{1,7}(\.\d{1,3})?$/
export const amountText = cents => cents==null||cents===''?'':(Number(cents)/100).toFixed(2)
// An amount field: null when it's empty, undefined when it can't be read, or whole cents of zero or more.
const optionalCents = text => { const t=String(text??'').trim(); if (!t) return null; const c=parseToCents(t); return c===null||c<0?undefined:c }

let made = 0
// A new item row. key tells the rows apart on screen; id is the item's id once it's saved.
export const blankItem = (amount='') => ({ key:`new-${++made}`, id:null, name:'', quantity:'1', amount, status:'delivered', shares:0, photos:0, original:null })

// How you usually buy at a store, by your purchases there: Amazon online, a supermarket in a store. Null for a new store.
export function usualChannel(purchases, store) {
  const key=storeKey(store); if (!key) return null
  let online=0, inStore=0
  for (const p of purchases) if (storeKey(p.store)===key) { if (p.channel==='online') online++; else inStore++ }
  return online+inStore===0?null:online>=inStore?'online':'in_store'
}

// What the items come to: each one that wasn't cancelled, plus shipping, less the discount. Null while an amount can't be read.
export function itemsTotal(form) {
  let cents=0
  for (const i of form.items) {
    if (i.status==='cancelled') continue
    const c=optionalCents(i.amount); if (c===undefined) return null; cents+=c??0
  }
  const shipping=optionalCents(form.shipping), discount=optionalCents(form.discount)
  if (shipping===undefined||discount===undefined) return null
  return cents+(shipping??0)-(discount??0)
}

// The total the form shows: the one typed in, or what the items come to.
export function totalText(form) {
  if (form.totalTyped) return form.total
  const cents=itemsTotal(form)
  return cents===null||cents<0?'':amountText(cents)
}

// What the form starts with: a purchase as it is, or a new one. A new one from a charge takes the charge's day, its
// description as the store, and what's left of its amount as the first item's.
export function startForm(purchase, charge) {
  if (purchase) {
    const items=(purchase.items??[]).map(i=>({ key:`item-${i.id}`, id:i.id, name:i.name, quantity:quantityText(i.quantity), amount:amountText(i.total_cents), status:i.status, shares:(i.shares??[]).length, photos:(i.files??[]).length, original:i }))
    const form={ store:purchase.store, channel:purchase.channel, ordered_on:purchase.ordered_on, order_ref:purchase.order_ref??'', status:purchase.status,
      total:amountText(purchase.total_cents), shipping:amountText(purchase.shipping_cents), discount:amountText(purchase.discount_cents), tax:amountText(purchase.tax_cents), refunded:amountText(purchase.refunded_cents),
      card_last4:purchase.card_last4??'', seller:purchase.seller??'', note:purchase.note??'',
      original_currency:purchase.original_currency??null, original_total_cents:purchase.original_total_cents==null?null:Number(purchase.original_total_cents),
      items:items.length?items:[blankItem()] }
    // A total that its items, shipping and discount explain follows them as they change. One they don't stays as it is.
    return { ...form, totalTyped:itemsTotal(form)!==Number(purchase.total_cents) }
  }
  const left=charge?Math.max(0,Number(charge.amount_cents)-Number(charge.purchase_linked_cents||0)):0
  return { store:String(charge?.merchant??'').trim().slice(0,80), channel:'in_store', ordered_on:charge?.occurred_on??today(), order_ref:'', status:'completed',
    total:'', totalTyped:false, shipping:'', discount:'', tax:'', refunded:'', card_last4:'', seller:'', note:'', original_currency:null, original_total_cents:null,
    items:[blankItem(left?amountText(left):'')] }
}

// The rows the form saves: every item the purchase had, and every new row with anything typed in it.
const keptRows = form => form.items.filter(i=>i.id!=null||i.name.trim()||i.amount.trim())

// The form, checked and turned into what the API takes ({ body }), or its first problem ({ error }).
export function purchaseBody(form) {
  const store=form.store.trim(); if (!store) return { error:'Enter the store’s name.' }
  if (!/^\d{4}-\d{2}-\d{2}$/.test(form.ordered_on??'')) return { error:'Enter the day of the purchase.' }
  const rows=keptRows(form); if (!rows.length) return { error:'Add at least one item: what it was and what it cost.' }
  const items=[]
  for (const [n,i] of rows.entries()) {
    const name=i.name.trim(), quantity=i.quantity.trim(), cents=optionalCents(i.amount), o=i.original
    if (!name) return { error:`Item ${n+1} needs a name.` }
    if (!QUANTITY.test(quantity)||Number(quantity)<=0) return { error:`Item ${n+1}’s quantity is a number more than zero, like 1 or 0.5.` }
    if (cents==null) return { error:`Enter item ${n+1}’s amount, like 129.00.` }
    // An item whose quantity and amount stay as they were keeps its price each. Otherwise the price each is worked out again.
    const same=o&&Number(o.quantity)===Number(quantity)&&Number(o.total_cents)===cents
    items.push({ id:i.id??null, name, variant:o?.variant??null, quantity, unit_price_cents:same?(o.unit_price_cents==null?null:Number(o.unit_price_cents)):Math.round(cents/Number(quantity)),
      total_cents:cents, list_price_cents:o?.list_price_cents==null?null:Number(o.list_price_cents), status:i.status, product_ref:o?.product_ref??null, url:o?.url??null })
  }
  const amounts={}
  for (const [field,label] of [['shipping','shipping'],['discount','discount'],['tax','tax'],['refunded','amount refunded']]) {
    const cents=optionalCents(form[field]); if (cents===undefined) return { error:`Enter the ${label} as an amount, like 99.00, or leave it empty.` }
    amounts[field]=cents
  }
  let total
  if (form.totalTyped) { total=optionalCents(form.total); if (total==null) return { error:'Enter the total, like 512.30.' } }
  else { total=itemsTotal({ ...form, items:rows }); if (total<0) return { error:'The discount is more than the items and shipping. Enter the total yourself.' } }
  if (amounts.refunded!=null&&amounts.refunded>total) return { error:'What was refunded can’t be more than the total.' }
  const card=form.card_last4.trim(); if (card&&!/^\d{4}$/.test(card)) return { error:'A card ending is its last four digits, like 1234.' }
  return { body:{ store, channel:form.channel, ordered_on:form.ordered_on, order_ref:form.order_ref.trim()||null, seller:form.seller.trim()||null, status:form.status,
    total_cents:total, shipping_cents:amounts.shipping, tax_cents:amounts.tax, discount_cents:amounts.discount, refunded_cents:amounts.refunded,
    card_last4:card||null, note:form.note.trim()||null, original_currency:form.original_currency, original_total_cents:form.original_total_cents, items } }
}

// The purchase's items the form takes out, with how many people they were bought for and how many photos they have.
export function removedItems(form, purchase) {
  const kept=new Set(keptRows(form).map(i=>String(i.id)))
  return (purchase?.items??[]).filter(i=>!kept.has(String(i.id))).map(i=>({ id:i.id, name:i.name, shares:(i.shares??[]).length, photos:(i.files??[]).length }))
}

// A purchase you already have that looks like this one: the same order number at that store or, without a number, the
// same store, day and total. The purchase being changed doesn't count.
export function lookalike(purchases, body, editingId=null) {
  if (!body) return null
  const key=storeKey(body.store), ref=fold(body.order_ref??'')
  return purchases.find(p=>String(p.id)!==String(editingId)&&storeKey(p.store)===key&&(ref?fold(p.order_ref??'')===ref:p.ordered_on===body.ordered_on&&Number(p.total_cents)===body.total_cents))??null
}
