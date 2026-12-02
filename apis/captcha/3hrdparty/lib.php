<?php
declare(strict_types=1);
if(!defined('LCHAT_INTERNAL')){http_response_code(404);exit;}
require_once dirname(__DIR__,2).'/captcha.php';
require_once __DIR__.'/sites.php';
require_once __DIR__.'/grid.php';
require_once __DIR__.'/ghost.php';
require_once __DIR__.'/pages.php';
function captcha_api_schema(): void {
    captcha_sites_schema();
    captcha_pages_schema();
    db()->exec('CREATE TABLE IF NOT EXISTS captcha_api_series (id CHAR(30) PRIMARY KEY,owner CHAR(64) NOT NULL,steps TEXT NOT NULL,stage INTEGER NOT NULL,expires_at DATETIME NOT NULL,used_at DATETIME NULL)');
    db()->exec('CREATE TABLE IF NOT EXISTS captcha_api_keys (id CHAR(32) PRIMARY KEY,user_id INTEGER NOT NULL,label VARCHAR(80) NOT NULL,token_hash CHAR(64) NOT NULL UNIQUE,created_at DATETIME NOT NULL,revoked_at DATETIME NULL)');
    db()->exec('CREATE TABLE IF NOT EXISTS captcha_api_challenges (id CHAR(30) PRIMARY KEY,owner VARCHAR(80) NOT NULL,answer_hash CHAR(64) NOT NULL,alphabet VARCHAR(16) NOT NULL,credits VARCHAR(255) NOT NULL,expires_at DATETIME NOT NULL,used_at DATETIME NULL)');
    db()->exec('CREATE TABLE IF NOT EXISTS captcha_api_details (id CHAR(30) PRIMARY KEY,kind VARCHAR(16) NOT NULL,prompt VARCHAR(160) NOT NULL)');
}
function captcha_api_id(mixed $id): string {
    if(!is_string($id)||!preg_match('/^[0-9]{30}$/D',$id))throw new DomainException('Invalid captcha_id; pass the number as a string.');return $id;
}
function captcha_api_cleanup(): int {
    $rows=query('SELECT id FROM captcha_api_challenges WHERE expires_at<? OR used_at IS NOT NULL LIMIT 200',[stamp()])->fetchAll();
    foreach($rows as $row){$id=captcha_api_id($row['id']);$path=__DIR__.'/imgs/img'.$id;if(is_file($path))unlink($path);query('DELETE FROM captcha_api_details WHERE id=?',[$id]);query('DELETE FROM captcha_api_challenges WHERE id=? AND (expires_at<? OR used_at IS NOT NULL)',[$id,stamp()]);}
    query('DELETE FROM captcha_api_series WHERE expires_at<?',[stamp()]);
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
    $kind=$data['type']??'text';if(!is_string($kind)||!in_array($kind,['text','grid','ghost','random'],true))throw new DomainException('type must be text, grid, ghost, sequence or random.');
    if($kind==='random')$kind=['text','grid','ghost'][random_int(0,2)];
    if($kind==='ghost'&&($data['motion']??true)===false)$kind='text';
    $render=$kind==='grid'?captcha_grid_render($data['_grid_category']??null):($kind==='ghost'?captcha_ghost_render(($data['supports_cyrillic']??true)===true):captcha_render(($data['supports_cyrillic']??true)===true));
    $render['type']=$kind;$render['prompt']??=($render['alphabet']==='cyrillic'?'Введите 6 русских букв':'Введите 6 латинских букв');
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
            query('INSERT INTO captcha_api_details(id,kind,prompt) VALUES(?,?,?)',[$id,$render['type'],$render['prompt']]);
            if(!rename($tmp,$path))throw new RuntimeException('Cannot store CAPTCHA image');
            $previous=$data['previous_id']??null;
            if(is_string($previous)&&preg_match('/^[0-9]{30}$/D',$previous))query('UPDATE captcha_api_challenges SET used_at=? WHERE id=? AND owner=?',[stamp(),$previous,$owner]);
        });
    }catch(Throwable $e){if(is_file($tmp))unlink($tmp);if(is_file($path))unlink($path);throw $e;}
    return ['captcha_id'=>$id,'type'=>$render['type'],'prompt'=>$render['prompt'],'credits'=>$render['credits']];
}
function captcha_api_verify(string $owner,string $secret,array $data): array {
    rate('captcha-api-verify:'.$owner,180,60);$id=captcha_api_id($data['captcha_id']??null);$answer=$data['answer']??null;
    if((!is_string($answer)&&!is_array($answer))||(is_string($answer)&&strlen($answer)>64)||(is_array($answer)&&count($answer)>9))throw new DomainException('Pass letters or selected cell numbers as answer.');
    $ok=transaction(function()use($id,$owner,$secret,$answer){
        $changed=query('UPDATE captcha_api_challenges SET used_at=? WHERE id=? AND owner=? AND used_at IS NULL AND expires_at>?',[stamp(),$id,$owner,stamp()])->rowCount();
        if($changed!==1)return false;
        $row=one('SELECT answer_hash,alphabet FROM captcha_api_challenges WHERE id=? AND owner=?',[$id,$owner]);
        if(!$row)return false;
        try{$normalized=$row['alphabet']==='grid'?captcha_grid_answer($answer):(is_string($answer)?$answer:'');}catch(DomainException $e){return false;}
        return hash_equals($row['answer_hash'],hash_hmac('sha256',captcha_answer_normalize($normalized),$secret));
    });
    // Never delete another principal's image on a failed ownership check.
    if(one('SELECT id FROM captcha_api_challenges WHERE id=? AND owner=? AND used_at IS NOT NULL',[$id,$owner])){ $path=__DIR__.'/imgs/img'.$id;if(is_file($path))unlink($path); }
    return ['verified'=>(bool)$ok];
}
function captcha_api_public(string $id): array {
    $row=one('SELECT c.id,c.alphabet,c.credits,d.kind,d.prompt FROM captcha_api_challenges c LEFT JOIN captcha_api_details d ON d.id=c.id WHERE c.id=? AND c.used_at IS NULL AND c.expires_at>?',[$id,stamp()]);
    if(!$row)fail(404,'CAPTCHA expired, refreshed or already used.');return $row;
}

