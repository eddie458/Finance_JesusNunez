import { useCallback, useEffect, useMemo, useRef, useState } from 'react'
import { Ban, ChevronDown, Clock3, ExternalLink, FolderUp, Link2, Paperclip, Pencil, Plus, Search, Trash2, TriangleAlert, Undo2, Unlink, Upload, Users, X } from 'lucide-react'
import { useQueryClient } from '@tanstack/react-query'
import { deletePurchase, linkCharge, unlinkCharge, useChargeOptions, usePeople, usePurchases } from '../api/purchases'
import { useAccounts } from '../api/accounts'
import { useMe } from '../api/auth'
import { plainMoney } from '../lib/money'
import { shiftDay, shortDate } from '../lib/dates'
import { ITEM_STATUS_LABELS, LINK_LABELS, STATUS_LABELS, cardAccounts, chargeCandidates, filterPurchases, linkState, mainItem, owedOnPurchase, ownCents, paidBackCents, peopleFor, peopleTotals, purchaseNet, purchaseStores, purchaseText, purchaseYear, purchaseYears, quantityText, sharesOf, storeYearTotals, unpaidCents } from '../lib/purchases'
import { PurchaseImportModal } from '../components/PurchaseImportModal'
import { PurchaseModal } from '../components/PurchaseModal'
import { ShareModal } from '../components/ShareModal'
import { OwedToYou } from '../components/OwedToYou'
import { FileStrip, FileThumb } from '../components/Files'
import { FolderImportModal } from '../components/FolderImportModal'
import { fileUrl, isPicture, purchasePhoto } from '../lib/attachments'
import { Amount, PillSelect } from '../components/ui'

const SHOWN = 50 // purchases the list shows before Show more
const NEARBY = 10 // days either side of a purchase to look for the charge that paid for it
const CHOICES = 8 // charges the picker offers at once
const STATUSES = [{value:'',label:'All statuses'},...Object.entries(STATUS_LABELS).map(([value,label])=>({value,label}))]
const LINKS = [{value:'',label:'All charges'},...Object.entries(LINK_LABELS).map(([value,label])=>({value,label}))]
const NO_FILTERS = { store:'', year:'', status:'', link:'', person:'', query:'' }
const STATUS_ICONS = { pending:Clock3, cancelled:Ban, returned:Undo2, refunded:Undo2 }
const count = (n, one, many=`${one}s`) => `${n.toLocaleString('en-US')} ${n===1?one:many}`
const chargePlace = t => Number(t.is_historical)?'History, no account':t.account_name||t.from_account_name||'No account'
// "For Mom · $250.00 · paid back by Brother". A share of nothing is a gift.
function shareText(s, money) {
  const share=Number(s.share_cents), paid=Number(s.paid_cents), payer=s.paid_by_id!=null&&String(s.paid_by_id)!==String(s.person_id)?` by ${s.paid_by_name}`:''
  return [`For ${s.person_name}`,share?money(share):'a gift',share>0&&(paid>=share?`paid back${payer}`:paid?`${money(share-paid)} still owed`:'not paid back yet')].filter(Boolean).join(' · ')
}
const namesText = names => names.length>2?`${names.slice(0,2).join(', ')} and ${names.length-2} more`:names.join(' and ')

function byYear(purchases) {
  const years=[]; for (const p of purchases) { const year=purchaseYear(p); const last=years.at(-1); if(last?.year===year)last.rows.push(p); else years.push({year,rows:[p]}) }
  return years
}

