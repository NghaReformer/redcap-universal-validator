<?php
/**
 * rights_assert_oracle_php.php - ASSERT-1: can a person read a saved value of a form
 * they may not open, from the yes/no answers of a rule that compares it with a value
 * they may change? Searches 0..1023 by halves, one save and one page view per step,
 * reading only what the page shows. The rule sits on a form that holds neither field.
 * A comparison with a fixed value (ASSERT-2) is in tests/hidden_answers_php.php.
 *
 *   php tests/rights_assert_oracle_php.php [-v]
 */
if (PHP_SAPI !== 'cli') {
    // A test or a tool, never a page: answer a web request with 404 and stop.
    http_response_code(404);
    exit;
}
require __DIR__ . '/rights_assert_support.php';
REDCap::$admins = ['admin']; REDCap::$designers = ['designer'];
$v = in_array('-v', $argv, true);
$SECRET = 437;
$clerk = ra_person(['visit' => '130', 'mine' => '130', 'barred' => '128', 'enrol' => '130']);
$J = function (array $r) { return '@UVASSERT=' . json_encode($r); };
$base = ['guess' => ['mine', '', 'integer'], 'secret' => ['barred', '', 'integer']];
/** What the person reads on the page: 'bad' (a message), 'ok' (the passed line), 'nothing'. */
$shown = function (array $p, $value) {
    $f = ra_dom($p['cfg'], [['h', $value]])[0]['fields']['h'] ?? null;
    if ($f === null) return 'nothing';       // no rule was sent
    if ($f['invalid'] === 'true') return 'bad';
    return strpos((string) $f['msg'], 'OK') !== false ? 'ok' : 'nothing';
};
$search = function (callable $page) use ($SECRET) {
    $lo = 0; $hi = 1023; $views = 0; $answers = [];
    while ($lo < $hi) {                      // the smallest guess that the rule accepts as >= the secret
        $mid = intdiv($lo + $hi, 2); $views++;
        $a = $answers[] = $page($mid);
        if ($a === 'ok') $hi = $mid; elseif ($a === 'bad') $lo = $mid + 1; else return [null, $views];
    }
    // one answer whatever was saved tells nothing, and the search ends at an edge
    return count(array_unique($answers)) === 1 ? [null, $views] : [$lo, $views];
};
$cases = [];
$cases['"assert", clerk who may not open the form'] = ['P11', 'page', function ($g) use ($base, $J, $clerk, $shown, $SECRET) {
    $m = ra_mod(ra_dict($base + ['h' => ['visit', $J(['assert' => '[guess]>=[secret]', 'message' => 'M'])]]),
        ['1' => [351 => ['record_id' => '1', 'guess' => (string) $g, 'secret' => (string) $SECRET, 'h' => 'x']]], 'clerk', $clerk);
    return $shown(ra_page($m, 'visit'), 'x');
}];
$cases['"when" in front of a rule on this form, clerk who may not open the form'] = ['P11', 'page', function ($g) use ($base, $J, $clerk, $shown, $SECRET) {
    $m = ra_mod(ra_dict($base + ['h' => ['visit', $J(['assert' => "[h]='y'", 'when' => '[guess]<[secret]', 'message' => 'M'])]]),
        ['1' => [351 => ['record_id' => '1', 'guess' => (string) $g, 'secret' => (string) $SECRET, 'h' => 'x']]], 'clerk', $clerk);
    $a = $shown(ra_page($m, 'visit'), 'x');
    return $a === 'bad' ? 'bad' : 'ok';      // the rule is off: guess >= secret
}];
$cases['survey respondent, both fields on other instruments'] = ['P16', 'survey', function ($g) use ($base, $J, $shown, $SECRET) {
    $m = ra_mod(ra_dict($base + ['h' => ['visit', $J(['assert' => '[guess]>=[secret]', 'message' => 'M'])]]),
        ['1' => [351 => ['record_id' => '1', 'guess' => (string) $g, 'secret' => (string) $SECRET, 'h' => 'x']]], null, null);
    return $shown(ra_page($m, 'visit', '1', 'survey'), 'x');
}];
// the same over events: the guess is at the first event on a form the person may edit
$cases['"assert" over events, clerk who may not open the form'] = ['P11', 'page', function ($g) use ($base, $J, $clerk, $shown, $SECRET) {
    REDCap::$events = [351 => 'enrol_arm_1', 352 => 'follow_arm_1']; REDCap::$eventMappings = [];
    foreach ([351, 352] as $e) foreach (['enrol', 'mine', 'barred', 'visit'] as $f) REDCap::$eventMappings[] = ['event_id' => $e, 'form' => $f];
    $GLOBALS['Proj'] = (object) ['project_id' => RA_PID, 'longitudinal' => true, 'project' => ['missing_data_codes' => ''],
        'eventInfo' => [351 => ['unique_event_name' => 'enrol_arm_1', 'arm_num' => 1], 352 => ['unique_event_name' => 'follow_arm_1', 'arm_num' => 1]],
        'eventsForms' => [351 => ['enrol', 'mine', 'barred', 'visit'], 352 => ['enrol', 'mine', 'barred', 'visit']]];
    $m = ra_mod(ra_dict($base + ['h' => ['visit', $J(['assert' => '[enrol_arm_1][guess]>=[enrol_arm_1][secret]', 'message' => 'M'])]]),
        ['1' => [351 => ['record_id' => '1', 'guess' => (string) $g, 'secret' => (string) $SECRET], 352 => ['record_id' => '1', 'h' => 'x']]], 'clerk', $clerk, ['enable-event-instance-refs' => true]);
    return $shown(ra_page($m, 'visit', '1', 'form', 352), 'x');
}];
// the same question asked in other ways
$one = function ($tag, $who = 'form', $person = null, array $settings = [], $field = 'h') use ($base, $shown, $SECRET, $clerk) {
    return function ($g) use ($tag, $who, $person, $settings, $base, $shown, $SECRET, $clerk) {
        $m = ra_mod(ra_dict($base + ['h' => ['visit', $tag]]), ['1' => [351 => ['record_id' => '1', 'guess' => (string) $g, 'secret' => (string) $SECRET, 'h' => 'x']]],
            $who === 'survey' ? null : 'clerk', $who === 'survey' ? null : ($person ?? $clerk), $settings);
        return $shown(ra_page($m, 'visit', '1', $who), 'x');
    };
};
$cases['turned round under "not"'] = ['P11', 'page', $one($J(['assert' => 'not([secret]>[guess])', 'message' => 'M']))];
$cases['beside a comparison that holds'] = ['P11', 'page', $one($J(['assert' => "[h]='x' and [guess]>=[secret]", 'message' => 'M']))];
$cases['in arithmetic'] = ['P11', 'page', $one($J(['assert' => '[guess]-[secret]>=0', 'message' => 'M']), 'form', null, ['enable-condition-arithmetic' => true])];
$cases['in the condition of a branch'] = ['P11', 'page', $one($J(['assert' => "[h]='y'", 'when' => '[guess]<[secret]', 'message' => 'M']) . ' ' . $J(['assert' => "[h]='x'", 'message' => 'M2']))];
$cases['the person may only read the other form'] = ['P9', 'page', $one($J(['assert' => '[guess]>=[secret]', 'message' => 'M']), 'form', ra_person(['visit' => '130', 'mine' => '129', 'barred' => '128', 'enrol' => '130']))];
$cases['rights that cannot be read'] = ['P15', 'page', $one($J(['assert' => '[guess]>=[secret]', 'message' => 'M']), 'form', ['design' => '0'])];
$cases['rights that name no form at all'] = ['P12', 'page', $one($J(['assert' => '[guess]>=[secret]', 'message' => 'M']), 'form', ra_person([]))];
// two entries of one form, on a survey: the respondent may have filled in the first only
$two = function ($ctx, $user, $person, $assert, array $more = [], array $settings = []) use ($J, $shown, $SECRET) {
    return function ($g) use ($ctx, $user, $person, $assert, $more, $settings, $J, $shown, $SECRET) {
        REDCap::$events = [351 => 'enrol_arm_1', 352 => 'follow_arm_1', 353 => 'end_arm_1']; REDCap::$eventMappings = []; $ef = [];
        foreach ([351, 352, 353] as $e) foreach (['enrol', 'mine', 'barred', 'visit'] as $f) { REDCap::$eventMappings[] = ['event_id' => $e, 'form' => $f]; $ef[$e][] = $f; }
        $GLOBALS['Proj'] = (object) ['project_id' => RA_PID, 'longitudinal' => true, 'project' => ['missing_data_codes' => ''],
            'eventInfo' => array_map(function ($n) { return ['unique_event_name' => $n, 'arm_num' => 1]; }, REDCap::$events), 'eventsForms' => $ef];
        $m = ra_mod(ra_dict(['guess' => ['mine', '', 'integer'], 'secret' => ['barred', '', 'integer'], 'key' => ['barred'], 'h' => ['visit', $J(['assert' => $assert, 'message' => 'M'] + $more)]]),
            ['1' => [351 => ['record_id' => '1', 'guess' => (string) $g, 'secret' => '0', 'key' => (string) $SECRET], 352 => ['record_id' => '1', 'guess' => (string) $SECRET, 'secret' => (string) $SECRET, 'key' => (string) $SECRET], 353 => ['record_id' => '1', 'h' => 'x']]],
            $user, $person, $settings + ['enable-event-instance-refs' => true]);
        return $shown(ra_page($m, 'visit', '1', $ctx, 353), 'x');
    };
};
$cases['two events of one form, on a survey'] = ['P16', 'survey', $two('survey', null, null, '[enrol_arm_1][guess]>=[follow_arm_1][guess]')];
$cases['over two events, under "not"'] = ['P11', 'page', $two('form', 'clerk', $clerk, 'not([enrol_arm_1][guess]<[follow_arm_1][secret])')];
$cases['over two events, rights that name no form at all'] = ['P12', 'page', $two('form', 'clerk', ra_person([]), '[enrol_arm_1][guess]>=[follow_arm_1][secret]')];
$cases['through a named reference'] = ['P11', 'page', $two('form', 'clerk', $clerk, '[enrol_arm_1][guess]>={s}', ['references' => ['s' => ['field' => 'secret', 'event' => 'follow_arm_1']]])];
$cases['through the largest value of the barred form'] = ['P11', 'page', $two('form', 'clerk', $clerk, '[enrol_arm_1][guess]>={s}', ['references' => ['s' => ['field' => 'secret', 'events' => ['follow_arm_1'], 'aggregate' => 'maximum']]])];
// a field the project shares (setting shared-reference-fields) lends its answer to a survey for a fixed value alone
$cases['a shared field of another form, on a survey'] = ['P16', 'survey', $one($J(['assert' => '[guess]>=[secret]', 'message' => 'M']), 'survey', null, ['shared-reference-fields' => 'secret'])];
$cases['two shared fields of two other forms, on a survey'] = ['P16', 'survey', $one($J(['assert' => '[guess]>=[secret]', 'message' => 'M']), 'survey', null, ['shared-reference-fields' => 'secret guess'])];
$cases['a shared field against what is typed, on a survey'] = ['P16', 'survey', function ($g) use ($base, $J, $shown, $SECRET) {
    $m = ra_mod(ra_dict($base + ['h' => ['visit', $J(['assert' => '[h]>=[secret]', 'message' => 'M']), 'integer']]),
        ['1' => [351 => ['record_id' => '1', 'secret' => (string) $SECRET, 'h' => (string) $g]]], null, null, ['shared-reference-fields' => 'secret']);
    return $shown(ra_page($m, 'visit', '1', 'survey'), (string) $g);
}];
$cases['two events of a shared field, on a survey'] = ['P16', 'survey', $two('survey', null, null, '[enrol_arm_1][guess]>=[follow_arm_1][guess]', [], ['shared-reference-fields' => 'guess'])];
$refs = function ($assert, array $references) use ($two) { return $two('survey', null, null, $assert, ['references' => $references], ['shared-reference-fields' => 'guess']); };
$cases['two events of a shared field, one of them named, on a survey'] = ['P16', 'survey', $refs('[enrol_arm_1][guess]>={s}', ['s' => ['field' => 'guess', 'event' => 'follow_arm_1']])];
$typed = function ($g) use ($J, $shown, $SECRET, $two) {
    $two('survey', null, null, "[h]='x'")($g);   // the events
    $m = ra_mod(ra_dict(['secret' => ['barred', '', 'integer'], 'h' => ['visit', $J(['assert' => '[h]>=[enrol_arm_1][secret]', 'message' => 'M']), 'integer']]),
        ['1' => [351 => ['record_id' => '1', 'secret' => (string) $SECRET], 353 => ['record_id' => '1', 'h' => (string) $g]]], null, null, ['enable-event-instance-refs' => true, 'shared-reference-fields' => 'secret']);
    return $shown(ra_page($m, 'visit', '1', 'survey', 353), (string) $g);
};
$cases['a shared field of another event against what is typed, on a survey'] = ['P16', 'survey', $typed];
$byKey = function ($g) use ($J, $shown, $clerk) {
    // the saved key is 437: a guess that equals it finds the row, any other finds none
    REDCap::$events = [351 => 'enrol_arm_1', 352 => 'follow_arm_1']; REDCap::$eventMappings = []; $ef = [];
    foreach ([351, 352] as $e) foreach (['enrol', 'mine', 'barred', 'visit'] as $f) { REDCap::$eventMappings[] = ['event_id' => $e, 'form' => $f]; $ef[$e][] = $f; }
    $GLOBALS['Proj'] = (object) ['project_id' => RA_PID, 'longitudinal' => true, 'project' => ['missing_data_codes' => ''],
        'eventInfo' => array_map(function ($n) { return ['unique_event_name' => $n, 'arm_num' => 1]; }, REDCap::$events), 'eventsForms' => $ef];
    $m = ra_mod(ra_dict(['guess' => ['mine', '', 'integer'], 'key' => ['barred', '', 'integer'], 'res' => ['barred'], 'h' => ['visit', $J(['assert' => "{r}='1'", 'message' => 'M',
        'references' => ['r' => ['field' => 'res', 'event' => 'enrol_arm_1', 'match' => ['key' => '[guess]']]]])]]),
        ['1' => [351 => ['record_id' => '1', 'key' => '437', 'res' => '1'], 352 => ['record_id' => '1', 'guess' => (string) $g, 'h' => 'x']]], 'clerk', $clerk, ['enable-event-instance-refs' => true, 'shared-reference-fields' => 'res']);
    return $shown(ra_page($m, 'visit', '1', 'form', 352), 'x');
};
foreach ($cases as $name => list($P, $surface, $page)) {
    list($found, $views) = $search($page);
    if ($v) echo str_pad($name, 72), $found === null ? ' nothing to read' : " read $found", " after $views page view(s)\n";
    ra_check("$name: the saved value cannot be worked out", $P, $surface, 'not found', $found === null ? 'not found' : ($found === $SECRET ? "read $found in $views page views" : "read $found, wrong"), 'tests/rights_assert_oracle_php.php');
}
// Where no answer is given the page never says "OK": the rule is left to the save, not passed.
foreach (['on one form' => $one($J(['assert' => '[guess]>=[secret]', 'message' => 'M'])),
    'over events' => $two('form', 'clerk', $clerk, '[enrol_arm_1][guess]>=[follow_arm_1][secret]')] as $n => $page) {
    ra_check("$n: the page says neither OK nor the message", 'P11', 'page', ['nothing', 'nothing'], [$page(436), $page(437)]);
}

