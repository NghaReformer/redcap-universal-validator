<?php
/**
 * hidden_answers_php.php - ASSERT-2: whether a rule on a field holds is an answer about
 * that field, so a person who may not open its form must not get it from the page, for
 * any tag. The browser gets one and the same page whatever the hidden field holds, the
 * live lookups give one and the same answer, and no note after a save tells. The person
 * reads that the rule is checked after the save, and there it is checked.
 *
 * Each tag is tried alone and as two rules chosen by "when", on a data-entry form and on
 * a survey, for a field of another form and of another event. The controls show that the
 * same pages do differ for a person who may open the form, on the form itself, on the
 * other pages of the survey, and for a field the project shares (project setting
 * shared-reference-fields).
 *
 *   php tests/hidden_answers_php.php
 */
if (PHP_SAPI !== 'cli') {
    // A test or a tool, never a page: answer a web request with 404 and stop.
    http_response_code(404);
    exit;
}
require __DIR__ . '/rights_assert_support.php';
REDCap::$admins = ['admin']; REDCap::$designers = ['designer'];
@session_start();

$T = function ($name, array $r) { return '@UV' . $name . '=' . json_encode($r); };
$lv = function ($l, $visit = '130') { return ['visit' => $visit, 'hidden' => $l, 'open' => '130', 'enrol' => '130']; };
$barred = ra_person($lv('128'));
$full = ra_person($lv('130'));
$none = ['P16', null, null];
$SECRETS = ['1', '2', ''];                      // what the hidden field may hold: the answer is yes, no, no
const SHARED = ['shared-reference-fields' => 'arm'];

/*
 * One rule of every tag that takes a "when", on the field h of the form "visit": tag without "UV" => [options,
 * the options of a second rule without "when" (null: other words), validation, field type, choices, the value in h].
 * The value breaks both rules.
 */
$TAGS = [
    'ALIDATE' => [['algorithm' => 'damm', 'blockSave' => 'hard'], ['algorithm' => 'verhoeff', 'blockSave' => 'hard'], '', 'text', '', 'x-x'],
    'ASSERT' => [['assert' => "[h]='y'", 'message' => 'Say y', 'blockSave' => 'hard'], ['assert' => "[h]='z'", 'message' => 'Say z', 'blockSave' => 'hard'], '', 'text', '', 'x'],
    'REQUIRED' => [['message' => 'Needed', 'blockSave' => 'hard'], null, '', 'text', '', ''],
    'UNIQUE' => [['message' => 'Taken', 'blockSave' => 'hard'], ['message' => 'Taken by two', 'max' => 2, 'blockSave' => 'hard'], '', 'text', '', 'DUP'],
    'CHOICES' => [['show' => ['1'], 'blockSave' => 'hard'], ['show' => ['2'], 'blockSave' => 'hard'], '', 'radio', '1, One | 2, Two | 3, Three', '3'],
    'WINDOW' => [['from' => '[d_visit]', 'window' => [0, 7], 'blockSave' => 'hard'], ['from' => '[d_visit]', 'window' => [0, 14], 'blockSave' => 'hard'], 'date_ymd', 'text', '', '2026-05-01'],
    'EXISTS' => [['in' => '[code]', 'message' => 'Unknown', 'blockSave' => 'hard'], ['in' => '[code2]', 'message' => 'Unknown 2', 'blockSave' => 'hard'], '', 'text', '', 'NOWHERE'],
    'RANGE' => [['hard' => [10, 20]], ['hard' => [30, 40]], 'integer', 'text', '', '99'],
    'DELTA' => [['vs' => '[n_visit]', 'max' => 5, 'blockSave' => 'hard'], ['vs' => '[n_visit]', 'max' => 8, 'blockSave' => 'hard'], 'integer', 'text', '', '99'],
    'CONFIRM' => [['of' => '[first]', 'message' => 'Not the same', 'blockSave' => 'hard'], null, '', 'text', '', 'other'],
];
// conditions that read the hidden field "arm", each true for the first of $SECRETS alone
$WHENS = ['a fixed value' => "[arm]='1'", 'a fixed value under "not"' => "not([arm]<>'1')", 'beside a field of this form' => "[k]='go' and [arm]='1'"];

