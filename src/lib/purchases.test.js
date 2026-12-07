import { test } from 'node:test'
import assert from 'node:assert/strict'
import { cardAccounts, chargeCandidates, filterPurchases, fold, linkState, mainItem, owedCents, owedOnPurchase, ownCents, paidBackCents, paybackCandidates, peopleFor, peopleTotals, purchaseNet, purchaseStores, purchaseYears, quantityText, sharesOf, storeYearTotals, unpaidCents } from './purchases.js'

const purchase = (id, store, day, total, more={}) => ({ id:String(id), store, ordered_on:day, status:'completed', total_cents:String(total), refunded_cents:null, items:[{name:'Item'}], payments:[], ...more })
const paid = (cents, id=900) => [{ transaction_id:String(id), amount_cents:String(cents) }]
const list = [
  purchase(1,'Amazon','2024-03-02',39900,{order_ref:'702-1',items:[{name:'Logitech ERGO M575'},{name:'Funda'}],payments:paid(39900)}),
  purchase(2,'Mercado Libre','2024-08-12',150000,{refunded_cents:'50000',items:[{name:'Osciloscopio Fnirsi',variant:'Negro'}]}),
  purchase(3,'mercado libre ','2023-01-05',20000,{status:'cancelled',items:[{name:'Cautín'}]}),
  purchase(4,'Amazon','2023-11-20',80000,{payments:paid(30000,901),seller:'Electrónica Sánchez'}),
]

test('a purchase costs its total less refunds, and nothing when cancelled', () => {
  assert.equal(purchaseNet(list[0]),39900)
  assert.equal(purchaseNet(list[1]),100000)
  assert.equal(purchaseNet(list[2]),0)
  assert.equal(purchaseNet(purchase(5,'X','2024-01-01',1000,{refunded_cents:'2000'})),0)
})

test('says whether the charges that paid for a purchase are linked', () => {
  assert.deepEqual(list.map(linkState),['linked','unlinked','none','partial'])
  assert.equal(linkState(purchase(5,'X','2024-01-01',1000,{status:'refunded',refunded_cents:'1000',payments:paid(1000)})),'linked','a refunded order keeps the charge that paid for it')
  assert.equal(unpaidCents(list[3]),50000)
})

test('search ignores accents and capitals and needs every word', () => {
  assert.equal(fold('  Cautín ÉLECTRICO'),'cautin electrico')
  assert.deepEqual(filterPurchases(list,{query:'cautin'}).map(p=>p.id),['3'])
  assert.deepEqual(filterPurchases(list,{query:'ergo logitech'}).map(p=>p.id),['1'])
  assert.deepEqual(filterPurchases(list,{query:'ergo fnirsi'}),[])
  assert.deepEqual(filterPurchases(list,{query:'SANCHEZ'}).map(p=>p.id),['4'],'finds the seller')
  assert.deepEqual(filterPurchases(list,{query:'702-1'}).map(p=>p.id),['1'],'finds the order number')
  assert.deepEqual(filterPurchases(list,{query:'negro'}).map(p=>p.id),['2'],'finds the variant')
})

test('filters by store, year, status and charge', () => {
  assert.deepEqual(filterPurchases(list,{store:'mercado libre'}).map(p=>p.id),['2','3'],'one store whatever its spelling')
  assert.deepEqual(filterPurchases(list,{year:'2023'}).map(p=>p.id),['3','4'])
  assert.deepEqual(filterPurchases(list,{status:'cancelled'}).map(p=>p.id),['3'])
  assert.deepEqual(filterPurchases(list,{link:'unlinked'}).map(p=>p.id),['2'])
  assert.deepEqual(filterPurchases(list,{store:'amazon',year:'2024',link:'linked'}).map(p=>p.id),['1'])
})

test('lists stores once, busiest first, and years newest first', () => {
  assert.deepEqual(purchaseStores(list).map(s=>[s.key,s.name,s.count]),[['amazon','Amazon',2],['mercado libre','Mercado Libre',2]])
  assert.deepEqual(purchaseYears(list),['2024','2023'])
})

test('totals each store by year after refunds', () => {
  const t=storeYearTotals(list)
  assert.deepEqual(t.years,['2024','2023'])
  assert.deepEqual(t.stores.map(s=>[s.store,s.years,s.total,s.count]),[['Amazon',{2024:39900,2023:80000},119900,2],['Mercado Libre',{2024:100000,2023:0},100000,2]])
  assert.deepEqual(t.byYear,{2024:139900,2023:80000})
  assert.equal(t.total,219900)
})

