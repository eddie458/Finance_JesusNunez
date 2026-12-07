import { useEffect, useMemo, useRef, useState } from 'react'
import { CircleCheck, FileUp, Pencil, Plus, Search, Trash2, TriangleAlert, Upload, X } from 'lucide-react'
import { useQueryClient } from '@tanstack/react-query'
import { useAccounts } from '../api/accounts'
import { useCategories } from '../api/insights'
import { createRule, deleteRule, importRules, saveRule, useRules } from '../api/rules'
import { cardText, ruleMatches, ruleText, rulesProblemLabel } from '../lib/rules'
import { readRulesFile } from '../lib/statementFile'
import { useEscape } from './ui'

const LISTED = 50 // rows a list shows before Show all
const LARGEST_RULES_FILE = 2*1024*1024 // bytes: far more than the 2,000 rules and 2,000 cards a file can hold
const count = (n, one, many=`${one}s`) => `${n.toLocaleString('en-US')} ${n===1?one:many}`

const blank = { pattern:'', merchant:'', category_id:'', transfer_account_id:'', account_id:'' }
const idText = id => id==null?'':String(id)
const formOf = r => r?{ pattern:r.pattern, merchant:r.merchant??'', category_id:idText(r.category_id), transfer_account_id:idText(r.transfer_account_id), account_id:idText(r.account_id) }:blank
const bodyOf = f => ({ pattern:f.pattern, merchant:f.merchant.trim()||null, category_id:f.category_id||null, transfer_account_id:f.transfer_account_id||null, account_id:f.account_id||null })

function Section({ title, items, children }) {
  const [all,setAll]=useState(false)
  return <section className="import-section"><h3>{title}</h3><ul className="import-list rule-list">{(all?items:items.slice(0,LISTED)).map(children)}</ul>{!all&&items.length>LISTED&&<button type="button" className="text-link import-more" onClick={()=>setAll(true)}>Show all {items.length.toLocaleString('en-US')}</button>}</section>
}

const RuleRow = ({ rule:r, children }) => <li className="rule-row">
  <span className="rule-text"><span className="row-title">“{r.pattern}”</span><span className="row-meta">{ruleText(r)}</span></span>{children}
</li>

function RuleList({ query, setQuery, onEdit, onImport }) {
  const queryClient=useQueryClient(); const {data:rules,isLoading,error}=useRules(); const [all,setAll]=useState(false); const [problem,setProblem]=useState('')
  const shown=useMemo(()=>(rules??[]).filter(r=>ruleMatches(r,query)),[rules,query])
  async function remove(rule) {
    if (!confirm(`Delete the rule for “${rule.pattern}”? Transactions it already named stay as they are.`)) return
    setProblem(''); try { await deleteRule(rule.id); await queryClient.invalidateQueries({queryKey:['rules']}) } catch (err) { setProblem(err.message) }
  }
  return <>
    <div className="rules-tools">
      <label className={`pill-search${query?' active':''}`}><Search size={17} strokeWidth={2.2} aria-hidden="true"/><span className="sr-only">Search rules</span><input type="search" value={query} onChange={e=>{setQuery(e.target.value);setAll(false)}} placeholder="Search rules"/></label>
      <button type="button" className="button secondary small" onClick={onImport}><Upload size={16} strokeWidth={2.2} aria-hidden="true"/>Import</button>
      <button type="button" className="button small" onClick={()=>onEdit(null)}><Plus size={16} strokeWidth={2.4} aria-hidden="true"/>Add rule</button>
    </div>
    {problem&&<p className="error">{problem}</p>}
    {isLoading?<div className="empty compact">Loading rules…</div>:error?<p className="error">{error.message}</p>:!rules.length?<div className="empty compact">No rules yet. Add one, or import a rules file.</div>
      :!shown.length?<div className="empty compact">No rule has “{query.trim()}” in it.</div>:<>
      <ul className="rule-list">{(all?shown:shown.slice(0,LISTED)).map(r=><RuleRow key={r.id} rule={r}>
        <button type="button" className="icon-button" title="Edit rule" aria-label={`Edit the rule for “${r.pattern}”`} onClick={()=>onEdit(r)}><Pencil size={16}/></button>
        <button type="button" className="icon-button" title="Delete rule" aria-label={`Delete the rule for “${r.pattern}”`} onClick={()=>remove(r)}><Trash2 size={16}/></button>
      </RuleRow>)}</ul>
      {!all&&shown.length>LISTED&&<button type="button" className="text-link import-more" onClick={()=>setAll(true)}>Show all {shown.length.toLocaleString('en-US')}</button>}
    </>}
    <p className="form-help">When a statement check adds a line, the rule whose text the line contains names it. If several fit, the longest text wins, and a rule for one account comes before a rule for any account. Rules don’t change transactions already in Fluent.</p>
  </>
}

