<?php
declare(strict_types=1);
// php -n scripts/Test-ProfileEmailLock.php: SQL stubs, no real DB or email.
const SQLSRV_FETCH_ASSOC=2;
final class Auth {
    public static function impersonating(): bool {return !empty($GLOBALS['impersonating']);}
}
final class DocumentAccess {
    public static function userId(): string {return (string)$GLOBALS['uid'];}
}
final class AdminDocuments {
    public static function requireAdmin(): void {if($GLOBALS['uid']!==1 || Auth::impersonating()){http_response_code(403);throw new RuntimeException('admin required');}}
}
final class EmailFixtureStatement {
    public function __construct(public array $rows=[],public int $affected=1) {}
}
function sqlsrv_fetch_array($s,$mode){return array_shift($s->rows)?:false;}
function sqlsrv_free_stmt($s){}
function sqlsrv_rows_affected($s){return $s->affected;}
function sqlsrv_begin_transaction($db){$GLOBALS['beforeEmailTransaction']=$GLOBALS['emailFixture'];return true;}
function sqlsrv_commit($db){return empty($GLOBALS['failEmailCommit']);}
function sqlsrv_rollback($db){$GLOBALS['emailFixture']=$GLOBALS['beforeEmailTransaction'];return true;}
function sqlsrv_query($db,string $sql,array $p=[]){
    $f=&$GLOBALS['emailFixture'];
    if(str_starts_with($sql,'SELECT e.dc_emp_id'))return new EmailFixtureStatement($p[0]==='7'?[['dc_emp_id'=>42,'c_email'=>$f['email']]]:[]);
    if(str_starts_with($sql,'SELECT email_version'))return new EmailFixtureStatement($f['version']===null?[]:[['email_version'=>$f['version']]]);
    if(str_starts_with($sql,'SELECT TOP 1 request_id,status')){
        $rows=array_filter($f['requests'],static fn($r)=>(string)$r['user_id']===(string)$p[0] && $r['employee_id']===$p[1] && $r['original_email']===$p[2] && $r['email_version']===$p[3]);
        return new EmailFixtureStatement($rows?[end($rows)]:[]);
    }
    if(str_starts_with($sql,'INSERT dbo.DOCS_EMAIL_RESET_REQUEST')){
        $id=count($f['requests'])+1;$f['requests'][$id]=['request_id'=>$id,'user_id'=>$p[0],'employee_id'=>$p[1],'original_email'=>$p[2],'email_version'=>$p[3],'status'=>'PENDING'];
        return new EmailFixtureStatement([['request_id'=>$id]]);
    }
    if(str_starts_with($sql,'SELECT user_id,employee_id'))return new EmailFixtureStatement(isset($f['requests'][$p[0]])?[$f['requests'][$p[0]]]:[]);
    if(str_starts_with($sql,'UPDATE NMU_DATACENTER.dbo.dc_emp')){
        if($f['email']!==$p[2] || !empty($GLOBALS['failEmailUpdate']))return new EmailFixtureStatement([],0);
        $f['email']=$p[0];return new EmailFixtureStatement();
    }
    if(str_starts_with($sql,'UPDATE dbo.DOCS_PROFILE_EMAIL_STATE')){
        if($f['version']===null)return new EmailFixtureStatement([],0);
        $f['version']++;return new EmailFixtureStatement();
    }
    if(str_starts_with($sql,'INSERT dbo.DOCS_PROFILE_EMAIL_STATE')){$f['version']=1;return new EmailFixtureStatement();}
    if(str_contains($sql,"SET status='APPROVED'")){
        $id=$p[1];if(($f['requests'][$id]['status']??'')!=='PENDING')return new EmailFixtureStatement([],0);
        $f['requests'][$id]['status']='APPROVED';$f['requests'][$id]['approved_by']=$p[0];return new EmailFixtureStatement();
    }
    if(str_contains($sql,"SET status='CONSUMED'")){$f['requests'][$p[0]]['status']='CONSUMED';return new EmailFixtureStatement();}
    if(str_contains($sql,"SET status='STALE'")){
        foreach($f['requests'] as &$r)if($r['employee_id']===$p[0] && in_array($r['status'],['PENDING','APPROVED'],true))$r['status']='STALE';
        return new EmailFixtureStatement();
    }
    if(str_starts_with($sql,'INSERT dbo.DOCS_NOTIFICATION')){$f['notifications']++;return new EmailFixtureStatement();}
    if(str_starts_with($sql,'UPDATE dbo.DOCS_NOTIFICATION'))return new EmailFixtureStatement();
    throw new RuntimeException('Unexpected fixture query: '.$sql);
}
require_once dirname(__DIR__).'/app/src/ProfileEmail.php';
$checks=0;$uid=7;$impersonating=false;$failEmailCommit=false;$failEmailUpdate=false;
$_SESSION=[];
function checkEmail(bool $ok,string $message):void{global $checks;if(!$ok)throw new RuntimeException($message);$checks++;}
function rejectEmail(callable $fn,int $status):void{http_response_code(200);try{$fn();}catch(Throwable $e){checkEmail(http_response_code()===$status,'Unexpected rejection: '.$e->getMessage());return;}throw new RuntimeException('Expected rejection');}
$emailFixture=['email'=>'','version'=>null,'requests'=>[],'notifications'=>0];
checkEmail(ProfileEmail::profile(null)['can_save'],'Empty email must be writable');
ProfileEmail::save(null,'first@example.test');
checkEmail($emailFixture['version']===1 && $emailFixture['email']==='first@example.test','First save');
$profile=ProfileEmail::profile(null);
checkEmail(!$profile['can_save'] && $profile['can_request'],'First save must immediately lock');
rejectEmail(static fn()=>ProfileEmail::save(null,'second@example.test'),403);
checkEmail($emailFixture['email']==='first@example.test','Rejected API overwrite must not change email');
ProfileEmail::requestReset(null);ProfileEmail::requestReset(null);
checkEmail(count($emailFixture['requests'])===1 && $emailFixture['notifications']===1,'Duplicate request must not duplicate notices');
checkEmail(ProfileEmail::profile(null)['request_status']==='PENDING','Pending profile');
rejectEmail(static fn()=>ProfileEmail::approveReset(null,1),403);
$uid=1;ProfileEmail::approveReset(null,1);
checkEmail($emailFixture['requests'][1]['approved_by']==='1','Approval audit');
rejectEmail(static fn()=>ProfileEmail::approveReset(null,1),409);
$uid=7;checkEmail(ProfileEmail::profile(null)['can_save'],'Approval must unlock one save');
$failEmailUpdate=true;rejectEmail(static fn()=>ProfileEmail::save(null,'second@example.test'),409);$failEmailUpdate=false;
checkEmail($emailFixture['requests'][1]['status']==='APPROVED' && $emailFixture['version']===1,'Failed CAS must keep grant');
$failEmailCommit=true;
try{ProfileEmail::save(null,'second@example.test');throw new LogicException('Expected failed commit');}catch(RuntimeException $e){checkEmail($emailFixture['email']==='first@example.test','Commit failure must roll back email');}
$failEmailCommit=false;
ProfileEmail::save(null,'second@example.test');
checkEmail($emailFixture['requests'][1]['status']==='CONSUMED' && $emailFixture['version']===2,'Grant consumed once and version increments');
rejectEmail(static fn()=>ProfileEmail::save(null,'third@example.test'),403);
$impersonating=true;$_SESSION['impersonation_admin']=['user_type'=>2];
rejectEmail(static fn()=>ProfileEmail::requestReset(null),403);
rejectEmail(static fn()=>ProfileEmail::save(null,'third@example.test'),403);
$uid=1;rejectEmail(static fn()=>ProfileEmail::approveReset(null,1),403);
$impersonating=false;$uid=7;
ProfileEmail::requestReset(null);
$emailFixture['email']='externally-changed@example.test';$uid=1;
rejectEmail(static fn()=>ProfileEmail::approveReset(null,2),409);
$uid=8;rejectEmail(static fn()=>ProfileEmail::profile(null),404);
echo "PASS: $checks email-lock checks; first save, direct API rejection, admin-only one-shot approval, replay, CAS/rollback, impersonation and stale requests (no real DB)\n";
