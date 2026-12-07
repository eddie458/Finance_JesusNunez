import { useEffect, useMemo, useRef, useState } from 'react'
import { Paperclip, Plus, Trash2, TriangleAlert, X } from 'lucide-react'
import { useQueryClient } from '@tanstack/react-query'
import { createPurchase, savePurchase, useChargeOptions, usePurchases } from '../api/purchases'
import { attachFile } from '../api/attachments'
import { useAccounts } from '../api/accounts'
import { parseToCents, plainMoney } from '../lib/money'
import { shiftDay, shortDate } from '../lib/dates'
import { ITEM_STATUS_LABELS, STATUS_LABELS, cardAccounts, chargeCandidates, purchaseStores } from '../lib/purchases'
import { blankItem, itemsTotal, lookalike, purchaseBody, removedItems, startForm, totalText, usualChannel } from '../lib/purchaseForm'
import { ACCEPTED_FILES, LARGEST_ATTACHMENT } from '../lib/attachments'
import { useEscape } from './ui'

const NEARBY = 10 // days either side of the purchase to look for the charge that paid for it
const CHOICES = 8 // charges the list offers
const DAY = /^\d{4}-\d{2}-\d{2}$/
const CHANNELS = [['online','Online'],['in_store','In a store']]

// Adds a purchase by hand, or changes one: the store, the day, what was in it and what it all cost. A new one can say
// which expense paid for it and bring its receipt along. Opened from a charge, it's what that charge bought.
export function PurchaseModal({ purchase, charge, currency, onClose, onSaved }) {
  useEscape(onClose)
  const qc=useQueryClient(); const {data:purchases}=usePurchases(); const {data:accounts}=useAccounts(); const money=cents=>plainMoney(cents,currency)
  const all=useMemo(()=>Array.isArray(purchases)?purchases:[],[purchases]); const stores=useMemo(()=>purchaseStores(all),[all])
  const editing=Boolean(purchase)
  const [form,setForm]=useState(()=>startForm(purchase,charge)); const [channelChosen,setChannelChosen]=useState(editing)
  const [moreOpen]=useState(()=>Boolean(purchase?.seller||purchase?.card_last4||purchase?.tax_cents!=null||Number(purchase?.refunded_cents||0)>0))
  const [paidBy,setPaidBy]=useState(''); const [files,setFiles]=useState([]); const picker=useRef(null)
  const [busy,setBusy]=useState(false); const [error,setError]=useState(''); const [saved,setSaved]=useState(null)
  const change=changes=>{setForm(f=>({...f,...changes}));setError('')}
  const changeItem=(key,changes)=>{setForm(f=>({...f,items:f.items.map(i=>i.key===key?{...i,...changes}:i)}));setError('')}
  // Until you pick one, a store you've bought from before brings the way you usually buy there.
  useEffect(()=>{ if (channelChosen) return; const usual=usualChannel(all,form.store); if (usual&&usual!==form.channel) setForm(f=>({...f,channel:usual})) },[all,form.store,form.channel,channelChosen])

  const checked=useMemo(()=>purchaseBody(form),[form]); const body=checked.body; const total=body?.total_cents??null
  const computed=itemsTotal(form); const typedCents=form.totalTyped?parseToCents(form.total):null
  const offered=form.totalTyped&&computed!==null&&computed>=0&&typedCents!==computed
  const twin=useMemo(()=>lookalike(all,body,purchase?.id),[all,body,purchase])

  // A new purchase can be linked to an expense around its day: the same amount first, then the order card's account.
  const dated=DAY.test(form.ordered_on); const from=dated?shiftDay(form.ordered_on,-NEARBY):'', to=dated?shiftDay(form.ordered_on,NEARBY):''
  const choosing=!editing&&!charge
  const {data:expenses,isLoading:looking}=useChargeOptions(from,to,choosing&&dated)
  const card=/^\d{4}$/.test(form.card_last4.trim())?form.card_last4.trim():null
  const choices=useMemo(()=>!choosing||!dated||!Array.isArray(expenses)?[]:chargeCandidates(expenses,{ordered_on:form.ordered_on,total_cents:total??0,refunded_cents:0,status:'completed',payments:[],card_last4:card},cardAccounts(accounts??[],card,form.ordered_on)).slice(0,CHOICES),[choosing,dated,expenses,form.ordered_on,total,card,accounts])
  useEffect(()=>{ if (paidBy&&!choices.some(t=>String(t.id)===paidBy)) setPaidBy('') },[choices,paidBy])
  const chargeLeft=charge?Math.max(0,Number(charge.amount_cents)-Number(charge.purchase_linked_cents||0)):0
  const chargeText=t=>`${shortDate(t.occurred_on)} · ${t.merchant||t.category_name||'Expense'} · ${Number(t.is_historical)?'History':t.from_account_name||'No account'} · ${money(t.amount_cents)}${t.left!==Number(t.amount_cents)?` (${money(t.left)} left)`:''}${t.exact?' · same amount':''}`

  function pickFiles(list) {
    const large=list.filter(f=>f.size>LARGEST_ATTACHMENT)
    setFiles(now=>[...now,...list.filter(f=>f.size<=LARGEST_ATTACHMENT)])
    setError(large.length?`${large.map(f=>f.name).join(', ')} ${large.length===1?'is':'are'} larger than 10 MB.`:'')
  }

  async function submit(e) {
    e.preventDefault(); if (busy||saved) return
    if (checked.error) return setError(checked.error)
    const gone=editing?removedItems(form,purchase).filter(i=>i.shares||i.photos):[]
    if (gone.length&&!confirm(`Taking out ${gone.map(i=>i.name).join(', ')} also deletes who ${gone.length===1?'it was':'they were'} bought for and ${gone.length===1?'its':'their'} photos. This cannot be undone.`)) return
    setBusy(true); setError('')
    try {
      const done=editing?await savePurchase(purchase.id,body):await createPurchase({...body,transaction_id:charge?Number(charge.id):paidBy?Number(paidBy):null})
      const problems=[]
      for (const file of files) { try { await attachFile({purchase_id:done.id},file) } catch (err) { problems.push(`${file.name}: ${err.message}`); if (err.status===401) break } }
      await Promise.all(['purchases','transactions','insights'].map(key=>qc.invalidateQueries({queryKey:[key]})))
      onSaved?.(done)
      if (problems.length) setSaved({problems}); else onClose()
    } catch (err) { setError(err.message) } finally { setBusy(false) }
  }

  const intro=charge?`What ${charge.merchant||'this expense'} bought on ${shortDate(charge.occurred_on)}.`:editing?'Its charges, receipts and who it was for stay as they are.':'A store order or a receipt, and what was in it.'
  const totalHelp=!form.totalTyped?'The items, plus shipping, less the discount. Type over it if the receipt says otherwise.':offered?`The items${form.shipping.trim()||form.discount.trim()?', shipping and discount':''} come to ${money(computed)}.`:'What the receipt or order says it cost.'
  return <div className="modal-backdrop" onMouseDown={onClose}><form className="modal purchase-modal" role="dialog" aria-modal="true" aria-labelledby="purchase-form-title" onSubmit={submit} onMouseDown={e=>e.stopPropagation()} noValidate>
    <div className="modal-head"><div><h2 id="purchase-form-title">{editing?'Edit purchase':'Add a purchase'}</h2><p className="section-description">{intro}</p></div><button type="button" className="icon-button" aria-label="Close" onClick={onClose}><X size={20}/></button></div>
    <fieldset className="purchase-fields" disabled={Boolean(saved)}>
      <div className="form-grid">
        <div className="field"><label htmlFor="purchase-store">Store</label><input id="purchase-store" value={form.store} onChange={e=>change({store:e.target.value})} list="purchase-stores" maxLength={80} autoComplete="off" placeholder="Amazon, Walmart…" autoFocus={!editing&&!charge}/><datalist id="purchase-stores">{stores.map(s=><option key={s.key} value={s.name}/>)}</datalist></div>
        <div className="field"><label htmlFor="purchase-date">Date</label><input id="purchase-date" type="date" value={form.ordered_on} onChange={e=>change({ordered_on:e.target.value})}/></div>
        <div className="field wide"><span className="field-label" id="purchase-channel">Bought</span><div className="segmented" role="radiogroup" aria-labelledby="purchase-channel">{CHANNELS.map(([value,label])=><button key={value} type="button" role="radio" aria-checked={form.channel===value} onClick={()=>{setChannelChosen(true);change({channel:value})}}>{label}</button>)}</div></div>
        <div className="field"><label htmlFor="purchase-order">{form.channel==='online'?'Order number':'Ticket number'}</label><input id="purchase-order" value={form.order_ref} onChange={e=>change({order_ref:e.target.value})} maxLength={80} autoComplete="off" placeholder="Optional"/></div>
        <div className="field"><label htmlFor="purchase-status">Status</label><select id="purchase-status" value={form.status} onChange={e=>change({status:e.target.value})}>{Object.entries(STATUS_LABELS).map(([value,label])=><option key={value} value={value}>{label}</option>)}</select></div>
      </div>
      <section className="item-editor" aria-labelledby="purchase-items-title">
        <h3 id="purchase-items-title">Items</h3>
        <div className="item-row item-row-head" aria-hidden="true"><span>What it was</span><span>Qty</span><span>Amount</span><span>Status</span><span/></div>
        <ul className="item-rows">{form.items.map((i,n)=><li key={i.key} className="item-row">
          <input className="item-name" value={i.name} onChange={e=>changeItem(i.key,{name:e.target.value})} maxLength={255} autoComplete="off" placeholder="What it was" aria-label={`Item ${n+1}: what it was`} autoFocus={Boolean(charge)&&n===0}/>
          <input className="num" value={i.quantity} onChange={e=>changeItem(i.key,{quantity:e.target.value})} inputMode="decimal" autoComplete="off" aria-label={`Item ${n+1}: how many`}/>
          <input className="num" value={i.amount} onChange={e=>changeItem(i.key,{amount:e.target.value})} inputMode="decimal" autoComplete="off" placeholder="0.00" aria-label={`Item ${n+1}: amount for all of them`}/>
          <select className="item-status" value={i.status} onChange={e=>changeItem(i.key,{status:e.target.value})} aria-label={`Item ${n+1}: status`}>{Object.entries(ITEM_STATUS_LABELS).map(([value,label])=><option key={value} value={value}>{label}</option>)}</select>
          <button type="button" className="icon-button item-remove" title="Take out this item" aria-label={`Take out item ${n+1}`} disabled={form.items.length===1} onClick={()=>setForm(f=>({...f,items:f.items.filter(x=>x.key!==i.key)}))}><Trash2 size={15}/></button>
          {(i.shares>0||i.photos>0)&&<span className="item-row-note">{[i.shares>0&&(i.shares===1?'Bought for someone else':`Bought for ${i.shares} people`),i.photos>0&&(i.photos===1?'1 photo':`${i.photos} photos`)].filter(Boolean).join(' · ')}</span>}
        </li>)}</ul>
        <button type="button" className="text-link item-add" onClick={()=>setForm(f=>({...f,items:[...f.items,blankItem()]}))}><Plus size={15} strokeWidth={2.4} aria-hidden="true"/>Add an item</button>
      </section>
      <div className="form-grid purchase-sums">
        <div className="field"><label htmlFor="purchase-shipping">Shipping</label><input id="purchase-shipping" value={form.shipping} onChange={e=>change({shipping:e.target.value})} inputMode="decimal" autoComplete="off" placeholder="0.00"/></div>
        <div className="field"><label htmlFor="purchase-discount">Discount</label><input id="purchase-discount" value={form.discount} onChange={e=>change({discount:e.target.value})} inputMode="decimal" autoComplete="off" placeholder="0.00"/></div>
        <div className="field wide"><div className="field-label-row"><label htmlFor="purchase-total">Total</label>{offered&&<button type="button" className="text-link field-action" onClick={()=>change({totalTyped:false})}>Use {money(computed)}</button>}</div><input id="purchase-total" value={totalText(form)} onChange={e=>change({total:e.target.value,totalTyped:true})} inputMode="decimal" autoComplete="off" placeholder="0.00"/><span className="field-help">{totalHelp}</span></div>
        <div className="field wide"><label htmlFor="purchase-note">Note</label><input id="purchase-note" value={form.note} onChange={e=>change({note:e.target.value})} maxLength={500} placeholder="Optional"/></div>
      </div>
      {!editing&&<div className="form-grid purchase-paid">
        {charge?<div className="field wide"><span className="field-label">Paid by</span><p className="paid-by">{charge.merchant||'Expense'} · {shortDate(charge.occurred_on)} · {money(chargeLeft)}{chargeLeft!==Number(charge.amount_cents)?` left of ${money(charge.amount_cents)}`:''}</p>{total!==null&&total!==chargeLeft&&<span className="field-help">{total>chargeLeft?`The charge has ${money(chargeLeft)} to give, so ${money(total-chargeLeft)} of this purchase stays unlinked.`:`The other ${money(chargeLeft-total)} of the charge stays free for another purchase.`}</span>}</div>
          :<div className="field wide"><label htmlFor="purchase-charge">Paid by</label><select id="purchase-charge" value={paidBy} onChange={e=>setPaidBy(e.target.value)}><option value="">{looking&&dated?'Looking for charges…':'No charge yet: link it later'}</option>{choices.map(t=><option key={t.id} value={String(t.id)}>{chargeText(t)}</option>)}</select><span className="field-help">{dated?`Expenses from ${shortDate(from)} to ${shortDate(to)} with money not yet linked to a purchase, the same amount first.`:'Enter the day to see the charges around it.'}</span></div>}
        <div className="field wide"><span className="field-label">Receipt</span>
          {files.length>0&&<ul className="chosen-files">{files.map((f,n)=><li key={`${f.name}-${n}`}><Paperclip size={14} aria-hidden="true"/><span>{f.name}</span><button type="button" className="icon-button" aria-label={`Don’t attach ${f.name}`} onClick={()=>setFiles(now=>now.filter((_,k)=>k!==n))}><X size={14}/></button></li>)}</ul>}
          <input ref={picker} type="file" accept={ACCEPTED_FILES} multiple hidden onChange={e=>{const list=[...e.target.files];e.target.value='';pickFiles(list)}}/>
          <button type="button" className="text-link file-add" onClick={()=>picker.current.click()}><Paperclip size={15} strokeWidth={2.2} aria-hidden="true"/>{files.length?'Add another file':form.channel==='in_store'?'Add a photo of the receipt':'Add the receipt or invoice'}</button>
        </div>
      </div>}
      <details className="more-details purchase-more" open={moreOpen}><summary>More details</summary><small>The seller, the card it was paid with, the tax in the total, and what was refunded.</small><div className="form-grid">
        <div className="field"><label htmlFor="purchase-seller">Seller</label><input id="purchase-seller" value={form.seller} onChange={e=>change({seller:e.target.value})} maxLength={120} autoComplete="off" placeholder="Optional"/></div>
        <div className="field"><label htmlFor="purchase-card">Card ending</label><input id="purchase-card" value={form.card_last4} onChange={e=>change({card_last4:e.target.value.replace(/\D/g,'').slice(0,4)})} inputMode="numeric" autoComplete="off" placeholder="1234"/></div>
        <div className="field"><label htmlFor="purchase-tax">Tax in the total</label><input id="purchase-tax" value={form.tax} onChange={e=>change({tax:e.target.value})} inputMode="decimal" autoComplete="off" placeholder="0.00"/></div>
        <div className="field"><label htmlFor="purchase-refunded">Refunded</label><input id="purchase-refunded" value={form.refunded} onChange={e=>change({refunded:e.target.value})} inputMode="decimal" autoComplete="off" placeholder="0.00"/></div>
      </div></details>
    </fieldset>
    {twin&&!busy&&!saved&&<p className="lookalike"><TriangleAlert size={15} aria-hidden="true"/><span>{body.order_ref?`You already have order ${twin.order_ref} from ${twin.store}.`:`You already have a ${twin.store} purchase from ${shortDate(twin.ordered_on)} for ${money(twin.total_cents)}. If it’s this one, close this and change that one instead.`}</span></p>}
    {saved&&<p className="saved-note">The purchase is saved, but {saved.problems.length===1?'a file':'some files'} couldn’t be attached. {saved.problems.join(' ')} You can add {saved.problems.length===1?'it':'them'} from the purchase.</p>}
    {error&&<p className="error">{error}</p>}
    <div className="form-actions">{saved?<button type="button" className="button" onClick={onClose}>Done</button>:<><button type="button" className="button secondary" onClick={onClose}>Cancel</button><button type="submit" className="button" disabled={busy}>{busy?'Saving…':editing?'Save changes':'Add purchase'}</button></>}</div>
  </form></div>
}
