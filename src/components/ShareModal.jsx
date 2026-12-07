import { useMemo, useState } from 'react'
import { Trash2, X } from 'lucide-react'
import { useQueryClient } from '@tanstack/react-query'
import { addPerson, addShare, deleteShare, saveShare, useIncomeOptions, usePeople } from '../api/purchases'
import { parseToCents, plainMoney } from '../lib/money'
import { shiftDay, shortDate } from '../lib/dates'
import { fold, paybackCandidates } from '../lib/purchases'
import { useEscape } from './ui'

const BEFORE = 30, AFTER = 120 // days around a purchase to look for the income a payback came in
const CHOICES = 30 // income the list offers at once
const amountText = cents => (Number(cents)/100).toFixed(2)
const shareLeft = (item, share) => Math.max(0,Number(item?.total_cents??0)-(item?.shares??[]).filter(s=>s.id!==share?.id).reduce((sum,s)=>sum+Number(s.share_cents),0))
// The one who paid back starts as the one it was for. 'same' keeps it that way when "Bought for" changes.
const firstPayer = share => !share||(share.paid_by_id==null&&!Number(share.paid_cents))||String(share.paid_by_id)===String(share.person_id)?'same':share.paid_by_id==null?'':String(share.paid_by_id)

// Says who an item was bought for, their part of what it cost, and what they've paid back. "paying" opens a share
// with all of it paid back, to record the money coming in.
export function ShareModal({ purchase:p, share, paying=false, currency, onClose }) {
  useEscape(onClose)
  const qc=useQueryClient(); const {data:people=[]}=usePeople(); const money=cents=>plainMoney(cents,currency)
  const items=p.items??[]; const editing=Boolean(share)
  const [itemId,setItemId]=useState(String(share?.item_id??(items.find(i=>!(i.shares??[]).length)??items[0])?.id??''))
  const item=items.find(i=>String(i.id)===itemId)
  const [person,setPerson]=useState(share?String(share.person_id):''); const [name,setName]=useState('')
  const [amount,setAmount]=useState(share?amountText(share.share_cents):amountText(shareLeft(item,null)))
  const [paid,setPaid]=useState(share?amountText(paying?share.share_cents:share.paid_cents):'')
  const [paidBy,setPaidBy]=useState(firstPayer(share)); const [income,setIncome]=useState(share?.payback_transaction_id?String(share.payback_transaction_id):'')
  const [note,setNote]=useState(share?.note??''); const [busy,setBusy]=useState(false); const [error,setError]=useState('')
  // Someone new is typed in. With nobody on the list yet, that's the only choice.
  const isNew=person==='new'||(!person&&!people.length)
  const paidCents=paid.trim()===''?0:parseToCents(paid); const paysBack=paidCents!==null&&paidCents>0
  const forName=isNew?name.trim():people.find(pe=>String(pe.id)===person)?.name
  const {data:incomeRows}=useIncomeOptions(shiftDay(p.ordered_on,-BEFORE),shiftDay(p.ordered_on,AFTER),paysBack)
  const incomeOptions=useMemo(()=>{
    const options=(Array.isArray(incomeRows)?paybackCandidates(incomeRows,share,paidCents??0,p.ordered_on):[]).slice(0,CHOICES).map(t=>({value:String(t.id),label:`${shortDate(t.occurred_on)} · ${t.merchant||t.note||'Income'} · ${t.to_account_name||'No account'} · ${money(t.amount_cents)}${t.left<Number(t.amount_cents)?` (${money(t.left)} free)`:''}${t.exact?' · same amount':''}`}))
    const linked=share?.payback_transaction_id&&String(share.payback_transaction_id)
    if (linked&&!options.some(o=>o.value===linked)) options.unshift({value:linked,label:`${share.payback_date?`${shortDate(share.payback_date)} · `:''}${share.payback_merchant||'Income'} · ${money(share.payback_transaction_cents)}`})
    return options
  },[incomeRows,share,paidCents,p.ordered_on,currency])
  const refresh=()=>Promise.all(['purchases','transactions','insights'].map(key=>qc.invalidateQueries({queryKey:[key]})))
  function pickItem(id) { setItemId(id); if (!editing) setAmount(amountText(shareLeft(items.find(i=>String(i.id)===id),null))) }

  async function submit(e) {
    e.preventDefault(); setError('')
    const shareCents=parseToCents(amount)
    if (!item) return setError('Choose the item it was for.')
    if (!isNew&&!person) return setError('Choose who it was for.')
    if (isNew&&!name.trim()) return setError('Enter the name of who it was for.')
    if (shareCents===null||shareCents<0) return setError('Enter their share as an amount of zero or more, like 250.00.')
    if (paidCents===null||paidCents<0) return setError('Enter what they paid back as an amount of zero or more, or leave it empty.')
    if (paidCents>shareCents) return setError('They can’t have paid back more than their share.')
    if (shareCents>shareLeft(item,share)) return setError(`With the other people on this item, that’s more than it cost. At most ${money(shareLeft(item,share))} is left.`)
    setBusy(true)
    try {
      let personId=person
      if (isNew) {
        const known=people.find(pe=>fold(pe.name)===fold(name))
        personId=String(known?known.id:(await addPerson(name.trim())).id); setPerson(personId); setName('')
        if (!known) await qc.invalidateQueries({queryKey:['purchases','people']})
      }
      const payer=paysBack?(paidBy==='same'?personId:paidBy):''
      const body={person_id:Number(personId),share_cents:shareCents,paid_cents:paidCents,paid_by_id:payer?Number(payer):null,payback_transaction_id:paysBack&&income?Number(income):null,note:note.trim()||null}
      if (editing) await saveShare(share.id,body); else await addShare(p.id,item.id,body)
      await refresh(); onClose()
    } catch (err) { setError(err.message) } finally { setBusy(false) }
  }
  async function remove() {
    if (!confirm(`Take ${share.person_name} off ${item?.name??'this item'}? ${Number(share.paid_cents)?'What they paid back is taken off too, and the purchase counts as all yours again.':'The purchase counts as all yours again.'}`)) return
    setBusy(true); setError('')
    try { await deleteShare(share.id); await refresh(); onClose() } catch (err) { setError(err.message) } finally { setBusy(false) }
  }

  const title=paying?'Mark as paid back':editing?'Who it was for':'Bought for someone else'
  const payers=[{value:'same',label:forName||'The one it was for'},...people.filter(pe=>String(pe.id)!==person).map(pe=>({value:String(pe.id),label:pe.name})),{value:'',label:'No one named'}]
  return <div className="modal-backdrop" onMouseDown={onClose}><form className="modal share-modal" role="dialog" aria-modal="true" aria-labelledby="share-title" onSubmit={submit} onMouseDown={e=>e.stopPropagation()}>
    <div className="modal-head"><div><h2 id="share-title">{title}</h2><p className="section-description">{[editing||items.length===1?item?.name:null,p.store,shortDate(p.ordered_on)].filter(Boolean).join(' · ')}</p></div><button type="button" className="icon-button" aria-label="Close" onClick={onClose}><X size={20}/></button></div>
    <div className="form-grid">
      {!editing&&items.length>1&&<div className="field wide"><label htmlFor="share-item">Item</label><select id="share-item" value={itemId} onChange={e=>pickItem(e.target.value)}>{items.map(i=><option key={i.id} value={String(i.id)}>{i.name} · {money(i.total_cents)}</option>)}</select></div>}
      <div className="field"><label htmlFor="share-person">Bought for</label><select id="share-person" value={isNew?'new':person} onChange={e=>setPerson(e.target.value)} autoFocus={!paying}>{!people.length?null:<option value="" disabled>Choose someone</option>}{people.map(pe=><option key={pe.id} value={String(pe.id)}>{pe.name}</option>)}<option value="new">Someone new…</option></select></div>
      {isNew&&<div className="field"><label htmlFor="share-name">Their name</label><input id="share-name" value={name} onChange={e=>setName(e.target.value)} maxLength={60} placeholder="Mom, Neighbor…" autoComplete="off" required/></div>}
      <div className="field"><label htmlFor="share-amount">Their share</label><input id="share-amount" value={amount} onChange={e=>setAmount(e.target.value)} inputMode="decimal" placeholder="0.00" required/><span className="field-help">Of {money(item?.total_cents??0)}. Enter 0 for a gift.</span></div>
      <div className="field"><div className="field-label-row"><label htmlFor="share-paid">Paid back</label><button type="button" className="text-link field-action" onClick={()=>setPaid(amount)}>All of it</button></div><input id="share-paid" value={paid} onChange={e=>setPaid(e.target.value)} inputMode="decimal" placeholder="0.00" autoFocus={paying}/></div>
      {paysBack&&<>
        <div className="field"><label htmlFor="share-payer">Paid back by</label><select id="share-payer" value={paidBy===person?'same':paidBy} onChange={e=>setPaidBy(e.target.value)}>{payers.map(o=><option key={o.value} value={o.value}>{o.label}</option>)}</select></div>
        <div className="field wide"><label htmlFor="share-income">The money came in as</label><select id="share-income" value={income} onChange={e=>setIncome(e.target.value)}><option value="">Cash, or money outside your accounts</option>{incomeOptions.map(o=><option key={o.value} value={o.value}>{o.label}</option>)}</select><span className="field-help">If it came into one of your accounts, choose that income so it isn’t counted as income too. The list shows income from {shortDate(shiftDay(p.ordered_on,-BEFORE))} to {shortDate(shiftDay(p.ordered_on,AFTER))}.</span></div>
      </>}
      <div className="field wide"><label htmlFor="share-note">Note</label><input id="share-note" value={note} onChange={e=>setNote(e.target.value)} maxLength={255} placeholder="Optional"/></div>
    </div>
    <p className="form-help">What they paid back lowers what this purchase cost you in Insights. Your Purchases totals still show the whole price.</p>
    {error&&<p className="error">{error}</p>}
    <div className="form-actions">
      {editing&&<button type="button" className="text-link danger-link delete-action" disabled={busy} onClick={remove}><Trash2 size={15} aria-hidden="true"/>Take off this item</button>}
      <button type="button" className="button secondary" onClick={onClose}>Cancel</button>
      <button type="submit" className="button" disabled={busy}>{busy?'Saving…':paying?'Mark as paid':'Save'}</button>
    </div>
  </form></div>
}
