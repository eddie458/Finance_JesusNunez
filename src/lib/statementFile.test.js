import { test } from 'node:test'
import assert from 'node:assert/strict'
import { combineStatements, readRulesFile, readStatementFile } from './statementFile.js'
import { addCount, additionText, adjustmentChanges, balanceAfter, closingCheck, effectOn, matchText, problemLabel, stillNew, uncategorized } from './statementCheck.js'
import { readTransactionFile } from './transactionFile.js'
import { readPurchaseFile } from './purchaseFile.js'

const statement = { account:'Santander Debit', period_end:'2026-10-31', closing:1080, lines:[{ date:'2026-10-02', description:'OXXO', amount:-45 }] }
const file = more => JSON.stringify({ format:'fluent-statement', version:1, currency:'MXN', source_file:'Santander 2026-10.pdf', statements:[statement], ...more })

test('reads a statement file’s statements, each naming the file it came from', () => {
  assert.deepEqual(readStatementFile(file(),{name:'s.json',currency:'MXN'}),[{...statement,file:'Santander 2026-10.pdf'}])
  assert.deepEqual(readStatementFile('﻿'+file({source_file:undefined,format:undefined}),{name:'s.json'}),[{...statement,file:'s.json'}])
  assert.deepEqual(readStatementFile(file({statements:[{...statement,file:'kept.pdf'},'odd']})),[{...statement,file:'kept.pdf'},'odd'],'the server says what is wrong with an odd statement')
})

test('says what is wrong with a file it cannot check', () => {
  assert.throws(()=>readStatementFile('{"statements":',{name:'s.json'}),/^Error: s.json isn’t valid JSON/)
  assert.throws(()=>readStatementFile(file({format:'fluent-transactions'}),{name:'t.json'}),/t.json is a transactions file. Import it on the Transactions page/)
  assert.throws(()=>readStatementFile(file({format:'fluent-rules'})),/a rules file. Import it under Rules on the Accounts page/)
  assert.throws(()=>readStatementFile(file({format:'other'})),/isn’t a Fluent statement file/)
  assert.throws(()=>readStatementFile('[]'),/isn’t a Fluent statement file/)
  assert.throws(()=>readStatementFile(file({version:2})),/newer version/)
  assert.throws(()=>readStatementFile(file({currency:'USD'}),{name:'s.json',currency:'MXN'}),/s.json has amounts in USD, but your ledger is in MXN/)
  assert.throws(()=>readStatementFile(file({statements:[]})),/has no statements/)
  assert.throws(()=>readStatementFile(file({statements:undefined})),/doesn’t have a list of statements/)
})

test('checks several files together, within what one check takes', () => {
  assert.equal(combineStatements([[statement],[statement,statement]]).length,3)
  assert.throws(()=>combineStatements([Array(201).fill(statement)]),/201 statements. Check at most 200/)
  assert.throws(()=>combineStatements([[{...statement,lines:Array(20001).fill(statement.lines[0])}]]),/20,001 lines. Check at most 20,000/)
})

test('reads a rules file and turns away the others', () => {
  const rules={ format:'fluent-rules', version:1, rules:[{ contains:'OXXO', merchant:'Oxxo' }] }
  assert.deepEqual(readRulesFile(JSON.stringify(rules)),rules)
  assert.throws(()=>readRulesFile(file(),'s.json'),/s.json is a statement file. Check it with Check statements/)
  assert.throws(()=>readRulesFile(JSON.stringify({format:'fluent-purchases'})),/a purchases file. Import it on the Purchases page/)
  assert.throws(()=>readRulesFile(JSON.stringify({...rules,version:2})),/newer version/)
  assert.throws(()=>readRulesFile('[]'),/isn’t a Fluent rules file/)
})

test('the other imports point a statement file to the Accounts page', () => {
  assert.throws(()=>readTransactionFile(file()),/statement file. Check it with Check statements on the Accounts page/)
  assert.throws(()=>readPurchaseFile(file()),/statement file. Check it with Check statements on the Accounts page/)
})

// A check's answer, cut down to what these read.
const addition = (from, to, cents, posted='2026-10-10', more={}) => ({ type:from&&to?'transfer':from?'expense':'income', from_account_id:from, to_account_id:to, amount_cents:cents, posted_on:posted, from_account:from&&`Account ${from}`, to_account:to&&`Account ${to}`, category:null, ...more })
const line = (ref, a, status='new') => ({ ref, status, addition:a })
const santander = { entry:1, account_id:1, period_end:'2026-10-31', closing_cents:500000, before_tracking:false, balance:{ fluent_after_cents:480000 }, lines:[line('a',addition(1,null,5000)),line('b',addition(1,4,20000)),line('c',addition(1,null,700,'2026-11-01')),line('d',null,'matched')] }
const nu = { entry:2, account_id:2, period_end:'2026-10-31', closing_cents:9000, before_tracking:false, balance:{ fluent_after_cents:9000 }, lines:[line('e',addition(2,1,30000))] }

test('the balance after importing follows the lines left out, on either side of a transfer', () => {
  assert.equal(effectOn(addition(1,4,20000),1),-20000); assert.equal(effectOn(addition(1,4,20000),4),20000); assert.equal(effectOn(addition(1,4,20000),2),0)
  assert.equal(balanceAfter(santander,[santander,nu],new Set()),480000)
  assert.equal(balanceAfter(santander,[santander,nu],new Set(['a','b'])),505000)
  assert.equal(balanceAfter(santander,[santander,nu],new Set(['c'])),480000,'a line posted after the statement closed doesn’t count in it')
  assert.equal(balanceAfter(santander,[santander,nu],new Set(['e'])),450000,'leaving out a transfer from another account takes away what it brought')
  assert.equal(balanceAfter(nu,[santander,nu],new Set(['e'])),39000)
})

