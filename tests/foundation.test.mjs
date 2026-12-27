import test from 'node:test'
import assert from 'node:assert/strict'
import {readFileSync} from 'node:fs'
import {createHash} from 'node:crypto'
import {client,ApiFailure} from '../web/src/api/client.ts'
import {operations} from '../web/src/api/contract.ts'
const file=name=>readFileSync(new URL('../contracts/'+name, import.meta.url))
const b=JSON.parse(file('baseline.json'))
const m='a0000000-1111-4222-8333-000000000042',site_id='a0000000-1111-4222-8333-000000000001'
const key='a0000000-1111-4222-8333-000000000003',id='a0000000-1111-4222-8333-000000000002'
const input={site_id,symptom:'Pompa air berhenti',impact:'Dapur tidak mendapat air'}
const ticket={...input,id,number:'TKT-UJI-001',state:'reported',revision:1,first_report_at:'2026-12-27T09:00:00+08:00'}
const me={name:'Uji',person_id:id,roles:[]}, record={id,state:'revoked',revision:2}
const blob=new Blob(['sintetis'])
const data={site_id,sha256:createHash('sha256').update('sintetis').digest('hex'),file:blob}
const cases={
  csrfCookie:[[],null],login:[[{login:'ko@example.invalid',password:'khusus-uji'}],{state:'mfa_required',challenge_id:id}],
  challenge:[[{challenge_id:id,code:'123456'}],me],me:[[],me],logout:[[],null],
  revokeSession:[[m,key,id,{reason:'uji'}],record],withdrawMandate:[[m,key,id,{base_revision:1,reason:'uji'}],record],
  createTicket:[[m,key,input],ticket],listTickets:[[m,{site_id,q:'a & b',limit:25}],{items:[ticket]}],
  getTicket:[[m,id],ticket],upload:[[m,key,data],{id,state:'quarantine'}],
  fileStatus:[[m,id],{id,state:'verified'}],openEvidence:[[m,id],blob]
}
test('Sidik YAML acuan dan pemetaan 13 operasi',()=>{
 assert.equal(createHash('sha256').update(file(b.file)).digest('hex'),b.sha256)
 assert.equal(Object.keys(cases).length,13)
 assert.deepEqual(Object.keys(cases),Object.keys(b.selected))
 assert.deepEqual(operations,b.selected)
})
for (const [name,[args,reply]] of Object.entries(cases))test(name+' | bentuk permintaan dan pembacaan respons tiruan',async()=>{
 const spec=b.selected[name]
 let calls=0
 const api=client(async (url,init)=>{
  calls++
  const parsed=new URL(url,'https://nata-raksa.invalid')
  assert.equal(parsed.pathname,spec.path.replace(/\{\w+\}/g,id))
  assert.equal(init.method,spec.method)
  assert.equal(init.credentials,'same-origin')
  assert.equal(init.cache,'no-store')
  for(const [header,v] of Object.entries({'X-XSRF-TOKEN':'uji=','X-Mandate-Id':m,'Idempotency-Key':key})){
    assert.equal(init.headers.get(header),spec.headers.includes(header)?v:null)
  }
  if(name==='listTickets')assert.deepEqual(Object.fromEntries(parsed.searchParams),{site_id,q:'a & b',limit:'25'})
  if(name==='upload'){
    assert.equal(init.headers.has('Content-Type'),false)
    assert.equal(init.body.get('purpose'),'ticket')
    assert.equal(init.body.get('site_id'),site_id)
    assert.equal(init.body.get('sha256'),data.sha256)
    assert.equal(await init.body.get('file').text(),'sintetis')
  }else if(init.method==='POST' && name!=='logout') assert.deepEqual(JSON.parse(init.body),args.at(-1))
  if(reply===null)return new Response(null,{status:204})
  if(reply===blob)return new Response(blob,{headers:{'Content-Type':'application/octet-stream'}})
  return Response.json(reply,{status:spec.status})
 },()=> 'uji%3D')
 const result=await api[name](...args)
 assert.equal(calls,1)
 if(reply===blob)assert.equal(await result.text(),'sintetis')
 else assert.deepEqual(result,reply??undefined)
})
test('Tidak mengirim POST tanpa CSRF',async()=>{await assert.rejects(client(assert.fail,()=>undefined).login({}),/CSRF/)})
test('Mandat atau kunci kosong menghentikan pengiriman',async()=>{
 const api=client(assert.fail,()=> 'uji')
 await assert.rejects(api.createTicket('',key,input),/UUID/)
 await assert.rejects(api.createTicket(m,'',input),/UUID/)
})
test('Rentang limit dan kewajiban site_id',()=>{
 const api=client(assert.fail)
 for(const limit of [0,101,1.5])assert.throws(()=>api.listTickets(m,{site_id,limit}),/Limit/)
 assert.throws(()=>api.listTickets(m,{}),/UUID/)
})
test('Respons terlambat tidak dibuka setelah reset',async()=>{
 const api=client(async()=>{api.reset();return Response.json(ticket)})
 await assert.rejects(api.getTicket(m,id),/Konteks/)
})
for(const status of [401,403,404,409,422,503])test('Galat '+status+' diteruskan tanpa percobaan otomatis',async()=>{
 let count=0
 const api=client(async()=>{count++;return Response.json({type:'urn:uji',title:'Uji',detail:'uji',status,code:'UJI',trace_id:id,retryable:status===503},{status,headers:{'Content-Type':'application/problem+json'}})},()=> 'uji')
 await assert.rejects(api.createTicket(m,key,input),e=>e instanceof ApiFailure && e.status===status && e.trace_id===id && e.retryable===(status===503))
 assert.equal(count,1)
})
test('Konten HTML tidak dikembalikan sebagai foto',async()=>{
 const api=client(async()=>new Response('<html>',{headers:{'Content-Type':'text/html'}}))
 await assert.rejects(api.openEvidence(m,id),ApiFailure)
})
test('Permintaan ulang mempertahankan kunci dan isi dari pemanggil',async()=>{
 const seen=[]
 const api=client(async(_,i)=>{seen.push([i.headers.get('Idempotency-Key'),i.body]);if(seen.length===1)throw Error('putus');return Response.json(ticket,{status:201})},()=> 'uji')
 await assert.rejects(api.createTicket(m,key,input),/putus/)
 await api.createTicket(m,key,input)
 assert.deepEqual(seen[0],seen[1])
})
