<?php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
/**
 * rights_delta_defects_php.php: one check per server-side defect of @UVDELTA found
 * by the tag test of 2026-12-12. Every check states what the documents promise,
 * so every line printed as FAIL is a defect that is still open.
 *
 *   php tests/rights_delta_defects_php.php [fast]     ("fast" leaves out the two long histories)
 */
require __DIR__ . '/rights_delta_base.php';
// the note after a save is kept in the session (DELTA-5); started before any output
if (session_status() !== PHP_SESSION_ACTIVE) @session_start();

$failed = 0; $n = 0;
function claim($id, $what, $want, $got) {
    global $failed, $n; $n++;
    $ok = $want === $got; if (!$ok) $failed++;
    echo $ok ? 'ok   ' : 'FAIL ', "[$id] $what\n";
    if (!$ok) echo '       expected ', json_encode($want), "\n       got      ", json_encode($got), "\n";
}
function reasons($m) { $o = []; foreach (logged($m)['found'] as $k => $f) $o[$k] = $f[0]['reason']; ksort($o); return $o; }
function saveOf($d, $x, $form, $evt, $inst = 1, array $set = []) { $m = module($d, $x, $set); $m->redcap_save_record(PID, '9', $form, $evt, null, null, null, $inst); return $m; }
function scanOf($d, $x, array $set = []) { $o = []; foreach (module($d, $x, $set)->scanProject(PID)['violations'] as $v) $o[$v['event_id'] . '|' . ($v['instance'] ?? 1) . '|' . $v['field']] = $v['reason']; ksort($o); return $o; }
person('admin', true, true, null);

// ---- DELTA-1: the entry being saved must be judged before the budget is spent on the others ---------
$history = function ($N, $M, $sparse) {
    shape([3 => ['event_1_arm_1', 1, ['en', 'vf'], ['vf']]]);
    $d = ['record_id' => fld('en')];
    for ($i = 1; $i <= $N; $i++) $d["w$i"] = fld('vf', '@UVDELTA={"vs":"previous-instance","max":' . (5 + $i / 1000) . '}', 'number');
    $node = [3 => ['record_id' => '9']];
    for ($k = 1; $k <= $M; $k++) { $r = ['vf_complete' => '2'];
        for ($i = 1; $i <= $N; $i++) $r["w$i"] = $k === $M ? '90' : ($sparse && $k > 1 ? '' : (string) (50 + $k % 2));
        $node['repeat_instances'][3]['vf'][$k] = $r; }
    return [$d, ['9' => $node]];
};
foreach (array_merge([[20, 100, true]], ($argv[1] ?? '') === 'fast' ? [] : [[100, 150, true], [20, 1000, true], [200, 300, false]]) as list($N, $M, $sparse)) {
    list($d, $x) = $history($N, $M, $sparse);
    $t = microtime(true); $m = saveOf($d, $x, 'vf', 3, $M); $s = microtime(true) - $t;
    $l = logged($m); $here = 0; foreach ($l['found'] as $k => $f) if (strpos($k, "3|$M|") === 0) $here++;
    claim('DELTA-1', "$N rules, $M instances" . ($sparse ? ', blank but the first and the last' : ', all filled')
        . sprintf(': a save of the last one finds each of its %d rises (%.1f s)', $N, $s), [$N, 0], [$here, count($l['problems'])]);
}

