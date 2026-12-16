'use strict';
const fs=require('fs'),vm=require('vm'),assert=require('node:assert/strict');
const event={addListener(){}}; const data={}; let mode='reject',requests=0;
const context=vm.createContext({URL,AbortSignal,console,chrome:{runtime:{id:'test',onInstalled:event,onStartup:event,onMessage:event},alarms:{onAlarm:event,get:async()=>({})},storage:{local:{get:async()=>({...data}),set:async v=>Object.assign(data,v)}}},fetch:async()=>{requests++;if(mode==='network')throw Error('offline');return {ok:false,json:async()=>({error:'old acknowledgement',code:'ACK_REJECTED'})}}});
vm.runInContext(fs.readFileSync(__dirname+'/../extension/worker.js','utf8'),context);
context.c={url:'https://example.invalid/',token:'a'.repeat(64),bindingId:'old',deviceId:'test',accountId:1};
const flush=()=>vm.runInContext('flushReceipt(c)',context);
(async()=>{
 const old={url:context.c.url,bindingId:'old',body:{id:1,lease:'x',status:'observed',detail:'test'}};
 data.pendingReceipt=old;await flush();assert.equal(data.pendingReceipt,null);assert.equal(data.quarantinedReceipt,old);assert.equal(requests,1);console.log('PASS terminal ACK rejection clears the processing blocker and preserves review data');
 data.pendingReceipt=old;mode='network';await assert.rejects(flush(),/offline/);assert.equal(data.pendingReceipt,old);console.log('PASS transient network error retains receipt');
 context.c.bindingId='new';const before=requests;await assert.rejects(flush(),/ACK_BINDING_CHANGED/);assert.equal(requests,before);assert.equal(data.pendingReceipt,null);assert.equal(data.quarantinedReceipt,old);console.log('PASS old binding receipt quarantined without cross-account request');
})().catch(e=>{console.error(e);process.exitCode=1;});