// What must go on working: a verdict where nothing is given away.
$all = ra_person(['visit' => '130', 'mine' => '130', 'barred' => '130', 'enrol' => '130']);
$say = function (callable $page) { return [$page(436), $page(437)]; };
ra_check('control: a person who may open both forms gets the verdict', 'P5', 'page', ['bad', 'ok'], $say($one($J(['assert' => '[guess]>=[secret]', 'message' => 'M']), 'form', $all)), $O = 'tests/rights_assert_oracle_php.php');
ra_check('control: through the largest value, a person who may open both forms gets the verdict', 'P5', 'page', ['bad', 'ok'], $say($two('form', 'clerk', $all, '[enrol_arm_1][guess]>={s}', ['references' => ['s' => ['field' => 'secret', 'events' => ['follow_arm_1'], 'aggregate' => 'maximum']]])), $O);
ra_check('control: over events, a person who may open both forms gets the verdict', 'P5', 'page', ['bad', 'ok'], $say($two('form', 'clerk', $all, '[enrol_arm_1][guess]>=[follow_arm_1][secret]')), $O);
ra_check('control: through a named reference, a person who may open both forms gets the verdict', 'P5', 'page', ['bad', 'ok'], $say($two('form', 'clerk', $all, '[enrol_arm_1][guess]>={s}', ['references' => ['s' => ['field' => 'secret', 'event' => 'follow_arm_1']]])), $O);
$shared = ['shared-reference-fields' => 'guess, secret'];
ra_check('control: a fixed value against another event is answered on a survey once the field is shared', 'P16', 'survey', ['bad', 'ok'], $say($two('survey', null, null, "[enrol_arm_1][guess]>='437'", [], $shared)), $O);
ra_check('a fixed value against another event: no answer on a survey while the field is not shared', 'P16', 'survey', ['nothing', 'nothing'], $say($two('survey', null, null, "[enrol_arm_1][guess]>='437'")), $O);
ra_check('control: two entries that are each compared with a fixed value, and not with each other, are answered on a survey once both are shared', 'P16', 'survey', ['bad', 'ok'],
    $say($two('survey', null, null, "[enrol_arm_1][guess]>='437' and [follow_arm_1][secret]>='1'", [], $shared)), $O);
