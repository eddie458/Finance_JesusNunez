import { useEffect, useRef, useState } from 'react'
import { CircleCheck, FileUp, TriangleAlert, X } from 'lucide-react'
import { useQueryClient } from '@tanstack/react-query'
import { checkStatements } from '../api/accounts'
import { periodText } from '../lib/attachments'
import { shortDate } from '../lib/dates'
import { plainMoney, signedMoney } from '../lib/money'
import { addCount, additionText, adjustmentChanges, balanceAfter, closingCheck, matchText, problemLabel, statementNames, stillNew, uncategorized } from '../lib/statementCheck'
import { LARGEST_STATEMENT_FILE, combineStatements, readStatementFile } from '../lib/statementFile'
import { useEscape } from './ui'

const LISTED = 50 // rows a list shows before Show all
const WINDOW = 5 // days a line and its transaction can be apart, as the server matches them
const count = (n, one, many=`${one}s`) => `${n.toLocaleString('en-US')} ${n===1?one:many}`
const TYPE = { expense:'Expense', income:'Income', transfer:'Transfer' }

function finished({ added, matched, history_joined, left_out, statements_added, adjustments_changed=0, adjustments_removed=0 }) {
  const parts=[]
  if (added) parts.push(`Added ${count(added,'transaction')}.`)
  if (matched) parts.push(`Matched ${count(matched,'line')} to your transactions${history_joined?`, moving ${count(history_joined,'history entry','history entries')} into their accounts`:''}.`)
  const adjusted=[adjustments_changed&&`changed ${count(adjustments_changed,'balance adjustment')}`,adjustments_removed&&`removed ${count(adjustments_removed,'balance adjustment')} the lines explain`].filter(Boolean)
  if (adjusted.length) parts.push(`${adjusted.join(' and ').replace(/^./,c=>c.toUpperCase())}, so the balances you set stay the same.`)
  if (left_out) parts.push(`Left out ${count(left_out,'line')}.`)
  if (statements_added) parts.push(`Kept ${count(statements_added,'statement')} to compare with Fluent.`)
  return parts.join(' ')||'Nothing changed.'
}

// The balance adjustments importing changes. An adjustment set an account's balance on its day, so the lines imported
// on or before that day change it instead of every balance after it.
const Adjustments = ({ items, currency }) => <section className="check-statement check-adjustments" aria-labelledby="check-adjustments-title">
  <div className="check-head"><div className="check-title"><h3 id="check-adjustments-title">Balance adjustments</h3><p className="row-meta">{count(items.length,'adjustment')} to change</p></div></div>
  <p className="check-help">When you update an account’s balance, Fluent records the difference as an adjustment. Lines imported on or before its day change that adjustment instead, so the balance you set stays the same.</p>
  <ul className="check-lines">{items.map(a=><li key={a.id} className="check-line"><span className="check-text"><span className="row-title">{a.account} · {shortDate(a.day)}</span><span className="row-meta">{a.cents_after?`${signedMoney(a.cents,currency)} now, ${signedMoney(a.cents_after,currency)} after importing`:`${signedMoney(a.cents,currency)} now. The lines explain all of it, so importing removes it`}</span></span><span className="money">{signedMoney(a.cents_after,currency)}</span></li>)}</ul>
</section>

function Rows({ items, children }) {
  const [all,setAll]=useState(false)
  return <><ul className="check-lines">{(all?items:items.slice(0,LISTED)).map(children)}</ul>{!all&&items.length>LISTED&&<button type="button" className="text-link import-more" onClick={()=>setAll(true)}>Show all {items.length.toLocaleString('en-US')}</button>}</>
}

const When = ({ line:l }) => <>{shortDate(l.date)}{l.purchase_date&&l.purchase_date!==l.date?` (bought ${shortDate(l.purchase_date)})`:''}</>

