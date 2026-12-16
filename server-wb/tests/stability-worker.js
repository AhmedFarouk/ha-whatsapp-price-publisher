'use strict';
const fs=require('fs'),vm=require('vm'),assert=require('node:assert/strict');
const event={addListener(){}};const data={deviceId:'device',accountId:17};let last;
const ctx=vm.createContext({URL,AbortSignal,console,chrome:{runtime:{id:'test',onInstalled:event,onStartup:event,onMessage:event},alarms:{onAlarm:event,get:async()=>({})},storage:{local:{get:async()=>({...data}),set:async v=>Object.assign(data,v)}}},fetch:async(u,options)=>{last=options;return {ok:true,json:async()=>({ok:true})};}});
vm.runInContext(fs.readFileSync(__dirname+'/../extension/worker.js','utf8'),ctx);
(async()=>{
 ctx.c={url:'https://example.invalid/',token:'a'.repeat(64),accountId:17,deviceId:'device'};
 await vm.runInContext("request(c,'worker_tick')",ctx);assert.equal(last.headers['X-HA-Account'],'17');console.log('PASS bound account sent with worker request');
 ctx.c.accountId=18;await assert.rejects(vm.runInContext("request(c,'worker_tick')",ctx),/ACCOUNT/);console.log('PASS changed local account rejected');
 const approval=vm.runInContext("approved({approved:['https://whatsapp.com/channel/Test']},{type:'channel',target:'https://whatsapp.com/channel/Test'})",ctx);assert.equal(approval,true);
})().catch(e=>{console.error(e);process.exitCode=1;});
