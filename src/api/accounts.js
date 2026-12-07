import { useQuery } from '@tanstack/react-query'; import { request } from './client'
export const useAccounts=()=>useQuery({queryKey:['accounts'],queryFn:()=>request('/api/accounts')})
export const createAccount=data=>request('/api/accounts',{method:'POST',body:JSON.stringify(data)})
export const updateAccount=(id,data)=>request(`/api/accounts/${id}`,{method:'PATCH',body:JSON.stringify(data)})
export const updateBalance=(id,data)=>request(`/api/accounts/${id}/balance`,{method:'POST',body:JSON.stringify(data)})
export const deleteAccount=id=>request(`/api/accounts/${id}/delete`,{method:'POST'})
// Statements sit under the accounts key, so they refresh whenever balances can change.
export const useStatements=accountId=>useQuery({queryKey:['accounts','statements',accountId],queryFn:()=>request('/api/statements?'+new URLSearchParams({account_id:accountId}))})
export const createStatement=data=>request('/api/statements',{method:'POST',body:JSON.stringify(data)})
export const deleteStatement=id=>request(`/api/statements/${id}/delete`,{method:'POST'})
const sessionEnded = () => { throw new Error('Your session has ended. Sign in again.') }
// Checking statement files, like an import: without a fingerprint this only checks them. With the fingerprint from that
// check, it saves them, unless checking again would now give a different answer. unmatch lists lines the person says
// match nothing in Fluent, which changes the answer; skip lists new lines to leave out when saving.
export const checkStatements=async(statements,{unmatch=[],fingerprint,skip=[]}={})=>(await request('/api/statements/check',{method:'POST',body:JSON.stringify(fingerprint?{statements,unmatch,apply:true,fingerprint,skip}:{statements,unmatch})}))??sessionEnded()
// Card endings: which account a card spends from. They come back with the accounts.
export const addCard=(accountId,card)=>request(`/api/accounts/${accountId}/cards`,{method:'POST',body:JSON.stringify(card)})
export const deleteCard=id=>request(`/api/cards/${id}/delete`,{method:'POST'})