test('a line a balance adjustment takes in changes the adjustment, not the balance, when left out', () => {
  // Line f is taken in by an adjustment on 5 Oct, line g by one on 3 Nov, after this statement closed.
  const f={...line('f',addition(3,null,1000,'2026-10-02')),absorbed:[{ account_id:3, adjustment_id:90, day:'2026-10-05', cents:-1000 }]}
  const g={...line('g',addition(null,3,2500,'2026-10-20')),absorbed:[{ account_id:3, adjustment_id:91, day:'2026-11-03', cents:2500 }]}
  const banregio={ entry:3, account_id:3, period_end:'2026-10-31', closing_cents:0, before_tracking:false, balance:{ fluent_after_cents:7000 }, lines:[f,g,line('h',addition(3,null,300,'2026-10-21'))] }
  assert.equal(balanceAfter(banregio,[banregio],new Set(['f'])),7000)
  assert.equal(balanceAfter(banregio,[banregio],new Set(['g'])),4500)
  assert.equal(balanceAfter(banregio,[banregio],new Set(['h'])),7300)
  const plan={ statements:[banregio], adjustments:[{ id:90, account:'Banregio', day:'2026-10-05', cents:20000, change_cents:1000, cents_after:21000 },{ id:91, account:'Banregio', day:'2026-11-03', cents:2500, change_cents:-2500, cents_after:0 }] }
  assert.deepEqual(adjustmentChanges(plan,new Set()).map(a=>[a.id,a.change_cents,a.cents_after]),[[90,1000,21000],[91,-2500,0]])
  assert.deepEqual(adjustmentChanges(plan,new Set(['g','h'])).map(a=>[a.id,a.change_cents,a.cents_after]),[[90,1000,21000]],'an adjustment no imported line changes isn’t listed')
  assert.deepEqual(adjustmentChanges({statements:[]},new Set()),[])
})

test('says whether a statement will match Fluent', () => {
  assert.deepEqual(closingCheck(santander,500000),{ tone:'ok', label:'Matches Fluent' })
  assert.deepEqual(closingCheck(santander,480000),{ tone:'off', label:'Off by', cents:20000 })
  assert.deepEqual(closingCheck({...santander,before_tracking:true},1),{ tone:'before', label:'Before Fluent tracked this account' })
})

test('says what each line becomes or matched', () => {
  assert.equal(additionText(addition(1,4,1),1),'Transfer to Account 4')
  assert.equal(additionText(addition(2,1,1),1),'Transfer from Account 2')
  assert.equal(additionText({...addition(1,null,1),type:'transfer',to_account:'NU Cajitas',outside:true},1),'Transfer to NU Cajitas, in this account only')
  assert.equal(additionText(addition(1,null,1,'2026-10-10',{category:'Food & Groceries'}),1),'Expense · Food & Groceries')
  assert.equal(additionText(addition(null,1,1),1),'Income · no category')
  const money = cents => `$${(cents/100).toFixed(2)}`
  const match = (more={}) => ({ id:1, merchant:'Oxxo', amount_cents:4500, occurred_on:'2026-10-05', posted_on:null, history:false, ...more })
  assert.equal(matchText({matches:[match()],part_of:[]},'Santander Debit',money),'Oxxo · Oct 5, 2026')
  assert.equal(matchText({matches:[match({posted_on:'2026-10-06'})],part_of:[]},'Santander Debit',money),'Oxxo · Oct 5, 2026, posted Oct 6, 2026')
  assert.equal(matchText({matches:[match({history:true,merchant:'Amazon: Headphones'})],part_of:[]},'Santander Debit',money),'Amazon: Headphones, kept as history only until now. It joins Santander Debit')
  assert.equal(matchText({matches:[match({merchant:'Tacos',amount_cents:3000}),match({merchant:null,amount_cents:2000})],part_of:[]},'Santander Debit',money),'2 transactions add up to it: Tacos $30.00, a transaction $20.00')
  assert.equal(matchText({matches:[match({merchant:'Comisión',amount_cents:11600})],part_of:[14]},'Santander Debit',money),'Part of Comisión ($116.00), with line 14')
})

test('follows the lines left out from one check to the next', () => {
  const plan = { statements:[santander,nu] }
  assert.deepEqual([...stillNew(plan,new Set(['a','e','gone']))],['a','e'],'a line that matched something on the second check is no longer left out')
  assert.equal(addCount(plan,new Set()),4); assert.equal(addCount(plan,new Set(['a','e'])),2)
  const named = line('x',addition(1,null,100,'2026-10-10',{category_id:3,category:'Food & Groceries'}))
  assert.equal(uncategorized({ statements:[{...santander,lines:[named,...santander.lines]},nu] }),2,'transfers need no category, and a line a rule named has one')
})

test('names the statement and line a problem is in, the way the file shows them', () => {
  const sent = [{ account:'Santander Debit', period_end:'2026-10-31', lines:[{ date:'2026-10-02', description:'OXXO CENTRO' }] }]
  assert.equal(problemLabel(sent,{ entry:1, line:1 }),'Statement 1 · Santander Debit · closing 2026-10-31 · line 1 · 2026-10-02 · OXXO CENTRO')
  assert.equal(problemLabel(sent,{ entry:1, line:null }),'Statement 1 · Santander Debit · closing 2026-10-31')
  assert.equal(problemLabel([null],{ entry:1, line:4 }),'Statement 1 · line 4')
  assert.equal(problemLabel(sent,{ entry:null, line:null }),'')
})
