import { test } from 'node:test'
import assert from 'node:assert/strict'
import { blankItem, itemsTotal, lookalike, purchaseBody, removedItems, startForm, totalText, usualChannel } from './purchaseForm.js'

// A purchase as the API sends it: numbers as strings.
const saved = { id:'7', store:'Walmart', channel:'in_store', ordered_on:'2026-11-28', order_ref:null, status:'completed', total_cents:'51230', shipping_cents:null, discount_cents:null, tax_cents:'7066', refunded_cents:null, card_last4:'1234', seller:null, note:'Para la casa', original_currency:null, original_total_cents:null,
  items:[
    { id:'70', name:'Leche', variant:'Deslactosada', quantity:'2.000', unit_price_cents:'3150', total_cents:'6300', list_price_cents:'3500', status:'delivered', product_ref:'A1', url:'https://example.com/leche', shares:[], files:[] },
    { id:'71', name:'Detergente', variant:null, quantity:'1.000', unit_price_cents:'44930', total_cents:'44930', list_price_cents:null, status:'delivered', product_ref:null, url:null, shares:[{ id:'5' }], files:[{ id:'9' }, { id:'10' }] },
  ] }
const typed = (form, changes) => ({ ...form, ...changes })
const item = (form, n, changes) => ({ ...form, items:form.items.map((i,k)=>k===n?{ ...i, ...changes }:i) })

test('a purchase opens in the form as it is, its total following the items when they explain it', () => {
  const form=startForm(saved)
  assert.equal(form.store,'Walmart'); assert.equal(form.order_ref,''); assert.equal(form.tax,'70.66'); assert.equal(form.card_last4,'1234')
  assert.deepEqual(form.items.map(i=>[i.name,i.quantity,i.amount,i.shares,i.photos]),[['Leche','2','63.00',0,0],['Detergente','1','449.30',1,2]])
  assert.equal(form.totalTyped,false); assert.equal(totalText(form),'512.30')
  const imported=startForm({ ...saved, total_cents:'52000' })
  assert.equal(imported.totalTyped,true,'a total the items don’t explain is kept as it is'); assert.equal(totalText(imported),'520.00')
})

test('a new purchase from a charge takes its day, its description and what it has left', () => {
  const form=startForm(null,{ id:'40', merchant:'  WALMART EXPRESS  ', occurred_on:'2026-12-01', amount_cents:'80000', purchase_linked_cents:'30000' })
  assert.equal(form.store,'WALMART EXPRESS'); assert.equal(form.ordered_on,'2026-12-01'); assert.equal(form.items.length,1); assert.equal(form.items[0].amount,'500.00')
  assert.equal(totalText(form),'500.00')
  assert.match(startForm().ordered_on,/^\d{4}-\d{2}-\d{2}$/,'a new one starts today')
})

test('the total is the items that weren’t cancelled, plus shipping, less the discount', () => {
  let form=startForm(saved)
  form=item(form,0,{ status:'cancelled' }); assert.equal(itemsTotal(form),44930)
  form=typed(form,{ shipping:'99', discount:'50.00' }); assert.equal(itemsTotal(form),49830)
  assert.equal(itemsTotal(typed(form,{ shipping:'abc' })),null,'until an amount can be read')
  assert.equal(totalText(typed(form,{ discount:'999999' })),'','and a discount larger than everything leaves it for you to type')
})

test('the form turns into what the API takes', () => {
  const form=startForm(saved)
  const { body }=purchaseBody(typed(form,{ order_ref:'  T-55 ', note:' ' }))
  assert.equal(body.order_ref,'T-55'); assert.equal(body.note,null); assert.equal(body.total_cents,51230); assert.equal(body.tax_cents,7066); assert.equal(body.card_last4,'1234')
  assert.deepEqual(body.items[0],{ id:'70', name:'Leche', variant:'Deslactosada', quantity:'2', unit_price_cents:3150, total_cents:6300, list_price_cents:3500, status:'delivered', product_ref:'A1', url:'https://example.com/leche' },'an unchanged item keeps everything the form doesn’t show')
  const repriced=purchaseBody(item(form,0,{ quantity:'3', amount:'94.50' })).body.items[0]
  assert.equal(repriced.unit_price_cents,3150); assert.equal(repriced.total_cents,9450); assert.equal(repriced.variant,'Deslactosada')
  const added=purchaseBody({ ...form, items:[...form.items,{ ...blankItem(), name:'Pan dulce', quantity:'0.535', amount:'48.10' },blankItem()] }).body
  assert.equal(added.items.length,3,'an empty new row is left out'); assert.deepEqual(added.items[2],{ id:null, name:'Pan dulce', variant:null, quantity:'0.535', unit_price_cents:8991, total_cents:4810, list_price_cents:null, status:'delivered', product_ref:null, url:null })
  assert.equal(added.total_cents,56040,'and the total follows the items')
  assert.equal(purchaseBody(typed(form,{ total:'600', totalTyped:true })).body.total_cents,60000,'a total typed in is kept')
})

