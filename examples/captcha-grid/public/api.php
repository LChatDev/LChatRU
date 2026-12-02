<?php
declare(strict_types=1);
header('Content-Type: application/json; charset=utf-8');header('Cache-Control: no-store');header('X-Content-Type-Options: nosniff');header('Referrer-Policy: no-referrer');
ini_set('display_errors','0');ini_set('session.use_strict_mode','1');session_name('lchat_captcha_demo');session_set_cookie_params(['path'=>'/','httponly'=>true,'secure'=>!empty($_SERVER['HTTPS'])&&$_SERVER['HTTPS']!=='off','samesite'=>'Lax']);session_start();
function output(int $code,array $data): never{http_response_code($code);echo json_encode($data,JSON_UNESCAPED_UNICODE);exit;}
$_SESSION['csrf']??=bin2hex(random_bytes(32));$action=$_GET['action']??'';
if($action==='version'&&$_SERVER['REQUEST_METHOD']==='GET'){
 $hash=hash_init('sha256');foreach(['index.html','app.js','style.css','api.php']as $f)hash_update_file($hash,__DIR__.'/'.$f);output(200,['version'=>hash_final($hash)]);
}
if($action==='session'&&$_SERVER['REQUEST_METHOD']==='GET')output(200,['csrf'=>$_SESSION['csrf']]);
if($_SERVER['REQUEST_METHOD']!=='POST')output(405,['error'=>'Используйте POST.']);
if(!hash_equals($_SESSION['csrf'],$_SERVER['HTTP_X_CSRF_TOKEN']??''))output(403,['error'=>'Обновите страницу и повторите попытку.']);
if(!in_array($action,['create','recreate','verify'],true))output(404,['error'=>'Неизвестное действие.']);
if((int)($_SERVER['CONTENT_LENGTH']??0)>4096)output(413,['error'=>'Слишком большой запрос.']);$raw=file_get_contents('php://input',false,null,0,4097);if($raw===false||strlen($raw)>4096)output(413,['error'=>'Слишком большой запрос.']);$input=json_decode($raw,true);if(!is_array($input))output(400,['error'=>'Ожидается JSON.']);
$now=time();if(($_SESSION['rate_start']??0)<$now-60){$_SESSION['rate_start']=$now;$_SESSION['rate_hits']=0;}$_SESSION['rate_hits']=($_SESSION['rate_hits']??0)+1;if($_SESSION['rate_hits']>20)output(429,['error'=>'Слишком много попыток. Подождите минуту.']);
define('CAPTCHA_DEMO_INTERNAL',true);$config=require dirname(__DIR__).'/private/config.php';$secret=getenv('LCHAT_CAPTCHA_SECRET')?:($config['secret']??'');if(!preg_match('/^lcs_[a-f0-9]{64}$/D',$secret))output(503,['error'=>'Настройте CaptchaSecret в приватном PHP-конфиге.']);if(!extension_loaded('curl'))output(503,['error'=>'На сервере требуется PHP cURL.']);
$kind=$input['type']??'grid';if(!is_string($kind)||!in_array($kind,['grid','text','ghost','random','sequence'],true))output(422,['error'=>'Invalid CAPTCHA type.']);$data=['supports_cyrillic'=>true,'type'=>$kind,'motion'=>($input['motion']??true)===true];
if($action!=='create'){
 $key=$input['CaptchaKey']??'';if(!is_string($key)||!hash_equals((string)($_SESSION['CaptchaKey']??''),$key)||$key==='')output(409,['error'=>'Каптча обновлена или относится к другой сессии. Нажмите «Другая картинка».']);$data['CaptchaKey']=$key;
 if($action==='verify'){$answer=$input['answer']??'';if((!is_string($answer)&&!is_array($answer))||(is_string($answer)&&strlen($answer)>64)||(is_array($answer)&&count($answer)>9))output(422,['error'=>'Введите шесть букв.']);$data['answer']=$answer;}
}
$body='';$overflow=false;$curl=curl_init('https://chat.lbs.su/apis/captcha/3hrdparty/index.php?action='.$action);
curl_setopt_array($curl,[CURLOPT_POST=>true,CURLOPT_POSTFIELDS=>json_encode($data),CURLOPT_HTTPHEADER=>['Content-Type: application/json','X-Captcha-Secret: '.$secret],CURLOPT_PROXY=>'',CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS,CURLOPT_FOLLOWLOCATION=>false,CURLOPT_CONNECTTIMEOUT=>8,CURLOPT_TIMEOUT=>20,CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2,CURLOPT_WRITEFUNCTION=>static function($h,$chunk)use(&$body,&$overflow){if(strlen($body)+strlen($chunk)>16384){$overflow=true;return 0;}$body.=$chunk;return strlen($chunk);}]);
$ok=curl_exec($curl);$code=(int)curl_getinfo($curl,CURLINFO_RESPONSE_CODE);unset($curl);if(!$ok||$overflow)output(502,['error'=>'Нет соединения с CAPTCHA API. Попробуйте позже.']);$result=json_decode($body,true);if(!is_array($result))output(502,['error'=>'CAPTCHA API вернул неожиданный ответ.']);
if($code!==200){$message=match($code){401=>'CaptchaSecret не принят. Проверьте подтверждение домена и действующий секрет.',429=>'Достигнут лимит каптч. Попробуйте позже.',422=>'Срок каптчи истёк или она уже использована. Нажмите «Другая картинка».',default=>'CAPTCHA API временно недоступен.'};if($action==='recreate')unset($_SESSION['CaptchaKey']);output($code>=400&&$code<500?$code:502,['error'=>$message]);}
if($action==='verify'&&($result['stage_passed']??false)===true){output(200,['verified'=>false,'stage_passed'=>true,'next'=>$result['next']]);}
if($action==='verify'){unset($_SESSION['CaptchaKey']);$_SESSION['captcha_verified_at']=($result['verified']??false)===true?time():null;output(200,['verified'=>($result['verified']??false)===true]);}
if(!is_string($result['CaptchaKey']??null)||!preg_match('/^\d{30}\.[a-f0-9]{64}$/D',$result['CaptchaKey'])||!is_string($result['image_url']??null))output(502,['error'=>'CAPTCHA API не вернул картинку и временный ключ.']);$_SESSION['CaptchaKey']=$result['CaptchaKey'];output(200,['image_url'=>$result['image_url'],'CaptchaKey'=>$result['CaptchaKey'],'type'=>$result['type']??'text','prompt'=>$result['prompt']??'CAPTCHA','series'=>$result['series']??false,'step'=>$result['step']??1,'total'=>$result['total']??1,'credits'=>$result['credits']??[]]);