/** A per-challenge bearer key. It contains no answer or answer hash. */
function captcha_public_key(mixed $value,string $principal='public'): array {
    if(!is_string($value)||!preg_match('/^([0-9]{30})\.([a-f0-9]{64})$/D',$value,$m))throw new DomainException('Invalid CaptchaKey.');
    return ['id'=>$m[1],'secret'=>$m[2],'owner'=>hash('sha256',$principal.':'.$m[2])];
}
function captcha_public_create(array $data=[],string $principal='public'): array {
    if(($data['type']??'')==='sequence')return captcha_series_create($data,$principal);
    $base=rtrim((string)(config()['public_url']??''),'/');
    if(!preg_match('~^https?://[A-Za-z0-9.\[\]:_-]+(?:/[^\s]*)?$~D',$base))throw new RuntimeException('Set public_url in config.php');
    $secret=bin2hex(random_bytes(32));
    $created=captcha_api_create(hash('sha256',$principal.':'.$secret),$secret,$data);
    return ['image_url'=>$base.'/apis/captcha/3hrdparty/imgs/img'.$created['captcha_id'],'CaptchaKey'=>$created['captcha_id'].'.'.$secret,'type'=>$created['type'],'prompt'=>$created['prompt'],'credits'=>$created['credits']??[]];
}
function captcha_public_verify(array $data,string $principal='public'): array {
    rate('captcha-public-verify-ip:'.($_SERVER['REMOTE_ADDR']??'unknown'),180,60);
    $key=captcha_public_key($data['CaptchaKey']??null,$principal);
    $series=one('SELECT * FROM captcha_api_series WHERE id=? AND owner=?',[$key['id'],$key['owner']]);
    if($series)return captcha_series_verify($key,$series,$data);
    return captcha_api_verify($key['owner'],$key['secret'],['captcha_id'=>$key['id'],'answer'=>$data['answer']??null]);
}
function captcha_public_recreate(array $data,string $principal='public'): array {
    $key=captcha_public_key($data['CaptchaKey']??null,$principal);
    $series=one('SELECT * FROM captcha_api_series WHERE id=? AND owner=?',[$key['id'],$key['owner']]);
    if($series){
        if(!captcha_series_claim($key))throw new DomainException('CaptchaKey expired or already used.');
        captcha_series_invalidate($key,$series);
        $data['type']??='sequence';return captcha_public_create($data,$principal);
    }
    $old=one('SELECT d.kind FROM captcha_api_challenges c LEFT JOIN captcha_api_details d ON d.id=c.id WHERE c.id=? AND c.owner=?',[$key['id'],$key['owner']]);
    $data['type']??=$old['kind']??'text';
    $n=query('UPDATE captcha_api_challenges SET used_at=? WHERE id=? AND owner=? AND used_at IS NULL AND expires_at>?',[stamp(),$key['id'],$key['owner'],stamp()])->rowCount();
    if($n!==1)throw new DomainException('CaptchaKey expired, already used or invalid. Create a new CAPTCHA.');
    $path=__DIR__.'/imgs/img'.$key['id'];if(is_file($path))unlink($path);
    unset($data['previous_id']);return captcha_public_create($data,$principal);
}

