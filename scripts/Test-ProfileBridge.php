<?php
declare(strict_types=1);
// Pure protocol/context tests. No keys, cookies, SQL or mail from production.
require_once dirname(__DIR__).'/app/src/ProfileBridgeTicket.php';
require_once dirname(__DIR__).'/app/src/ProfileContext.php';
class DocumentAccess {static function userId(){return '11';}}
class Auth {static function impersonating(){return true;}static function user(){return ['user_id'=>11];}}
$checks=0;
function bridgeCheck($ok,$message){global $checks;if(!$ok)throw new RuntimeException($message);$checks++;}
function bridgeReject($fn){try{$fn();}catch(RuntimeException $e){global $checks;$checks++;return;}throw new RuntimeException('Expected rejection');}
$key=str_repeat('a',64);$sourceSession=str_repeat('b',64);$now=1000;
$ticket=ProfileBridgeTicket::issue($key,7,$sourceSession,'production',$now);
$claims=ProfileBridgeTicket::verify($ticket,$key,'production',$now+1);
bridgeCheck($claims['uid']===7 && $claims['source_session']===$sourceSession,'Identity binding');
bridgeReject(static fn()=>ProfileBridgeTicket::verify($ticket,str_repeat('c',64),'production',$now+1));
bridgeReject(static fn()=>ProfileBridgeTicket::verify($ticket,$key,'local',$now+1));
bridgeReject(static fn()=>ProfileBridgeTicket::verify($ticket,$key,'production',$now+60));
bridgeReject(static fn()=>ProfileBridgeTicket::verify('not-a-ticket',$key,'production',$now));
bridgeReject(static fn()=>ProfileBridgeTicket::issue($key,0,$sourceSession,'production',$now));
$state=[];$transaction=static function(callable $callback)use(&$state){return $callback($state);};
ProfileBridgeTicket::consume($claims,$transaction,$now+1);
bridgeReject(static fn()=>ProfileBridgeTicket::consume($claims,$transaction,$now+2));
$ticket2=ProfileBridgeTicket::issue($key,7,$sourceSession,'production',$now+61);
$claims2=ProfileBridgeTicket::verify($ticket2,$key,'production',$now+62);
ProfileBridgeTicket::consume($claims2,$transaction,$now+62);
bridgeCheck(count($state['nonces'])===1,'Expired replay markers pruned');
bridgeCheck(ProfileContext::userId()==='11' && ProfileContext::impersonating(),'Normal EIS-DOCS context preserved');
ProfileContext::useBridge(['user_id'=>7,'full_name'=>'Profile fixture']);
bridgeCheck(ProfileContext::userId()==='7' && !ProfileContext::impersonating(),'Bridge scoped to validated profile account');
bridgeCheck(ProfileContext::user()['full_name']==='Profile fixture','Profile identity');
echo "PASS: $checks profile bridge checks; expiry, environment, signature, replay, identity and normal-profile compatibility\n";