// ...and the entries a save can change are still re-checked: an earlier instance corrected, a gap of blanks
foreach ([[20, 1000, true], [20, 300, false]] as list($N, $M, $sparse)) {
    list($d, $x) = $history($N, $M, $sparse);
    $l = logged(saveOf($d, $x, 'vf', 3, $sparse ? 1 : $M - 1));
    $at = []; foreach (array_keys($l['found']) as $k) { $p = explode('|', $k); $at[$p[1]] = true; }
    ksort($at);
    claim('DELTA-1', "$N rules, $M instances" . ($sparse ? ', blank between: a save of instance 1 re-checks the last one, which reads it'
        : ', all filled: a save of instance ' . ($M - 1) . ' re-checks the next one and no other'), [[(string) $M], 0], [array_map('strval', array_keys($at)), count($l['problems'])]);
}
shape([1 => ['v1_arm_1', 1, ['vf'], null], 2 => ['v2_arm_1', 1, ['vf'], null], 3 => ['v3_arm_1', 1, ['vf'], null], 4 => ['v4_arm_1', 1, ['vf'], null]]);
$d = ['record_id' => fld('vf'), 'w' => fld('vf', '@UVDELTA={"vs":"previous-event","max":5}', 'number')];
$x = ['9' => [1 => ['record_id' => '9', 'w' => '50'], 2 => ['w' => ''], 3 => ['w' => '70'], 4 => ['w' => '71']]];
claim('DELTA-1', 'events: a save of visit 1 re-checks visit 3 across the blank visit 2, and not visit 4', ['3|1|w' => 'up'], reasons(saveOf($d, $x, 'vf', 1)));

// ...and when the save changes more entries than one audit may judge, the entry saved is judged first:
// 1,000 filled instances compare with the first, and the first holds text
shape([3 => ['event_1_arm_1', 1, ['en', 'vf'], ['vf']]]);
$d = ['record_id' => fld('en'), 'w' => fld('vf', '@UVDELTA={"vs":"first-instance","max":5}')];
$node = [3 => ['record_id' => '9']];
for ($k = 1; $k <= 1000; $k++) $node['repeat_instances'][3]['vf'][$k] = ['w' => $k === 1 ? 'about 70' : '70', 'vf_complete' => '2'];
$l = logged(saveOf($d, ['9' => $node], 'vf', 3, 1));
claim('DELTA-1', '1,000 entries compare with the one saved: its own text is still reported', 'not-a-number', $l['found']['3|1|w'][0]['reason'] ?? null);

// ---- DELTA-2: the same tag on two forms ---------------------------------------------------------------
shape([3 => ['event_1_arm_1', 1, ['en', 'vf'], null]]);
foreach (['another limit on the second form' => '5.5', 'the same tag on the second form' => '5'] as $w => $max) {
    $d = ['record_id' => fld('en'), 'e0' => fld('en', '', 'number'), 'a' => fld('en', '@UVDELTA={"vs":"[e0]","max":5}', 'number'),
        'b' => fld('vf', '@UVDELTA={"vs":"[e0]","max":' . $max . '}', 'number')];
    $x = ['9' => [3 => ['record_id' => '9', 'e0' => '50', 'a' => '51', 'b' => '70']]];
    claim('DELTA-2', "$w: correcting the earlier value re-checks the value on the other form", ['3|1|b' => 'up'],
        reasons(saveOf($d, $x, 'en', 3, 1, ['enable-event-instance-refs' => false])));
}

// ---- DELTA-3: text in a field without validation, on the entry the rule compares with -------------------
shape([1 => ['v1_arm_1', 1, ['vf'], null], 2 => ['v2_arm_1', 1, ['vf'], null]]);
foreach (['previous-event', 'first-event', '[v1_arm_1][w]'] as $vs) {
    $d = ['record_id' => fld('vf'), 'w' => fld('vf', '@UVDELTA={"vs":"' . $vs . '","max":5}')];
    $x = ['9' => [1 => ['record_id' => '9', 'w' => 'about 70']]];
    $p = ruleOn(pageOf(module($d, $x), 'form', '9', 'vf', 1)['cfg'], 'w');
    claim('DELTA-3', "\"about 70\" on the first visit, vs $vs: the page judges it, the save and the scan report it",
        [true, ['1|1|w' => 'not-a-number'], ['1|1|w' => 'not-a-number']],
        [$p !== null && empty($p['deferred']) && empty($p['configError']), reasons(saveOf($d, $x, 'vf', 1)), scanOf($d, $x)]);
}
shape([3 => ['event_1_arm_1', 1, ['en', 'vf'], ['vf']]]);
foreach (['previous-instance', 'first-instance'] as $vs) {
    $d = ['record_id' => fld('en'), 'w' => fld('vf', '@UVDELTA={"vs":"' . $vs . '","max":5}')];
    $x = ['9' => [3 => ['record_id' => '9'], 'repeat_instances' => [3 => ['vf' => [1 => ['w' => 'about 70', 'vf_complete' => '2']]]]]];
    claim('DELTA-3', "\"about 70\" in instance 1, vs $vs: the save and the scan report it",
        [['3|1|w' => 'not-a-number'], ['3|1|w' => 'not-a-number']], [reasons(saveOf($d, $x, 'vf', 3, 1)), scanOf($d, $x)]);
}

