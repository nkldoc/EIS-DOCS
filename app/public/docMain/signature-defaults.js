/* Shared defaults for the layout editor and the read-only preview. */
window.EisSignatureDefaults = (() => {
const roles = [
                    {id: 'PROCUREMENT_OFFICER', order: 1, name: 'เจ้าหน้าที่'},
                    {id: 'PROCUREMENT_LINE_HEAD', order: 2, name: 'หัวหน้าซื้อจ้าง'},
                    {id: 'ASSISTANT_PROCUREMENT_HEAD_SECRETARY', order: 3, name: 'เลขาผู้ช่วยหัวหน้าพัสดุ'},
                    {id: 'PROCUREMENT_HEAD', order: 4, name: 'หัวหน้าพัสดุ'},
                    {id: 'ASSISTANT_DEPUTY_DEAN_SECRETARY', order: 5, name: 'เลขาผู้ช่วยรองคณบดี'},
                    {id: 'DEPUTY_DEAN', order: 6, name: 'รองคณบดี'},
                    {id: 'ASSISTANT_DEAN_SECRETARY', order: 7, name: 'เลขาผู้ช่วยคณบดี'},
                    {id: 'DEAN', order: 8, name: 'คณบดี'}
                ];
function apply(field, role, useWorkflowSignatureDefaults = false) {
                    const faculty = 'คณะแพทยศาสตร์วชิรพยาบาล';
                    const roleId = role && role.id;
                    const positions = {
                        PROCUREMENT_OFFICER: 'เจ้าหน้าที่พัสดุ',
                        PROCUREMENT_LINE_HEAD: 'เจ้าหน้าหัวหน้าสายงานพัสดุ',
                        PROCUREMENT_HEAD: 'หัวหน้าเจ้าหน้าที่',
                        DEPUTY_DEAN: `รองคณบดี${faculty}`,
                        DEAN: `คณบดี${faculty}`
                    };
                    field.signText = 'ลงชื่อ';
                    field.committee = role && role.name ? role.name : '';
                    field.position = positions[roleId] || (role && role.name) || '';
                    const workflowPositions = {1:'เจ้าหน้าที่พัสดุ',2:'เจ้าหน้าหัวหน้าสายงานพัสดุ'};
                    if (workflowPositions[Number(field.wfOrder)]) field.position = workflowPositions[Number(field.wfOrder)];
                    field.faculty = roleId === 'DEAN' || roleId === 'DEPUTY_DEAN' ? '' : faculty;
                    field.actingForPresident = roleId === 'DEAN' ? 'ปฏิบัติการแทนอธิการบดี' : '';
                    field.organization = 'มหาวิทยาลัยนวมินทราธิราช';
                    field.hiddenRows = ['approval', 'signText', 'committee', 'signedDate'];
                    if (useWorkflowSignatureDefaults) {
                        const name = String(field.assigneeName || field.signerName || '').replace(/[\s()]/g,'');
                        let personDefaults = null;
                        if ((name.includes('เกียรติดำรงค์') || name.includes('เกียรตีดำรงค์')) && name.includes('จันทร์พิพัฒน์กุล')) {
                            personDefaults = {signerName:'(ผู้ช่วยศาสตราจารย์เกียรติดำรงค์ จันทร์พิพัฒน์กุล)',position:'รองคณบดี'+faculty,faculty:'',actingForPresident:'',organization:'มหาวิทยาลัยนวมินทราธิราช',approval:'อนุมัติตามข้อ ๑ และ ๒ / ลงนามแล้ว ตามข้อ ๓'};
                        } else if (name.includes('จักราวุธ') && name.includes('มณีฤทธิ์')) {
                            personDefaults = {signerName:'(ผู้ช่วยศาสตราจารย์จักราวุธ มณีฤทธิ์)',position:'คณบดี'+faculty,faculty:'',actingForPresident:'ปฏิบัติการแทนอธิการบดี',organization:'มหาวิทยาลัยนวมินทราธิราช',approval:'อนุมัติ'};
                        } else if (name.includes('ภูริวัชร์') && name.includes('เชาว์โรจนนนท์')) {
                            personDefaults = {signerName:'(นายภูริวัชร์ เชาว์โรจนนนท์)',position:'หัวหน้าเจ้าหน้าที่',faculty,actingForPresident:'',organization:'มหาวิทยาลัยนวมินทราธิราช'};
                        }
                        if (personDefaults) {
                            Object.assign(field, personDefaults);
                            if (personDefaults.approval) field.hiddenRows = field.hiddenRows.filter(key => key !== 'approval');
                        }
                    }

                }
return {apply, roles};
})();
