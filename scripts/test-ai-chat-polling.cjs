const fs=require('fs'),vm=require('vm'),assert=require('assert');
const source=fs.readFileSync(__dirname+'/../app/public/docMain/ai-chat.js','utf8');
function element(){
  const listeners={};
  return {disabled:false,value:'',textContent:'',dataset:{},classList:{add(){}},style:{},scrollTop:0,listeners,
    addEventListener(type,fn){listeners[type]=fn;},append(){},replaceChildren(){},querySelector(){return null;},remove(){}};
}
const ids=Object.fromEntries(['chat-form','chat-question','chat-log','chat-send','chat-reset','chat-status'].map(id=>[id,element()]));
const timers=[];let pending=true,timerId=0;
const context={
  document:{getElementById:id=>ids[id],querySelector:()=>({content:'csrf'}),querySelectorAll:()=>[],createElement:element},
  window:{addEventListener(){}},
  fetch:async(url,options)=>{
    const action=JSON.parse(options.body).action;
    if(action==='chat-reset'){pending=false;return {ok:true,status:200,json:async()=>({success:true,cancelled:true,message:'ยกเลิกการรอแล้ว'})};}
    return {ok:true,status:200,json:async()=>({success:true,ai_ready:true,pending,history:[]})};
  },
  AbortController:class{abort(){}},
  confirm:()=>true,
  setTimeout(callback,delay){const id=++timerId;if(delay!==145000)timers.push({id,callback,delay});return id;},
  clearTimeout(id){const index=timers.findIndex(timer=>timer.id===id);if(index>=0)timers.splice(index,1);},
};
vm.runInNewContext(source,context);
const flush=()=>new Promise(resolve=>setImmediate(resolve));
async function tick(){const timer=timers.shift();assert(timer,'Expected another automatic poll');await timer.callback();await flush();}
(async()=>{
  await flush();
  for(let i=0;i<105;i++)await tick();
  assert.equal(timers.length,1,'Polling must continue after the old 100-poll cutoff');
  assert(timers[0].delay<=15000,'Long-running polling must back off to a bounded interval');
  assert.equal(ids['chat-reset'].disabled,false,'A pending request must remain cancellable');
  assert.equal(ids['chat-send'].disabled,true,'New chats must stay disabled while work is pending');
  await ids['chat-reset'].listeners.click();
  assert.equal(pending,false,'Reset should cancel the pending chat marker');
  assert.equal(ids['chat-status'].textContent,'ยกเลิกการรอแล้ว','Reset should report cancellation');
  assert.equal(ids['chat-send'].disabled,false,'Chat input should unlock after reset');
  assert.equal(ids['chat-reset'].disabled,false,'Reset should remain available after recovery');
  console.log('PASS AI chat recovery: keeps polling, permits reset during pending work, and unlocks after reset');
})().catch(error=>{console.error(error);process.exitCode=1;});