test('suggests charges with money left, the same amount first, then the closest day', () => {
  const expense = (id, day, cents, linked=0, type='expense') => ({ id:String(id), type, occurred_on:day, amount_cents:String(cents), purchase_linked_cents:String(linked) })
  const target=list[3] // 2023-11-20, still needs 50,000 after charge 901
  const options=chargeCandidates([expense(1,'2023-11-21',90000),expense(2,'2023-11-28',50000),expense(3,'2023-11-20',60000,60000),expense(901,'2023-11-20',30000),expense(4,'2023-11-19',70000),expense(5,'2023-11-20',50000,0,'income')],target)
  assert.deepEqual(options.map(t=>[t.id,t.exact,t.days,t.left]),[['2',true,8,50000],['4',false,1,70000],['1',false,1,90000]])
})

test('goes by its priciest item that was not cancelled, the first one on a tie', () => {
  const item = (name, cents, status='delivered') => ({ name, total_cents:String(cents), status })
  assert.equal(mainItem({items:[item('Cable',9900),item('Monitor',299900),item('Mouse',299900)]}).name,'Monitor')
  assert.equal(mainItem({items:[item('Camera',1263400,'cancelled'),item('Strap',35000)]}).name,'Strap')
  assert.equal(mainItem({items:[item('Camera',1263400,'cancelled'),item('Lens',237400,'cancelled')]}).name,'Camera','an order cancelled in full still has a name')
  assert.equal(mainItem({items:[]}),null)
})

test('shows quantities without needless decimals', () => {
  assert.deepEqual(['1.000','2.500','0.125','3'].map(quantityText),['1','2.5','0.125','3'])
})

// The API sends ids and amounts as strings.
const share = (id, person, name, cents, paid=0, more={}) => ({ id:String(id), person_id:String(person), person_name:name, share_cents:String(cents), paid_cents:String(paid), paid_by_id:paid?String(person):null, paid_by_name:paid?name:null, payback_transaction_id:null, ...more })
const shared = [
  purchase(10,'Amazon','2025-05-18',118680,{items:[{id:'1',name:'Tote bag',total_cents:'118680',shares:[share(1,30,'Mom',59340,59340,{paid_by_id:'31',paid_by_name:'Brother'})]}]}),
  purchase(11,'Mercado Libre','2025-06-02',250000,{items:[{id:'2',name:'Car part',total_cents:'150000',shares:[share(2,30,'Mom',150000,100000)]},{id:'3',name:'Band',total_cents:'100000',shares:[share(3,32,'Dad',50000,50000,{paid_by_id:'30',paid_by_name:'Mom'}),share(4,31,'Brother',50000)]}]}),
  purchase(12,'Amazon','2025-07-01',30000,{items:[{id:'4',name:'Toner',total_cents:'30000',shares:[share(5,33,'Others',20000,20000,{paid_by_id:null,paid_by_name:null}),share(6,31,'Brother',0)]}]}),
  purchase(13,'Amazon','2025-07-04',9900,{items:[{id:'5',name:'Cable',total_cents:'9900',shares:[]}]}),
]

test('a share is what someone owes for an item, less what they paid back', () => {
  assert.equal(sharesOf(shared[1]).length,3)
  assert.equal(sharesOf(shared[1])[1].item.name,'Band','each share knows its item')
  assert.deepEqual(sharesOf(shared[1]).map(owedCents),[50000,0,50000])
  assert.equal(paidBackCents(shared[1]),150000)
  assert.equal(owedOnPurchase(shared[1]),100000)
  assert.equal(ownCents(shared[0]),59340,'your part is what wasn’t bought for anyone else')
  assert.equal(ownCents(shared[3]),9900)
  assert.equal(ownCents({...shared[1],status:'cancelled'}),0)
  assert.deepEqual(peopleFor(shared[1]),['Mom','Dad','Brother'])
  assert.deepEqual(peopleFor(shared[0]),['Mom'],'the one who paid back isn’t who it was for')
})

