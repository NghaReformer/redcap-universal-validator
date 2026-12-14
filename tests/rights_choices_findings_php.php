<?php
/**
 * rights_choices_findings_php.php: one block per server-side defect of
 * @UVCHOICES found in 2.6.2 on 2026-12-12 and fixed after it
 * (reports/tag-tests-2026-12-12/choices/findings.md). Each check states what the
 * documents promise and failed on 2.6.2. Lines marked "control" passed there too.
 *
 *   php tests/rights_choices_findings_php.php
 */

if (PHP_SAPI !== 'cli') {
    // A test or a tool, never a page: answer a web request with 404 and stop.
    http_response_code(404);
    exit;
}

require __DIR__ . '/rights_choices_mock.php';

$all = ['t_main' => '130', 't_other' => '130', 't_secret' => '130'];
$CLERK = ['user' => 'clerk', 'forms' => $all];
$BARRED = ['user' => 'barred', 'forms' => ['t_secret' => '128'] + $all];
$DESIGNER = ['user' => 'des', 'design' => true, 'forms' => $all];

/* The rule of one field as the page gets it. */
function pageRule(array $person, array $dd, array $row, $field, array $settings = [], $before = null, $event = 41) {
    $m = module($person, ['1' => isset($row[41]) ? $row : [41 => $row + ['record_id' => '1']]], $settings);
    REDCap::$dictionary = named($dd);
    if ($before) $before();
    return ruleOf(config(html($m, false, '1', 't_main', $event)), $field);
}
function auditOf(array $person, array $dd, array $row, $form, array $settings = [], $before = null, $event = 41) {
    $m = module($person, ['1' => isset($row[41]) ? $row : [41 => $row + ['record_id' => '1']]], $settings);
    REDCap::$dictionary = named($dd);
    if ($before) $before();
    $m->redcap_save_record(PID, '1', $form, $event, null, null, null, 1);
    return array_map(function ($l) { return $l[1]['field'] . '=' . $l[1]['value']; }, logs($m, 'invalid-id-saved'));
}
function why($rule) { return json_encode(isset($rule['deferredWhy']) ? $rule['deferredWhy'] : null, JSON_UNESCAPED_UNICODE); }
$base = ['record_id' => fld('t_main'), 'country' => fld('t_main', 'radio', '1, Cameroon | 2, Nigeria')];

// ---- A. Filter off without a word for a person without rights to the parent's form --------
// README.md, "Branches like every other mode": "the field shows all its choices, and a staff
// form says the rule is not being checked".
$dd = $base + [
    'code_here' => fld('t_main'),
    'bed' => fld('t_main', 'dropdown', '1, A | 2, B | 3, C', '@UVCHOICES={"when":"[s_code]=[code_here]","show":["1"],"blockSave":"hard"}'),
    's_code' => fld('t_secret'),
];
$row = ['code_here' => 'X1', 's_code' => 'X1', 'bed' => ''];
$x = pageRule($CLERK, $dd, $row, 'bed');
check('A control: with rights the filter is on', 'P5', 'page', 'not deferred', empty($x['deferred']) ? 'not deferred' : 'deferred', empty($x['deferred']));
$x = pageRule($BARRED, $dd, $row, 'bed');
check('A control: without rights the filter is deferred', 'P11', 'page', 'deferred', !empty($x['deferred']) ? 'deferred' : 'not deferred', !empty($x['deferred']));
check('A: the page has words that say the rule is not checked', 'P11', 'page', 'a reason', why($x), !empty($x['deferredWhy']));
$HELD = [\INSPIRE\UniversalValidator\TemporalRules::HELD_WHY];
check('A: in words for a clerk, and checked after the save', 'P11', 'page', json_encode($HELD), why($x), $x['deferredWhy'] === $HELD && !empty($x['deferredChecked']));
$two = $dd; $two['bed']['field_annotation'] .= ' @UVCHOICES={"when":"[country]=\'2\'","show":["2"]} @UVCHOICES={"show":["3"]}';
$x = pageRule($BARRED, $two, $row, 'bed');
check('A: a cascade with one such branch says it once, and every branch is off', 'P11', 'page', json_encode($HELD), why($x),
    $x['deferredWhy'] === $HELD && !empty($x['deferredChecked']) && array_column($x['branches'], 'deferred') === [true, true, true]);
