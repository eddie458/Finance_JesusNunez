import { test } from 'node:test'
import assert from 'node:assert/strict'
import { readPurchaseFile } from './purchaseFile.js'
import { readTransactionFile } from './transactionFile.js'

const order = { store:'Amazon', date:'2024-03-02', total:399, items:[{ name:'Mouse', total:399 }] }
const file = more => JSON.stringify({ format:'fluent-purchases', version:1, currency:'MXN', purchases:[order], ...more })

test('reads the purchases from a purchases file or a bare list', () => {
  assert.deepEqual(readPurchaseFile(file(),{currency:'MXN'}),[order])
  assert.deepEqual(readPurchaseFile('﻿'+JSON.stringify([order])),[order])
})

test('says what is wrong with a file it cannot import', () => {
  assert.throws(()=>readPurchaseFile('{"purchases":'),/isn’t valid JSON/)
  assert.throws(()=>readPurchaseFile(file({format:'fluent-transactions'})),/transactions file. Import it on the Transactions page/)
  assert.throws(()=>readPurchaseFile(file({format:'other'})),/isn’t a Fluent purchases file/)
  assert.throws(()=>readPurchaseFile(file({version:2})),/newer version/)
  assert.throws(()=>readPurchaseFile(file({currency:'USD'}),{currency:'MXN'}),/in USD, but your ledger is in MXN/)
  assert.throws(()=>readPurchaseFile(file({purchases:[]})),/no purchases/)
  assert.throws(()=>readPurchaseFile(JSON.stringify({format:'fluent-purchases'})),/doesn’t have a list of purchases/)
  assert.throws(()=>readPurchaseFile(JSON.stringify(Array(5001).fill(order))),/5,001 purchases. Import at most 5,000/)
})

test('the transactions import points a purchases file to the Purchases page', () => {
  assert.throws(()=>readTransactionFile(file()),/purchases file. Import it on the Purchases page/)
})
