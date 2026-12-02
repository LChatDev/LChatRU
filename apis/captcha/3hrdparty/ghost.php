<?php
declare(strict_types=1);
if(!defined('LCHAT_INTERNAL')){http_response_code(404);exit;}

/** Original server-rendered kinetic-dot illusion; no letter mask is sent to JavaScript. */
function captcha_ghost_render(bool $cyrillic=true): array {
    $language=$cyrillic&&random_int(0,1)?'cyrillic':'latin';$fonts=captcha_fonts($language);
    if(!$fonts)throw new RuntimeException('CAPTCHA fonts missing');
    $solid=array_values(array_filter($fonts,static fn($f)=>preg_match('/Cakra|ZHIROK|Null/i',$f['family'])));if($solid)$fonts=$solid;
    $font=$fonts[random_int(0,count($fonts)-1)];
    $letters=preg_split('//u',$language==='latin'?'ABCDEFGHJKMNPQRSTUVWXYZ':'БГДЖЗЛПФЦЧШЩЭЮЯ',-1,PREG_SPLIT_NO_EMPTY);
    $mask=imagecreatetruecolor(320,112);imagefill($mask,0,0,imagecolorallocate($mask,255,255,255));$ink=imagecolorallocate($mask,0,0,0);$answer='';$credits=[];
    for($i=0;$i<6;$i++){
        $letter=$letters[random_int(0,count($letters)-1)];$answer.=$letter;if(!empty($font['credit']))$credits[]=$font['credit'];$size=36;
        do{$box=imagettfbbox($size,0,$font['path'],$letter);$xs=[$box[0],$box[2],$box[4],$box[6]];$ys=[$box[1],$box[3],$box[5],$box[7]];$w=max($xs)-min($xs);$h=max($ys)-min($ys);$size--;}while(($w>43||$h>72)&&$size>12);
        imagettftext($mask,$size+1,0,(int)(10+$i*50+(50-$w)/2-min($xs)),(int)((112-$h)/2-min($ys)),$ink,$font['path'],$letter);
    }
    $width=160;$height=56;$field=[];$inside=[];
    for($y=0;$y<$height;$y++)for($x=0;$x<$width;$x++){$field[$y*$width+$x]=random_int(0,1);$inside[$y*$width+$x]=(imagecolorat($mask,$x*2,$y*2)&255)<128;}
    unset($mask);$gif='';
    for($frame=0;$frame<32;$frame++){
        $im=imagecreate(320,112);$white=imagecolorallocate($im,255,255,255);$black=imagecolorallocate($im,0,0,0);imagefill($im,0,0,$white);
        for($y=0;$y<$height;$y++)for($x=0;$x<$width;$x++){
            $shift=$inside[$y*$width+$x]?$frame:-$frame;$sample=($x+$shift+$width)%$width;
            if($field[$y*$width+$sample])imagefilledrectangle($im,$x*2,$y*2,$x*2+1,$y*2+1,$black);
        }
        ob_start();imagegif($im);$bytes=ob_get_clean();unset($im);
        $packed=ord($bytes[10]);$offset=13+(($packed&128)?3*(1<<(($packed&7)+1)):0);
        if($frame===0)$gif='GIF89a'.substr($bytes,6,$offset-6)."\x21\xFF\x0BNETSCAPE2.0\x03\x01\x00\x00\x00";
        // GD emits one image using the same two-colour global palette on every frame.
        if($bytes[$offset]!==',')throw new RuntimeException('Unexpected GIF frame');
        $gif.="\x21\xF9\x04\x04".pack('v',7)."\x00\x00".substr($bytes,$offset,-1);
    }
    return ['png'=>$gif."\x3B",'answer'=>$answer,'alphabet'=>'ghost-'.$language,'credits'=>array_values(array_unique($credits)),'type'=>'ghost','prompt'=>'Введите 6 '.($language==='cyrillic'?'русских':'латинских').' букв в движущихся точках'];
}