/** The project: one rule, or two chosen by "when"; a record whose hidden field holds $secret. */
$project = function ($tag, $when, $secret, $two = false, $event = false) use ($TAGS, $T) {
    list($one, $other, $val, $type, $choices, $value) = $TAGS[$tag];
    $ann = $T($tag, $one + ['when' => $when]);
    if ($two) $ann .= ' ' . $T($tag, $other ?? ['message' => 'Other words'] + $one);
    $dict = ra_dict(['arm' => ['hidden', '', '', 'radio', '1, Placebo | 2, Treatment'], 'code' => ['open'], 'code2' => ['open'],
        'first' => ['visit'], 'd_visit' => ['visit', '', 'date_ymd'], 'n_visit' => ['visit', '', 'integer'], 'k' => ['visit'],
        'h' => ['visit', $ann, $val, $type, $choices]]);
    $base = ['record_id' => '1', 'first' => 'A-1', 'd_visit' => '2026-03-01', 'n_visit' => '10', 'k' => 'go', 'h' => $value, 'code' => 'KNOWN', 'visit_complete' => '2'];
    $second = ['record_id' => '2', 'h' => 'DUP', 'code' => 'KNOWN', 'visit_complete' => '2'];
    $rows = $event
        ? ['1' => [351 => ['record_id' => '1', 'arm' => $secret], 352 => $base], '2' => [351 => ['record_id' => '2'], 352 => $second]]
        : ['1' => [351 => $base + ['arm' => $secret]], '2' => [351 => $second]];
    return [$dict, $rows];
};
$events = function ($on) {
    REDCap::$events = $on ? [351 => 'enrol_arm_1', 352 => 'follow_arm_1'] : [351 => 'enrol_arm_1'];
    REDCap::$eventMappings = $on ? [] : null; $ef = [];
    if (!$on) { unset($GLOBALS['Proj']); return; }
    foreach ([351, 352] as $e) foreach (['enrol', 'visit', 'hidden', 'open'] as $f) { REDCap::$eventMappings[] = ['event_id' => $e, 'form' => $f]; $ef[$e][] = $f; }
    $GLOBALS['Proj'] = (object) ['project_id' => RA_PID, 'longitudinal' => true, 'project' => ['missing_data_codes' => ''],
        'eventInfo' => array_map(function ($n) { return ['unique_event_name' => $n, 'arm_num' => 1]; }, REDCap::$events), 'eventsForms' => $ef];
};
/** The whole page as the browser gets it, without the moment it was made at. */
$source = function ($html) { return preg_replace('/"clock":\{[^}]*\}/', '"clock":0', $html); };
$els = function (array $rows, $evt, $type) {
    $r = $rows['1'][$evt];
    $h = $type === 'radio' ? ['h', $r['h'], 'hidden'] : ['h', $r['h']];
    return [$h, ['first', $r['first']], ['d_visit', $r['d_visit']], ['n_visit', $r['n_visit']], ['k', $r['k']]];
};
$ask = function ($m, $tag, $evt, $user, $survey) use ($TAGS) {
    $p = ['field' => 'h', 'values' => ['h' => $TAGS[$tag][5]], 'cond' => ['k' => 'go']];
    try { return $m->redcap_module_ajax($tag === 'UNIQUE' ? 'unique-check' : 'exists-check', $p, RA_PID, '1', 'visit', $evt, 1, $survey ? 'hash' : null, null, null, '', '', $user, null); }
    catch (\Throwable $e) { return ['threw' => get_class($e) . ': ' . $e->getMessage()]; }
};
$notes = function () { $o = []; foreach ($_SESSION as $k => $v) if (strpos($k, 'uvalidate_after_save_') === 0) foreach ($v as $n) $o[] = $n['field'] . '|' . $n['reason']; $_SESSION = []; return $o; };