// A table of totals: whole amounts read faster, and each cell's title has the exact one.
function StoreTotals({ totals, store, year, currency, onPick }) {
  const whole=cents=>plainMoney(Math.round(Number(cents)/100)*100,currency).replace(/\.00$/,'')
  const cell=(key,y,cents,label)=>{ const picked=store===key&&year===y; return <button type="button" className="total-cell" aria-pressed={picked} title={`${plainMoney(cents,currency)} · ${picked?'show every purchase':`show ${label}`}`} onClick={()=>onPick(picked?'':key,picked?'':y)}>{whole(cents)}</button> }
  return <section className="tile purchase-totals" aria-labelledby="totals-title">
    <div className="tile-head"><div><h2 id="totals-title">By store and year</h2><p className="section-description">What each store cost after refunds. Choose an amount to list those purchases.</p></div></div>
    <div className="table-wrap"><table className="table totals-table">
      <thead><tr><th scope="col">Store</th>{totals.years.map(y=><th key={y} scope="col" className="num">{y}</th>)}<th scope="col" className="num">Total</th></tr></thead>
      <tbody>{totals.stores.map(row=><tr key={row.key}><th scope="row">{row.store}</th>{totals.years.map(y=><td key={y} className="num">{row.years[y]===undefined?<span className="total-none" aria-label="None">—</span>:cell(row.key,y,row.years[y],`${row.store} in ${y}`)}</td>)}<td className="num">{cell(row.key,'',row.total,`every ${row.store} purchase`)}</td></tr>)}</tbody>
      {totals.stores.length>1&&<tfoot><tr><th scope="row">All stores</th>{totals.years.map(y=><td key={y} className="num">{cell('',y,totals.byYear[y],`every purchase in ${y}`)}</td>)}<td className="num">{cell('','',totals.total,'every purchase')}</td></tr></tfoot>}
    </table></div>
  </section>
}

function ChargePicker({ purchase:p, currency, busy, onPick, onClose }) {
  const from=shiftDay(p.ordered_on,-NEARBY), to=shiftDay(p.ordered_on,NEARBY)
  const {data,isLoading,error}=useChargeOptions(from,to,true); const {data:accounts}=useAccounts()
  const options=useMemo(()=>Array.isArray(data)?chargeCandidates(data,p,cardAccounts(accounts??[],p.card_last4,p.ordered_on)):[],[data,p,accounts])
  return <div className="charge-picker">
    <div className="charge-picker-head"><p><strong>Expenses from {shortDate(from)} to {shortDate(to)}</strong><span className="row-meta">Ones with money not yet linked to another purchase, the same amount first{p.card_last4?`, then ones from the account card ${p.card_last4} spends from`:''}.</span></p><button type="button" className="icon-button" aria-label="Stop linking a charge" onClick={onClose}><X size={18}/></button></div>
    {isLoading?<p className="row-meta">Looking for charges…</p>:error?<p className="error">{error.message}</p>:options.length?<ul className="charge-list">{options.slice(0,CHOICES).map(t=><li key={t.id} className="charge-row">
      <span className="charge-text"><span className="row-title">{t.merchant||t.category_name||'Expense'}</span><span className="row-meta">{shortDate(t.occurred_on)} · {chargePlace(t)}{t.left!==Number(t.amount_cents)?` · ${plainMoney(t.left,currency)} left to link`:''}{t.exact?<span className="hidden-flag match-flag">Same amount</span>:null}{t.card?<span className="hidden-flag match-flag">Card ending {p.card_last4}</span>:null}</span></span>
      <span className="money">{plainMoney(t.amount_cents,currency)}</span>
      <button type="button" className="button secondary small" disabled={busy} onClick={()=>onPick(t)}>Link</button>
    </li>)}</ul>:<p className="row-meta">No expense within {NEARBY} days of this purchase has money left to link. Add the charge on the Transactions page, then link it here.</p>}
  </div>
}

