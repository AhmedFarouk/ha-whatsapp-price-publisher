'use strict';
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const code = fs.readFileSync(__dirname + '/../extension/whatsapp.js','utf8');
const ctx = vm.createContext({chrome:{runtime:{onMessage:{addListener(){}}}}, console, setTimeout});
vm.runInContext(code,ctx);

function element(label, attributes = {}){
 return {
  children:[], innerText:label, isConnected:true,
  getClientRects:()=>[{}], getAttribute:name=>attributes[name]??null,
  matches:()=>false, closest:()=>null, querySelector:()=>null
 };
}
const contact = element('Contact info');
const panel = element('');
const values = ['Test contact','@test','Search','Add notes','Phone number','+20 123 456 7890'];
panel.matches=selector=>selector==='[data-testid="contact-info-drawer"]';
panel.contains=node=>node===contact;
let profileNumber='';
panel.querySelectorAll=selector=>selector==='[data-testid="contact-info-secondary-title"]'
 ?(profileNumber?[element(profileNumber)]:[])
 :values.map(value=>element(value));
const document = {};
document.querySelectorAll=selector=>selector.includes('[role="heading"]')?[contact]:[panel];
ctx.document=document;
assert.equal(vm.runInContext("Boolean(panelEvidence('201234567890','Test contact'))",ctx),true);
assert.equal(vm.runInContext("Boolean(panelEvidence('201234567891','Test contact'))",ctx),false);
values.splice(4,1,'Other');
assert.equal(vm.runInContext("Boolean(panelEvidence('201234567890','Test contact'))",ctx),false);
profileNumber='+20 123 456 7890';
assert.equal(vm.runInContext("Boolean(panelEvidence('201234567890','Test contact'))",ctx),true);
assert.equal(vm.runInContext("Boolean(panelEvidence('201234567891','Test contact'))",ctx),false);
assert.equal(vm.runInContext("Boolean(panelEvidence('201234567890','Different contact'))",ctx),false);

const para=value=>({tagName:'P',innerText:value,childNodes:[{nodeName:value?'SPAN':'BR'}],get firstChild(){return this.childNodes[0];}});
ctx.editor={children:[para('[اختبار]'),para(''),para('ذهب: 12')],getAttribute:()=> 'true',innerText:'[اختبار]\n\n\n\nذهب: 12'};
assert.equal(vm.runInContext('text(editor)',ctx),'[اختبار]\n\nذهب: 12');

const own=element('',{'aria-label':'You:'});
const text=element('Prices today\n\nGold: 12');
const bubble=element('');
bubble.querySelectorAll=selector=>selector==='span[aria-label]'?[own]:[text];
const message=element('',{'data-id':'3EB-generated'});
message.querySelector=()=>bubble;
document.querySelectorAll=()=>[message];
assert.equal(vm.runInContext("outgoing().get('3EB-generated')",ctx),'Prices today\n\nGold: 12');
assert.equal(vm.runInContext("renderedMessage('*Prices today*\\n\\nGold: 12')",ctx),'Prices today\n\nGold: 12');
bubble.querySelectorAll=selector=>selector==='span[aria-label]'?[]:[text];
assert.equal(vm.runInContext('outgoing().size',ctx),0);
ctx.expectedMessage='[اختبار إرسال HA]\n*تحديث أسعار الذهب والفضة والدولار*\n\nذهب 21: 5691.69 جنيه\nفضة 999: 76.463354 جنيه\nالمصدر: HA Metals1';
ctx.deliveredMessage='\u202b[اختبار إرسال HA]\u202c\nتحديث أسعار الذهب والفضة والدولار\nذهب 21: 5691.69 جنيه\u200f\nفضة 999: 76.463354 جنيه\nالمصدر: HA Metals1';
assert.equal(vm.runInContext('matchesOutgoingText(deliveredMessage, expectedMessage)',ctx),true);
assert.equal(vm.runInContext("matchesOutgoingText(deliveredMessage.replace('5691.69','5691.70'), expectedMessage)",ctx),false);
assert.equal(vm.runInContext("matchesOutgoingText(deliveredMessage.replace('[اختبار إرسال HA]',''), expectedMessage)",ctx),false);
console.log('PASS outgoing evidence tolerates display layout and bidirectional marks, but rejects changed text');
let pasted;
ctx.DataTransfer=class {
 setData(type,value){this[type]=value;}
 getData(type){return this[type];}
};
ctx.ClipboardEvent=class {
 constructor(type,options){Object.assign(this,{type,...options});}
};
ctx.box={focus(){},dispatchEvent(event){pasted=event;}};
vm.runInContext("insertMessage(box,'[اختبار]\\r\\n\\r\\nذهب: 12\\nفضة: 5',()=>false)",ctx);
assert.equal(pasted.type,'paste');
assert.equal(pasted.clipboardData.getData('text/plain'),'[اختبار]\n\nذهب: 12\nفضة: 5');
console.log('PASS multiline message preserves empty lines through Lexical paste');
console.log('PASS business phone field and outgoing message markup');