// A line Fluent doesn't have. Its box says whether importing adds it. The other side of a transfer goes with its line.
function NewLine({ line:l, statement:s, names, skipped, onToggle, onRematch, busy, currency }) {
  const a=l.addition; const pair=l.paired_with; const ref=pair?pair.ref:l.ref; const on=!skipped.has(ref)
  const meta=pair?`The same transfer as line ${pair.line} of ${names.get(pair.entry)}’s statement`
    :`${additionText(a,s.account_id)}${a.paired?` · with line ${a.paired.line} of ${names.get(a.paired.entry)}’s statement`:''}`
  return <li className={`check-line pick${on?'':' is-off'}`}>
    <input type="checkbox" className="check-box" checked={on} disabled={busy} onChange={()=>onToggle(ref)} aria-label={`Add line ${l.line}, ${l.description}`}/>
    <span className="check-text"><span className="row-title">{pair?l.description:a.merchant}</span><span className="row-meta"><When line={l}/> · {meta}</span>{!pair&&a.merchant!==l.description&&<span className="check-bank">{l.description}</span>}
      {l.near&&<span className="check-near"><TriangleAlert size={14} strokeWidth={2.4} aria-hidden="true"/>Fluent has {l.near.merchant||'a transaction'} for {signedMoney(l.near.amount_cents,currency)} on {shortDate(l.near.occurred_on)}, which no line matched. If it’s this one, fix that amount in Fluent and leave this line out.</span>}</span>
    <span className="money">{signedMoney(l.amount_cents,currency)}</span>
    {l.unmatched&&<button type="button" className="text-link check-undo" disabled={busy} onClick={()=>onRematch(l.ref)}>Match it again</button>}
  </li>
}

const MatchedLine = ({ line:l, account, currency, onUnmatch, busy }) => <li className="check-line">
  <span className="check-text"><span className="row-title">{l.description}</span><span className="row-meta"><When line={l}/> · {matchText(l,account,c=>plainMoney(c,currency))}</span></span>
  <span className="money">{signedMoney(l.amount_cents,currency)}</span>
  {onUnmatch&&<button type="button" className="text-link check-undo" disabled={busy} onClick={()=>onUnmatch(l.ref)}>Not this</button>}
</li>

