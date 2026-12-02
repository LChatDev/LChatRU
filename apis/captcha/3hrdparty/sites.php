<?php
declare(strict_types=1);
if(!defined('LCHAT_INTERNAL')){http_response_code(404);exit;}

function captcha_sites_schema(): void {
    db()->exec('CREATE TABLE IF NOT EXISTS captcha_sites (id CHAR(32) PRIMARY KEY,user_id INTEGER NOT NULL,domain VARCHAR(253) NOT NULL,proof CHAR(64) NOT NULL,created_at DATETIME NOT NULL,verified_at DATETIME NULL,secret_hash CHAR(64) NULL,revoked_at DATETIME NULL)');
}
function captcha_site_domain(mixed $value): string {
    if(!is_string($value)||strlen($value)>1024)throw new DomainException('Укажите домен сайта.');
    $value=strtolower(trim($value));
    if(str_contains($value,'://')){
        $url=parse_url($value);
        if(!$url||!in_array($url['scheme']??'',['http','https'],true)||isset($url['user'])||isset($url['pass'])||isset($url['port'])||isset($url['query'])||isset($url['fragment'])||!in_array($url['path']??'',['','/'],true))throw new DomainException('Введите только домен без пути, порта и параметров.');
        $value=$url['host']??'';
    }
    $value=rtrim($value,'.');
    if(preg_match('/[^\x00-\x7f]/',$value)){
        if(!function_exists('idn_to_ascii'))throw new DomainException('Для международного домена укажите его Punycode-имя (xn--...).');
        $value=idn_to_ascii($value,IDNA_DEFAULT,INTL_IDNA_VARIANT_UTS46)?:'';
    }
    if(strlen($value)>253||filter_var($value,FILTER_VALIDATE_IP)||!preg_match('/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z](?:[a-z0-9-]{0,61}[a-z0-9])?$/D',$value))throw new DomainException('Нужен публичный домен, например example.com.');
    foreach(['localhost','local','internal','lan','test','invalid','example','onion']as $suffix)if($value===$suffix||str_ends_with($value,'.'.$suffix))throw new DomainException('Нужен публичный домен.');
    return $value;
}
function captcha_site_add(int $uid,mixed $domain): string {
    $domain=captcha_site_domain($domain);rate('captcha-site-add:'.$uid,10,3600);
    $old=one('SELECT id FROM captcha_sites WHERE user_id=? AND domain=? AND revoked_at IS NULL',[$uid,$domain]);if($old)return $old['id'];
    $n=one('SELECT COUNT(*) AS n FROM captcha_sites WHERE user_id=? AND revoked_at IS NULL',[$uid]);if((int)$n['n']>=10)throw new DomainException('Можно добавить до 10 сайтов.');
    $id=bin2hex(random_bytes(16));query('INSERT INTO captcha_sites(id,user_id,domain,proof,created_at,verified_at,secret_hash,revoked_at) VALUES(?,?,?,?,?,NULL,NULL,NULL)',[$id,$uid,$domain,bin2hex(random_bytes(32)),stamp()]);return $id;
}
function captcha_site_owned(string $id,int $uid): array {
    if(!preg_match('/^[a-f0-9]{32}$/D',$id))throw new DomainException('Сайт не найден.');
    $site=one('SELECT * FROM captcha_sites WHERE id=? AND user_id=? AND revoked_at IS NULL',[$id,$uid]);if(!$site)throw new DomainException('Сайт не найден.');return $site;
}
function captcha_site_proof(array $site): string {return 'lchat-captcha-verification='.$site['proof'];}
function captcha_site_public_ip(string $ip): bool {
    if(!filter_var($ip,FILTER_VALIDATE_IP,FILTER_FLAG_NO_PRIV_RANGE|FILTER_FLAG_NO_RES_RANGE))return false;
    if(str_contains($ip,':')){
        // Restrict verification to ordinary global IPv6 unicast, excluding tunnels.
        $bytes=inet_pton($ip);if($bytes===false||(ord($bytes[0])&0xe0)!==0x20)return false;
        $hex=bin2hex($bytes);foreach(['20010db8','20010000','20010002','20010010','20010020','2002','3ffe']as $prefix)if(str_starts_with($hex,$prefix))return false;return true;
    }
    $number=ip2long($ip);if($number===false)return false;
    foreach([['0.0.0.0',8],['100.64.0.0',10],['192.0.0.0',24],['192.0.2.0',24],['192.88.99.0',24],['198.18.0.0',15],['198.51.100.0',24],['203.0.113.0',24],['224.0.0.0',4],['240.0.0.0',4]]as [$net,$bits]){$mask=-1<<(32-$bits);if(($number&$mask)===(ip2long($net)&$mask))return false;}return true;
}
function captcha_site_file_body(array $site): string {
    if(!extension_loaded('curl'))throw new DomainException('Проверка файлом недоступна на сервере. Используйте DNS TXT.');
    $records=dns_get_record($site['domain'],DNS_A|DNS_AAAA);
    if(!is_array($records))throw new DomainException('Не удалось получить IP-адрес сайта.');
    $ips=[];foreach($records as $record){$ip=$record['ip']??$record['ipv6']??null;if(!$ip)continue;if(!captcha_site_public_ip($ip))throw new DomainException('Проверка разрешена только для публичных IP-адресов.');$ips[]=$ip;}
    if(!$ips)throw new DomainException('Не найден публичный IP-адрес сайта.');
    $ip=$ips[0];$address=str_contains($ip,':')?'['.$ip.']':$ip;$body='';$overflow=false;
    $curl=curl_init('https://'.$site['domain'].'/.well-known/lchat-captcha-verification.txt');
    curl_setopt_array($curl,[CURLOPT_PROXY=>'',CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS,CURLOPT_FOLLOWLOCATION=>false,CURLOPT_MAXREDIRS=>0,CURLOPT_CONNECTTIMEOUT=>4,CURLOPT_TIMEOUT=>8,CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2,CURLOPT_RESOLVE=>[$site['domain'].':443:'.$address],CURLOPT_USERAGENT=>'LChat-Captcha-Domain-Verification/1.0',CURLOPT_WRITEFUNCTION=>static function($h,$chunk)use(&$body,&$overflow){if(strlen($body)+strlen($chunk)>1024){$overflow=true;return 0;}$body.=$chunk;return strlen($chunk);}]);
    $ok=curl_exec($curl);$status=(int)curl_getinfo($curl,CURLINFO_RESPONSE_CODE);unset($curl);
    if($overflow||$ok===false||$status!==200)throw new DomainException('Файл недоступен по HTTPS (нужен статус 200, без перенаправления). Проверьте путь и сертификат.');
    return $body;
}
function captcha_site_txt_matches(array $records,string $expected): bool {
    foreach($records as $record){$value=isset($record['entries'])&&is_array($record['entries'])?implode('',$record['entries']):($record['txt']??'');if(is_string($value)&&hash_equals($expected,trim($value)))return true;}return false;
}
function captcha_site_verify(int $uid,string $id,string $method): string {
    $site=captcha_site_owned($id,$uid);rate('captcha-site-check-user:'.$uid,20,3600);rate('captcha-site-check:'.$id,10,3600);
    $proof=captcha_site_proof($site);
    if($method==='dns'){
        $records=dns_get_record('_lchat-captcha.'.$site['domain'],DNS_TXT);
        if(!is_array($records)||!captcha_site_txt_matches($records,$proof))throw new DomainException('TXT-запись ещё не найдена или значение не совпало. После изменения DNS может потребоваться время.');
    }elseif($method==='file'){
        $body=trim(preg_replace('/^\xEF\xBB\xBF/','',captcha_site_file_body($site))??'');
        if(!hash_equals($proof,$body))throw new DomainException('Содержимое файла не совпало с кодом подтверждения.');
    }else throw new DomainException('Выберите DNS или файл.');
    $secret='lcs_'.bin2hex(random_bytes(32));
    transaction(function()use($id,$uid,$site,$secret){
        rate('captcha-domain-lock:'.$site['domain'],1000000,600);
        // A newly proven owner replaces previous credentials for this exact host.
        query('UPDATE captcha_sites SET revoked_at=?,secret_hash=NULL WHERE domain=? AND id<>? AND revoked_at IS NULL',[stamp(),$site['domain'],$id]);
        $n=query('UPDATE captcha_sites SET verified_at=?,secret_hash=? WHERE id=? AND user_id=? AND revoked_at IS NULL',[stamp(),hash('sha256',$secret),$id,$uid])->rowCount();if($n!==1)throw new DomainException('Сайт был удалён во время проверки.');
    });return $secret;
}
function captcha_site_auth(array $data): string {
    $secret=$_SERVER['HTTP_X_CAPTCHA_SECRET']??$data['CaptchaSecret']??null;
    if(!is_string($secret)||!preg_match('/^lcs_[a-f0-9]{64}$/D',$secret))fail(401,'Pass CaptchaSecret for a verified site (body or X-Captcha-Secret header).');
    $site=one('SELECT id,user_id FROM captcha_sites WHERE secret_hash=? AND verified_at IS NOT NULL AND revoked_at IS NULL',[hash('sha256',$secret)]);
    if(!$site||service_ban((int)$site['user_id']))fail(401,'CaptchaSecret is invalid, revoked or the domain is not verified.');
    return 's'.$site['id'];
}
