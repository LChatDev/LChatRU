<?php
declare(strict_types=1);
if(!defined('LCHAT_INTERNAL')){http_response_code(404);exit;}

/** Original pixel drawings are rasterized together; category/solution data stays server-side. */
function captcha_grid_render(?string $category=null): array {
    if(!function_exists('imagecreatetruecolor'))throw new RuntimeException('GD is required');
    $icons=[
      'чашки'=>['00000000','02002000','00200200','01111110','01000011','01000011','00111100','11111111'],
      'звёзды'=>['00011000','00011000','11111111','01111110','00111100','01111110','01100110','11000011'],
      'сердца'=>['01100110','11111111','11111111','11111111','01111110','00111100','00011000','00000000'],
      'ёлки'=>['00011000','00111100','00011000','01111110','00111100','11111111','00022000','00222200'],
      'котиков'=>['11000011','11100111','11111111','12011021','11111111','01122110','00111100','00000000'],
      'рыбок'=>['00011100','00111110','10111211','11111111','11111111','10111111','00111110','00011100'],
      'цветы'=>['00022000','00222200','02211220','02211220','00222200','01011010','00111100','00011000'],
      'домики'=>['00011000','00111100','01122110','11222211','02222220','02122120','02211220','02211220'],
      'зонтики'=>['00111100','01122110','11222211','11111111','00011000','00011000','01011000','00110000'],
    ];
    $names=array_keys($icons);$target=in_array($category,$names,true)?$category:$names[random_int(0,count($names)-1)];$count=random_int(2,4);$cells=array_fill(0,$count,$target);$others=array_values(array_diff($names,[$target]));
    while(count($cells)<9)$cells[]=$others[random_int(0,count($others)-1)];
    for($i=8;$i>0;$i--){$j=random_int(0,$i);[$cells[$i],$cells[$j]]=[$cells[$j],$cells[$i]];}
    $image=imagecreatetruecolor(600,600);$white=imagecolorallocate($image,255,255,255);imagefill($image,0,0,$white);$answers=[];
    $palettes=[[61,105,192],[42,138,118],[181,93,135],[180,116,48],[99,92,181],[51,125,155]];
    foreach($cells as $i=>$name){
      $left=($i%3)*200;$top=intdiv($i,3)*200;$bg=imagecolorallocate($image,random_int(239,245),random_int(242,247),random_int(246,251));imagefilledrectangle($image,$left+3,$top+3,$left+196,$top+196,$bg);
      $rgb=$palettes[random_int(0,count($palettes)-1)];$color=imagecolorallocate($image,...$rgb);$accent=imagecolorallocate($image,min(235,$rgb[0]+45),min(235,$rgb[1]+40),min(245,$rgb[2]+30));
      $size=random_int(14,17);$x=$left+(200-8*$size)/2+random_int(-7,7);$y=$top+(190-8*$size)/2+random_int(-6,6);$flip=random_int(0,1)===1;
      foreach($icons[$name]as $row=>$line)for($col=0;$col<8;$col++){if($line[$col]==='0')continue;$cx=$flip?7-$col:$col;imagefilledrectangle($image,(int)($x+$cx*$size),(int)($y+$row*$size),(int)($x+($cx+1)*$size-1),(int)($y+($row+1)*$size-1),$line[$col]==='2'?$accent:$color);}
      $label=imagecolorallocate($image,110,124,145);imagestring($image,4,$left+12,$top+174,(string)($i+1),$label);if($name===$target)$answers[]=$i+1;
    }
    sort($answers,SORT_NUMERIC);ob_start();imagepng($image);$png=ob_get_clean();unset($image);
    $verbs=['Выберите все ','Найдите все ','Отметьте все '];
    return ['png'=>$png,'answer'=>'GRID:'.implode(',',$answers),'alphabet'=>'grid','credits'=>[],'prompt'=>$verbs[random_int(0,2)].$target,'type'=>'grid'];
}
function captcha_grid_answer(mixed $answer): string {
    if(is_string($answer)){$answer=trim($answer);$answer=$answer===''?[]:preg_split('/[\s,;]+/',$answer);}
    if(!is_array($answer)||count($answer)>9)throw new DomainException('Select cells 1 through 9.');$numbers=[];
    foreach($answer as $value){if((!is_string($value)&&!is_int($value))||!preg_match('/^[1-9]$/D',(string)$value))throw new DomainException('Select cells 1 through 9.');$numbers[]=(int)$value;}
    $numbers=array_values(array_unique($numbers));sort($numbers,SORT_NUMERIC);return 'GRID:'.implode(',',$numbers);
}
