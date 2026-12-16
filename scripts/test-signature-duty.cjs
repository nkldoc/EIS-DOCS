const assert=require('node:assert/strict');
const fs=require('node:fs');
const vm=require('node:vm');
const html=fs.readFileSync(`${__dirname}/../app/public/docMain/signature-pad.html`,'utf8');
for(const match of html.matchAll(/<script\b[^>]*>([\s\S]*?)<\/script>/gi))new vm.Script(match[1]);
const fields=[
  {user_id:'1',page:1,reviewAction:true,signAction:false,approveAction:false},
  {user_id:'1',page:18,reviewAction:true,signAction:false,approveAction:false},
  {user_id:'1',page:1,reviewAction:true,signAction:true,approveAction:false},
  {user_id:'2',page:1,reviewAction:true,signAction:false,approveAction:false},
];
const context=vm.createContext({
  window:{},location:{search:'?review_action=1&sign_action=0&approve_action=0',hash:''},URLSearchParams,
  docIdInput:{value:'first'},userIdInput:{value:'1'},currentTemplateData:{signatureFields:fields},
});
const start=html.indexOf('            function fieldsForCurrentDuty(');
vm.runInContext(html.slice(start,html.indexOf('            function isSelectedUserReviewOnly(',start)),context);
assert.equal(context.selectedUserFields().length,2);
assert.ok(context.selectedUserFields().every(field=>!field.signAction),'Review-only user should not need a future-duty signature');
context.location.search='';context.location.hash='#'+new URLSearchParams({bulk_docs:JSON.stringify([{docId:'first',reviewAction:true,signAction:true,approveAction:false}])});
assert.equal(context.fieldsForCurrentDuty(fields,'1','first').length,1);
context.location.hash='';assert.equal(context.fieldsForCurrentDuty(fields,'1').length,3,'Standalone tool remains compatible');
const orderStart=html.indexOf('            function appendWorkflowOrder(');
context.bulkDocuments=[{docsId:'bulk',wfOrder:7}];context.urlParams=new URLSearchParams({wf_order:4});
vm.runInContext(html.slice(orderStart,html.indexOf('            async function updateWorkflowStatus(',orderStart)),context);
const submitted=[];const form={append:(...args)=>submitted.push(args)};
context.appendWorkflowOrder(form,'single');context.appendWorkflowOrder(form,'bulk');
assert.deepEqual(submitted,[['wf_order','4'],['wf_order','7']]);
console.log('PASS: current-duty fields across pages, review-only vs future signer, bulk duties, stale-tab order binding and signature-page syntax');
