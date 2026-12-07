import { useMemo, useState } from 'react'
import { Check, HandCoins, Pencil, Trash2, UserPlus, X } from 'lucide-react'
import { useQueryClient } from '@tanstack/react-query'
import { addPerson, deletePerson, renamePerson } from '../api/purchases'
import { plainMoney } from '../lib/money'
import { shortDate } from '../lib/dates'
import { fold, owedCents, sharesOf } from '../lib/purchases'
import { ShareModal } from './ShareModal'

const SHOWN = 20 // shares a list shows before Show more
const count = (n, one, many=`${one}s`) => `${n.toLocaleString('en-US')} ${n===1?one:many}`
const paybackDay = s => s.payback_date??s.purchase.ordered_on

function PersonRow({ row, person, chosen, currency, onPick, onChanged }) {
  const [renaming,setRenaming]=useState(false); const [name,setName]=useState(row.name); const [busy,setBusy]=useState(false); const [error,setError]=useState('')
  const money=cents=>cents?plainMoney(cents,currency):<span className="total-none" aria-label="None">—</span>
  async function run(work) { setBusy(true); setError(''); try { await work(); await onChanged() } catch (err) { setError(err.message) } finally { setBusy(false) } }
  const rename=e=>{ e.preventDefault(); if (name.trim()===row.name) return setRenaming(false); run(async()=>{ await renamePerson(row.id,name.trim()); setRenaming(false) }) }
  const remove=()=>{ if (confirm(`Take ${row.name} off your list of people?`)) run(()=>deletePerson(row.id)) }
  // Someone named on a share, as the one it was for or the one who paid back, stays on the list.
  const removable=person&&!Number(person.share_count)
  return <tr className={chosen?'is-chosen':''}>
    <th scope="row">{renaming?<form className="rename-person" onSubmit={rename}><input value={name} onChange={e=>setName(e.target.value)} maxLength={60} aria-label={`New name for ${row.name}`} autoFocus/><button type="submit" className="icon-button" title="Save the name" aria-label="Save the name" disabled={busy}><Check size={16}/></button><button type="button" className="icon-button" title="Keep the name" aria-label="Keep the name" onClick={()=>{setRenaming(false);setName(row.name);setError('')}}><X size={16}/></button></form>
      :<button type="button" className="person-pick" aria-pressed={chosen} title={chosen?'Show everyone':`Show only ${row.name}`} onClick={onPick}><span className="row-title">{row.name}</span><span className="row-meta">{row.items?count(row.items,'item'):'Nothing yet'}</span></button>}
      {error&&<p className="error">{error}</p>}</th>
    <td className="num">{money(row.share)}</td>
    <td className="num">{row.owed?<strong>{plainMoney(row.owed,currency)}</strong>:money(0)}</td>
    <td className="num">{money(row.paid)}</td>
    <td><div className="table-actions">{!renaming&&<button type="button" className="icon-button" title="Rename" aria-label={`Rename ${row.name}`} disabled={busy} onClick={()=>setRenaming(true)}><Pencil size={16}/></button>}{removable&&!renaming&&<button type="button" className="icon-button" title="Take off the list" aria-label={`Take ${row.name} off the list`} disabled={busy} onClick={remove}><Trash2 size={16}/></button>}</div></td>
  </tr>
}

function ShareList({ title, description, shares, currency, empty, action }) {
  const [limit,setLimit]=useState(SHOWN)
  return <section className="tile owed-list">
    <h2>{title}</h2><p className="section-description">{description}</p>
    {shares.length?<ul className="charge-list">{shares.slice(0,limit).map(action)}</ul>:<p className="empty compact">{empty}</p>}
    {shares.length>limit&&<div className="load-more"><span className="row-meta">Showing {limit} of {count(shares.length,'item')}</span><button type="button" className="button secondary" onClick={()=>setLimit(n=>n+SHOWN)}>Show more</button></div>}
  </section>
}

