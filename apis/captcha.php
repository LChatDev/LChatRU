<?php
declare(strict_types=1);
if (!defined('LCHAT_INTERNAL')) { http_response_code(404); exit; }

/** Image answers never leave the server and are consumed on every attempt. */
function captcha_issue(array $data): array {
    $purpose = $data['purpose'] ?? '';
    if (!is_string($purpose) || !in_array($purpose, ['login','register','email_resend','password_reset'], true)) throw new DomainException('Неизвестный тип проверки.');
    rate('captcha-ip:'.($_SERVER['REMOTE_ADDR'] ?? 'unknown'), 60, 300);
    if (!function_exists('imagettftext')) throw new RuntimeException('Captcha needs GD with FreeType');
    $fonts = glob(__DIR__.'/captcha-fonts/*.ttf') ?: [];
    if (!$fonts) throw new RuntimeException('Captcha fonts missing');
    $alphabet = 'ABCDEFGHJKMNPQRSTUVWXYZ'; $answer = '';
    for ($i=0; $i<6; $i++) $answer .= $alphabet[random_int(0,strlen($alphabet)-1)];
    // Render at 2x resolution for crisp text on high-density phones.
    $im=imagecreatetruecolor(640,192); $bg=imagecolorallocate($im,244,246,251); imagefill($im,0,0,$bg);
    for($i=0;$i<110;$i++) { $c=imagecolorallocate($im,random_int(165,215),random_int(170,215),random_int(180,225)); imagefilledellipse($im,random_int(0,639),random_int(0,191),random_int(2,5),random_int(2,5),$c); }
    $used=[];
    for($i=0;$i<6;$i++) {
        $pool=array_values(array_diff($fonts,$used)); if(!$pool)$pool=$fonts;
        $font=$pool[random_int(0,count($pool)-1)];$used[]=$font;
        $color=imagecolorallocate($im,random_int(25,65),random_int(35,75),random_int(65,110));
        $box=imagettfbbox(45,0,$font,$answer[$i]);
        if($box===false)throw new RuntimeException('Invalid captcha font');
        imagettftext($im,random_int(42,49),random_int(-13,13),30+$i*98,random_int(117,139),$color,$font,$answer[$i]);
    }
    for($i=0;$i<3;$i++) { $c=imagecolorallocatealpha($im,105,125,155,65); imageline($im,0,random_int(20,170),639,random_int(20,170),$c); }
    ob_start();imagepng($im);$png=ob_get_clean();imagedestroy($im);
    if(!is_string($png))throw new RuntimeException('Cannot render captcha');
    $id=bin2hex(random_bytes(16)); session_open();
    $_SESSION['captcha_secret'] ??= bin2hex(random_bytes(32));
    $items=$_SESSION['captchas'] ?? [];
    foreach($items as $key=>$item)if(($item['expires']??0)<time())unset($items[$key]);
    $previous=$data['previous']??''; if(is_string($previous))unset($items[$previous]);
    while(count($items)>=12)array_shift($items);
    $items[$id]=['hash'=>hash_hmac('sha256',$answer,$_SESSION['captcha_secret']),'purpose'=>$purpose,'expires'=>time()+180];
    $_SESSION['captchas']=$items;session_write_close();
    return ['id'=>$id,'image'=>'data:image/png;base64,'.base64_encode($png),'expires_in'=>180];
}

function captcha_check(array $data, string $purpose): void {
    $id=$data['captcha_id']??'';$answer=$data['captcha_answer']??'';
    if(!is_string($id)||!preg_match('/^[a-f0-9]{32}$/D',$id)||!is_string($answer)||strlen($answer)>64)throw new DomainException('Введите буквы с картинки.');
    session_open();$item=$_SESSION['captchas'][$id]??null;
    unset($_SESSION['captchas'][$id]);$secret=$_SESSION['captcha_secret']??'';session_write_close();
    $answer=strtoupper(trim($answer));
    if(!$item||$item['purpose']!==$purpose||$item['expires']<time()||!preg_match('/^[A-Z]{6}$/D',$answer)||!hash_equals($item['hash'],hash_hmac('sha256',$answer,$secret)))throw new DomainException('Неверная или устаревшая каптча. Обновите картинку.');
}

function registration_resend(array $data): void {
    $email=strtolower(field($data,'email',3,190));
    if(!filter_var($email,FILTER_VALIDATE_EMAIL))throw new DomainException('Укажите корректный email.');
    rate('resend-ip:'.($_SERVER['REMOTE_ADDR']??'unknown'),12,3600);
    rate('resend-email:'.hash('sha256',$email),3,3600);
    registration_table();
    // Replace the token without extending its lifetime. Roll back if SMTP fails.
    transaction(function()use($email){
        $row=one('SELECT * FROM pending_registrations WHERE email=? AND expires_at>? ORDER BY created_at DESC LIMIT 1',[$email,stamp()]);
        if(!$row||one('SELECT id FROM users WHERE email=?',[$email]))return;
        $token=bin2hex(random_bytes(32));
        if(query('UPDATE pending_registrations SET token_hash=? WHERE token_hash=?',[hash('sha256',$token),$row['token_hash']])->rowCount()!==1)return;
        registration_send($email,$token);
    });
}
