import { shortDate } from './dates.js'
import { fold } from './purchases.js'

// What a rule says a bank line is: "Oxxo · Food & Groceries", "Transfer with NU Cajitas", and the one account it's for.
export const ruleText = r => [r.transfer_account?`Transfer with ${r.transfer_account}`:null,r.merchant,r.transfer_account?null:r.category??'No category',r.account?`Only in ${r.account}`:null].filter(Boolean).join(' · ')

// Whether a rule's text, name, category or accounts include what was searched for, ignoring case, accents and spacing.
const squeeze = text => fold(text).replace(/\s+/g,' ')
export const ruleMatches = (rule, query) => { const q=squeeze(query); return !q||[rule.pattern,rule.merchant,rule.category,rule.account,rule.transfer_account].some(v=>squeeze(v).includes(q)) }

// "Card ending 1234 · Travel · Jan 5, 2024 to Mar 1, 2026"
export const cardText = c => [`Card ending ${c.last4}`,c.label,c.active_from&&c.active_until?`${shortDate(c.active_from)} to ${shortDate(c.active_until)}`:c.active_from?`from ${shortDate(c.active_from)}`:c.active_until?`until ${shortDate(c.active_until)}`:null].filter(Boolean).join(' · ')

// A problem in a rules file names the rule or card the way the file shows it, since the file is where it gets fixed.
export function rulesProblemLabel(file, problem) {
  if (!problem.list) return ''
  const text=value=>typeof value==='string'||typeof value==='number'?String(value).trim():''
  const found=Array.isArray(file?.[problem.list])?file[problem.list][problem.entry-1]:null; const e=found&&typeof found==='object'&&!Array.isArray(found)?found:{}
  return problem.list==='rules'?[`Rule ${problem.entry}`,text(e.contains)&&`“${text(e.contains)}”`].filter(Boolean).join(' · ')
    :[`Card ${problem.entry}`,text(e.account),text(e.last4)&&`ending ${text(e.last4)}`].filter(Boolean).join(' · ')
}
