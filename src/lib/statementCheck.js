import { shortDate } from './dates.js'

// What a check's answer means on screen. The server works out every match; these only describe it, and follow the
// lines the person leaves out.

// What a new transaction does to an account's balance: money into it adds, money out of it takes away.
export const effectOn = (addition, accountId) =>
  (Number(addition.to_account_id)===Number(accountId)?addition.amount_cents:0)-(Number(addition.from_account_id)===Number(accountId)?addition.amount_cents:0)

// Fluent's balance on the day a statement closed, once everything is imported but the lines left out. A line left out
// of one statement can be the other side of a transfer on another, so every statement's lines count. A balance
// adjustment on or before that day already takes in the lines before it, so leaving one of those out changes nothing.
export function balanceAfter(statement, statements, skipped) {
  let cents=statement.balance.fluent_after_cents
  for (const s of statements) for (const l of s.lines) if (l.status==='new'&&skipped.has(l.ref)) {
    if (l.addition.posted_on<=statement.period_end) cents-=effectOn(l.addition,statement.account_id)
    for (const p of l.absorbed??[]) if (Number(p.account_id)===Number(statement.account_id)&&p.day<=statement.period_end) cents+=p.cents
  }
  return cents
}

// The balance adjustments importing changes: each one changes by what the imported lines add on or before its day, so
// the balance it set stays. Lines left out give their part back.
export function adjustmentChanges(plan, skipped) {
  const back=new Map()
  for (const s of plan.statements) for (const l of s.lines) if (l.status==='new'&&skipped.has(l.ref))
    for (const p of l.absorbed??[]) back.set(p.adjustment_id,(back.get(p.adjustment_id)??0)+p.cents)
  return (plan.adjustments??[]).map(a=>{const change=a.change_cents+(back.get(a.id)??0);return {...a,change_cents:change,cents_after:a.cents+change}}).filter(a=>a.change_cents!==0)
}

// How a statement compares with Fluent once imported, like a statement in the Statements window.
export function closingCheck(statement, after) {
  if (statement.before_tracking) return { tone:'before', label:'Before Fluent tracked this account' }
  const off=statement.closing_cents-after
  return off?{ tone:'off', label:'Off by', cents:Math.abs(off) }:{ tone:'ok', label:'Matches Fluent' }
}

// What a new line becomes: "Transfer to NU Cajitas", "Expense · Food & Groceries", "Income · no category".
export function additionText(a, accountId) {
  if (a.type==='transfer') return `${Number(a.from_account_id)===Number(accountId)?`Transfer to ${a.to_account}`:`Transfer from ${a.from_account}`}${a.outside?', in this account only':''}`
  return `${a.type==='income'?'Income':'Expense'} · ${a.category??'no category'}`
}

// What a matched line matched: one transaction, several that add up to it, or one it shares with other lines.
export function matchText(line, account, money) {
  const [m]=line.matches; const name=t=>t.merchant||'a transaction'
  if (line.part_of.length) return `Part of ${name(m)} (${money(m.amount_cents)}), with line ${line.part_of.join(' and ')}`
  if (line.matches.length>1) return `${line.matches.length} transactions add up to it: ${line.matches.map(t=>`${name(t)} ${money(t.amount_cents)}`).join(', ')}`
  if (m.history) return `${name(m)}, kept as history only until now. It joins ${account}`
  return `${name(m)} · ${shortDate(m.occurred_on)}${m.posted_on&&m.posted_on!==m.occurred_on?`, posted ${shortDate(m.posted_on)}`:''}`
}

// The statements of a check by their number, to name the other side of a transfer.
export const statementNames = statements => new Map(statements.map(s=>[s.entry,s.account]))

// The lines a person left out that are still new after checking again. A line keeps its ref from check to check.
export function stillNew(plan, skipped) {
  const open=new Set(plan.statements.flatMap(s=>s.lines.filter(l=>l.status==='new').map(l=>l.ref)))
  return new Set([...skipped].filter(ref=>open.has(ref)))
}

// How many transactions importing adds: one for each new line not left out. The other side of a transfer comes with it.
export const addCount = (plan, skipped) => plan.statements.reduce((n,s)=>n+s.lines.filter(l=>l.status==='new'&&!skipped.has(l.ref)).length,0)

// New lines that come in with no category, because no rule says what their text means.
export const uncategorized = plan => plan.statements.reduce((n,s)=>n+s.lines.filter(l=>l.status==='new'&&l.addition.type!=='transfer'&&l.addition.category_id==null).length,0)

// A problem names the statement and line the way the file shows them, since the file is where it gets fixed.
export function problemLabel(statements, problem) {
  if (!problem.entry) return ''
  const text=value=>typeof value==='string'||typeof value==='number'?String(value).trim():''
  const s=statements?.[problem.entry-1]; const l=problem.line&&Array.isArray(s?.lines)?s.lines[problem.line-1]:null
  return [`Statement ${problem.entry}`,text(s?.account),text(s?.period_end)&&`closing ${text(s.period_end)}`,problem.line&&`line ${problem.line}`,text(l?.date),text(l?.description)].filter(Boolean).join(' · ')
}
