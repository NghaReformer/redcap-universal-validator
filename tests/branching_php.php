<?php
/**
 * branching_php.php — unit tests for the branch resolver.
 *
 * Branching is pure PHP with no REDCap dependency; the whole
 * shared-field-to-branch-rule rewrite (legality, branch synthesis, else
 * ordering, passthrough identity) is tested here without a REDCap runtime.
 * The client mirrors the same scenario table in tests/branch_dom_js.cjs.
 *
 * Run:  php tests/branching_php.php
 */

if (PHP_SAPI !== 'cli') {
    // A test or a tool, never a page: answer a web request with 404 and stop.
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../php/Branching.php';
require_once __DIR__ . '/../php/AnnotationRules.php';

use INSPIRE\UniversalValidator\Branching;
use INSPIRE\UniversalValidator\AnnotationRules;
use INSPIRE\UniversalValidator\Logic;
use INSPIRE\UniversalValidator\ModeRegistry;

$n = 0;
$fail = 0;

function check($label, $cond)
{
    global $n, $fail;
    $n++;
    if (!$cond) {
        $fail++;
        fwrite(STDERR, "FAIL: $label\n");
    }
}

function rule($fields, $extra = [])
{
    return array_merge(['type' => 'single', 'fields' => $fields], $extra);
}

// ---- passthrough identity: no sharing => byte-identical output ----
$plain = [
    rule(['a', 'b'], ['algorithm' => 'damm', 'blockSave' => 'hard']),
    rule(['c'], ['type' => 'pooled', 'idLengths' => [10], 'when' => "[x]='1'"]),
    ['type' => 'single', 'fields' => ['zz'], 'configError' => 'boom'],
];
check('no sharing -> identity', Branching::resolve($plain) === $plain);
check('no sharing -> no conflicts', Branching::fieldConflicts($plain) === []);

// ---- legal: two conditional rules sharing one field ----
$rules = [
    rule(['sid', 'other1'], ['algorithm' => 'verhoeff', 'when' => "[stype]='1'", 'blockSave' => 'hard']),
    rule(['sid', 'other2'], ['algorithm' => 'iso7064_mod37_36', 'when' => "[stype]='2'", 'suggestFix' => true]),
];
$out = Branching::resolve($rules);
check('legal 2-cond: three rules out', count($out) === 3);
check('rule 1 keeps its unshared field only', $out[0]['fields'] === ['other1'] && $out[0]['when'] === "[stype]='1'");
check('rule 2 keeps its unshared field only', $out[1]['fields'] === ['other2']);
$br = $out[2];
check('branch rule covers exactly the shared field', $br['fields'] === ['sid'] && $br['type'] === 'single');
check('branch rule has no top-level when/algorithm', !isset($br['when']) && !isset($br['algorithm']));
check('two branches in source order', count($br['branches']) === 2
    && $br['branches'][0]['algorithm'] === 'verhoeff' && $br['branches'][1]['algorithm'] === 'iso7064_mod37_36');
check('branches carry their whens', $br['branches'][0]['when'] === "[stype]='1'"
    && $br['branches'][1]['when'] === "[stype]='2'");
check('sparse copy: blockSave rides branch 1 only',
    $br['branches'][0]['blockSave'] === 'hard' && !isset($br['branches'][1]['blockSave']));
check('sparse copy: suggestFix rides branch 2 only',
    $br['branches'][1]['suggestFix'] === true && !isset($br['branches'][0]['suggestFix']));

// ---- legal: conditional + else, else forced last regardless of order ----
$rules = [
    rule(['sid'], ['algorithm' => 'none', 'idPattern' => 'FC[0-9]{4}']),                 // when-less FIRST
    rule(['sid'], ['algorithm' => 'verhoeff', 'when' => "[stype]='1'"]),
];
$out = Branching::resolve($rules);
check('cond+else: one branch rule out', count($out) === 1 && isset($out[0]['branches']));
check('else branch is forced last', count($out[0]['branches']) === 2
    && $out[0]['branches'][0]['when'] === "[stype]='1'"
    && $out[0]['branches'][1]['when'] === null
    && $out[0]['branches'][1]['idPattern'] === 'FC[0-9]{4}');
check('emptied source rules are dropped', !isset($out[1]));

// ---- pooled branch rule keeps the pooled type + pooled keys ----
$rules = [
    rule(['pool'], ['type' => 'pooled', 'idLengths' => [9], 'when' => "[x]='1'"]),
    rule(['pool'], ['type' => 'pooled', 'idLengths' => [12], 'expectedIds' => 3, 'when' => "[x]='2'"]),
];
$out = Branching::resolve($rules);
check('pooled branch rule keeps type', count($out) === 1 && $out[0]['type'] === 'pooled');
check('pooled per-branch keys survive', $out[0]['branches'][0]['idLengths'] === [9]
    && $out[0]['branches'][1]['idLengths'] === [12] && $out[0]['branches'][1]['expectedIds'] === 3);

// ---- illegal: two unconditional rules (today's true duplicate) ----
$rules = [rule(['sid'], ['algorithm' => 'damm']), rule(['sid'], ['algorithm' => 'verhoeff'])];
$c = Branching::fieldConflicts($rules);
check('two-unconditional detected', isset($c['sid']) && $c['sid']['kind'] === 'two-unconditional'
    && $c['sid']['rules'] === [0, 1]);
$out = Branching::resolve($rules);
check('two-unconditional -> one configError rule', count($out) === 1 && isset($out[0]['configError']));
check('two-unconditional wording', strpos($out[0]['configError'], 'no "when" condition') !== false
    && strpos($out[0]['configError'], 'at most ONE unconditional rule') !== false);

// ---- illegal: identical when strings ----
$rules = [
    rule(['sid'], ['when' => "[stype]='2'"]),
    rule(['sid'], ['algorithm' => 'damm', 'when' => "[stype]='2'"]),
];
$c = Branching::fieldConflicts($rules);
check('identical-when detected', isset($c['sid']) && $c['sid']['kind'] === 'identical-when'
    && $c['sid']['detail'] === "[stype]='2'");
$out = Branching::resolve($rules);
check('identical-when wording names the condition',
    strpos($out[0]['configError'], "identical condition \"[stype]='2'\"") !== false);

// ---- illegal: the same condition in other words (Logic::canonicalKey) ----
$same = [
    'keyword case'      => ["[a]='1' and [b]='2'", "[a]='1' AND [b]='2'"],
    'member order'      => ["[a]='1' and [b]='2'", "[b]='2' and [a]='1'"],
    'parentheses'       => ["[a]='1' or [b]='2'", "(([a]='1') or [b]='2')"],
    'nested and'        => ["[a]='1' and [b]='2' and [c]='3'", "[a]='1' and ([b]='2' and [c]='3')"],
    'quote style'       => ["[a]='1'", '[a]="1"'],
    'not-equal spelling' => ["[a]<>'1'", "[a]!='1'"],
    'spacing'           => ["[a]='1'and [b]='2'", "  [a] = '1' and [b]='2' "],
    'operand side'      => ["[n]>5", "5<[n]"],
    'letter case in a literal, both rules ignoring case' => ["[a]='Yes'", "[a]='yes'"],
];
foreach ($same as $why => $pair) {
    $c = Branching::fieldConflicts([rule(['sid'], ['when' => $pair[0]]), rule(['sid'], ['algorithm' => 'damm', 'when' => $pair[1]])]);
    check('identical-when despite ' . $why, isset($c['sid']) && $c['sid']['kind'] === 'identical-when');
}
$differ = [
    'another literal'   => ["[a]='1'", "[a]='2'"],
    'and vs or'         => ["[a]='1' and [b]='2'", "[a]='1' or [b]='2'"],
    'negated'           => ["[a]='1'", "not [a]='1'"],
    'other operator'    => ["[n]>5", "[n]>=5"],
];
foreach ($differ as $why => $pair) {
    $c = Branching::fieldConflicts([rule(['sid'], ['when' => $pair[0]]), rule(['sid'], ['algorithm' => 'damm', 'when' => $pair[1]])]);
    check('different conditions stay legal: ' . $why, !isset($c['sid']));
}
foreach ([[true, false], [false, true], [true, true]] as $cs) {
    $c = Branching::fieldConflicts([rule(['sid'], ['when' => "[a]='Yes'", 'caseSensitive' => $cs[0]]),
                                    rule(['sid'], ['algorithm' => 'damm', 'when' => "[a]='yes'", 'caseSensitive' => $cs[1]])]);
    check('letter case in a literal tells branches apart when a rule compares case ('
        . json_encode($cs) . ')', !isset($c['sid']));
}
$c = Branching::fieldConflicts([rule(['sid'], ['when' => "[a]='Yes'", 'caseSensitive' => true]),
                                rule(['sid'], ['algorithm' => 'damm', 'when' => "[A]='Yes'", 'caseSensitive' => true])]);
check('the same text is identical whatever the case setting', isset($c['sid']) && $c['sid']['kind'] === 'identical-when');
check('canonicalKey: an unreadable condition keys as its trimmed text',
    Logic::canonicalKey(' [a] ') === 'text:[a]' && Logic::canonicalKey('[a]=') !== Logic::canonicalKey('[b]='));

// ---- illegal: mixed single/pooled types ----
$rules = [
    rule(['sid'], ['when' => "[a]='1'"]),
    rule(['sid'], ['type' => 'pooled', 'when' => "[a]='2'"]),
];
$c = Branching::fieldConflicts($rules);
check('mixed-type detected', isset($c['sid']) && $c['sid']['kind'] === 'mixed-type');
check('mixed-type wording', strpos(Branching::message('sid', $c['sid']), 'same field type') !== false);

// ---- illegal: @UVUNIQUE rules on one field that search different "also" fields ----
$rules = [
    ['type' => 'unique', 'fields' => ['sid'], 'when' => "[a]='1'", 'uniqueAlso' => ['typed', 'legacy']],
    ['type' => 'unique', 'fields' => ['sid'], 'when' => "[a]='2'", 'uniqueAlso' => ['typed']],
];
$c = Branching::fieldConflicts($rules);
check('differing "also" detected', isset($c['sid']) && $c['sid']['kind'] === 'differing-key' && $c['sid']['rules'] === [0, 1]);
check('differing "also" wording names the tag and the option',
    Branching::message('sid', $c['sid']) === 'field "sid" is covered by @UVUNIQUE rules that give "also" different values '
        . '— every rule on one field must give "also" the same value.');
$out = Branching::resolve($rules);
check('differing "also" becomes a configError rule', count($out) === 1 && !empty($out[0]['configError']));
$rules = [
    ['type' => 'unique', 'fields' => ['sid'], 'when' => "[a]='1'", 'uniqueAlso' => ['typed', 'legacy']],
    ['type' => 'unique', 'fields' => ['sid'], 'uniqueAlso' => ['legacy', 'typed', 'typed']],
];
check('"also" compared as a set (order, repeats)', Branching::fieldConflicts($rules) === []);
$out = Branching::resolve($rules);
check('the same "also" travels on every branch', isset($out[0]['branches'])
    && $out[0]['branches'][0]['uniqueAlso'] === ['typed', 'legacy']
    && $out[0]['branches'][1]['uniqueAlso'] === ['legacy', 'typed', 'typed']);
$rules = [
    ['type' => 'unique', 'fields' => ['sid'], 'when' => "[a]='1'", 'uniqueAlso' => ['typed']],
    ['type' => 'unique', 'fields' => ['sid'], 'when' => "[a]='2'"],
];
$c = Branching::fieldConflicts($rules);
check('"also" on one branch only is a difference', isset($c['sid']) && $c['sid']['kind'] === 'differing-key');
$rules = [
    ['type' => 'unique', 'fields' => ['sid'], 'when' => "[a]='1'", 'uniqueWith' => ['x']],
    ['type' => 'unique', 'fields' => ['sid'], 'when' => "[a]='2'", 'uniqueWith' => ['y']],
];
check('"with" may still differ between branches', Branching::fieldConflicts($rules) === []);

// ---- priority: two-unconditional wins over identical-when and mixed-type ----
$rules = [
    rule(['sid'], ['when' => "[a]='1'"]),
    rule(['sid'], ['when' => "[a]='1'"]),
    rule(['sid'], []),
    rule(['sid'], ['type' => 'pooled']),
];
$c = Branching::fieldConflicts($rules);
check('conflict priority: two-unconditional first',
    isset($c['sid']) && $c['sid']['kind'] === 'two-unconditional' && $c['sid']['rules'] === [2, 3]);

// ---- a configError rule is no branch, but it switches off its mode's fallback (C4) ----
// It may be a conditional rule whose condition cannot be read, and a fallback
// applies only when no condition is true. Up to 2.3.0-rc.2 the fallback
// became the field's only rule.
$broken = ['type' => 'single', 'fields' => ['sid'], 'configError' => 'already broken'];
$out = Branching::resolve([rule(['sid'], ['algorithm' => 'damm']), $broken]);
check('C4: the rule without "when" loses the field; the broken rule stays (got ' . json_encode($out) . ')', $out === [$broken]);
$out = Branching::resolve([rule(['sid', 'other'], ['algorithm' => 'damm']), $broken]);
check('C4: ...on that field only', $out === [rule(['other'], ['algorithm' => 'damm']), $broken]);
$out = Branching::resolve([rule(['sid'], ['algorithm' => 'damm', 'when' => "[a]='1'"]), $broken]);
check('C4: a conditional rule still applies under its condition', $out === [rule(['sid'], ['algorithm' => 'damm', 'when' => "[a]='1'"]), $broken]);
$out = Branching::resolve([rule(['sid'], ['algorithm' => 'damm', 'when' => "[a]='1'"]), rule(['sid'], ['algorithm' => 'luhn']), $broken]);
$br = isset($out[1]['branches']) ? $out[1]['branches'] : [];
check('C4: shared with conditional rules, the branches stay and the else goes (got ' . json_encode($out) . ')',
    count($out) === 2 && $out[0] === $broken && count($br) === 1 && $br[0]['when'] === "[a]='1'" && $br[0]['algorithm'] === 'damm');
$choicesBroken = ['type' => 'single', 'fields' => ['clinic'], 'configError' => '@UVCHOICES on "clinic": broken', '_mode' => 'choices'];
$fallback = ['type' => 'choices', 'fields' => ['clinic'], 'choicesShow' => ['E1']];
$out = Branching::resolve([$choicesBroken, $choicesBroken, $fallback]);
check('C4: a broken tag counts in its own mode ("_mode"), and resolve() drops the key (got ' . json_encode($out) . ')',
    count($out) === 2 && !isset($out[0]['_mode']) && !isset($out[1]['_mode']) && $out[0]['configError'] === '@UVCHOICES on "clinic": broken');
$out = Branching::resolve([$choicesBroken, rule(['clinic'], ['algorithm' => 'damm'])]);
check('C4: a broken rule of another mode leaves the field\'s rules alone', count($out) === 2 && $out[1] === rule(['clinic'], ['algorithm' => 'damm']));
check('C4: with nothing broken and nothing shared, the list is returned as it came', Branching::resolve([$fallback]) === [$fallback]);

// ---- one field legal, another illegal, in the same list ----
$rules = [
    rule(['ok_f', 'bad_f'], ['when' => "[a]='1'"]),
    rule(['ok_f', 'bad_f', 'solo'], ['when' => "[a]='1'"]),   // identical when -> bad on BOTH shared fields
];
$out = Branching::resolve($rules);
$errs = 0;
foreach ($out as $r) { if (!empty($r['configError'])) $errs++; }
check('identical-when flags every shared field', $errs === 2);
$solo = null;
foreach ($out as $r) { if (empty($r['configError']) && !isset($r['branches'])) $solo = $r; }
check('unshared field of a flagged rule survives', $solo !== null && $solo['fields'] === ['solo']);

// ---- whitespace-only when counts as unconditional ----
$rules = [rule(['sid'], ['when' => '   ']), rule(['sid'], [])];
$c = Branching::fieldConflicts($rules);
check('blank when is treated as no when', isset($c['sid']) && $c['sid']['kind'] === 'two-unconditional');

// ---- the branch keys must cover every rule option checkFragment validates ----
// branchOf() is a sparse allow-list, and validation runs on the SOURCE rule
// BEFORE the copy. An option missing here therefore validates fine and then
// silently vanishes, after which ruleFindings falls back to the DEFAULT
// algorithm over the DEFAULT lengths and audits every value under a rule
// nobody wrote, while the browser reports "Unknown algorithm". This structural
// test is the durable fix: the next option added is caught here, not in
// production.
$n++;
{
    $jsonKeys = AnnotationRules::JSON_KEYS;
    // JSON key "pattern" is stored on the fragment as "idPattern"; "type" and
    // "when" are rule-level and never travel on a branch payload.
    $map  = ['pattern' => 'idPattern'];
    $skip = ['type', 'when'];
    $need = [];
    foreach ($jsonKeys as $k) {
        if (in_array($k, $skip, true)) continue;
        $need[] = isset($map[$k]) ? $map[$k] : $k;
    }
    $missing = array_values(array_diff($need, ModeRegistry::branchKeys()));
    check('branch keys cover every @UVALIDATE option (missing: ' . implode(', ', $missing) . ')',
        $missing === []);
}

// ---- alternates survive the branch rewrite --------------------------------
$n++;
{
    $alts = [['pattern' => 'FC[1-9]-[0-9]{4}', 'algorithm' => 'none', 'lengths' => [8]]];
    $rules = [
        rule(['sid'], ['alternates' => $alts, 'when' => "[s]='1'"]),
        rule(['sid'], ['algorithm' => 'verhoeff', 'when' => "[s]='2'"]),   // legacy scalar branch
    ];
    $out = Branching::resolve($rules);
    $br  = isset($out[0]['branches']) ? $out[0]['branches'] : [];
    check('a branch carrying alternates round-trips, beside a legacy scalar branch',
        count($br) === 2 && isset($br[0]['alternates']) && $br[0]['alternates'] === $alts
        && !isset($br[1]['alternates']) && $br[1]['algorithm'] === 'verhoeff');
}

// ---- branch groups: @UVRANGE resolves per reference ------------------------
{
    $rg = function ($ref, $extra = []) {
        return array_merge(['type' => 'range', 'fields' => ['wt'], 'rangeHardLo' => '-5', 'rangeHardHi' => '5'],
            $ref === null ? [] : ['rangeReference' => $ref], $extra);
    };
    $out = Branching::resolve([$rg('who-wfa'), $rg('who-wfh')]);
    $br = isset($out[0]['branches']) ? $out[0]['branches'] : [];
    check('groups: two unconditional rules with different references branch, an else each',
        count($out) === 1 && count($br) === 2 && $br[0]['rangeReference'] === 'who-wfa' && $br[0]['when'] === null
        && $br[1]['rangeReference'] === 'who-wfh' && $br[1]['when'] === null && empty($out[0]['configError']));
    $c = Branching::fieldConflicts([$rg('who-wfa'), $rg('who-wfa', ['rangeHardLo' => '-6'])]);
    check('groups: two unconditional rules with the same reference conflict',
        isset($c['wt']) && $c['wt']['kind'] === 'two-unconditional' && $c['wt']['group'] === 'reference'
        && strpos(Branching::message('wt', $c['wt']), 'no "when" condition and the same "reference"') !== false);
    check('groups: fixed limits are a group of their own', Branching::fieldConflicts([$rg(null), $rg('who-wfa')]) === []);
    check('groups: two fixed-limit rules with no "when" still conflict',
        isset(Branching::fieldConflicts([$rg(null), $rg(null)])['wt']));
    $c = Branching::fieldConflicts([$rg(null), $rg(null)])['wt'];
    check('groups: that message names no "reference", since neither rule has one (RANGE-10)', strpos(Branching::message('wt', $c), 'reference') === false);
    $c = Branching::fieldConflicts([$rg('who-wfa', ['when' => "[a]='1'"]), $rg('who-wfa', ['when' => "[a]='1'"])]);
    check('groups: an identical "when" within one reference conflicts',
        isset($c['wt']) && $c['wt']['kind'] === 'identical-when'
        && strpos(Branching::message('wt', $c['wt']), "the identical condition \"[a]='1'\" and the same \"reference\"") !== false);
    check('groups: an identical "when" in two references is fine',
        Branching::fieldConflicts([$rg('who-wfa', ['when' => "[a]='1'"]), $rg('who-wfh', ['when' => "[a]='1'"])]) === []);
    $out = Branching::resolve([$rg('who-wfa'), $rg('who-wfh', ['when' => "[b]='1'"]), $rg('who-wfh')]);
    $br = isset($out[0]['branches']) ? $out[0]['branches'] : [];
    check('groups: the elses go last, in rule order',
        count($br) === 3 && $br[0]['when'] === "[b]='1'" && $br[1]['rangeReference'] === 'who-wfa' && $br[1]['when'] === null
        && $br[2]['rangeReference'] === 'who-wfh' && $br[2]['when'] === null);
    // C4 per group: a broken rule of one reference switches off that
    // reference's fallback only; one whose reference cannot be told, every one
    $out = Branching::resolve([$rg('who-wfa'), $rg('who-wfh'), $rg('who-wfh', ['configError' => 'broken'])]);
    check('groups C4: a broken rule switches off its own reference\'s else (got ' . json_encode($out) . ')',
        count($out) === 2 && !empty($out[0]['configError']) && isset($out[1]['branches']) && count($out[1]['branches']) === 1
        && $out[1]['branches'][0]['rangeReference'] === 'who-wfa' && $out[1]['branches'][0]['when'] === null);
    $out = Branching::resolve([$rg('who-wfa'), $rg('who-wfh'), ['type' => 'single', 'fields' => ['wt'], 'configError' => 'x', '_mode' => 'range']]);
    check('groups C4: a broken tag of unknown reference switches off every else', count($out) === 1 && $out[0]['configError'] === 'x');
    check('groups: a mode without a branchGroup keeps one group (check mode)',
        isset(Branching::fieldConflicts([rule(['x'], ['algorithm' => 'damm']), rule(['x'], ['algorithm' => 'luhn'])])['x']));
    check('groups: groupOf reads the key, "" without one', Branching::groupOf(['rangeReference' => 'r'], 'rangeReference') === 'r'
        && Branching::groupOf([], 'rangeReference') === '' && Branching::groupOf(['rangeReference' => 'r'], null) === '');
}

echo sprintf("branching_php: %d checks, %d failure(s)\n", $n, $fail);
exit($fail === 0 ? 0 : 1);
