(() => {
  const display = document.getElementById('profileEmailValue');
  const form = document.getElementById('profileEmailForm');
  const input = document.getElementById('profileEmailInput');
  const message = document.getElementById('profileEmailMessage');
  const button = form.querySelector('button');
  const edit = document.getElementById('profileEmailEdit');
  const cancel = document.getElementById('profileEmailCancel');
  const requestReset = document.createElement('button');
  requestReset.id='profileEmailReset'; requestReset.type='button'; requestReset.className='btn btn-subtle btn-sm'; requestReset.textContent='ขอปลดล็อกอีเมล'; requestReset.hidden=true; message.after(requestReset);
  let currentEmail = '';
  let canSave = false;
  let loading = false;
  async function request(method = 'GET', email, action = 'save') {
    const response = await fetch(window.EISProfileEndpoints?.email || 'profile-email.php', {method, credentials:'same-origin', cache:'no-store', headers:{'Content-Type':'application/json','X-CSRF-Token':document.querySelector('meta[name="app-csrf"]').content}, ...(method === 'POST' ? {body:JSON.stringify({email,action})} : {})});
    const result = await response.json().catch(() => null);
    if (!result) {
      if (!response.ok) throw new Error(`บริการโปรไฟล์ตอบกลับ HTTP ${response.status}`);
      throw new Error('บริการโปรไฟล์ส่งข้อมูลไม่ถูกต้อง');
    }
    if (!response.ok || !result.success) throw new Error(result.message || 'โหลดอีเมลไม่สำเร็จ');
    return result;
  }
  function render(result) {
    currentEmail = result.email;
    canSave = !!result.can_save;
    edit.hidden = !currentEmail || !canSave;
    requestReset.hidden = !result.can_request;
    display.textContent = result.email || 'ยังไม่ได้ระบุอีเมล';
    form.hidden = !result.can_save;
    input.value = '';
    message.textContent = result.request_status==='PENDING'?'ส่งคำขอแล้ว รอ admin ปลดล็อก':result.request_status==='APPROVED'?'admin ปลดล็อกแล้ว บันทึกอีเมลใหม่ได้หนึ่งครั้ง':currentEmail?'บันทึกอีเมลแล้ว · ล็อกการแก้ไข ต้องขอให้ admin ปลดล็อก':'';
  }
  async function load() {
    if (loading) return;
    loading = true; canSave=false; form.hidden = true; edit.hidden = true; requestReset.hidden=true; message.textContent = ''; display.textContent = 'กำลังโหลด…';
    try { render(await request()); } catch(error) { display.textContent = '—'; message.textContent = error.message; } finally { loading = false; }
  }
  document.querySelectorAll('[data-user-action="profile"]').forEach(element => element.addEventListener('click', load));
  edit.addEventListener('click', () => { if(!canSave)return; form.hidden = false; input.value = currentEmail; input.focus(); message.textContent = ''; });
  requestReset.addEventListener('click',async()=>{
    if(!confirm('ส่งคำขอให้ admin ปลดล็อกเพื่อเปลี่ยนอีเมลหรือไม่?'))return;
    requestReset.disabled=true;
    try{render(await request('POST',undefined,'request_reset'));}
    catch(error){message.textContent=error.message;}
    finally{requestReset.disabled=false;}
  });
  cancel.addEventListener('click', () => { form.hidden = true; input.value = ''; message.textContent = ''; });
  form.addEventListener('submit', async event => {
    event.preventDefault(); if(!canSave)return; button.disabled = true; message.textContent = 'กำลังบันทึก…';
    try { render(await request('POST', input.value.trim())); document.dispatchEvent(new Event('EIS_PROFILE_EMAIL_SAVED')); }
    catch(error) { message.textContent = error.message; }
    finally { button.disabled = false; }
  });
})();
