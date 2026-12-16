'use strict';
const fs=require('node:fs'),vm=require('node:vm'),assert=require('node:assert/strict');
const load=name=>fs.readFileSync(__dirname+'/../extension/'+name,'utf8');
const event={addListener(){}};
(async()=>{
 let url='https://web.whatsapp.com/', injected=0, reads=0;
 const tabContext=vm.createContext({URL,chrome:{
  tabs:{get:async id=>({id,url}),sendMessage:async()=>{
   if(++reads===1)throw Error('Could not establish connection. Receiving end does not exist.');
   return {ready:true};
  }},
  scripting:{executeScript:async command=>{
   assert.equal(command.target.tabId,42);
   assert.equal(command.files[0],'whatsapp.js');
   injected++;
  }}
 }});
 vm.runInContext(load('tab-selection.js'),tabContext);
 assert.equal((await vm.runInContext('inspectWhatsAppTab(42)',tabContext)).ready,true);
 assert.equal(injected,1);
 url='https://example.invalid/';
 await assert.rejects(vm.runInContext('inspectWhatsAppTab(42)',tabContext),/INVALID_TAB/);
 assert.equal(injected,1);

 const storage={};
 let retry=false,ackCount=0;
 const worker=vm.createContext({URL,AbortSignal,chrome:{
  runtime:{id:'test',onMessage:event,onInstalled:event,onStartup:event},
  alarms:{get:async()=>true,onAlarm:event},
  storage:{local:{set:async x=>Object.assign(storage,x),get:async()=>({...storage})}}
 },fetch:async(_u,opts)=>{
  ackCount++;
  assert.equal(JSON.parse(opts.body).status,'observed');
  if(!retry)throw Error('offline');
  return {ok:true,json:async()=>({ok:true})};
 }});
 vm.runInContext(load('worker.js'),worker);
 vm.runInContext("var c={url:'https://example.invalid/',token:'placeholder',accountId:1}, job={id:1,lease:'receipt'}, result={status:'observed',detail:'test'};",worker);
 await assert.rejects(vm.runInContext('acknowledge(c,job,result)',worker),/offline/);
 assert.equal(storage.pendingReceipt.body.id,1);
 retry=true;
 await vm.runInContext('flushReceipt(c)',worker);
 assert.equal(storage.pendingReceipt,null);
 assert.equal(ackCount,2);
 console.log('PASS official-tab reinjection and receipt recovery without resend');
})().catch(error=>{console.error(error);process.exitCode=1;});