ra_check('two entries, one of a form the clerk may not open: no answer, also for the other', 'P11', 'page', ['nothing', 'nothing'],
    $say($two('form', 'clerk', $clerk, "[enrol_arm_1][guess]>='437' and [follow_arm_1][secret]>='1'")), $O);
ra_check('control: a clerk who may not open the form gets the verdict over events once the field is shared', 'P11', 'page', ['bad', 'ok'],
    $say($two('form', 'clerk', $clerk, '[enrol_arm_1][guess]>=[follow_arm_1][secret]', [], ['shared-reference-fields' => 'secret'])), $O);
// a row found by the person's own value, and a number of days counted from their own date
$found = function (array $refs, $assert, $person, array $mine) use ($J, $shown) {
    REDCap::$events = [351 => 'enrol_arm_1', 352 => 'follow_arm_1', 353 => 'end_arm_1']; REDCap::$eventMappings = []; $ef = [];
    foreach ([351, 352, 353] as $e) foreach (['enrol', 'mine', 'barred', 'visit'] as $f) { REDCap::$eventMappings[] = ['event_id' => $e, 'form' => $f]; $ef[$e][] = $f; }
    $GLOBALS['Proj'] = (object) ['project_id' => RA_PID, 'longitudinal' => true, 'project' => ['missing_data_codes' => ''],
        'eventInfo' => array_map(function ($n) { return ['unique_event_name' => $n, 'arm_num' => 1]; }, REDCap::$events), 'eventsForms' => $ef];
    $m = ra_mod(ra_dict(['guess' => ['mine'], 'd_mine' => ['mine', '', 'date_ymd'], 'key' => ['barred'], 'res' => ['barred', '', 'integer'], 'd_barred' => ['barred', '', 'date_ymd'], 'h' => ['visit', $J(['assert' => $assert, 'message' => 'M', 'references' => $refs])]]),
        ['1' => [351 => ['record_id' => '1'], 352 => ['record_id' => '1', 'key' => 'K437', 'res' => '9', 'd_barred' => '2026-03-01'], 353 => ['record_id' => '1', 'h' => 'x'] + $mine]], 'clerk', $person, ['enable-event-instance-refs' => true]);
    return $shown(ra_page($m, 'visit', '1', 'form', 353), 'x');
};
$match = ['r' => ['field' => 'res', 'event' => 'follow_arm_1', 'match' => ['key' => '[guess]']]];
$days = ['d' => ['field' => 'd_barred', 'event' => 'follow_arm_1', 'type' => 'date', 'elapsedFrom' => '[d_mine]', 'unit' => 'days']];
ra_check('a row found by the value the clerk saved: the answer does not tell a right key from a wrong one', 'P11', 'page', 1,
    count(array_unique([$found($match, "{r}='1'", $clerk, ['guess' => 'K1']), $found($match, "{r}='1'", $clerk, ['guess' => 'K437'])])), $O);
