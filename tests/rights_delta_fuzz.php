<?php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
/** rights_delta_fuzz.php: Logic::deltaVerdict against the cases of rights_delta_oracle.py. */
$root = getcwd();
foreach (['ReferenceBudget','ExactDecimal','Logic'] as $f) require_once "$root/php/$f.php";
use INSPIRE\UniversalValidator\Logic;
$cases = json_decode(file_get_contents($argv[1]), true); $bad = 0; $t = microtime(true); $lat=[];
foreach ($cases as $i => $c) {
  $r = Logic::deltaVerdict(['max'=>$c['max'],'maxPct'=>$c['maxPct'],'direction'=>$c['dir'],'decimalComma'=>$c['comma'],'earlierComma'=>$c['ecomma'],'strict'=>$c['strict']], $c['value'], $c['earlier']);
  if ($r['verdict'] !== $c['want']) { if ($bad++ < 12) echo json_encode([$i,$c,$r]), "\n"; }
}
printf("PHP: %d cases, %d differ, %.2f s\n", count($cases), $bad, microtime(true)-$t);
exit($bad ? 1 : 0);
