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
  fetch:async()=>({ok:true,status:200,json:async()=>({success:true,ai_ready:true,pending,history:[]})}),
  AbortController:class{abort(){}},
  confirm:()=>true,
  setTimeout(callback,delay){if(delay===145000)return ++timerId;timers.push({callback,delay});return ++timerId;},
  clearTimeout(){},
};
vm.runInNewContext(source,context);
const flush=()=>new Promise(resolve=>setImmediate(resolve));
async function tick(){const timer=timers.shift();assert(timer,'Expected another automatic poll');await timer.callback();await flush();}
(async()=>{
  await flush();
  for(let i=0;i<105;i++)await tick();
  assert.equal(timers.length,1,'Polling must continue after the old 100-poll cutoff');
  assert(timers[0].delay<=15000,'Long-running polling must back off to a bounded interval');
  pending=false;await tick();
  assert.equal(ids['chat-status'].textContent,'พร้อมถามตอบ','Completed response should restore the ready status');
  assert.equal(ids['chat-send'].disabled,false,'Chat input should be enabled after completion');
  assert.equal(ids['chat-reset'].disabled,false,'Reset should be enabled after completion');
  console.log('PASS AI chat polling: continues beyond 100 checks, backs off, and unlocks when work completes');
})().catch(error=>{console.error(error);process.exitCode=1;});
