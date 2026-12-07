import { test } from 'node:test'
import assert from 'node:assert/strict'
import { entryPath, fileUrl, folderFiles, isPicture, kindsText, namedFiles, periodText, purchasePhoto, readAttachmentFile, sha256, sizeText, withHashes } from './attachments.js'

const file = (id, mime='image/jpeg') => ({ id:String(id), mime_type:mime, file_name:`f${id}` })

test('pictures are the types every browser draws', () => {
  assert.equal(isPicture(file(1)), true)
  assert.equal(isPicture(file(2,'image/webp')), true)
  assert.equal(isPicture(file(3,'application/pdf')), false)
  assert.equal(isPicture(file(4,'image/heic')), false)
  assert.equal(isPicture(null), false)
})

test('a file’s address asks for a preview or a download', () => {
  assert.equal(fileUrl(7), '/api/attachments/7/file')
  assert.equal(fileUrl(7,{preview:true}), '/api/attachments/7/file?preview=1')
  assert.equal(fileUrl(7,{download:true}), '/api/attachments/7/file?download=1')
})

test('sizes read in bytes, KB or MB', () => {
  assert.equal(sizeText(900), '900 B')
  assert.equal(sizeText(93664), '91 KB')
  assert.equal(sizeText(2002744), '1.9 MB')
  assert.equal(sizeText(65*1024*1024), '65 MB')
})

test('a purchase shows its main item’s photo, then another item’s, then its receipt', () => {
  const main={ name:'Moto', files:[file(1,'application/pdf'),file(2)] }
  assert.deepEqual(purchasePhoto({ items:[main], files:[file(9)] }, main), { file:file(2), kind:'photo' })
  assert.deepEqual(purchasePhoto({ items:[{ files:[] },{ files:[file(3)] }], files:[file(9)] }, { files:[] }), { file:file(3), kind:'photo' })
  assert.deepEqual(purchasePhoto({ items:[{ files:[] }], files:[file(8,'application/pdf'),file(9)] }, null), { file:file(9), kind:'receipt' })
  assert.equal(purchasePhoto({ items:[], files:[file(8,'application/pdf')] }, null), null)
  assert.equal(purchasePhoto({ items:[{}] }, null), null)
})

test('a period reads as a range, or as its closing day', () => {
  assert.equal(periodText('2024-05-01','2024-05-31'), 'May 1 – May 31, 2024')
  assert.equal(periodText('2023-12-15','2024-01-14'), 'Dec 15, 2023 – Jan 14, 2024')
  assert.equal(periodText(null,'2024-05-31'), 'Closed May 31, 2024')
})

test('attachments.json is checked only for being a list of attachments', () => {
  assert.deepEqual(readAttachmentFile('﻿{"format":"fluent-attachments","version":1,"attachments":[{"file":"a.jpg"}]}'), [{ file:'a.jpg' }])
  assert.deepEqual(readAttachmentFile('[{"file":"a.jpg"}]'), [{ file:'a.jpg' }])
  assert.throws(()=>readAttachmentFile('{'), /isn’t valid JSON/)
  assert.throws(()=>readAttachmentFile('{"format":"fluent-purchases","purchases":[]}'), /isn’t a Fluent attachments list/)
  assert.throws(()=>readAttachmentFile('{"format":"fluent-attachments","version":2,"attachments":[{}]}'), /newer version/)
  assert.throws(()=>readAttachmentFile('{"attachments":[]}'), /lists no files/)
  assert.throws(()=>readAttachmentFile(JSON.stringify({ attachments:Array(5001).fill({}) })), /5,001 files/)
})

test('a folder’s files are found by their path inside it, hidden ones left out', () => {
  const picked=[
    { name:'attachments.json', webkitRelativePath:'Fluent files/attachments.json', size:10 },
    { name:'0001.jpg', webkitRelativePath:'Fluent files/Scans/0001.jpg', size:20 },
    { name:'.DS_Store', webkitRelativePath:'Fluent files/.DS_Store', size:1 },
    { name:'x.jpg', webkitRelativePath:'Fluent files/.trash/x.jpg', size:1 },
  ]
  const { byPath, list }=folderFiles(picked)
  assert.equal(list, picked[0])
  assert.deepEqual([...byPath.keys()], ['attachments.json','Scans/0001.jpg'])
  assert.equal(entryPath(' Scans\\0001.jpg '), 'Scans/0001.jpg')
  const entries=[{ file:'Scans/0001.jpg', transaction:1 },{ file:'Scans\\0001.jpg', purchase:{} },{ file:'Scans/0002.jpg', transaction:2 },'bad']
  assert.deepEqual([...namedFiles(entries, byPath).keys()], ['Scans/0001.jpg'])
  const hashes=new Map([['Scans/0001.jpg','ab'.repeat(32)]])
  assert.deepEqual(withHashes(entries, hashes, byPath), [
    { file:'Scans/0001.jpg', transaction:1, sha256:'ab'.repeat(32), size:20 },
    { file:'Scans\\0001.jpg', purchase:{}, sha256:'ab'.repeat(32), size:20 },
    { file:'Scans/0002.jpg', transaction:2, sha256:null, size:null },
    'bad',
  ])
})

test('a file’s hash is its SHA-256 in hex', async () => {
  assert.equal(await sha256(new Blob(['abc'])), 'ba7816bf8f01cfea414140de5dae2223b00361a396177a9cb410ff61f20015ad')
})

test('what a folder holds reads as a sentence, the biggest group first', () => {
  assert.equal(kindsText({ receipt:122, photo:540, statement:156 }), '540 photos, 156 statements and 122 receipts')
  assert.equal(kindsText({ receipt:1 }), '1 receipt')
  assert.equal(kindsText({}), 'nothing')
})
