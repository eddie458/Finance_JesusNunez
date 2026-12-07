import { keepPreviousData, useQuery } from '@tanstack/react-query'; import { request } from './client'
const sessionEnded = () => { throw new Error('Your session has ended. Sign in again.') }
export const usePurchases=()=>useQuery({queryKey:['purchases'],queryFn:async()=>(await request('/api/purchases'))??sessionEnded()})
// Without a fingerprint this only checks the file. With the fingerprint from that check, it saves the file, unless checking again would now give a different answer.
export const importPurchases=async(purchases,fingerprint)=>(await request('/api/purchases/import',{method:'POST',body:JSON.stringify(fingerprint?{purchases,apply:true,fingerprint}:{purchases})}))??sessionEnded()
export const deletePurchase=id=>request(`/api/purchases/${id}/delete`,{method:'POST'})
// A purchase added or changed by hand. Each answer is the whole purchase. A new one with a transaction_id is linked to that expense.
export const createPurchase=async purchase=>(await request('/api/purchases',{method:'POST',body:JSON.stringify(purchase)}))??sessionEnded()
export const savePurchase=async(id,purchase)=>(await request(`/api/purchases/${id}`,{method:'POST',body:JSON.stringify(purchase)}))??sessionEnded()
// Without an amount, the link takes what the charge has left, up to what the purchase still needs.
export const linkCharge=(purchaseId,transactionId)=>request(`/api/purchases/${purchaseId}/payments`,{method:'POST',body:JSON.stringify({transaction_id:transactionId})})
export const unlinkCharge=(purchaseId,transactionId)=>request(`/api/purchases/${purchaseId}/payments/${transactionId}/delete`,{method:'POST'})
// Expenses around a purchase's date, to link one to it. They sit under 'transactions', so every save refreshes them.
export const useChargeOptions=(from,to,enabled)=>useQuery({queryKey:['transactions','charges',from,to],queryFn:()=>request('/api/transactions?'+new URLSearchParams({type:'expense',from,to,all:1})),enabled,placeholderData:keepPreviousData})
// The people items were bought for. They sit under 'purchases', so every change to a purchase refreshes them too.
export const usePeople=()=>useQuery({queryKey:['purchases','people'],queryFn:async()=>(await request('/api/people'))??sessionEnded()})
export const addPerson=name=>request('/api/people',{method:'POST',body:JSON.stringify({name})})
export const renamePerson=(id,name)=>request(`/api/people/${id}`,{method:'POST',body:JSON.stringify({name})})
export const deletePerson=id=>request(`/api/people/${id}/delete`,{method:'POST'})
// A share says who an item was for, their part of what it cost, and what they've paid back. Each answer is the whole purchase.
export const addShare=(purchaseId,itemId,share)=>request(`/api/purchases/${purchaseId}/items/${itemId}/shares`,{method:'POST',body:JSON.stringify(share)})
export const saveShare=(id,share)=>request(`/api/shares/${id}`,{method:'POST',body:JSON.stringify(share)})
export const deleteShare=id=>request(`/api/shares/${id}/delete`,{method:'POST'})
// Income around a purchase, to say which one brought a payback. Like the charges, it sits under 'transactions'.
export const useIncomeOptions=(from,to,enabled)=>useQuery({queryKey:['transactions','income',from,to],queryFn:()=>request('/api/transactions?'+new URLSearchParams({type:'income',from,to,all:1})),enabled,placeholderData:keepPreviousData})
