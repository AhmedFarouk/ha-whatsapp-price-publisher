'use strict';
const fs=require('node:fs');
const vm=require('node:vm');
const assert=require('node:assert/strict');
const load=name=>fs.readFileSync(__dirname+'/../extension/'+name,'utf8');
const event={addListener(){}};
const content=vm.createContext({chrome:{runtime:{onMessage:event}}});
vm.runInContext(load('whatsapp.js'),content);
const run=code=>vm.runInContext(code,content);
assert.equal(run("publicationLink('channel','https://www.whatsapp.com/channel/MyPublicChannel/')"),'channel/MyPublicChannel');
assert.equal(run("publicationLink('group','https://chat.whatsapp.com/MyInviteCode')"),'group/MyInviteCode');
assert.equal(run("publicationLink('group','https://whatsapp.com/channel/MyPublicChannel')"),'');
assert.equal(run("publicationLink('channel','https://whatsapp.com.evil.test/channel/MyPublicChannel')"),'');
assert.equal(run("publicationLink('channel','https://whatsapp.com/channel/MyPublicChannel/12')"),'');
const displayedLink={isConnected:true,getClientRects:()=>[{}],closest:()=>null,getAttribute:()=>null,
 textContent:'https://whatsapp.com/channel/MyPublicChannel'};
content.liveChannelDrawer={querySelectorAll(selector){
 return selector.includes('[data-testid="newsletter-link-drawer-copyable-link"]')?[displayedLink]:[];
}};
assert.equal(JSON.stringify(run("publicationLinks(liveChannelDrawer,'channel')")),'["channel/MyPublicChannel"]');
console.log('PASS WhatsApp channel URL is read from copyable text with no href');
const title='Elbiady Jewelry - البياضي للمجوهرات';
const node=(attrs,innerText)=>({
 isConnected:true,innerText,getClientRects:()=>[{}],closest:()=>null,contains:()=>false,
 getAttribute:name=>attrs[name]??null,querySelector:()=>null
});
const titleNode=node({},title);
const infoButton=node({'aria-labelledby':'channel-info-button current-channel-name',title:'Channel info'},'');
const titleContainer={contains:e=>e===titleNode,querySelector:()=>null};
const liveHeader={
 contains:e=>e===titleNode||e===infoButton,
 ownerDocument:{getElementById:id=>({'channel-info-button':infoButton,'current-channel-name':titleNode})[id]},
 querySelector(selector){
  if(selector.startsWith('button['))return infoButton;
  if(selector==='[data-testid="conversation-info-header-content"]')return titleContainer;
  return null;
 }
};
content.document={querySelector:()=>liveHeader};
assert.equal(run('headerNames()[0]'),title);
console.log('PASS actual WhatsApp channel header skips the action button self-reference');

const worker=vm.createContext({chrome:{runtime:{id:'test',onInstalled:event,onStartup:event,onMessage:event},alarms:{onAlarm:event,get:async()=>true},storage:{local:{}}}});
vm.runInContext(load('worker.js'),worker);
const approved=(type,target,allow)=>vm.runInContext('approved('+JSON.stringify({approved:allow})+','+JSON.stringify({type,target,name:'Shared display name'})+')',worker);
assert.equal(approved('channel','https://whatsapp.com/channel/MyPublicChannel',['https://www.whatsapp.com/channel/MyPublicChannel']),true);
assert.equal(approved('channel','https://whatsapp.com/channel/MyPublicChannel',['Shared display name']),false);
assert.equal(approved('group','https://chat.whatsapp.com/MyInviteCode',['https://whatsapp.com/channel/MyInviteCode']),false);
assert.equal(approved('group','https://chat.whatsapp.com/MyInviteCode',['https://chat.whatsapp.com/MyInviteCode']),true);

const box={}, info={getAttribute:()=> 'Channel info'}, header={};
let shownLink='channel/MyPublicChannel', closes=0, editor=box;
content.header=header;
content.info=info;
content.getEditor=()=>editor;
content.getLink=()=>shownLink?{links:[shownLink],dismiss:{click(){closes++;run("opening=false");}}}:null;
content.document={querySelector:()=>header,querySelectorAll:()=>[]};
run(`rows=()=>[{name:'Shared display name',control:{closest(){return null},click(){}}}];
controlIn=()=>({click(){}}); headerInfoButton=()=>info; headerNames=()=>['Shared display name']; composer=getEditor; text=()=>'';
let opening=false;
linkSurface=()=>opening?getLink():null;
controlIn=(root)=>({getAttribute(){return null;},click(){if(root===header)opening=true;}});
until=async fn=>fn();
var destination={type:'channel',name:'Shared display name',target:'https://whatsapp.com/channel/MyPublicChannel'};`);
(async()=>{
 const proof=await run('publicationDestination(destination)');
 assert.equal(proof(),true);
 assert.equal(closes,1);
 editor={};
 assert.equal(proof(),false);
 editor=box;
 shownLink='channel/OtherChannel';
 run('opening=false');
 await assert.rejects(run('publicationDestination(destination)'),/لا يطابق/);
 assert.equal(closes,2);
 run('opening=true');
 await assert.rejects(run('publicationDestination(destination)'),/هوية/);
 assert.equal(closes,2);
 shownLink='channel/MyPublicChannel';
 const recovered=await run('publicationDestination(destination)');
 assert.equal(recovered(),true);
 assert.equal(closes,4);
 console.log('PASS group and channel link approval, mismatch rejection and invalidation after editor changes');
})().catch(e=>{console.error(e);process.exitCode=1;});
