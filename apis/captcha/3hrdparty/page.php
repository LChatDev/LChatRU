<?php
declare(strict_types=1);
define('LCHAT_INTERNAL',true);require dirname(__DIR__,3).'/app.php';require __DIR__.'/lib.php';
header('Cache-Control: no-store');header('Referrer-Policy: no-referrer');header('X-Content-Type-Options: nosniff');header_remove('X-Frame-Options');
header("Content-Security-Policy: default-src 'self'; img-src 'self'; script-src 'self'; style-src 'self' 'unsafe-inline'; frame-ancestors https: http:");
try{
    captcha_api_schema();$id=captcha_page_id($_GET['id']??null);$page=captcha_page_read($id);
    if($_SERVER['REQUEST_METHOD']==='POST'){
        if(!str_contains(strtolower($_SERVER['CONTENT_TYPE']??''),'application/json'))fail(415,'Use JSON.');
        $raw=file_get_contents('php://input',false,null,0,4097);if($raw===false||strlen($raw)>4096)fail(413,'Request too large.');$data=json_decode($raw,true);if(!is_array($data))fail(400,'Expected JSON.');
        result(captcha_page_action($id,(string)($_GET['action']??$data['action']??''),$data));
    }
    if($_SERVER['REQUEST_METHOD']!=='GET')fail(405,'Use GET or POST.');
}catch(DomainException $e){fail(422,$e->getMessage());}catch(Throwable $e){error_log('CAPTCHA page: '.get_class($e));fail(500,'CAPTCHA unavailable.');}
header('Content-Type: text/html; charset=utf-8');
?><!doctype html><html lang="ru"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>LChat CAPTCHA</title><style>body{margin:0;padding:24px 12px;font:14px/1.5 system-ui;background:#f4f6fb;color:#19283b}main{max-width:360px;margin:auto}h1{font-size:20px;margin:0 0 16px}footer{margin-top:16px;color:#7a8aa0;font-size:12px}@media(prefers-color-scheme:dark){body{background:#10141e;color:#eef2fa}}</style><script defer src="widget.js?v=ghost2"></script><script defer src="page.js?v=ghost2"></script></head><body><main><h1>Проверка LChat</h1><?php if($page['verified_at']!==null):?><p role="status">✓ Проверка пройдена. Вернитесь на сайт.</p><?php else:?><div id="captcha" data-page-id="<?=htmlspecialchars($id,ENT_QUOTES)?>"></div><p id="status" role="status"></p><?php endif;?><footer>Действует 10 минут. Можно выбрать проверку без анимации.</footer></main></body></html>
