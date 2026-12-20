<?php
/**
 * The field names the page gets for its "read when this page was opened"
 * sentence (tests/snapshot_note_dom_js.cjs: VALIDATE-8, REQUIRED-8, CONFIRM-7).
 *
 * A rule whose "when" reads a field of another form travels with the names of
 * the fields it rests on. For every tag, and for every kind of person:
 *   - who may open that form gets the name;
 *   - who may not gets no list: the rule is left to the check after the save
 *     for them (ASSERT-2);
 *   - a field of the project setting "Shared reference fields" is named for
 *     everybody who is signed in;
 *   - a respondent gets no list either, and "" without a name once the project
 *     shares the field;
 *   - a rule over this form alone travels without the list, so it holds.
 * Each with one rule, with two branches, and with the form levels of REDCap
 * before 15.6 (0 to 3) and since (128, 129, 130, +8).
 *
 *   php tests/snapshot_note_php.php
 */
if (PHP_SAPI !== 'cli') {
    // A test or a tool, never a page: answer a web request with 404 and stop.
    http_response_code(404);
    exit;
}
require __DIR__ . '/rights_validate_host.php';

$n = 0; $fail = 0;
function check($label, $want, $got) {
    global $n, $fail;
    $n++;
    if ($want !== $got) { $fail++; fwrite(STDERR, "FAIL: $label: expected " . json_encode($want) . ', got ' . json_encode($got) . "\n"); }
}

// tag => the parameters of a rule of its own, beside "when" and "blockSave"
$TAGS = [
    '@UVALIDATE' => [], '@UVREQUIRED' => [], '@UVASSERT' => ['assert' => "[it]<>'9'"], '@UVUNIQUE' => [],
    '@UVCHOICES' => ['hide' => ['9']], '@UVWINDOW' => ['notFuture' => true], '@UVEXISTS' => ['in' => '[other_id]'],
    '@UVRANGE' => ['hard' => [1, 5]], '@UVDELTA' => ['vs' => '[num]', 'max' => 5], '@UVCONFIRM' => ['of' => '[txt]'],
];
$RAWTYPE = ['@UVCHOICES' => ['radio', '', ['select_choices_or_calculations' => '1, One | 9, Nine']],
    '@UVWINDOW' => ['text', 'date_ymd', []], '@UVRANGE' => ['text', 'number', []], '@UVDELTA' => ['text', 'number', []]];
$dict = function ($tag, $rules) use ($RAWTYPE) {
    $t = $RAWTYPE[$tag] ?? ['text', '', []];
    $ann = implode(' ', array_map(function ($r) use ($tag) { return $tag . '=' . json_encode($r, JSON_UNESCAPED_SLASHES); }, $rules));
    return ['record_id' => uvp_f('t_main'), 'flag' => uvp_f('t_main'), 'txt' => uvp_f('t_main'), 'num' => uvp_f('t_main', '', 'text', 'number'),
        'it' => uvp_f('t_main', $ann, $t[0], $t[1], $t[2]), 'kind' => uvp_f('t_secret'), 'other_id' => uvp_f('t_other')];
};
$DATA = ['1' => [351 => ['record_id' => '1', 'flag' => '1', 'txt' => 'a', 'num' => '3', 'it' => '', 'kind' => '1', 'other_id' => 'x']]];
$r = function ($secret, $main = '1', $other = '1') {
    return ['forms' => ['t_main' => $main, 't_other' => $other, 't_secret' => $secret], 'group_id' => null];
};
// person => [options of the page, may open the form that holds "kind"; null: their rights cannot be read, so no rule is in the page]
$WHO = [
    'P1 administrator' => [['user' => 'admin', 'super' => true, 'rights' => null], true],
    'P6 full rights, REDCap before 15.6' => [['user' => 'clerk', 'rights' => $r('1')], true],
    'P11 read only, before 15.6' => [['user' => 'clerk', 'rights' => $r('2')], true],
    'P11 edit survey responses, before 15.6' => [['user' => 'clerk', 'rights' => $r('3')], true],
    'P11 no access, before 15.6' => [['user' => 'clerk', 'rights' => $r('0')], false],
    'P6 full rights, since 15.6' => [['user' => 'clerk', 'rights' => $r('130', '130', '130')], true],
    'P11 read only, since 15.6' => [['user' => 'clerk', 'rights' => $r('129', '130', '130')], true],
    'P11 edit survey responses, since 15.6' => [['user' => 'clerk', 'rights' => $r('138', '130', '130')], true],
    'P11 no access, since 15.6' => [['user' => 'clerk', 'rights' => $r('128', '130', '130')], false],
    'P12 a level nobody knows' => [['user' => 'clerk', 'rights' => $r('77')], false],
    'P15 removed from the project' => [['user' => 'clerk'], null],
];
$names = function ($p) {
    $x = uvp_rule($p['cfg'], 'it');
    if ($x === null) return 'no rule';
    if (!empty($x['configError'])) return 'set-up error: ' . $x['configError'];
    if (empty($x['branches'])) return !empty($x['deferred']) ? 'deferred' : ($x['snapshotFields'] ?? null);
    return array_map(function ($b) { return !empty($b['deferred']) ? 'deferred' : ($b['snapshotFields'] ?? null); }, $x['branches']);
};
foreach ($TAGS as $tag => $own) {
    $rule = function ($when) use ($own, $tag) {
        // @UVRANGE has one blockSave for each tier
        return $own + ['when' => $when] + ($tag === '@UVRANGE' ? ['hardBlock' => 'hard'] : ['blockSave' => 'hard']);
    };
    $far = $dict($tag, [$rule("[kind]='1'")]);
    $two = $dict($tag, [$rule("[kind]='1'"), $rule("[kind]='2'")]);
    $near = $dict($tag, [$rule("[flag]='1'")]);
    foreach ($WHO as $who => list($o, $may)) {
        $want = $may ? ['kind'] : 'deferred';
        if ($may === null) {
            foreach ([$far, $two, $near] as $d) check("$tag, $who: no rule in the page", 'no rule', $names(uvp_page(uvp_mod($d, $DATA, $o), 't_main')));
            continue;
        }
        check("$tag, $who: one rule", $want, $names(uvp_page(uvp_mod($far, $DATA, $o), 't_main')));
        check("$tag, $who: two branches", [$want, $want], $names(uvp_page(uvp_mod($two, $DATA, $o), 't_main')));
        check("$tag, $who: over this form alone", null, $names(uvp_page(uvp_mod($near, $DATA, $o), 't_main')));
    }
    $shared = ['user' => 'clerk', 'rights' => $r('128', '130', '130'), 'settings' => ['shared-reference-fields' => 'kind']];
    check("$tag, no access to the form, the field shared by the project: named", ['kind'], $names(uvp_page(uvp_mod($far, $DATA, $shared), 't_main')));
    foreach (['nobody signed in' => null, 'an administrator signed in' => 'admin'] as $as => $user) {
        foreach (['not shared' => [], 'shared' => ['shared-reference-fields' => 'kind']] as $how => $set) {
            $p = uvp_page(uvp_mod($far, $DATA, ['user' => $user, 'settings' => $set]), 't_main', '1', true);
            check("$tag, P16 respondent, $as, field $how: no name", $set ? [''] : 'deferred', $names($p));
            check("$tag, P16 respondent, $as, field $how: nor anywhere on the page", false, strpos($p['html'], 'kind"') !== false || strpos($p['html'], '[kind]') !== false);
        }
    }
}
echo "snapshot_note_php: $n checks, $fail failures\n";
exit($fail ? 1 : 0);
