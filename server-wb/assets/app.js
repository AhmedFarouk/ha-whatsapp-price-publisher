'use strict';
const $=id=>document.getElementById(id);let csrf='',setup=false,state=null,config=null,timer=null,busy=false,logged=false,account=null;const labels={chat:'محادثة',group:'مجموعة',channel:'قناة',web:'اسم واتساب'};
function el(tag,text,cls){const n=document.createElement(tag);if(text!==undefined)n.textContent=text;if(cls)n.className=cls;return n;}
function notice(text,error=false){$('notice').textContent=text;$('notice').className=error?'error':'';$('notice').hidden=!text;}
async function api(action,body){const opts={credentials:'same-origin',cache:'no-store'};if(body!==undefined)Object.assign(opts,{method:'POST',headers:{'Content-Type':'application/json','X-CSRF-Token':csrf},body:JSON.stringify(body)});const r=await fetch('index.php?action='+encodeURIComponent(action),opts);let v;try{v=await r.json();}catch{throw Error('تعذر قراءة رد السيرفر');}if(!r.ok){if(r.status===401&&logged){logged=false;clearTimeout(timer);location.reload();}throw Error(v.error||'تعذر تنفيذ العملية');}return v;}
async function run(fn,btn){if(busy)return;busy=true;if(btn)btn.disabled=true;try{await fn();}catch(e){notice(e.message,true);}finally{busy=false;if(btn)btn.disabled=false;schedule();}}
function schedule(){clearTimeout(timer);if(logged&&state?.config.enabled){timer=setTimeout(()=>run(async()=>{const r=await api('poll',{});update(r.state);if(r.result.changed)notice('تغيّرت الأسعار. يعمل النشر وفق إعدادات الحساب والوجهات المعتمدة.');}),Math.max(60,Number(state.config.interval)||60)*1000);}}
function renderVal(v){return v===null||v===undefined?'غير متاح':typeof v==='boolean'?(v?'نعم':'لا'):String(v);}
function renderTemplate(t,f){return t.replace(/\{\{\s*(\/[^{}|\r\n]+?)\s*(?:\|round:([0-6]))?\s*\}\}/g,(_,k,n)=>{const v=f[k.trim()];return n!==undefined&&v!==null&&v!==undefined&&typeof v!=='boolean'&&Number.isFinite(Number(v))?Number(v).toFixed(Number(n)):renderVal(v);});}
function preview(){const f=dataset();$('preview').textContent=renderTemplate($('template').value,f);}
function fields(){const f=dataset(), keys=[...new Set([...Object.keys(f),...config.watch])].sort(), search=$('fieldSearch').value.toLowerCase();$('fields').replaceChildren();$('variables').replaceChildren();for(const k of keys){const opt=el('option',k);opt.value=k;$('variables').append(opt);if(!`${k} ${renderVal(f[k])}`.toLowerCase().includes(search))continue;const l=el('label',undefined,'field'),c=el('input');c.type='checkbox';c.checked=config.watch.includes(k);c.disabled=config.monitorAll;c.addEventListener('change',()=>{config.watch=c.checked?[...new Set([...config.watch,k])]:config.watch.filter(v=>v!==k);});l.append(c,document.createTextNode(' '+renderVal(f[k])),el('code',k));$('fields').append(l);}if(!$('fields').children.length)$('fields').append(el('div','لا توجد نتائج؛ اجلب البيانات أولًا','empty'));$('insert').disabled=!keys.length;}
let editingDestination=null;
function destinations(){const root=$('destinationList');root.replaceChildren();for(const d of config.destinations.filter(d=>`${d.name} ${d.target}`.toLowerCase().includes($('destinationSearch').value.toLowerCase()))){const row=el('div',undefined,'item'),info=el('div');info.append(el('strong',d.name),el('p',labels[d.type]+' · '+(d.target||'اختيار يدوي'),'muted'));const remove=el('button','حذف','secondary');remove.onclick=()=>{config.destinations=config.destinations.filter(x=>x.id!==d.id);destinations();};const choose=button('اختيار للإرسال',()=>{if(!state.config.destinations.some(x=>x.id===d.id)){notice('احفظ الوجهات أولًا',true);return;}showTab('whatsapp');$('waDestination').value=d.id;updateWaLink();});const actions=el('div',undefined,'actions');const edit=button("تعديل",()=>{editingDestination=d.id;$("destName").value=d.name;$("destType").value=d.type;$("destTarget").value=d.target;$("destType").onchange();$("destName").focus();});actions.append(choose,edit,remove);row.append(info,actions);root.append(row);}if(!root.children.length)root.append(el('div',config.destinations.length?'لا توجد وجهات مطابقة للبحث':'لم تضف أي وجهة بعد','empty'));}
function syncForm(){config=JSON.parse(JSON.stringify(state.config));for(const id of ['url','interval','template','minSeconds','dailyLimit','minChangePercent'])$(id).value=config[id];for(const id of ['enabled','first','nullChanges','monitorAll','allowDegraded'])$(id).checked=config[id];discovery=null;config.cards=initialCards(config,state.snapshot||{});cardEditor();fields();destinations();preview();}
function button(t,fn,cls='secondary'){const b=el('button',t,cls);b.onclick=fn;return b;}
async function copy(t){if(!navigator.clipboard)throw Error('النسخ الآلي يحتاج HTTPS؛ حدد النص وانسخه يدويًا');await navigator.clipboard.writeText(t);notice('تم نسخ الرسالة؛ الصقها في واتساب');}
function drafts(){const list=$('draftList');list.replaceChildren();$('pendingCount').textContent=state.drafts.filter(d=>d.status==='pending').length;for(const d of state.drafts){const row=el('div',undefined,'item'),info=el('div'),a=el('div',undefined,'actions');info.append(el('strong',d.destination.name+' · '+labels[d.destination.type]),el('p',d.status==='confirmed'?'تم التأكيد يدويًا':'بانتظار الإرسال اليدوي','muted'),el('pre',d.message,'message'));const link=el('a',d.destination.type==='chat'?'فتح محادثة بالنص':'فتح الوجهة','btn');link.target='_blank';link.rel='noopener noreferrer';link.href=d.destination.type==='chat'?'https://web.whatsapp.com/send?phone='+encodeURIComponent(d.destination.target)+'&text='+encodeURIComponent(d.message):d.destination.target||'https://web.whatsapp.com/';a.append(button('نسخ النص',()=>copy(d.message).catch(e=>notice(e.message,true))),link);if(d.status==='pending')a.append(button('تأكيد أنني أرسلت',()=>{if(window.confirm('هل أرسلت هذه الرسالة بالفعل؟'))run(async()=>{const r=await api('confirm',{id:Number(d.id),message:d.message});update(r.state);notice('تم تسجيل تأكيدك اليدوي');});}));row.append(info,a);list.append(row);}if(!list.children.length)list.append(el('div','لا توجد رسائل جاهزة. أضف وجهة واحفظها ثم جهّز الرسائل أو انتظر تغير الأسعار.','empty'));}
function update(s,reset=false){state=s;if(reset||!config)syncForm();else{fields();preview();}const f=s.snapshot||{};if(!reset&&!discovery&&config.cards?.length===0&&s.config.cards===null&&Object.keys(f).length){config.cards=initialCards(config,f);cardEditor()}drawCards('liveCards',initialCards(s.config,f),f);$('sourceName').textContent=s.config.url?new URL(s.config.url).hostname:'';$('last').textContent=Number(s.checked_at)?new Date(Number(s.checked_at)*1000).toLocaleString('ar-EG',{timeZone:'Africa/Cairo'}):'—';$('status').textContent=s.error_text||(s.config.enabled?'المراقبة مفعلة أثناء فتح الصفحة':'المراقبة متوقفة');drafts();syncWa(reset);$('events').replaceChildren();for(const e of s.events){const row=el('div',undefined,'item');row.append(el('strong',e.detail),el('span',e.created_at+' UTC','muted'));$('events').append(row);}if(!$('events').children.length)$('events').append(el('div','لا يوجد سجل حتى الآن','empty'));}
async function openApp(){logged=true;$('accountLabel').textContent=account.username+' · حساب '+account.id;$('accountLabel').hidden=false;$('accountsTab').hidden=!account.manager;$('auth').hidden=true;$('app').hidden=false;$('logout').hidden=false;update(await api('state'),true);if(state.config.enabled){try{update((await api('poll',{})).state);}catch(e){notice(e.message,true);}}schedule();}
async function init(){try{const r=await api('session');csrf=r.csrf;setup=r.setup;account=r.account;document.documentElement.dataset.schema=String(r.schema||'');if(r.authenticated){await openApp();return;}$('authStatus').hidden=true;$('retry').hidden=true;$('authForm').hidden=false;$('keyWrap').hidden=!setup;$('key').required=setup;$('authTitle').textContent=setup?'إنشاء مدير النظام':'تسجيل الدخول';$('password').autocomplete=setup?'new-password':'current-password';}catch(e){$('authStatus').textContent=e.message;$('authStatus').hidden=false;$('retry').hidden=false;notice(e.message,true);}}
$('retry').onclick=init;$('authForm').onsubmit=e=>{e.preventDefault();run(async()=>{const r=await api(setup?'setup':'login',{username:$('username').value,password:$('password').value,key:$('key').value});csrf=r.csrf;account=r.account;$('password').value='';$('key').value='';notice('');await openApp();});};$('logout').onclick=()=>run(async()=>{await api('logout',{});logged=false;location.reload();});
$('poll').onclick=()=>run(async()=>{const r=await api('poll',{force:true});update(r.state);notice(r.result.skipped?'تم الجلب مؤخرًا؛ أعد المحاولة بعد ثوانٍ':'تم تحديث البيانات');},$('poll'));
$('prepare').onclick=()=>run(async()=>{const r=await api('prepare',{});update(r.state);notice('تم تجهيز المسودات حسب الإعدادات المحفوظة');},$('prepare'));
for(const b of document.querySelectorAll('.save'))b.onclick=()=>run(async()=>{for(const id of ['url','interval','template','minSeconds','dailyLimit','minChangePercent'])config[id]=['interval','minSeconds','dailyLimit','minChangePercent'].includes(id)?Number($(id).value):$(id).value;for(const id of ['enabled','first','nullChanges','monitorAll','allowDegraded'])config[id]=$(id).checked;config.url=config.url.trim();if(config.url!==state.config.url&&config.url!==discovery?.url)throw Error('اقرأ حقول المصدر الجديد قبل الحفظ');if(config.cards.some(c=>!c.value))throw Error('اختر قيمة لكل بطاقة');if(config.url!==state.config.url&&config.cards.some(c=>!numericSource(dataset()[c.value])||[c.name,c.unit].some(k=>k&&!Object.hasOwn(dataset(),k))))throw Error('راجع حقول البطاقات غير المتاحة في المصدر الجديد');const r=await api('settings',config);update(r.state,true);notice('تم حفظ الإعدادات');if(!r.state.snapshot){const fresh=await api('poll',{force:true});update(fresh.state,true);}},b);
$('monitorAll').onchange=()=>{config.monitorAll=$('monitorAll').checked;fields();};$('fieldSearch').oninput=fields;$('template').oninput=preview;$('insert').onclick=()=>{const t=$('template');t.setRangeText('{{'+$('variables').value+'}}',t.selectionStart,t.selectionEnd,'end');t.focus();preview();};
$('destType').onchange=()=>{$('destTarget').placeholder=$('destType').value==='chat'?'201xxxxxxxxx':'رابط واتساب الرسمي';};$('destinationForm').onsubmit=e=>{e.preventDefault();if(!editingDestination&&config.destinations.length>=20){notice('الحد الأقصى 20 وجهة',true);return;}const name=$('destName').value.trim(),type=$('destType').value,rawTarget=$('destTarget').value.trim(),target=type==='chat'?normalizedPhone(rawTarget):rawTarget;const groupLink=/^https:\/\/chat\.whatsapp\.com\/[\w-]+$/;const channelLink=/^https:\/\/(?:www\.)?whatsapp\.com\/channel\/[\w-]+$/;if((type==='group'&&!groupLink.test(target))||(type==='channel'&&!channelLink.test(target))){notice('أدخل رابط واتساب الرسمي المطابق لنوع الوجهة',true);return;}if(!name||(type==='chat'&&!/^[1-9]\d{6,14}$/.test(target))||(type!=='chat'&&target&&!/^https:\/\/(?:chat\.whatsapp\.com\/[\w-]+|(?:www\.)?whatsapp\.com\/channel\/[\w-]+)$/.test(target))){notice('تحقق من اسم الوجهة والرقم الدولي أو الرابط',true);return;}if(type==='chat'&&config.destinations.some(d=>d.id!==editingDestination&&d.type==='chat'&&d.target===target)){notice('الرقم موجود مسبقًا',true);return;}const d=config.destinations.find(d=>d.id===editingDestination);if(d)Object.assign(d,{name,type,target});else config.destinations.push({id:newId(),name,type,target});editingDestination=null;$('destinationForm').reset();$('destType').onchange();destinations();notice('تم تحديث الوجهة محليًا؛ اضغط حفظ الوجهات');};
function showTab(tab){for(const x of document.querySelectorAll('[data-tab]'))x.classList.toggle('active',x.dataset.tab===tab);for(const x of document.querySelectorAll('[data-page]'))x.hidden=x.dataset.page!==tab;}
for(const b of document.querySelectorAll('[data-tab]'))b.onclick=()=>{showTab(b.dataset.tab);if(b.dataset.tab==='accounts'&&account?.manager)void loadAccounts();};
async function loadAccounts(){
 const status=$('accountsStatus'),list=$('accountList');
 status.textContent='جارٍ تحميل المستخدمين…';
 try{
  const r=await api('accounts');
  list.replaceChildren();
  for(const user of r.accounts){const row=el('div',undefined,'item');row.append(el('strong',user.username),el('span',(user.role==='manager'?'مدير النظام · ':'حساب · ')+user.id+' · '+(Number(user.active)?'نشط':'معطل'),'muted'));if(user.role!=='manager'){const op=Number(user.active)?'disable':'enable';row.append(button(op==='disable'?'تعطيل':'تفعيل',()=>{if(confirm('تعديل حالة الحساب وإلغاء جلساته ومفاتيحه؟'))run(async()=>{await api('account_change',{id:Number(user.id),operation:op});await loadAccounts();});}));}const pass=el('input');pass.type='password';pass.autocomplete='new-password';pass.minLength=12;pass.placeholder='كلمة المرور الجديدة';pass.setAttribute('aria-label','كلمة المرور الجديدة لـ '+user.username);pass.hidden=true;const save=button('حفظ كلمة المرور',()=>{if(pass.value.length<12)return notice('كلمة المرور من 12 حرفًا على الأقل',true);if(confirm('تغيير كلمة المرور وإلغاء جلسات الحساب ومفاتيحه؟'))run(async()=>{const password=pass.value;pass.value='';await api('account_change',{id:Number(user.id),operation:'reset',password});if(Number(user.id)===Number(account.id))location.reload();else await loadAccounts();});});save.hidden=true;row.append(button('إعادة كلمة المرور',()=>{pass.hidden=false;save.hidden=false;pass.focus();}),pass,save);list.append(row);}
  status.textContent=r.accounts.length?'':'لا توجد حسابات';
 }catch(e){status.textContent=e.message;}
}
$('accountForm').onsubmit=e=>{
 e.preventDefault();
 run(async()=>{
  const r=await api('account_create',{username:$('accountName').value,password:$('accountPassword').value});
  $('accountForm').reset();
  await loadAccounts();
  notice('أُضيف المستخدم '+r.account.username);
 });
};
function normalizedPhone(raw){const value=raw.trim().replace(/[٠-٩]/g,n=>String(n.charCodeAt(0)-1632)).replace(/[۰-۹]/g,n=>String(n.charCodeAt(0)-1776)).replace(/[\s()-]/g,'').replace(/^\+/, '').replace(/^00/,'');return /^[1-9]\d{6,14}$/.test(value)?value:'';}
function newId(){return Array.from(crypto.getRandomValues(new Uint8Array(12)),n=>n.toString(16).padStart(2,'0')).join('');}
function savedMessage(){if(!state?.snapshot)return '';return renderTemplate(state.config.template,state.snapshot);}
let waEdited=false;
function syncWa(reset){const list=$('waDestination'),old=list.value;list.replaceChildren();const opt=el('option','رقم يدوي');opt.value='';list.append(opt);for(const d of state.config.destinations){const o=el('option',d.name+' — '+labels[d.type]);o.value=d.id;list.append(o);}list.value=state.config.destinations.some(d=>d.id===old)?old:'';if(reset||!waEdited){$('waMessage').value=savedMessage();waEdited=false;}updateWaLink();}
function updateWaLink(){const d=state?.config.destinations.find(d=>d.id===$('waDestination').value),m=$('waMessage').value,phone=d?.type==='chat'?d.target:normalizedPhone($('waPhone').value);$('waPhoneWrap').hidden=!!d;const approval=d?.type==='group'||d?.type==='channel'?d.target:d?.type==='web'?d.name:phone;$('waApprovalValue').value=approval||'';$('waApprovalCopy').disabled=!approval;$('waApprovalHint').textContent=d&&d.type!=='chat'?'للمجموعة أو القناة، انسخ الرابط الرسمي إلى قائمة السماح في الإضافة.':'للرقم يجب أن يظهر في عنوان واتساب؛ إذا ظهر اسم محفوظ، يتحقق العامل من الرقم في معلومات جهة الاتصال.';const a=$('waSend');let href='';if(m.trim()){if(d&&d.type!=='chat')href=d.target||'https://web.whatsapp.com/';else if(phone)href='https://web.whatsapp.com/send?phone='+encodeURIComponent(phone)+'&text='+encodeURIComponent(m);}if(href)a.href=href;else a.removeAttribute('href');a.setAttribute('aria-disabled',String(!href));$('waHint').textContent=d&&d.type!=='chat'?'انسخ النص أولًا، ثم افتح واتساب واختر المجموعة أو القناة واضغط إرسال.':href?'سيفتح واتساب بالنص الجاهز؛ اضغط إرسال داخل واتساب.':'اختر وجهة أو أدخل رقمًا دوليًا وأضف نصًا.';}
$('waSend').onclick=e=>{if(!$('waSend').hasAttribute('href')){e.preventDefault();notice('حدد وجهة صحيحة ونص الرسالة أولًا',true);}};
$('waApprovalCopy').onclick=()=>run(async()=>{await copy($('waApprovalValue').value);notice('تم نسخ قيمة السماح؛ أضفها كسطر داخل الإضافة ثم احفظ.');});$('waDestination').onchange=updateWaLink;$('waPhone').oninput=updateWaLink;$('waMessage').oninput=()=>{waEdited=true;updateWaLink();};$('waRefreshMessage').onclick=()=>{waEdited=false;$('waMessage').value=savedMessage();updateWaLink();};$('waCopy').onclick=()=>{const m=$('waMessage').value;if(!m.trim())return notice('لا يوجد نص للنسخ',true);copy(m).catch(e=>notice(e.message,true));};$('goWhatsApp').onclick=()=>showTab('whatsapp');$('manageDestinations').onclick=()=>showTab('destinations');
$('waTest').onclick=()=>run(async()=>{$('waTestResult').hidden=true;const r=await api('test_delivery',{}),t=r.test;$('waTestStatus').textContent=(t.would_prepare?'نجح الاختبار — ':'لم يكتمل مسار التجهيز — ')+t.reason+' | الوجهات المحفوظة: '+t.destinations;$('waTestFields').textContent=t.fields.length?'الحقول المختبرة: '+t.fields.join(', '):'لا توجد حقول مختبرة';$('waTestMessage').textContent=t.message;$('waTestResult').hidden=false;},$('waTest'));
$('destinationSearch').oninput=destinations;
$('importBtn').onclick=()=>{let added=0,invalid=0,duplicate=0,limit=0;for(const line of $('importContacts').value.split(/\r?\n/).map(s=>s.trim()).filter(Boolean)){const sep=line.lastIndexOf(',');const phone=normalizedPhone(sep<0?line:line.slice(sep+1)),name=(sep<0?phone:line.slice(0,sep).trim())||phone;if(!phone||new TextEncoder().encode(name).length>200){invalid++;continue;}if(config.destinations.some(d=>d.type==='chat'&&d.target===phone)){duplicate++;continue;}if(config.destinations.length>=20){limit++;continue;}config.destinations.push({id:newId(),name,type:'chat',target:phone});added++;}$('importResult').textContent=`تمت إضافة ${added}، مكررة ${duplicate}، غير صالحة ${invalid}، تجاوز الحد ${limit}. اضغط حفظ الوجهات لتفعيلها.`;destinations();};
let discovery=null;
const dataset=()=>discovery?.url===$('url').value.trim()?discovery.fields:($('url').value.trim()===state?.config.url?state.snapshot||{}:{});
const numericSource=v=>(typeof v==='number'||typeof v==='string'&&v.trim()!=='')&&Number.isFinite(Number(v));
const leaf=k=>k.split('/').pop().replace(/~1/g,'/').replace(/~0/g,'~');
function defaultCard(value,f){
 const parent=value.slice(0,value.lastIndexOf('/')),key=value.split('/').pop();
 const path=keys=>keys.find(k=>typeof f[k]==='string'&&f[k].trim())||'';
 return {value,title:'',name:path(['/labels/'+key,parent+'/label',parent+'/name']),unit:path([parent+'/unit',parent+'/currency','/unit','/currency'])};
}
function initialCards(c,f){
 if(Array.isArray(c.cards))return c.cards;
 const refs=Array.from(c.template.matchAll(/\{\{\s*(\/[^{}|\r\n]+)/g),m=>m[1].trim());
 const candidates=[...new Set([...refs,...c.watch])].filter(k=>numericSource(f[k]));
 return candidates.slice(0,12).map(k=>defaultCard(k,f));
}
function drawCards(target,cards,f){
 const box=$(target);box.replaceChildren();
 for(const c of cards){
  const a=el('article'),v=f[c.value],title=c.title||f[c.name]||leaf(c.value);
  const label=el('small',title);label.title=c.value;
  const val=el('strong',numericSource(v)?String(v):'—');
  a.append(label,val,el('span',numericSource(v)?String(f[c.unit]??''):'القيمة غير متاحة'));
  box.append(a);
 }
 if(!cards.length)box.append(el('article','اختر بطاقات الأسعار من الإعدادات والمصدر.'));
}
function showCards(){
 const f=dataset();drawCards('cardPreview',config.cards||[],f);
}
function cardEditor(){
 const box=$('cardRows'),f=dataset(),keys=Object.keys(f).filter(k=>k.length<=512&&!/[{}|\r\n]/.test(k));
 const numbers=keys.filter(k=>numericSource(f[k]));
 box.replaceChildren();
 config.cards.forEach((row,i)=>{
  const group=el('div',undefined,'cardentry');
  const select=(key,label,list,empty)=>{
   const wrap=el('label',label),sel=el('select');
   sel.dir='auto';sel.add(new Option(empty,''));
   for(const k of list)sel.add(new Option(k+' · '+renderVal(f[k]).slice(0,65),k));
   if(row[key]&&!list.includes(row[key]))sel.add(new Option(row[key]+' · غير متاح',row[key]));
   sel.value=row[key];sel.onchange=()=>{row[key]=sel.value;if(key==='value'){Object.assign(row,defaultCard(sel.value,f),{title:row.title});cardEditor();}else showCards();};
   wrap.append(sel);group.append(wrap);
  };
  select('value','القيمة '+(i+1),numbers,'اختر قيمة رقمية');
  select('name','اسم من المصدر',keys,'اسم الحقل');
  select('unit','الوحدة من المصدر',keys,'بدون وحدة');
  const title=el('label','اسم بديل اختياري'),input=el('input');input.value=row.title;input.maxLength=60;input.oninput=()=>{row.title=input.value;showCards()};title.append(input);group.append(title);
  const tools=el('div',undefined,'cardtools');
  for(const [label,delta] of [['أعلى',-1],['أسفل',1],['حذف',0]]){
   const b=el('button',label);b.type='button';b.disabled=i+delta<0||i+delta>=config.cards.length;
   b.onclick=()=>{config.cards.splice(i,1);if(delta)config.cards.splice(i+delta,0,row);cardEditor()};tools.append(b);
  }
  group.append(tools);box.append(group);
 });
 $('addCard').disabled=!numbers.length||config.cards.length>=24;
 $('readReport').textContent=keys.length?keys.length+' حقل · '+numbers.length+' قيمة رقمية':'أدخل الرابط ثم اقرأ الحقول';
 showCards();
}
$('url').oninput=()=>{discovery=null;cardEditor();fields();preview()};
$('readSource').onclick=()=>run(async()=>{
 const url=$('url').value.trim();if(!url)throw Error('أدخل رابط المصدر');
 const r=await api('source_preview',{url});
 if(url!==$('url').value.trim())return;
 discovery={url,fields:r.fields};
 if(config.cards.length===0&&state.config.cards===null)config.cards=initialCards(config,r.fields);
 cardEditor();fields();preview();notice('تمت قراءة الحقول دون تغيير إعدادات النشر.');
},$('readSource'));
$('addCard').onclick=()=>{
 const f=dataset(),available=Object.keys(f).filter(k=>k.length<=512&&!/[{}|\r\n]/.test(k)&&numericSource(f[k]));
 const key=available.find(k=>!config.cards.some(c=>c.value===k))||available[0];
 if(key&&config.cards.length<24){config.cards.push(defaultCard(key,f));cardEditor()}
};
$('useCards').onclick=()=>{
 if(!config.cards.length)return notice('أضف بطاقة أولًا',true);
 config.monitorAll=$('monitorAll').checked=false;config.watch=[...new Set(config.cards.map(c=>c.value))];fields();notice('تم تحديد قيم البطاقات للمراقبة. احفظ لتطبيق الاختيار.');
};
$('buildMessage').onclick=()=>{
 if(!config.cards.length||config.cards.some(c=>!c.value))return notice('اختر قيمة لكل بطاقة أولًا',true);
 if($('template').value.trim()&&!confirm('استبدال نص المحرر بقالب من البطاقات؟ لن يتغير القالب المحفوظ حتى تضغط حفظ.'))return;
 const token=k=>'{{'+k+'}}';
 $('template').value=config.cards.map(c=>(c.title||(c.name?token(c.name):leaf(c.value)))+' — '+token(c.value)+(c.unit?' '+token(c.unit):'')).join('\n');
 preview();notice('تم إعداد القالب. راجع المعاينة في محرر الرسائل ثم احفظ.');
};

init();
