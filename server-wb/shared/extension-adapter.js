chrome.runtime.onMessage.addListener((m,s,reply)=>{
 if(s.id!==chrome.runtime.id||m.type!=='diagnosePublication')return false;
 diagnosePublication(m.destination||{}).then(reply);
 return true;
});
chrome.runtime.onMessage.addListener((m,s,reply)=>{if(s.id!==chrome.runtime.id)return false;if(m.type==='inspect'){reply({ready:ready(),names:names(),uniqueNames:uniqueNames(),hasDraft:!!text(composer()),header:headerNames()[0]||''});return false;}if(m.type==='diagnose'){const d=m.destination||{};reply({ready:ready(),header:headerNames()[0]||'',searchAvailable:!!sidebarSearch(),composerAvailable:!!composer(),hasDraft:!!text(composer()),numberVerified:d.type==='chat'&&headerOK(d),nameVerified:d.type!=='chat'&&headerOK(d)});return false;}if(m.type==='send'){send(m.job,async()=>{const r=await chrome.runtime.sendMessage({type:'authorizeSend',id:m.job.id,lease:m.job.lease});return r?.authorized===true;}).then(reply);return true;}return false;});
