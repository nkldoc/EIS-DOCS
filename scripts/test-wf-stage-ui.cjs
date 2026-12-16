const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const path = require('node:path');
const root = path.join(__dirname, '../app/public/docMain');
const context = vm.createContext({window:{}});
vm.runInContext(fs.readFileSync(path.join(root,'signature-defaults.js'),'utf8'),context);
const defaults = context.window.EisSignatureDefaults;
function field(name, order, enabled) {
  const result = {assigneeName:name, signerName:`(${name})`, wfOrder:order};
  defaults.apply(result, defaults.roles.find(role => role.order === order), enabled);
  return result;
}
assert.equal(field('เจ้าหน้าที่ทดสอบ',1,true).position,'เจ้าหน้าที่พัสดุ');
assert.equal(field('เจ้าหน้าที่ทดสอบ',2,true).position,'เจ้าหน้าหัวหน้าสายงานพัสดุ');
assert.equal(field('นายภูริวัชร์ เชาว์โรจนนนท์',4,true).position,'หัวหน้าเจ้าหน้าที่');
const deputy = field('เกียรติดำรงค์ จันทร์พิพัฒน์กุล',6,true);
assert.ok(deputy.signerName.includes('ผู้ช่วยศาสตราจารย์'));
assert.ok(deputy.position.startsWith('รองคณบดี'));
assert.equal(deputy.hiddenRows.includes('approval'),false);
const dean = field('จักราวุธ มณีฤทธิ์',8,true);
assert.equal(dean.actingForPresident,'ปฏิบัติการแทนอธิการบดี');
assert.equal(dean.approval,'อนุมัติ');
assert.equal(field('จักราวุธ มณีฤทธิ์',8,false).signerName,'(จักราวุธ มณีฤทธิ์)');
assert.equal(field('บุคคลอื่น',4,true).signerName,'(บุคคลอื่น)');
const source = fs.readFileSync(path.join(root,'app.js'),'utf8');
vm.runInContext(source.slice(source.indexOf('  function emptyWfOrders('),source.indexOf('  function wfVisibilityOptions(')),context);
for (const stageCount of [5,8]) {
  assert.equal(context.emptyWfOrders({stageCount,members:[]}).length,stageCount);
  assert.deepEqual(Array.from(context.emptyWfOrders({stageCount,members:[{wfOrder:3}]})),Array.from({length:stageCount},(_,i)=>i+1).filter(i=>i!==3));
}
assert.equal(context.emptyWfOrders({members:[{wfOrder:1}]}).length,0);
vm.runInContext('var state = {groups:[{id:"test",stageCount:5,members:[{wfOrder:1}]}],selectedGroupId:"test"}; var hint; function setWfGroupHint(message){hint=message;}',context);
assert.equal(context.validateWfStages(),false);
assert.ok(context.hint.includes('2, 3, 4, 5'));
vm.runInContext('state.groups[0].members = [1,2,3,4,5].map(wfOrder=>({wfOrder}));',context);
assert.equal(context.validateWfStages(),true);
console.log('PASS: signature default rules, opt-out, 5/8 empty stages, gaps and incomplete route validation');
