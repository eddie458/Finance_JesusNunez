import { useQuery } from '@tanstack/react-query'; import { request } from './client'
// One file per request, sent as a form so the browser streams it. The header tells the API the request comes from Fluent
// itself, which a form on another site can't do.
async function send(fields, file) {
  const form=new FormData()
  for (const [key,value] of Object.entries(fields)) if (value!==null&&value!==undefined&&value!=='') form.append(key,String(value))
  if (file) form.append('file',file,file.name)
  const response=await fetch('/api/attachments',{method:'POST',credentials:'include',headers:{'X-Fluent-Upload':'1'},body:form})
  const payload=await response.json().catch(()=>({}))
  if (response.status===401) throw Object.assign(new Error('Your session has ended. Sign in again.'),{status:401})
  if (!response.ok) throw Object.assign(new Error(payload.error||(response.status===413?'That file is larger than the server accepts.':'The file couldn’t be saved.')),{status:response.status})
  return payload
}
// place says where a file goes: { purchase_id }, { item_id }, { transaction_id } or { statement_id }.
export const attachFile=(place,file,extra={})=>send({...place,...extra},file)
// A file Fluent already keeps, put in one more place without sending it again.
export const attachKept=(place,sha256,name,extra={})=>send({...place,sha256,name,...extra})
export const deleteFile=id=>request(`/api/attachments/${id}/delete`,{method:'POST'})
// What a transaction's details show: its own files, its purchases' receipts and the statement that covers its day.
// It sits under 'transactions', so every save refreshes it.
export const useTransactionFiles=id=>useQuery({queryKey:['transactions','files',id],queryFn:()=>request(`/api/transactions/${id}/files`),enabled:Boolean(id)})
// Without a fingerprint this only checks the folder's list. With the fingerprint from that check, it adds the statements the
// list needs and answers with where each file goes.
export const checkFolder=async(attachments,fingerprint)=>(await request('/api/attachments/import',{method:'POST',body:JSON.stringify(fingerprint?{attachments,apply:true,fingerprint}:{attachments})}))??(()=>{throw new Error('Your session has ended. Sign in again.')})()
