const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const source = fs.readFileSync(`${__dirname}/../app/public/docMain/app.js`,'utf8');
const elements = new Map();
const $ = selector => {
  if(!elements.has(selector)) elements.set(selector,{innerHTML:'',textContent:'',showModal(){}});
  return elements.get(selector);
};
const route = Array.from({length:30},(_,index)=>({
  docs_dtl_id:index+1,wf_order:index+1,user_id:`user-${Math.floor(index/6)}`,signer_name:`Signer ${Math.floor(index/6)+1}`,
  review_action:true,sign_action:index>=12,approve_action:index>=24,sign_status:'PENDING',review_marks:[],
}));
const context = vm.createContext({$,fetch:async()=>({ok:true,json:async()=>({success:true,document:{doc_no:'Test',route}})}),
  escapeHtml:value=>String(value??'').replaceAll('<','&lt;'),formatThaiDate:()=>'',formatThaiDateTime:value=>value||'pending',
});
vm.runInContext(source.slice(source.indexOf('  function summarizeDocumentRoute('),source.indexOf('  function formatThaiDate(')),context);
const original = JSON.stringify(route);
const result = context.summarizeDocumentRoute(route);
assert.equal(result.length,5);assert.equal(result[0].total_count,6);
assert.deepEqual(Array.from(result,item=>item.summary_order),[1,2,3,4,5]);
assert.equal(JSON.stringify(route),original,'Summary must not alter persisted workflow');
const mixed = [
  {...route[0],sign_status:'DONE',signed_at:'2026-12-16 10:00:00',review_marks:[{page:1,description:'Fix'}]},
  {...route[1]},
  {...route[2],sign_status:'DONE',signed_at:'2026-12-16 12:00:00',review_marks:[{page:1,description:'Fix'}]},
];
const partial=context.summarizeDocumentRoute(mixed)[0];
assert.equal(partial.done_count,2);assert.equal(partial.sign_status,'PENDING');
assert.equal(partial.signed_at,'2026-12-16 12:00:00');assert.equal(partial.review_marks.length,1);
assert.equal(partial.sign_action,false);assert.equal(partial.review_action,true);
assert.equal(context.summarizeDocumentRoute([...mixed,{...route[0],sign_action:true}]).length,2,'Same person with a different duty is a separate unit');
const rejected=context.summarizeDocumentRoute([...mixed,{...route[3],decision:'REJECT',rejection_reason:'Reason'}])[0];
assert.equal(rejected.decision,'REJECT');assert.equal(rejected.rejection_reason,'Reason');
assert.equal(context.summarizeDocumentRoute(mixed.map(item=>({...item,sign_status:'DONE'})))[0].sign_status,'DONE');
assert.equal(context.summarizeDocumentRoute([{...route[0],signer_name:'Same'},{...route[6],signer_name:'Same'}]).length,2);
assert.equal(context.summarizeDocumentRoute(null).length,0);
(async()=>{
  await context.openDocumentDetail('test');
  let body=$('#docDetailBody').innerHTML;
  assert.equal((body.match(/<li class=/g)||[]).length,5);
  assert.equal((body.match(/Signer 1</g)||[]).length,1);
  assert.ok(!body.includes('WF 30'));
  route.splice(0,route.length,...mixed);
  await context.openDocumentDetail('test');
  body=$('#docDetailBody').innerHTML;
  assert.ok(body.includes('2/3'));
  console.log('PASS: 30 route rows summarized as 5 signers, stable source, partial/completed/rejected status, review notes and dialog rendering');
})().catch(error=>{console.error(error);process.exitCode=1;});
