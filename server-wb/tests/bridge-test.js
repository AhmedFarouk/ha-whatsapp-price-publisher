'use strict';
const fs=require('fs'),vm=require('vm'),assert=require('assert');
const event={addListener(){}};
const chrome={runtime:{id:'test',onInstalled:event,onStartup:event,onMessage:event},alarms:{onAlarm:event,get:async()=>({})},storage:{local:{}},tabs:{}};
const ctx=vm.createContext({chrome,URL,console,AbortSignal});
vm.runInContext(fs.readFileSync(__dirname+'/../extension/worker.js','utf8'),ctx);
const checks=[
 ["approved({approved:['+20 1000000000']},{type:'chat',target:'201000000000'})",true],
 ["approved({approved:['Alice']},{type:'chat',target:'201000000000'})",false],
 ["approved({approved:['Gold Updates']},{type:'web',name:'Gold Updates'})",false],
 ["approved({approved:['Gold Updates']},{type:'web',name:'Gold Updates 2'})",false],
 ["phone('Alice 201000000000')",''],
 ["phone('00201000000000')",'201000000000']
];for(const [expr,expected] of checks){assert.strictEqual(vm.runInContext(expr,ctx),expected);console.log('PASS',expr);}
