<?php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
/** rights_delta_tags.php <out.json>: one page per spelling of the tag, beside other tags and field types. */
require __DIR__ . '/rights_delta_base.php';
person('admin', true, true, null);
$out=[];
$mk=function($name,$tags,$types,$row,$ctx='form',$settings=[]) use(&$out){
  shape([1=>['v1_arm_1',1,['vf'],null],2=>['v2_arm_1',1,['vf'],null]]);
  $d=['record_id'=>fld('vf')]; foreach($types as $f=>$t)$d[$f]=fld('vf',$tags[$f]??'',$t[1]??'',$t[0],$t[2]??'');
  $m=module($d,['9'=>[1=>$row[0]??[],2=>$row[1]??[]]],$settings);
  $p=pageOf($m,$ctx,'9','vf',2); $out[$name]=['cfg'=>$p['cfg'],'row'=>$row[1]??[],'types'=>$types];
  $s=module($d,['9'=>[1=>$row[0]??[],2=>$row[1]??[]]],$settings); $s->redcap_save_record(PID,'9','vf',2,null,$ctx==='survey'?'h':null,null,1);
  $l=logged($s); $out[$name]['audit']=array_map(function($f){return array_column($f,'reason');},$l['found']); $out[$name]['problems']=array_column($l['problems'],'why');
};
$n=['text','number'];
$mk('upper case vs',['w'=>'@UVDELTA={"vs":"[W0]","max":5,"blockSave":"hard"}'],['w0'=>$n,'w'=>$n],[[],['w0'=>'50','w'=>'70']]);
$mk('message of spaces',['w'=>'@UVDELTA={"vs":"[w0]","max":5,"message":"   "}'],['w0'=>$n,'w'=>$n],[[],['w0'=>'50','w'=>'70']]);
$mk('two cases of one vs',['w'=>'@UVDELTA={"vs":"[W0]","max":5} @UVDELTA={"vs":"[w0]","max":3}'],['w0'=>$n,'w'=>$n],[[],['w0'=>'50','w'=>'70']]);
$mk('survey, vs hidden from respondents',['w0'=>'@HIDDEN-SURVEY','w'=>'@UVDELTA={"vs":"[w0]","max":5,"unit":"kg"}'],['w0'=>$n,'w'=>$n],[[],['w0'=>'61.237','w'=>'70']],'survey');
$mk('html everywhere',['w'=>'@UVDELTA={"vs":"[w0]","max":5,"unit":"<img src=x onerror=1>","message":{"en":"<script>alert(1)</script> rose"}}'],['w0'=>$n,'w'=>$n],[[],['w0'=>'50','w'=>'70']]);
$mk('html in the unit',['w'=>'@UVDELTA={"vs":"[w0]","max":5,"unit":"<b onx=1>kg"}'],['w0'=>$n,'w'=>$n],[[],['w0'=>'50','w'=>'70']]);
$mk('html as the earlier value, no validation',['w'=>'@UVDELTA={"vs":"previous-event","max":5}'],['w'=>['text','']],[['w'=>'<img src=x onerror=alert(1)>'],['w'=>'70']]);
$mk('earlier -99 a code',['w'=>'@UVDELTA={"vs":"previous-event","max":5}'],['w'=>$n],[['w'=>'-99'],['w'=>'70']]);
$mk('a negative earlier value',['w'=>'@UVDELTA={"vs":"previous-event","maxPct":10,"unit":"°C"}'],['w'=>$n],[['w'=>'-20'],['w'=>'-25']]);
$mk('earlier 0 and only maxPct',['w'=>'@UVDELTA={"vs":"previous-event","maxPct":10}'],['w'=>$n],[['w'=>'0'],['w'=>'500']]);
$mk('earlier 0.0001',['w'=>'@UVDELTA={"vs":"previous-event","maxPct":10}'],['w'=>$n],[['w'=>'0.0001'],['w'=>'500']]);
$mk('slider',['w'=>'@UVDELTA={"vs":"[w0]","max":3}'],['w0'=>['slider','number'],'w'=>['slider','number']],[[],['w0'=>'2','w'=>'7']]);
$mk('with @READONLY',['w'=>'@READONLY @UVDELTA={"vs":"[w0]","max":3,"blockSave":"hard"}'],['w0'=>$n,'w'=>$n],[[],['w0'=>'2','w'=>'7']]);
$mk('with @HIDDEN',['w'=>'@HIDDEN @UVDELTA={"vs":"[w0]","max":3,"blockSave":"hard"}'],['w0'=>$n,'w'=>$n],[[],['w0'=>'2','w'=>'7']]);
$mk('@CALCTEXT field',['w'=>'@CALCTEXT([w0]*2) @UVDELTA={"vs":"[w0]","max":3,"blockSave":"hard"}'],['w0'=>$n,'w'=>['text','']],[[],['w0'=>'20','w'=>'40']]);
foreach (['@UVRANGE={"hard":[40,200]}','@UVREQUIRED','@UVUNIQUE','@UVWRITEONCE','@UVASSERT={"assert":"[w]>0"}','@UVCONFIRM=[w0]','@UVJUSTIFY={"reason":"[why]"}','@UVEXISTS={"in":"[w0]"}','@UVCOUNTER','@UVALIDATE=luhn'] as $o)
  $mk('beside '.$o,['w'=>'@UVDELTA={"vs":"previous-event","max":5} '.$o],['w0'=>$n,'why'=>['text',''],'w'=>$n],[['w'=>'50','w0'=>'50'],['w0'=>'50','w'=>'70','why'=>'']]);
foreach(["@IF([w0]='2', @UVDELTA={\"vs\":\"[w0]\",\"max\":3}, '')"=>'@IF around the tag'] as $tag=>$nm) $mk($nm,['w'=>$tag],['w0'=>$n,'w'=>$n],[[],['w0'=>'2','w'=>'7']]);
file_put_contents($argv[1],json_encode($out,JSON_UNESCAPED_UNICODE));
