<?php
/**
 * counter_edge_php.php — @UVCOUNTER at its limits.
 *
 * counter_php.php pins the tag's ordinary behaviour; this file pushes it to
 * the edges the ordinary tests do not reach:
 *   1. grammar corners: escaped duplicate keys, a byte order mark, Unicode
 *      character classes in "format", byte limits with 2- and 4-byte text;
 *   2. "format" as a pair of functions: counterNumber must read back what
 *      counterText writes, for every pad, group name and number, and what
 *      the module writes must be what it reads back from the field (which
 *      it trims), so a number it gave never reads as "differs";
 *   3. limits: the largest number a field can hold before the counter, the
 *      byte limits of record ids, user names and texts, the stale-claim
 *      boundary, a burst of deletes of one record in one second;
 *   4. corrections people make after a number is given: a "key" value typed
 *      wrong and fixed, a deleted record's number typed into another record;
 *   5. a seeded random walk of saves, deletes, renames, blanked fields,
 *      dead requests and failed writes against the in-memory ledger, with
 *      the ledger's promises checked after every step.
 *
 * Two requests at once are not shown here (the fake ledger runs one
 * statement at a time); tests/mysql/cases/counter.php covers those.
 *
 * Run:  php tests/counter_edge_php.php [seeds] [steps]
 */

namespace {
    if (PHP_SAPI !== 'cli') {
        http_response_code(404);
        exit;
    }
    require_once __DIR__ . '/../php/Autoload.php';
    \INSPIRE\UniversalValidator\Autoload::register();
    require_once __DIR__ . '/support/counter_fake_ledger.php';
}

