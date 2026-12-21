<?php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
/** rights_delta_pages.php <out.json>: page configurations for tests/rights_delta_js.cjs, one per kind of person. */
require __DIR__ . '/rights_delta_base.php';
shape([11 => ['enrol_arm_1', 1, ['en', 'sec'], null], 5 => ['visit1_arm_1', 1, ['vf'], null], 7 => ['visit2_arm_1', 1, ['vf'], null], 6 => ['visit3_arm_1', 1, ['vf'], null]]);
$D = ['record_id' => fld('en'), 'w_sec' => fld('sec', '', 'number'), 'bad_sec' => fld('sec', '@UVDELTA={"vs":"[nope_secret]","max":1}', 'number'),
    'w0' => fld('vf', '', 'number'),
    'same' => fld('vf', '@UVDELTA={"vs":"[w0]","max":5,"unit":"kg","blockSave":"hard"}', 'number'),
    'ask' => fld('vf', '@UVDELTA={"vs":"[w0]","max":5,"unit":"kg","blockSave":"confirm"}', 'number'),
    'prev' => fld('vf', '@UVDELTA={"vs":"previous-event","maxPct":10,"unit":"kg","blockSave":"hard"}', 'number'),
    'sec' => fld('vf', '@UVDELTA={"vs":"[enrol_arm_1][w_sec]","max":5,"unit":"kg","blockSave":"hard"}', 'number'),
    'free' => fld('vf', '@UVDELTA={"vs":"[enrol_arm_1][w_sec]","max":5,"blockSave":"hard"}', ''),
    'lang' => fld('vf', '@UVDELTA={"vs":"[w0]","max":5,"message":{"default":"Weigh again.","fr":"Pesez encore."}}', 'number'),
    'bad' => fld('vf', '@UVDELTA={"vs":"[nope]","max":1}', 'number')];
$DATA = ['9' => [11 => ['record_id' => '9', 'w_sec' => '61.237'], 5 => ['prev' => '70.4'], 7 => ['w0' => '70']]];
$r = function ($sec, $vf = '130') { return ['forms' => ['en' => '130', 'sec' => $sec, 'vf' => $vf], 'group_id' => null]; };
$who = ['P1 administrator' => ['admin', true, true, null], 'P3 designer' => ['dora', false, true, $r('130')], 'P3 designer barred' => ['dora', false, true, $r('128')],
    'P5 clerk' => ['clerk', false, false, $r('130')], 'P5 clerk barred' => ['clerk', false, false, $r('128')], 'P11a read only' => ['clerk', false, false, $r('130', '129')],
    'P15 rights unreadable' => ['clerk', false, false, null, true], 'P16 respondent' => [null, false, false, null]];
$out = [];
foreach ($who as $k => $p) {
    person(...$p);
    $out[$k] = ['cfg' => pageOf(module($D, $DATA), $k === 'P16 respondent' ? 'survey' : 'form', '9', 'vf', 7)['cfg']];
    $visit3 = $DATA; $out[$k]['gap'] = pageOf(module($D, $visit3), $k === 'P16 respondent' ? 'survey' : 'form', '9', 'vf', 6)['cfg'];
}
file_put_contents($argv[1], json_encode($out, JSON_UNESCAPED_UNICODE));