// ---- 1) and 3): one page, one answer, no note whatever the field holds; the audit and the scan find what they found ----
$jobs = []; $expect = [];
foreach ([false, true] as $event) {
    $events($event);
    $evt = $event ? 352 : 351;
    foreach ($TAGS as $tag => $spec) foreach ($WHENS as $how => $text) foreach ([false, true] as $two) {
        if ($event && $tag === 'EXISTS') continue;   // takes no event reference in "when"
        $when = $event ? str_replace('[arm]', '[enrol_arm_1][arm]', $text) : $text;
        $case = "@UV$tag, " . ($two ? 'two rules chosen by "when"' : '"when"') . " with $how" . ($event ? ' of another event' : '');
        $set = $event ? ['enable-event-instance-refs' => true] : [];
        /* who => [P, user, rights, page, settings, may the answer show?] */
        $who = ['clerk who may not open the form' => ['P11', 'clerk', $barred, 'form', $set, false], 'clerk who may' => ['P5', 'clerk', $full, 'form', $set, true],
            'clerk who may not, field shared' => ['P11', 'clerk', $barred, 'form', $set + SHARED, true],
            'respondent' => ['P16', null, null, 'survey', $set, false]];
        if ($event) $who['respondent in a browser where an administrator is signed in'] = ['P16', 'admin', null, 'survey', $set, false];
        if ($how !== 'beside a field of this form') $who['respondent, field shared'] = ['P16', null, null, 'survey', $set + SHARED, true];
        $audit = [];
        list($dict, $rows) = $project($tag, $when, '1', $two, $event);
        $err = array_column(ra_page(ra_mod($dict, $rows, 'admin', null, $set), 'visit', '1', 'form', $evt)['cfg']['rules'], 'configError');
        ra_check("$case: a rule without an error", 'P1', 'page', [], $err);
        foreach ($who as $person => list($P, $user, $rights, $ctx, $settings, $shows)) {
            $pages = []; $answers = []; $told = []; $hints = [];
            foreach ($SECRETS as $secret) {
                list($dict, $rows) = $project($tag, $when, $secret, $two, $event);
                $m = ra_mod($dict, $rows, $user, $rights, $settings);
                $p = ra_page($m, 'visit', '1', $ctx, $evt);
                $pages[] = $source($p['html']);
                if ($ctx === 'survey') ra_check("$case, $person: the value itself is not in the page", $P, 'survey', false, strpos($p['raw'], '"lit","' . $secret . '"') !== false && $secret === '2');
                if ($secret === '1') {
                    $jobs["$case|$person"] = ra_job($p['cfg'], $els($rows, $evt, $spec[3]), [], true, ['h']);
                    $expect["$case|$person"] = [$P, $ctx, $shows, $tag];
                }
                if ($tag === 'UNIQUE' || $tag === 'EXISTS') $answers[] = json_encode($ask(ra_mod($dict, $rows, $user, $rights, $settings), $tag, $evt, $user, $ctx === 'survey'));
                $_SESSION = [];
                list($bad, $un) = ra_save(ra_mod($dict, $rows, $user, $rights, $settings), 'visit', '1', $evt, 1, $ctx === 'survey' ? 'hash' : null);
                $told[] = json_encode($notes());
                $hint = array_filter($un, function ($e) { return strpos($e['why'], 'Shared reference fields') !== false; });
                $hints[] = array_map(function ($e) { return [$e['fields'], strpos($e['why'], '[arm]') !== false]; }, array_values($hint));
                $audit[$person][] = [ra_fields($bad), count($un) - count($hint)];
            }
            // the study team reads once, whatever the field holds, that the survey says nothing of this rule
            ra_check("$case, $person: the log " . ($ctx === 'survey' && !$shows ? 'tells the designer which field keeps the rule from the survey page' : 'has no such line'), $P, 'audit',
                [$ctx === 'survey' && !$shows ? [['h', true]] : []], array_values(array_unique($hints, SORT_REGULAR)));
            $sees = count(array_unique($pages));
            ra_check("$case, $person: " . ($shows ? 'the page follows the saved answer' : 'one page whatever the field holds'), $P, $ctx === 'form' ? 'page' : 'survey', $shows, $sees > 1, "$sees page(s)");
            if ($answers && !$shows) ra_check("$case, $person: one answer of the live lookup whatever the field holds", $P, 'ajax', 1, count(array_unique($answers)), implode(' ', array_unique($answers)));
            if (!$shows) ra_check("$case, $person: no note after the save", $P, 'save', ['[]'], array_values(array_unique($told)));
            // (the two @UVEXISTS rules say the same words of this value)
            if ($shows && $ctx === 'form' && ($tag === 'UNIQUE' || ($tag === 'EXISTS' && !$two))) ra_check("$case, $person: the note after the save follows the answer", $P, 'save', true, count(array_unique($told)) > 1, implode(' ', $told));
        }
        // the audit judges the same for everybody, and finds the broken rule where the condition holds
        $want = $audit['clerk who may'];
        ra_check("$case: the audit finds the broken rule where the condition holds", 'P5', 'audit', [['h'], 0], $want[0]);
        if (!$two) ra_check("$case: and none where it does not", 'P5', 'audit', [[[], 0], [[], 0]], array_slice($want, 1));
        foreach ($audit as $person => $got) ra_check("$case, $person: the audit finds the same", $who[$person][0], 'audit', $want, $got);
        list($dict, $rows) = $project($tag, $when, '1', $two, $event);
        $m = ra_mod($dict, $rows, 'designer', ra_person($lv('130'), null, ['design' => '1']), $set);
        $scan = array_unique(array_map(function ($v) { return $v['record'] . ':' . $v['field']; }, $m->scanProject(RA_PID)['violations']));
        ra_check("$case: the scan finds it", 'P17', 'scan', true, in_array('1:h', $scan, true), json_encode($scan));
    }
}
foreach (ra_doms($jobs) as $k => $st) {
    list($P, $ctx, $shows, $tag) = $expect[$k];
    $msg = (string) ra_text($st[0]['fields']['h']['msg']);
    if ($ctx === 'form') ra_check("$k: " . ($shows ? 'not left to the save' : 'reads that the check is made after the save'), $P, 'page', !$shows, strpos($msg, 'after the record is saved') !== false, $msg);
    if (!$shows) {
        ra_check("$k: the save is not held", $P, 'save', false, $st[0]['saveHeld']);
        ra_check("$k: the value is not marked", $P, $ctx, false, $st[0]['fields']['h']['invalid'] === 'true');
    }
    if ($ctx === 'survey' && !$shows) ra_check("$k: a respondent reads nothing about it", $P, 'survey', true, $msg === '' || $msg === '(hidden)', $msg);
}