function PurchaseDetail({ purchase:p, currency }) {
  const qc=useQueryClient(); const [linking,setLinking]=useState(false); const [sharing,setSharing]=useState(null); const [editing,setEditing]=useState(false); const [busy,setBusy]=useState(false); const [error,setError]=useState('')
  const items=p.items??[]; const payments=p.payments??[]; const needs=unpaidCents(p); const money=cents=>plainMoney(cents,currency)
  const shares=sharesOf(p); const paidBack=paidBackCents(p)
  const facts=[
    p.order_ref&&['Order',p.order_ref],
    p.seller&&['Seller',p.seller],
    ['Bought',p.channel==='in_store'?'In a store':'Online'],
    p.card_last4&&['Card',`Ending in ${p.card_last4}`],
    p.shipping_cents!=null&&['Shipping',Number(p.shipping_cents)?money(p.shipping_cents):'Free'],
    p.tax_cents!=null&&['Tax',money(p.tax_cents)],
    Number(p.discount_cents||0)>0&&['Discount',`−${money(p.discount_cents)}`],
    Number(p.refunded_cents||0)>0&&['Refunded',money(p.refunded_cents)],
    shares.length>0&&['Your part',money(ownCents(p))],
    paidBack>0&&['Paid back to you',money(paidBack)],
    p.original_currency&&['Charged in',`${(Number(p.original_total_cents)/100).toFixed(2)} ${p.original_currency}`],
    p.note&&['Note',p.note],
  ].filter(Boolean)
  const refresh=(keys=['purchases','transactions'])=>Promise.all(keys.map(key=>qc.invalidateQueries({queryKey:[key]})))
  async function run(work) { setBusy(true); setError(''); try { await work() } catch (err) { setError(err.message) } finally { setBusy(false) } }
  const link=t=>run(async()=>{ await linkCharge(p.id,t.id); await refresh(); setLinking(false) })
  const unlink=pay=>run(async()=>{ await unlinkCharge(p.id,pay.transaction_id); await refresh() })
  // An old order's history entry came from its import, so it goes with the purchase. Bank charges stay.
  function remove() {
    const history=payments.some(pay=>(pay.source==='store'||pay.source==='receipt')&&Number(pay.is_historical))
    const owed=shares.length?` Who its items were for, and what they paid back, is deleted too.${shares.some(s=>s.payback_transaction_id)?' Income that paid you back for it counts as income again.':''}`:''
    if (!confirm(`Delete this ${p.store} purchase and its ${count(items.length,'item')}? ${history?'The history entry its import added is deleted too.':'The charges that paid for it stay in your ledger.'}${owed} This cannot be undone.`)) return
    run(async()=>{ await deletePurchase(p.id); await refresh(['purchases','transactions','insights']) })
  }
  // Items line up beside their photos when any item has one.
  const photos=items.map(i=>(i.files??[]).find(isPicture)??(i.files??[])[0]??null); const pictured=photos.some(Boolean); const files=p.files??[]
  return <div className="purchase-detail">
    <ul className={`purchase-items${pictured?' with-photos':''}`} aria-label="Items">{items.map((i,n)=>{ const meta=[i.variant,Number(i.quantity)!==1&&`${quantityText(i.quantity)} × ${i.unit_price_cents!=null?money(i.unit_price_cents):'—'}`,i.status!=='delivered'&&ITEM_STATUS_LABELS[i.status]].filter(Boolean).join(' · ')
      return <li key={i.id} className="purchase-item">
        {pictured&&(photos[n]?<FileThumb file={photos[n]} label={`Photo of ${i.name}`} size="item"/>:<span className="item-photo-none" aria-hidden="true"/>)}
        <span className="purchase-item-text">{i.url?<a className="item-link" href={i.url} target="_blank" rel="noopener noreferrer">{i.name}<ExternalLink size={13} strokeWidth={2.2} aria-label="(opens the store’s page)"/></a>:<span className="item-name">{i.name}</span>}{meta&&<span className="row-meta">{meta}</span>}
          {(i.shares??[]).length>0&&<span className="item-shares">{i.shares.map(s=><button key={s.id} type="button" className="share-chip" title="Change who it was for and what they paid back" onClick={()=>setSharing({share:s})}><Users size={13} strokeWidth={2.4} aria-hidden="true"/>{shareText(s,money)}</button>)}</span>}</span>
        <span className={`money${i.status==='cancelled'||i.status==='refunded'||i.status==='returned'?' struck':''}`}>{money(i.total_cents)}</span>
      </li>})}</ul>
    <div className="share-actions"><button type="button" className="text-link share-add" onClick={()=>setSharing({})}><Users size={15} strokeWidth={2.2} aria-hidden="true"/>{shares.length?'Add someone else':'Bought it for someone else?'}</button></div>
    {facts.length>0&&<dl className="purchase-facts">{facts.map(([label,value])=><div key={label}><dt>{label}</dt><dd>{value}</dd></div>)}</dl>}
    <section className="purchase-files" aria-labelledby={`files-${p.id}`}>
      <h3 id={`files-${p.id}`}>Receipts and files</h3>
      <FileStrip files={files} place={{purchase_id:p.id}} onChange={()=>refresh()} addLabel={files.length?'Add another file':p.channel==='in_store'?'Add the receipt':'Add a receipt or invoice'}/>
    </section>
    <section className="purchase-charges" aria-label="Charges that paid for it">
      <h3>Paid by</h3>
      {payments.length?<ul className="charge-list">{payments.map(pay=><li key={pay.transaction_id} className="charge-row">
        <span className="charge-text"><span className="row-title">{pay.merchant||'Expense'}</span><span className="row-meta">{shortDate(pay.occurred_on)} · {chargePlace(pay)}{Number(pay.amount_cents)!==Number(pay.transaction_cents)?` · ${money(pay.amount_cents)} of a ${money(pay.transaction_cents)} charge`:''}</span></span>
        <span className="money">{money(pay.amount_cents)}</span>
        <button type="button" className="icon-button" title="Unlink this charge" aria-label={`Unlink the ${pay.merchant||'expense'} charge of ${shortDate(pay.occurred_on)}`} disabled={busy} onClick={()=>unlink(pay)}><Unlink size={16}/></button>
      </li>)}</ul>:<p className="row-meta">{needs>0?'No charge is linked to this purchase yet.':'Nothing to link: this purchase cost nothing in the end.'}</p>}
      {needs>0&&(linking?<ChargePicker purchase={p} currency={currency} busy={busy} onPick={link} onClose={()=>setLinking(false)}/>:<button type="button" className="button secondary small link-charge" onClick={()=>setLinking(true)}><Link2 size={16} strokeWidth={2.2}/>{payments.length?`Link another charge · ${money(needs)} to go`:'Link a charge'}</button>)}
    </section>
    {error&&<p className="error">{error}</p>}
    <div className="purchase-actions"><button type="button" className="text-link edit-link" disabled={busy} onClick={()=>setEditing(true)}><Pencil size={15} aria-hidden="true"/>Edit purchase</button><button type="button" className="text-link danger-link" disabled={busy} onClick={remove}><Trash2 size={15} aria-hidden="true"/>Delete purchase</button></div>
    {sharing&&<ShareModal purchase={p} share={sharing.share} currency={currency} onClose={()=>setSharing(null)}/>}
    {editing&&<PurchaseModal purchase={p} currency={currency} onClose={()=>setEditing(false)}/>}
  </div>
}

