import { useEffect, useRef, useState } from 'react'
import { CircleCheck, FolderUp, TriangleAlert, X } from 'lucide-react'
import { useQueryClient } from '@tanstack/react-query'
import { attachFile, attachKept, checkFolder } from '../api/attachments'
import { entryPath, folderFiles, kindsText, namedFiles, readAttachmentFile, sha256, sizeText, withHashes } from '../lib/attachments'
import { useEscape } from './ui'

const LISTED = 50 // problems a list shows before Show all
const SENDERS = 3 // files on their way at once
const count = (n, one, many=`${one}s`) => `${n.toLocaleString('en-US')} ${n===1?one:many}`
const entryLabel = (entry, number) => [`Entry ${number}`,entryPath(entry?.file)].filter(Boolean).join(' · ')

// "Adds 78 statements: 46 for Santander Debit, 20 for NU Debit and 12 for Banregio Debit."
function statementsText(list) {
  const by=new Map(); for (const s of list) by.set(s.account,(by.get(s.account)??0)+1)
  const parts=[...by].map(([account,n])=>`${n.toLocaleString('en-US')} for ${account}`)
  return `It adds ${count(list.length,'statement')} Fluent doesn’t have yet: ${parts.length>1?`${parts.slice(0,-1).join(', ')} and ${parts.at(-1)}`:parts[0]}.`
}

function ProblemList({ items, entries }) {
  const [all,setAll]=useState(false)
  return <><ul>{(all?items:items.slice(0,LISTED)).map((p,i)=><li key={i}><strong>{entries?entryLabel(entries[p.entry-1],p.entry):p.file}</strong>{p.message}</li>)}</ul>{!all&&items.length>LISTED&&<button type="button" className="text-link import-more" onClick={()=>setAll(true)}>Show all {items.length.toLocaleString('en-US')}</button>}</>
}

