'use strict';
if(typeof importScripts==='function')importScripts('tab-selection.js');
let running=false,activeSend=null;const store=chrome.storage.local;
async function request(c,action,b={}){const saved=await store.get(['accountId','url','token']);if(saved.accountId&&c.accountId&&Number(saved.accountId)!==Number(c.accountId))throw Error('[ACCOUNT_MISMATCH] تغير الحساب المحلي');if(saved.token&&saved.token!==c.token||saved.url&&saved.url!==c.url)throw Error('[ACCOUNT_MISMATCH] تغير الربط المحلي');const account=c.accountId||saved.accountId;if(!account&&action!=='worker_status')throw Error('احفظ الربط مرة واحدة لتأكيد رقم الحساب');const u=new URL('index.php',c.url);u.searchParams.set('action',action);const r=await fetch(u,{method:'POST',credentials:'omit',redirect:'error',headers:{'Content-Type':'application/json','X-HA-Token':c.token,'X-HA-Protocol':'334',...(account?{'X-HA-Account':String(account)}:{}),'X-HA-Device':c.deviceId||(await store.get('deviceId')).deviceId||''},body:JSON.stringify(b),signal:AbortSignal.timeout(20000)});const d=await r.json();if(!r.ok){const e=Error(d.error||'HTTP '+r.status);e.code=d.code;throw e;}return d;}
const phone=s=>{const raw=String(s).trim();if(!/^[+0-9\s()-]+$/.test(raw))return '';return raw.replace(/\D/g,'').replace(/^00/,'');};
function approvalLink(type,value){
 const pattern=type==='group'?/^https:\/\/chat\.whatsapp\.com\/([A-Za-z0-9_-]+)\/?$/u:
  /^https:\/\/(?:www\.)?whatsapp\.com\/channel\/([A-Za-z0-9_-]+)\/?$/u;
 return pattern.exec(String(value??'').trim())?.[1]||'';
}
function approved(c,d){
 const list=Array.isArray(c.approved)?c.approved:[];
 if(d.type==='group'||d.type==='channel'){
  const link=approvalLink(d.type,d.target);
  return !!link&&list.some(value=>approvalLink(d.type,value)===link);
 }
 return d.type==='chat'&&list.some(n=>phone(n)===d.target);
}
function approvalError(d){
 if(d.type==='group'||d.type==='channel')return '[LINK_NOT_APPROVED] احفظ رابط واتساب الرسمي للوجهة في اللوحة وأضف الرابط نفسه إلى قائمة السماح في الإضافة';
 return d.type==='chat'?'الرقم غير معتمد محليًا: '+d.target+' — أضف الرقم الدولي إلى الإضافة واحفظ. للرقم المحفوظ باسم، يمكن إثبات الرقم من لوحة معلومات جهة الاتصال.':'الاسم غير معتمد محليًا: '+d.name+' — أضف الاسم المطابق إلى قائمة السماح في الإضافة واحفظ.';
}
async function connection(){const c=await store.get(['url','token','approved','tabId','paused','deviceId','bindingId']);if(c.paused)throw Error('الاتصال متوقف محليًا؛ احفظ الربط أو اعتمد تبويب واتساب.');if(!c.url)throw Error('رابط لوحة التحكم غير محفوظ.');if(!c.token)throw Error('مفتاح الربط غير محفوظ.');let tab;try{if(Number.isInteger(c.tabId))tab=await chrome.tabs.get(c.tabId);}catch{}if(!tab||!tab.url?.startsWith('https://web.whatsapp.com/')){const candidates=await chrome.tabs.query({url:'https://web.whatsapp.com/*'});if(candidates.length!==1)throw Error('افتح تبويب واتساب واحدًا في ملف المتصفح المخصص');tab=candidates[0];c.tabId=tab.id;await store.set({tabId:tab.id});}if(!tab.url?.startsWith('https://web.whatsapp.com/'))throw Error('التبويب المعتمد لم يعد على واتساب؛ اعتمد التبويب الصحيح.');let view;try{view=typeof inspectWhatsAppTab==='function'?await inspectWhatsAppTab(c.tabId):await chrome.tabs.sendMessage(c.tabId,{type:'inspect'});}catch{throw Error('أعد تحميل تبويب واتساب بعد تثبيت الإضافة');}if(!view?.ready)throw Error('سجل الدخول إلى واتساب عبر QR وانتظر تحميل القائمة');return {c,view};}
async function acknowledge(c, job, result){
 const body={id:job.id,lease:job.lease,status:result.status,detail:result.detail};
 await store.set({pendingReceipt:{url:c.url,bindingId:c.bindingId,body}});
 await request(c,'worker_ack',body);
 await store.set({pendingReceipt:null});
}
async function flushReceipt(c){
 const {pendingReceipt}=await store.get('pendingReceipt');
 if(!pendingReceipt)return;
 if(pendingReceipt.url!==c.url||pendingReceipt.bindingId!==c.bindingId){await store.set({quarantinedReceipt:pendingReceipt,pendingReceipt:null});throw Error('[ACK_BINDING_CHANGED] تم حفظ النتيجة القديمة للمراجعة دون إرسالها للربط الجديد');}
 try{await request(c,'worker_ack',pendingReceipt.body);}
 catch(error){
  if(error.code==='ACK_REJECTED'||error.message.startsWith('[ACK_REJECTED]')){await store.set({quarantinedReceipt:pendingReceipt,pendingReceipt:null});return;}
  throw error;
 }
 await store.set({pendingReceipt:null});
}
// Never navigate or reload WhatsApp as part of delivery. The content script
// selects an exact visible row or searches inside the existing WhatsApp tab.
async function authorizeSend(m,s){
 const current=activeSend;
 if(!current||current.authorized||s.id!==chrome.runtime.id||s.frameId!==0||s.tab?.id!==current.c.tabId||!s.url?.startsWith('https://web.whatsapp.com/')||String(m.id)!==String(current.job.id)||m.lease!==current.job.lease)return {authorized:false};
 const latest=await store.get(['url','token','tabId','approved','paused']);
 if(latest.paused||latest.url!==current.c.url||latest.token!==current.c.token||latest.tabId!==current.c.tabId||!approved(latest,current.job.destination)||activeSend!==current)return {authorized:false};
 current.authorized=true;
 try{await request(current.c,'worker_start',{id:current.job.id,lease:current.job.lease});const after=await store.get(['url','token','tabId','approved','paused']);return {authorized:activeSend===current&&!after.paused&&after.url===current.c.url&&after.token===current.c.token&&after.tabId===current.c.tabId&&approved(after,current.job.destination)};}catch{return {authorized:false};}
}
async function deliver(c,view,job){
 let result;
 try{
  const latest=await store.get(['url','token','tabId','approved','paused']);
  if(latest.paused||latest.url!==c.url||latest.token!==c.token||latest.tabId!==c.tabId)result={status:'failed',detail:'تغير الربط أو توقف الاتصال؛ لم يبدأ الإرسال'};
  else if(!approved(latest,job.destination))result={status:'failed',detail:approvalError(job.destination)};
  else {
   const live=await chrome.tabs.sendMessage(c.tabId,{type:'inspect'});
   if(!live?.ready)result={status:'failed',detail:'جلسة واتساب غير جاهزة'};
   else {
    activeSend={c,job,authorized:false};
    try{result=await chrome.tabs.sendMessage(c.tabId,{type:'send',job});}
    finally{activeSend=null;}
   }
  }
 }catch{result={status:'unknown',detail:'انقطع الاتصال أثناء التنفيذ؛ تحقق من المحادثة'};}
 if(!['observed','failed','unknown'].includes(result?.status))result={status:'unknown',detail:'لم يتم تأكيد النتيجة'};
 try{await acknowledge(c,job,result);}catch{return {...result,detail:'[SERVER_ACK_PENDING] '+result.detail};}return result;
}
async function tick(){
 if(running)return {status:'اتصال قيد التنفيذ'};
 running=true;
 let status='';
 try{
  const c=await store.get(['url','token','paused','bindingId','deviceId']);
  if(c.paused||!c.url||!c.token)throw Error('[BRIDGE_PAUSED_OR_UNPAIRED] تحقق من إيقاف الإضافة وإعداد الربط');
  await flushReceipt(c);
  const {view,c:bound}=await connection();
  const tickResult=await request(bound,'worker_tick');
  if(c.url!==bound.url||c.token!==bound.token)throw Error('[BRIDGE_CONFIG_CHANGED] تغير إعداد الاتصال');
  if(tickResult.scan)await request(bound,'worker_chats',{names:view.names,channelMode:view.channelMode===true});
  if(view.hasDraft)throw Error('[DRAFT_PRESENT] توجد مسودة في المحادثة المفتوحة');
  const {job}=await request(bound,'worker_claim');
  if(job){
   const result=await deliver(bound,view,job);
   status='مهمة '+job.id+': '+result.detail;
  }else status=tickResult.pollError||'متصل · لا توجد مهمة إرسال';
  return {status};
 }catch(e){status=e.message;return {status};}
 finally{running=false;await store.set({status});}
}
async function testDestinations(){const c=await store.get(['url','token','approved','paused']);if(!c.url||!c.token)throw Error('احفظ رابط ومفتاح الربط أولًا');const r=await request(c,'worker_test_destinations');return {destinations:(r.destinations||[]).filter(d=>approved(c,d))};}
async function testSend(destination,manual=false,message=''){if(running)return {status:'عملية جارية؛ لم يبدأ الاختبار'};running=true;let status='';try{const {c,view}=await connection();if(!destination||!approved(c,destination))throw Error('اختر وجهة محفوظة ومعتمدة محليًا');if(view.hasDraft)throw Error('توجد مسودة في واتساب؛ احفظها أو أزلها أولًا');await flushReceipt(c);const {job}=await request(c,manual?'worker_manual_send':'worker_test_send',{id:destination.id,destination,...(manual?{message}:{})});if(!job?.id||!job.lease)throw Error('لم يرجع السيرفر مهمة اختبار صالحة');let result;if(!['id','name','type','target'].every(k=>job.destination?.[k]===destination[k])) {result={status:'failed',detail:'تغيرت الوجهة؛ أوقف الاختبار'};await acknowledge(c,job,result);}else{result=await deliver(c,view,job);}status='اختبار #'+job.id+': '+result.detail;return {status,result:result.status,stages:result.stages};}catch(e){status=e.message;return {status};}finally{running=false;await store.set({status,testStatus:status});}}
async function control(enabled){
 if(running)return {status:'عملية جارية؛ أعد المحاولة بعد انتهائها'};
 running=true;
 try{
  const c=await store.get(['url','token','deviceId']);
  if(enabled){await store.set({paused:false});await connection();}
  const r=await request(c,'worker_control',{enabled});
  await store.set({paused:false,status:enabled?'النشر التلقائي مفعّل':'النشر التلقائي متوقف'});
  return {status:enabled?'النشر التلقائي مفعّل':'النشر التلقائي متوقف',enabled:r.enabled};
 }finally{running=false;}
}
async function alarm(){if(!await chrome.alarms.get('ha-tick'))await chrome.alarms.create('ha-tick',{periodInMinutes:0.5});}chrome.runtime.onInstalled.addListener(alarm);chrome.runtime.onStartup.addListener(alarm);chrome.alarms.onAlarm.addListener(a=>{if(a.name==='ha-tick')void tick();});chrome.runtime.onMessage.addListener((m,s,reply)=>{if(m.type==='authorizeSend'){authorizeSend(m,s).then(reply,()=>reply({authorized:false}));return true;}if(s.id!==chrome.runtime.id||s.tab)return false;let task;if(m.type==='tick')task=tick();else if(m.type==='testDestinations')task=testDestinations();else if(m.type==='testSend')task=testSend(m.destination);else if(m.type==='manualSend')task=testSend(m.destination,true,m.message);else if(m.type==='control')task=control(m.enabled===true);else return false;task.then(reply,e=>reply({status:e.message,error:true}));return true;});void alarm();
