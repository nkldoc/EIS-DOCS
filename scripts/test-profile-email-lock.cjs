const fs=require('fs'),vm=require('vm'),assert=require('assert');
const source=fs.readFileSync(__dirname+'/../app/public/docMain/profile-email.js','utf8');
function node(){return {hidden:false,value:'',disabled:false,textContent:'',listeners:{},addEventListener(type,fn){this.listeners[type]=fn;},after(value){this.afterNode=value;},focus(){}};}
const ids=Object.fromEntries(['profileEmailValue','profileEmailForm','profileEmailInput','profileEmailMessage','profileEmailEdit','profileEmailCancel'].map(id=>[id,node()]));
const submit=node(),profile=node(),requests=[],events=[];let response;
ids.profileEmailForm.querySelector=()=>submit;
vm.runInNewContext(source,{window:{},document:{getElementById:id=>ids[id],createElement:node,querySelector:()=>({content:'csrf'}),querySelectorAll:()=>[profile],dispatchEvent:event=>events.push(event.type)},Event:class{constructor(type){this.type=type;}},confirm:()=>true,fetch:async(url,options)=>{requests.push(options);return {ok:true,json:async()=>response};}});
(async()=>{
  response={success:true,email:'saved@example.test',can_save:false,can_request:true};await profile.listeners.click();
  const reset=ids.profileEmailMessage.afterNode;
  assert(ids.profileEmailEdit.hidden&&ids.profileEmailForm.hidden&&!reset.hidden);
  ids.profileEmailEdit.listeners.click();assert(ids.profileEmailForm.hidden,'Hidden edit cannot bypass locked state');
  const count=requests.length;await ids.profileEmailForm.listeners.submit({preventDefault(){}});assert.equal(requests.length,count,'Locked form must not issue a save');
  response={success:true,email:'saved@example.test',can_save:false,can_request:false,request_status:'PENDING'};
  await reset.listeners.click();assert(reset.hidden);assert.equal(JSON.parse(requests.at(-1).body).action,'request_reset');
  response={success:true,email:'saved@example.test',can_save:true,can_request:false,request_status:'APPROVED'};await profile.listeners.click();
  assert(!ids.profileEmailEdit.hidden&&!ids.profileEmailForm.hidden);
  ids.profileEmailInput.value='new@example.test';response={success:true,email:'new@example.test',can_save:false,can_request:true};
  await ids.profileEmailForm.listeners.submit({preventDefault(){}});
  assert.equal(JSON.parse(requests.at(-1).body).email,'new@example.test');assert(ids.profileEmailForm.hidden&&ids.profileEmailEdit.hidden);assert(events.includes('EIS_PROFILE_EMAIL_SAVED'));
  console.log('PASS profile UI: locked form, no direct save, pending request, approved one-shot edit, relock and verification refresh');
})().catch(error=>{console.error(error);process.exitCode=1;});
