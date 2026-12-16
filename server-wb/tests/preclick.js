'use strict';
const vm=require('node:vm'),fs=require('node:fs'),assert=require('node:assert/strict');
const ctx=vm.createContext({console,setTimeout,document:{addEventListener(){},removeEventListener(){}}});
vm.runInContext(fs.readFileSync(__dirname+'/../shared/whatsapp-core.js','utf8'),ctx);
let content='',clicks=0,verified=true,authorized=false,events=[];
const box={};ctx.getBox=()=>box;ctx.getText=()=>content;ctx.setText=(_,v)=>{content=v;};ctx.getVerified=()=>verified;ctx.click=()=>{clicks++;events.push('click');content='';};
ctx.authorize=async()=>{events.push('authorize');return authorized;};ctx.dest={type:'chat',target:'201000000000'};
vm.runInContext("ready=()=>true;composer=getBox;text=getText;openDestination=async()=>{};headerOK=getVerified;insertMessage=setText;sendButton=()=>({click});messageRows=()=>[];outgoing=()=>new Map([['new','Test text']]);until=async fn=>fn();",ctx);
(async()=>{
 let r=await vm.runInContext("send({destination:dest,message:'Test text'},authorize)",ctx);assert.equal(clicks,0);assert.equal(r.status,'failed');console.log('PASS server refusal prevents click');
 content='';authorized=true;events=[];r=await vm.runInContext("send({destination:dest,message:'Test text'},authorize)",ctx);assert.equal(r.status,'observed');assert.deepEqual(events,['authorize','click']);console.log('PASS authorization occurs immediately before click');
 content='';ctx.authorize=async()=>{verified=false;return true;};r=await vm.runInContext("send({destination:dest,message:'Test text'},authorize)",ctx);assert.equal(r.status,'failed');assert.equal(clicks,1);console.log('PASS destination rechecked after server authorization');
})().catch(e=>{console.error(e);process.exitCode=1;});
