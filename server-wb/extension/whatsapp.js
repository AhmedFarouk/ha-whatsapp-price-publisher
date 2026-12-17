'use strict';
let working=false;
const wait=ms=>new Promise(r=>setTimeout(r,ms));
const norm=s=>String(s??'').replace(/\r\n?/g,'\n').replace(/\u00a0/g,' ').trim();
function numeric(value){
 const cleaned=String(value??'').replace(/[٠-٩۰-۹]/g,c=>String(c.charCodeAt(0)-(c.charCodeAt(0)>=0x6f0?0x6f0:0x660))).replace(/[\u061c\u200e\u200f\u202a-\u202e\u2066-\u2069]/g,'').trim();
 return /^[+0-9\s()-]+$/.test(cleaned)?cleaned.replace(/\D/g,'').replace(/^00/,''):'';
}
const visible=e=>!!e?.isConnected&&e.getClientRects().length>0&&!e.closest('[aria-hidden="true"], [hidden]');
function exactText(e){return norm(e?.getAttribute('title')||e?.innerText||e?.textContent);}
function channelLists(){return [...document.querySelectorAll('[role="navigation"][aria-label], nav[aria-label]')].filter(e=>visible(e)&&/^(channel list|قائمة القنوات)$/iu.test(norm(e.getAttribute('aria-label'))));}
function rows(channel=false){
 if(channel){
  const lists=channelLists();
  if(lists.length===1){
   const buttons='button,[role="button"]';
   return [...lists[0].querySelectorAll(buttons)].filter(row=>visible(row)&&!row.parentElement?.closest(buttons)).flatMap(row=>{
    const frame=row.querySelector('[data-testid="cell-frame-title"]');
    const label=frame?.querySelector('span[title]')||frame;
    const labelled=(row.getAttribute('aria-labelledby')||'').split(/\s+/u).map(id=>row.ownerDocument.getElementById(id)).filter(e=>e&&row.contains(e)&&e!==row&&visible(e));
    const name=exactText(label)||norm(row.getAttribute('aria-label')||labelled.map(exactText).join(' ')).replace(/\s+(?:Channel|قناة)$/iu,'');
    return name?[{row,control:row,name}]:[];
   });
  }
  if(lists.length>1)return [];
 }
 const pane=channel?document:document.querySelector('#pane-side')||document.querySelector('#side');if(!pane)return [];
 const selector=channel?'[role="listitem"] [data-testid="cell-frame-title"]':'[role="row"], [data-testid="cell-frame-container"], [data-testid="cell-frame-title"]';
 const candidates=[...pane.querySelectorAll(selector)].filter(e=>visible(e)&&!e.closest('#main'));
 const result=[];for(const row of candidates){
  const frame=row.matches('[data-testid="cell-frame-title"]')?row:row.querySelector('[data-testid="cell-frame-title"]');
  const label=frame?.querySelector('span[title]')||frame||row.querySelector('span[title]');
  const name=exactText(label);if(!name)continue;
  const target=row.closest(channel?'[role="listitem"]':'[role="row"]')||row.closest('[data-testid="cell-frame-container"]')||row;
  if(!result.some(x=>x.row===target))result.push({row:target,control:label,name});
 }return result;
}
function names(){return [...new Set(rows().map(x=>x.name))].slice(0,100);}
function uniqueNames(){const counts=new Map();for(const x of rows())counts.set(x.name,(counts.get(x.name)||0)+1);return [...counts].filter(([,n])=>n===1).map(([name])=>name).slice(0,100);}
function headerInfoButton(header){
 return header?.querySelector('button[data-testid="conversation-info-header-button"],button[aria-label="Contact info"],button[aria-label="معلومات جهة الاتصال"],button[aria-label="Channel info"],button[aria-label="Group info"],button[aria-label="معلومات القناة"],button[aria-label="معلومات المجموعة"]')||null;
}
function headerTitle(){
 const header=document.querySelector('#main header');if(!header)return null;
 const explicit=header.querySelector('[data-testid="conversation-info-header-chat-title"]');
 const info=headerInfoButton(header);
 const labels=info?.getAttribute('aria-labelledby')?.trim().split(/\s+/)||[];
 const content=header.querySelector('[data-testid="conversation-info-header-content"]');
 // WhatsApp labels the info button with its own ID followed by the title ID.
 // The first accessible label is the action ("Channel info"), not the name.
 const linked=labels.map(id=>header.ownerDocument.getElementById(id)).filter(el=>
  el&&el!==info&&header.contains(el)&&!el.contains(info)&&visible(el)&&exactText(el));
 return explicit||linked.find(el=>content?.contains(el))||linked[0]||content?.querySelector('span[title]')||
  header.querySelector('[data-testid="conversation-info-header"] span[title], span[title]');
}
function headerNames(){const t=headerTitle(),name=exactText(t?.querySelector('span[title]')||t);return t&&visible(t)&&name?[name]:[];}
function match(d,n){return d.type==='chat'?!!numeric(n)&&numeric(n)===d.target:n===d.name;}
// For saved contacts the header may be a name. Only use an exact phone displayed
// in the *current contact-info drawer*, never a number in the message history.
function panelEvidence(number,name){
 if(!name||!number)return null;
 const forbidden='#main, #side, #pane-side';
 const isPanel=e=>e&&visible(e)&&!e.matches(forbidden)&&!e.closest(forbidden)&&!e.querySelector(forbidden)&&e!==document.body&&e!==document.documentElement;
 const headings=[...document.querySelectorAll('[role="heading"],h1,h2,h3,header span,header div,span')].filter(e=>visible(e)&&/^(contact info|contact information|معلومات جهة الاتصال|بيانات جهة الاتصال)$/i.test(exactText(e)));
 const panels=[...document.querySelectorAll('[data-testid="contact-info-drawer"], [data-testid="chat-info-drawer"], [data-testid="drawer-right"], [role="complementary"]')].filter(isPanel);
 // Some WA layouts expose a heading without a stable drawer test id.
 for(const h of headings){for(let e=h.parentElement;e&&isPanel(e);e=e.parentElement)panels.push(e);}
 for(const p of panels){
  const marked=p.matches('[data-testid="contact-info-drawer"]')||headings.some(h=>p.contains(h));if(!marked)continue;
  const leaves=[...p.querySelectorAll('span,div,p,[dir="auto"],a,bdi,h1,h2,h3,[role="heading"]')].filter(e=>visible(e)&&!Array.from(e.children).some(c=>norm(c.innerText||c.textContent)));
  const labels=leaves.map(e=>norm(e.innerText||e.textContent)).filter(Boolean);
  const phones=[...new Set(labels.map(numeric).filter(n=>n.length>=7&&n.length<=15))];
  if(!labels.includes(name))continue;
  const profilePhones=[...new Set([...p.querySelectorAll('[data-testid="contact-info-secondary-title"]')]
   .filter(visible).map(e=>numeric(exactText(e))).filter(n=>n.length>=7&&n.length<=15))];
  if(profilePhones.length)return profilePhones.length===1&&profilePhones[0]===number?p:null;
  // Business profiles can show a username and notes between the name and phone.
  const phoneFields=labels.flatMap((value,i)=>/^(phone number|رقم الهاتف|رقم التليفون)$/iu.test(value)?[numeric(labels[i+1])]:[]);
  if(phoneFields.length===1&&phoneFields[0]===number&&phones.length===1)return p;
  const namePositions=labels.map((v,i)=>v===name?i:-1).filter(i=>i>=0);
  if(!phoneFields.length&&namePositions.length===1&&numeric(labels[namePositions[0]+1])===number&&phones.length===1)return p;
 }return null;
}
function headerOK(d){const h=headerNames();if(!h.length)return false;if(match(d,h[0]))return true;return d.type==='chat'&&!!panelEvidence(d.target,h[0]);}
async function verifyOpened(d,expectedName){
 if(!await until(()=>headerNames()[0]===expectedName&&composer(),4500))throw Error('تعذر التحقق من فتح المحادثة المطابقة');
 if(headerOK(d))return;
 if(d.type!=='chat')throw Error('اسم المحادثة لا يطابق الوجهة');
 const title=headerTitle();if(!title)throw Error('تعذر العثور على عنوان المحادثة لفتح معلومات جهة الاتصال');
  (headerInfoButton(title.closest?.('header'))||title.querySelector?.('span[title]')||title).click();
 if(!await until(()=>headerNames()[0]===expectedName&&headerOK(d)&&composer(),4500))throw Error('تعذر إثبات الرقم الدولي من لوحة معلومات جهة الاتصال. افتح معلومات جهة الاتصال يدويًا وتحقق من الرقم ثم أعد الاختبار.');
}
function composer(){const boxes=[...document.querySelectorAll('#main [data-testid="conversation-compose-box-input"][contenteditable="true"], #main footer [contenteditable="true"][role="textbox"], #main footer [contenteditable="true"][data-lexical-editor="true"]')].filter(visible);return boxes.length===1?boxes[0]:null;}
function text(box){
 if(!box)return '';
 const blocks=[...box.children];
 if(box.getAttribute('data-lexical-editor')==='true'&&blocks.length&&blocks.every(e=>e.tagName==='P')){
  // Each Lexical paragraph represents one plain-text line, including an empty
  // paragraph with a placeholder BR. Chromium's innerText adds layout breaks.
  return norm(blocks.map(p=>p.childNodes.length===1&&p.firstChild.nodeName==='BR'?'':(p.innerText||'').replace(/\n$/,'')).join('\n'));
 }
 return norm(box.innerText);
}
async function insertMessage(box,message,mayFallback=()=>true){
 box.focus();
 if(!message.includes('\n')&&!message.includes('\r')){
  document.execCommand('insertText',false,message);
  return;
 }
 // The Lexical paste path inserts paragraphs from plain text. Chromium's
 // insertText command can flatten a multiline message in this editor.
 const clipboardData=new DataTransfer();
 clipboardData.setData('text/plain',message.replace(/\r\n?/g,'\n'));
 box.dispatchEvent(new ClipboardEvent('paste',{clipboardData,bubbles:true,cancelable:true,composed:true}));
 // If paste is ignored, try native text insertion only while the original editor is still empty.
 await wait(250);
 if(mayFallback()&&composer()===box&&!text(box)){box.focus();document.execCommand('insertText',false,message.replace(/\r\n?/g,'\n'));}
}
function sendButton(){
 const footer=composer()?.closest('footer');if(!footer)return null;
 const icons=[...footer.querySelectorAll('[data-icon="send"],[data-icon="wds-ic-send-filled"]')];
 const buttons=new Set([...footer.querySelectorAll('button[data-testid="compose-btn-send"],button[aria-label="Send"],button[aria-label="إرسال"]'),...icons.map(i=>i.closest('button,[role="button"]'))].filter(b=>visible(b)&&!b.disabled&&b.getAttribute('aria-disabled')!=='true'));
 return buttons.size===1?[...buttons][0]:null;
}
function renderedMessage(message){
 return norm(message).replace(/(^|[\s([])([*_~])([^\s\n](?:[^\n]*?[^\s\n])?)\2(?=$|[\s.,!?):،؛؟])/gu,'$1$3');
}
function evidenceText(value){
 // WhatsApp adds directional controls and presents each displayed line as a
 // separate block. Those layout characters are not part of the message body.
 return norm(value).replace(/[\u061c\u200e\u200f\u202a-\u202e\u2066-\u2069]/g,'').replace(/\s+/gu,' ').trim();
}
function matchesOutgoingText(value,message){
 const actual=evidenceText(value);
 return !!actual&&(actual===evidenceText(message)||actual===evidenceText(renderedMessage(message)));
}
function channelRows(){
 return [...document.querySelectorAll('#main [role="row"]')].filter(r=>!r.closest('footer,header,[data-testid*="quoted"]'));
}
function channelBody(n){
 if(n.nodeType===3)return n.nodeValue;
 if(n.nodeType!==1)return '';
 if(n.tagName==='LI'&&n.getAttribute('aria-label')?.startsWith('•'))return ' '+n.getAttribute('aria-label')+' ';
 if(n.tagName==='IMG')return n.getAttribute('alt')||n.getAttribute('aria-label')||'';
 if(n.tagName==='BR')return ' ';
 if(n.matches('button,time,[aria-hidden="true"]:not(img),[data-testid="msg-meta"],[data-icon], [aria-label="Sent"],[aria-label="You:"]'))return '';
 const body=Array.from(n.childNodes,channelBody).join('');
 if(n.tagName==='LI'&&!body.trim().startsWith('•'))return ' • '+body+' ';
 return /^(DIV|P|LI|UL|OL)$/.test(n.tagName)?' '+body+' ':body;
}
function channelMatch(a,m){
 const clean=s=>evidenceText(s).normalize('NFC').replace(/[\uFE0E\uFE0F]/gu,'').replace(/•\s*/gu,'•');
 return [m,renderedMessage(m)].some(v=>clean(a)===clean(v));
}
const sentSelector='[aria-label="Sent"],[aria-label="تم الإرسال"],[aria-label="Delivered"],[data-icon="wds-ic-delivered"],[data-icon="msg-check"],[data-icon="msg-dblcheck"]';
function channelPreview(name){
 const matches=rows(true).filter(x=>x.name===name);
 if(matches.length!==1)return [];
 const root=matches[0].row, values=new Set();
 for(const n of root.querySelectorAll('[aria-description],[aria-label],[title],[data-testid="cell-frame-secondary"],[dir="auto"],[aria-describedby]')){
  if(!visible(n))continue;
  for(const a of ['aria-description','aria-label','title'])values.add(n.getAttribute(a));
  for(const id of (n.getAttribute('aria-describedby')||'').split(/\s+/)){
   const desc=id&&root.ownerDocument.getElementById(id);
   if(desc&&root.contains(desc))values.add(desc.textContent);
  }
  values.add(n.innerText);
  values.add(channelBody(n));
 }
 return [...values].filter(x=>x&&norm(x)!==name);
}
function sentMarks(){
 return [...document.querySelectorAll('#main '+sentSelector.split(',').join(',#main '))].filter(n=>visible(n)&&!n.closest('header,footer,[data-testid*="quoted"]'));
}
function previewEvidence(snapshot,m,name){
 if(!snapshot.preview.length||snapshot.preview.some(s=>channelMatch(s,m)))return false;
 const last=sentMarks().at(-1);
 if(!last||snapshot.marks.has(last))return false;
 const row=last.closest('[role="row"],[data-id],.message-out');
 if(!row||row.querySelector('[data-icon="msg-error"],[data-icon="msg-time"]'))return false;
 if(snapshot.nodes.has(row)||snapshot.ids.has(row.getAttribute('data-id')||'__missing__'))return false;
 return channelPreview(name).some(s=>channelMatch(s,m));
}

function channelEvidence(snapshot,m){
 const rows=channelRows(),last=rows.at(-1);
 if(!last||snapshot.nodes.has(last)||!visible(last)||snapshot.anchor&&rows.at(-2)!==snapshot.anchor)return false;
 if(!last.querySelector('[aria-label="Sent"],[aria-label="تم الإرسال"],[data-icon="wds-ic-delivered"],[data-icon="msg-check"],[data-icon="msg-dblcheck"]')||last.querySelector('[data-testid*="quoted"],[data-icon="msg-error"]'))return false;
 const id=last.getAttribute('data-id')||last.querySelector('[data-id]')?.getAttribute('data-id');
 if(id&&snapshot.ids.has(id))return false;
 const bodies=[...last.querySelectorAll('[data-testid="msg-text"],.selectable-text,[data-pre-plain-text]'),last];
 const withoutTime=s=>norm(s).replace(/\s+[0-9٠-٩]{1,2}:[0-9٠-٩]{2}(?:\s*(?:AM|PM|ص|م))?$/iu,'');
 return bodies.some(b=>[channelBody(b),b.innerText].some(v=>channelMatch(v,m)||(b===last&&channelMatch(withoutTime(v),m))));
}
function messageRows(){
 return [...document.querySelectorAll('#main [data-testid^="conv-msg-"][data-id], #main [data-id^="true_"]')];
}
function outgoing(){
 const messages=new Map();
 for(const node of messageRows()){
  const id=node.getAttribute('data-id');
  const bubble=node.querySelector('[data-testid="msg-container"]')||node;
  const isOutgoing=id.startsWith('true_')||bubble.matches('.message-out')||!!bubble.querySelector('.message-out')||
   [...bubble.querySelectorAll('span[aria-label]')].some(e=>!e.closest('[data-pre-plain-text],[data-testid*="quoted"]')&&/^(You|أنت|انت)\s*:\s*$/iu.test(e.getAttribute('aria-label')));
  if(!isOutgoing)continue;
  const selector='[data-testid="msg-text"], [data-testid="selectable-text"], .selectable-text.copyable-text';
  const content=[...bubble.querySelectorAll(selector)].filter(e=>visible(e)&&!e.closest('[data-testid*="quoted"]')&&!e.parentElement?.closest(selector));
  if(content.length===1)messages.set(id,norm(content[0].innerText));
 }
 return messages;
}
async function until(fn,ms=6000){const end=Date.now()+ms;while(Date.now()<end){const v=fn();if(v)return v;await wait(200);}return null;}
// The search is scoped to the sidebar, never the message composer. A search
// result is not proof of identity: both the exact row and header must match.
function sidebarSearch(channel=false){
 if(channel){
  const lists=channelLists();
  if(lists.length!==1)return null;
  // Channel search belongs to its drawer rather than the chats sidebar.
  for(let scope=lists[0].parentElement;scope&&!scope.matches('body,#side')&&!scope.querySelector('#main,#pane-side');scope=scope.parentElement){
   const search=[...scope.querySelectorAll('input,[contenteditable="true"],[role="searchbox"]')].filter(e=>visible(e)&&/^(search|بحث)$/iu.test(norm(e.getAttribute('aria-label')||e.getAttribute('placeholder')||e.getAttribute('data-placeholder'))));
   if(search.length)return search.length===1?search[0]:null;
  }
  return null;
 }
 const side=document.querySelector('#side')||document.querySelector('#pane-side')?.parentElement;
 if(!side)return null;
 const candidates=[...side.querySelectorAll('[contenteditable="true"][role="textbox"], input[role="textbox"], input[type="search"], [role="searchbox"], input[placeholder]')].filter(e=>!e.closest('#main')&&visible(e)&&!e.disabled&&!e.readOnly);
 const preferred=candidates.filter(e=>/^(search or start a new chat|البحث أو بدء دردشة جديدة)$/iu.test(e.getAttribute('aria-label')||e.getAttribute('placeholder')||''));
 if(preferred.length)return preferred.length===1?preferred[0]:null;
 const labeled=candidates.filter(e=>/search|بحث|ابحث/i.test([e.getAttribute('aria-label'),e.getAttribute('placeholder'),e.getAttribute('data-placeholder'),e.getAttribute('title')].filter(Boolean).join(' ')));
 return labeled.length===1?labeled[0]:labeled.length===0&&candidates.length===1?candidates[0]:null;
}
function searchText(box){return norm(box?.matches('input,textarea')?box.value:box?.innerText);}
function writeSearch(box,value){
 box.focus();
 if(box.matches('input,textarea')){
  box.select();
  const edited=value?document.execCommand('insertText',false,value):document.execCommand('delete',false,null);
  if(edited&&box.value===value)return;
  const proto=box.matches('textarea')?HTMLTextAreaElement.prototype:HTMLInputElement.prototype;
  Object.getOwnPropertyDescriptor(proto,'value').set.call(box,value);
  box.dispatchEvent(new InputEvent('input',{bubbles:true,composed:true,inputType:value?'insertText':'deleteContentBackward',data:value||null}));
 }
 else{const selection=window.getSelection(),range=document.createRange();range.selectNodeContents(box);selection.removeAllRanges();selection.addRange(range);if(value)document.execCommand('insertText',false,value);else document.execCommand('delete',false,null);}
}
async function openDestination(d){
 let matches=rows().filter(x=>match(d,x.name));
 if(matches.length>1)throw Error('توجد عدة محادثات بنفس الوجهة؛ استخدم اسمًا فريدًا أو رقمًا يمكن التحقق منه');
 if(headerOK(d)&&(d.type==='chat'||matches.length===1))return;
 if(matches.length===1){(matches[0].control||matches[0].row).click();await verifyOpened(d,matches[0].name);return;}
 // A saved display name is only a navigation hint, never permission or proof.
 if(d.type==='chat'&&d.name&&d.name===headerNames()[0]){await verifyOpened(d,d.name);return;}
 if(d.type==='chat'&&d.name&&!numeric(d.name)){
  const alias=rows().filter(x=>x.name===d.name);
  if(alias.length===1){(alias[0].control||alias[0].row).click();await verifyOpened(d,alias[0].name);return;}
 }
 const query=d.type==='chat'?d.target:d.name;
 const box=sidebarSearch();if(!box)throw Error('تعذر العثور على خانة البحث داخل واتساب؛ افتح الوجهة ومعلوماتها يدويًا');
 if(searchText(box))throw Error('خانة بحث واتساب مستخدمة؛ امسح البحث الحالي قبل الاختبار');
 try{
  writeSearch(box,query);
  if(!await until(()=>searchText(sidebarSearch())===query,2000))throw Error('تعذر إدخال الوجهة في بحث واتساب');
  await wait(1100);
  let seen=null,stable=0;
  const found=await until(()=>{
   if(searchText(sidebarSearch())!==query)throw Error('تغير البحث أثناء التنفيذ');
   const all=rows(),exact=all.filter(x=>match(d,x.name));
   if(exact.length>1)throw Error('نتائج بحث متعددة مطابقة؛ أوقف الإرسال');
   // If number search returns one saved contact, verify its number in the drawer.
   const candidate=exact.length===1?exact[0]:d.type==='chat'&&all.length===1?all[0]:null;
   if(!candidate){seen=null;stable=0;return null;}
   if(seen===candidate.row)stable++;else{seen=candidate.row;stable=1;}
   return stable>=3?candidate:null;
  },6500);
  if(!found)throw Error('لم يجد بحث واتساب نتيجة واحدة قابلة للتحقق؛ افتح المحادثة ومعلومات جهة الاتصال يدويًا');
  (found.control||found.row).click();await verifyOpened(d,found.name);
 }finally{
  const active=sidebarSearch();if(active&&searchText(active)===query){writeSearch(active,'');await wait(200);}
 }
 if(!headerOK(d)||!composer())throw Error('تغيرت المحادثة أو اختفت معلومات الرقم بعد البحث؛ لم يتم الإرسال');
}
function publicationLink(type,value){
 const match=type==='group'?/^https:\/\/chat\.whatsapp\.com\/([A-Za-z0-9_-]+)\/?$/u.exec(value||''):
  type==='channel'?/^https:\/\/(?:www\.)?whatsapp\.com\/channel\/([A-Za-z0-9_-]+)\/?$/u.exec(value||''):null;
 return match?type+'/'+match[1]:'';
}
function controlIn(root,labels,selector='button,[role="button"]'){
 const hits=[...root.querySelectorAll(selector)].filter(e=>visible(e)&&!e.disabled&&e.getAttribute('aria-disabled')!=='true'&&
  [e.getAttribute('aria-label'),e.getAttribute('title'),e.innerText].some(label=>labels.test(norm(label))));
 return hits.length===1?hits[0]:null;
}
function publicationLinks(container,type){
 const selector=type==='channel'?'[data-testid="newsletter-link-drawer-copyable-link"],a[href],a[role="link"],[role="link"],a:not([href]),input[readonly]':
  'a,input[readonly],span[dir="ltr"],[role="link"]';
 const links=[...container.querySelectorAll(selector)].filter(visible).map(e=>{
  // WhatsApp renders the channel URL as copyable text inside an anchor with no href.
  return publicationLink(type,e.getAttribute('href'))||publicationLink(type,norm(e.value||e.textContent||exactText(e)));
 }).filter(Boolean);
 return [...new Set(links)];
}
function linkSurface(type){
 const heading=type==='channel'?/^(channel link|رابط القناة)$/iu:/^(invite (?:to group )?via link|group link|الدعوة عبر رابط|رابط المجموعة|دعوة عبر الرابط)$/iu;
 const close=/^(close|إغلاق|اغلاق|back|رجوع)$/iu;
 if(type==='channel'){
  const drawers=[...document.querySelectorAll('[data-testid="newsletter-link-drawer"]')].filter(visible);
  if(drawers.length===1){
   const dismiss=controlIn(drawers[0],close);
   if(dismiss)return {links:publicationLinks(drawers[0],type),dismiss};
  }
 }
 const titles=[...document.querySelectorAll('[role="heading"],h1,h2,h3')].filter(e=>visible(e)&&heading.test(exactText(e)));
 for(const title of titles){
  for(let p=title.parentElement;p&&p!==document.body&&!p.matches('#main,#side')&&!p.querySelector('#main,#side');p=p.parentElement){
   const links=publicationLinks(p,type);
   if(!links.length)continue;
   const dismiss=controlIn(p,close);
   if(dismiss)return {links:[...new Set(links)],dismiss};
  }
 }
 return null;
}
async function publicationDestination(d){
 const channel=d.type==='channel';
 const nav=controlIn(document,channel?/^(channels|القنوات)$/iu:/^(chats|الدردشات|المحادثات)$/iu);
 if(!nav)throw Error('تعذر الوصول إلى قسم الوجهة في واتساب');
 const channelDrawerOpen=channel&&channelLists().length===1;
 if(!channelDrawerOpen&&nav.getAttribute('aria-pressed')!=='true'&&nav.getAttribute('aria-selected')!=='true')nav.click();
 if(!channel){
  const groupFilter=await until(()=>controlIn(document,/^(groups|المجموعات)$/iu),2000);
  if(!groupFilter)throw Error('تعذر فتح قائمة المجموعات');
  if(groupFilter.getAttribute('aria-pressed')!=='true')groupFilter.click();
 }
 const locate=()=>{
  const matches=rows(channel).filter(row=>row.name===d.name);
  if(matches.length>1)throw Error('توجد وجهات بنفس الاسم. اختر اسمًا مميزًا في واتساب');
  return matches[0];
 };
 const kind=channel?/^(channel info|معلومات القناة)$/iu:/^(group info|معلومات المجموعة)$/iu;
 const opened=()=>{
  const header=document.querySelector('#main header'),info=headerInfoButton(header),box=composer();
  return info&&kind.test(norm(info.getAttribute('aria-label')||info.getAttribute('title')))&&headerNames()[0]===d.name&&box?{header,info,box}:null;
 };
 let listed=locate();
 if(!listed&&!opened())listed=await until(locate,3500);
 let queryBox;
 try{
  if(!listed&&!opened()){
   queryBox=sidebarSearch(channel);
   if(!queryBox||searchText(queryBox))throw Error('الوجهة غير ظاهرة أو توجد عبارة بحث في واتساب');
   writeSearch(queryBox,d.name);
   if(!await until(()=>searchText(sidebarSearch(channel))===d.name,2000))throw Error('تعذر إدخال اسم الوجهة في البحث');
   await wait(500);
   listed=await until(locate,4500);
  }
  if(!opened()){
   if(!listed)throw Error('لم تظهر الوجهة في نتائج واتساب');
   (listed.control.closest('button,[role="button"]')||listed.control).click();
   if(!await until(opened,5500))throw Error('تعذر فتح الوجهة ذات الاسم المطابق');
  }
 }finally{
  if(queryBox){
   const search=sidebarSearch(channel);
   if(search&&searchText(search)===d.name)writeSearch(search,'');
  }
 }
 const context=await until(opened,4500);
 if(!context)throw Error('تعذر مطابقة نوع الوجهة أو العثور على محرر النشر؛ راجع صلاحية الحساب');
 if(text(context.box))throw Error('توجد مسودة في الوجهة');
 const previousSurface=linkSurface(d.type);
 if(channel&&previousSurface){
  if(previousSurface.links.length!==1||previousSurface.links[0]!==publicationLink(d.type,d.target))throw Error('تعذر إثبات هوية رابط القناة المفتوح');
  previousSurface.dismiss.click();
  if(!await until(()=>!linkSurface(d.type)&&opened()?.header===context.header,3000))throw Error('تعذر إغلاق نافذة رابط القناة');
 }
 if(linkSurface(d.type))throw Error('أغلق نافذة رابط واتساب المفتوحة قبل المحاولة');
 if(channel){
  const share=controlIn(context.header,/^(share|مشاركة)$/iu);
  if(!share)throw Error('زر رابط القناة غير متاح');
  share.click();
 }else{
  context.info.click();
  const invite=await until(()=>{
   const drawers=[...document.querySelectorAll('[data-testid="group-info-drawer"],[data-testid="chat-info-drawer"],[data-testid="drawer-right"]')];
   return drawers.map(drawer=>controlIn(drawer,/^(invite (?:to group )?via link|دعوة عبر الرابط|الدعوة عبر رابط)$/iu)).find(Boolean);
  },2500);
  if(!invite)throw Error('رابط المجموعة غير متاح في معلومات المجموعة لهذا الحساب');
  invite.click();
 }
 const surface=await until(()=>{const found=linkSurface(d.type);return found?.links.length?found:null;},channel?12000:3000);
 if(!surface){
  linkSurface(d.type)?.dismiss.click();
  throw Error('لم يظهر رابط واتساب في نافذة معلومات الوجهة');
 }
 const verified=surface.links.length===1&&surface.links[0]===publicationLink(d.type,d.target);
 surface.dismiss.click();
 if(!verified)throw Error('رابط واتساب الظاهر لا يطابق رابط الوجهة المعتمدة');
 // The proof applies only to the currently mounted header and editor.
 const stillVerified=()=>document.querySelector('#main header')===context.header&&
  headerInfoButton(context.header)===context.info&&composer()===context.box&&headerNames()[0]===d.name;
 if(!await until(()=>stillVerified()&&(!channel||!linkSurface(d.type)),3500))throw Error('تغيرت واجهة الوجهة بعد التحقق من الرابط');
 return stillVerified;
}
async function send(job,authorize){
 if(working)return {status:'failed',detail:'[TAB_BUSY] توجد عملية جارية في التبويب'};
 working=true;
 let stage='SESSION',clicked=false,interrupted=false,ownedBox=null,ownedProof=null,ownedText=null;
 const noticeInput=event=>{if(event.isTrusted)interrupted=true;};
 const stages=[];
 const enter=next=>{stages.push(stage);stage=next;};
 try{
  const d=job?.destination,m=job?.message;
  if(!ready())throw Error('افتح جلسة واتساب المرتبطة واعتمد تبويبها');
  enter('DESTINATION_IDENTITY');
  if(!d||(d.type==='chat'?!/^[1-9][0-9]{6,14}$/.test(d.target):!publicationLink(d.type,d.target)))throw Error('الإرسال يتطلب رقمًا دوليًا أو رابط مجموعة أو قناة معتمدًا');
  if(typeof m!=='string'||!m.trim()||m.length>16000)throw Error('النص غير صالح');
  enter('DRAFT');
  if(text(composer()))throw Error('توجد مسودة في المحادثة الحالية');
  enter('FIND_DESTINATION');
  let verified;
  document.addEventListener('pointerdown',noticeInput,true);
  document.addEventListener('keydown',noticeInput,true);
  if(d.type==='chat'){
   await openDestination(d);
   verified=()=>headerOK(d);
  }else{
   const proof=await publicationDestination(d);
   verified=proof;
  }
  enter('COMPOSER');
  const box=composer();
  if(interrupted||!box||!verified()||text(box))throw Error('تعذر مطابقة الوجهة أو العثور على محرر فارغ');
  enter('INSERT_TEXT');
  ownedBox=box;ownedProof=verified;ownedText=m;
  await insertMessage(box,m,()=>!interrupted&&verified());
  if(!await until(()=>!interrupted&&verified()&&composer()===box&&text(box)===norm(m),2500))throw Error('راجع النص المدرج في المحرر');
  enter('SEND_BUTTON');
  const button=await until(sendButton,2500);
  if(interrupted||!button||!verified()||composer()!==box||text(box)!==norm(m))throw Error('تعذر التحقق من زر الإرسال أو مطابقة النص قبل النقر');
  enter('SERVER_AUTHORIZATION');
  if(typeof authorize!=='function'||await authorize()!==true)throw Error('لم يعتمد السيرفر الإرسال؛ لم يتم النقر');
  const finalButton=sendButton();
  if(interrupted||!finalButton||!verified()||composer()!==box||text(box)!==norm(m))throw Error('تغيرت الوجهة أو المسودة أثناء اعتماد الإرسال');
  const before=new Set(messageRows().map(n=>n.getAttribute('data-id')));
  const rows=d.type==='channel'?channelRows():[];
  const snapshot={preview:d.type==='channel'?channelPreview(d.name):[],marks:new Set(d.type==='channel'?sentMarks():[]),nodes:new Set(rows),anchor:rows.at(-1),ids:new Set([...before,...rows.map(r=>r.getAttribute('data-id'))])};
  enter('OUTGOING_EVIDENCE');
  clicked=true;
  const sentHeader=document.querySelector?.("#main header");
  finalButton.click();
  const evidence=await until(()=>{
   const sameChannel=d.type==='channel'&&sentHeader&&document.querySelector('#main header')===sentHeader&&headerNames()[0]===d.name;
   if(interrupted||(!sameChannel&&!verified())||!composer()||text(composer()))return null;
   if(d.type==="channel"&&(channelEvidence(snapshot,m)||previewEvidence(snapshot,m,d.name)))return true;
   return [...outgoing()].filter(([id,value])=>!before.has(id)&&matchesOutgoingText(value,m)).length===1;
  },20000);
  if(!evidence)throw Error('لم يظهر دليل كافٍ على رسالة صادرة جديدة. تم حفظ النتيجة دون إعادة هذه المهمة؛ تستمر التحديثات الجديدة');
  return {status:'observed',detail:'[OUTGOING_OBSERVED] ظهرت رسالة صادرة جديدة بالنص المطلوب',stages:[...stages,stage]};
 }catch(e){
  // Only remove a draft inserted by this operation, and only if its exact text,
  // editor, destination and lack of user input can still be proved.
  if(!clicked&&!interrupted&&ownedBox&&ownedText){try{if(ownedProof()&&composer()===ownedBox&&text(ownedBox)===norm(ownedText)){ownedBox.focus();const range=document.createRange();range.selectNodeContents(ownedBox);const selection=window.getSelection();selection.removeAllRanges();selection.addRange(range);document.execCommand('delete',false);selection.removeAllRanges();}}catch{}}
  return {status:clicked?'unknown':'failed',detail:'['+stage+'] '+e.message,stages};
 }finally{
  document.removeEventListener('pointerdown',noticeInput,true);
  document.removeEventListener('keydown',noticeInput,true);
  working=false;
 }
}
function ready(){return !!document.querySelector('#pane-side')||!!(document.querySelector('#side')&&(sidebarSearch()||rows().length||composer()))||rows(true).length>0;}
async function diagnosePublication(d){
 if(working)return {error:'هناك مهمة تستخدم تبويب واتساب'};
 if(!publicationLink(d.type,d.target))return {error:'احفظ رابط الوجهة الرسمي أولًا'};
 working=true;
 try{
  const verified=await publicationDestination(d);
  return {ready:ready(),header:headerNames()[0]||'',verified:verified(),composerAvailable:!!composer()};
 }catch(e){return {error:e.message};}
 finally{working=false;}
}
chrome.runtime.onMessage.addListener((m,s,reply)=>{
 if(s.id!==chrome.runtime.id||m.type!=='diagnosePublication')return false;
 diagnosePublication(m.destination||{}).then(reply);
 return true;
});
chrome.runtime.onMessage.addListener((m,s,reply)=>{if(s.id!==chrome.runtime.id)return false;if(m.type==='inspect'){reply({ready:ready(),names:names(),uniqueNames:uniqueNames(),hasDraft:!!text(composer()),header:headerNames()[0]||''});return false;}if(m.type==='diagnose'){const d=m.destination||{};reply({ready:ready(),header:headerNames()[0]||'',searchAvailable:!!sidebarSearch(),composerAvailable:!!composer(),hasDraft:!!text(composer()),numberVerified:d.type==='chat'&&headerOK(d),nameVerified:d.type!=='chat'&&headerOK(d)});return false;}if(m.type==='send'){send(m.job,async()=>{const r=await chrome.runtime.sendMessage({type:'authorizeSend',id:m.job.id,lease:m.job.lease});return r?.authorized===true;}).then(reply);return true;}return false;});