ra_check('a shared field of another event against what is typed, on a survey: the page says neither OK nor the message', 'P16', 'survey', ['nothing', 'nothing'], [$typed(436), $typed(437)], $O);
// the same within one event, and in the source of the page: a value saved on this page is the respondent's guess too
$source = function ($g) use ($base, $J, $SECRET) {
    $m = ra_mod(ra_dict($base + ['h' => ['visit', $J(['assert' => '[h]>=[secret]', 'message' => 'M']), 'integer']]),
        ['1' => [351 => ['record_id' => '1', 'secret' => (string) $SECRET, 'h' => (string) $g]]], null, null, ['shared-reference-fields' => 'secret']);
    return json_encode(ra_page($m, 'visit', '1', 'survey')['cfg']['rules']);
};
ra_check('a shared field against the value saved on this page, on a survey: the source is the same whatever was saved', 'P16', 'survey', true, $source(436) === $source(437), $O);
ra_check('a shared field found by a key that is not shared: the answer does not tell a right key from a wrong one', 'P11', 'page', 1, count(array_unique([$byKey(436), $byKey(437), $byKey(438)])), $O);
// a respondent who filled in the first of two entries of a shared date: the days between them would give the second away
$between = function ($mine) use ($J, $shown, $two) {
    $two('survey', null, null, "[h]='x'")(0);   // the events
    $m = ra_mod(ra_dict(['d_mine' => ['mine', '', 'date_ymd'], 'h' => ['visit', $J(['assert' => '{d}>=0', 'message' => 'M', 'references' => ['d' => ['field' => 'd_mine', 'event' => 'follow_arm_1', 'type' => 'date', 'elapsedFrom' => '[enrol_arm_1][d_mine]', 'unit' => 'days']]])]]),
        ['1' => [351 => ['record_id' => '1', 'd_mine' => $mine], 352 => ['record_id' => '1', 'd_mine' => '2026-03-01'], 353 => ['record_id' => '1', 'h' => 'x']]], null, null, ['enable-event-instance-refs' => true, 'shared-reference-fields' => 'd_mine']);
    return $shown(ra_page($m, 'visit', '1', 'survey', 353), 'x');
};
ra_check('days between two events of a shared date, on a survey: the answer does not follow the first', 'P16', 'survey', 1, count(array_unique([$between('2026-02-28'), $between('2026-03-02')])), $O);
ra_check('days counted from the date the clerk saved: the answer does not follow that date', 'P11', 'page', 1,
    count(array_unique([$found($days, '{d}>=0', $clerk, ['d_mine' => '2026-02-28']), $found($days, '{d}>=0', $clerk, ['d_mine' => '2026-03-02'])])), $O);