// ---- 2) the form itself, a form that is open read only, and the other pages of a survey behave as before ----
$events(false);
foreach (['ASSERT', 'REQUIRED', 'RANGE'] as $tag) {
    $row = function ($when, $secret) use ($project, $tag) {
        list($dict, $rows) = $project($tag, $when, '2'); $rows['1'][351]['k'] = $secret; return [$dict, $rows];
    };
    $cfg = function ($user, $rights, $secret, $when, $ctx = 'form') use ($row) {
        list($dict, $rows) = $row($when, $secret);
        return ra_page(ra_mod($dict, $rows, $user, $rights), 'visit', '1', $ctx)['raw'];
    };
    ra_check("@UV$tag, \"when\" on this form: a clerk barred elsewhere gets the page everybody gets", 'P11', 'page', true, $cfg('clerk', $barred, 'go', "[k]='go'") === $cfg('clerk', $full, 'go', "[k]='go'"));
    $open = function ($level, $arm) use ($project, $tag, $lv) {
        list($dict, $rows) = $project($tag, "[arm]='1'", $arm);
        return ra_page(ra_mod($dict, $rows, 'clerk', ra_person($lv($level))), 'visit')['raw'];
    };
    foreach (['129' => 'read only', '1' => 'the old code 1', '138' => 'edit survey responses'] as $level => $say)
        foreach ($SECRETS as $arm) ra_check("@UV$tag: a form that is open ($say) answers as one that may be changed", 'P12', 'page', true, $open((string) $level, $arm) === $open('130', $arm));
}
// a survey shown one section per page: the answers of its other page are the respondent's own
$GLOBALS['Proj'] = (object) ['project_id' => RA_PID, 'longitudinal' => false, 'project' => ['missing_data_codes' => ''],
    'surveys' => [9 => ['form_name' => 'visit', 'question_by_section' => '1']], 'forms' => ['visit' => ['survey_id' => 9]], 'eventsForms' => [351 => ['enrol', 'visit']]];
Project::$ssurveys = $GLOBALS['Proj']->surveys; Project::$sforms = $GLOBALS['Proj']->forms;
$paged = function ($assert, $q1, $hidden = '1') use ($T, $source) {
    $dict = ra_dict(['arm' => ['hidden'], 'q1' => ['visit'], 'q2' => ['visit'], 'h' => ['visit', $T('ASSERT', ['assert' => $assert, 'message' => 'M']), '', 'text', '', ['section_header' => 'Page two']]]);
    $m = ra_mod($dict, ['1' => [351 => ['record_id' => '1', 'q1' => $q1, 'q2' => 'b', 'arm' => $hidden, 'h' => 'x']]], null, null);
    $_GET['__page__'] = '2';
    $p = ra_page($m, 'visit', '1', 'survey'); unset($_GET['__page__']);
    return json_encode(ra_rule($p, 'h'));
};
ra_check('survey of two pages: an answer of the first page against a fixed value is told on the second', 'P16', 'survey', 2, count(array_unique([$paged("[q1]='a'", 'a'), $paged("[q1]='a'", 'c')])));
ra_check('survey of two pages: so are two answers of the first page', 'P16', 'survey', 2, count(array_unique([$paged('[q1]=[q2]', 'b'), $paged('[q1]=[q2]', 'c')])));
ra_check('survey of two pages: a field of another form beside them is not', 'P16', 'survey', 1, count(array_unique([$paged("[q1]='a' and [arm]='1'", 'a', '1'), $paged("[q1]='a' and [arm]='1'", 'a', '2')])));
unset($GLOBALS['Proj']); Project::$ssurveys = []; Project::$sforms = [];

