export const STATEMENT_FORMAT = 'fluent-statement'
export const STATEMENT_VERSION = 1
export const RULES_FORMAT = 'fluent-rules'
export const STATEMENT_LIMIT = 200 // statements in one check, as the server allows
export const LINES_LIMIT = 20000 // lines in one check, as the server allows
export const LARGEST_STATEMENT_FILE = 10*1024*1024 // bytes

// Where each of Fluent's other files goes instead.
const ELSEWHERE = {
  'fluent-transactions':'a transactions file. Import it on the Transactions page',
  'fluent-purchases':'a purchases file. Import it on the Purchases page',
  'fluent-rules':'a rules file. Import it under Rules on the Accounts page',
  'fluent-attachments':'an attachments list. Attach its folder on the Purchases page',
}

// Reads a statement file's statements, each noting the file it came from: the bank's PDF when the file names it.
// The server checks each statement and line.
export function readStatementFile(text, { name='This file', currency }={}) {
  let data
  try { data=JSON.parse(text.replace(/^﻿/,'')) } catch (err) { throw new Error(`${name} isn’t valid JSON. ${err.message}`) }
  if (!data||typeof data!=='object'||Array.isArray(data)) throw new Error(`${name} isn’t a Fluent statement file.`)
  if (ELSEWHERE[data.format]) throw new Error(`${name} is ${ELSEWHERE[data.format]}.`)
  if (data.format!==undefined&&data.format!==STATEMENT_FORMAT) throw new Error(`${name} isn’t a Fluent statement file.`)
  if (Number(data.version)>STATEMENT_VERSION) throw new Error(`${name} comes from a newer version of Fluent. Reload the page, then try again.`)
  if (currency&&data.currency&&data.currency!==currency) throw new Error(`${name} has amounts in ${data.currency}, but your ledger is in ${currency}.`)
  if (!Array.isArray(data.statements)) throw new Error(`${name} doesn’t have a list of statements.`)
  if (!data.statements.length) throw new Error(`${name} has no statements in it.`)
  const source=typeof data.source_file==='string'&&data.source_file.trim()?data.source_file.trim():name
  return data.statements.map(s=>s&&typeof s==='object'&&!Array.isArray(s)&&s.file==null?{...s,file:source}:s)
}

// The statements of several files, in the order the files were chosen, within what one check takes.
export function combineStatements(files) {
  const statements=files.flat()
  if (statements.length>STATEMENT_LIMIT) throw new Error(`These files have ${statements.length.toLocaleString('en-US')} statements. Check at most ${STATEMENT_LIMIT} at a time.`)
  const lines=statements.reduce((n,s)=>n+(Array.isArray(s?.lines)?s.lines.length:0),0)
  if (lines>LINES_LIMIT) throw new Error(`These files have ${lines.toLocaleString('en-US')} lines. Check at most ${LINES_LIMIT.toLocaleString('en-US')} at a time.`)
  return statements
}

// Checks only that this is a rules file. The server checks each rule and card.
export function readRulesFile(text, name='This file') {
  let data
  try { data=JSON.parse(text.replace(/^\uFEFF/,'')) } catch (err) { throw new Error(`${name} isn’t valid JSON. ${err.message}`) }
  if (!data||typeof data!=='object'||Array.isArray(data)) throw new Error(`${name} isn’t a Fluent rules file.`)
  if (data.format===STATEMENT_FORMAT) throw new Error(`${name} is a statement file. Check it with Check statements on the Accounts page.`)
  if (data.format!==RULES_FORMAT&&ELSEWHERE[data.format]) throw new Error(`${name} is ${ELSEWHERE[data.format]}.`)
  if (data.format!==undefined&&data.format!==RULES_FORMAT) throw new Error(`${name} isn’t a Fluent rules file.`)
  if (Number(data.version)>1) throw new Error(`${name} comes from a newer version of Fluent. Reload the page, then try again.`)
  return data
}
