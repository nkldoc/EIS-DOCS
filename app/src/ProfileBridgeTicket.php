<?php
// This protocol file is identical in EIS-DOCS and Supplies. No credentials here.
final class ProfileBridgeTicket
{
    public static function issue($key,$uid,$sourceSession,$environment,$now=null)
    {
        $now=$now===null?time():$now;
        if(strlen($key)<32 || (int)$uid<1 || !preg_match('/^[a-f0-9]{64}$/D',$sourceSession))throw new RuntimeException('Profile bridge is not configured');
        $claims=array('aud'=>'EIS-DOCS-PROFILE-v1','uid'=>(int)$uid,'source_session'=>$sourceSession,'env'=>$environment,'iat'=>$now,'exp'=>$now+60,'nonce'=>bin2hex(random_bytes(16)));
        $payload=rtrim(strtr(base64_encode(json_encode($claims,JSON_UNESCAPED_SLASHES)),'+/','-_'),'=');
        return $payload.'.'.hash_hmac('sha256',"profile-bridge-v1\n".$payload,$key);
    }
    public static function verify($ticket,$key,$environment,$now=null)
    {
        $now=$now===null?time():$now;
        if(strlen($key)<32 || strlen($ticket)>2048)throw new RuntimeException('Invalid profile ticket');
        $parts=explode('.',$ticket);
        if(count($parts)!==2 || !preg_match('/^[A-Za-z0-9_-]+$/D',$parts[0]) || !hash_equals(hash_hmac('sha256',"profile-bridge-v1\n".$parts[0],$key),$parts[1]))throw new RuntimeException('Invalid profile ticket');
        $claims=json_decode(base64_decode(strtr($parts[0],'-_','+/'),true),true);
        if(!is_array($claims) || ($claims['aud']??'')!=='EIS-DOCS-PROFILE-v1' || ($claims['env']??'')!==$environment || !is_int($claims['uid']??null) || $claims['uid']<1
            || !is_int($claims['exp']??null) || !is_int($claims['iat']??null) || $claims['exp']<=$now || $claims['iat']>$now+5 || $claims['exp']-$claims['iat']!==60
            || !preg_match('/^[a-f0-9]{32}$/D',$claims['nonce']??'') || !preg_match('/^[a-f0-9]{64}$/D',$claims['source_session']??''))throw new RuntimeException('Expired or invalid profile ticket');
        return $claims;
    }
    public static function consume($claims,callable $transaction,$now=null)
    {
        $now=$now===null?time():$now;
        $transaction(static function(array &$state)use($claims,$now){
            foreach($state['nonces']??array() as $nonce=>$expiry)if($expiry<=$now)unset($state['nonces'][$nonce]);
            if(isset($state['nonces'][$claims['nonce']]))throw new RuntimeException('Profile ticket already consumed');
            $state['nonces'][$claims['nonce']]=$claims['exp'];
        });
    }
}
