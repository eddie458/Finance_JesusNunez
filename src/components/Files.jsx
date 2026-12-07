import { useRef, useState } from 'react'
import { FileImage, FileText, Paperclip, ShoppingBag, Trash2 } from 'lucide-react'
import { useQueryClient } from '@tanstack/react-query'
import { attachFile, deleteFile, useTransactionFiles } from '../api/attachments'
import { ACCEPTED_FILES, LARGEST_ATTACHMENT, fileUrl, isPicture, periodText, sizeText } from '../lib/attachments'

// One file. A picture shows its preview and anything else its name; either opens the file itself in a new tab.
export function FileThumb({ file, label, size='' }) {
  const name=label??file.file_name
  return <a className={`file-thumb${size?` ${size}`:''}`} href={fileUrl(file.id)} target="_blank" rel="noopener" title={`${name} · ${sizeText(file.size_bytes)}${file.note?` · ${file.note}`:''}`}>
    {isPicture(file)?<img src={fileUrl(file.id,{preview:true})} alt={name} loading="lazy" decoding="async"/>
      :<span className="thumb-icon">{file.mime_type==='application/pdf'?<FileText size={20} strokeWidth={2} aria-hidden="true"/>:<FileImage size={20} strokeWidth={2} aria-hidden="true"/>}<span className={size==='item'?'sr-only':'thumb-name'}>{name}</span></span>}
  </a>
}

// The files kept with one thing, with a button to add more and one to delete each. onChange refreshes what shows them.
export function FileStrip({ files, place, onChange, addLabel='Add a file', kind }) {
  const picker=useRef(null); const [busy,setBusy]=useState(false); const [error,setError]=useState('')
  async function add(picked) {
    if (!picked.length) return
    setBusy(true); setError(''); const problems=[]
    for (const file of picked) {
      if (file.size>LARGEST_ATTACHMENT) { problems.push(`${file.name} is larger than 10 MB.`); continue }
      try { await attachFile(place,file,kind?{kind}:{}) } catch (err) { problems.push(`${file.name}: ${err.message}`); if (err.status===401) break }
    }
    setError(problems.join(' ')); try { await onChange?.() } finally { setBusy(false) }
  }
  async function remove(file) {
    if (!confirm(`Delete ${file.file_name}? This cannot be undone.`)) return
    setBusy(true); setError('')
    try { await deleteFile(file.id); await onChange?.() } catch (err) { setError(err.message) } finally { setBusy(false) }
  }
  return <div className="file-strip">
    {files.length>0&&<ul className="file-list">{files.map(f=><li key={f.id} className="file-item">
      <FileThumb file={f}/>
      <button type="button" className="file-delete" title="Delete this file" aria-label={`Delete ${f.file_name}`} disabled={busy} onClick={()=>remove(f)}><Trash2 size={14} strokeWidth={2.2} aria-hidden="true"/></button>
    </li>)}</ul>}
    <input ref={picker} type="file" accept={ACCEPTED_FILES} multiple hidden onChange={e=>{const picked=[...e.target.files];e.target.value='';add(picked)}}/>
    <button type="button" className="text-link file-add" disabled={busy} onClick={()=>picker.current.click()}><Paperclip size={15} strokeWidth={2.2} aria-hidden="true"/>{busy?'Saving…':addLabel}</button>
    {error&&<p className="error">{error}</p>}
  </div>
}

// A transaction's receipts and statements: its own files, the receipts of the purchases it paid for, and the bank statement
// that covers its day. A transaction kept as history only isn't in an account, so every statement that covers its day shows.
export function TransactionFiles({ transaction, onViewPurchase }) {
  const queryClient=useQueryClient(); const {data,isLoading,error}=useTransactionFiles(transaction.id)
  const refresh=()=>Promise.all([queryClient.invalidateQueries({queryKey:['transactions','files',transaction.id]}),queryClient.invalidateQueries({queryKey:['purchases']})])
  const own=data?.files??[]; const receipts=(data?.purchases??[]).filter(p=>p.files.length); const statements=data?.statements??[]
  return <section className="tx-files wide" aria-labelledby="tx-files-title">
    <h3 id="tx-files-title">Receipts and statements</h3>
    {isLoading?<p className="row-meta">Looking for files…</p>:error?<p className="error">{error.message}</p>:<>
      {receipts.map(p=><div key={p.id} className="tx-file-group">
        <p className="row-meta"><ShoppingBag size={13} strokeWidth={2.4} aria-hidden="true"/>From the {p.store} purchase{p.order_ref?` ${p.order_ref}`:''}{onViewPurchase&&<button type="button" className="text-link" onClick={()=>onViewPurchase(p.id)}>View purchase</button>}</p>
        <ul className="file-list">{p.files.map(f=><li key={f.id} className="file-item"><FileThumb file={f}/></li>)}</ul>
      </div>)}
      {statements.length>0&&<ul className="statement-files" aria-label={statements.length>1?'Bank statements that cover this day':'Bank statement'}>{statements.map(s=><li key={s.file.id}>
        <a className="statement-file" href={fileUrl(s.file.id)} target="_blank" rel="noopener"><FileText size={18} strokeWidth={2} aria-hidden="true"/><span><strong>{s.accounts.join(' and ')} statement</strong><small>{periodText(s.period_start,s.period_end)} · {sizeText(s.file.size_bytes)}</small></span></a>
      </li>)}</ul>}
      <FileStrip files={own} place={{transaction_id:transaction.id}} onChange={refresh} addLabel={own.length?'Add another file':'Attach a receipt'}/>
    </>}
  </section>
}
