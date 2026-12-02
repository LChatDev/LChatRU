<?php
declare(strict_types=1);
if(!defined('LCHAT_INTERNAL')){http_response_code(404);exit;}
function captcha_pages_schema(): void {
    db()->exec('CREATE TABLE IF NOT EXISTS captcha_api_pages (id CHAR(64) PRIMARY KEY,principal VARCHAR(80) NOT NULL,challenge TEXT NOT NULL,expires_at DATETIME NOT NULL,verified_at DATETIME NULL,consumed_at DATETIME NULL,busy INTEGER NOT NULL DEFAULT 0)');
}
function captcha_page_id(mixed $id): string {
    if(!is_string($id)||!preg_match('/^[a-f0-9]{64}$/D',$id))throw new DomainException('Invalid verification_id.');return $id;
}
function captcha_page_create(array $data,string $principal): array {
    rate('captcha-page:'.$principal,30,300);query('DELETE FROM captcha_api_pages WHERE expires_at<?',[stamp()]);
    $data['type']??='sequence';$challenge=captcha_public_create($data,$principal);$challenge['motion']=($data['motion']??true)===true;$id=bin2hex(random_bytes(32));
    query('INSERT INTO captcha_api_pages(id,principal,challenge,expires_at,verified_at,consumed_at,busy) VALUES(?,?,?,?,NULL,NULL,0)',[$id,$principal,json_encode($challenge,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE),stamp(600)]);
    $url=rtrim((string)config()['public_url'],'/').'/apis/captcha/3hrdparty/page.php?id='.$id;
    $safe=htmlspecialchars($url,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
    $html='<!doctype html><html lang="ru"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="referrer" content="no-referrer"><title>LChat CAPTCHA</title><body style="margin:0"><iframe title="Проверка LChat CAPTCHA" src="'.$safe.'" style="border:0;width:100%;height:740px" referrerpolicy="no-referrer"></iframe></body></html>';
    return ['verification_id'=>$id,'page_url'=>$url,'html'=>$html,'expires_in'=>600];
}
function captcha_page_status(array $data,string $principal,bool $consume=false): array {
    $id=captcha_page_id($data['verification_id']??null);
    $row=one('SELECT verified_at,consumed_at,expires_at FROM captcha_api_pages WHERE id=? AND principal=?',[$id,$principal]);
    if(!$row||$row['expires_at']<=stamp())return ['verified'=>false,'state'=>'expired'];
    if($row['consumed_at']!==null)return ['verified'=>false,'state'=>'consumed'];
    if($row['verified_at']===null)return ['verified'=>false,'state'=>'pending'];
    if($consume){$changed=query('UPDATE captcha_api_pages SET consumed_at=? WHERE id=? AND principal=? AND verified_at IS NOT NULL AND consumed_at IS NULL AND expires_at>?',[stamp(),$id,$principal,stamp()])->rowCount();return ['verified'=>$changed===1,'state'=>$changed===1?'consumed':'unavailable'];}
    return ['verified'=>true,'state'=>'verified'];
}
function captcha_page_read(string $id): array {
    $row=one('SELECT * FROM captcha_api_pages WHERE id=? AND consumed_at IS NULL AND expires_at>?',[$id,stamp()]);
    if(!$row)throw new DomainException('Страница истекла или уже использована. Запросите новую проверку.');return $row;
}
function captcha_page_action(string $id,string $action,array $data): array {
    rate('captcha-page-ip:'.($_SERVER['REMOTE_ADDR']??'unknown'),120,60);
    $row=captcha_page_read($id);if($row['verified_at']!==null)throw new DomainException('Проверка уже пройдена.');
    $current=json_decode($row['challenge'],true,16,JSON_THROW_ON_ERROR);
    if($action==='create'){
        $key=captcha_public_key($current['CaptchaKey'],$row['principal']);
        $table=($current['series']??false)?'captcha_api_series':'captcha_api_challenges';
        $motionFallback=($data['motion']??true)===false&&($current['motion']??true)===true;
        if(!$motionFallback&&one('SELECT id FROM '.$table.' WHERE id=? AND used_at IS NULL AND expires_at>?',[$key['id'],stamp()]))return $current;
        $action='recreate';$data['CaptchaKey']=$current['CaptchaKey'];
    }
    if(!in_array($action,['verify','recreate'],true))throw new DomainException('Unknown page action.');
    if(!is_string($data['CaptchaKey']??null)||!hash_equals($current['CaptchaKey'],$data['CaptchaKey']))throw new DomainException('Каптча уже обновлена. Перезагрузите страницу.');
    if(query('UPDATE captcha_api_pages SET busy=1 WHERE id=? AND busy=0 AND verified_at IS NULL AND consumed_at IS NULL AND expires_at>?',[$id,stamp()])->rowCount()!==1)throw new DomainException('Запрос уже выполняется.');
    try{
        // Check the current key again after taking the page lock.
        $row=captcha_page_read($id);$current=json_decode($row['challenge'],true,16,JSON_THROW_ON_ERROR);
        if(!hash_equals($current['CaptchaKey'],$data['CaptchaKey']))throw new DomainException('Каптча уже обновлена.');
        if($action==='recreate'){
            $payload=['CaptchaKey'=>$current['CaptchaKey'],'motion'=>($data['motion']??true)===true];
            try{$result=captcha_public_recreate($payload,$row['principal']);}
            catch(DomainException $e){$result=captcha_public_create(['type'=>($current['series']??false)?'sequence':$current['type'],'motion'=>$payload['motion']],$row['principal']);}
            $result['motion']=$payload['motion'];query('UPDATE captcha_api_pages SET challenge=? WHERE id=?',[json_encode($result,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE),$id]);return $result;
        }
        $result=captcha_public_verify(['CaptchaKey'=>$current['CaptchaKey'],'answer'=>$data['answer']??null],$row['principal']);
        if(($result['stage_passed']??false)===true){$result['next']['motion']=$current['motion']??true;query('UPDATE captcha_api_pages SET challenge=? WHERE id=?',[json_encode($result['next'],JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE),$id]);}
        if(($result['verified']??false)===true)query('UPDATE captcha_api_pages SET verified_at=? WHERE id=?',[stamp(),$id]);
        return $result;
    }finally{query('UPDATE captcha_api_pages SET busy=0 WHERE id=?',[$id]);}
}