function RuleForm({ rule, onDone }) {
  const queryClient=useQueryClient(); const {data:accounts=[]}=useAccounts(); const {data:categories=[]}=useCategories()
  const [form,setForm]=useState(()=>formOf(rule)); const [error,setError]=useState(''); const [saving,setSaving]=useState(false)
  const set=changes=>{setForm(f=>({...f,...changes}));setError('')}; const move=Boolean(form.transfer_account_id)
  // An archived account stays in a list only for a rule that already names it.
  const choices=chosen=>accounts.filter(a=>!Number(a.is_archived)||String(a.id)===chosen).map(a=><option key={a.id} value={a.id}>{a.name}{Number(a.is_archived)?' (archived)':''}</option>)
  async function submit(e) {
    e.preventDefault(); setSaving(true); setError('')
    try { if (rule) await saveRule(rule.id,bodyOf(form)); else await createRule(bodyOf(form)); await queryClient.invalidateQueries({queryKey:['rules']}); onDone() }
    catch (err) { setError(err.message) } finally { setSaving(false) }
  }
  async function remove() {
    if (!confirm(`Delete the rule for “${rule.pattern}”? Transactions it already named stay as they are.`)) return
    setSaving(true); setError('')
    try { await deleteRule(rule.id); await queryClient.invalidateQueries({queryKey:['rules']}); onDone() } catch (err) { setError(err.message); setSaving(false) }
  }
  return <form onSubmit={submit}>
    <div className="form-grid">
      <div className="field wide"><label htmlFor="rule-pattern">Text in the bank’s line</label><input id="rule-pattern" value={form.pattern} onChange={e=>set({pattern:e.target.value})} placeholder="e.g. OXXO" maxLength={120} required autoFocus/><small className="field-help">Case, accents and spaces don’t matter. Use text every such line has, like the store’s name.</small></div>
      <div className="field"><label htmlFor="rule-merchant">Call it</label><input id="rule-merchant" value={form.merchant} onChange={e=>set({merchant:e.target.value})} placeholder="The bank’s text" maxLength={120}/></div>
      <div className="field"><label htmlFor="rule-category">Category</label><select id="rule-category" value={form.category_id} disabled={move} onChange={e=>set({category_id:e.target.value})}><option value="">{move?'None, it’s a transfer':'No category'}</option>{categories.map(c=><option key={c.id} value={c.id}>{c.name}</option>)}</select></div>
      <div className="field"><label htmlFor="rule-transfer">Or it moves money with</label><select id="rule-transfer" value={form.transfer_account_id} onChange={e=>set(e.target.value?{transfer_account_id:e.target.value,category_id:''}:{transfer_account_id:''})}><option value="">None of your accounts</option>{choices(form.transfer_account_id)}</select></div>
      <div className="field"><label htmlFor="rule-account">For lines of</label><select id="rule-account" value={form.account_id} onChange={e=>set({account_id:e.target.value})}><option value="">Any account</option>{choices(form.account_id)}</select></div>
    </div>
    <p className="form-help">A rule that moves money with one of your accounts adds a transfer, like a payment to your card or money put in savings. It isn’t used for that account’s own lines.</p>
    {error&&<p className="error">{error}</p>}
    <div className="form-actions">
      {rule&&<button type="button" className="button secondary delete-action" disabled={saving} onClick={remove}><Trash2 size={16} aria-hidden="true"/>Delete</button>}
      <button type="button" className="button secondary" disabled={saving} onClick={onDone}>Cancel</button>
      <button className="button" disabled={saving}>{saving?'Saving…':rule?'Save rule':'Add rule'}</button>
    </div>
  </form>
}

function finished({ rules_added, cards_added, categories_added }) {
  const added=[rules_added&&count(rules_added,'rule'),cards_added&&count(cards_added,'card')].filter(Boolean)
  return [added.length?`Added ${added.join(' and ')}.`:'',categories_added?`Created ${count(categories_added,'category','categories')}.`:''].filter(Boolean).join(' ')||'Nothing changed.'
}

