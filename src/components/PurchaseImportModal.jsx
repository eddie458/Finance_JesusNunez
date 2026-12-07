import { useEffect, useRef, useState } from 'react'
import { CircleCheck, FileUp, TriangleAlert, X } from 'lucide-react'
import { useQueryClient } from '@tanstack/react-query'
import { importPurchases } from '../api/purchases'
import { LARGEST_PURCHASE_FILE, readPurchaseFile } from '../lib/purchaseFile'
import { shortDate } from '../lib/dates'
import { plainMoney } from '../lib/money'
import { fold, mainItem } from '../lib/purchases'
import { useEscape } from './ui'

const LISTED = 50 // rows a list shows before Show all
const count = (n, one, many=`${one}s`) => `${n.toLocaleString('en-US')} ${n===1?one:many}`

// A problem names the entry the way the file shows it, since the file is where it gets fixed.
function entryLabel(entry, number) {
  const e=entry&&typeof entry==='object'&&!Array.isArray(entry)?entry:{}; const text=value=>typeof value==='string'||typeof value==='number'?String(value).trim():''
  return [`Entry ${number}`,text(e.store),text(e.date),text(e.order_ref)].filter(Boolean).join(' · ')
}

const chargeText = (pay, currency) => [shortDate(pay.occurred_on),pay.merchant||'Expense',pay.account_name,plainMoney(pay.amount_cents,currency)].filter(Boolean).join(' · ')
const linkCount = plan => [...plan.additions,...plan.links].reduce((sum,a)=>sum+a.payments.length,0)
const shareCount = plan => plan.additions.reduce((sum,a)=>sum+a.purchase.items.reduce((n,i)=>n+(i.shares?.length??0),0),0)+plan.links.reduce((sum,l)=>sum+(l.shares?.length??0),0)
// "Tote bag for Mom · $250.00 · paid back by Brother". A share of nothing is a gift.
function shareLine(item, s, currency) {
  const share=s.amount_cents, paid=s.paid_cents, payer=!paid?'':s.paid_by===null?', no one named':fold(s.paid_by)!==fold(s.person)?` by ${s.paid_by}`:''
  return `${item} for ${s.person} · ${share?plainMoney(share,currency):'a gift'}${!share?'':paid>=share?` · paid back${payer}`:paid?` · ${plainMoney(paid,currency)} paid back${payer}`:' · not paid back'}`
}

function finished({ purchases_added, items_added, links_added, purchases_linked, charges_added, categories_added, people_added, shares_added }) {
  const parts=[]
  if (purchases_added) parts.push(`Added ${count(purchases_added,'purchase')} with ${count(items_added,'item')}.`)
  if (links_added) parts.push(`Linked ${count(links_added,'charge')} from your ledger${purchases_linked?`, including ${count(purchases_linked,'purchase')} already in Fluent`:''}.`)
  if (charges_added) parts.push(`Added ${count(charges_added,'history entry','history entries')} for orders your statements don’t cover.`)
  if (categories_added) parts.push(`Created ${count(categories_added,'category','categories')}.`)
  if (shares_added) parts.push(`Noted who items were for in ${count(shares_added,'share')}${people_added?`, adding ${count(people_added,'person','people')} to your list`:''}.`)
  return parts.join(' ')||'Nothing changed.'
}

function Section({ title, items, children }) {
  const [all,setAll]=useState(false)
  return <section className="import-section"><h3>{title}</h3><ul className="import-list">{(all?items:items.slice(0,LISTED)).map(children)}</ul>{!all&&items.length>LISTED&&<button type="button" className="text-link import-more" onClick={()=>setAll(true)}>Show all {items.length.toLocaleString('en-US')}</button>}</section>
}

const StoreChip = ({ store }) => <span className="chip store-chip" aria-hidden="true">{store.trim().charAt(0).toUpperCase()}</span>
const purchaseName = (name, count) => `${name??'Purchase'}${count>1?` + ${count-1} more`:''}`

const Addition = ({ addition:a, currency }) => <li className="import-item">
  <StoreChip store={a.purchase.store}/>
  <span className="import-item-text"><span className="row-title">{purchaseName(mainItem(a.purchase)?.name,a.purchase.items.length)}</span><span className="row-meta">{a.purchase.store} · {shortDate(a.purchase.ordered_on)}{a.purchase.order_ref?` · ${a.purchase.order_ref}`:''}</span></span>
  <span className="money">{plainMoney(a.purchase.total_cents,currency)}</span>
  {a.payments.map(pay=><p key={pay.transaction_id} className="import-charge">Paid by {chargeText(pay,currency)}</p>)}
  {a.history_charge&&<p className="import-charge">Adds a history entry: {a.history_charge.merchant}{a.history_charge.category?` · ${a.history_charge.category}`:''} · {plainMoney(a.history_charge.amount_cents,currency)}</p>}
  {a.purchase.items.flatMap((i,k)=>(i.shares??[]).map((s,n)=><p key={`share-${k}-${n}`} className="import-charge">{shareLine(i.name,s,currency)}</p>))}