test('the form says what it needs', () => {
  const form=startForm(saved)
  assert.equal(purchaseBody(typed(form,{ store:'  ' })).error,'Enter the store’s name.')
  assert.equal(purchaseBody(typed(form,{ ordered_on:'' })).error,'Enter the day of the purchase.')
  assert.equal(purchaseBody(typed(startForm(),{ store:'Walmart' })).error,'Add at least one item: what it was and what it cost.')
  assert.equal(purchaseBody(item(form,1,{ name:' ' })).error,'Item 2 needs a name.')
  assert.equal(purchaseBody(item(form,1,{ quantity:'0' })).error,'Item 2’s quantity is a number more than zero, like 1 or 0.5.')
  assert.equal(purchaseBody(item(form,0,{ amount:'' })).error,'Enter item 1’s amount, like 129.00.')
  assert.equal(purchaseBody(typed(form,{ shipping:'free' })).error,'Enter the shipping as an amount, like 99.00, or leave it empty.')
  assert.equal(purchaseBody(typed(form,{ discount:'900' })).error,'The discount is more than the items and shipping. Enter the total yourself.')
  assert.equal(purchaseBody(typed(form,{ total:'', totalTyped:true })).error,'Enter the total, like 512.30.')
  assert.equal(purchaseBody(typed(form,{ refunded:'600' })).error,'What was refunded can’t be more than the total.')
  assert.equal(purchaseBody(typed(form,{ card_last4:'12' })).error,'A card ending is its last four digits, like 1234.')
  const fromCharge=startForm(null,{ id:'40', merchant:'Oxxo', occurred_on:'2026-12-01', amount_cents:'4500' })
  assert.equal(purchaseBody(fromCharge).error,'Item 1 needs a name.','a row with an amount needs a name')
})

test('taking out items says which had people or photos', () => {
  const form=startForm(saved)
  assert.deepEqual(removedItems({ ...form, items:[form.items[0]] },saved),[{ id:'71', name:'Detergente', shares:1, photos:2 }])
  assert.deepEqual(removedItems(form,saved),[])
})

test('a purchase that looks like one you have is pointed out', () => {
  const purchases=[{ id:'1', store:'Amazon', order_ref:'702-555', ordered_on:'2026-11-02', total_cents:'39900' },{ id:'2', store:'Walmart', order_ref:null, ordered_on:'2026-11-28', total_cents:'51230' }]
  assert.equal(lookalike(purchases,{ store:'amazon ', order_ref:'702-555', ordered_on:'2026-12-01', total_cents:1 })?.id,'1','the same order number at that store')
  assert.equal(lookalike(purchases,{ store:'Amazon', order_ref:'702-556', ordered_on:'2026-11-02', total_cents:39900 }),null,'another order number is another order')
  assert.equal(lookalike(purchases,{ store:'WALMART', order_ref:null, ordered_on:'2026-11-28', total_cents:51230 })?.id,'2','or the same store, day and total')
  assert.equal(lookalike(purchases,{ store:'Walmart', order_ref:null, ordered_on:'2026-11-28', total_cents:51230 },'2'),null,'but not the purchase being changed')
})

test('a store you’ve bought from brings how you usually buy there', () => {
  const purchases=[{ store:'Amazon', channel:'online' },{ store:'amazon', channel:'online' },{ store:'Walmart', channel:'in_store' },{ store:'Walmart', channel:'online' },{ store:'Walmart', channel:'in_store' }]
  assert.equal(usualChannel(purchases,' AMAZON'),'online'); assert.equal(usualChannel(purchases,'walmart'),'in_store'); assert.equal(usualChannel(purchases,'Costco'),null); assert.equal(usualChannel(purchases,''),null)
})
