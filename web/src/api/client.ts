// Adaptor browser untuk NR-DOC-011. Tanpa token persisten atau pengulangan otomatis.
import {operations} from './contract.ts'
import type {
  Login, LoginInput, ChallengeInput, Me, Record as Result, Ticket, TicketPage,
  CreateTicketInput, File as Media, FileUpload, RevokeSessionInput,
  WithdrawMandateInput, Problem
} from './contract.ts'

type Operation = keyof typeof operations
type Options = {id?:string, mandate?:string, key?:string, body?:object, query?:string}
type Filters = {site_id:string, q?:string, state?:string, cursor?:string, limit?:number}
const uuid = (value?:string) => {
  if (!value || !/^[a-f0-9]{8}-(?:[a-f0-9]{4}-){3}[a-f0-9]{12}$/i.test(value)) throw Error('UUID diperlukan')
  return value
}
function token() {
  return document.cookie.split(/;\s*/).find(item=>item.startsWith('XSRF-TOKEN='))?.slice(11)
}
export class ApiFailure extends Error {
  status: number
  code: string
  trace_id?:string
  retryable:boolean
  constructor(status:number, issue:Partial<Problem> = {}) {
    super('Permintaan gagal ('+status+')')
    this.status=status
    this.code=issue.code ?? 'UNEXPECTED_RESPONSE'
    this.trace_id=issue.trace_id
    this.retryable=issue.retryable === true
  }
}
export function client(send:typeof fetch = globalThis.fetch.bind(globalThis), readToken:()=>string|undefined = token) {
  let generation=0
  // Panggil saat berganti akun/mandat. UI juga harus membersihkan data tampilan.
  const reset=()=>{generation++}
  async function call<T>(name:Operation, opt:Options={}):Promise<T> {
    const start=generation
    const spec=operations[name]
    const path=spec.path.replace(/\{\w+\}/g,()=>uuid(opt.id))+(opt.query?'?'+opt.query:'')
    const headers=new Headers({Accept:name==='openEvidence'?'application/octet-stream, application/problem+json':'application/json, application/problem+json'})
    for (const h of spec.headers) {
      if(h==='X-XSRF-TOKEN'){
        const value=readToken()
        if(!value) throw Error('Ambil cookie CSRF dahulu')
        headers.set(h,decodeURIComponent(value))
      } else headers.set(h,uuid(h==='X-Mandate-Id'?opt.mandate:opt.key))
    }
    let body:BodyInit|undefined
    if(opt.body instanceof FormData) body=opt.body
    else if(opt.body){headers.set('Content-Type','application/json');body=JSON.stringify(opt.body)}
    const response=await send(path,{method:spec.method,mode:'same-origin',credentials:'same-origin',redirect:'error',cache:'no-store',headers,body})
    const check=()=>{if(generation!==start) throw Error('Konteks telah berganti')}
    check()
    const mime=response.headers.get('content-type')?.split(';')[0].trim().toLowerCase()
    if(response.status!==spec.status){
      const problem=mime==='application/problem+json'?await response.json().catch(()=>({})): {}
      check()
      if(response.status===401)reset()
      throw new ApiFailure(response.status,problem ?? {})
    }
    if(spec.status===204)return undefined as T
    const binary=name==='openEvidence'
    if(mime!==(binary?'application/octet-stream':'application/json'))throw new ApiFailure(response.status)
    const result=binary?await response.blob():await response.json()
    check()
    return result as T
  }
  return {
    reset,
    csrfCookie:()=>call<void>('csrfCookie'),
    login:(body:LoginInput)=>{reset();return call<Login>('login',{body})},
    challenge:(body:ChallengeInput)=>call<Me>('challenge',{body}),
    me:()=>call<Me>('me'),
    logout:()=>{reset();return call<void>('logout').finally(reset)},
    revokeSession:(mandate:string,key:string,id:string,body:RevokeSessionInput)=>call<Result>('revokeSession',{mandate,key,id,body}),
    withdrawMandate:(mandate:string,key:string,id:string,body:WithdrawMandateInput)=>call<Result>('withdrawMandate',{mandate,key,id,body}),
    createTicket:(mandate:string,key:string,body:CreateTicketInput)=>call<Ticket>('createTicket',{mandate,key,body}),
    listTickets:(mandate:string,filters:Filters)=>{
      const params=new URLSearchParams({site_id:uuid(filters.site_id)})
      const {limit}=filters
      if(limit!==undefined && (!Number.isInteger(limit)||limit<1||limit>100))throw Error('Limit 1–100')
      for(const key of ['q','state','cursor','limit'] as const){
        const v=filters[key]
        if(v!==undefined)params.set(key,String(v))
      }
      return call<TicketPage>('listTickets',{mandate,query:params.toString()})
    },
    getTicket:(mandate:string,id:string)=>call<Ticket>('getTicket',{mandate,id}),
    upload:(mandate:string,key:string,input:Omit<FileUpload,'source'|'purpose'>)=>{
      if(!/^[0-9a-f]{64}$/.test(input.sha256))throw Error('Periksa SHA-256')
      const body=new FormData()
      body.set('site_id',uuid(input.site_id))
      body.set('purpose','ticket')
      body.set('sha256',input.sha256)
      body.set('file',input.file,'foto')
      return call<Media>('upload',{mandate,key,body})
    },
    fileStatus:(mandate:string,id:string)=>call<Media>('fileStatus',{mandate,id}),
    openEvidence:(mandate:string,id:string)=>call<Blob>('openEvidence',{mandate,id})
  }
}
