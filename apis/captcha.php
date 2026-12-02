<?php
declare(strict_types=1);
if (!defined('LCHAT_INTERNAL')) { http_response_code(404); exit; }

/** Image answers never leave the server and are consumed on every attempt. */
function captcha_fonts(string $alphabet): array {
    $catalog=json_decode((string)file_get_contents(__DIR__.'/captcha-fonts/catalog.json'),true,32,JSON_THROW_ON_ERROR);
    $fonts=[];
    foreach($catalog as $font){
        $file=$font['file']??'';
        if(!is_string($file)||basename($file)!==$file||!preg_match('/\.(ttf|otf)$/iD',$file))continue;
        if(!in_array($alphabet,$font['alphabets']??[],true)||!is_file(__DIR__.'/captcha-fonts/'.$file))continue;
        $font['path']=__DIR__.'/captcha-fonts/'.$file;$fonts[]=$font;
    }
    return $fonts;
}

function captcha_answer_normalize(string $answer): string {
    $answer=mb_strtoupper($answer,'UTF-8');
    $answer=preg_replace('/[\s\x{200B}-\x{200D}\x{FEFF}]+/u','',$answer)??'';
    // Accept the same visible letters entered using the other keyboard layout.
    return strtr($answer,['А'=>'A','В'=>'B','С'=>'C','Е'=>'E','Н'=>'H','К'=>'K','М'=>'M','О'=>'O','Р'=>'P','Т'=>'T','Х'=>'X','У'=>'Y']);
}

function captcha_render(bool $supportsCyrillic = true): array {
    if (!function_exists('imagettftext')) throw new RuntimeException('Captcha needs GD with FreeType');
    $language=$supportsCyrillic&&random_int(0,1)===1?'cyrillic':'latin';
    $fonts=captcha_fonts($language);
    if (!$fonts) throw new RuntimeException('Captcha fonts missing');
    $alphabet = preg_split('//u',$language==='latin'?'ABCDEFGHJKMNPQRSTUVWXYZ':'БГДЖЗЛПФЦЧШЩЭЮЯ',-1,PREG_SPLIT_NO_EMPTY); $answer = '';$letters=[];
    for ($i=0; $i<6; $i++) {$letter=$alphabet[random_int(0,count($alphabet)-1)];$letters[]=$letter;$answer.=$letter;}
    // Render at 2x resolution for crisp text on high-density phones.
    $im=imagecreatetruecolor(640,192); $bg=imagecolorallocate($im,244,246,251); imagefill($im,0,0,$bg);
    for($i=0;$i<110;$i++) { $c=imagecolorallocate($im,random_int(165,215),random_int(170,215),random_int(180,225)); imagefilledellipse($im,random_int(0,639),random_int(0,191),random_int(2,5),random_int(2,5),$c); }
    $used=[];$credits=[];
    for($i=0;$i<6;$i++) {
        $pool=array_values(array_filter($fonts,static fn($f)=>!in_array($f['file'],$used,true))); if(!$pool){$used=[];$pool=$fonts;}
        $font=$pool[random_int(0,count($pool)-1)];$used[]=$font['file'];
        if(!empty($font['credit']))$credits[]=$font['credit'];
        $color=imagecolorallocate($im,random_int(25,65),random_int(35,75),random_int(65,110));
        $size=random_int(42,49);$angle=random_int(-10,10);
        do{
            $box=imagettfbbox($size,$angle,$font['path'],$letters[$i]);
            if($box===false)throw new RuntimeException('Invalid captcha font');
            $xs=[$box[0],$box[2],$box[4],$box[6]];$ys=[$box[1],$box[3],$box[5],$box[7]];
            $width=max($xs)-min($xs);$height=max($ys)-min($ys);$size--;
        }while(($width>86||$height>126)&&$size>16);
        $x=(int)round(26+$i*98+(98-$width)/2-min($xs));$y=(int)round((192-$height)/2-min($ys)+random_int(-8,8));
        imagettftext($im,$size+1,$angle,$x,$y,$color,$font['path'],$letters[$i]);
    }
    for($i=0;$i<3;$i++) { $c=imagecolorallocatealpha($im,105,125,155,65); imageline($im,0,random_int(20,170),639,random_int(20,170),$c); }
    ob_start();imagepng($im);$png=ob_get_clean();unset($im);
    if(!is_string($png))throw new RuntimeException('Cannot render captcha');
    return ['png'=>$png,'answer'=>$answer,'alphabet'=>$language,'credits'=>array_values(array_unique($credits))];
}

function captcha_issue(array $data): array {
    $purpose = $data['purpose'] ?? '';
    if (!is_string($purpose) || !in_array($purpose, ['login','register','email_resend','password_reset'], true)) throw new DomainException('Неизвестный тип проверки.');
    rate('captcha-ip:'.($_SERVER['REMOTE_ADDR'] ?? 'unknown'), 60, 300);
    if (!function_exists('imagettftext')) throw new RuntimeException('Captcha needs GD with FreeType');
    $render=captcha_render(($data['supports_cyrillic']??false)===true);
    $answer=$render['answer'];$png=$render['png'];$language=$render['alphabet'];$credits=$render['credits'];
    $id=bin2hex(random_bytes(16)); session_open();
    $_SESSION['captcha_secret'] ??= bin2hex(random_bytes(32));
    $items=$_SESSION['captchas'] ?? [];
    foreach($items as $key=>$item)if(($item['expires']??0)<time())unset($items[$key]);
    $previous=$data['previous']??''; if(is_string($previous))unset($items[$previous]);
    while(count($items)>=12)array_shift($items);
    $items[$id]=['hash'=>hash_hmac('sha256',captcha_answer_normalize($answer),$_SESSION['captcha_secret']),'format'=>2,'purpose'=>$purpose,'expires'=>time()+600];
    $_SESSION['captchas']=$items;session_write_close();
    return ['id'=>$id,'image'=>'data:image/png;base64,'.base64_encode($png),'expires_in'=>600,'alphabet'=>$language,'credits'=>array_values(array_unique($credits))];
}

function captcha_check(array $data, string $purpose): void {
    $id=$data['captcha_id']??'';$answer=$data['captcha_answer']??'';
    if(!is_string($id)||!preg_match('/^[a-f0-9]{32}$/D',$id)||!is_string($answer)||strlen($answer)>64)throw new DomainException('Введите буквы с картинки.');
    session_open();$item=$_SESSION['captchas'][$id]??null;
    unset($_SESSION['captchas'][$id]);$secret=$_SESSION['captcha_secret']??'';session_write_close();
    if(!$item||$item['purpose']!==$purpose)throw new DomainException('Картинка уже использована или обновлена. Введите буквы с новой картинки.');
    if($item['expires']<time())throw new DomainException('Срок каптчи истёк. Введите буквы с новой картинки.');
    $answer=($item['format']??1)===2?captcha_answer_normalize($answer):mb_strtoupper(trim($answer),'UTF-8');
    if(!preg_match('/^[A-ZА-ЯЁ]{6}$/uD',$answer)||!hash_equals($item['hash'],hash_hmac('sha256',$answer,$secret)))throw new DomainException('Буквы не совпали с картинкой. Введите буквы с новой картинки.');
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