/** Three tasks are linked on the server. Individual child keys cannot verify a series. */
function captcha_series_create(array $data,string $principal): array {
    $secret=bin2hex(random_bytes(32));$owner=hash('sha256',$principal.':'.$secret);
    $childOwner=hash('sha256','series-child:'.$owner);$categories=['чашки','звёзды','сердца','ёлки','котиков','рыбок','цветы','домики','зонтики'];
    for($i=count($categories)-1;$i>0;$i--){$j=random_int(0,$i);[$categories[$i],$categories[$j]]=[$categories[$j],$categories[$i]];}
    $tasks=[['type'=>'text'],['type'=>'grid','_grid_category'=>$categories[0]],(($data['motion']??true)===false?['type'=>'grid','_grid_category'=>$categories[1]]:['type'=>'ghost'])];
    for($i=2;$i>0;$i--){$j=random_int(0,$i);[$tasks[$i],$tasks[$j]]=[$tasks[$j],$tasks[$i]];}
    $steps=[];
    try{
        foreach($tasks as $task)$steps[]=captcha_api_create($childOwner,$secret,$task+['supports_cyrillic'=>($data['supports_cyrillic']??true)===true]);
        $id=$steps[0]['captcha_id'];
        query('INSERT INTO captcha_api_series(id,owner,steps,stage,expires_at,used_at) VALUES(?,?,?,?,?,NULL)',[$id,$owner,json_encode($steps,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE),0,stamp(600)]);
    }catch(Throwable $e){foreach($steps as $step)query('UPDATE captcha_api_challenges SET used_at=? WHERE id=? AND owner=?',[stamp(),$step['captcha_id'],$childOwner]);throw $e;}
    return captcha_series_response($id.'.'.$secret,$steps,0);
}
function captcha_series_response(string $key,array $steps,int $stage): array {
    $task=$steps[$stage];$base=rtrim((string)(config()['public_url']??''),'/');
    return ['CaptchaKey'=>$key,'image_url'=>$base.'/apis/captcha/3hrdparty/imgs/img'.$task['captcha_id'],'type'=>$task['type'],'prompt'=>$task['prompt'],'series'=>true,'step'=>$stage+1,'total'=>3,'credits'=>$task['credits']??[]];
}
function captcha_series_claim(array $key): bool {
    return query('UPDATE captcha_api_series SET used_at=? WHERE id=? AND owner=? AND used_at IS NULL AND expires_at>?',[stamp(),$key['id'],$key['owner'],stamp()])->rowCount()===1;
}
function captcha_series_invalidate(array $key,array $series): void {
    $childOwner=hash('sha256','series-child:'.$key['owner']);
    foreach(json_decode($series['steps'],true,16,JSON_THROW_ON_ERROR)as $step){
        query('UPDATE captcha_api_challenges SET used_at=? WHERE id=? AND owner=? AND used_at IS NULL',[stamp(),$step['captcha_id'],$childOwner]);
        $path=__DIR__.'/imgs/img'.$step['captcha_id'];if(is_file($path))unlink($path);
    }
}
function captcha_series_verify(array $key,array $series,array $data): array {
    if(!captcha_series_claim($key))return ['verified'=>false];
    // Read the stage only after claiming to prevent concurrent requests using a stale stage.
    $series=one('SELECT * FROM captcha_api_series WHERE id=? AND owner=?',[$key['id'],$key['owner']]);
    $steps=json_decode($series['steps'],true,16,JSON_THROW_ON_ERROR);$stage=(int)$series['stage'];
    try{$result=captcha_api_verify(hash('sha256','series-child:'.$key['owner']),$key['secret'],['captcha_id'=>$steps[$stage]['captcha_id'],'answer'=>$data['answer']??null]);}
    catch(DomainException $e){$result=['verified'=>false];}
    if(!$result['verified']){captcha_series_invalidate($key,$series);return ['verified'=>false];}
    if($stage===2){captcha_series_invalidate($key,$series);return ['verified'=>true,'step'=>3,'total'=>3];}
    query('UPDATE captcha_api_series SET stage=?,used_at=NULL WHERE id=? AND owner=?',[$stage+1,$key['id'],$key['owner']]);
    return ['verified'=>false,'stage_passed'=>true,'next'=>captcha_series_response($key['id'].'.'.$key['secret'],$steps,$stage+1)];
}
