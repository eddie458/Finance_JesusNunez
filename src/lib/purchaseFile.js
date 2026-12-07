export const PURCHASE_FORMAT = 'fluent-purchases'
export const PURCHASE_VERSION = 1
export const PURCHASE_LIMIT = 5000 // the server allows the same
export const LARGEST_PURCHASE_FILE = 10*1024*1024 // bytes

// Checks only that this is a purchases file. The server checks each purchase and finds the charges that paid for it.
export function readPurchaseFile(text, { currency }={}) {
  let data
  try { data=JSON.parse(text.replace(/^﻿/,'')) } catch (err) { throw new Error(`This file isn’t valid JSON. ${err.message}`) }
  if (!Array.isArray(data)) {
    if (data?.format==='fluent-transactions') throw new Error('This is a transactions file. Import it on the Transactions page.')
    if (data?.format==='fluent-statement') throw new Error('This is a statement file. Check it with Check statements on the Accounts page.')
    if (data?.format!==undefined&&data.format!==PURCHASE_FORMAT) throw new Error('This isn’t a Fluent purchases file.')
    if (Number(data?.version)>PURCHASE_VERSION) throw new Error('This file comes from a newer version of Fluent. Reload the page, then try again.')
    if (currency&&data?.currency&&data.currency!==currency) throw new Error(`This file’s amounts are in ${data.currency}, but your ledger is in ${currency}.`)
  }
  const entries=Array.isArray(data)?data:data?.purchases
  if (!Array.isArray(entries)) throw new Error('This file doesn’t have a list of purchases.')
  if (!entries.length) throw new Error('This file has no purchases in it.')
  if (entries.length>PURCHASE_LIMIT) throw new Error(`This file has ${entries.length.toLocaleString('en-US')} purchases. Import at most ${PURCHASE_LIMIT.toLocaleString('en-US')} at a time.`)
  return entries
}