function Statement({ statement:s, plan, names, skipped, currency, ...actions }) {
  const after=balanceAfter(s,plan.statements,skipped); const check=closingCheck(s,after); const now=s.balance.fluent_now_cents
  // A card's statement says what you owed, so its balances read as amounts owed, as in the Statements window.
  const credit=s.account_type==='credit'; const owed=cents=>`${plainMoney(credit?-cents:cents,currency)}${credit?' owed':''}`
  const added=s.lines.filter(l=>l.status==='new'||l.status==='paired'); const matched=s.lines.filter(l=>l.status==='matched'); const checked=s.lines.filter(l=>l.status==='checked')
  return <section className="check-statement" aria-labelledby={`check-statement-${s.entry}`}>
    <div className="check-head">
      <div className="check-title"><h3 id={`check-statement-${s.entry}`}>{s.account}</h3><p className="row-meta">{periodText(s.period_start,s.period_end)}{s.file?` · ${s.file}`:''}</p></div>
      <span className={`statement-check ${check.tone}`}>{check.tone==='ok'&&<CircleCheck size={15} strokeWidth={2.4} aria-hidden="true"/>}{check.tone==='off'&&<TriangleAlert size={15} strokeWidth={2.4} aria-hidden="true"/>}{check.label}{check.cents?` ${plainMoney(check.cents,currency)}`:''}</span>
    </div>
    <p className="check-balance">Bank {owed(s.closing_cents)} · Fluent {owed(now)}{after!==now?` now, ${owed(after)} after importing`:''}</p>
    {s.before_tracking?<p className="check-note">This statement closed before {s.account}’s first transaction in Fluent, on {shortDate(s.tracked_from)}. Its lines are history, so none are added.</p>
      :s.counts.before>0&&<p className="check-note">{s.counts.before===1?'1 line comes':`${s.counts.before.toLocaleString('en-US')} lines come`} from before {shortDate(s.tracked_from)}, {s.account}’s first transaction in Fluent. Those are history, so they aren’t added.</p>}
    {!s.has_lines&&<p className="check-note">The file gives only this statement’s balances, so there are no lines to match.</p>}
    {s.warnings.length>0&&<ul className="check-warnings">{s.warnings.map((w,i)=><li key={i}><TriangleAlert size={15} strokeWidth={2.4} aria-hidden="true"/><span>{w}</span></li>)}</ul>}
    {added.length>0&&<div className="check-group open"><h4>New · {added.length.toLocaleString('en-US')}</h4><p className="check-help">Fluent doesn’t have these. Importing adds the ticked ones.</p>
      <Rows items={added}>{l=><NewLine key={l.ref} line={l} statement={s} names={names} skipped={skipped} currency={currency} onToggle={actions.onToggle} onRematch={actions.onRematch} busy={actions.busy}/>}</Rows></div>}
    {matched.length>0&&<details className="check-group"><summary>Matched · {matched.length.toLocaleString('en-US')}</summary><p className="check-help">Importing notes the day the bank posted each one. Choose Not this when a line belongs to something else.</p>
      <Rows items={matched}>{l=><MatchedLine key={l.ref} line={l} account={s.account} currency={currency} onUnmatch={actions.onUnmatch} busy={actions.busy}/>}</Rows></details>}
    {s.only_in_fluent.length>0&&<details className="check-group"><summary>Only in Fluent · {s.only_in_fluent.length.toLocaleString('en-US')}</summary><p className="check-help">Fluent has these in {s.account} during this statement, but no line matched them. A line may be missing from the file, or one of these may be in Fluent twice or in the wrong account.</p>
      <Rows items={s.only_in_fluent}>{t=><li key={t.id} className="check-line"><span className="check-text"><span className="row-title">{t.merchant||(t.adjustment?'Balance adjustment':TYPE[t.type])}</span><span className="row-meta">{shortDate(t.posted_on??t.occurred_on)}{t.posted_on&&t.posted_on!==t.occurred_on?` (happened ${shortDate(t.occurred_on)})`:''}</span></span><span className="money">{signedMoney(t.amount_cents,currency)}</span></li>}</Rows></details>}
    {checked.length>0&&<details className="check-group"><summary>Checked before · {checked.length.toLocaleString('en-US')}</summary><p className="check-help">An earlier check matched these already, so importing leaves them as they are.</p>
      <Rows items={checked}>{l=><MatchedLine key={l.ref} line={l} account={s.account} currency={currency}/>}</Rows></details>}
  </section>
}