// ---- the test itself, not its condition, reads the hidden field ----
foreach (["[arm]<>'1'" => 'a fixed value', '[arm]<>[k]' => 'a field of this form', '[arm]<>[code]' => 'a field of a third form'] as $assert => $how) {
    $seen = []; $words = [];
    foreach (['clerk who may not open the form' => ['P11', 'clerk', $barred, 'form', false], 'clerk who may' => ['P5', 'clerk', $full, 'form', true], 'respondent' => ['P16', null, null, 'survey', false]] as $person => list($P, $user, $rights, $ctx, $shows)) {
        $seen = [];
        foreach ($SECRETS as $secret) {
            $dict = ra_dict(['arm' => ['hidden'], 'code' => ['open'], 'k' => ['visit'], 'h' => ['visit', $T('ASSERT', ['assert' => $assert, 'message' => 'M'])]]);
            $seen[] = $source(ra_page(ra_mod($dict, ['1' => [351 => ['record_id' => '1', 'arm' => $secret, 'k' => '1', 'code' => '1', 'h' => 'x']]], $user, $rights), 'visit', '1', $ctx)['html']);
        }
        ra_check("\"assert\" with $how, $person: " . ($shows ? 'the page follows the saved answer' : 'one page whatever the field holds'), $P, $ctx === 'form' ? 'page' : 'survey', $shows, count(array_unique($seen)) > 1);
    }
}
// ---- a date or number the rule counts from, in another event: sent where the person may read it or the project shares it, never to a survey ----
$events(true);
foreach (['WINDOW' => ['date_ymd', ['from' => '[enrol_arm_1][far]', 'window' => [0, 7]], '2026-03-01', '2026-05-01'], 'DELTA' => ['integer', ['vs' => '[enrol_arm_1][far]', 'max' => 5], '4317', '99']] as $tag => list($val, $opts, $secret, $value)) {
    $dict = ra_dict(['far' => ['hidden', '', $val], 'h' => ['visit', $T($tag, $opts), $val]]);
    $rows = ['1' => [351 => ['record_id' => '1', 'far' => $secret, 'hidden_complete' => '2'], 352 => ['record_id' => '1', 'h' => $value, 'visit_complete' => '2']]];
    $on = ['enable-event-instance-refs' => true]; $far = ['shared-reference-fields' => 'far'];
    foreach (['clerk who may open the form' => ['P5', 'clerk', $full, 'form', $on, true], 'clerk who may not' => ['P11', 'clerk', $barred, 'form', $on, false], 'clerk who may not, field shared' => ['P11', 'clerk', $barred, 'form', $on + $far, true],
              'respondent' => ['P16', null, null, 'survey', $on, false], 'respondent, field shared' => ['P16', null, null, 'survey', $on + $far, false]] as $person => list($P, $user, $rights, $ctx, $settings, $sent)) {
        $p = ra_page(ra_mod($dict, $rows, $user, $rights, $settings), 'visit', '1', $ctx, 352);
        ra_check("@UV$tag counted from another event, $person: the saved value is " . ($sent ? 'in the page' : 'not in the page'), $P, $ctx === 'form' ? 'page' : 'survey', $sent, strpos($p['html'], '"' . $secret . '"') !== false);
        list($bad) = ra_save(ra_mod($dict, $rows, $user, $rights, $settings), 'visit', '1', 352, 1, $ctx === 'survey' ? 'hash' : null);
        ra_check("@UV$tag counted from another event, $person: the audit finds the value outside", $P, 'audit', ['h'], ra_fields($bad));
    }
}
$events(false);

// a person whose note is kept from them may still open the form of the field: the log names the finding
list($dict, $rows) = $project('UNIQUE', "[arm]='1'", '1');
$_SESSION = [];
list($bad) = ra_save(ra_mod($dict, $rows, 'clerk', $barred), 'visit');
ra_check('the finding kept from the note is in the log', 'P11', 'audit', [['h'], []], [ra_fields($bad), $notes()]);
ra_done('hidden_answers_php');
