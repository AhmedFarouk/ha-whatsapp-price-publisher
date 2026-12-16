'use strict';
// Exact origin only; avoid relying on browser URL-match filtering.
function isWhatsAppTab(tab){
  if(!Number.isInteger(tab?.id))return false;
  try{return new URL(tab.url).origin==='https://web.whatsapp.com';}catch{return false;}
}
function chooseWhatsAppTab(activeTabs,allTabs){
  const active=activeTabs.find(isWhatsAppTab);
  if(active)return {tab:active};
  const matches=allTabs.filter(isWhatsAppTab);
  if(matches.length===1)return {tab:matches[0]};
  return {error:matches.length===0?'لم يتم العثور على تبويب WhatsApp Web. افتح واتساب الرسمي ثم حاول مجددًا.':`تم العثور على ${matches.length} تبويبات واتساب. انتقل إلى التبويب المطلوب ثم افتح الإضافة واضغط اعتماد.`};
}
async function findWhatsAppTab(){
  const active=await chrome.tabs.query({active:true,currentWindow:true});
  const all=await chrome.tabs.query({});
  return chooseWhatsAppTab(active,all);
}

// An extension update can leave an existing WhatsApp tab without a receiver.
async function inspectWhatsAppTab(tabId, retry=true){
 const tab=await chrome.tabs.get(tabId);
 if(!isWhatsAppTab(tab))throw Error('[INVALID_TAB] اعتمد تبويب WhatsApp Web الرسمي');
 try{return await chrome.tabs.sendMessage(tabId,{type:'inspect'});}
 catch(error){
  if(!retry||!/Receiving end does not exist|Could not establish connection/i.test(error.message))throw error;
  if(!chrome.scripting)throw error;
  await chrome.scripting.executeScript({target:{tabId},files:['whatsapp.js']});
  return chrome.tabs.sendMessage(tabId,{type:'inspect'});
 }
}
