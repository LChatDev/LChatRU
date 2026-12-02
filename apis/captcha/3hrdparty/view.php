<?php
declare(strict_types=1);
define('LCHAT_INTERNAL',true);require dirname(__DIR__,3).'/app.php';require __DIR__.'/lib.php';
header('Cache-Control: no-store');header('Referrer-Policy: no-referrer');header_remove('X-Frame-Options');
try{captcha_api_schema();$id=captcha_api_id($_GET['id']??null);$captcha=captcha_api_public($id);}catch(Throwable $e){http_response_code(404);exit('CAPTCHA expired. Refresh the image.');}
$hint=$captcha['alphabet']==='cyrillic'?'6 русских букв / Cyrillic letters':'6 латинских букв / Latin letters';$hint=$captcha['prompt']?:$hint;$size=$captcha['alphabet']==='grid'?600:320;$height=$captcha['alphabet']==='grid'?600:96;
$credits=implode(' · ',json_decode($captcha['credits'],true));
?><!doctype html><html lang="ru"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>LChat CAPTCHA</title><style>body{margin:0;padding:8px;font:13px/1.5 system-ui;color:#273149;background:#f4f6fb}img{display:block;width:100%;max-width:600px;height:auto}p{margin:4px 0;overflow-wrap:anywhere}small{font-size:11px}</style><img src="image.php?id=<?=htmlspecialchars($id,ENT_QUOTES)?>" width="<?=$size?>" height="<?=$height?>" alt="CAPTCHA"><p><?=htmlspecialchars($hint,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8')?></p><small><?=htmlspecialchars($credits,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8')?></small></html>
