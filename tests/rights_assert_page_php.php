<?php
/**
 * rights_assert_page_php.php - the page's verdict against the audit's, for the
 * same rule and the same answers, on every REDCap field type and date format.
 *
 * Random @UVASSERT rules over typed fields. Each rule is checked three ways:
 *   A  its fields are on the form with the tag (live on the page);
 *   B  the fields are on another form, the person may open it (baked values);
 *   C  the fields are in another event (event references switched on).
 * The page shows each value as REDCap draws it (05-01-2026 on a D-M-Y field);
 * the audit reads it as REDCap saves it (2026-01-05). The two must agree on
 * every field, and the scan with the audit.
 *
 *   php tests/rights_assert_page_php.php [rounds] [seed] [arith 0|1]
 */
if (PHP_SAPI !== 'cli') {
    // A test or a tool, never a page: answer a web request with 404 and stop.
    http_response_code(404);
    exit;
}
require __DIR__ . '/rights_assert_support.php';
$rounds = (int) ($argv[1] ?? 12); mt_srand((int) ($argv[2] ?? 1)); $arith = ($argv[3] ?? '1') !== '0';
ini_set('memory_limit', '2G');
$pick = function (array $a) { return $a[mt_rand(0, count($a) - 1)]; };

/** name => [type, validation, choices, values as saved] */
$dates = ['', '2024-01-31', '2024-02-01', '2024-02-29', '1999-12-31', '2026-12-12', 'UNK'];
$dts = ['', '2024-01-31 00:00', '2024-01-31 23:59', '2024-02-29 09:30', 'UNK'];
$dtss = ['', '2024-01-31 00:00:00', '2024-01-31 23:59:59', '2024-02-29 09:30:05'];
$nums = ['', '0', '1', '2', '10', '-3', '2.5', '100', '007', '1e2', '-99', 'abc'];
$TYPES = [
    'd_ymd' => ['text', 'date_ymd', '', $dates], 'd_mdy' => ['text', 'date_mdy', '', $dates], 'd_dmy' => ['text', 'date_dmy', '', $dates],
    't_ymd' => ['text', 'datetime_ymd', '', $dts], 't_mdy' => ['text', 'datetime_mdy', '', $dts], 't_dmy' => ['text', 'datetime_dmy', '', $dts],
    's_ymd' => ['text', 'datetime_seconds_ymd', '', $dtss], 's_mdy' => ['text', 'datetime_seconds_mdy', '', $dtss], 's_dmy' => ['text', 'datetime_seconds_dmy', '', $dtss],
    'clock' => ['text', 'time', '', ['', '00:00', '09:30', '23:59']], 'clock_s' => ['text', 'time_hh_mm_ss', '', ['', '00:00:00', '09:30:00']],
    'n_int' => ['text', 'integer', '', $nums], 'n_num' => ['text', 'number', '', $nums], 'n_1dp' => ['text', 'number_1dp', '', ['', '1.0', '2.5', '10.0']],
    'n_com' => ['text', 'number_1dp_comma_decimal', '', ['', '1,0', '2,5', '10,0', '-99']], 'n_coms' => ['text', 'number_comma_decimal', '', ['', '1', '2,5', '10,25']],
    'plain' => ['text', '', '', ['', 'abc', 'ABC', '10', '2', '02', 'UNK', ' x ', "O'Brien", 'é', '1,5']], 'note' => ['notes', '', '', ['', "a\r\nb", 'a b', '5']],
    'rad' => ['radio', '', '1, One | 2, Two | 10, Ten | -99, Gone', ['', '1', '2', '10', '-99']], 'drop' => ['dropdown', '', 'a, A | B, B | 3, C', ['', 'a', 'B', '3']],
    'yn' => ['yesno', '', '', ['', '0', '1']], 'tf' => ['truefalse', '', '', ['', '0', '1']], 'calc_f' => ['calc', '', '1+1', ['', '2', '2.5', '0.30000000000000004']],
    'slide' => ['slider', 'number', '', ['', '0', '50', '100']], 'sqlf' => ['sql', '', 'select 1', ['', '1', 'x']], 'cb' => ['checkbox', '', '1, One | 2, Two | x, X', null],
];
$shown = function ($v, $val) {   // as REDCap draws a saved value
    if (!preg_match('/_(mdy|dmy)$/', $val, $m) || !preg_match('/^(\d{4})-(\d\d)-(\d\d)(.*)$/', $v, $d)) return $v;
    return $m[1] === 'mdy' ? "$d[2]-$d[3]-$d[1]$d[4]" : "$d[3]-$d[2]-$d[1]$d[4]";
};
$groups = ['date' => ['d_ymd', 'd_mdy', 'd_dmy'], 'dt' => ['t_ymd', 't_mdy', 't_dmy'], 'dts' => ['s_ymd', 's_mdy', 's_dmy'],
    'num' => ['n_int', 'n_num', 'n_1dp', 'n_com', 'n_coms', 'calc_f', 'slide', 'yn', 'tf', 'rad'], 'txt' => ['plain', 'note', 'drop', 'sqlf', 'plain'], 'clk' => ['clock', 'clock']];
