import { useRef, useState } from 'react'
import { CircleCheck, FileText, Paperclip, Trash2, TriangleAlert, X } from 'lucide-react'
import { useQueryClient } from '@tanstack/react-query'
import { createStatement, deleteStatement, useStatements } from '../api/accounts'
import { attachFile } from '../api/attachments'
import { ACCEPTED_FILES, LARGEST_ATTACHMENT, fileUrl, periodText } from '../lib/attachments'
import { balanceFromEntry } from '../lib/adjustment'
import { shortDate } from '../lib/dates'
import { parseToCents, plainMoney } from '../lib/money'
import { useEscape } from './ui'

// A card's statement says what you owed, so its balances read as amounts owed.
const shown = (account, cents) => account.type==='credit'?-Number(cents):Number(cents)

// A statement from before the account's first transaction in Fluent has nothing to be compared with.
export function statementCheck(statement) {
  if (!statement.first_activity_on||statement.period_end<statement.first_activity_on) return { tone:'before', label:'Before Fluent tracked this account' }
  const off=Number(statement.difference_cents)
  return off?{ tone:'off', label:'Off by', cents:Math.abs(off) }:{ tone:'ok', label:'Matches Fluent' }
}

export function StatementsModal({ account, currency, onClose }) {
  useEscape(onClose)
  const queryClient=useQueryClient(); const {data:statements,isLoading,error:loadError}=useStatements(account.id)
  const [closesOn,setClosesOn]=useState(''); const [balance,setBalance]=useState(''); const [error,setError]=useState(''); const [saving,setSaving]=useState(false)
  // The statement's own file: picked with a new statement, or attached later to one in the list.
  const [pdf,setPdf]=useState(null); const formPicker=useRef(null); const rowPicker=useRef(null); const attachTo=useRef(null)
  const tooBig=file=>file.size>LARGEST_ATTACHMENT?`${file.name} is larger than 10 MB.`:''
  const credit=account.type==='credit'; const refresh=()=>queryClient.invalidateQueries({queryKey:['accounts','statements',account.id]})
  async function submit(e) {
    e.preventDefault(); const cents=parseToCents(balance)
    if (!closesOn||cents===null) return setError('Enter the day the statement closed and its balance, with up to two decimal places.')
    if (pdf&&tooBig(pdf)) return setError(tooBig(pdf))
    setSaving(true); setError('')
    try {
      const created=await createStatement({account_id:account.id,period_end:closesOn,closing_balance_cents:balanceFromEntry(account,cents)})
      if (pdf) try { await attachFile({statement_id:created.id},pdf) } catch (err) { setError(`The statement was added, but not its file: ${err.message}`) }
      await refresh(); setClosesOn(''); setBalance(''); setPdf(null)
    }
    catch (err) { setError(err.message) } finally { setSaving(false) }
  }
  async function attach(statement, file) {
    if (!statement||!file) return
    if (tooBig(file)) return setError(tooBig(file))
    setError(''); try { await attachFile({statement_id:statement.id},file); await refresh() } catch (err) { setError(err.message) }
  }
  async function remove(statement) {
    if (!confirm(`Delete the statement that closed on ${shortDate(statement.period_end)}?${statement.files?.length?' Its file is deleted too.':''} Your transactions stay as they are.`)) return
    setError(''); try { await deleteStatement(statement.id); await refresh() } catch (err) { setError(err.message) }
  }
  return <div className="modal-backdrop" onMouseDown={onClose}><div className="modal statements-modal" role="dialog" aria-modal="true" aria-labelledby="statements-title" onMouseDown={e=>e.stopPropagation()}>
    <div className="modal-head"><div><h2 id="statements-title">Statements</h2><p className="section-description">{account.name}: compare each bank statement with Fluent’s balance on the day it closed.</p></div><button type="button" className="icon-button" aria-label="Close" onClick={onClose}><X size={20}/></button></div>
    <form className="form-grid statement-form" onSubmit={submit}>
      <div className="field"><label htmlFor="statement-end">Closed on</label><input id="statement-end" type="date" value={closesOn} onChange={e=>{setClosesOn(e.target.value);setError('')}} required/></div>
      <div className="field"><label htmlFor="statement-balance">{credit?'Amount owed when it closed':'Closing balance'}</label><input id="statement-balance" value={balance} onChange={e=>{setBalance(e.target.value);setError('')}} placeholder="0.00" inputMode="decimal" required/></div>
      <div className="form-actions wide statement-actions">
        <input ref={formPicker} type="file" accept={ACCEPTED_FILES} hidden onChange={e=>{const file=e.target.files[0]??null;e.target.value='';setPdf(file);setError(file?tooBig(file):'')}}/>
        {pdf?<span className="picked-file"><FileText size={16} strokeWidth={2} aria-hidden="true"/><span>{pdf.name}</span><button type="button" className="icon-button" aria-label={`Don’t attach ${pdf.name}`} onClick={()=>setPdf(null)}><X size={14}/></button></span>
          :<button type="button" className="text-link file-add" onClick={()=>formPicker.current.click()}><Paperclip size={15} strokeWidth={2.2} aria-hidden="true"/>Attach its PDF</button>}
        <button className="button" disabled={saving}>{saving?'Adding…':'Add statement'}</button>
      </div>
    </form>
    <input ref={rowPicker} type="file" accept={ACCEPTED_FILES} hidden onChange={e=>{const file=e.target.files[0];e.target.value='';attach(attachTo.current,file)}}/>
    {error&&<p className="error">{error}</p>}
    {isLoading?<div className="empty compact">Loading statements…</div>:loadError?<p className="error">{loadError.message}</p>:statements?.length?<ul className="statement-list">{statements.map(s=>{ const check=statementCheck(s)
      return <li key={s.id} className="statement-row">
        <span className="statement-text"><span className="row-title">{s.period_start?periodText(s.period_start,s.period_end):shortDate(s.period_end)}</span><span className="row-meta"><span>Bank {plainMoney(shown(account,s.closing_balance_cents),currency)}</span> · <span>Fluent {plainMoney(shown(account,s.fluent_balance_cents),currency)}{credit?' owed':''}</span></span></span>
        <span className={`statement-check ${check.tone}`}>{check.tone==='ok'&&<CircleCheck size={15} strokeWidth={2.4} aria-hidden="true"/>}{check.tone==='off'&&<TriangleAlert size={15} strokeWidth={2.4} aria-hidden="true"/>}{check.label}{check.cents?` ${plainMoney(check.cents,currency)}`:''}</span>
        {s.files?.length?<a className="icon-button" href={fileUrl(s.files[0].id)} target="_blank" rel="noopener" title={`Open ${s.files[0].file_name}`} aria-label={`Open the file of the statement that closed on ${shortDate(s.period_end)}`}><FileText size={16}/></a>
          :<button type="button" className="icon-button" title="Attach the statement’s PDF" aria-label={`Attach a file to the statement that closed on ${shortDate(s.period_end)}`} onClick={()=>{attachTo.current=s;rowPicker.current.click()}}><Paperclip size={16}/></button>}
        <button type="button" className="icon-button" title="Delete statement" aria-label={`Delete the statement that closed on ${shortDate(s.period_end)}`} onClick={()=>remove(s)}><Trash2 size={16}/></button>
      </li> })}</ul>:<div className="empty compact">No statements yet. Add the closing balance from your latest one.</div>}
    <p className="form-help">Fluent counts each transaction on the day your bank posted it when you’ve entered that day under Bank details, and on its own date otherwise. A difference usually means a transaction is missing or falls on the other side of the closing day.</p>
  </div></div>
}