function PurchaseRow({ purchase:p, currency, open, onToggle }) {
  const items=p.items??[]; const net=purchaseNet(p); const total=Number(p.total_cents); const state=linkState(p); const StatusIcon=STATUS_ICONS[p.status]; const people=peopleFor(p); const owed=owedOnPurchase(p)
  const photo=purchasePhoto(p,mainItem(p)); const files=(p.files??[]).length
  return <article id={`purchase-${p.id}`} className={`purchase-row${open?' is-open':''}`}>
    <button type="button" className="purchase-main" aria-expanded={open} onClick={onToggle}>
      {photo?<img className={`chip photo-chip ${photo.kind}`} src={fileUrl(photo.file.id,{preview:true})} alt="" loading="lazy" decoding="async"/>:<span className="chip store-chip" aria-hidden="true">{p.store.trim().charAt(0).toUpperCase()}</span>}
      <span className="purchase-text"><span className="row-title">{mainItem(p)?.name??p.store}</span><span className="row-meta">{p.store} · {shortDate(p.ordered_on)}{items.length>1?` · ${count(items.length,'item')}`:''}{StatusIcon?<span className="hidden-flag"><StatusIcon size={12} aria-hidden="true"/>{STATUS_LABELS[p.status]}</span>:null}{state==='unlinked'||state==='partial'?<span className="hidden-flag warn-flag"><TriangleAlert size={12} aria-hidden="true"/>{LINK_LABELS[state]}</span>:null}{people.length?<span className="hidden-flag share-flag"><Users size={12} aria-hidden="true"/>For {namesText(people)}{owed?` · ${plainMoney(owed,currency)} owed`:''}</span>:null}{files?<span className="hidden-flag"><Paperclip size={12} aria-hidden="true"/>{files===1?(p.files[0].kind==='receipt'?'Receipt':'1 file'):`${files} files`}</span>:null}</span></span>
      <span className="purchase-amount"><span className="money">{plainMoney(net,currency)}</span>{net!==total&&<s className="row-meta">{plainMoney(total,currency)}</s>}</span>
      <ChevronDown className="purchase-caret" size={18} strokeWidth={2.2} aria-hidden="true"/>
    </button>
    {open&&<PurchaseDetail purchase={p} currency={currency}/>}
  </article>
}

