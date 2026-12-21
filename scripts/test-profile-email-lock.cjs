const fs=require('fs'),vm=require('vm'),assert=require('assert');
const source=fs.readFileSync(__dirname+'/../app/public/docMain/profile-email.js','utf8');
function node(){return {hidden:false,value:'',disabled:false,textContent:'',listeners:{},addEventListener(type,fn){this.listeners[type]=fn;},after(value){this.afterNode=value;},focus(){}};}
function createHarness(endpoints={}) {
  const ids=Object.fromEntries(['profileEmailValue','profileEmailForm','profileEmailInput','profileEmailMessage','profileEmailEdit','profileEmailCancel'].map(id=>[id,node()]));
  const submit=node(),profile=node(),requests=[],events=[];
  let response,status=200,invalidJson=false;
  ids.profileEmailForm.querySelector=()=>submit;
  vm.runInNewContext(source,{window:{EISProfileEndpoints:endpoints},document:{getElementById:id=>ids[id],createElement:node,querySelector:()=>({content:'csrf'}),querySelectorAll:()=>[profile],dispatchEvent:event=>events.push(event.type)},Event:class{constructor(type){this.type=type;}},confirm:()=>true,fetch:async(url,options)=>{
    requests.push({url,options});
    return {ok:status>=200&&status<300,status,json:async()=>{if(invalidJson)throw new SyntaxError('invalid JSON');return response;}};
  }});
  return {ids,profile,requests,events,setResponse(value){response=value;},setFailure(code){status=code;invalidJson=true;}};
}
const {ids,profile,requests,events,setResponse,setFailure}=createHarness({email:'api.php?kind=email'});
(async()=>{
  setResponse({success:true,email:'saved@example.test',can_save:false,can_request:true});await profile.listeners.click();
  assert.equal(requests[0].url,'api.php?kind=email','Bridge profile must use its configured endpoint');
  const reset=ids.profileEmailMessage.afterNode;
  assert(ids.profileEmailEdit.hidden&&ids.profileEmailForm.hidden&&!reset.hidden);
  ids.profileEmailEdit.listeners.click();assert(ids.profileEmailForm.hidden,'Hidden edit cannot bypass locked state');
  const count=requests.length;await ids.profileEmailForm.listeners.submit({preventDefault(){}});assert.equal(requests.length,count,'Locked form must not issue a save');
  setResponse({success:true,email:'saved@example.test',can_save:false,can_request:false,request_status:'PENDING'});
  await reset.listeners.click();assert(reset.hidden);assert.equal(JSON.parse(requests.at(-1).options.body).action,'request_reset');
  setResponse({success:true,email:'saved@example.test',can_save:true,can_request:false,request_status:'APPROVED'});await profile.listeners.click();
  assert(!ids.profileEmailEdit.hidden&&!ids.profileEmailForm.hidden);
  ids.profileEmailInput.value='new@example.test';setResponse({success:true,email:'new@example.test',can_save:false,can_request:true});
  await ids.profileEmailForm.listeners.submit({preventDefault(){}});
  assert.equal(JSON.parse(requests.at(-1).options.body).email,'new@example.test');assert(ids.profileEmailForm.hidden&&ids.profileEmailEdit.hidden);assert(events.includes('EIS_PROFILE_EMAIL_SAVED'));

  setFailure(500);await profile.listeners.click();
  assert.match(ids.profileEmailMessage.textContent,/HTTP 500/,'HTML IIS errors should show the HTTP status');

  const direct=createHarness();
  direct.setResponse({success:true,email:'saved@example.test',can_save:false,can_request:false});
  await direct.profile.listeners.click();
  assert.equal(direct.requests[0].url,'profile-email.php','EIS-DOCS profile must retain its local endpoint');
  console.log('PASS profile UI: both endpoint modes, locked edit, one-shot approval, error status and verification refresh');
})().catch(error=>{console.error(error);process.exitCode=1;});