$lits = ['date' => ["'2024-02-01'", "'2024-02-29'"], 'dt' => ["'2024-01-31 23:59'"], 'dts' => ["'2024-01-31 23:59:59'"], 'num' => ['0', '2', "'10'", '2.5', '-99', "'007'"],
    'txt' => ["'abc'", "'5'", "'B'", "'10'", '"O\'Brien"'], 'clk' => ["'09:30'"]];
$cmp = function ($ev) use (&$cmp, $pick, $groups, $lits, $arith) {
    $g = $pick(array_keys($groups)); $o = ['=', '<>', '<', '>', '<=', '>='];
    $r = function ($f) use ($ev) { return ($ev && mt_rand(0, 2) ? '[enrol_arm_1]' : '') . "[$f]"; };
    $op = $pick($o);
    if (mt_rand(0, 9) === 0) return $r('cb(' . $pick(['1', '2', 'x']) . ')') . "='" . mt_rand(0, 1) . "'";
    if ($arith && $g === 'num' && mt_rand(0, 2) === 0) {
        $a = $r($pick($groups['num'])) . ' ' . $pick(['+', '-', '*', '/']) . ' ' . (mt_rand(0, 1) ? $r($pick($groups['num'])) : $pick(['2', '0.5', '3']));
        return (mt_rand(0, 3) ? $a : "abs($a)") . " $op " . (mt_rand(0, 1) ? $r($pick($groups['num'])) : $pick(['0', '5', '2.5']));
    }
    if ($g === 'txt') { $op = $pick(['=', '<>']); }
    $f = $pick($groups[$g]);
    if (mt_rand(0, 2) === 0) return $r($f) . " $op " . $pick($lits[$g]);
    do { $h = $pick($groups[$g]); } while ($h === $f && count(array_unique($groups[$g])) > 1);
    return $h === $f ? $r($f) . " $op " . $pick($lits[$g]) : $r($f) . " $op " . $r($h);
};
$expr = function ($ev, $d = 0) use (&$expr, $cmp, $pick) {
    $x = mt_rand(0, 9);
    if ($d > 1 || $x < 5) return $cmp($ev);
    if ($x < 7) return 'not (' . $expr($ev, $d + 1) . ')';
    return '(' . $expr($ev, $d + 1) . $pick([' and ', ' or ']) . $expr($ev, $d + 1) . ')';
};
REDCap::$admins = ['admin'];
Project::$codes = "UNK, Unknown\n-99, Missing";
$HOSTS = 60; $stat = []; $refused = []; $bad = 0; $totals = 0;
foreach (['A same form', 'B other form', 'C other event'] as $way) {
    $letter = $way[0];
    $jobs = []; $audits = []; $scans = [];
    for ($r = 0; $r < $rounds; $r++) {
        $spec = [];
        foreach ($TYPES as $f => $t) $spec[$f] = [$letter === 'A' ? 'visit' : 'enrol', '', $t[1], $t[0], $t[2]];
        $rules = [];
        for ($h = 0; $h < $HOSTS; $h++) {
            $rule = ['assert' => $expr($letter === 'C')];
            if (mt_rand(0, 3) === 0) $rule['when'] = $expr($letter === 'C', 1);
            if (mt_rand(0, 4) === 0) $rule['caseSensitive'] = true;
            if (mt_rand(0, 4) === 0 && preg_match('/[^<>]=|<>/', $rule['assert'])) $rule['exact'] = true;
            $spec["h$h"] = ['visit', '@UVASSERT=' . json_encode($rule)];
            $rules["h$h"] = $rule;
        }
        $dict = ra_dict($spec);
        $longi = $letter === 'C';
        REDCap::$events = $longi ? [351 => 'enrol_arm_1', 352 => 'follow_arm_1'] : [351 => 'enrol_arm_1'];
        REDCap::$eventMappings = null; unset($GLOBALS['Proj']);
        if ($longi) {
            REDCap::$eventMappings = []; foreach ([351, 352] as $e) foreach (['enrol', 'visit'] as $f) REDCap::$eventMappings[] = ['event_id' => $e, 'form' => $f];
            $GLOBALS['Proj'] = (object) ['project_id' => RA_PID, 'longitudinal' => true, 'project' => ['missing_data_codes' => Project::$codes], 'eventInfo' => [351 => ['unique_event_name' => 'enrol_arm_1', 'arm_num' => 1], 352 => ['unique_event_name' => 'follow_arm_1', 'arm_num' => 1]], 'eventsForms' => [351 => ['enrol', 'visit'], 352 => ['enrol', 'visit']]];
        }
        $evt = $longi ? 352 : 351;
        for ($k = 0; $k < 4; $k++) {
            $val = function () use ($TYPES, $pick) {
                $o = [];
                foreach ($TYPES as $f => $t) $o[$f] = $t[3] === null ? ['1' => (string) mt_rand(0, 1), '2' => (string) mt_rand(0, 1), 'x' => (string) mt_rand(0, 1)] : $pick($t[3]);
                return $o;
            };
            $here = $val(); $there = $val();
            $hosts = array_fill_keys(array_keys($rules), 'v');
            $data = ['1' => []];
            if ($longi) $data['1'][351] = ['record_id' => '1', 'enrol_complete' => '2', 'visit_complete' => '2'] + $there;
            $data['1'][$evt] = ['record_id' => '1', 'enrol_complete' => '2', 'visit_complete' => '0'] + $here + $hosts;
            $set = ['enable-event-instance-refs' => $longi, 'enable-condition-arithmetic' => $arith];
            $m = ra_mod($dict, $data, 'admin', null, $set);
            $p = ra_page($m, 'visit', '1', 'form', $evt);
            if ($k === 0) foreach ($rules as $h => $rule) { $cr = ra_rule($p, $h); if (!empty($cr['configError'])) $refused[preg_replace('/"[^"]*"|\[[^\]]*\]|\'[^\']*\'/', '..', substr($cr['configError'], 0, 200))] = [$rule, $cr['configError']]; }
            $els = [];
            foreach ($rules as $h => $_) $els[] = [$h, 'v'];
            if ($letter === 'A') foreach ($TYPES as $f => $t) {
                if ($t[0] === 'checkbox') { foreach ($here[$f] as $c => $on) $els[] = ["__chk__{$f}_RC_$c", $on === '1' ? (string) $c : '', 'hidden']; }
                else $els[] = [$f, $t[0] === 'notes' ? str_replace("\r\n", "\n", $here[$f]) : $shown($here[$f], $t[1]), 'text', $t[0] === 'notes' ? 'textarea' : (in_array($t[0], ['dropdown', 'sql'], true) ? 'select' : 'input')];
            }
            $jobs["$r.$k"] = ra_job($p['cfg'], $els, [], true, array_keys($rules));
            list($inv, $unc) = ra_save($m, 'visit', '1', $evt);
            $unk = []; foreach ($unc as $u) if ((string) $u['event_id'] === (string) $evt) foreach (explode(',', str_replace(' ', '', $u['fields'])) as $f) $unk[$f] = $u['why'];
            $inv = array_values(array_filter($inv, function ($i) use ($evt) { return (string) $i['event_id'] === (string) $evt; }));
            $audits["$r.$k"] = [array_fill_keys(ra_fields($inv), true), $unk, $rules, $here, $there];
            $sc = $m->scanProject(RA_PID);
            $scans["$r.$k"] = []; foreach ($sc['violations'] as $v) if ((string) ($v['event_id'] ?? $evt) === (string) $evt) $scans["$r.$k"][$v['field']] = true;
        }
    }
    $dom = ra_doms($jobs);
    $n = ['ok' => 0, 'bad' => 0, 'inert' => 0, 'refused' => 0, 'deferred' => 0, 'differ' => 0, 'scan differs' => 0];
    foreach ($dom as $key => $steps) {
        list($inv, $unk, $rules, $here, $there) = $audits[$key];
        ksort($inv); $sc = $scans[$key]; ksort($sc);
        if ($inv !== $sc) { $n['scan differs']++; if ($bad++ < 15) echo "SCAN<>AUDIT $way $key: audit " . implode(',', array_keys(array_diff_key($inv, $sc))) . ' | scan ' . implode(',', array_keys(array_diff_key($sc, $inv))) . "\n"; }
        foreach ($rules as $h => $rule) {
            $f = $steps[0]['fields'][$h]; $totals++;
            $msg = ra_text($f['msg']) ?? '';
            if (strpos($msg, 'onfiguration') !== false || ($f['invalid'] === null && strpos($msg, '@UVASSERT') !== false)) { $n['refused']++; continue; }
            if (strpos($msg, 'not being checked') !== false) {
                $n['deferred']++;
                if (!isset($unk[$h]) && isset($inv[$h])) { /* the audit judged what the page could not */ }
                continue;
            }
            $page = $f['invalid'] === 'true' ? 'bad' : ($f['invalid'] === 'false' ? 'ok' : 'inert'); $n[$page]++;
            $aud = isset($inv[$h]) ? 'bad' : 'not bad';
            if (($page === 'bad') !== ($aud === 'bad')) {
                $n['differ']++;
                if ($bad++ < 25) {
                    preg_match_all('/\[([a-z0-9_]+)(?:\(|\])/', json_encode($rule), $mm);
                    $vals = []; foreach (array_unique($mm[1]) as $q) if (isset($here[$q])) $vals[$q] = $letter === 'C' ? ['here' => $here[$q], 'enrol' => $there[$q]] : $here[$q];
                    echo "PAGE<>AUDIT $way: page $page, audit $aud" . (isset($unk[$h]) ? ' (' . $unk[$h] . ')' : '') . ' ' . json_encode([$rule, $vals, $msg], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";
                }
            }
        }
    }
    echo $way . ': ' . json_encode($n) . "\n";
}
echo count($refused) . " kinds of refusal:\n"; foreach ($refused as $k => $v) echo '  ' . $k . "\n     e.g. " . $v[0]['assert'] . "\n";
echo "rights_assert_page_php: $totals verdicts, $bad difference(s)\n";
exit($bad ? 1 : 0);