// Like the other imports: the file is checked and everything in it shown first, and nothing is saved until Import.
function RulesImport({ dialog, dropTo, dragging, onDone }) {
  const queryClient=useQueryClient(); const picker=useRef(null); const action=useRef(null)
  const [step,setStep]=useState('pick'); const [file,setFile]=useState(null); const [plan,setPlan]=useState(null); const [result,setResult]=useState(null); const [error,setError]=useState(''); const [notice,setNotice]=useState('')
  const busy=step==='checking'||step==='saving'; const changes=plan&&!plan.error_count?plan.rules.length+plan.cards.length:0
  useEffect(()=>{if(step!=='review'&&step!=='done')return;dialog.current.scrollTop=0;action.current?.focus({preventScroll:true})},[step,plan,dialog])

  async function check(picked) {
    if (!picked||busy) return
    setError(''); setNotice(''); setPlan(null); setFile(null)
    if (!/\.json$/i.test(picked.name)&&picked.type!=='application/json') { setStep('pick'); setError('Choose a JSON rules file.'); return }
    if (picked.size>LARGEST_RULES_FILE) { setStep('pick'); setError('This file is too big to import. Split it into smaller files.'); return }
    setStep('checking')
    try { const data=readRulesFile(await picked.text(),picked.name); const checked=await importRules(data); setFile({name:picked.name,data}); setPlan(checked); setStep('review') }
    catch (err) { setError(err.message); setStep('pick') }
  }
  useEffect(()=>{dropTo.current=check;return ()=>{dropTo.current=null}})
  async function save() {
    setStep('saving'); setError(''); setNotice('')
    try {
      const saved=await importRules(file.data,plan.fingerprint)
      if (typeof saved?.rules_added!=='number') throw new Error('The import didn’t finish. Choose the file again to see what still needs importing.')
      setResult(saved); setStep('done')
      for (const key of ['rules','categories','accounts']) queryClient.invalidateQueries({queryKey:[key]})
    } catch (err) {
      if (err.status===409) { try { setPlan(await importRules(file.data)); setNotice('Your rules, cards, accounts or categories changed while you were reviewing, so the file was checked again. Look it over, then import.') } catch (again) { setError(again.message) } }
      else setError(err.message)
      setStep('review')
    }
  }
  const status=step==='checking'?'Checking the file…':step==='review'&&plan?`${plan.rules.length} rules and ${plan.cards.length} cards to add${plan.error_count?`, ${count(plan.error_count,'problem')} to fix`:''}.`:step==='done'&&result?finished(result):''
  return <>
    <input ref={picker} type="file" accept=".json,application/json" hidden onChange={e=>{const picked=e.target.files[0];e.target.value='';check(picked)}}/>
    <p className="sr-only" role="status">{status}</p>
    {step==='pick'||step==='checking'?<>
      <button type="button" className={`drop-zone${dragging?' is-dragging':''}`} disabled={busy} autoFocus onClick={()=>picker.current.click()}>
        <FileUp size={30} strokeWidth={2} aria-hidden="true"/><strong>{busy?'Checking your file…':'Choose a rules file'}</strong><small>{busy?'Nothing is saved yet.':'or drop it here'}</small>
      </button>
      <ul className="import-rules">
        <li>A rules file lists text to look for in your bank’s lines, and what it means: a name and category, or the account of yours the money moves to or from.</li>
        <li>It can also list your cards’ last four digits and the account each one spends from.</li>
        <li>Categories it names that you don’t have yet are created. Rules and cards Fluent already has are skipped, and importing never changes or deletes any.</li>
      </ul>
    </>:step==='done'?<div className="import-done">
      <span className="done-mark"><CircleCheck size={32} strokeWidth={2.2} aria-hidden="true"/></span><h3>Import finished</h3><p>{finished(result)}</p>
    </div>:<>
      <div className="import-stats"><p className="import-stat add"><strong>{plan.rules.length.toLocaleString('en-US')}</strong><span>rules to add</span></p><p className="import-stat add"><strong>{plan.cards.length.toLocaleString('en-US')}</strong><span>cards to add</span></p><p className="import-stat"><strong>{(plan.skipped_rules+plan.skipped_cards).toLocaleString('en-US')}</strong><span>already in Fluent</span></p></div>
      {notice&&<p className="form-help">{notice}</p>}
      {plan.error_count>0&&<section className="import-problems">
        <h3><TriangleAlert size={18} strokeWidth={2.4} aria-hidden="true"/>{plan.error_count===1?'Fix this in the file first':`Fix these ${count(plan.error_count,'problem')} in the file first`}</h3>
        <ul>{plan.errors.map((p,i)=>{const label=rulesProblemLabel(file.data,p);return <li key={i}>{label&&<strong>{label}</strong>}{p.message}</li>})}</ul>
        {plan.error_count>plan.errors.length&&<p>And {count(plan.error_count-plan.errors.length,'more problem')}.</p>}
        <p>Nothing has been saved. Fix the file, then choose it again.</p>
      </section>}
      {plan.rules.length>0&&<Section title="New rules" items={plan.rules}>{r=><RuleRow key={r.entry} rule={r}/>}</Section>}
      {plan.cards.length>0&&<Section title="New cards" items={plan.cards}>{c=><li key={c.entry} className="rule-row"><span className="rule-text"><span className="row-title">{c.account}</span><span className="row-meta">{cardText(c)}</span></span></li>}</Section>}
      {plan.new_categories.length>0&&<p className="form-help">Importing also creates {count(plan.new_categories.length,'category','categories')}: {plan.new_categories.join(', ')}.</p>}
      {!changes&&!plan.error_count&&<p className="import-same"><CircleCheck size={20} strokeWidth={2.2} aria-hidden="true"/>Fluent already has every rule and card in this file.</p>}
    </>}
    {error&&<p className="error">{error}</p>}
    <div className="form-actions">
      {step==='done'?<button ref={action} type="button" className="button" onClick={onDone}>Back to rules</button>:<>
        <button type="button" className="button secondary" disabled={busy} onClick={step==='pick'||step==='checking'?onDone:()=>picker.current.click()}>{step==='pick'||step==='checking'?'Back to rules':'Choose another file'}</button>
        {step!=='pick'&&step!=='checking'&&(changes>0?<button ref={action} type="button" className="button" disabled={busy} onClick={save}>{step==='saving'?'Importing…':'Import'}</button>:<button ref={action} type="button" className="button" onClick={onDone}>Back to rules</button>)}
      </>}
    </div>
  </>
}

