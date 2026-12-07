import { useQuery } from '@tanstack/react-query'; import { request } from './client'
const sessionEnded = () => { throw new Error('Your session has ended. Sign in again.') }
// Rules say what a bank line's text means. A statement check uses them to name the lines it adds.
export const useRules=()=>useQuery({queryKey:['rules'],queryFn:async()=>(await request('/api/rules'))??sessionEnded()})
export const createRule=rule=>request('/api/rules',{method:'POST',body:JSON.stringify(rule)})
export const saveRule=(id,rule)=>request(`/api/rules/${id}`,{method:'POST',body:JSON.stringify(rule)})
export const deleteRule=id=>request(`/api/rules/${id}/delete`,{method:'POST'})
// Like the other imports: without a fingerprint this only checks the file, and with it, it saves what that check found.
export const importRules=async(file,fingerprint)=>(await request('/api/rules/import',{method:'POST',body:JSON.stringify(fingerprint?{file,apply:true,fingerprint}:{file})}))??sessionEnded()
