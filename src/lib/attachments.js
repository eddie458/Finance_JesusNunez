// Files kept with purchases, items, transactions and statements: their addresses, which ones show as pictures, and
// reading a folder whose attachments.json says where each file goes.
import { shortDate } from './dates.js'

export const ATTACHMENT_FORMAT = 'fluent-attachments'
export const ATTACHMENT_VERSION = 1
export const ATTACHMENT_LIMIT = 5000 // the server allows the same
export const LARGEST_ATTACHMENT = 10*1024*1024 // bytes: the server's own limit
export const ACCEPTED_FILES = 'image/jpeg,image/png,image/webp,image/gif,image/heic,image/heif,application/pdf,.heic,.heif'
// Browsers draw these. HEIC shows only in Safari, so it's listed by name like a PDF.
const PICTURES = new Set(['image/jpeg','image/png','image/webp','image/gif'])

export const isPicture = file => PICTURES.has(file?.mime_type)
// A preview is a small JPEG of a large photo when the server can make one, and the photo itself otherwise.
export const fileUrl = (id, { preview=false, download=false }={}) => `/api/attachments/${id}/file${preview?'?preview=1':download?'?download=1':''}`
export function sizeText(bytes) {
  const n=Number(bytes)
  if (n<1024) return `${n} B`
  if (n<1024*1024) return `${Math.round(n/1024)} KB`
  return `${(n/1024/1024).toFixed(n<10*1024*1024?1:0)} MB`
}

// The picture a purchase shows in the list: its main item's photo, then another item's, then its receipt.
export function purchasePhoto(purchase, main) {
  const first=files=>(files??[]).find(isPicture)
  const item=first(main?.files)??(purchase.items??[]).map(i=>first(i.files)).find(Boolean)
  if (item) return { file:item, kind:'photo' }
  const receipt=first(purchase.files)
  return receipt?{ file:receipt, kind:'receipt' }:null
}

// "May 1 – May 31, 2024", or the closing day alone when the statement doesn't say when it started.
export function periodText(start, end) {
  if (!start) return `Closed ${shortDate(end)}`
  const [a,b]=[shortDate(start),shortDate(end)]
  return start.slice(0,4)===end.slice(0,4)?`${a.replace(/, \d{4}$/,'')} – ${b}`:`${a} – ${b}`
}

// Checks only that this is an attachments list. The server checks each entry and finds where it goes.
export function readAttachmentFile(text) {
  let data
  try { data=JSON.parse(text.replace(/^﻿/,'')) } catch (err) { throw new Error(`attachments.json isn’t valid JSON. ${err.message}`) }
  if (!Array.isArray(data)) {
    if (data?.format!==undefined&&data.format!==ATTACHMENT_FORMAT) throw new Error('attachments.json isn’t a Fluent attachments list.')
    if (Number(data?.version)>ATTACHMENT_VERSION) throw new Error('This folder comes from a newer version of Fluent. Reload the page, then try again.')
  }
  const entries=Array.isArray(data)?data:data?.attachments
  if (!Array.isArray(entries)) throw new Error('attachments.json doesn’t have a list of attachments.')
  if (!entries.length) throw new Error('attachments.json lists no files.')
  if (entries.length>ATTACHMENT_LIMIT) throw new Error(`attachments.json lists ${entries.length.toLocaleString('en-US')} files. Attach at most ${ATTACHMENT_LIMIT.toLocaleString('en-US')} at a time.`)
  return entries
}

// A path the way attachments.json writes it, read the way the server reads it.
export const entryPath = value => typeof value==='string'?value.trim().replace(/\\/g,'/'):''

// The chosen folder's files by their path inside it. Browsers name each one from the chosen folder down, like
// "Fluent files/receipts/0001.jpg", so the first folder is dropped. Hidden files like .DS_Store are left out.
export function folderFiles(files) {
  const byPath=new Map(); let list=null
  for (const file of files) {
    const parts=(file.webkitRelativePath||file.name).split('/'); const inside=parts.length>1?parts.slice(1).join('/'):parts[0]
    if (parts.some(p=>p.startsWith('.'))) continue
    byPath.set(inside,file); if (inside==='attachments.json') list=file
  }
  return { byPath, list }
}

// Every file the list names, once, however many entries name it.
export function namedFiles(entries, byPath) {
  const named=new Map()
  for (const entry of entries) { const path=entryPath(entry?.file); if (path&&byPath.has(path)) named.set(path,byPath.get(path)) }
  return named
}

// The list as the server checks it: each entry with the hash and size of its file, or null for a file the folder lacks.
export const withHashes = (entries, hashes, byPath) => entries.map(entry=>{
  if (!entry||typeof entry!=='object'||Array.isArray(entry)) return entry
  const path=entryPath(entry.file); const file=byPath.get(path)
  return { ...entry, sha256:file?hashes.get(path)??null:null, size:file?file.size:null }
})

export async function sha256(blob) {
  const digest=await crypto.subtle.digest('SHA-256',await blob.arrayBuffer())
  return [...new Uint8Array(digest)].map(b=>b.toString(16).padStart(2,'0')).join('')
}

const KIND_NAMES = { receipt:['receipt','receipts'], statement:['statement','statements'], photo:['photo','photos'], invoice:['invoice','invoices'], other:['other file','other files'] }
// "540 photos, 122 receipts and 156 statements"
export function kindsText(byKind) {
  const parts=Object.entries(byKind??{}).filter(([,n])=>n>0).sort((a,b)=>b[1]-a[1]).map(([kind,n])=>`${n.toLocaleString('en-US')} ${(KIND_NAMES[kind]??KIND_NAMES.other)[n===1?0:1]}`)
  return parts.length>1?`${parts.slice(0,-1).join(', ')} and ${parts.at(-1)}`:parts[0]??'nothing'
}