const HEADS = {
  list:['Rules','What the text of a bank line means. A statement check uses these to name the lines it adds.'],
  add:['New rule','When a line’s text contains this, Fluent names the transaction it adds this way.'],
  edit:['Edit rule','When a line’s text contains this, Fluent names the transaction it adds this way.'],
  import:['Import rules','Add rules and card endings from a rules file. You’ll see them all before anything is saved.'],
}

export function RulesModal({ onClose }) {
  useEscape(onClose)
  const dialog=useRef(null); const dropTo=useRef(null)
  const [view,setView]=useState('list'); const [rule,setRule]=useState(null); const [query,setQuery]=useState(''); const [dragging,setDragging]=useState(false)
  const [title,description]=HEADS[view]
  // A file let go anywhere is never opened by the browser in place of the app. Only importing takes it.
  const drag={onDragOver:e=>{e.preventDefault();setDragging(view==='import')},onDragLeave:e=>{if(!e.currentTarget.contains(e.relatedTarget))setDragging(false)},onDrop:e=>{e.preventDefault();setDragging(false);if(view==='import')dropTo.current?.(e.dataTransfer.files[0])}}
  const back=()=>{setView('list');setRule(null)}
  return <div className="modal-backdrop" onMouseDown={onClose} {...drag}><div ref={dialog} className="modal import-modal rules-modal" role="dialog" aria-modal="true" aria-labelledby="rules-title" onMouseDown={e=>e.stopPropagation()}>
    <div className="modal-head"><div><h2 id="rules-title">{title}</h2><p className="section-description">{description}</p></div><button type="button" className="icon-button" aria-label="Close" onClick={onClose}><X size={20}/></button></div>
    {view==='list'?<RuleList query={query} setQuery={setQuery} onEdit={r=>{setRule(r);setView(r?'edit':'add')}} onImport={()=>setView('import')}/>
      :view==='import'?<RulesImport dialog={dialog} dropTo={dropTo} dragging={dragging} onDone={back}/>
      :<RuleForm key={rule?.id??'new'} rule={rule} onDone={back}/>}
  </div></div>
}