// ---- DELTA-4: rights that cannot be read -------------------------------------------------------------------
shape([1 => ['v1_arm_1', 1, ['vf'], null], 2 => ['v2_arm_1', 1, ['vf'], null]]);
$d = ['record_id' => fld('vf'), 'w' => fld('vf', '@UVDELTA={"vs":"previous-event","max":5}', 'number')];
$x = ['9' => [1 => ['record_id' => '9', 'w' => '70.4'], 2 => ['w' => '90']]];
$RIGHTS = ['forms' => ['vf' => '130'], 'group_id' => null, 'expiration' => '', 'design' => '0'];
foreach (['rights that can be read' => [$RIGHTS, false], 'rights that cannot be read' => [$RIGHTS, true], 'no rights row' => [null, false]] as $w => list($r0, $throws)) {
    person('clerk', false, false, $r0, $throws);
    // Settled in 2.7.4: rights that cannot be read, or no rights row, give a page with no rule of the module (no false sentence).
    $r = ruleOn(pageOf(module($d, $x), 'form', '9', 'vf', 2)['cfg'], 'w');
    claim('DELTA-4', "$w: " . ($throws || $r0 === null ? 'no rule on the page, so no false sentence (2.7.4)' : 'the earlier value of the form on the screen is compared'),
        $throws || $r0 === null ? null : ['lit', '70.4'], $r === null ? null : ($r['deltaVsOp'] ?? null));
}
person('admin', true, true, null);

// ---- DELTA-5: the note after a save, for a comparison that never holds the save ------------------------------
shape([11 => ['enrol_arm_1', 1, ['sec'], null], 1 => ['v1_arm_1', 1, ['vf'], null], 2 => ['v2_arm_1', 1, ['vf'], null]]);
$d = ['record_id' => fld('vf'), 'w_sec' => fld('sec', '', 'number'),
    'prev' => fld('vf', '@UVDELTA={"vs":"previous-event","max":5}', 'number', 'text', 'Weight now'),
    'sec' => fld('vf', '@UVDELTA={"vs":"[enrol_arm_1][w_sec]","max":5}', 'number', 'text', 'Weight against enrolment')];
$x = ['9' => [11 => ['record_id' => '9', 'w_sec' => '61.237'], 1 => ['record_id' => '9', 'prev' => '70'], 2 => ['prev' => '90', 'sec' => '90']]];
$after = function ($secLevel, $hash = null) use ($d, $x) {
    person('clerk', false, false, ['forms' => ['sec' => $secLevel, 'vf' => '130'], 'group_id' => null, 'expiration' => '', 'design' => '0']);
    $_SESSION = [];
    $m = module($d, $x); $m->redcap_save_record(PID, '9', 'vf', 2, null, $hash, null, 1);
    ob_start(); $m->redcap_every_page_top(PID); $h = ob_get_clean();
    return [strpos($h, '(<code>prev</code>): this value rose by more than allowed') !== false, strpos($h, '<code>sec</code>') !== false, strpos($h, '61.237') !== false];
};
claim('DELTA-5', 'after a save, the person is told of both rises, and of no earlier value', [true, true, false], $after('130'));
claim('DELTA-5', 'a person barred from the earlier value\'s form is told of the one they may read only (UNIQUE-2)', [true, false, false], $after('128'));
claim('DELTA-5', 'a survey respondent is told nothing after the save', [false, false, false], $after('130', 'hash'));
person('admin', true, true, null);

