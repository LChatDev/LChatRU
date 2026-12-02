<?php
declare(strict_types=1);
define('LCHAT_INTERNAL',true);require dirname(__DIR__,3).'/app.php';require __DIR__.'/lib.php';
header('Cache-Control: no-store');header('X-Content-Type-Options: nosniff');header('Referrer-Policy: no-referrer');
try{captcha_api_schema();$id=captcha_api_id($_GET['id']??null);$row=captcha_api_public($id);$path=__DIR__.'/imgs/img'.$id;if(!is_file($path))fail(404,'CAPTCHA image not found.');header('Content-Type: '.(str_starts_with($row['alphabet'],'ghost-')?'image/gif':'image/png'));readfile($path);}
catch(DomainException $e){fail(404,'CAPTCHA image not found.');}catch(Throwable $e){error_log('CAPTCHA image: '.get_class($e));fail(500,'Image unavailable.');}