$x = pageRule($CLERK, $two, $row, 'bed');
check('A control: with rights the cascade has no such words', 'P5', 'page', 'null', why($x), !isset($x['deferredWhy']) && !isset($x['deferredChecked']));
$a = auditOf($BARRED, $dd, ['code_here' => 'X1', 's_code' => 'X1', 'bed' => '2'], 't_main');
check('A control: the save of that person is checked, as the page says', 'P11', 'audit', '["bed=2"]', json_encode($a), $a === ['bed=2']);

// ---- B. False notice on a cascade that reads another event ----------------------------------
// The notice says "It is not checked after saving either"; the audit does check it.
$dd = $base + [
    'ward' => fld('t_main', 'dropdown', '1, A | 2, B | 3, C', '@UVCHOICES={"when":"[baseline_arm_1][s_code]=[code_here]","show":["1"]} @UVCHOICES={"when":"[country]=\'2\'","show":["2"]}'),
    'code_here' => fld('t_main'), 's_code' => fld('t_secret'),
];
$two = [41 => ['record_id' => '1', 's_code' => 'X1'], 42 => ['record_id' => '1', 'country' => '1', 'code_here' => 'X1', 'ward' => '3']];
$ev = function () { Project::$events = [41 => 'baseline_arm_1', 42 => 'visit_arm_1']; };
$x = pageRule($BARRED, $dd, $two, 'ward', ['enable-event-instance-refs' => '1'], $ev, 42);
$a = auditOf($BARRED, $dd, $two, 't_main', ['enable-event-instance-refs' => '1'], $ev, 42);
check('B control: the audit checks the rule after the save', 'P11', 'audit', '["ward=3"]', json_encode($a), $a === ['ward=3']);
// js/engine.js QRID_ruleDeferralNotice ends with "It is checked after the record is saved." only when the rule carries deferredChecked
$said = (!empty($x['deferredWhy']) ? 'deferred with a reason; ' : '') . (!empty($x['deferredChecked']) ? 'says it is checked after the save' : 'says it is not checked after saving either');
check('B: the page says the rule is checked after the save', 'P11', 'page', 'says it is checked after the save', $said, !empty($x['deferredChecked']) && $x['deferredWhy'] === $HELD);

