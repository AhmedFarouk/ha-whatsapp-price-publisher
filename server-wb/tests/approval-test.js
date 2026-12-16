'use strict';
const fs=require('fs'),vm=require('vm'),assert=require('assert');
const event={addListener(){}};
const chrome={runtime:{id:'test',onInstalled:event,onStartup:event,onMessage:event},alarms:{onAlarm:event,get:async()=>({})},storage:{local:{}},tabs:{}};
const ctx=vm.createContext({chrome,URL,console,AbortSignal});
vm.runInContext(fs.readFileSync(__dirname+'/../extension/worker.js','utf8'),ctx);
for(const [expr,result] of [
 ["approved({approved:['Huge Amount Services 👍']},{type:'web',name:'Huge Amount Services 👍'})",false],
 ["approved({approved:['Huge Amount Services 👍']},{type:'chat',name:'Huge Amount Services 👍',target:'201000000000'})",false],
 ["approved({approved:['201000000000']},{type:'web',name:'Huge Amount Services 👍'})",false],
 ["approved({approved:['Huge Amount Services']},{type:'web',name:'Huge Amount Services 👍'})",false],
 ["approved({},{type:'web',name:'Huge Amount Services 👍'})",false],
 ["approvalError({type:'chat',target:'201000000000'}).includes('201000000000')",true],
 ["approvalError({type:'web',name:'Huge Amount Services 👍'}).includes('Huge Amount Services 👍')",true]
]){assert.strictEqual(vm.runInContext(expr,ctx),result);console.log('PASS '+expr);}
const dom=vm.createContext({chrome:{runtime:{id:'test',onMessage:event}},setTimeout});
vm.runInContext(fs.readFileSync(__dirname+'/../extension/whatsapp.js','utf8'),dom);
vm.runInContext("rows=()=>[{name:'Unique 👍'},{name:'Repeated'},{name:'Repeated'}]",dom);
assert.strictEqual(vm.runInContext('JSON.stringify(uniqueNames())',dom),'["Unique 👍"]');console.log('PASS unique names exclude duplicate visible rows');
assert.strictEqual(vm.runInContext("match({type:'chat',target:'201000000000'},'Unique 👍')",dom),false);console.log('PASS no unverified phone/name fallback');