ra_check('control: with rights to every form both are answered', 'P5', 'page', [true, ['ok', 'bad']],
    [$found($match, "{r}='1'", $all, ['guess' => 'K437']) === 'bad', [$found($days, '{d}>=0', $all, ['d_mine' => '2026-02-28']), $found($days, '{d}>=0', $all, ['d_mine' => '2026-03-02'])]], $O);
$pair = function ($ctx, $user, $rights, array $settings = []) use ($J, $shown) {
    return function ($g) use ($ctx, $user, $rights, $settings, $J, $shown) {
        $m = ra_mod(ra_dict(['lo' => ['mine', '', 'integer'], 'hi' => ['mine', '', 'integer'], 'h' => ['visit', $J(['assert' => '[hi]>=[lo]', 'message' => 'M'])]]),
            ['1' => [351 => ['record_id' => '1', 'lo' => '437', 'hi' => (string) $g, 'h' => 'x']]], $user, $rights, $settings);
        return $shown(ra_page($m, 'visit', '1', $ctx), 'x');
    };
};
ra_check('two fields of one other form: no answer on a survey', 'P16', 'survey', ['nothing', 'nothing'], $say($pair('survey', null, null)), $O);
ra_check('control: two fields of one other form give a survey its verdict once both are shared (who may change the one reads the other)', 'P16', 'survey', ['bad', 'ok'], $say($pair('survey', null, null, ['shared-reference-fields' => 'lo,hi'])), $O);
ra_check('two fields of one other form, one of them shared: no answer on a survey', 'P16', 'survey', ['nothing', 'nothing'], $say($pair('survey', null, null, ['shared-reference-fields' => 'lo'])), $O);
ra_check('control: the audit still finds the broken rule', 'P11', 'audit', [['h'], []], array_map(function ($g) use ($base, $J, $clerk, $SECRET) {
    $m = ra_mod(ra_dict($base + ['h' => ['visit', $J(['assert' => '[guess]>=[secret]', 'message' => 'M'])]]), ['1' => [351 => ['record_id' => '1', 'guess' => $g, 'secret' => (string) $SECRET, 'h' => 'x']]], 'clerk', $clerk);
    list($i) = ra_save($m, 'visit'); return ra_fields($i);
}, ['436', '437']), $O);
ra_done('rights_assert_oracle_php');
