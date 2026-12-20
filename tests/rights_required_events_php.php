<?php
/**
 * rights_required_events_php.php - @UVREQUIRED whose "when" reads another event
 * or another instance ("Enable event and instance references" on), for people
 * with and without rights to the form it reads (tag test 2026-12-12).
 * Uses the stubs of tests/temporal_integration_php.php.
 * Run:  php tests/rights_required_events_php.php [--matrix=<file.csv>]
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$src = file_get_contents(__DIR__ . '/temporal_integration_php.php');
$src = substr($src, 0, strpos($src, '    function temporal(')) . <<<'CASES'
    $rows = [];
    function is($case, $person, $surface, $want, $got) {
        global $n, $fail, $rows; $n++;
        $w = json_encode($want, JSON_UNESCAPED_SLASHES); $g = json_encode($got, JSON_UNESCAPED_SLASHES);
        if ($w !== $g) { $fail++; fwrite(STDERR, "FAIL: $case [$person/$surface]\n   want $w\n   got  " . substr($g, 0, 500) . "\n"); }
        $rows[] = [$case, $person, $surface, $w, substr($g, 0, 300), $w === $g ? 'pass' : 'fail', 'tests/rights_required_events_php.php'];
    }
    /** fa: host form on both events, repeats on event 2. fb: the form the condition reads, event 1. */
    function world(string $when, array $forms, $hiv, $design = false, $note = '') {
        $dd = dict(['record_id' => 'fa', 'a_val' => 'fa', 'a_prev' => 'fa', 's_hiv' => 'fb', 'o_x' => 'fc'],
            ['a_val' => '@UVREQUIRED=' . json_encode(['when' => $when, 'blockSave' => 'hard'])]);
        $data = [1 => [1 => ['record_id' => '1', 's_hiv' => $hiv, 'fb_complete' => '2', 'a_val' => 'x', 'fa_complete' => '2'],
            2 => ['record_id' => '1'],
            'repeat_instances' => [2 => ['fa' => [1 => ['a_val' => 'v', 'a_prev' => '1', 'fa_complete' => '2'], 2 => ['a_val' => '', 'a_prev' => '0', 'fa_complete' => '0']]]]]];
        $GLOBALS['__DESIGN'] = $design;
        $m = mkMod($dd, ['nurse' => ['forms' => $forms, 'group_id' => '']], $data);
        $m->projectSettings['enable-event-instance-refs'] = true;
        REDCap::$repeats = [2 => ['fa' => '']];
        REDCap::$eventMappings = [['event_id' => 1, 'form' => 'fa'], ['event_id' => 1, 'form' => 'fb'], ['event_id' => 2, 'form' => 'fa'], ['event_id' => 1, 'form' => 'fc']];
        $GLOBALS['Proj'] = (object) ['project_id' => PID, 'longitudinal' => true,
            'eventInfo' => [1 => ['unique_event_name' => 'baseline_arm_1', 'arm_num' => 1], 2 => ['unique_event_name' => 'followup_arm_1', 'arm_num' => 1]],
            'eventsForms' => [1 => ['fa', 'fb', 'fc'], 2 => ['fa']]];
        return $m;
    }
    function survey($m, $form, $evt, $inst) {
        $GLOBALS['__TEST_USER'] = null;
        ob_start();
        $m->redcap_survey_page_top(PID, '1', $form, $evt, null, 'hash', null, $inst);
        $html = ob_get_clean();
        preg_match('#application/json" id="inspire-validator-config">(.*?)</script>#s', $html, $mm);
        return ['raw' => $mm[1] ?? '', 'cfg' => json_decode($mm[1] ?? 'null', true)];
    }
    /** true or false when the page alone can tell that the condition holds, null when it cannot. */
    function holds($r) {
        $a = $r['whenAst'] ?? null;
        if (($a[0] ?? '') === 'temporal') $a = $a[1];
        if (($a[0] ?? '') === 'const') return $a[1];
        if (($a[0] ?? '') === 'cmp' && $a[1] === '=' && $a[2][0] === 'lit' && $a[3][0] === 'lit') return $a[2][1] === $a[3][1];
        return null;
    }
    $E = "[baseline_arm_1][s_hiv]='1'";
    $people = [
        'P5 no design, full form rights' => [['fa' => '1', 'fb' => '1'], false, true],
        'P5 no design, full form rights, REDCap 15.6 levels' => [['fa' => '130', 'fb' => '130'], false, true],
        'P6 read only on the other form' => [['fa' => '1', 'fb' => '2'], false, true],
        'P6 read only on the other form, REDCap 15.6 levels' => [['fa' => '130', 'fb' => '129'], false, true],
        'P11b no access to the other form' => [['fa' => '1', 'fb' => '0'], false, false],
        'P11b no access to the other form, REDCap 15.6 levels' => [['fa' => '130', 'fb' => '128'], false, false],
        'P3 design rights, no access to the other form' => [['fa' => '1', 'fb' => '0'], true, false],
    ];
    foreach ($people as $who => [$forms, $design, $may]) {
        $pages = [];
        foreach (['1', '2', ''] as $hiv) $pages[$hiv] = render(world($E, $forms, $hiv, $design), 'fa', '1', 2, 2);
        if ($may) {
            is('condition on another event: the person may read it, so the page knows it holds', $who, 'page', true, holds(ruleOf($pages['1'], 'a_val')));
            is('condition on another event: and that it does not hold', $who, 'page', false, holds(ruleOf($pages['2'], 'a_val')));
        } else {
            is('condition on another event: the page gets one and the same rule, left to the save, whatever the field holds (ASSERT-2)', $who, 'page', array_fill(0, 3, ['const', true]), [ruleOf($pages['1'], 'a_val')['whenAst'] ?? null, ruleOf($pages['2'], 'a_val')['whenAst'] ?? null, ruleOf($pages[''], 'a_val')['whenAst'] ?? null]);
            if (!$design) is('condition on another event: and not what was compared, which with "true" tells the value', $who, 'page', false, strpos($pages['1']['raw'], 's_hiv') !== false);
        }
        is('condition on another event: the rule holds no save', $who, 'page', 'off', ruleOf($pages['1'], 'a_val')['blockSave'] ?? null);
        $m = world($E, $forms, '1', $design);
        $m->redcap_save_record(PID, '1', 'fa', 2, null, null, null, 2);
        is('condition on another event: the audit judges it whoever saves', $who, 'audit', [['a_val', 2]], array_map(fn($l) => [$l[1]['field'] ?? null, (int) ($l[1]['instance'] ?? 0)], invalid($m)));
        $m = world($E, $forms, '2', $design);
        $m->redcap_save_record(PID, '1', 'fa', 2, null, null, null, 2);
        is('condition on another event, false: nothing is logged', $who, 'audit', [0, 0], [count(invalid($m)), count(unconf($m))]);
        // previous instance of the same form
        $m = world("[a_prev][previous-instance]='1'", $forms, '1', $design);
        $r = ruleOf(render($m, 'fa', '1', 2, 2), 'a_val');
        is('condition on the previous instance: the page knows it holds', $who, 'page', true, holds($r));
        $m->redcap_save_record(PID, '1', 'fa', 2, null, null, null, 2);
        is('condition on the previous instance: the audit logs the blank', $who, 'audit', 1, count(invalid($m)));
    }
    // a respondent: the other event's value is on no survey page
    $s = [];
    foreach (['1', '2', ''] as $hiv) $s[$hiv] = survey(world($E, ['fa' => '1', 'fb' => '1'], $hiv), 'fa', 2, 2);
    is('condition on another event: a survey page gets one and the same rule, left to the save, whatever the field holds (ASSERT-2)', 'P16 survey respondent', 'survey', array_fill(0, 3, ['const', true]), [ruleOf($s['1'], 'a_val')['whenAst'] ?? null, ruleOf($s['2'], 'a_val')['whenAst'] ?? null, ruleOf($s[''], 'a_val')['whenAst'] ?? null]);
    is('condition on another event: the survey page leaves the condition text out', 'P16 survey respondent', 'survey', false, strpos($s['1']['raw'], 's_hiv') !== false);
    $m = world($E, ['fa' => '1'], '1'); $GLOBALS['__TEST_USER'] = null;
    $m->redcap_save_record(PID, '1', 'fa', 2, null, 'hash', null, 2);
    is('condition on another event: the audit judges a survey save', 'P16 survey respondent', 'audit', 1, count(invalid($m)));
    // saving the form the condition reads
    $m = world($E, ['fa' => '1', 'fb' => '1'], '1');
    $m->redcap_save_record(PID, '1', 'fb', 1, null, null, null, 1);
    is('saving the form the condition reads logs the blank of every instance', 'P5 no design, full form rights', 'audit', [2], array_map(fn($l) => (int) ($l[1]['instance'] ?? 0), invalid($m)));
    // the scan
    $res = world($E, ['fa' => '1', 'fb' => '1'], '1', true)->scanProject(PID);
    is('the scan finds the blank of instance 2 and nothing else', 'P3 design rights', 'scan', [1, 0], [count($res['violations']), count($res['unconfigurable'])]);
    // collections
    $m = world("[a_val][any-instance]=''", ['fa' => '1', 'fb' => '1'], '1');
    $m->redcap_save_record(PID, '1', 'fa', 2, null, null, null, 2);
    is('"any-instance" in the condition is judged', 'P5 no design, full form rights', 'audit', 1, count(invalid($m)));
    // the setting is off: the rule is refused, never silent
    $m = world($E, ['fa' => '1', 'fb' => '1'], '1'); $m->projectSettings['enable-event-instance-refs'] = false;
    is('the setting is off: the page says the rule is wrong', 'P5 no design, full form rights', 'page', true, !empty(ruleOf(render($m, 'fa', '1', 2, 2), 'a_val')['configError']));

    foreach ($argv as $a) if (strpos($a, '--matrix=') === 0) { $h = fopen(substr($a, 9), 'w'); foreach ($rows as $r) fputcsv($h, $r, ',', '"', ''); fclose($h); }
    echo "rights_required_events: $n checks, $fail failure(s)\n";
    if (in_array('--show', $argv, true)) echo $pages['1']['raw'], "\n", $s['1']['raw'], "\n";
    exit($fail ? 1 : 0);
}
CASES;
// In a nowdoc, and the constant's name in two parts, so that form_rights_php.php can rewrite this file too.
$reader = <<<'READER'
public function hasDesignRights() { return !empty($GLOBALS["__DESIGN"]); }
public function isSuperUser() { return false; }
public function getRights($pid = null) { $r = \REDCap::$rights[$this->n] ?? null; unset($r["forms"]); return $r; }
READER;
$src = str_replace(['__' . 'DIR__', 'public function hasDesignRights() { return true; }'], [var_export(__DIR__, true), $reader], $src);
$tmp = sys_get_temp_dir() . '/uvre-' . getmypid() . '.php';
file_put_contents($tmp, $src);
register_shutdown_function(function () use ($tmp) { @unlink($tmp); });
require $tmp;
