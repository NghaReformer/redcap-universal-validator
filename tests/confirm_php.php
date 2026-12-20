<?php
/**
 * confirm_php.php — @UVCONFIRM without a REDCap.
 *
 * Runs every case of tests/confirm_fixture.json through
 * Logic::confirmVerdict; tests/confirm_js.cjs runs the same cases through
 * the browser twin, so the two runtimes cannot disagree about whether two
 * entries agree. Then pins the tag's grammar (what parseAllTags accepts and
 * every refusal), the registry entry of the "confirm" mode, and the
 * sentences a report gives its findings.
 *
 * Run:  php tests/confirm_php.php
 */

if (PHP_SAPI !== 'cli') {
    // A test or a tool, never a page: answer a web request with 404 and stop.
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../php/Logic.php';
require_once __DIR__ . '/../php/ExactDecimal.php';
require_once __DIR__ . '/../php/ModeRegistry.php';
require_once __DIR__ . '/../php/AnnotationRules.php';
require_once __DIR__ . '/../php/MessageCatalog.php';

use INSPIRE\UniversalValidator\AnnotationRules;
use INSPIRE\UniversalValidator\Logic;
use INSPIRE\UniversalValidator\MessageCatalog;
use INSPIRE\UniversalValidator\ModeRegistry;

$n = 0;
$fails = 0;
function check($label, $ok, $got = null)
{
    global $n, $fails;
    $n++;
    if (!$ok) {
        $fails++;
        echo "FAIL: $label" . ($got === null ? '' : ' — got ' . json_encode($got, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)) . "\n";
    }
}
function text($v)
{
    if (!is_array($v) || !isset($v['repeat'])) return $v;
    return (isset($v['prefix']) ? $v['prefix'] : '') . str_repeat($v['repeat'], $v['times']) . (isset($v['suffix']) ? $v['suffix'] : '');
}

// ---- 1. whether two entries agree --------------------------------------------

$fx = json_decode(file_get_contents(__DIR__ . '/confirm_fixture.json'), true);
check('the fixture parses', is_array($fx) && count($fx['cases']) >= 40);
foreach ($fx['cases'] as $c) {
    $codes = array_fill_keys($c['codes'], true);
    $got = Logic::confirmVerdict($c['spec'], text($c['first']), text($c['second']), $codes);
    check('confirmVerdict: ' . $c['name'] . ' (want ' . $c['want'] . ')', $got === $c['want'], $got);
}
check('a code mapped to anything but true is no code, as on the page', Logic::confirmVerdict([], 'NA', '', ['NA' => 0]) === 'missing'
    && Logic::confirmVerdict([], 'NA', '', ['NA' => true]) === 'none');
check('no codes given: none', Logic::confirmVerdict([], 'NA', '') === 'missing');
check('a boolean first is blank', Logic::confirmVerdict([], true, '') === 'none');
check('a checkbox map second is blank', Logic::confirmVerdict([], 'x', ['1' => '1']) === 'missing');
check('a digits key never equals a text key', Logic::confirmKey(['digits' => true], '12') !== Logic::confirmKey([], '12'));
check('a number key never equals a text key', Logic::confirmKey(['mark' => 'point'], '12') !== Logic::confirmKey([], '12'));
check('an unknown mark compares text', Logic::confirmKey(['mark' => 'decimal'], '5') === Logic::confirmKey([], '5'));
// One entry of 400,000 characters is timed against 100 entries of 4,000,
// the same characters in all: a trim that walked the run again for each
// space would take about 100 times as long for the long one. The best of
// three runs of each is taken, so a busy machine slows both alike.
function bestOf(callable $fn)
{
    $low = INF;
    for ($k = 0; $k < 3; $k++) { $t0 = microtime(true); $fn(); $low = min($low, microtime(true) - $t0); }
    return $low;
}
$longEntry = str_repeat(" \t", 200000) . 'x' . str_repeat("\n ", 200000);
$shortEntry = str_repeat(" \t", 2000) . 'x' . str_repeat("\n ", 2000);
$r = null;
$tLong = bestOf(function () use ($longEntry, &$r) { $r = Logic::confirmVerdict([], $longEntry, 'x'); });
$tShort = bestOf(function () use ($shortEntry) { for ($k = 0; $k < 100; $k++) Logic::confirmVerdict([], $shortEntry, 'x'); });
check(sprintf('400,000 characters of spaces around a word cost no more than ten times 100 entries of 4,000 (took %.1f ms against %.1f ms)',
    $tLong * 1000, $tShort * 1000), $r === 'match' && $tLong < 10 * $tShort + 0.02);

// ---- 2. the grammar ------------------------------------------------------------

function frags($tag, $qualified = false)
{
    return AnnotationRules::parseAllTags($tag, $qualified ? ['qualified' => true] : []);
}
function frag($tag, $qualified = false)
{
    $f = frags($tag, $qualified);
    return is_array($f) && count($f) === 1 ? $f[0] : ['error' => 'parseAllTags returned ' . json_encode($f)];
}
function errOf($tag, $qualified = false)
{
    $f = frag($tag, $qualified);
    return isset($f['error']) ? $f['error'] : '';
}

$f = frag('@UVCONFIRM=[phone]');
check('the bare form: "of" kept as a list of one name, blockSave hard written',
    $f === ['type' => 'confirm', 'confirmOf' => ['phone'], 'blockSave' => 'hard'], $f);
$f = frag('@UVCONFIRM="[phone]"');
check('the quoted form', $f === ['type' => 'confirm', 'confirmOf' => ['phone'], 'blockSave' => 'hard'], $f);
$f = frag('@UVCONFIRM={"of":"  [phone]  "}');
check('the JSON form, spaces round the reference dropped', $f === ['type' => 'confirm', 'confirmOf' => ['phone'], 'blockSave' => 'hard'], $f);
$f = frag('@UVCONFIRM={"of":"[phone]","compare":"exact","paste":"refuse","caseSensitive":false}');
check('the defaults written out are dropped, so the rule groups like one that does not name them',
    $f === ['type' => 'confirm', 'confirmOf' => ['phone'], 'blockSave' => 'hard'], $f);
$f = frag('@UVCONFIRM={"of":"[phone]","compare":"digits","paste":"allow","caseSensitive":true,"blockSave":"confirm"}');
check('every other value is kept', !isset($f['error']) && $f['confirmCompare'] === 'digits' && $f['confirmPaste'] === 'allow'
    && $f['caseSensitive'] === true && $f['blockSave'] === 'confirm', $f);
$f = frag('@UVCONFIRM={"of":"[phone]","blockSave":"off"}');
check('blockSave off: the page only shows the difference', !isset($f['error']) && $f['blockSave'] === 'off', $f);
$f = frag('@UVCONFIRM={"of":"[dose]","message":{"default":"The two doses differ.","fr":"Les deux doses diffèrent."}}');
check('a message as a language map', !isset($f['error']) && $f['message'] === 'The two doses differ.'
    && $f['i18n']['message']['fr'] === 'Les deux doses diffèrent.', $f);
$f = frag('@UVCONFIRM={"of":"[acc]","when":"[taken]=\'1\'"}');
check('a "when"', !isset($f['error']) && $f['when'] === "[taken]='1'", $f);
$f = frag('@UVCONFIRM={"of":"[acc]","when":"[e1][taken]=\'1\'"}', true);
check('a "when" reading another event, with event references on', !isset($f['error']) && $f['when'] === "[e1][taken]='1'", $f);
$two = frags('@UVREQUIRED @UVCONFIRM=[phone]');
check('beside another tag: two fragments', is_array($two) && count($two) === 2 && $two[0]['type'] === 'required' && $two[1]['type'] === 'confirm', $two);
check('@UVCONFIRM is not read out of a longer word', AnnotationRules::parseAllTags('@UVCONFIRMED=[phone]') === null);
$two = frags('@UVCONFIRM=[phone] @UVCOUNTER');
check('the bare form ends at the space', is_array($two) && count($two) === 2 && $two[1]['confirmOf'] === ['phone'], $two);

$refused = [
    '@UVCONFIRM'                                          => 'needs the field whose value this field types again',
    '@UVCONFIRM=phone'                                    => '"of" must be one field reference',
    '@UVCONFIRM=[Phone]'                                  => '"of" must be one field reference',
    '@UVCONFIRM=[1phone]'                                 => '"of" must be one field reference',
    '@UVCONFIRM=[phone(1)]'                               => '"of" must be one field reference',
    '@UVCONFIRM=[e1_arm_1][phone]'                        => 'with no event or instance',
    '@UVCONFIRM=[phone][previous-instance]'               => 'with no event or instance',
    '@UVCONFIRM={"of":"[phone]"'                          => 'JSON does not parse',
    '@UVCONFIRM={}'                                       => 'needs "of"',
    '@UVCONFIRM={"compare":"digits"}'                     => 'needs "of"',
    '@UVCONFIRM={"of":"phone"}'                           => '"of" must be one field reference',
    '@UVCONFIRM={"of":""}'                                => '"of" must be one field reference',
    '@UVCONFIRM={"of":5}'                                 => '"of" must be one field reference',
    '@UVCONFIRM={"of":["[phone]"]}'                       => '"of" must be one field reference',
    '@UVCONFIRM={"of":"[phone] [mobile]"}'                => '"of" must be one field reference',
    '@UVCONFIRM={"of":"[phone]x"}'                        => '"of" must be one field reference',
    '@UVCONFIRM={"of":"[e1_arm_1][phone]"}'               => 'with no event or instance',
    '@UVCONFIRM={"of":"[phone]","of":"[mobile]"}'         => 'names "of" twice',
    '@UVCONFIRM={"of":"[phone]","compare":"loose"}'       => '"compare" must be exact or digits',
    '@UVCONFIRM={"of":"[phone]","compare":"Digits"}'      => '"compare" must be exact or digits',
    '@UVCONFIRM={"of":"[phone]","compare":1}'             => '"compare" must be a string',
    '@UVCONFIRM={"of":"[phone]","paste":"block"}'         => '"paste" must be refuse or allow',
    '@UVCONFIRM={"of":"[phone]","paste":false}'           => '"paste" must be a string',
    '@UVCONFIRM={"of":"[phone]","blockSave":"soft"}'      => '"blockSave" must be off, confirm or hard',
    '@UVCONFIRM={"of":"[phone]","blockSave":true}'        => '"blockSave" must be a string',
    '@UVCONFIRM={"of":"[phone]","caseSensitive":"yes"}'   => 'caseSensitive',
    '@UVCONFIRM={"of":"[phone]","when":"[a] =="}'         => 'the "when" condition',
    '@UVCONFIRM={"of":"[phone]","message":5}'             => '"message" must be',
    '@UVCONFIRM={"of":"[phone]","references":{}}'         => '@UVCONFIRM takes no "references"',
    '@UVCONFIRM={"of":"[phone]","prompt":"Again"}'        => 'unknown @UVCONFIRM option(s): prompt',
    '@UVCONFIRM={"of":"[phone]","label":"x"}'             => 'unknown @UVCONFIRM option(s): label',
];
foreach ($refused as $tag => $want) {
    $e = errOf($tag);
    check('refused: ' . $tag . ' (' . $want . ') got: ' . $e, $e !== '' && strpos($e, $want) !== false);
}
$err = frag('@UVCONFIRM={}');
check('a refusal names its tag', isset($err['_tag']) && $err['_tag'] === '@UVCONFIRM', $err);

// checkConfirm on its own: the keys the parser writes, checked again for every channel
$ok = ['type' => 'confirm', 'confirmOf' => ['phone'], 'blockSave' => 'hard'];
check('checkConfirm: a sound fragment', AnnotationRules::checkConfirm($ok) === []);
check('checkConfirm: a sound fragment with a number mark', AnnotationRules::checkConfirm($ok + ['confirmMark' => 'comma']) === []);
foreach ([
    'no "of"'                  => ['type' => 'confirm'],
    '"of" a name, not a list'  => ['type' => 'confirm', 'confirmOf' => 'phone'],
    '"of" two names'           => ['type' => 'confirm', 'confirmOf' => ['phone', 'mobile']],
    '"of" a reference'         => ['type' => 'confirm', 'confirmOf' => ['[phone]']],
    '"of" with a line break'   => ['type' => 'confirm', 'confirmOf' => ["phone\n"]],
    '"of" a number'            => ['type' => 'confirm', 'confirmOf' => [5]],
    'a compare of "exact"'     => $ok + ['confirmCompare' => 'exact'],
    'a paste of "refuse"'      => $ok + ['confirmPaste' => 'refuse'],
    'a mark of "dot"'          => $ok + ['confirmMark' => 'dot'],
    'references'               => $ok + ['references' => []],
    'a blockSave of "soft"'    => ['type' => 'confirm', 'confirmOf' => ['phone'], 'blockSave' => 'soft'],
] as $label => $fr) {
    check('checkConfirm refuses ' . $label, AnnotationRules::checkConfirm($fr) !== [], $fr);
}

// ---- 3. the registry -------------------------------------------------------------

$m = ModeRegistry::mode('confirm');
check('the tag', ModeRegistry::tag('confirm') === '@UVCONFIRM' && ModeRegistry::modeOfType('confirm') === 'confirm');
check('Text fields only', ModeRegistry::ineligibleWhy('confirm', 'text') === null
    && strpos((string) ModeRegistry::ineligibleWhy('confirm', 'notes'), '@UVCONFIRM does not support "notes" fields') === 0
    && ModeRegistry::ineligibleWhy('confirm', 'radio') !== null && ModeRegistry::ineligibleWhy('confirm', 'calc') !== null);
check('a reason never stands for a slip', ModeRegistry::justifies('confirm') === false);
check('a Missing Data Code reaches the evaluator, which compares it', $m['missingCodes'] === 'answer');
check('a survey page turn does not wait for it', $m['surveySave'] === 'complete' && in_array('confirm', ModeRegistry::partialSave()['types'], true));
check('"of" is a field the verdict reads', ModeRegistry::refFields(['type' => 'confirm', 'fields' => ['p2'], 'confirmOf' => ['p1']]) === ['p1']);
check('... also from a branch, after the fields of its "when"', ModeRegistry::refFields(['type' => 'confirm', 'fields' => ['p2'],
    'branches' => [['confirmOf' => ['p1'], 'when' => '[x]=1'], ['confirmOf' => ['p1'], 'when' => null]]]) === ['x', 'p1']);
check('the page gets what it compares by', count(array_intersect(['confirmOf', 'confirmCompare', 'confirmPaste', 'confirmMark', 'blockSave', 'caseSensitive'],
    ModeRegistry::clientKeys())) === 6);
check('the scan labels', ModeRegistry::issueLabel('confirm', 'differs') === 'Entries differ'
    && ModeRegistry::issueLabel('confirm', 'missing') === 'Not confirmed' && ModeRegistry::issueLabel('confirm', 'other') === 'Entries differ');
check('one "of" across branches', ModeRegistry::mode('confirm')['uniformBranchKeys'] === ['confirmOf' => 'of']);

// ---- 4. the report sentences -------------------------------------------------------

foreach (['differs' => 'The value typed again differs from the first entry.',
          'missing' => 'The first entry has not been typed again.',
          'other'   => 'The value typed again differs from the first entry.'] as $reason => $want) {
    $got = MessageCatalog::explain(['field' => 'phone_confirm', 'type' => 'confirm', 'reason' => $reason], [], 'staff')['text'];
    check('staff sentence for ' . $reason, $got === $want, $got);
}
$got = MessageCatalog::explain(['field' => 'phone_confirm', 'type' => 'confirm', 'reason' => 'differs'], [], 'survey')['text'];
check('survey sentence', $got === 'The two entries of this answer differ.', $got);

// the list of fields worked out from the first entry, written by the dictionary hook
$ce = function ($echo) { return AnnotationRules::checkConfirm(['type' => 'confirm', 'confirmOf' => ['a'], 'blockSave' => 'hard', 'confirmEcho' => $echo]); };
check('checkConfirm: a list of field names worked out from the first entry is kept', $ce(['b_calc', 'c']) === []);
foreach (['confirmEchoSecond', 'confirmHint'] as $k) {
    $with = function ($v) use ($k) { return AnnotationRules::checkConfirm(['type' => 'confirm', 'confirmOf' => ['a'], 'blockSave' => 'hard', $k => $v]); };
    check("checkConfirm: $k is a list of field names too", $with(['b_calc']) === [] && $with([]) !== [] && $with(['B c']) !== [] && $with('b') !== []);
}
foreach (['a text' => 'b', 'an empty list' => [], 'a map' => ['x' => 'b'], 'a name that is no field name' => ['B c'], 'a number' => [5]] as $what => $bad) {
    check('checkConfirm: ' . $what . ' as the worked-out fields is refused', (bool) array_filter($ce($bad), function ($e) { return strpos($e, 'worked out from a confirmed field') !== false; }));
}

echo "confirm_php: $n checks, $fails failure(s)\n";
exit($fails ? 1 : 0);
