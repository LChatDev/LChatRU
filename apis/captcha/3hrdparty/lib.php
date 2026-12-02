<?php
declare(strict_types=1);
if(!defined('LCHAT_INTERNAL')){http_response_code(404);exit;}
require_once dirname(__DIR__,2).'/captcha.php';
function captcha_api_schema(): void {
    db()->exec('CREATE TABLE IF NOT EXISTS captcha_api_keys (id CHAR(32) PRIMARY KEY,user_id INTEGER NOT NULL,label VARCHAR(80) NOT NULL,token_hash CHAR(64) NOT NULL UNIQUE,created_at DATETIME NOT NULL,revoked_at DATETIME NULL)');
    db()->exec('CREATE TABLE IF NOT EXISTS captcha_api_challenges (id CHAR(30) PRIMARY KEY,owner VARCHAR(80) NOT NULL,answer_hash CHAR(64) NOT NULL,alphabet VARCHAR(16) NOT NULL,credits VARCHAR(255) NOT NULL,expires_at DATETIME NOT NULL,used_at DATETIME NULL)');
}
function captcha_api_id(mixed $id): string {
    if(!is_string($id)||!preg_match('/^[0-9]{30}$/D',$id))throw new DomainException('Invalid captcha_id; pass the number as a string.');return $id;
}
function captcha_api_cleanup(): int {
    $rows=query('SELECT id FROM captcha_api_challenges WHERE expires_at<? OR used_at IS NOT NULL LIMIT 200',[stamp()])->fetchAll();
    foreach($rows as $row){$id=captcha_api_id($row['id']);$path=__DIR__.'/imgs/img'.$id;if(is_file($path))unlink($path);query('DELETE FROM captcha_api_challenges WHERE id=? AND (expires_at<? OR used_at IS NOT NULL)',[$id,stamp()]);}
    return count($rows);
}
function captcha_api_auth(): array {
    $header=$_SERVER['HTTP_AUTHORIZATION']??$_SERVER['REDIRECT_HTTP_AUTHORIZATION']??'';
    if(!is_string($header)||!preg_match('/^Bearer (lcc_[a-f0-9]{64})$/D',$header,$m))fail(401,'Use a server-side CAPTCHA API key: Authorization: Bearer lcc_...');
    $row=one('SELECT id,user_id FROM captcha_api_keys WHERE token_hash=? AND revoked_at IS NULL',[hash('sha256',$m[1])]);
    if(!$row||service_ban((int)$row['user_id']))fail(401,'Invalid CAPTCHA API key.');
    return ['owner'=>'key:'.$row['id'],'secret'=>$m[1]];
}
function captcha_api_create(string $owner,string $secret,array $data=[]): array {
    rate('captcha-api-owner:'.$owner,60,300);rate('captcha-api-ip:'.($_SERVER['REMOTE_ADDR']??'unknown'),120,300);
    captcha_api_cleanup();
    $render=captcha_render(($data['supports_cyrillic']??true)===true);
    $id=(string)random_int(1,9);for($i=1;$i<30;$i++)$id.=(string)random_int(0,9);
    $dir=__DIR__.'/imgs';if(!is_dir($dir)&&!mkdir($dir,0750,true)&&!is_dir($dir))throw new RuntimeException('CAPTCHA image directory unavailable');
    $path=$dir.'/img'.$id;$tmp=$dir.'/.'.bin2hex(random_bytes(16)).'.tmp';
    if(file_put_contents($tmp,$render['png'],LOCK_EX)===false)throw new RuntimeException('Cannot write CAPTCHA image');
    try{
        transaction(function()use($id,$owner,$secret,$data,$render,$tmp,$path){
            // Serialize admission per key/bot to enforce active-image limits.
            rate('captcha-api-global-lock',1000000,600);
            $bucket='captcha-api-lock:'.$owner;rate($bucket,1000000,600);
            $total=one('SELECT COUNT(*) AS n FROM captcha_api_challenges WHERE used_at IS NULL AND expires_at>?',[stamp()]);
            if((int)$total['n']>=5000)throw new DomainException('CAPTCHA capacity reached. Try again later.');
            $n=one('SELECT COUNT(*) AS n FROM captcha_api_challenges WHERE owner=? AND used_at IS NULL AND expires_at>?',[$owner,stamp()]);
            if((int)$n['n']>=60)throw new DomainException('Too many active CAPTCHAs; reuse or verify an existing ID.');
            query('INSERT INTO captcha_api_challenges(id,owner,answer_hash,alphabet,credits,expires_at,used_at) VALUES(?,?,?,?,?,?,NULL)',[$id,$owner,hash_hmac('sha256',captcha_answer_normalize($render['answer']),$secret),$render['alphabet'],json_encode($render['credits'],JSON_THROW_ON_ERROR),stamp(600)]);
            if(!rename($tmp,$path))throw new RuntimeException('Cannot store CAPTCHA image');
            $previous=$data['previous_id']??null;
            if(is_string($previous)&&preg_match('/^[0-9]{30}$/D',$previous))query('UPDATE captcha_api_challenges SET used_at=? WHERE id=? AND owner=?',[stamp(),$previous,$owner]);
        });
    }catch(Throwable $e){if(is_file($tmp))unlink($tmp);if(is_file($path))unlink($path);throw $e;}
    return ['captcha_id'=>$id];
}
function captcha_api_verify(string $owner,string $secret,array $data): array {
    rate('captcha-api-verify:'.$owner,180,60);$id=captcha_api_id($data['captcha_id']??null);$answer=$data['answer']??null;
    if(!is_string($answer)||strlen($answer)>64)throw new DomainException('Pass answer as a string of six letters.');
    $ok=transaction(function()use($id,$owner,$secret,$answer){
        $changed=query('UPDATE captcha_api_challenges SET used_at=? WHERE id=? AND owner=? AND used_at IS NULL AND expires_at>?',[stamp(),$id,$owner,stamp()])->rowCount();
        if($changed!==1)return false;
        $row=one('SELECT answer_hash FROM captcha_api_challenges WHERE id=? AND owner=?',[$id,$owner]);
        return $row&&hash_equals($row['answer_hash'],hash_hmac('sha256',captcha_answer_normalize($answer),$secret));
    });
    // Never delete another principal's image on a failed ownership check.
    if(one('SELECT id FROM captcha_api_challenges WHERE id=? AND owner=? AND used_at IS NOT NULL',[$id,$owner])){ $path=__DIR__.'/imgs/img'.$id;if(is_file($path))unlink($path); }
    return ['verified'=>(bool)$ok];
}
function captcha_api_public(string $id): array {
    $row=one('SELECT id,alphabet,credits FROM captcha_api_challenges WHERE id=? AND used_at IS NULL AND expires_at>?',[$id,stamp()]);
    if(!$row)fail(404,'CAPTCHA expired, refreshed or already used.');return $row;
}
