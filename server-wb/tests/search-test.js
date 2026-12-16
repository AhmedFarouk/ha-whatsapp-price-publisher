'use strict';
const fs=require('fs'),vm=require('vm'),assert=require('assert');
const event={addListener(){}};
const src=fs.readFileSync(__dirname+'/../extension/whatsapp.js','utf8');
const d={type:'chat',target:'201004339362'};
function fixture({initial='',results=[],visible=[],header='',missing=false,wrongHeader=false,verifiedPhone=''}={}){
 let query=initial,opened=header,clicked=0,writes=[];
 const wrap=names=>names.map(name=>({name,row:{click(){clicked++;opened=wrongHeader?'Wrong recipient':name;}}}));
 const a=wrap(visible),b=wrap(results),box={};
 const ctx=vm.createContext({chrome:{runtime:{id:'test',onMessage:event}},setTimeout:r=>{r();},console});
 vm.runInContext(src,ctx);
 Object.assign(ctx,{dest:d,getRows:()=>query?b:a,getBox:()=>missing?null:box,getQuery:()=>query,setQuery:(_,q)=>{query=q;writes.push(q);},getHeader:()=>opened?[opened]:[],getPanel:(number,name)=>verifiedPhone===number&&name===opened?{}:null,getTitle:()=>({click(){}}),mockUntil:async fn=>{for(let i=0;i<8;i++){const v=fn();if(v)return v;}return null;}});
 vm.runInContext('rows=getRows;sidebarSearch=getBox;searchText=getQuery;writeSearch=setQuery;headerNames=getHeader;panelEvidence=getPanel;headerTitle=getTitle;composer=()=>({});until=mockUntil;',ctx);
 return {run:(dest=d)=>{ctx.dest=dest;return vm.runInContext('openDestination(dest)',ctx)},state:()=>({query,opened,clicked,writes})};
}
(async()=>{
 let f=fixture({results:['+20 100 433 9362']});await f.run();assert.deepEqual(f.state(),{query:'',opened:'+20 100 433 9362',clicked:1,writes:[d.target,'']});console.log('PASS exact international number found by sidebar search');
 f=fixture({results:['Saved Contact']});await assert.rejects(f.run(),/تعذر إثبات الرقم/);assert.equal(f.state().clicked,1);assert.equal(f.state().query,'');console.log('PASS saved name never substituted for unverified phone');
 f=fixture({results:['+20 100 433 9362','201004339362']});await assert.rejects(f.run(),/متعددة/);assert.equal(f.state().clicked,0);console.log('PASS duplicate results blocked');
 f=fixture({initial:'personal search',results:['Other contact']});await assert.rejects(f.run(),/مستخدمة/);assert.equal(f.state().query,'personal search');assert.equal(f.state().writes.length,0);console.log('PASS existing user search preserved');
 f=fixture({missing:true});await assert.rejects(f.run(),/خانة البحث/);console.log('PASS missing sidebar search fails safely');
 f=fixture({results:[d.target],wrongHeader:true});await assert.rejects(f.run(),/تعذر التحقق/);assert.equal(f.state().query,'');console.log('PASS mismatched header blocked');
 f=fixture({visible:[d.target]});await f.run();assert.equal(f.state().writes.length,0);console.log('PASS visible destination opens without search');
 f=fixture({results:['Saved Contact'],verifiedPhone:d.target});await f.run();assert.equal(f.state().opened,'Saved Contact');console.log('PASS number verified from current contact info');
 f=fixture({header:'Saved Contact',verifiedPhone:d.target});await f.run();assert.equal(f.state().clicked,0);assert.equal(f.state().writes.length,0);console.log('PASS already open verified contact sends without navigation');
 f=fixture({results:['Saved Contact','Other Contact'],verifiedPhone:d.target});await assert.rejects(f.run(),/لم يجد بحث واتساب/);assert.equal(f.state().clicked,0);console.log('PASS ambiguous name results blocked');
 f=fixture({results:['مهندس احمد']});await f.run({type:'web',name:'مهندس احمد'});assert.equal(f.state().opened,'مهندس احمد');console.log('PASS exact approved contact name can be searched');
})().catch(e=>{console.error(e);process.exitCode=1;});
