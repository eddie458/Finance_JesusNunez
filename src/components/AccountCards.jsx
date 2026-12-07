import { useState } from 'react'
import { CreditCard, Trash2 } from 'lucide-react'
import { useQueryClient } from '@tanstack/react-query'
import { addCard, deleteCard, useAccounts } from '../api/accounts'
import { cardText } from '../lib/rules'

// The cards that spend from an account, by their last four digits. It sits inside the account's form, so its controls
// are buttons, and Enter in its fields adds the card instead of saving the form.
export function AccountCards({ account }) {
  const queryClient=useQueryClient(); const {data:accounts}=useAccounts()
  const cards=(accounts?.find(a=>String(a.id)===String(account.id))??account).cards??[]
  const [last4,setLast4]=useState(''); const [label,setLabel]=useState(''); const [error,setError]=useState(''); const [busy,setBusy]=useState(false)
  async function add() {
    if (!/^\d{4}$/.test(last4)) return setError('Enter the card’s last four digits.')
    setBusy(true); setError('')
    try { await addCard(account.id,{last4,label:label.trim()}); await queryClient.invalidateQueries({queryKey:['accounts']}); setLast4(''); setLabel('') }
    catch (err) { setError(err.message) } finally { setBusy(false) }
  }
  async function remove(card) {
    if (!confirm(`Remove the card ending ${card.last4} from ${account.name}? Your transactions and purchases stay as they are.`)) return
    setBusy(true); setError('')
    try { await deleteCard(card.id); await queryClient.invalidateQueries({queryKey:['accounts']}) } catch (err) { setError(err.message) } finally { setBusy(false) }
  }
  const enter=e=>{if(e.key==='Enter'){e.preventDefault();add()}}
  return <section className="account-cards" aria-labelledby="account-cards-title">
    <h3 id="account-cards-title">Cards</h3>
    <p className="field-help">The last four digits of each card that spends from this account. A store order paid with one suggests this account’s charges first.</p>
    {cards.length>0&&<ul className="card-list">{cards.map(c=><li key={c.id} className="card-row">
      <CreditCard size={17} strokeWidth={2.2} aria-hidden="true"/><span>{cardText(c)}</span>
      <button type="button" className="icon-button" title="Remove card" aria-label={`Remove the card ending ${c.last4}`} disabled={busy} onClick={()=>remove(c)}><Trash2 size={15}/></button>
    </li>)}</ul>}
    <div className="card-add">
      <input value={last4} onChange={e=>{setLast4(e.target.value.replace(/\D/g,'').slice(0,4));setError('')}} onKeyDown={enter} inputMode="numeric" autoComplete="off" placeholder="Last 4" aria-label="The card’s last four digits"/>
      <input value={label} onChange={e=>{setLabel(e.target.value);setError('')}} onKeyDown={enter} maxLength={60} autoComplete="off" placeholder="Name it, like Digital" aria-label="A name for the card, if you like"/>
      <button type="button" className="button secondary small" disabled={busy} onClick={add}>Add card</button>
    </div>
    {error&&<p className="error">{error}</p>}
  </section>
}