test('filters purchases by who they were bought for, and searches their names', () => {
  assert.deepEqual(filterPurchases(shared,{person:'30'}).map(p=>p.id),['10','11'])
  assert.deepEqual(filterPurchases(shared,{person:'31'}).map(p=>p.id),['11','12'],'paying someone else back doesn’t make it theirs')
  assert.deepEqual(filterPurchases(shared,{person:'self'}).map(p=>p.id),['13'])
  assert.deepEqual(filterPurchases(shared,{query:'dad band'}).map(p=>p.id),['11'])
})

test('totals what each person owes and what each one paid you back', () => {
  const totals=peopleTotals(shared,[{id:30,name:'Mom'},{id:31,name:'Brother'},{id:32,name:'Dad'},{id:33,name:'Others'},{id:34,name:'Neighbor'}])
  const byName=Object.fromEntries(totals.people.map(r=>[r.name,r]))
  assert.deepEqual(byName.Mom,{id:'30',name:'Mom',items:2,share:209340,owed:50000,paid:150000})
  assert.deepEqual(byName.Brother,{id:'31',name:'Brother',items:2,share:50000,owed:50000,paid:59340},'a gift is an item with nothing to pay back')
  assert.deepEqual(byName.Dad,{id:'32',name:'Dad',items:1,share:50000,owed:0,paid:0},'what someone else paid for them counts for the one who paid')
  assert.deepEqual(byName.Neighbor,{id:'34',name:'Neighbor',items:0,share:0,owed:0,paid:0},'someone with nothing yet is still listed')
  assert.deepEqual(totals.people.map(r=>r.name).slice(0,3),['Mom','Brother','Dad'],'whoever owes the most comes first, then whoever has the most bought or paid back')
  assert.deepEqual([totals.share,totals.owed,totals.paid,totals.unnamed],[329340,100000,229340,20000])
  assert.equal(peopleTotals(shared).people.length,4,'people are listed from the shares while the list loads')
})

test('suggests the income a payback came in, the same amount first, then the closest day', () => {
  const income = (id, day, cents, more={}) => ({ id:String(id), type:'income', occurred_on:day, amount_cents:String(cents), payback_cents:'0', refund_of_id:null, ...more })
  const rows=[income(1,'2025-06-03',100000,{payback_cents:'100000'}),income(2,'2025-06-20',50000),income(3,'2025-06-04',80000),income(4,'2025-06-05',50000,{refund_of_id:'9'}),income(5,'2025-06-01',90000,{payback_cents:'40000'})]
  assert.deepEqual(paybackCandidates(rows,null,50000,'2025-06-02').map(t=>[t.id,t.left]),[['5',50000],['2',50000],['3',80000]])
  const linked=share(2,30,'Mom',150000,100000,{payback_transaction_id:'1'})
  assert.deepEqual(paybackCandidates(rows,linked,100000,'2025-06-02').map(t=>t.id),['1','5','3','2'],'the income a share already came in stays a choice')
})

test('puts the charges of the account a purchase’s card spends from first, after the same amount', () => {
  const target=purchase(9,'Amazon','2026-10-10',50000,{card_last4:'1234'})
  const expense = (id, day, cents, from) => ({ id:String(id), type:'expense', occurred_on:day, amount_cents:String(cents), purchase_linked_cents:'0', from_account_id:from==null?null:String(from) })
  const accounts=[{id:'1',cards:[{last4:'1234',active_from:'2025-01-01',active_until:null}]},{id:'2',cards:[{last4:'1234',active_from:null,active_until:'2025-12-31'}]},{id:'3',cards:[]}]
  assert.deepEqual(cardAccounts(accounts,'1234','2026-10-10'),[1],'a card no longer in use on that day doesn’t count')
  assert.deepEqual(cardAccounts(accounts,'1234','2025-06-01'),[1,2])
  assert.deepEqual(cardAccounts(accounts,null,'2026-10-10'),[])
  const options=chargeCandidates([expense(1,'2026-10-10',60000,3),expense(2,'2026-10-14',70000,1),expense(3,'2026-10-12',50000,3),expense(4,'2026-10-11',50000,1),expense(5,'2026-10-10',80000,null)],target,cardAccounts(accounts,'1234','2026-10-10'))
  assert.deepEqual(options.map(t=>[t.id,t.exact,t.card]),[['4',true,true],['3',true,false],['2',false,true],['1',false,false],['5',false,false]])
})