namespace CounterEdgeTest {

use INSPIRE\UniversalValidator\AnnotationRules;
use INSPIRE\UniversalValidator\Scan\CounterAssigner;
use INSPIRE\UniversalValidator\Scan\CounterStore;
use INSPIRE\UniversalValidator\Scan\ScanStoreUnavailable;
use CounterTest\CounterFakeDb;

$n = 0;
$fails = 0;
function check($label, $ok)
{
    global $n, $fails;
    $n++;
    if (!$ok) { $fails++; echo "FAIL: $label\n"; }
}

const SECRET = 'kkkkkkkkkkkkkkkkkkkkkkkkkkkkkkkkkkkkkkkk';

/** A ledger and an assigner on it, with a clock the test moves (the database's clock too). */
function rig(&$db, &$clock)
{
    $db = new CounterFakeDb();
    $clock = 100000;
    $db->clock = function () use (&$clock) { return $clock; };
    return assigner($db, $clock);
}

/** Another request on the same ledger. */
function assigner($db, &$clock)
{
    static $t = 0;
    return new CounterAssigner(new CounterStore($db), SECRET,
        function () use (&$clock) { return $clock; },
        function () use (&$t) { $t++; return str_pad((string) $t, 8, '0', STR_PAD_LEFT); });
}

function at($record, array $extra = [])
{
    return $extra + ['pid' => 7, 'record' => (string) $record, 'event' => 0, 'instance' => 0, 'counted' => true, 'value' => '',
        'stratum' => [], 'key' => null, 'marks' => [], 'username' => 'alice', 'source' => CounterStore::SOURCE_SAVE];
}

function spec(array $extra = [])
{
    return $extra + ['counter' => 'screen_seq', 'from' => 1, 'distinct' => null, 'caseSensitive' => false];
}

$p = function ($s) { $f = AnnotationRules::parseAllTags($s); return $f[0]; };
$err = function ($s) use ($p) { $f = $p($s); return isset($f['error']) ? (string) $f['error'] : ''; };

// ============================================================================
// 1. Grammar corners
// ============================================================================

check('a key named twice through a \\u escape is still named twice (got ' . $err('@UVCOUNTER={"from":1,"\\u0066rom":2}') . ')',
    strpos($err('@UVCOUNTER={"from":1,"\\u0066rom":2}'), 'twice') !== false);
check('a byte order mark before the JSON is refused, not read as a bare tag',
    $err("@UVCOUNTER=\xEF\xBB\xBF{\"from\":5}") !== '');
check('a "when" that holds a closing brace in a string is read whole',
    $err('@UVCOUNTER={"when":"[note]=\'}\'"}') === '' && $p('@UVCOUNTER={"when":"[note]=\'}\'"}')['counterWhen'] === "[note]='}'");
check('a scope named in two spellings is named twice (got ' . $err('@UVCOUNTER={"scope":["dag"," DAG "]}') . ')',
    strpos($err('@UVCOUNTER={"scope":["dag"," DAG "]}'), 'twice') !== false);
check('a "key" named in two spellings is named twice', strpos($err('@UVCOUNTER={"key":["nid","NID"]}'), 'twice') !== false);
check('"from" past 64 bits is refused, not wrapped', $err('@UVCOUNTER={"from":99999999999999999999}') !== '');
check('"from" written as 1e3 is refused (a number with a point or exponent is no whole number)', $err('@UVCOUNTER={"from":1e3}') !== '');
check('"from" true is refused', $err('@UVCOUNTER={"from":true}') !== '');
check('"from" null is refused', $err('@UVCOUNTER={"from":null}') !== '');
check('"each" in capitals is read', $err('@UVCOUNTER={"each":"Instance"}') === '' && $p('@UVCOUNTER={"each":"Instance"}')['counterEach'] === 'instance');
check('"format" {Seq} is no number (names are lower case)', $err('@UVCOUNTER={"format":"{Seq}"}') !== '');
check('"format" {seq:0} is refused', $err('@UVCOUNTER={"format":"{seq:0}"}') !== '');
check('"format" {seq:01} is refused', $err('@UVCOUNTER={"format":"{seq:01}"}') !== '');
check('"format" {seq:12} is kept', $err('@UVCOUNTER={"format":"{seq:12}"}') === '');
check('"format" { seq } is refused', $err('@UVCOUNTER={"format":"{ seq }"}') !== '');
check('"format" {{seq}} is refused', $err('@UVCOUNTER={"format":"{{seq}}"}') !== '');
check('"format" of exactly 100 characters is kept', $err('@UVCOUNTER={"format":"' . str_repeat('x', 95) . '{seq}"}') === '');
check('"format" of 101 characters is refused', $err('@UVCOUNTER={"format":"' . str_repeat('x', 96) . '{seq}"}') !== '');
// 4-byte characters: 95 of them and {seq} make 380 bytes and the 20 of the longest number, 400: the limit.
$emoji = "\xF0\x9F\x98\x80";
check('"format" of 95 four-byte characters and {seq} fits 400 bytes', $err('@UVCOUNTER={"format":"' . str_repeat($emoji, 95) . '{seq}"}') === '');
check('"format" of 90 four-byte characters, {seq} and {dag} does not', $err('@UVCOUNTER={"format":"' . str_repeat($emoji, 90) . '{dag}{seq}"}') !== '');
foreach (['U+200B zero width space' => "\xE2\x80\x8B", 'U+202E right-to-left override' => "\xE2\x80\xAE",
          'U+FEFF byte order mark' => "\xEF\xBB\xBF", 'U+00AD soft hyphen' => "\xC2\xAD", 'U+2028 line separator' => "\xE2\x80\xA8",
          'U+2066 isolate' => "\xE2\x81\xA6", 'U+0085 next line' => "\xC2\x85", 'a tab' => "\t"] as $what => $ch) {
    check('"format" with ' . $what . ' is refused', $err('@UVCOUNTER={"format":' . json_encode('S' . $ch . '{seq}') . '}') !== '');
}
check('"format" with a combining accent is kept', $err('@UVCOUNTER={"format":' . json_encode("Se\xCC\x81{seq}") . '}') === '');
check('"format" that is not UTF-8 is refused', AnnotationRules::counterFormatProblem("S\xFF{seq}") !== null);
// The field is read back trimmed (REDCap trims a typed value, and the module's
// audit and scan trim what they read): the text written is trimmed too, so a
// format that begins or ends with a space still reads back as what was written.
check('"format" that begins or ends with a space is kept', $err('@UVCOUNTER={"format":" S{seq} "}') === '');
check('and its text is written trimmed', AnnotationRules::counterText(' S{seq} ', 7) === 'S7');
check('"format" with a space inside is kept as it is', AnnotationRules::counterText('S {seq}', 7) === 'S 7');

// ============================================================================
// 2. "format" read back
// ============================================================================

// counterNumber is the inverse of counterText: whatever the pad, the group
// name and the number, the text the counter writes reads back as that number.
// REDCap's unique group names are lower-case letters, digits and "_".
$formats = ['{seq}', '{seq:4}', 'S{seq:4}', '{seq}-A', '1{seq}', '{seq}1', '{seq:3}0', '{dag}-{seq:3}', '{seq:3}/{dag}',
            '{dag} {seq:4}', '{dag}{seq}', '{dag}{seq:4}', '{seq}{dag}', '{dag}_{seq}', '{dag}1{seq}', '#{seq} ({dag})'];
$dags = ['', 'north', 'site_2', 'a1', '0', 'x_9_9'];
$seqs = [0, 1, 7, 9, 10, 99, 100, 999, 1000, 1234, 99999, 1000000000];
$bad = [];
foreach ($formats as $fmt) {
    if (AnnotationRules::counterFormatProblem($fmt) !== null) continue;
    foreach ($dags as $dag) {
        foreach ($seqs as $seq) {
            // What the field holds: the text the module wrote, as it reads it back.
            // read as the module reads it on a save: under the record's own group
            $text = trim(AnnotationRules::counterText($fmt, $seq, $dag));
            $back = AnnotationRules::counterNumber($fmt, $text, [$dag]);
            if ($back !== $seq) $bad[] = $fmt . ' / dag "' . $dag . '" / ' . $seq . ' -> "' . $text . '" -> ' . var_export($back, true);
        }
    }
}
check('counterNumber reads back every text counterText writes, for every group name (' . count($bad) . ' not: '
    . implode('; ', array_slice($bad, 0, 6)) . ')', $bad === []);
// Read under every group name of the project (counterAdoptBelow), the answer is
// never below the number written: the counter starts past it, never on it.
$low = [];
foreach ($formats as $fmt) {
    if (strpos($fmt, '{dag}') === false) continue;
    foreach ($dags as $dag) foreach ($seqs as $seq) {
        $back = AnnotationRules::counterNumber($fmt, AnnotationRules::counterText($fmt, $seq, $dag), $dags);
        if ($back === null || $back < $seq) $low[] = $fmt . ' / ' . $dag . ' / ' . $seq . ' -> ' . var_export($back, true);
    }
}
check('read under all the project\'s group names, no text reads below its number (' . count($low) . ' did: '
    . implode('; ', array_slice($low, 0, 4)) . ')', $low === []);

// The module writes the label into a blank field; the audit and the scan read
// the field trimmed and compare it with the label the ledger keeps. Whatever
// the record's group, the two must be one text.
$differ = [];
foreach ($formats as $fmt) {
    if (AnnotationRules::counterFormatProblem($fmt) !== null) continue;
    foreach ($dags as $dag) {
        $label = AnnotationRules::counterText($fmt, 12, $dag);
        if (trim($label) !== $label) $differ[] = $fmt . ' / dag "' . $dag . '" -> "' . $label . '"';
    }
}
check('a label the counter writes reads back as itself from the trimmed field (' . count($differ) . ' not: '
    . implode('; ', array_slice($differ, 0, 6)) . ')', $differ === []);

// The ledger keeps the label; a numbered record whose label has a space at
// either end is found "moved" or "held" by that label, never by the trimmed
// text the field holds.
$a = rig($db, $clock);
$sp = spec(['parse' => function ($t) { return AnnotationRules::counterNumber('{dag} {seq:3}', $t); }]);
$lab = function ($seq, $repeat) { return AnnotationRules::counterText('{dag} {seq:3}', $seq, ''); };
$r = $a->settle($sp, at('A', ['label' => $lab]));
check('a record in no group under "{dag} {seq:3}" is numbered', $r['outcome'] === 'numbered');
$field = trim((string) $r['label']);
$r2 = assigner($db, $clock)->settle($sp, at('B', ['label' => $lab, 'value' => $field, 'gone' => function ($rec) { return $rec === 'A'; }]));
check('and when record A is renamed to B, B keeps its number (got ' . $r2['outcome'] . ')', $r2['outcome'] === 'moved' && $r2['seq'] === 1);

// ============================================================================
// 3. Limits
// ============================================================================

// A field that held 1,000,000,000 before the counter was made: the largest
// number counterNumber reads. The counter must still number the next record.
$a = rig($db, $clock);
$sp = spec(['adoptBelow' => function () { return AnnotationRules::MAX_COUNTER_FROM + 1; },
            'parse' => function ($t) { return AnnotationRules::counterNumber(null, $t); }]);
$thrown = null;
try { $r = $a->settle($sp, at('1')); } catch (\Throwable $e) { $thrown = $e; $r = null; }
check('a field that held 1000000000 before the counter: the next record is still numbered (got '
    . ($thrown ? get_class($thrown) . ': ' . $thrown->getMessage() : json_encode($r)) . ')',
    $thrown === null && $r['outcome'] === 'numbered' && $r['seq'] === AnnotationRules::MAX_COUNTER_FROM + 1);
$thrown = null;
try { $r = assigner($db, $clock)->settle($sp, at('2', ['value' => '1000000000'])); } catch (\Throwable $e) { $thrown = $e; }
check('and the record that held 1000000000 adopts it', $thrown === null && $r['outcome'] === 'adopted' && $r['seq'] === 1000000000);
// "from" at its largest: the numbers after it are given, past the largest "from".
$a = rig($db, $clock);
$seqs = [];
for ($i = 1; $i <= 3; $i++) $seqs[] = $a->settle(spec(['from' => 1000000000]), at('f' . $i))['seq'];
check('"from" 1000000000 gives 1000000000, 1000000001, 1000000002', $seqs === [1000000000, 1000000001, 1000000002]);

// Byte limits, counted in bytes (a record id of 2-byte characters).
$a = rig($db, $clock);
$r = $a->settle(spec(), at(str_repeat("\xC3\xA9", 200)));
check('a record id of exactly 400 bytes is numbered', $r['outcome'] === 'numbered');
$thrown = false;
try { $a->settle(spec(), at(str_repeat("\xC3\xA9", 200) . 'x')); } catch (\InvalidArgumentException $e) { $thrown = true; }
check('a record id of 401 bytes is refused before anything is written', $thrown && count($db->entry) === 1);
$r = $a->settle(spec(), at('u255', ['username' => str_repeat('u', 255)]));
check('a user name of 255 bytes is numbered', $r['outcome'] === 'numbered');
$thrown = false;
try { $a->settle(spec(), at('u256', ['username' => str_repeat('u', 256)])); } catch (\InvalidArgumentException $e) { $thrown = true; }
check('a user name of 256 bytes is refused, and no number is taken for it', $thrown && !isset($db->entry['7|screen_seq|u256|0|0'])
    && array_values($db->counter)[0] === 3);
$long = function ($seq, $repeat) { return str_repeat('x', 388) . str_pad((string) $seq, 12, '0', STR_PAD_LEFT); };
$r = $a->settle(spec(), at('lab400', ['label' => $long]));
check('a label of exactly 400 bytes is written', $r['outcome'] === 'numbered' && strlen($r['label']) === 400);

// The stale-claim boundary: a claim 299 seconds old is busy, 300 is taken over.
$a = rig($db, $clock);
(new CounterStore($db))->claimEntry(7, 'screen_seq', 'dead', 0, 0, CounterStore::stratumKey(SECRET, 7, 'screen_seq', []), 'bob', 'save', 'deadbeef', $clock);
$clock += CounterAssigner::STALE_CLAIM_SECONDS - 1;
check('a claim one second short of stale is busy', $a->settle(spec(), at('dead'))['outcome'] === 'busy');
$clock += 1;
check('a claim exactly stale is taken over', assigner($db, $clock)->settle(spec(), at('dead'))['outcome'] === 'numbered');
// A clock that went back (a database restored, a leap): a claim from the future is never stale.
(new CounterStore($db))->claimEntry(7, 'screen_seq', 'future', 0, 0, CounterStore::stratumKey(SECRET, 7, 'screen_seq', []), 'bob', 'save', 'feedface', $clock);
$clock -= 3600;
check('a claim the clock now sees in the future is busy, not taken over', assigner($db, $clock)->settle(spec(), at('future'))['outcome'] === 'busy');
$clock += 3600;

// One record deleted and made again many times within one second (an API
// script): each new record still gets a number, and none is given twice.
$a = rig($db, $clock);
$given = [];
$errors = [];
for ($i = 0; $i < 20; $i++) {
    try {
        $r = assigner($db, $clock)->settle(spec(), at('churn', ['ended' => function () use ($i) { return $i === 0 ? 'no' : 'yes'; }]));
        if ($r['seq'] !== null) $given[] = $r['seq'];
    } catch (\Throwable $e) {
        $errors[] = $i . ': ' . $e->getMessage();
    }
}
check('a record deleted and made again 20 times in one second is numbered each time (' . count($errors) . ' errors: '
    . implode('; ', array_slice($errors, 0, 2)) . ')', $errors === [] && count($given) === 20);
check('and no number is given twice', count(array_unique($given)) === count($given));
$clock += 1;
$r = assigner($db, $clock)->settle(spec(), at('churn', ['ended' => function () { return 'yes'; }]));
check('a second later the record is numbered again', $r['outcome'] === 'numbered');

// ============================================================================
// 4. Corrections after a number is given
// ============================================================================

// A national ID typed wrong at screening and fixed later. The person the
// record now names must be found by the fixed ID, and the wrong ID must not
// stay with this record's number.
$a = rig($db, $clock);
$keyed = function ($rec, $key, $extra = []) { return at($rec, $extra + ['key' => [$key]]); };
$r1 = $a->settle(spec(), $keyed('r1', 'ID-1'));
check('person ID-1 is numbered 1', $r1['outcome'] === 'numbered' && $r1['seq'] === 1);
// The ID of r1 was mistyped: it is really ID-9. The field holds 1.
$r1b = assigner($db, $clock)->settle(spec(), $keyed('r1', 'ID-9', ['value' => '1']));
check('r1 keeps number 1 once its key is fixed', $r1b['outcome'] === 'held' && $r1b['seq'] === 1);
// Person ID-9 is screened again in another record: they were counted, as 1.
$r2 = assigner($db, $clock)->settle(spec(), $keyed('r2', 'ID-9'));
check('the person of the fixed ID screened again repeats their number (got ' . $r2['outcome'] . ' ' . json_encode([$r2['seq'], $r2['repeatOf']]) . ')',
    $r2['outcome'] === 'repeat' && $r2['repeatOf'] === 1);
// The real ID-1 person (a different person) is screened: never counted before.
$r3 = assigner($db, $clock)->settle(spec(), $keyed('r3', 'ID-1'));
check('the person of the wrong ID, screened for the first time, gets a number of their own (got ' . $r3['outcome'] . ' '
    . json_encode([$r3['seq'], $r3['repeatOf']]) . ')', $r3['outcome'] === 'numbered' && $r3['seq'] === 2);

// The corrected value names a person who holds another number: one person,
// two numbers. Reported, never merged; the old value is let go all the same.
$a = rig($db, $clock);
$a->settle(spec(), $keyed('k1', 'AA'));
$a->settle(spec(), $keyed('k2', 'BB'));
$r = assigner($db, $clock)->settle(spec(), $keyed('k1', 'BB', ['value' => '1']));
check('a key corrected to a person who holds another number: held, and the conflict is said (got '
    . json_encode([$r['outcome'], $r['seq'], isset($r['keyConflict']) ? $r['keyConflict'] : null]) . ')',
    $r['outcome'] === 'held' && $r['seq'] === 1 && !empty($r['rekeyed']) && $r['keyConflict'] === true);
$r = assigner($db, $clock)->settle(spec(), $keyed('k3', 'AA'));
check('and the old value is someone new now', $r['outcome'] === 'numbered' && $r['seq'] === 3);
$r = assigner($db, $clock)->settle(spec(), $keyed('k1', 'BB', ['value' => '1']));
check('a second save of the corrected entry changes nothing more', $r['outcome'] === 'held' && empty($r['rekeyed']));
// A repeat whose key is corrected to a person who holds the same number: no conflict.
$a = rig($db, $clock);
$a->settle(spec(), $keyed('p1', 'CC'));
$a->settle(spec(), $keyed('p2', 'cc '));
$r = assigner($db, $clock)->settle(spec(), $keyed('p2', 'CC', ['value' => '1']));
check('a repeat whose key is only written another way is not re-keyed', $r['outcome'] === 'held' && empty($r['rekeyed']));
// A repeat whose key is corrected to someone counted nowhere: the number it
// repeats is another person's, so that is a conflict too (the audit says the same).
$r = assigner($db, $clock)->settle(spec(), $keyed('p2', 'ZZ', ['value' => '1']));
check('a repeat whose key is corrected to someone counted nowhere: re-keyed, and the conflict is said (got '
    . json_encode([$r['outcome'], isset($r['keyConflict']) ? $r['keyConflict'] : null]) . ')',
    $r['outcome'] === 'held' && $r['repeatOf'] === 1 && !empty($r['rekeyed']) && $r['keyConflict'] === true);
$zz = (new CounterStore($db))->unitOwner(7, 'screen_seq', CounterStore::NO_PART, CounterStore::unitKey(SECRET, 7, 'screen_seq', ['ZZ']));
check('and no person row is made for that value: a repeat holds no number of its own', $zz === null);
// "distinct":"stratum": the person row is the entry's own stratum's.
$a = rig($db, $clock);
$sp = spec(['distinct' => 'stratum']);
$a->settle($sp, $keyed('s1', 'DD', ['stratum' => ['dag' => 'north']]));
assigner($db, $clock)->settle($sp, $keyed('s1', 'EE', ['stratum' => ['dag' => 'north'], 'value' => '1']));
$r = assigner($db, $clock)->settle($sp, $keyed('s2', 'EE', ['stratum' => ['dag' => 'north']]));
check('with "distinct":"stratum", the corrected person of the stratum repeats its number', $r['outcome'] === 'repeat' && $r['repeatOf'] === 1);
$r = assigner($db, $clock)->settle($sp, $keyed('s3', 'EE', ['stratum' => ['dag' => 'south']]));
check('and is someone new in another stratum', $r['outcome'] === 'numbered' && $r['seq'] === 1);

// The wrong value was saved twice before the fix: the second record repeats
// the first's number. Fixing the first record's key keeps that number with
// the wrong value, since the second record still names it (found by the 2.5.x
// random walk, seed 174241: the next record of the wrong value was numbered
// afresh while the second record repeated the old number).
$a = rig($db, $clock);
$a->settle(spec(), $keyed('w1', 'ID-1'));
$r = $a->settle(spec(), $keyed('w2', 'ID-1'));
check('a second record of the wrong ID repeats its number', $r['outcome'] === 'repeat' && $r['repeatOf'] === 1);
$r = assigner($db, $clock)->settle(spec(), $keyed('w1', 'ID-9', ['value' => '1']));
check('the first record\'s key is fixed with no conflict (ID-9 was nobody)', $r['outcome'] === 'held' && !empty($r['rekeyed']) && $r['keyConflict'] === false);
$own = (new CounterStore($db))->unitOwners(7, 'screen_seq', [[CounterStore::NO_PART, CounterStore::unitKey(SECRET, 7, 'screen_seq', ['ID-1'])]]);
$own = array_values($own)[0];
check('the wrong ID keeps number 1 while w2 names it, and its holder now names someone else (owner_unit) ('
    . json_encode($own === null ? null : [$own['record'], $own['seq']]) . ')',
    $own !== null && $own['seq'] === 1 && $own['record'] === 'w1' && $own['owner_unit'] === CounterStore::unitKey(SECRET, 7, 'screen_seq', ['ID-9']));
$r = assigner($db, $clock)->settle(spec(), $keyed('w3', 'ID-1'));
check('so a third record of the wrong ID repeats it as w2 does (got ' . json_encode([$r['outcome'], $r['seq'], $r['repeatOf']]) . ')',
    $r['outcome'] === 'repeat' && $r['repeatOf'] === 1);
$r = assigner($db, $clock)->settle(spec(), $keyed('w4', 'ID-9'));
check('and ID-9 holds number 1 too', $r['outcome'] === 'repeat' && $r['repeatOf'] === 1);
// With "distinct":"stratum", only a record of the same stratum keeps the person.
$a = rig($db, $clock);
$sp = spec(['distinct' => 'stratum']);
$a->settle($sp, $keyed('x1', 'ID-1', ['stratum' => ['dag' => 'north']]));
$r = $a->settle($sp, $keyed('x2', 'ID-1', ['stratum' => ['dag' => 'south']]));
check('another stratum\'s record of the same ID is its own person there', $r['outcome'] === 'numbered' && $r['seq'] === 1);
assigner($db, $clock)->settle($sp, $keyed('x1', 'ID-9', ['stratum' => ['dag' => 'north'], 'value' => '1']));
$r = assigner($db, $clock)->settle($sp, $keyed('x3', 'ID-1', ['stratum' => ['dag' => 'north']]));
check('so fixing the key lets the wrong ID go in its own stratum (got ' . json_encode([$r['outcome'], $r['seq'], $r['repeatOf']]) . ')',
    $r['outcome'] === 'numbered' && $r['seq'] === 2);
$r = assigner($db, $clock)->settle($sp, $keyed('x4', 'ID-1', ['stratum' => ['dag' => 'south']]));
check('and the other stratum\'s person keeps theirs', $r['outcome'] === 'repeat' && $r['repeatOf'] === 1);

// A record that is gone because it was deleted, not renamed: its number is not
// moved to a record whose field shows its text (an import, a copy).
foreach (['yes' => 'foreign', 'unknown' => 'foreign', 'no' => 'moved'] as $log => $want) {
    $a = rig($db, $clock);
    $a->settle(spec(), at('gone1'));
    $asked = [];
    $r = assigner($db, $clock)->settle(spec(), at('new1', ['value' => '1', 'gone' => function ($rec) { return $rec === 'gone1'; },
        'deleted' => function ($rec, $since) use ($log, &$asked) { $asked[] = [$rec, $since]; return $log; }]));
    check('the log says the gone record was deleted: "' . $log . '" -> ' . $want . ' (got ' . $r['outcome'] . ')',
        $r['outcome'] === $want && $asked && $asked[0][0] === 'gone1' && $asked[0][1] === $clock);
}

// The group token: what stands for a Data Access Group in a counter's strata.
$db = new CounterFakeDb();
$st = new CounterStore($db);
check('a group seen for the first time stands for its unique name', $st->groupToken(7, 8729, 'edge_rename', 1) === 'edge_rename');
check('renamed, it still stands for the name it had', $st->groupToken(7, 8729, 'edge_site_moved', 2) === 'edge_rename');
check('another group given that name stands for its id', $st->groupToken(7, 8800, 'edge_rename', 3) === '#8800');
check('another project keeps its own tokens', $st->groupToken(8, 8729, 'other_name', 4) === 'other_name');

// ============================================================================
// 5. A random walk against the ledger's promises
// ============================================================================

/**
 * One walk: a project of a few records, a few people and two groups, saved,
 * deleted, renamed, blanked and typed over at random, with requests that die
 * part way and writes that fail. After every step:
 *   - no number of a stratum is held twice (live or retired entries);
 *   - every number this walk was told it got is new, never one given before;
 *   - a record told "held" holds what it was given;
 *   - "busy" only while a request that died holds the entry, younger than
 *     the stale limit (there is no second request here);
 *   - nothing throws unless a write was made to fail;
 *   - with "key", a person holds one number in a part of the count, and
 *     every repeat names it;
 *   - with nothing made to fail and "from" never moved, each stratum's
 *     numbers are its first numbers with no gap.
 */
function walk($seed, $steps, array $mode)
{
    mt_srand($seed);
    $db = null; $clock = 0;
    rig($db, $clock);
    $fmt = '{dag}-{seq:3}';
    $from = 1;
    $fromMoved = false;
    $gapsAllowed = false;
    $problems = [];
    $recs = [];          // id => ['alive', 'gen', 'dag', 'key', 'counted', 'field']
    $placeGen = [];      // id => gen of the record when its entry was made
    $placeHas = [];      // id => ['seq' => ?int, 'repeatOf' => ?int]
    $told = [];          // stratum => [seq => record]
    $dead = [];          // id => db clock when a request that died claimed it
    $conflicted = [];    // id => true: a save reported "one person, two numbers" for it
    $keyOf = [];         // id => the "key" its entry was numbered or repeated under
    $renamedAway = [];   // id => true: the record was renamed, so its log shows no delete
    $hasLog = $seed % 2 === 0;   // half the walks read REDCap's log ("deleted"), half have none
    $trace = [];         // the last steps, for a walk that breaks a promise (UV_WALK_TRACE=1)
    $renamedFrom = [];   // new id => the id it was renamed from
    $nextId = 1;
    $people = ['P1', 'P2', 'P3', 'P4', 'P5', 'P6'];
    $groups = ['north', 'south'];
    $newRecord = function () use (&$recs, &$nextId, $people, $groups) {
        $id = 'r' . $nextId++;
        $recs[$id] = ['alive' => true, 'gen' => 1, 'dag' => $groups[mt_rand(0, 1)], 'key' => $people[mt_rand(0, count($people) - 1)],
                      'counted' => mt_rand(0, 4) > 0, 'field' => ''];
        return $id;
    };
    for ($i = 0; $i < 4; $i++) $newRecord();

    $strat = function ($dag) use ($mode) { return $mode['scope'] === 'dag' ? ['dag' => $dag] : []; };
    for ($step = 0; $step < $steps; $step++) {
        $ids = array_keys($recs);
        $id = $ids[mt_rand(0, count($ids) - 1)];
        $op = mt_rand(0, 99);
        $what = '';
        $o = null;
        if ($op < 50) {
            // A save of the record's form.
            if (!$recs[$id]['alive']) continue;
            $rec = $recs[$id];
            $what = 'save ' . $id;
            $fail = null;
            if (mt_rand(0, 19) === 0) {
                $fail = ['INSERT INTO uv_counter ', 'UPDATE uv_counter_entry SET seq', 'UPDATE uv_counter_entry e JOIN', 'INSERT INTO uv_counter_unit '][mt_rand(0, 3)];
                $db->failNext[$fail] = new \RuntimeException('injected: ' . $fail);
            }
            $labelOf = function ($seq, $repeat) use ($fmt, $rec, $mode) {
                if ($repeat && $mode['repeat'] === 'none') return null;
                return AnnotationRules::counterText($fmt, $seq, $rec['dag']);
            };
            $at = at($id, [
                'counted' => $rec['counted'], 'value' => trim($rec['field']),
                'stratum' => $strat($rec['dag']),
                'key' => $mode['key'] ? [$rec['key']] : null,
                'label' => $labelOf,
                'ended' => function (array $entry) use ($id, &$placeGen, &$recs) {
                    return (isset($placeGen[$id]) && $placeGen[$id] !== $recs[$id]['gen']) ? 'yes' : 'no';
                },
                'gone' => function ($other) use (&$recs) { return !isset($recs[$other]) || !$recs[$other]['alive']; },
            ] + ($hasLog ? ['deleted' => function ($other) use (&$renamedAway) { return isset($renamedAway[$other]) ? 'no' : 'yes'; }] : []));
            $sp = spec(['from' => $from, 'distinct' => $mode['key'] ? $mode['distinct'] : null,
                        'parse' => function ($t) use ($fmt) { return AnnotationRules::counterNumber($fmt, $t); }]);
            $before = array_keys($db->entry);
            try {
                $r = assigner($db, $clock)->settle($sp, $at);
            } catch (\Throwable $e) {
                if ($fail === null) $problems[] = "step $step $what threw " . get_class($e) . ': ' . $e->getMessage();
                $trace[] = "$step $what key=" . $rec['key'] . ' threw (' . $e->getMessage() . ')';
                $gapsAllowed = true;
                unset($db->failNext[$fail]);
                continue;
            }
            if ($fail !== null && isset($db->failNext[$fail])) unset($db->failNext[$fail]);
            elseif ($fail !== null) $gapsAllowed = true;
            $o = $r['outcome'];
            if (!empty($r['retired'])) { unset($placeGen[$id], $placeHas[$id], $conflicted[$id]); }
            if ($o === 'moved') {
                // the entry that left another record: the rename's, or (with no log) any gone record's that showed this text
                $old = null;
                foreach (array_diff($before, array_keys($db->entry)) as $ek) {
                    if (explode('|', $ek)[2] !== $id) $old = explode('|', $ek)[2];
                }
                if ($old !== null) {
                    foreach (['conflicted', 'keyOf'] as $mapName) {
                        unset(${$mapName}[$id]);
                        if (isset(${$mapName}[$old])) { ${$mapName}[$id] = ${$mapName}[$old]; unset(${$mapName}[$old]); }
                    }
                    unset($placeGen[$old], $placeHas[$old]);
                }
                unset($renamedFrom[$id]);
            }
            if (!empty($r['keyConflict'])) $conflicted[$id] = true;
            if (!empty($r['rekeyed'])) $keyOf[$id] = $rec['key'];
            if (in_array($o, ['numbered', 'repeat', 'adopted'], true)) $keyOf[$id] = $rec['key'];
            if (!empty($r['retired']) && $o !== 'numbered' && $o !== 'repeat') unset($keyOf[$id]);
            $trace[] = "$step $what key=" . $rec['key'] . ' field="' . $rec['field'] . '" -> ' . $o . ' ' . json_encode([$r['seq'], $r['repeatOf']])
                . (!empty($r['rekeyed']) ? ' rekeyed' : '') . (!empty($r['keyConflict']) ? ' CONFLICT' : '') . (!empty($r['retired']) ? ' retired' : '');
            $GLOBALS['walkSeen'][$o] = (isset($GLOBALS['walkSeen'][$o]) ? $GLOBALS['walkSeen'][$o] : 0) + 1;
            if (!empty($r['retired'])) $GLOBALS['walkSeen']['(retired)'] = (isset($GLOBALS['walkSeen']['(retired)']) ? $GLOBALS['walkSeen']['(retired)'] : 0) + 1;
            $stratum = bin2hex(CounterStore::stratumKey(SECRET, 7, 'screen_seq', $strat($rec['dag'])));
            if ($o === 'numbered') {
                if (isset($told[$stratum][$r['seq']])) {
                    $problems[] = "step $step $what was given " . $r['seq'] . ', already given to ' . $told[$stratum][$r['seq']];
                }
                $told[$stratum][$r['seq']] = $id;
            }
            if ($o === 'held' && isset($placeHas[$id]) && ($placeHas[$id]['seq'] !== $r['seq'] || $placeHas[$id]['repeatOf'] !== $r['repeatOf'])) {
                $problems[] = "step $step $what held " . json_encode([$r['seq'], $r['repeatOf']]) . ' but was given ' . json_encode($placeHas[$id]);
            }
            if ($o === 'busy') {
                $age = isset($dead[$id]) ? $clock - $dead[$id] : null;
                if ($age === null || $age >= CounterAssigner::STALE_CLAIM_SECONDS) {
                    $problems[] = "step $step $what was busy with no request holding it (" . json_encode($age) . ')';
                }
            }
            if (in_array($o, ['numbered', 'repeat', 'moved', 'adopted'], true)) {
                $placeGen[$id] = $rec['gen'];
                $placeHas[$id] = ['seq' => $r['seq'], 'repeatOf' => $r['repeatOf']];
                unset($dead[$id]);
            }
            if (in_array($o, ['numbered', 'repeat', 'held'], true) && trim($recs[$id]['field']) === '' && $r['label'] !== null) {
                $recs[$id]['field'] = $r['label'];     // the module writes a blank field only
            }
        } elseif ($op < 58) {
            $what = 'blank ' . $id;
            $recs[$id]['field'] = '';
        } elseif ($op < 63) {
            $what = 'type over ' . $id;
            // junk, or the text another record of the project shows (a copy)
            $shown = [];
            foreach ($recs as $oid => $o2) if ($oid !== $id && $o2['alive'] && trim($o2['field']) !== '') $shown[] = $o2['field'];
            $pool = array_merge(['n/a', '99999', 'x-001', ''], $shown);
            $recs[$id]['field'] = $pool[mt_rand(0, count($pool) - 1)];
        } elseif ($op < 70) {
            $what = 'delete ' . $id;
            if (!$recs[$id]['alive']) {
                // Made again under the same id: a new record, a new person maybe.
                $recs[$id] = ['alive' => true, 'gen' => $recs[$id]['gen'] + 1, 'dag' => $groups[mt_rand(0, 1)],
                              'key' => $people[mt_rand(0, count($people) - 1)], 'counted' => mt_rand(0, 4) > 0, 'field' => ''];
                unset($renamedAway[$id]);
                $what = 'make again ' . $id;
            } else {
                $recs[$id]['alive'] = false;
            }
        } elseif ($op < 74) {
            if (!$recs[$id]['alive'] || trim($recs[$id]['field']) === '') continue;
            $new = 'r' . $nextId++;
            $what = 'rename ' . $id . ' to ' . $new;
            $recs[$new] = $recs[$id];
            $recs[$id]['alive'] = false;
            // The ledger's entry stays under the old id until the new id is saved
            // and its field's text moves it there ("moved"); what the walk knows of
            // that entry moves then too. The old id's log shows no delete.
            $renamedFrom[$new] = $id;
            $renamedAway[$id] = true;
        } elseif ($op < 80) {
            $what = 'new record';
            $newRecord();
        } elseif ($op < 84) {
            $c = mt_rand(0, 2);
            if ($c === 0) $recs[$id]['counted'] = !$recs[$id]['counted'];
            elseif ($c === 1) $recs[$id]['dag'] = $groups[mt_rand(0, 1)];
            else $recs[$id]['key'] = $people[mt_rand(0, count($people) - 1)];   // a "key" typed wrong, corrected
            $what = ['"when" of ', 'group of ', 'key corrected on '][$c] . $id . ($c === 2 ? ' to ' . $recs[$id]['key'] : '');
        } elseif ($op < 88) {
            // A request that claimed the entry and died.
            if (!$recs[$id]['alive'] || isset($placeHas[$id])) continue;
            $tok = substr(hash('sha256', $seed . '|' . $step), 0, 8);
            $st = CounterStore::stratumKey(SECRET, 7, 'screen_seq', $strat($recs[$id]['dag']));
            if ((new CounterStore($db))->claimEntry(7, 'screen_seq', $id, 0, 0, $st, 'ghost', 'save', $tok, $clock)) {
                $dead[$id] = $clock;
                $what = 'a request claims ' . $id . ' and dies';
            }
        } elseif ($op < 97) {
            $what = 'time passes';
            $clock += mt_rand(1, 200);
        } else {
            $what = '"from" raised';
            $from += mt_rand(1, 50);
            $fromMoved = true;
        }

        // The ledger's promises, read from its tables.
        $held = [];
        $rows = array_merge(array_values($db->entry), $db->retired);
        foreach ($rows as $row) {
            if ($row['seq'] === null) continue;
            $k = bin2hex($row['stratum_key']) . '|' . $row['seq'];
            if (isset($held[$k])) $problems[] = "after step $step ($what) number " . $row['seq'] . ' is held twice';
            $held[$k] = true;
        }
        if ($mode['key']) {
            $seqOf = [];
            foreach ($db->unit as $uk => $u) if ($u['seq'] !== null) $seqOf[$uk] = $u['seq'];
            foreach ($db->entry as $ek => $row) {
                if ($row['unit_key'] === null || !in_array($row['status'], [CounterStore::STATUS_ASSIGNED, CounterStore::STATUS_REPEAT], true)) continue;
                // a "key" changed after numbering to a person who holds another number: reported, never merged
                if (isset($conflicted[explode('|', $ek)[2]])) continue;
                $part = $mode['distinct'] === 'stratum' ? $row['stratum_key'] : CounterStore::NO_PART;
                $uk = '7|screen_seq|' . $part . '|' . $row['unit_key'];
                $num = $row['status'] === CounterStore::STATUS_ASSIGNED ? (int) $row['seq'] : (int) $row['repeat_of'];
                if (!isset($seqOf[$uk])) {
                    if ($row['status'] === CounterStore::STATUS_ASSIGNED) $problems[] = "after step $step ($what) an entry numbers a person with no person row";
                } elseif ($seqOf[$uk] !== $num) {
                    $problems[] = "after step $step ($what) a person holds " . $seqOf[$uk] . ' and an entry of theirs ' . $num;
                }
            }
        }
        if ($o === null) $trace[] = "$step $what";
        if ($problems) {
            if (getenv('UV_WALK_TRACE')) $problems[] = "
    " . implode("
    ", array_slice($trace, -max(25, (int) getenv("UV_WALK_TRACE"))));
            break;
        }
        $o = null;
    }
    if (!$problems && !$gapsAllowed && !$fromMoved) {
        foreach ($db->counter as $k => $next) {
            $given = 0;
            $sk = substr($k, strlen('7|screen_seq|'));
            foreach (array_merge(array_values($db->entry), $db->retired) as $row) {
                if ($row['seq'] !== null && $row['stratum_key'] === $sk) $given++;
            }
            if ($next - 1 !== $given) $problems[] = 'a stratum gave numbers up to ' . ($next - 1) . ' but holds ' . $given . ' of them';
        }
    }
    return $problems;
}

$seeds = isset($argv[1]) ? max(1, (int) $argv[1]) : 60;
$steps = isset($argv[2]) ? max(10, (int) $argv[2]) : 400;
$modes = [
    'no key, one count'            => ['scope' => 'project', 'key' => false, 'distinct' => null, 'repeat' => 'same'],
    'no key, a count per group'    => ['scope' => 'dag', 'key' => false, 'distinct' => null, 'repeat' => 'same'],
    'key, one count'               => ['scope' => 'project', 'key' => true, 'distinct' => 'counter', 'repeat' => 'same'],
    'key, once in each group'      => ['scope' => 'dag', 'key' => true, 'distinct' => 'stratum', 'repeat' => 'same'],
    'key, repeats left blank'      => ['scope' => 'dag', 'key' => true, 'distinct' => 'counter', 'repeat' => 'none'],
];
$t0 = microtime(true);
$walkSeen = [];
$only = getenv("UV_WALK_ONLY") ? explode(":", getenv("UV_WALK_ONLY"), 2) : null;   // "seed:mode name": one walk, to trace it
if ($only !== null) {
    foreach (walk((int) $only[0], $steps, $modes[$only[1]]) as $p) echo $p, "
";
    exit(0);
}
foreach ($modes as $name => $mode) {
    $first = null;
    $bad = 0;
    for ($s = 1; $s <= $seeds; $s++) {
        $pr = walk($s * 7919 + strlen($name), $steps, $mode);
        if ($pr) { $bad++; if ($first === null) $first = 'seed ' . ($s * 7919 + strlen($name)) . ': ' . implode(' | ', array_slice($pr, 0, 3)); }
    }
    check('random walk, ' . $name . ': ' . $seeds . ' walks of ' . $steps . ' steps keep every promise (' . $bad . ' did not; first: ' . $first . ')', $bad === 0);
}

ksort($walkSeen);
check('the random walks reach every outcome a save can have (saw ' . json_encode($walkSeen) . ')',
    count(array_intersect(array_keys($walkSeen), ['numbered', 'held', 'repeat', 'moved', 'foreign', 'not-counted', 'busy', '(retired)'])) === 8);
echo "counter_edge_php: $n checks, $fails failure(s) (" . round(microtime(true) - $t0, 1) . " s of random walks)\n";
exit($fails ? 1 : 0);
}