</li>

const LinkedPurchase = ({ link:l, currency }) => <li className="import-item">
  <StoreChip store={l.purchase.store}/>
  <span className="import-item-text"><span className="row-title">{purchaseName(l.purchase.items[0]?.name,l.purchase.item_count)}</span><span className="row-meta">{l.purchase.store} · {shortDate(l.purchase.ordered_on)}{l.purchase.order_ref?` · ${l.purchase.order_ref}`:''}</span></span>
  <span className="money">{plainMoney(l.purchase.total_cents,currency)}</span>
  {l.payments.map(pay=><p key={pay.transaction_id} className="import-charge">Paid by {chargeText(pay,currency)}</p>)}
  {(l.shares??[]).map((s,n)=><p key={`share-${n}`} className="import-charge">{shareLine(s.item,s,currency)}</p>)}
</li>

// Two steps on purpose: the file is checked and every purchase shown first, and nothing is saved until Import.
export function PurchaseImportModal({ currency, onClose }) {
  useEscape(onClose)
  const queryClient=useQueryClient(); const picker=useRef(null); const dialog=useRef(null); const action=useRef(null)
  const [step,setStep]=useState('pick'); const [file,setFile]=useState(null); const [plan,setPlan]=useState(null); const [result,setResult]=useState(null)
  const [error,setError]=useState(''); const [notice,setNotice]=useState(''); const [dragging,setDragging]=useState(false)
  const busy=step==='checking'||step==='saving'; const links=plan?linkCount(plan):0; const shares=plan?shareCount(plan):0; const changes=plan?plan.additions.length+plan.links.length:0
  // A result starts at its summary, with the main button ready for the keyboard. Plain autofocus would scroll down to that button.
  useEffect(()=>{if(step!=='review'&&step!=='done')return;dialog.current.scrollTop=0;action.current?.focus({preventScroll:true})},[step,plan])

  async function check(picked) {
    if (!picked||busy) return
    setError(''); setNotice(''); setPlan(null); setFile(null)
    if (!/\.json$/i.test(picked.name)&&picked.type!=='application/json') { setStep('pick'); setError('Choose a JSON purchases file.'); return }
    if (picked.size>LARGEST_PURCHASE_FILE) { setStep('pick'); setError('This file is too big to import at once. Split it into smaller files.'); return }
    setStep('checking')
    try { const entries=readPurchaseFile(await picked.text(),{currency}); const checked=await importPurchases(entries); setFile({name:picked.name,entries}); setPlan(checked); setStep('review') }
    catch (err) { setError(err.message); setStep('pick') }
  }
  async function save() {
    setStep('saving'); setError(''); setNotice('')
    try {
      const saved=await importPurchases(file.entries,plan.fingerprint)
      if (typeof saved?.purchases_added!=='number') throw new Error('The import didn’t finish. Choose the file again to see what still needs importing.')
      setResult(saved); setStep('done')
      for (const key of ['purchases','transactions','insights','categories']) queryClient.invalidateQueries({queryKey:[key]})
    } catch (err) {
      // Something changed after the check, so check again and show what importing would do now.
      if (err.status===409) { try { setPlan(await importPurchases(file.entries)); setNotice('Your purchases or transactions changed while you were reviewing, so the file was checked again. Look it over, then import.') } catch (again) { setError(again.message) } }
      else setError(err.message)
      setStep('review')
    }
  }
  // The whole screen takes the drop, so a file let go anywhere is never opened by the browser in place of the app.
  const drag={onDragOver:e=>{e.preventDefault();setDragging(true)},onDragLeave:e=>{if(!e.currentTarget.contains(e.relatedTarget))setDragging(false)},onDrop:e=>{e.preventDefault();setDragging(false);check(e.dataTransfer.files[0])}}
  const status=step==='checking'?'Checking the file…':step==='review'&&plan?`${plan.additions.length} to add, ${links} charges to link, ${plan.skipped} already in Fluent${shares?`, ${count(shares,'share')} saying who items were for`:''}${plan.error_count?`, ${count(plan.error_count,'problem')} to fix`:''}.`:step==='done'&&result?finished(result):''

  return <div className="modal-backdrop" onMouseDown={onClose} {...drag}><div ref={dialog} className="modal import-modal" role="dialog" aria-modal="true" aria-labelledby="purchase-import-title" onMouseDown={e=>e.stopPropagation()}>
    <div className="modal-head"><div><h2 id="purchase-import-title">Import purchases</h2><p className="section-description">{file?`${file.name} · ${count(plan.entries,'purchase')}`:'Add the orders you exported from your stores. You’ll see every purchase, and the charge that paid for it, before anything is saved.'}</p></div><button type="button" className="icon-button" aria-label="Close" onClick={onClose}><X size={20}/></button></div>
    <input ref={picker} type="file" accept=".json,application/json" hidden onChange={e=>{const picked=e.target.files[0];e.target.value='';check(picked)}}/>
    <p className="sr-only" role="status">{status}</p>
    {step==='pick'||step==='checking'?<>
      <button type="button" className={`drop-zone${dragging?' is-dragging':''}`} disabled={busy} autoFocus onClick={()=>picker.current.click()}>
        <FileUp size={30} strokeWidth={2} aria-hidden="true"/><strong>{busy?'Checking your file…':'Choose a purchases file'}</strong><small>{busy?'Nothing is saved yet.':'or drop it here'}</small>
      </button>
      <ul className="import-rules">
        <li>Each purchase lists its items and the charge that paid for it. Fluent links it to that expense in your ledger, so it never counts twice.</li>
        <li>Import your bank history first, so the charges are there to link. A charge it can’t find yet gets linked when you import the file again.</li>
        <li>An item can say who you bought it for and what they paid you back. Paybacks lower what the purchase cost you in Insights.</li>
        <li>Purchases already in Fluent are skipped. Importing only adds charges and people to them, never changes or deletes them.</li>
      </ul>
    </>:step==='done'?<div className="import-done">
      <span className="done-mark"><CircleCheck size={32} strokeWidth={2.2} aria-hidden="true"/></span><h3>Import finished</h3><p>{finished(result)}</p>
    </div>:<>
      <div className="import-stats"><p className="import-stat add"><strong>{plan.additions.length.toLocaleString('en-US')}</strong><span>to add</span></p><p className="import-stat update"><strong>{links.toLocaleString('en-US')}</strong><span>charges to link</span></p><p className="import-stat"><strong>{plan.skipped.toLocaleString('en-US')}</strong><span>already in Fluent</span></p></div>
      {notice&&<p className="form-help">{notice}</p>}
      {plan.error_count>0&&<section className="import-problems">
        <h3><TriangleAlert size={18} strokeWidth={2.4} aria-hidden="true"/>{plan.error_count===1?'Fix this in the file first':`Fix these ${count(plan.error_count,'problem')} in the file first`}</h3>
        <ul>{plan.errors.map(p=><li key={p.entry}><strong>{entryLabel(file.entries[p.entry-1],p.entry)}</strong>{p.message}</li>)}</ul>
        {plan.error_count>plan.errors.length&&<p>And {count(plan.error_count-plan.errors.length,'more problem')}.</p>}
        <p>Nothing has been saved. Fix the file, then choose it again.</p>
      </section>}
      {!plan.error_count&&plan.unlinked.length>0&&<section className="import-warnings">
        <h3><TriangleAlert size={18} strokeWidth={2.4} aria-hidden="true"/>{plan.unlinked.length===1?'1 thing it can’t do yet':`${plan.unlinked.length.toLocaleString('en-US')} things it can’t do yet`}</h3>
        <WarningList items={plan.unlinked} entries={file.entries}/>
        <p>Everything else still imports. Link charges, or say who items were for, on the Purchases page later. Or import this file again once the charges are in your ledger.</p>
      </section>}
      {plan.additions.length>0&&<Section title="New purchases" items={plan.additions}>{a=><Addition key={a.entry} addition={a} currency={currency}/>}</Section>}
      {plan.links.length>0&&<Section title="Purchases already in Fluent" items={plan.links}>{l=><LinkedPurchase key={l.entry} link={l} currency={currency}/>}</Section>}
      {plan.new_categories.length>0&&<p className="form-help">Importing also creates {count(plan.new_categories.length,'category','categories')} for the history entries: {plan.new_categories.join(', ')}.</p>}
      {plan.new_people.length>0&&<p className="form-help">It adds {count(plan.new_people.length,'person','people')} to your list of who you buy for: {plan.new_people.join(', ')}.</p>}
      {!changes&&!plan.error_count&&<p className="import-same"><CircleCheck size={20} strokeWidth={2.2} aria-hidden="true"/>Every purchase in this file is already in Fluent.</p>}
    </>}
    {error&&<p className="error">{error}</p>}
    {step!=='pick'&&step!=='checking'&&<div className="form-actions">
      {step==='done'?<button ref={action} type="button" className="button" onClick={onClose}>Done</button>:<>
        <button type="button" className="button secondary" disabled={busy} onClick={()=>picker.current.click()}>Choose another file</button>
        {changes>0&&!plan.error_count?<button ref={action} type="button" className="button" disabled={busy} onClick={save}>{step==='saving'?'Importing…':plan.additions.length?`Import ${count(plan.additions.length,'purchase')}`:links?`Link ${count(links,'charge')}`:`Add ${count(shares,'share')}`}</button>:<button ref={action} type="button" className="button" onClick={onClose}>Close</button>}
      </>}
    </div>}
  </div></div>
}

function WarningList({ items, entries }) {
  const [all,setAll]=useState(false)
  return <><ul>{(all?items:items.slice(0,LISTED)).map((w,i)=><li key={i}><strong>{entryLabel(entries[w.entry-1],w.entry)}</strong>{w.message}</li>)}</ul>{!all&&items.length>LISTED&&<button type="button" className="text-link import-more" onClick={()=>setAll(true)}>Show all {items.length.toLocaleString('en-US')}</button>}</>
}
