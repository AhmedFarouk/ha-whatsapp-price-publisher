'use strict';
const fs=require('fs'),vm=require('vm'),assert=require('assert');
const ctx=vm.createContext({URL});
vm.runInContext(fs.readFileSync(__dirname+'/../extension/tab-selection.js','utf8'),ctx);
const select=vm.runInContext('chooseWhatsAppTab',ctx);
const a={id:1,url:'https://web.whatsapp.com/'},b={id:2,url:'https://web.whatsapp.com/send?phone=201000000000'},c={id:3,url:'https://publisher.example.com/wb/'},fake={id:4,url:'https://web.whatsapp.com.fake.example/'};
const cases=[['active WA wins with multiple tabs',[b],[a,b,c],2],['single WA from dashboard',[c],[a,c],1],['multiple WA from dashboard',[c],[a,b,c],null],['no WA',[c],[c],null],['reject lookalike',[fake],[fake,c],null],['normalize root URL',[{id:5,url:'https://web.whatsapp.com'}],[],5],['ignore inaccessible tab',[],[{id:6}],null],['active WA in current window',[a],[b],1]];
for(const [name,active,all,expected] of cases){const r=select(active,all);assert.strictEqual(r.tab?.id??null,expected);if(expected===null)assert.ok(r.error);console.log('PASS '+name);}
