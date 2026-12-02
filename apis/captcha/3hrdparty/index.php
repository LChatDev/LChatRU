<?php
declare(strict_types=1);
define('LCHAT_INTERNAL',true);require dirname(__DIR__,3).'/app.php';require __DIR__.'/lib.php';
header('Cache-Control: no-store');header('X-Content-Type-Options: nosniff');
header('Access-Control-Allow-Origin: *');header('Access-Control-Allow-Methods: POST, OPTIONS');header('Access-Control-Allow-Headers: Content-Type, X-Captcha-Secret');
if($_SERVER['REQUEST_METHOD']==='OPTIONS'){http_response_code(204);exit;}
try{
 captcha_api_schema();
 if($_SERVER['REQUEST_METHOD']!=='POST')fail(405,'Use POST.');
 if((int)($_SERVER['CONTENT_LENGTH']??0)>4096)fail(413,'Request too large.');
 $raw=file_get_contents('php://input',false,null,0,4097);if($raw===false||strlen($raw)>4096)fail(413,'Request too large.');
 $data=str_contains(strtolower($_SERVER['CONTENT_TYPE']??''),'application/json')?json_decode($raw,true):$_POST;if(!is_array($data))fail(400,'Expected JSON or form fields.');
 $action=$_GET['action']??$data['action']??'create';
 $principal=captcha_site_auth($data);
 if($action==='page'||$action==='createPage'){
  $page=captcha_page_create($data,$principal);
  if(($data['format']??'')==='html'){
   header('Content-Type: text/html; charset=utf-8');header('X-Captcha-Verification-ID: '.$page['verification_id']);echo $page['html'];exit;
  }
  result($page);
 }
 if($action==='statusPage')result(captcha_page_status($data,$principal));
 if($action==='verifyPage')result(captcha_page_status($data,$principal,true));
 if($action==='create')result(captcha_public_create($data,$principal));
 if($action==='verify'||$action==='check')result(captcha_public_verify($data,$principal));
 if($action==='recreate')result(captcha_public_recreate($data,$principal));
 fail(404,'Unknown CAPTCHA API action.');
}catch(DomainException $e){fail(422,$e->getMessage());}catch(Throwable $e){error_log('CAPTCHA API: '.get_class($e));fail(500,'CAPTCHA service unavailable.');}