// What each person owes you for the things you bought them, and what they've paid back. Choosing a person shows what
// they still owe, and what was paid back for them or by them.
export function OwedToYou({ purchases, people, totals, currency, person, onPerson, onOpen }) {
  const qc=useQueryClient(); const money=cents=>plainMoney(cents,currency)
  const [sharing,setSharing]=useState(null); const [adding,setAdding]=useState(''); const [busy,setBusy]=useState(false); const [error,setError]=useState('')
  const chosen=person&&person!=='self'?person:''; const chosenName=totals.people.find(r=>r.id===chosen)?.name
  const byId=useMemo(()=>new Map(people.map(pe=>[String(pe.id),pe])),[people])
  const shares=useMemo(()=>purchases.flatMap(sharesOf),[purchases]); const theirs=s=>String(s.person_id)===chosen
  const owed=useMemo(()=>shares.filter(s=>owedCents(s)>0&&(!chosen||theirs(s))).sort((a,b)=>a.purchase.ordered_on.localeCompare(b.purchase.ordered_on)),[shares,chosen])
  const paid=useMemo(()=>shares.filter(s=>Number(s.paid_cents)>0&&(!chosen||theirs(s)||String(s.paid_by_id)===chosen)).sort((a,b)=>paybackDay(b).localeCompare(paybackDay(a))||b.purchase.ordered_on.localeCompare(a.purchase.ordered_on)),[shares,chosen])
  const owedTotal=owed.reduce((sum,s)=>sum+owedCents(s),0); const paidTotal=paid.reduce((sum,s)=>sum+Number(s.paid_cents),0); const outside=paid.filter(s=>!s.payback_transaction_id).length
  const refresh=()=>Promise.all(['purchases','transactions','insights'].map(key=>qc.invalidateQueries({queryKey:[key]})))
  async function add(e) {
    e.preventDefault(); const name=adding.trim(); if (!name) return
    if (people.some(pe=>fold(pe.name)===fold(name))) return setError(`${name} is already on your list of people.`)
    setBusy(true); setError('')
    try { await addPerson(name); setAdding(''); await qc.invalidateQueries({queryKey:['purchases','people']}) } catch (err) { setError(err.message) } finally { setBusy(false) }
  }
  const who=s=>[`For ${s.person_name}`,s.paid_by_id!=null&&String(s.paid_by_id)!==String(s.person_id)&&Number(s.paid_cents)>0&&`paid back by ${s.paid_by_name}`]
  const itemButton=s=><button type="button" className="row-title item-open" title="Open the purchase" onClick={()=>onOpen(s.purchase.id)}>{s.item.name}</button>

  if (!totals.people.length) return <div className="tile empty empty-action"><span>No one owes you anything yet. When you buy something for someone else, open the purchase on Orders and choose “Bought it for someone else?”.</span>
    <form className="add-person" onSubmit={add}><input value={adding} onChange={e=>setAdding(e.target.value)} maxLength={60} placeholder="Add someone, like Mom" aria-label="Name"/><button type="submit" className="button secondary small" disabled={busy||!adding.trim()}><UserPlus size={16} strokeWidth={2.2}/>Add</button></form>{error&&<p className="error">{error}</p>}</div>
  return <>
    <section className="tile owed-people" aria-labelledby="people-title">
      <div className="tile-head"><div><h2 id="people-title">People</h2><p className="section-description">Their share of what you bought them, what they still owe, and what each one paid you back, whoever it was for. Choose someone to see only their items.</p></div></div>
      <div className="table-wrap"><table className="table people-table">
        <thead><tr><th scope="col">Person</th><th scope="col" className="num">Their share</th><th scope="col" className="num">Still owes</th><th scope="col" className="num">Paid you back</th><th scope="col"><span className="sr-only">Actions</span></th></tr></thead>
        <tbody>{totals.people.map(row=><PersonRow key={row.id} row={row} person={byId.get(row.id)} chosen={chosen===row.id} currency={currency} onPick={()=>onPerson(chosen===row.id?'':row.id)} onChanged={refresh}/>)}</tbody>
        <tfoot><tr><th scope="row">Everyone</th><td className="num">{money(totals.share)}</td><td className="num"><strong>{money(totals.owed)}</strong></td><td className="num">{money(totals.paid)}</td><td/></tr></tfoot>
      </table></div>
      {totals.unnamed>0&&<p className="form-help">{money(totals.unnamed)} of it was paid back without anyone named, so it counts only for everyone.</p>}
      <form className="add-person" onSubmit={add}><input value={adding} onChange={e=>setAdding(e.target.value)} maxLength={60} placeholder="Add someone" aria-label="Name of someone to add"/><button type="submit" className="button secondary small" disabled={busy||!adding.trim()}><UserPlus size={16} strokeWidth={2.2}/>Add</button></form>
      {error&&<p className="error">{error}</p>}
    </section>
    <ShareList key={`owed-${chosen}`} title="Still owed" currency={currency} shares={owed} empty={chosenName?`${chosenName} doesn’t owe you anything.`:'Nobody owes you anything.'}
      description={owed.length?`${chosenName?`${count(owed.length,'item')} ${chosenName} still owes you for`:count(owed.length,'item')}, ${money(owedTotal)} in all, the oldest first. Mark one as paid when the money comes back.`:'Things you bought for others that aren’t paid back yet show here.'}
      action={s=><li key={s.id} className="charge-row owed-row due">
        <span className="charge-text">{itemButton(s)}<span className="row-meta">{who(s).filter(Boolean).join(' · ')} · {s.purchase.store} · {shortDate(s.purchase.ordered_on)}{Number(s.paid_cents)>0?` · ${money(s.paid_cents)} of ${money(s.share_cents)} paid`:''}</span></span>
        <span className="money">{money(owedCents(s))}</span>
        <button type="button" className="button secondary small" onClick={()=>setSharing({purchase:s.purchase,share:s,paying:true})}><HandCoins size={16} strokeWidth={2.2}/>Mark as paid</button>
      </li>}/>
    <ShareList key={`paid-${chosen}`} title="Paid back" currency={currency} shares={paid} empty={chosenName?`Nothing for ${chosenName} is paid back yet.`:'Nothing is paid back yet.'}
      description={paid.length?`${count(paid.length,'item')}${chosenName?` bought for ${chosenName} or paid back by them`:''}, ${money(paidTotal)} in all, the latest first. Paybacks lower what their purchases cost you in Insights.${outside?` ${outside===paid.length?(outside===1?'It isn’t':'None of them is'):outside===1?'One of them isn’t':`${outside} of them aren’t`} linked to income, so ${outside===1?'it counts':'they count'} as cash or money outside your accounts.`:''}`:'What others paid you back shows here.'}
      action={s=><li key={s.id} className="charge-row owed-row">
        <span className="charge-text">{itemButton(s)}<span className="row-meta">{who(s).filter(Boolean).join(' · ')} · {s.purchase.store} · {shortDate(s.purchase.ordered_on)} · {s.payback_transaction_id?`came in ${shortDate(s.payback_date)}${s.payback_account?` to ${s.payback_account}`:''}`:'cash or outside your accounts'}{owedCents(s)>0?` · ${money(owedCents(s))} still owed`:''}</span></span>
        <span className="money">{money(s.paid_cents)}</span>
        <button type="button" className="icon-button" title="Change this payback" aria-label={`Change what ${s.person_name} paid back for ${s.item.name}`} onClick={()=>setSharing({purchase:s.purchase,share:s})}><Pencil size={16}/></button>
      </li>}/>
    {sharing&&<ShareModal purchase={sharing.purchase} share={sharing.share} paying={sharing.paying} currency={currency} onClose={()=>setSharing(null)}/>}
  </>
}