// ---- C. A condition that compares the parent with a code it does not have -----------------------
// A code a condition names and the field does not have is a warning under the field, for the
// person who can correct it. The rule stays: the code may still be in saved records.
/* The set-up warnings of one field on t_main, and the rule beside them. */
function warned(array $person, array $dd, array $tags, array $settings = [], array $vars = []) {
    foreach ($tags as $f => $tag) $dd[$f] = fld('t_main', 'dropdown', '101, A | 201, B', $tag);
    $m = module($person, ['1' => [41 => ['record_id' => '1', 'country' => '1']]], $settings);
    REDCap::$dictionary = named($dd);
    if (isset($vars['missing'])) Project::$missing = $vars['missing'];
    return config(html($m, false, '1', 't_main', 41));
}
$tagOf = function ($when, $more = '') { return '@UVCHOICES={"when":"' . $when . '","show":["101"],"blockSave":"hard"' . $more . '}'; };
$kinds = $base + ['yn' => fld('t_main', 'yesno'), 'txt' => fld('t_main'), 'cb' => fld('t_main', 'checkbox', '1, A | 2, B'), 'low' => fld('t_main', 'radio', 'a, Low | b, High')];
foreach (["[country]='9'" => 'a code the parent does not have', "[country]='Cameroon'" => 'the label in place of the code', "[yn]='yes'" => 'a word for a yes/no field',
          "[country]<>'9'" => '<> and an unknown code', "[low]='A' and not ([country]='3')" => 'the slip inside "not"'] as $when => $how) {
    $c = warned($DESIGNER, $kinds, ['region' => $tagOf($when)]);
    $w = isset($c['setupWarnings']['region']) ? $c['setupWarnings']['region'] : [];
    $x = ruleOf($c, 'region');
    check('C: a condition with ' . $how . ' is reported to the designer', 'P3', 'page', 'one warning that names the codes', json_encode($w), count($w) === 1 && strpos($w[0], 'which is not one of its codes (') !== false);
    check('C: ... and the rule stays on', 'P3', 'page', 'the rule', json_encode($x), $x && !isset($x['configError']) && empty($x['deferred']));
}
$c = warned($CLERK, $kinds, ['region' => $tagOf("[country]='9'")]);
check('C: a person who cannot correct it is not told', 'P5', 'page', 'no warning', json_encode(isset($c['setupWarnings']) ? $c['setupWarnings'] : null), !isset($c['setupWarnings']));
foreach (["[country]='1' and [country]<>''" => 'a code, and a blank', "'2'=[country]" => 'the code first', "[country]='01'" => 'a number the rule reads as the code', "[low]='A'" => 'a code in the other case',
          "[txt]='Cameroon'" => 'a text field', "[cb(2)]='1'" => 'a checkbox box', "[country]>'0'" => 'an order'] as $when => $how) {
    $c = warned($DESIGNER, $kinds, ['region' => $tagOf($when)]);
    check('C control: no warning for ' . $how, 'P3', 'page', 'no warning', json_encode(isset($c['setupWarnings']) ? $c['setupWarnings'] : null), !isset($c['setupWarnings']) && ruleOf($c, 'region') && !isset(ruleOf($c, 'region')['configError']));
}
$c = warned($DESIGNER, $kinds, ['region' => $tagOf("[low]='A'", ',"caseSensitive":true')]);
check('C: the other case is no code for a caseSensitive rule', 'P3', 'page', 'one warning', json_encode(isset($c['setupWarnings']) ? $c['setupWarnings'] : null), count(isset($c['setupWarnings']['region']) ? $c['setupWarnings']['region'] : []) === 1);
$many = []; for ($i = 11; $i <= 18; $i++) $many[] = $tagOf("[country]='$i'");
$c = warned($DESIGNER, $kinds, ['region' => implode(' ', $many)]);
check('C: eight wrong branches give five warnings and a count', 'P3', 'page', '6 lines', json_encode(isset($c['setupWarnings']['region']) ? $c['setupWarnings']['region'] : null), isset($c['setupWarnings']['region'][5]) && count($c['setupWarnings']['region']) === 6 && $c['setupWarnings']['region'][5] === 'And 3 more like these.');

// ---- D. Identical tags on fields of two forms -----------------------------------------------------
// The parent's form is saved: each field that reads the parent is judged again.
$tag = '@UVCHOICES={"when":"[country]=\'1\'","show":["1"]}';
foreach (['identical' => $tag, 'with another message' => '@UVCHOICES={"when":"[country]=\'1\'","show":["1"],"message":"Other words"}'] as $how => $other) {
    $a = auditOf($CLERK, $base + ['a_main' => fld('t_main', 'dropdown', '1, A | 2, B', $tag), 'a_other' => fld('t_other', 'dropdown', '1, A | 2, B', $other)],
        ['country' => '1', 'a_main' => '1', 'a_other' => '2'], 't_main');
    check('D' . ($how === 'identical' ? '' : ' control') . ': the parent is saved, the tag on the other form is ' . $how, 'P5', 'audit', '["a_other=2"]', json_encode($a), $a === ['a_other=2']);
}

$dd = $base + ['a_main' => fld('t_main', 'dropdown', '1, A | 2, B', $tag), 'a_other' => fld('t_other', 'dropdown', '1, A | 2, B', $tag)];
$a = auditOf($CLERK, $dd, ['country' => '1', 'a_main' => '2', 'a_other' => '2'], 't_main');
sort($a);
check('D: both fields are wrong: each is logged once', 'P5', 'audit', '["a_main=2","a_other=2"]', json_encode($a), $a === ['a_main=2', 'a_other=2']);
$a = auditOf($CLERK, $dd, ['country' => '1', 'a_main' => '2', 'a_other' => '2'], 't_other');
check('D control: a save of the other form judges its own field only', 'P5', 'audit', '["a_other=2"]', json_encode($a), $a === ['a_other=2']);

