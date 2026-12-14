<?php
/**
 * rights_required_settings_php.php - the rule of the module settings dialog
 * ("What this rule checks: Required") against the same rule as a tag, for an
 * administrator, a clerk, a clerk without rights and a respondent
 * (tag test 2026-12-12). Uses the stubs of tests/rights_required_php.php.
 * Run:  php tests/rights_required_settings_php.php [--matrix=<file.csv>]
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$src = file_get_contents(__DIR__ . '/rights_required_php.php');
$src = substr($src, 0, strpos($src, '    // ---- the people ---')) . <<<'CASES'
    $E = 'tests/rights_required_settings_php.php';
    $dict = function (array $ann = []) {
        $d = ['record_id' => f('enrol'), 'a' => f('visit', '', '', 'yesno'), 'q' => f('visit'), 'q2' => f('visit'), 'sec' => f('secret')];
        foreach ($ann as $k => $t) $d[$k]['field_annotation'] = $t;
        return $d;
    };
    $row = function (array $x) { return $x + ['rule-type' => 'required', 'fields' => ['q'], 'fields-csv' => '', 'when' => '', 'message' => '', 'block-save' => '']; };
    $mk = function (array $sub, $who, $dictionary, $data = null) {
        $rights = ['clerk' => ['forms' => ['enrol' => '130', 'visit' => '130', 'secret' => '130'], 'design' => 0, 'group_id' => null],
                   'barred' => ['forms' => ['enrol' => '130', 'visit' => '130', 'secret' => '128'], 'design' => 0, 'group_id' => null]][$who] ?? null;
        $m = mod($who, $rights, ['1' => [351 => ($data ?? []) + ['record_id' => '1', 'a' => '1', 'sec' => '1', 'q' => '', 'q2' => '', 'visit_complete' => $who === null ? '2' : '0']]], $dictionary);
        $m->projectSettings['__sub'] = ['rules' => $sub];
        return $m;
    };
    $clean = function ($r) { if ($r) { unset($r['ruleId'], $r['id'], $r['uid'], $r['origin'], $r['ruleNote']); ksort($r); } return $r; };
    $forms = [
        'no condition' => [[], '@UVREQUIRED'],
        'condition' => [['when' => "[a]='1'"], '@UVREQUIRED={"when":"[a]=\'1\'"}'],
        'condition, message, ask' => [['when' => "[a]='1'", 'message' => 'Phone needed', 'block-save' => 'confirm'], '@UVREQUIRED={"when":"[a]=\'1\'","message":"Phone needed","blockSave":"confirm"}'],
        'hold the save' => [['block-save' => 'hard'], '@UVREQUIRED={"blockSave":"hard"}'],
        'condition on another form' => [['when' => "[sec]='1'", 'block-save' => 'hard'], '@UVREQUIRED={"when":"[sec]=\'1\'","blockSave":"hard"}'],
    ];
    foreach ($forms as $what => [$s, $tag]) foreach (['admin' => 'P1 administrator', 'clerk' => 'P5 no design rights', 'barred' => 'P11b no access to the other form', null => 'P16 survey respondent'] as $who => $p) {
        $who = $who === '' ? null : $who; $sv = $who === null;
        $a = $clean(ruleOf(page($mk([$row($s)], $who, $dict()), '1', 'visit', $sv)['cfg'], 'q'));
        $b = $clean(ruleOf(page($mk([], $who, $dict(['q' => $tag])), '1', 'visit', $sv)['cfg'], 'q'));
        is("settings rule and tag give the same page rule: $what", $p, $sv ? 'survey' : 'page', json_encode($b), json_encode($a), $E);
        is("settings rule: the audit logs the blank: $what", $p, 'audit', ['q'], blanks(save($mk([$row($s)], $who, $dict()), '1', 'visit', $sv)), $E);
    }
    $P = 'P5 no design rights';
    $p = page($mk([$row(['fields' => ['q'], 'fields-csv' => 'q2, q'])], 'clerk', $dict()));
    is('names typed by hand join the picked fields, each once', $P, 'page', ['q', 'q2'], ruleOf($p['cfg'], 'q2')['fields'] ?? null, $E);
    $p = page($mk([$row(['fields' => ['q'], 'fields-csv' => 'no_such_field'])], 'clerk', $dict()));
    is('an unknown name typed by hand is said on the page', $P, 'page', true, strpos($p['raw'], 'no_such_field') !== false, $E);
    $p = page($mk([$row(['when' => "[a='1'"])], 'clerk', $dict()));
    is('a condition that does not parse is said on the page', $P, 'page', 'config error', pageSays($p, 'q'), $E);
    $m = save($mk([$row(['when' => "[a='1'"])], 'clerk', $dict()));
    is('...and in the log of the save', $P, 'audit', true, count(logged($m, 'uvalidate-unconfigurable')) > 0, $E);
    // a settings rule and a tag on one field
    $both = $mk([$row(['message' => 'From settings', 'block-save' => 'hard'])], 'clerk', $dict(['q' => '@UVREQUIRED={"message":"From tag"}']));
    $p = page($both); $r = ruleOf($p['cfg'], 'q');
    if (in_array('--show', $argv, true)) echo json_encode($p['cfg']['rules'] ?? null, 448), "\n";
    is('settings rule and tag on one field: the page says so or one of them works, never neither', $P, 'page', true, $r !== null, $E);
    $m = save($both);
    is('settings rule and tag on one field: the audit logs the blank or says the rules collide', $P, 'audit', true, count(blanks($m)) + count(logged($m, 'uvalidate-unconfigurable')) > 0, $E);
    $res = $mk([$row(['when' => "[a]='1'"])], 'admin', $dict())->scanProject(171);
    is('settings rule: the scan finds the blank', 'P1 administrator', 'scan', 1, count(array_filter($res['violations'] ?? [], fn($v) => ($v['field'] ?? '') === 'q')), $E);
    // other tags on the field
    foreach (['@UVALIDATE={"algorithm":"none","pattern":"^[A-Z]{3}$"}', '@UVASSERT={"assert":"[q]<>\'x\'"}', '@UVCONFIRM', '@UVWRITEONCE', '@UVCOUNTER', '@UVUNIQUE'] as $t) {
        $m = save($mk([], 'clerk', $dict(['q' => "@UVREQUIRED $t"])));
        is("beside $t the blank is still logged once", $P, 'audit', ['q'], blanks($m), $E);
    }
    $types = ['@UVCHOICES={"when":"[a]=\'1\'","hide":["9"]}' => ['dropdown', '1, One | 9, Nine', ''], '@UVWINDOW={"from":"[d]","window":[0,30]}' => ['text', '', 'date_ymd'],
        '@UVRANGE={"soft":[1,5],"hard":[0,9]}' => ['text', '', 'number'], '@UVDELTA={"than":"previous-instance","max":5}' => ['text', '', 'number'], '@UVEXISTS={"in":"[record_id]"}' => ['text', '', ''],
        '@UVJUSTIFY={"reason":"[q2]"}' => ['text', '', ''], '@DEFAULT=\'x\'' => ['text', '', ''], '@SETVALUE=\'x\'' => ['text', '', ''], '@CALCDATE([d],1,\'d\')' => ['text', '', 'date_ymd'], '@READONLY' => ['text', '', ''],
        '@CHARLIMIT=10 @PLACEHOLDER=\'[a] @HIDDEN\'' => ['text', '', '']];
    foreach ($types as $t => [$type, $choices, $val]) {
        $d = $dict(['q' => "@UVREQUIRED $t"]); $d['d'] = f('visit', '', '', 'text', '', 'date_ymd');
        $d['q'] = f('visit', "@UVREQUIRED $t", '', $type, $choices, $val);
        $m = save($mk([], 'clerk', $d)); $r = ruleOf(page($mk([], 'clerk', $d))['cfg'], 'q');
        is("beside $t the blank is still logged once", $P, 'audit', ['q'], blanks($m), $E);
        if (in_array('--show', $argv, true)) echo $t, ' => ', json_encode($r), "\n";
    }
    // a choice rule that leaves nothing to pick would make a hard requirement impossible: it must be refused
    foreach (['dropdown', 'radio'] as $type) foreach (['"hide":["1","2"]', '"show":["1"]'] as $keep) {
        $d = $dict(); $d['q'] = f('visit', '@UVREQUIRED={"blockSave":"hard"} @UVCHOICES={"when":"[a]=\'1\'",' . $keep . '}' . ($keep[1] === 's' ? " @HIDECHOICE='1'" : ''), '', $type, '1, One | 2, Two');
        $e = ''; foreach (page($mk([], 'clerk', $d))['cfg']['rules'] ?? [] as $r) $e .= $r['configError'] ?? '';
        is("a choice rule that leaves nothing to pick on a required $type field is refused: $keep", $P, 'page', true, strpos($e, '@UVCHOICES') !== false, $E);
    }
    foreach ($argv as $a) if (strpos($a, '--matrix=') === 0) { $h = fopen(substr($a, 9), 'w'); foreach ($rows as $r) fputcsv($h, $r, ',', '"', ''); fclose($h); }
    echo "rights_required_settings: $n checks, $fail failure(s)\n";
    exit($fail ? 1 : 0);
}
CASES;
$src = str_replace('__DIR__', var_export(__DIR__, true), $src);
$tmp = sys_get_temp_dir() . '/uvrs-' . getmypid() . '.php';
file_put_contents($tmp, $src);
register_shutdown_function(function () use ($tmp) { @unlink($tmp); });
require $tmp;
