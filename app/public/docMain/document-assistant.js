(() => {
  'use strict';
  let csrf = '', profile = null;
  const endpoint = window.EISProfileEndpoints?.assistant || 'document-assistant.php';
  const element = (tag, text) => { const node = document.createElement(tag); if (text) node.textContent = text; return node; };
  async function status() {
    const response = await fetch(endpoint, {credentials:'same-origin', cache:'no-store'});
    const data = await response.json();
    if (!response.ok || !data.success) throw new Error(data.message || 'โหลดข้อมูลผู้ช่วยไม่สำเร็จ');
    csrf = data.csrf; profile = data; return data;
  }
  async function request(action, values = {}) {
    if (!csrf) await status();
    const controller = new AbortController();
    const timeout = setTimeout(() => controller.abort(), 145000);
    try {
      const response = await fetch(endpoint, {method:'POST', credentials:'same-origin', cache:'no-store', signal:controller.signal,
        headers:{'Content-Type':'application/json', 'X-CSRF-Token':csrf}, body:JSON.stringify({action, ...values})});
      const data = await response.json().catch(() => ({}));
      if (!response.ok || !data.success) throw new Error(data.message || `บริการตอบกลับ HTTP ${response.status}`);
      return data;
    } catch (error) {
      if (error.name === 'AbortError') throw new Error('หมดเวลารอ กรุณาตรวจผลก่อนส่งคำขอหรืออีเมลซ้ำ');
      throw error;
    } finally { clearTimeout(timeout); }
  }
  function emailControls(host) {
    const section = element('section'); section.className='pin-card email-verification-card';
    const heading=element('div'); heading.className='pin-card-heading';
    const symbol=element('span','@');symbol.className='pin-symbol';symbol.setAttribute('aria-hidden','true');
    const title=element('div');title.append(element('strong','ยืนยันอีเมลก่อนส่งสรุป AI'));const caption=element('p','รับรหัส OTP 6 หลักที่อีเมลในโปรไฟล์');caption.className='pin-caption';title.append(caption);heading.append(symbol,title);
    const label = element('p', 'อีเมลจากโปรไฟล์: กำลังโหลด…');label.className='pin-card-state';
    const send = element('button', 'ส่งรหัส OTP'); send.type = 'button';send.className='btn btn-primary btn-sm';
    const code = element('input'); code.type = 'text'; code.inputMode = 'numeric'; code.maxLength = 6; code.pattern='[0-9]{6}'; code.autocomplete = 'one-time-code'; code.placeholder = '••••••'; code.className='pin-input'; code.setAttribute('aria-label', 'รหัสยืนยันอีเมล 6 หลัก');
    const verify = element('button', 'ยืนยันอีเมล'); verify.type = 'button';verify.className='btn btn-primary btn-sm';
    const message = element('p'); message.setAttribute('role','status');
    const sendActions=element('div');sendActions.className='pin-card-actions';sendActions.append(send);
    const field=element('label','รหัสยืนยันอีเมล');field.className='pin-field';field.append(code);
    const verifyActions=element('div');verifyActions.className='pin-form-actions';verifyActions.append(verify);
    section.append(heading, label, sendActions, field, verifyActions, message); host.append(section);
    let busy = false;
    async function load() {
      const data = await status();
      label.textContent = data.email ? `${data.email} · ${data.verified ? 'ยืนยันแล้ว' : 'ยังไม่ยืนยัน'}` : 'กรุณาบันทึกอีเมลในหน้าโปรไฟล์ก่อน';
      send.disabled = verify.disabled = !data.email || !data.mail_ready || data.impersonating;
      message.textContent = '';
      if (!data.mail_ready) message.textContent = 'ผู้ดูแลยังไม่ได้ตั้งค่า SMTP';
      else if (data.impersonating) message.textContent = 'กลับบัญชีจริงก่อนยืนยันหรือส่งอีเมล';
      return data;
    }
    async function perform(action) {
      if (busy) return;
      busy = true; send.disabled = verify.disabled = true;
      message.textContent = 'กำลังดำเนินการ…';
      try {
        const data = await request(action, {code:code.value.trim()});
        code.value = ''; await load(); message.textContent = data.message;
      } catch (error) { message.textContent = error.message; }
      finally { busy = false; send.disabled = verify.disabled = !profile?.email || !profile?.mail_ready || !!profile?.impersonating; }
    }
    send.onclick = () => perform('otp-send');
    verify.onclick = () => perform('otp-verify');
    return {load:() => load().catch(error => {message.textContent=error.message;})};
  }

  const profileAnchor = document.getElementById('profileEmailMessage');
  if (profileAnchor) {
    const host = element('div'); (document.getElementById('profileEmailReset') || profileAnchor).after(host);
    const controls = emailControls(host);
    document.querySelectorAll('[data-user-action="profile"]').forEach(button => button.addEventListener('click', controls.load));
    document.addEventListener('EIS_PROFILE_EMAIL_SAVED', controls.load);
  }
  const ask = document.getElementById('aiCheckBtn');
  if (!ask) return;
  ask.textContent = 'ถาม AI จากเอกสารนี้';
  const panel = ask.closest('.ai-review-panel');
  panel.querySelector('h3').textContent = 'ผู้ช่วยตรวจเอกสาร AI';
  panel.querySelector('label').textContent = 'คำถามเกี่ยวกับเอกสาร';
  const summary = element('button','สรุปข้อความที่ต้องแก้ไข'); summary.type='button'; summary.style.marginTop='8px';
  const mail = element('button','ส่งสรุปไปอีเมลที่ยืนยัน'); mail.type='button'; mail.style.marginTop='8px';
  const notice = element('p','คำถามและ PDF จะส่งไปบริการ Gemini เมื่อกดถามหรือสรุป โปรดตรวจทานผลก่อนนำไปใช้');
  notice.style.cssText='font-size:12px;line-height:1.6';
  ask.after(summary); summary.after(notice);
  const log = document.getElementById('aiCheckResult');
  log.setAttribute('role','log'); log.setAttribute('aria-label','ประวัติถามตอบ AI');
  const connection = document.getElementById('aiCheckStatus');
  const emailHost = element('div'); panel.append(emailHost);
  const controls = emailControls(emailHost); emailHost.append(mail);
  const parameters = new URLSearchParams(location.search);
  new URLSearchParams(location.hash.slice(1)).forEach((value,key)=>parameters.set(key,value));
  const id = () => Number(parameters.get('docs_id'));
  let busy = false;
  function append(who, text) {
    const entry = element('div'); entry.style.cssText='border-bottom:1px solid #ddd;padding:8px 0';
    entry.append(element('strong',who), element('div',text)); log.append(entry); log.classList.add('visible'); log.scrollTop=log.scrollHeight;
  }
  async function run(action) {
    if (busy) return;
    const question = document.getElementById('aiPromptInput').value.trim();
    if (!Number.isInteger(id()) || id()<1) { connection.textContent='กรุณาเปิดเอกสารจากรายการตรวจสอบก่อน'; return; }
    if (action==='question' && !question) { connection.textContent='กรุณาระบุคำถาม'; return; }
    busy=true; ask.disabled=summary.disabled=mail.disabled=true;
    connection.textContent=action==='send-summary'?'กำลังส่งสรุป…':'กำลังอ่านเอกสารและประมวลผล…';
    try {
      const data = await request(action,{docs_id:id(),question});
      if (data.answer) {append('คุณ',action==='summary'?'สรุปข้อความที่ต้องแก้ไข':question); append('AI',data.answer);}
      connection.textContent=data.message || 'ได้รับคำตอบแล้ว สามารถถามต่อหรือสรุปจุดแก้ไขได้';
    } catch(error) { connection.textContent=error.message; }
    finally {busy=false; ask.disabled=summary.disabled=mail.disabled=false;}
  }
  ask.onclick=()=>run('question'); summary.onclick=()=>run('summary');
  mail.onclick=()=>{if(confirm('ส่งสรุปล่าสุดไปยังอีเมลที่ยืนยันในโปรไฟล์หรือไม่?'))run('send-summary');};
  (async()=>{
    try {
      await controls.load();
      if (profile && !profile.ai_ready) connection.textContent='ผู้ดูแลยังไม่ได้ตั้งค่า Gemini API key/model';
      if (id()>0) {
        const history=await request('history',{docs_id:id()});
        history.history.forEach(turn=>append(turn.role==='model'?'AI':'คุณ',turn.parts.map(part=>part.text||'').join('\n')));
      }
    } catch(error) {connection.textContent=error.message;}
  })();
})();