// Three steps: the folder's list is checked and summed up first, nothing is saved until Attach, and then the files go one
// by one, a few at a time, with a way to stop. Attaching the folder again sends only what's still missing.
export function FolderImportModal({ onClose }) {
  const queryClient=useQueryClient(); const picker=useRef(null); const dialog=useRef(null); const action=useRef(null); const stopping=useRef(false)
  const [step,setStep]=useState('pick'); const [folder,setFolder]=useState(null); const [plan,setPlan]=useState(null); const [progress,setProgress]=useState(null); const [result,setResult]=useState(null)
  const [error,setError]=useState(''); const [notice,setNotice]=useState('')
  const busy=step==='reading'||step==='checking'||step==='saving'||step==='sending'
  const files=plan?new Set(plan.uploads.map(u=>u.sha256)).size:0 // a photo on three items is one file in three places
  useEscape(busy?()=>{}:onClose)
  useEffect(()=>{if(step!=='review'&&step!=='done')return;dialog.current.scrollTop=0;action.current?.focus({preventScroll:true})},[step,plan])
  // Leaving the page would stop the files on their way, so the browser asks first.
  useEffect(()=>{if(step!=='sending')return;const ask=e=>{e.preventDefault();e.returnValue=''};window.addEventListener('beforeunload',ask);return ()=>window.removeEventListener('beforeunload',ask)},[step])

  async function pick(picked) {
    if (!picked.length||busy) return
    setError(''); setNotice(''); setPlan(null); setResult(null)
    const { byPath, list }=folderFiles(picked)
    if (!list) { setError('This folder has no attachments.json at its top level. Choose the folder that holds it.'); return }
    if (!globalThis.crypto?.subtle) { setError('Your browser reads files only on a secure page. Open Fluent over https, then try again.'); return }
    setStep('reading')
    try {
      const entries=readAttachmentFile(await list.text()); const named=namedFiles(entries,byPath); const hashes=new Map(); let read=0
      setProgress({done:0,total:named.size})
      for (const [path,file] of named) { hashes.set(path,await sha256(file)); read++; if (read%20===0||read===named.size) setProgress({done:read,total:named.size}) }
      const prepared={ name:list.webkitRelativePath.split('/')[0]||'Folder', entries, byPath, checked:withHashes(entries,hashes,byPath) }
      setFolder(prepared); setStep('checking'); setPlan(await checkFolder(prepared.checked)); setStep('review')
    } catch (err) { setError(err.message); setStep('pick') }
  }

  async function attach() {
    setStep('saving'); setError(''); setNotice('')
    let saved
    try { saved=await checkFolder(folder.checked,plan.fingerprint) }
    catch (err) {
      // Something changed after the check, so check again and show what attaching would do now.
      if (err.status===409) { try { setPlan(await checkFolder(folder.checked)); setNotice('Your purchases, statements or files changed while you were reviewing, so the folder was checked again. Look it over, then attach.') } catch (again) { setError(again.message) } }
      else setError(err.message)
      setStep('review'); return
    }
    stopping.current=false; setStep('sending')
    const queue=[...saved.uploads]; const total=queue.length; const kept=new Map(); const attached=new Set(); const problems=[]; let done=0, places=0, bytes=0
    setProgress({done,total,bytes})
    // A file is sent once. Other places it goes wait for that, then link it, or send it themselves if it didn't arrive.
    async function sendTo(u, file, place, extra) {
      const name=u.file.split('/').pop(); let onServer=u.stored
      if (!onServer&&kept.has(u.sha256)) onServer=await kept.get(u.sha256)
      if (onServer) { try { return await attachKept(place,u.sha256,name,extra) } catch (err) { if (err.status!==409) throw err } }
      const sending=attachFile(place,file,extra); kept.set(u.sha256,sending.then(()=>true,()=>false)); await sending; bytes+=file.size
    }
    async function sender() {
      while (queue.length&&!stopping.current) {
        const u=queue.shift(); const file=folder.byPath.get(u.file)
        try { for (const t of u.targets) { if (stopping.current) break; await sendTo(u,file,{[t.column]:t.id},{kind:u.kind,note:u.note??''}); places++; attached.add(u.sha256) } }
        catch (err) { problems.push({file:u.file,message:` ${u.label}: ${err.message}`}); if (err.status===401) stopping.current=true }
        done++; setProgress({done,total,bytes})
      }
    }
    await Promise.all(Array.from({length:SENDERS},sender))
    setResult({ statements:saved.statements_added, places, files:attached.size, stopped:stopping.current&&done<total, problems, bytes })
    setStep('done')
    for (const key of ['purchases','accounts','transactions']) queryClient.invalidateQueries({queryKey:[key]})
  }

  const choose=()=>picker.current.click()
  const status=step==='reading'&&progress?`Reading ${progress.done} of ${count(progress.total,'file')}…`:step==='checking'?'Checking where each file goes…':step==='sending'&&progress?`${progress.done.toLocaleString('en-US')} of ${count(progress.total,'entry','entries')} done`:''

  return <div className="modal-backdrop" onMouseDown={busy?undefined:onClose}><div ref={dialog} className="modal import-modal" role="dialog" aria-modal="true" aria-labelledby="folder-import-title" onMouseDown={e=>e.stopPropagation()}>
    <div className="modal-head"><div><h2 id="folder-import-title">Attach files</h2><p className="section-description">{folder&&step!=='pick'?`${folder.name} · ${count(folder.entries.length,'entry','entries')}`:'Add receipts, statement PDFs and product photos from a folder. Its attachments.json says where each file goes.'}</p></div><button type="button" className="icon-button" aria-label="Close" disabled={busy} onClick={onClose}><X size={20}/></button></div>
    <input ref={picker} type="file" webkitdirectory="" directory="" multiple hidden onChange={e=>{const picked=[...e.target.files];e.target.value='';pick(picked)}}/>
    <p className="sr-only" role="status">{status}</p>
    {step==='pick'||step==='reading'||step==='checking'?<>
      <button type="button" className="drop-zone" disabled={busy} autoFocus onClick={choose}>
        <FolderUp size={30} strokeWidth={2} aria-hidden="true"/><strong>{step==='reading'?status:step==='checking'?'Checking where each file goes…':'Choose a folder'}</strong><small>{busy?'Nothing is saved yet.':'It holds attachments.json and the files it lists.'}</small>
      </button>
      <ul className="import-rules">
        <li>Each file goes with a purchase or some of its items, a transaction, or a bank statement. A statement Fluent doesn’t have yet is added from the balances the list gives.</li>
        <li>Files are kept on your server, outside the website, and only open for you once you’re signed in.</li>
        <li>A file already in its place is skipped, and one Fluent already keeps is linked without being sent again. Attach the folder again after adding to it.</li>
        <li>Photos and PDFs: JPEG, PNG, WebP, GIF, HEIC or PDF, up to 10 MB each.</li>
      </ul>
    </>:step==='sending'?<div className="send-progress">
      <p><strong>{status}</strong><span className="row-meta">{sizeText(progress.bytes)} of {sizeText(plan.bytes_to_send)} sent. Keep this page open until it finishes.</span></p>
      <progress value={progress.done} max={progress.total||1}/>
    </div>:step==='done'?<div className="import-done">
      <span className="done-mark"><CircleCheck size={32} strokeWidth={2.2} aria-hidden="true"/></span><h3>{result.stopped?'Stopped':'Files attached'}</h3>
      <p>{result.statements?`Added ${count(result.statements,'statement')}. `:''}Attached {count(result.files,'file')}{result.places>result.files?` in ${count(result.places,'place')}`:''}{result.bytes?`, sending ${sizeText(result.bytes)}`:''}.{result.stopped?' The rest are still to go: attach the folder again to send them.':''}</p>
    </div>:<>
      <div className="import-stats"><p className="import-stat add"><strong>{files.toLocaleString('en-US')}</strong><span>{files===1?'file':'files'} to attach</span></p><p className="import-stat update"><strong>{sizeText(plan.bytes_to_send)}</strong><span>to send{plan.files_to_send<files?` · ${(files-plan.files_to_send).toLocaleString('en-US')} already kept`:''}</span></p><p className="import-stat"><strong>{plan.attached.toLocaleString('en-US')}</strong><span>already attached</span></p></div>
      {plan.places>0&&<p className="form-help">{plan.places===files?'That’s':`They go in ${count(plan.places,'place')}:`} {kindsText(plan.by_kind)}.{plan.new_statements.length?` ${statementsText(plan.new_statements)}`:''}</p>}
      {notice&&<p className="form-help">{notice}</p>}
      {plan.error_count>0&&<section className="import-problems">
        <h3><TriangleAlert size={18} strokeWidth={2.4} aria-hidden="true"/>{plan.error_count===1?'Fix this in attachments.json first':`Fix these ${count(plan.error_count,'problem')} in attachments.json first`}</h3>
        <ProblemList items={plan.errors} entries={folder.entries}/>
        {plan.error_count>plan.errors.length&&<p>And {count(plan.error_count-plan.errors.length,'more problem')}.</p>}
        <p>Nothing has been saved. Fix the list, then choose the folder again.</p>
      </section>}
      {!plan.error_count&&plan.warnings.length>0&&<section className="import-warnings">
        <h3><TriangleAlert size={18} strokeWidth={2.4} aria-hidden="true"/>{plan.warnings.length===1?'1 thing to know':`${plan.warnings.length.toLocaleString('en-US')} things to know`}</h3>
        <ProblemList items={plan.warnings} entries={folder.entries}/>
      </section>}
      {!plan.places&&!plan.error_count&&<p className="import-same"><CircleCheck size={20} strokeWidth={2.2} aria-hidden="true"/>Every file in this folder is already attached.</p>}
    </>}
    {step==='done'&&result.problems.length>0&&<section className="import-problems">
      <h3><TriangleAlert size={18} strokeWidth={2.4} aria-hidden="true"/>{result.problems.length===1?'1 file didn’t attach':`${result.problems.length.toLocaleString('en-US')} files didn’t attach`}</h3>
      <ProblemList items={result.problems}/>
      <p>Attach the folder again to retry them. Files already attached are skipped.</p>
    </section>}
    {error&&<p className="error">{error}</p>}
    {step!=='pick'&&step!=='reading'&&step!=='checking'&&<div className="form-actions">
      {step==='sending'?<button type="button" className="button secondary" disabled={stopping.current} onClick={()=>{stopping.current=true;setProgress(p=>({...p}))}}>{stopping.current?'Stopping…':'Stop'}</button>
      :step==='done'?<button ref={action} type="button" className="button" onClick={onClose}>Done</button>:<>
        <button type="button" className="button secondary" disabled={busy} onClick={choose}>Choose another folder</button>
        {plan.places>0&&!plan.error_count?<button ref={action} type="button" className="button" disabled={busy} onClick={attach}>{step==='saving'?'Starting…':`Attach ${count(files,'file')}`}</button>:<button ref={action} type="button" className="button" onClick={onClose}>Close</button>}
      </>}
    </div>}
  </div></div>
}
