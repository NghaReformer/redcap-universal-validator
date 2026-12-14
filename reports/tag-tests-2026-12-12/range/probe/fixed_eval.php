<?php
foreach (['ExactDecimal', 'Logic'] as $f) require_once __DIR__ . '/../../../../php/' . $f . '.php';
use INSPIRE\UniversalValidator\Logic;
$o = []; foreach (json_decode(file_get_contents($argv[1]), true) as [$s, $v]) { $r = Logic::rangeVerdict($s, $v); $o[] = [$r['tier'], $r['reason']]; }
file_put_contents($argv[2], json_encode($o));
