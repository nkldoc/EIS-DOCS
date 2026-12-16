const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const source = fs.readFileSync(`${__dirname}/../app/public/docMain/app.js`,'utf8');
const elements = new Map();
const frame = {};
const $ = selector => {
  if (!elements.has(selector)) elements.set(selector,{innerHTML:'',textContent:''});
  return elements.get(selector);
};
$('#layoutFrame').contentWindow=frame;
const context = vm.createContext({
  $, state:{config:{},procurementDocuments:[],groups:[],signatureBoxes:[],step:3},
  window:{addEventListener:(_,listener)=>context.listener=listener},location:{origin:'https://example.test'},
  ROLES:[{color:'#185eb5'}],renderGroups(){},updateDocumentEditMode(){},renderSignDateOption(){},
  escapeHtml:value=>String(value || '').replaceAll('<','&lt;'),roleColorForGroup:()=> '#185eb5',
  memberActionLabel:m=>[m.reviewAction&&'review',m.signAction&&'sign',m.approveAction&&'approve'].filter(Boolean).join(' / '),
  validateWfStages:()=>true,
});
vm.runInContext(source.slice(source.indexOf('  function wfMemberKey('),source.indexOf('  function initStep3(')),context);
const fields=Array.from({length:6},(_,page)=>Array.from({length:5},(_,index)=>({
  id:`box-${page}-${index}`,wfOrder:index+1,user_id:`user-${index}`,assigneeName:`Signer ${index+1}`,
  page:page+1,reviewAction:true,signAction:index>1,approveAction:index===4,
  wfGroupName:'Test group',xRatio:.1,yRatio:.2,widthRatio:.3,heightRatio:.1,
}))).flat();
const marker=source.indexOf("    const groupId='layout-current';");
const start=source.lastIndexOf("  window.addEventListener('message'",marker);
vm.runInContext(source.slice(start,source.indexOf('  function setWfGroupHint(',marker)),context);
context.listener({origin:'https://example.test',source:frame,data:{type:'EIS_DOCS_LAYOUT_STATE',data:{signatureFields:fields}}});
assert.equal(context.state.signatureBoxes.length,30,'All page placements must remain');
assert.equal(context.state.groups[0].members.length,5,'One route entry per WF');
assert.equal(($('#previewGroups').innerHTML.match(/Signer 1</g)||[]).length,1);
assert.equal(($('#previewBoxes').innerHTML.match(/Signer 1</g)||[]).length,1);
assert.equal(($('#previewBoxes').innerHTML.match(/6 บล็อกลงนาม/g)||[]).length,5);
assert.equal($('#previewBoxCount').textContent,30);
assert.ok(!$('#previewBoxes').innerHTML.includes('px'));
const variants=[
  {wfOrder:1,userId:'a',empName:'Same',reviewAction:true},
  {wfOrder:1,userId:'a',empName:'Same',signAction:true},
  {wfOrder:1,userId:'b',empName:'Same'},
  {wfOrder:2,userId:'a',empName:'Same'},
];
const result=context.summarizeWfMembers(variants);
assert.equal(result.length,3,'Keep different users and different WF stages');
assert.equal(result[0].reviewAction,true);assert.equal(result[0].signAction,true);
assert.equal(variants[0].signAction,undefined,'Do not mutate source');
assert.equal(context.summarizeWfMembers([{wfOrder:1,empName:'( Person )'},{wfOrder:1,empName:'Person'}]).length,1);
vm.runInContext(source.slice(source.indexOf('  function workflowRouteForSave('),source.indexOf("  window.addEventListener('message'",source.indexOf('  function workflowRouteForSave('))),context);
assert.equal(context.workflowRouteForSave().length,5);
console.log('PASS: 30 placements become 5 WF members, summary counts, distinct identities/orders, merged actions and saved route');
