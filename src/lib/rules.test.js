import { test } from 'node:test'
import assert from 'node:assert/strict'
import { cardText, ruleMatches, ruleText, rulesProblemLabel } from './rules.js'

const rule = (more={}) => ({ pattern:'OXXO', merchant:null, category:null, account:null, transfer_account:null, ...more })

test('says what a rule makes of a line', () => {
  assert.equal(ruleText(rule({merchant:'Oxxo',category:'Food & Groceries'})),'Oxxo · Food & Groceries')
  assert.equal(ruleText(rule({merchant:'Oxxo'})),'Oxxo · No category')
  assert.equal(ruleText(rule({transfer_account:'NU Cajitas',account:'NU Debit'})),'Transfer with NU Cajitas · Only in NU Debit')
  assert.equal(ruleText(rule({transfer_account:'NU Cajitas',merchant:'Savings'})),'Transfer with NU Cajitas · Savings')
})

test('finds rules by any of their words, ignoring case, accents and spacing', () => {
  const r = rule({pattern:'PAGO  TARJETA',merchant:'Pago de tarjeta',category:'Tarjetas de crédito',account:'Santander Debit'})
  assert.ok(ruleMatches(r,'')); assert.ok(ruleMatches(r,'pago tarjeta')); assert.ok(ruleMatches(r,'CREDITO')); assert.ok(ruleMatches(r,'santander'))
  assert.ok(!ruleMatches(r,'oxxo'))
})

test('describes a card and when it was in use', () => {
  assert.equal(cardText({last4:'1234',label:null,active_from:null,active_until:null}),'Card ending 1234')
  assert.equal(cardText({last4:'1234',label:'Travel',active_from:'2024-01-05',active_until:'2026-03-01'}),'Card ending 1234 · Travel · Jan 5, 2024 to Mar 1, 2026')
  assert.equal(cardText({last4:'1234',label:null,active_from:'2024-01-05',active_until:null}),'Card ending 1234 · from Jan 5, 2024')
  assert.equal(cardText({last4:'1234',label:null,active_from:null,active_until:'2026-03-01'}),'Card ending 1234 · until Mar 1, 2026')
})

test('names the rule or card a problem is in', () => {
  const file = { rules:[{contains:'OXXO'}], cards:[{account:'NU Debit',last4:'1234'},'x'] }
  assert.equal(rulesProblemLabel(file,{list:'rules',entry:1}),'Rule 1 · “OXXO”')
  assert.equal(rulesProblemLabel(file,{list:'cards',entry:1}),'Card 1 · NU Debit · ending 1234')
  assert.equal(rulesProblemLabel(file,{list:'cards',entry:2}),'Card 2')
  assert.equal(rulesProblemLabel(file,{list:null,entry:null}),'')
})