// Like the imports, two steps on purpose: every statement is checked and shown first, and nothing is saved until Import.
// Saying a match is wrong checks the files again, since the line may match something else or be new.
export function StatementCheckModal({ currency, onClose }) {
  useEscape(onClose)
  const queryClient=useQueryClient(); const picker=useRef(null); const dialog=useRef(null); const action=useRef(null)
  const [step,setStep]=useState('pick'); const [names,setNames]=useState([]); const [statements,setStatements]=useState(null); const [plan,setPlan]=useState(null); const [result,setResult]=useState(null)
  const [unmatch,setUnmatch]=useState([]); const [skipped,setSkipped]=useState(()=>new Set()); const [round,setRound]=useState(0); const [rechecking,setRechecking]=useState(false)
  const [error,setError]=useState(''); const [notice,setNotice]=useState(''); const [dragging,setDragging]=useState(false)
  const busy=step==='checking'||step==='saving'||rechecking; const ready=plan&&!plan.error_count
  const adds=ready?addCount(plan,skipped):0; const changes=ready?adds+plan.totals.matched+plan.totals.statements_to_add:0; const unnamed=ready?uncategorized(plan):0
  const adjusted=ready?adjustmentChanges(plan,skipped):[]
  // A result starts at its summary, with the main button ready for the keyboard. Checking again after Not this stays put.
  useEffect(()=>{if(step!=='review'&&step!=='done')return;dialog.current.scrollTop=0;action.current?.focus({preventScroll:true})},[step,round])

  async function check(picked) {
    const files=[...(picked??[])]; if (!files.length||busy) return
    setError(''); setNotice(''); setPlan(null); setStatements(null); setNames([])
    const wrong=files.find(f=>!/\.json$/i.test(f.name)&&f.type!=='application/json'); if (wrong) { setStep('pick'); setError(`${wrong.name} isn’t a JSON statement file.`); return }
    const big=files.find(f=>f.size>LARGEST_STATEMENT_FILE); if (big) { setStep('pick'); setError(`${big.name} is too big to check at once. Split it into smaller files.`); return }
    setStep('checking')
    try {
      const all=combineStatements(await Promise.all(files.map(async f=>readStatementFile(await f.text(),{name:f.name,currency}))))
      const checked=await checkStatements(all)
      setNames(files.map(f=>f.name)); setStatements(all); setPlan(checked); setUnmatch([]); setSkipped(new Set()); setRound(r=>r+1); setStep('review')
    } catch (err) { setError(err.message); setStep('pick') }
  }
  async function recheck(next) {
    setRechecking(true); setError(''); setNotice('')
    try { const checked=await checkStatements(statements,{unmatch:next}); setUnmatch(next); setPlan(checked); setSkipped(s=>stillNew(checked,s)) }
    catch (err) { setError(err.message) } finally { setRechecking(false) }
  }
  async function save() {
    setStep('saving'); setError(''); setNotice('')
    try {
      const saved=await checkStatements(statements,{unmatch,fingerprint:plan.fingerprint,skip:[...skipped]})
      if (typeof saved?.added!=='number') throw new Error('The import didn’t finish. Choose the files again to see what still needs importing.')
      setResult(saved); setStep('done')
      for (const key of ['transactions','accounts','insights','purchases']) queryClient.invalidateQueries({queryKey:[key]})
    } catch (err) {
      // Something changed after the check, so check again and show what importing would do now.
      if (err.status===409) { try { const checked=await checkStatements(statements,{unmatch}); setPlan(checked); setSkipped(s=>stillNew(checked,s)); setRound(r=>r+1); setNotice('Your transactions or statements changed while you were reviewing, so the files were checked again. Look them over, then import.') } catch (again) { setError(again.message) } }
      else setError(err.message)
      setStep('review')
    }
  }
  const toggle=ref=>setSkipped(s=>{const next=new Set(s);if(!next.delete(ref))next.add(ref);return next})
  const drag={onDragOver:e=>{e.preventDefault();setDragging(true)},onDragLeave:e=>{if(!e.currentTarget.contains(e.relatedTarget))setDragging(false)},onDrop:e=>{e.preventDefault();setDragging(false);check(e.dataTransfer.files)}}
  const status=step==='checking'?'Checking the files…':rechecking?'Checking again…':step==='review'&&plan?(plan.error_count?`${count(plan.error_count,'problem')} to fix.`:`${adds} to add, ${plan.totals.matched} to match, ${plan.totals.checked} checked before.`):step==='done'&&result?finished(result):''
  const lineNames=plan?statementNames(plan.statements):new Map()

  return <div className="modal-backdrop" onMouseDown={onClose} {...drag}><div ref={dialog} className="modal import-modal check-modal" role="dialog" aria-modal="true" aria-labelledby="check-title" aria-busy={busy} onMouseDown={e=>e.stopPropagation()}>
    <div className="modal-head"><div><h2 id="check-title">Check statements</h2><p className="section-description">{statements?`${names.length>2?count(names.length,'file'):names.join(', ')} · ${count(statements.length,'statement')}`:'Match your bank’s statements with your transactions, add what Fluent is missing, and compare closing balances.'}</p></div><button type="button" className="icon-button" aria-label="Close" onClick={onClose}><X size={20}/></button></div>
    <input ref={picker} type="file" accept=".json,application/json" multiple hidden onChange={e=>{const picked=[...e.target.files];e.target.value='';check(picked)}}/>
    <p className="sr-only" role="status">{status}</p>
    {step==='pick'||step==='checking'?<>
      <button type="button" className={`drop-zone${dragging?' is-dragging':''}`} disabled={busy} autoFocus onClick={()=>picker.current.click()}>
        <FileUp size={30} strokeWidth={2} aria-hidden="true"/><strong>{busy?'Checking your statements…':'Choose statement files'}</strong><small>{busy?'Nothing is saved yet.':'or drop them here'}</small>
      </button>
      <ul className="import-rules">
        <li>A statement file lists each statement’s account, period, balances and lines, in Fluent’s statement format. Choose several months at once.</li>
        <li>Each line is matched to a transaction in the same account with the same amount, up to {WINDOW} days apart. A history entry joins the account when its statement shows it.</li>
        <li>Lines Fluent doesn’t have become new transactions, named by your rules. You choose which ones to add.</li>
        <li>Each statement’s closing balance is kept, so the Statements window can compare it with Fluent. Checking a statement again changes nothing.</li>
      </ul>
    </>:step==='done'?<div className="import-done">
      <span className="done-mark"><CircleCheck size={32} strokeWidth={2.2} aria-hidden="true"/></span><h3>Import finished</h3><p>{finished(result)}</p>
    </div>:plan.error_count>0?<section className="import-problems">
      <h3><TriangleAlert size={18} strokeWidth={2.4} aria-hidden="true"/>{plan.error_count===1?'Fix this in the file first':`Fix these ${count(plan.error_count,'problem')} in the files first`}</h3>
      <ul>{plan.errors.map((p,i)=>{const label=problemLabel(statements,p);return <li key={i}>{label&&<strong>{label}</strong>}{p.message}</li>})}</ul>
      {plan.error_count>plan.errors.length&&<p>And {count(plan.error_count-plan.errors.length,'more problem')}.</p>}
      <p>Nothing has been saved. Fix the files, then choose them again.</p>
    </section>:<>
      <div className="import-stats"><p className="import-stat add"><strong>{adds.toLocaleString('en-US')}</strong><span>to add</span></p><p className="import-stat update"><strong>{plan.totals.matched.toLocaleString('en-US')}</strong><span>to match</span></p><p className="import-stat"><strong>{plan.totals.checked.toLocaleString('en-US')}</strong><span>checked before</span></p></div>
      {notice&&<p className="form-help">{notice}</p>}
      {unnamed>0&&<p className="form-help">{unnamed===1?'1 new line has':`${unnamed.toLocaleString('en-US')} new lines have`} no category, since no rule says what {unnamed===1?'its':'their'} text means. Add rules under Rules on the Accounts page, then check these files again, or set categories later on the Transactions page.</p>}
      {plan.totals.statements_to_add>0&&<p className="form-help">Importing also keeps {count(plan.totals.statements_to_add,'statement')} with {plan.totals.statements_to_add===1?'its account':'their accounts'}, for the Statements window.</p>}
      {adjusted.length>0&&<Adjustments items={adjusted} currency={currency}/>}
      {plan.statements.map(s=><Statement key={s.entry} statement={s} plan={plan} names={lineNames} skipped={skipped} currency={currency} busy={busy} onToggle={toggle} onUnmatch={ref=>recheck([...unmatch,ref])} onRematch={ref=>recheck(unmatch.filter(r=>r!==ref))}/>)}
      {!changes&&<p className="import-same"><CircleCheck size={20} strokeWidth={2.2} aria-hidden="true"/>{plan.totals.new?'You’ve left out every new line, and nothing else needs saving.':'Fluent already has everything in these statements.'}</p>}
    </>}
    {error&&<p className="error">{error}</p>}
    {step!=='pick'&&step!=='checking'&&<div className="form-actions">
      {step==='done'?<button ref={action} type="button" className="button" onClick={onClose}>Done</button>:<>
        <button type="button" className="button secondary" disabled={busy} onClick={()=>picker.current.click()}>Choose other files</button>
        {changes>0?<button ref={action} type="button" className="button" disabled={busy} onClick={save}>{step==='saving'?'Importing…':adds?`Import ${count(adds,'line')}`:'Import'}</button>:<button ref={action} type="button" className="button" onClick={onClose}>Close</button>}
      </>}
    </div>}
  </div></div>
}