// ---- E. A code with a decimal, written without quotes ------------------------------------------------
// [1.10] is read as the number 1.1, which is another code of the same field.
$x = pageRule($DESIGNER, $base + ['step' => fld('t_main', 'dropdown', '1.1, Visit 1.1 | 1.10, Visit 1.10 | 2, Two', '@UVCHOICES={"when":"[country]=\'1\'","show":[1.10]}')], ['country' => '1'], 'step');
$got = isset($x['configError']) ? 'a set-up message' : json_encode(isset($x['choicesShow']) ? $x['choicesShow'] : null);
check('E: "show":[1.10] offers 1.10 or is refused, never 1.1', 'P3', 'page', '["1.10"] or a set-up message', $got, $got === '["1.10"]' || $got === 'a set-up message');

foreach (['1.10, Visit 1.10 | 2, Two' => ['1.10'], '1.5, One and a half | 2, Two' => ['1.5']] as $enum => $want) {
    $n0 = $want[0];
    $x = pageRule($DESIGNER, $base + ['step' => fld('t_main', 'dropdown', $enum, '@UVCHOICES={"when":"[country]=\'1\'","show":[' . $n0 . ']}')], ['country' => '1'], 'step');
    check('E: "show":[' . $n0 . '] with one such code offers it as the field writes it', 'P3', 'page', json_encode($want), json_encode(isset($x['choicesShow']) ? $x['choicesShow'] : $x), isset($x['choicesShow']) && $x['choicesShow'] === $want && !isset($x['choicesNumbers']));
}
$x = pageRule($DESIGNER, $base + ['step' => fld('t_main', 'dropdown', '1.1, Visit 1.1 | 1.10, Visit 1.10 | 2, Two', '@UVCHOICES={"when":"[country]=\'1\'","show":["1.10"]}')], ['country' => '1'], 'step');
check('E control: the code in quotes is that code', 'P3', 'page', '["1.10"]', json_encode(isset($x['choicesShow']) ? $x['choicesShow'] : $x), isset($x['choicesShow']) && $x['choicesShow'] === ['1.10']);

// ---- F. The condition text next to its answer, for a person without rights -----------------------------
// README.md: "A comparison of such a field with a fixed value reaches the page as its answer only, true or false".
$x = pageRule($BARRED, $base + ['ward' => fld('t_main', 'radio', '1, A | 2, B', '@UVCHOICES={"when":"[s_status]=\'1\'","show":["1"]}'), 's_status' => fld('t_secret', 'radio', '1, Positive | 2, Negative')],
    ['ward' => '2', 's_status' => '1'], 'ward');
$ast = json_encode(isset($x['whenAst']) ? $x['whenAst'] : null); $when = isset($x['when']) ? $x['when'] : '';
check('F: the page does not pair the answer with the condition it answers', 'P11', 'page', 'the answer alone', $ast . ' beside ' . $when, !($ast === '["const",true]' && strpos($when, 's_status') !== false));

$DDF = $base + ['ward' => fld('t_main', 'radio', '1, A | 2, B', '@UVCHOICES={"when":"[s_code]=\'A\' or [s_code]=[country]","show":["1"]}'), 's_code' => fld('t_secret')];
$seen = [];
foreach (['A', 'B', '1', ''] as $v) $seen[] = json_encode(pageRule($BARRED, $DDF, ['country' => '1', 'ward' => '2', 's_code' => $v], 'ward'));
check('F: a rule that is off for this person sends the same page whatever the hidden answer is', 'P11', 'page', 'one shape', implode(' | ', array_unique($seen)), count(array_unique($seen)) === 1 && strpos($seen[0], 's_code]') === false);
$x = pageRule($CLERK, $base + ['ward' => fld('t_main', 'radio', '1, A | 2, B', '@UVCHOICES={"when":"[s_status]=\'1\'","show":["1"]}'), 's_status' => fld('t_secret', 'radio', '1, Positive | 2, Negative')], ['ward' => '2', 's_status' => '1'], 'ward');
check('F control: a person with the form gets the condition as written', 'P5', 'page', "[s_status]='1'", $x['when'], $x['when'] === "[s_status]='1'");

