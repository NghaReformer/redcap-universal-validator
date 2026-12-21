<?php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require __DIR__.'/h.php';
$kinds=['plain'=>'@UVCOUNTER={"from":%d}','dag'=>'@UVCOUNTER={"from":%d,"scope":"dag","format":"{dag}-{seq:4}"}','key'=>'@UVCOUNTER={"from":%d,"key":["nid"]}'];
foreach ($kinds as $kind=>$ann) foreach ([1,5,25] as $k) {
 RC::reset(); RC::$groups=[7=>'north']; RC::$user='a'; RC::$people=['a'=>clerk()]; RC::$dict=['record_id'=>rcF('screen_form'),'nid'=>rcF('screen_form')];
 for($i=0;$i<$k;$i++) RC::$dict["c$i"]=rcF('screen_form',sprintf($ann,$i+1));
 $row=[];
 foreach (['first save of the counter'=>['1','A'],'a new record'=>['2','B'],'the same record again'=>['2','B'],'blank field written back'=>['2','B'],'a person counted before'=>['3','B']] as $what=>$x) {
  if ($what==='blank field written back') for($i=0;$i<$k;$i++) RC::put('2',351,"c$i",'');
  RC::$sql=[]; RC::$reads=0; $s0=count(RC::$saves); rcSave($x[0],'screen_form',['nid'=>$x[1]],['dag'=>7]);
  $w=count(array_filter(RC::$sql,function($q){return preg_match('/^(INSERT|UPDATE|DELETE)/i',$q);}));
  $row[]="$what: ".count(RC::$sql)." statements ($w writes), ".RC::$reads." getData, ".(count(RC::$saves)-$s0)." saveData";
 }
 echo "$kind x$k\n   ",implode("\n   ",$row),"\n";
}
