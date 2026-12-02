<?php
declare(strict_types=1);
define('LCHAT_INTERNAL',true);require dirname(__DIR__,3).'/app.php';require __DIR__.'/lib.php';
header('Cache-Control: no-store');header('X-Content-Type-Options: nosniff');
try{
 captcha_api_schema();$auth=captcha_api_auth();
 if($_SERVER['REQUEST_METHOD']!=='POST')fail(405,'Use POST.');
 if((int)($_SERVER['CONTENT_LENGTH']??0)>4096)fail(413,'Request too large.');
 $raw=file_get_contents('php://input',false,null,0,4097);if($raw===false||strlen($raw)>4096)fail(413,'Request too large.');
 $data=json_decode($raw,true);if(!is_array($data))fail(400,'Expected JSON.');
 $action=$_GET['action']??'create';
 if($action==='create')result(captcha_api_create($auth['owner'],$auth['secret'],$data));
 if($action==='verify')result(captcha_api_verify($auth['owner'],$auth['secret'],$data));
 fail(404,'Unknown CAPTCHA API action.');
}catch(DomainException $e){fail(422,$e->getMessage());}catch(Throwable $e){error_log('CAPTCHA API: '.get_class($e));fail(500,'CAPTCHA service unavailable.');}
