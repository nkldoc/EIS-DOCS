(() => {
  'use strict';
  const form=document.getElementById('chat-form'),input=document.getElementById('chat-question'),log=document.getElementById('chat-log');
  const send=document.getElementById('chat-send'),reset=document.getElementById('chat-reset'),status=document.getElementById('chat-status');
  const csrf=document.querySelector('meta[name="app-csrf"]').content;
  let busy=false,ready=false,pending=false,pollTimer=null,polls=0;
  function controls(value){busy=value;send.disabled=busy||pending||!ready;reset.disabled=busy;input.disabled=busy||pending;}
  function nextPollDelay(){const delay=Math.min(15000,2000*Math.pow(1.5,Math.min(polls,6)));polls++;return delay;}
  function append(role,text){
    log.querySelector('.ai-chat-empty')?.remove();
    const entry=document.createElement('article'),label=document.createElement('strong'),body=document.createElement('div');
    entry.className='ai-chat-message '+(role==='user'?'user':'assistant');label.textContent=role==='user'?'คุณ':'AI';body.textContent=text;entry.append(label,body);log.append(entry);log.scrollTop=log.scrollHeight;
  }
  function empty(){log.replaceChildren();const note=document.createElement('p');note.className='ai-chat-empty';note.textContent='เริ่มต้นด้วยคำถาม หรือเลือกตัวอย่างด้านล่าง';log.append(note);}
  async function request(action,question){
    const controller=new AbortController(),timeout=setTimeout(()=>controller.abort(),145000);
    try{
      const response=await fetch('document-assistant.php',{method:'POST',credentials:'same-origin',cache:'no-store',signal:controller.signal,headers:{'Content-Type':'application/json','X-CSRF-Token':csrf},body:JSON.stringify({action,question})});
      const data=await response.json().catch(()=>({}));
      if(!response.ok||!data.success){const error=new Error(data.message||`บริการตอบกลับ HTTP ${response.status}`);error.status=response.status;throw error;}
      return data;
    }catch(error){if(error.name==='AbortError')throw new Error('หมดเวลารอ กรุณาโหลดหน้าใหม่เพื่อตรวจผลก่อนส่งซ้ำ');throw error;}
    finally{clearTimeout(timeout);}
  }
  form.addEventListener('submit',async event=>{
    event.preventDefault();const question=input.value.trim();if(busy||pending||!ready||!question)return;
    controls(true);status.textContent='AI กำลังตอบ…';
    try{const data=await request('chat',question);append('user',question);append('model',data.answer);input.value='';status.textContent='ตอบแล้ว สามารถถามต่อได้';}
    catch(error){status.textContent=error.message;if(error.status===409)await loadHistory();}
    finally{controls(false);input.focus();}
  });
  reset.addEventListener('click',async()=>{
    if(busy||!confirm(pending?'ยกเลิกการรอและเริ่มบทสนทนาใหม่หรือไม่? คำขอที่ส่งไปแล้วอาจยังประมวลผลต่อ':'ล้างบริบทและเริ่มบทสนทนาใหม่หรือไม่?'))return;
    clearTimeout(pollTimer);controls(true);
    try{const data=await request('chat-reset');pending=false;polls=0;empty();status.textContent=data.message || (ready?'เริ่มบทสนทนาใหม่แล้ว':'ผู้ดูแลยังไม่ได้ตั้งค่า Gemini API key/model');}
    catch(error){status.textContent=error.message;}
    finally{controls(false);if(pending)pollTimer=setTimeout(loadHistory,nextPollDelay());}
  });
  document.querySelectorAll('[data-example]').forEach(button=>button.addEventListener('click',()=>{if(!busy&&!pending){input.value=button.dataset.example;input.focus();}}));
  async function loadHistory(){
    clearTimeout(pollTimer);controls(true);
    try{
      const data=await request('chat-history');ready=!!data.ai_ready;pending=!!data.pending;
      empty();data.history.forEach(turn=>append(turn.role,turn.parts.map(part=>part.text||'').join('\n')));
      status.textContent=pending?'AI กำลังตอบคำขอก่อนหน้า หน้านี้จะโหลดผลให้อัตโนมัติ':ready?'พร้อมถามตอบ':'ผู้ดูแลยังไม่ได้ตั้งค่า Gemini API key/model';
      if(pending)pollTimer=setTimeout(loadHistory,nextPollDelay());
      else polls=0;
    }catch(error){pending=false;status.textContent=error.message;}
    finally{controls(false);}
  }
  window.addEventListener('pagehide',()=>clearTimeout(pollTimer));
  loadHistory();
})();