// ---- I. A ticked box whose code is a project Missing Data Code (CHOICES-8) -----------------------------------
$miss = function () { Project::$missing = "9, Unknown"; };
$dd = $base + ['a' => fld('t_main', 'checkbox', '1, A | 3, B | 9, Unknown', '@UVCHOICES={"when":"[country]=\'1\'","show":["1"]}')];
$a = auditOf($CLERK, $dd, ['country' => '1', 'a' => ['1' => '0', '3' => '0', '9' => '1']], 't_main', [], $miss);
check('I: the box with the Missing Data Code is no hidden choice', 'P5', 'audit', '[]', json_encode($a), $a === []);
$a = auditOf($CLERK, $dd, ['country' => '1', 'a' => ['1' => '0', '3' => '1', '9' => '1']], 't_main', [], $miss);
check('I: another hidden box beside it is', 'P5', 'audit', '["a=3"]', json_encode($a), $a === ['a=3']);

// ---- M. REDCap's @SHOWCHOICE takes choices away as @HIDECHOICE does (CHOICES-14) -------------------------------
foreach ([['@SHOWCHOICE="1,2"', '"show":["3"]', true], ['@SHOWCHOICE="1,2"', '"hide":["1","2"]', true], ['@SHOWCHOICE="1,2"', '"show":["1"]', false], ['@SHOWCHOICE="1,2"', '"hide":["1"]', false],
          ['@SHOWCHOICE="7"', '"show":["3"]', false], ['@SHOWCHOICE="1,2" @HIDECHOICE="1"', '"show":["1"]', true], ['@HIDECHOICE="3"', '"show":["3"]', true], ['@HIDECHOICE="3"', '"hide":["1","2"]', true]] as list($static, $list, $refused)) {
    $x = pageRule($DESIGNER, $base + ['w' => fld('t_main', 'dropdown', '1, A | 2, B | 3, C', $static . ' @UVCHOICES={"when":"[country]=\'1\'",' . $list . '}')], ['country' => '1'], 'w');
    $e = isset($x['configError']) ? $x['configError'] : '';
    check('M: ' . $static . ' with ' . $list . ($refused ? ' leaves nothing and is refused' : ' leaves a choice'), 'P3', 'page', $refused ? 'a set-up message' : 'no message', $e, $refused ? strpos($e, 'could never be answered') !== false : $e === '');
}

// ---- N. One message for the same mistake twice, and a hint that fits a missing comma (CHOICES-15) ---------------
$errs = function ($ann) use ($DESIGNER, $base) {
    $m = module($DESIGNER, ['1' => [41 => ['record_id' => '1']]]); REDCap::$dictionary = named($base + ['w' => fld('t_main', 'dropdown', '1, A | 2, B', $ann)]);
    $out = []; foreach (config(html($m, false, '1', 't_main', 41))['rules'] as $r) if (!empty($r['configError'])) $out[] = $r['configError'];
    return $out;
};
$e = $errs('@IF([country]="1", @UVCHOICES={"show":["1"]}, @UVCHOICES={"show":["2"]})');
check('N: both halves of an @IF give one message', 'P3', 'page', '1', count($e) . ': ' . implode(' | ', $e), count($e) === 1 && strpos($e[0], '@IF') !== false);
$e = $errs('@UVCHOICES={"show":["1"],}');
check('N: a comma too many is named as a possible cause', 'P3', 'page', 'commas and braces', implode(' | ', $e), count($e) === 1 && strpos($e[0], 'check the commas and braces') !== false);

echo "rights_choices_findings_php: $n checks, $fail failure(s)\n";
exit($fail ? 1 : 0);