export function Purchases({ purchase:focus }) {
  const {data:purchases,isLoading,error}=usePurchases(); const {data:people}=usePeople(); const {data:user}=useMe(); const currency=user?.base_currency
  const [tab,setTab]=useState('orders'); const [filters,setFilters]=useState(NO_FILTERS); const {store,year,status,link,person,query}=filters
  const [limit,setLimit]=useState(SHOWN); const [openId,setOpenId]=useState(null); const [importing,setImporting]=useState(false); const [attaching,setAttaching]=useState(false)
  const [adding,setAdding]=useState(false); const [added,setAdded]=useState(null)
  const all=useMemo(()=>Array.isArray(purchases)?purchases:[],[purchases]); const everyone=useMemo(()=>Array.isArray(people)?people:[],[people])
  const texts=useMemo(()=>new Map(all.map(p=>[p.id,purchaseText(p)])),[all])
  const stores=useMemo(()=>purchaseStores(all),[all]); const years=useMemo(()=>purchaseYears(all),[all])
  const owedTotals=useMemo(()=>peopleTotals(all,everyone),[all,everyone]); const boughtFor=owedTotals.people.filter(r=>r.items>0)
  // The search and the status, charge and person filters shape the table too. Its amounts pick the store and year.
  const forTable=useMemo(()=>filterPurchases(all,{status,link,person,query},p=>texts.get(p.id)??purchaseText(p)),[all,texts,status,link,person,query])
  const totals=useMemo(()=>storeYearTotals(forTable),[forTable])
  const shown=useMemo(()=>filterPurchases(forTable,{store,year}),[forTable,store,year])
  const net=shown.reduce((sum,p)=>sum+purchaseNet(p),0); const itemCount=shown.reduce((sum,p)=>sum+(p.items?.length??0),0); const unlinked=shown.filter(p=>linkState(p)==='unlinked').length; const paidBack=shown.reduce((sum,p)=>sum+paidBackCents(p),0)
  const storeName=stores.find(s=>s.key===store)?.name
  const heroLabel=`${storeName?`Spent at ${storeName}`:'Spent on purchases'}${year?` in ${year}`:years.length>1?' across all years':''}`
  const filtered=Boolean(store||year||status||link||person||query)
  // On Owed to you, the hero follows the person chosen in its table, or everyone.
  const chosen=owedTotals.people.find(r=>r.id===person); const owing=tab==='owed'
  // Every filter change starts the list from the top.
  const filter=changes=>{setFilters(f=>({...f,...changes}));setLimit(SHOWN)}
  const clearFilters=()=>filter(NO_FILTERS)

  // Show every purchase, open one and bring it into view once, after the page has scrolled to the top: a purchase opened
  // from the ledger, or an item chosen on Owed to you.
  const handled=useRef(null); const scrollTo=useRef(null)
  const show=useCallback(id=>{
    const index=all.findIndex(p=>String(p.id)===String(id)); if (index<0) return
    setTab('orders'); setFilters(NO_FILTERS); setOpenId(String(id)); setLimit(Math.ceil((index+1)/SHOWN)*SHOWN); scrollTo.current=String(id)
  },[all])
  useEffect(()=>{
    if (!focus||!purchases||handled.current===focus) return
    handled.current=focus; show(focus)
  },[focus,purchases,show])
  useEffect(()=>{
    if (!added||!all.some(p=>String(p.id)===String(added))) return
    setAdded(null); show(added)
  },[added,all,show])
  useEffect(()=>{
    if (!scrollTo.current) return
    const frame=requestAnimationFrame(()=>{ const row=document.getElementById(`purchase-${scrollTo.current}`); if(row){ scrollTo.current=null; row.scrollIntoView({block:'center'}) } })
    return ()=>cancelAnimationFrame(frame)
  })

  return <>
    <div className="bento">
      <section className="tile tile-butter tx-hero t-8 fit">
        <div className="tx-hero-head"><h1>Purchases</h1><div className="head-actions"><button type="button" className="tx-file" title="Add a purchase by hand: a receipt, or an order that isn’t in a file" onClick={()=>setAdding(true)}><Plus size={18} strokeWidth={2.2}/><span>Add</span></button><button type="button" className="tx-file" title="Attach receipts, statements and photos from a folder" onClick={()=>setAttaching(true)}><FolderUp size={18} strokeWidth={2.2}/><span>Files</span></button><button type="button" className="tx-file" title="Add store orders from a purchases file" onClick={()=>setImporting(true)}><Upload size={18} strokeWidth={2.2}/><span>Import</span></button></div></div>
        <p className="stat-label">{owing?(chosen?`${chosen.name} owes you`:'Owed to you'):heroLabel}</p>
        <p className="hero-number"><Amount cents={owing?(chosen?chosen.owed:owedTotals.owed):net} currency={currency} loading={isLoading}/></p>
      </section>
      {owing?<section className="tile tile-mint tx-summary t-4 desktop-only fit"><p className="stat-label">{chosen?`${chosen.name} paid you back`:'Paid back to you'}</p><p className="count-value">{plainMoney(chosen?chosen.paid:owedTotals.paid,currency)}</p><p className="stat-note">{chosen?`${count(chosen.items,'item')} bought for ${chosen.name}`:`${count(boughtFor.reduce((sum,r)=>sum+r.items,0),'item')} bought for ${count(boughtFor.length,'person','people')}`}</p></section>
        :<section className="tile tile-mint tx-summary t-4 desktop-only fit"><p className="stat-label">In this view</p><p className="count-value">{isLoading?'—':count(shown.length,'purchase')}</p><p className="stat-note">{count(itemCount,'item')}{unlinked?` · ${unlinked} with no charge linked`:''}{paidBack?` · ${plainMoney(paidBack,currency)} paid back to you`:''}</p></section>}
    </div>
    {all.length>0&&<div className="pill-tabs purchase-tabs" role="tablist" aria-label="Purchases views"><button type="button" role="tab" aria-selected={!owing} onClick={()=>setTab('orders')}>Orders</button><button type="button" role="tab" aria-selected={owing} onClick={()=>setTab('owed')}>Owed to you</button></div>}
    {all.length>0&&!owing&&<div className="filter-pills">
      <label className={`pill-search${query?' active':''}`}><Search size={17} strokeWidth={2.2} aria-hidden="true"/><span className="sr-only">Search purchases</span><input type="search" value={query} onChange={e=>filter({query:e.target.value})} placeholder="Search items or orders"/></label>
      <PillSelect label="Store" value={store} onChange={value=>filter({store:value})} active={Boolean(store)} options={[{value:'',label:'All stores'},...stores.map(s=>({value:s.key,label:s.name}))]}/>
      <PillSelect label="Year" value={year} onChange={value=>filter({year:value})} active={Boolean(year)} options={[{value:'',label:'All years'},...years.map(y=>({value:y,label:y}))]}/>
      <PillSelect label="Status" value={status} onChange={value=>filter({status:value})} active={Boolean(status)} options={STATUSES}/>
      <PillSelect label="Charges" value={link} onChange={value=>filter({link:value})} active={Boolean(link)} options={LINKS}/>
      {(boughtFor.length>0||person)&&<PillSelect label="Bought for" value={person} onChange={value=>filter({person:value})} active={Boolean(person)} options={[{value:'',label:'Bought for anyone'},{value:'self',label:'Only for you'},...boughtFor.map(r=>({value:r.id,label:`For ${r.name}`})),...(person&&person!=='self'&&!boughtFor.some(r=>r.id===person)?[{value:person,label:'Someone else'}]:[])]}/>}
      {filtered&&<button type="button" className="text-link clear-filters" onClick={clearFilters}>Clear filters</button>}
    </div>}
    {error?<div className="tile"><p className="error">{error.message}</p></div>:isLoading?<div className="tile empty">Loading purchases…</div>:!all.length?<div className="tile empty empty-action"><span>No purchases yet. Import the orders you exported from your stores, or add one by hand, to see what each charge bought.</span><div className="empty-buttons"><button type="button" className="button secondary" onClick={()=>setImporting(true)}><Upload size={17} strokeWidth={2.2}/> Import purchases</button><button type="button" className="button secondary" onClick={()=>setAdding(true)}><Plus size={17} strokeWidth={2.2}/> Add a purchase</button></div></div>
    :owing?<OwedToYou purchases={all} people={everyone} totals={owedTotals} currency={currency} person={person} onPerson={value=>filter({person:value})} onOpen={show}/>:<>
      {totals.stores.length>0&&<StoreTotals totals={totals} store={store} year={year} currency={currency} onPick={(s,y)=>filter({store:s,year:y})}/>}
      {shown.length?<>
        <div className="tx-days">{byYear(shown.slice(0,limit)).map(({year:y,rows})=><section key={y}><h2 className="day-heading">{y}</h2><div className="tile purchase-group">{rows.map(p=><PurchaseRow key={p.id} purchase={p} currency={currency} open={openId===String(p.id)} onToggle={()=>setOpenId(id=>id===String(p.id)?null:String(p.id))}/>)}</div></section>)}</div>
        {shown.length>limit&&<div className="load-more"><span className="row-meta">Showing {limit.toLocaleString('en-US')} of {count(shown.length,'purchase')}</span><button type="button" className="button secondary" onClick={()=>setLimit(n=>n+SHOWN)}>Show more</button></div>}
      </>:<div className="tile empty empty-action"><span>No purchases match this view.</span><button type="button" className="button secondary" onClick={clearFilters}>Clear filters</button></div>}
    </>}
    {importing&&<PurchaseImportModal currency={currency} onClose={()=>setImporting(false)}/>}
    {adding&&<PurchaseModal currency={currency} onClose={()=>setAdding(false)} onSaved={p=>setAdded(p.id)}/>}
    {attaching&&<FolderImportModal onClose={()=>setAttaching(false)}/>}
  </>
}
