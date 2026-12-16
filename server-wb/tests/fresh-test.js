'use strict';
const fs=require('fs'),vm=require('vm'),assert=require('assert/strict');
const event={addListener(){}};
const d={id:'1234567890abcdef',name:'Gold updates',type:'channel',target:'https://whatsapp.com/channel/TestChannel'};
const p={id:'1234567890abcdee',name:'Number',type:'chat',target:'201000000000'};
const c={url:'https://example.com/wb/',token:'a'.repeat(64),tabId:1,accountId:1,approved:[d.target,p.target],paused:false};
let config={...c},view={ready:true,names:[d.name],header:d.name,hasDraft:false},calls=[],sendCount=0,navigations=0,jobDestination=d,mode='observed',failFetch=false;
const chrome={runtime:{id:'test',onInstalled:event,onStartup:event,onMessage:event},alarms:{onAlarm:event,get:async()=>({})},storage:{local:{get:async()=>({...config}),set:async()=>{}}},tabs:{get:async()=>({url:'https://web.whatsapp.com/'}),update:async()=>{navigations++;throw Error('navigation forbidden');},reload:async()=>{navigations++;throw Error('reload forbidden');},sendMessage:async(id,m)=>{if(m.type==='inspect')return view;if(m.type==='send'){const authorization=await vm.runInContext('authorizeSend(authMessage,authSender)',Object.assign(ctx,{authMessage:{id:m.job.id,lease:m.job.lease},authSender:{id:'test',frameId:0,tab:{id},url:'https://web.whatsapp.com/'}}));assert.equal(authorization.authorized,true);sendCount++;if(m.job.destination.type==='chat'&&!view.names.includes(m.job.destination.target))return {status:'failed',detail:'search result not verified'};assert.equal(m.job.message,'[اختبار إرسال HA]\nLatest');return {status:mode,detail:mode};}}}};
const fetch=async(u,opt)=>{const a=u.searchParams.get('action'),b=JSON.parse(opt.body);calls.push([a,b]);let data={ok:true};if(a==='worker_test_destinations')data={destinations:[d,p,{...d,id:'other',name:'Forbidden',target:'https://whatsapp.com/channel/Forbidden'}]};if(a==='worker_test_send'){if(failFetch)return {ok:false,json:async()=>({error:'API unavailable'})};data={job:{id:'1',lease:'lease',destination:jobDestination,message:'[اختبار إرسال HA]\nLatest'}};}return {ok:true,json:async()=>data};};
const ctx=vm.createContext({chrome,fetch,URL,AbortSignal,console});vm.runInContext(fs.readFileSync(__dirname+'/../extension/worker.js','utf8'),ctx);
const run=s=>vm.runInContext(s,ctx);ctx.d=d;ctx.p=p;
function check(b,label){assert.ok(b,label);console.log('PASS '+label);}
(async()=>{
 const list=await run('testDestinations()');check(list.destinations.length===2,'server destinations filtered by local approval');
 calls=[];let r=await run('testSend(d)');check(r.result==='observed'&&sendCount===1,'fresh test dispatches actual job');check(calls.map(x=>x[0]).join(',')==='worker_test_send,worker_start,worker_ack','only explicit test claimed, no ordinary queue processing');check(calls[2][1].status==='observed','observed result acknowledged');
 jobDestination=p;calls=[];r=await run('testSend(p)');check(r.result==='failed'&&sendCount===2&&navigations===0,'hidden number reaches search-capable content script without navigation');
 view={...view,names:[p.target],header:p.target};r=await run('testSend(p)');check(r.result==='observed'&&sendCount===3&&navigations===0,'visible number sent without reload');
 config={...c,approved:[]};calls=[];r=await run('testSend(d)');check(!r.result&&calls.length===0&&sendCount===3,'unapproved destination blocked before server call');
 config={...c};jobDestination=p;calls=[];r=await run('testSend(d)');check(r.result==='failed'&&sendCount===3&&calls[1][1].status==='failed','changed destination blocked');
 failFetch=true;calls=[];r=await run('testSend(d)');check(r.status==='API unavailable'&&sendCount===3,'failed fresh API fetch sends nothing');
 failFetch=false;jobDestination=d;view={ready:true,names:[d.name],header:d.name,hasDraft:false};mode='unknown';r=await run('testSend(d)');check(r.result==='unknown'&&sendCount===4&&navigations===0,'uncertain send not retried');
})().catch(e=>{console.error(e);process.exitCode=1;});