// ---- DELTA-7: very large and very small numbers on the event and instance path --------------------------------
foreach (['' => 'no validation', 'number' => 'number validation'] as $val => $w) foreach (['1e80', '1e-80', '1e50'] as $v) {
    $d = ['record_id' => fld('vf'), 'w' => fld('vf', '@UVDELTA={"vs":"previous-event","max":0}', $val)];
    claim('DELTA-7', "$v after $v, $w: no change", [], reasons(saveOf($d, ['9' => [1 => ['record_id' => '9', 'w' => $v], 2 => ['w' => $v]]], 'vf', 2)));
}

// ---- DELTA-8: a message of spaces ----------------------------------------------------------------------------------
$d = ['record_id' => fld('vf'), 'w' => fld('vf', '@UVDELTA={"vs":"previous-event","max":5,"message":"   "}', 'number')];
$r = ruleOn(pageOf(module($d, $x), 'form', '9', 'vf', 2)['cfg'], 'w');
claim('DELTA-8', 'a "message" of spaces is refused, or the module\'s own text is used', true, !empty($r['configError']) || trim((string) ($r['message'] ?? 'x')) !== '');

// ---- DELTA-10: small points ---------------------------------------------------------------------------------------
$d = ['record_id' => fld('vf'), 'w' => fld('vf', "@UVDELTA={\u{201C}vs\u{201D}:\u{201C}previous-event\u{201D},\u{201C}max\u{201D}:5}", 'number')];
$r = ruleOn(pageOf(module($d, $x), 'form', '9', 'vf', 2)['cfg'], 'w');
claim('DELTA-10', 'a tag with curly quotes: the refusal names them', true, strpos((string) ($r['configError'] ?? ''), 'curly quotes') !== false);
$d = ['record_id' => fld('vf'), 'w' => fld('vf', '@UVDELTA={"vs":"[v9_arm_1][w]","max":5}', 'number')];
$r = ruleOn(pageOf(module($d, $x), 'form', '9', 'vf', 2)['cfg'], 'w');
claim('DELTA-10', 'an event that does not exist: the refusal quotes the reference with its field', true, strpos((string) ($r['configError'] ?? ''), '[v9_arm_1][w]') !== false);

// ---- DELTA-9: the answer of a "when" over a form the person may not open ------------------------------------------------
foreach (['the event path' => true, 'the classic path' => false] as $w => $refs) {
    shape($refs ? [1 => ['v1_arm_1', 1, ['sec', 'vf'], null], 2 => ['v2_arm_1', 1, ['sec', 'vf'], null]] : [3 => ['event_1_arm_1', 1, ['sec', 'vf'], null]]);
    $ref = $refs ? '[v1_arm_1][arm]' : '[arm]'; $ev = $refs ? 2 : 3;
    $d = ['record_id' => fld('vf'), 'arm' => fld('sec'), 'w0' => fld('vf', '', 'number'),
        'w' => fld('vf', '@UVDELTA={"vs":"[w0]","max":5,"when":"' . $ref . '=\'TREAT\'"}', 'number')];
    $x = ['9' => [($refs ? 1 : 3) => ['record_id' => '9', 'arm' => 'TREAT', 'w0' => '50', 'w' => '70'], $ev => ['w0' => '50', 'w' => '70', 'arm' => $refs ? '' : 'TREAT']]];
    person('clerk', false, false, ['forms' => ['sec' => '128', 'vf' => '130'], 'group_id' => null, 'expiration' => '', 'design' => '0']);
    $r = ruleOn(pageOf(module($d, $x, ['enable-event-instance-refs' => $refs]), 'form', '9', 'vf', $ev)['cfg'], 'w');
    claim('DELTA-9', "$w: a person barred from the form in \"when\" is not told whether it holds (README.md:766)", true, !empty($r['deferred']));
}

echo "rights_delta_defects_php: $n checks, $failed failing\n";
exit($failed ? 1 : 0);
