<?php
/**
 * counter_php.php — @UVCOUNTER: the tag's parser and checker, the ledger's
 * keys, and CounterAssigner's flow against an in-memory ledger.
 *
 * The ledger here (CounterFakeDb) answers the statements CounterStore sends
 * and nothing else: a statement it does not know fails the test. It keeps the
 * tables' keys (an INSERT on a key already there throws, as InnoDB does) and
 * gives LAST_INSERT_ID(expr) the meaning MySQL gives it. What it cannot show
 * is two requests at once; tests/mysql/cases/counter.php runs those against
 * real servers.
 *
 * Run:  php tests/counter_php.php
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

namespace CounterTest {

use INSPIRE\UniversalValidator\AnnotationRules;
use INSPIRE\UniversalValidator\Scan\CounterAssigner;
use INSPIRE\UniversalValidator\Scan\CounterStore;
use INSPIRE\UniversalValidator\Scan\ScanStoreUnavailable;

$n = 0;
$fails = 0;
function check($label, $ok)
{
    global $n, $fails;
    $n++;
    if (!$ok) { $fails++; echo "FAIL: $label\n"; }
}

$SECRET = str_repeat('k', 40);
$OTHER = str_repeat('z', 40);

/** A ledger, an assigner on it, and a clock the test moves. */
function rig($secret, &$db, &$clock)
{
    $db = new CounterFakeDb();
    $clock = 1000;
    // The database's clock is the test's clock too (claims are timed by it).
    $db->clock = function () use (&$clock) { return $clock; };
    $n = 0;
    return new CounterAssigner(new CounterStore($db), $secret,
        function () use (&$clock) { return $clock; },
        function () use (&$n) { $n++; return str_pad((string) $n, 8, '0', STR_PAD_LEFT); });
}

function at($record, array $extra = [])
{
    return $extra + ['pid' => 7, 'record' => (string) $record, 'event' => 0, 'instance' => 0,
        'stratum' => [], 'key' => null, 'marks' => [], 'username' => 'alice', 'source' => CounterStore::SOURCE_SAVE];
}

function spec(array $extra = [])
{
    return $extra + ['counter' => 'screen_seq', 'from' => 1, 'distinct' => null, 'caseSensitive' => false];
}

// ---- 1. the tag ------------------------------------------------------------

$p = function ($s) { $f = AnnotationRules::parseAllTags($s); return $f[0]; };

$f = $p('@UVCOUNTER');
check('bare tag: a counter of every record', !isset($f['error']) && $f['type'] === 'counter' && count($f) === 1);
$f = $p('@UVCOUNTER={"when":"[eligible]=\'1\'","scope":"dag","key":["Study_ID"],"distinct":"stratum","repeat":"none",'
    . '"with":["clinic"],"each":"event","from":0,"format":"{dag}-{seq:4}","caseSensitive":true}');
check('every key is kept under its own rule key', !isset($f['error'])
    && $f['counterWhen'] === "[eligible]='1'" && $f['counterScope'] === ['dag'] && $f['counterKey'] === ['study_id']
    && $f['counterDistinct'] === 'stratum' && $f['counterRepeat'] === 'none' && $f['counterWith'] === ['clinic']
    && $f['counterEach'] === 'event' && $f['counterFrom'] === 0 && $f['counterFormat'] === '{dag}-{seq:4}'
    && $f['counterCase'] === true && !isset($f['when']) && !isset($f['caseSensitive']));
check('scope list kept in order', $p('@UVCOUNTER={"scope":["user","dag"]}')['counterScope'] === ['user', 'dag']);

$refused = [
    '@UVCOUNTER=5' => 'takes no value',
    '@UVCOUNTER={"from":}' => 'does not parse',
    '@UVCOUNTER=["a"]' => 'takes no value',
    '@UVCOUNTER={"nope":1}' => 'unknown @UVCOUNTER option',
    '@UVCOUNTER={"blockSave":"hard"}' => 'unknown @UVCOUNTER option',
    '@UVCOUNTER={"when":5}' => '"when" condition',
    '@UVCOUNTER={"when":"[a]=\'1\' && [b]=\'2\'"}' => 'write "and" instead',
    '@UVCOUNTER={"key":"study_id"}' => '"key" must be a list',
    '@UVCOUNTER={"key":[]}' => 'non-empty list',
    '@UVCOUNTER={"key":["a","b","c","d","e","f"]}' => 'limited to 5',
    '@UVCOUNTER={"key":["a","a"]}' => 'twice',
    '@UVCOUNTER={"key":["9a"]}' => 'not a valid REDCap field name',
    '@UVCOUNTER={"key":["a"],"with":["a"]}' => 'a',
    '@UVCOUNTER={"distinct":"stratum"}' => 'key',
    '@UVCOUNTER={"repeat":"none"}' => 'key',
    '@UVCOUNTER={"key":["a"],"distinct":"all"}' => 'distinct',
    '@UVCOUNTER={"key":["a"],"repeat":"twice"}' => 'repeat',
    '@UVCOUNTER={"caseSensitive":"yes"}' => 'caseSensitive',
    '@UVCOUNTER={"scope":"site"}' => 'scope',
    '@UVCOUNTER={"scope":["dag","dag"]}' => 'scope',
    '@UVCOUNTER={"scope":["project","dag"]}' => 'project',
    '@UVCOUNTER={"each":"form"}' => 'each',
    '@UVCOUNTER={"from":-1}' => '"from"',
    '@UVCOUNTER={"from":"1"}' => '"from"',
    '@UVCOUNTER={"from":1.5}' => '"from"',
    '@UVCOUNTER={"from":1000000001}' => '"from"',
    '@UVCOUNTER={"format":"S"}' => '{seq}',
    '@UVCOUNTER={"format":"{seq}{seq}"}' => '{seq}',
    '@UVCOUNTER={"format":"{seq:13}"}' => '12',
    '@UVCOUNTER={"format":"{seq}-{site}"}' => '"format"',
    '@UVCOUNTER={"format":"{dag}{dag}{seq}"}' => '{dag}',
];
foreach ($refused as $tag => $says) {
    $f = $p($tag);
    check('refused: ' . $tag, isset($f['error']) && strpos($f['error'], $says) !== false);
}
check('refused: a format over 100 characters', isset($p('@UVCOUNTER={"format":"' . str_repeat('x', 100) . '{seq}"}')['error']));
check('refused: a control character in format', isset($p('@UVCOUNTER={"format":"S{seq}\\u0007"}')['error']));
check('kept: from at its largest', !isset($p('@UVCOUNTER={"from":1000000000}')['error']));
check('the checker and the ledger share one largest "from"', CounterStore::MAX_FROM === AnnotationRules::MAX_COUNTER_FROM);

// The text written.
check('counterText: the bare number', AnnotationRules::counterText(null, 7) === '7');
check('counterText: padded', AnnotationRules::counterText('S{seq:4}', 7) === 'S0007');
check('counterText: a number wider than the pad is not cut', AnnotationRules::counterText('{seq:2}', 12345) === '12345');
check('counterText: the group name', AnnotationRules::counterText('{dag}-{seq}', 3, 'site_a') === 'site_a-3');

// ---- 2. keys ---------------------------------------------------------------

$s1 = CounterStore::stratumKey($SECRET, 7, 'c', ['dag' => '12', 'user' => 'alice']);
check('stratum key: 16 bytes', strlen($s1) === 16);
check('stratum key: the order of the parts does not matter', $s1 === CounterStore::stratumKey($SECRET, 7, 'c', ['user' => 'alice', 'dag' => '12']));
check('stratum key: another value, another key', $s1 !== CounterStore::stratumKey($SECRET, 7, 'c', ['dag' => '13', 'user' => 'alice']));
check('stratum key: another project, another key', $s1 !== CounterStore::stratumKey($SECRET, 8, 'c', ['dag' => '12', 'user' => 'alice']));
check('stratum key: another counter, another key', $s1 !== CounterStore::stratumKey($SECRET, 7, 'd', ['dag' => '12', 'user' => 'alice']));
check('stratum key: another secret, another key', $s1 !== CounterStore::stratumKey($OTHER, 7, 'c', ['dag' => '12', 'user' => 'alice']));
check('stratum key: "with" order matters', CounterStore::stratumKey($SECRET, 7, 'c', ['with' => ['a', 'b']])
    !== CounterStore::stratumKey($SECRET, 7, 'c', ['with' => ['b', 'a']]));
$threw = false;
try { CounterStore::stratumKey('short', 7, 'c', []); } catch (\RuntimeException $e) { $threw = true; }
check('no key from a short secret, never an unkeyed one', $threw);

$u = CounterStore::unitKey($SECRET, 7, 'c', [' AB12 ']);
check('unit key: trimmed and case-folded by default', $u === CounterStore::unitKey($SECRET, 7, 'c', ['ab12']));
check('unit key: case kept when asked', CounterStore::unitKey($SECRET, 7, 'c', ['AB12'], true) !== CounterStore::unitKey($SECRET, 7, 'c', ['ab12'], true));
check('unit key: null when a value is blank', CounterStore::unitKey($SECRET, 7, 'c', ['x', '  ']) === null);
check('unit key: null with no values', CounterStore::unitKey($SECRET, 7, 'c', []) === null);
check('unit key: numbers compare as numbers on a number field', CounterStore::unitKey($SECRET, 7, 'c', ['007'], false, ['point'])
    === CounterStore::unitKey($SECRET, 7, 'c', ['7'], false, ['point']));
check('key print: 8 hex characters, another for another secret',
    preg_match('/^[0-9a-f]{8}$/', CounterStore::keyPrintOf($SECRET)) === 1 && CounterStore::keyPrintOf($SECRET) !== CounterStore::keyPrintOf($OTHER));

// ---- 3. numbering ----------------------------------------------------------

$a = rig($SECRET, $db, $clock);
$r1 = $a->number(spec(), at('1'));
$r2 = $a->number(spec(), at('2'));
$r3 = $a->number(spec(), at('3'));
check('numbers 1, 2, 3 in the order of the saves', $r1['outcome'] === 'numbered' && $r1['seq'] === 1
    && $r2['seq'] === 2 && $r3['seq'] === 3 && $r3['label'] === '3');
$again = $a->number(spec(), at('2'));
check('a second save of a numbered record keeps its number', $again['outcome'] === 'held' && $again['seq'] === 2 && $again['label'] === '2');
check('and takes no new number', $a->number(spec(), at('4'))['seq'] === 4);
check('the entry records who saved and how', $db->entry['7|screen_seq|1|0|0']['username'] === 'alice'
    && $db->entry['7|screen_seq|1|0|0']['source'] === CounterStore::SOURCE_SAVE);

$a = rig($SECRET, $db, $clock);
check('"from" is the first number', $a->number(spec(['from' => 100]), at('1'))['seq'] === 100
    && $a->number(spec(['from' => 100]), at('2'))['seq'] === 101);
$a = rig($SECRET, $db, $clock);
check('"from" 0 is a first number', $a->number(spec(['from' => 0]), at('1'))['seq'] === 0);

$a = rig($SECRET, $db, $clock);
$label = function ($seq, $repeat) { return AnnotationRules::counterText('S{seq:4}', $seq); };
$r = $a->number(spec(), at('1', ['label' => $label]));
check('the label is the text the field gets, and the ledger keeps it', $r['label'] === 'S0001'
    && $db->entry['7|screen_seq|1|0|0']['label'] === 'S0001');
check('a held entry answers its kept label', $a->number(spec(), at('1'))['label'] === 'S0001');

// Strata.
$a = rig($SECRET, $db, $clock);
$siteA = ['dag' => 'site_a'];
$siteB = ['dag' => 'site_b'];
$x1 = $a->number(spec(), at('1', ['stratum' => $siteA]));
$x2 = $a->number(spec(), at('2', ['stratum' => $siteB]));
$x3 = $a->number(spec(), at('3', ['stratum' => $siteA]));
check('each stratum counts on its own', $x1['seq'] === 1 && $x2['seq'] === 1 && $x3['seq'] === 2);
check('two strata, two rows of the counter table', count($db->counter) === 2);

// Each event, each instance.
$a = rig($SECRET, $db, $clock);
$e1 = $a->number(spec(), at('1', ['event' => 41]));
$e2 = $a->number(spec(), at('1', ['event' => 42]));
$i2 = $a->number(spec(), at('1', ['event' => 42, 'instance' => 2]));
check('one record, numbered per event and per instance', $e1['seq'] === 1 && $e2['seq'] === 2 && $i2['seq'] === 3);

// ---- 4. one person counted once ("key") ---------------------------------------

$a = rig($SECRET, $db, $clock);
$k1 = $a->number(spec(), at('1', ['key' => ['N-77']]));
$k2 = $a->number(spec(), at('2', ['key' => ['n-77 ']]));
$k3 = $a->number(spec(), at('3', ['key' => ['N-78']]));
check('a person screened twice gets the first number again', $k1['seq'] === 1 && $k2['outcome'] === 'repeat'
    && $k2['repeatOf'] === 1 && $k2['seq'] === null && $k2['label'] === '1');
check('and takes no number: the next person is 2', $k3['seq'] === 2);
check('the repeat entry holds no number of its own', $db->entry['7|screen_seq|2|0|0']['seq'] === null
    && $db->entry['7|screen_seq|2|0|0']['status'] === CounterStore::STATUS_REPEAT);
check('a repeat answers held on the next save', $a->number(spec(), at('2', ['key' => ['N-77']]))['outcome'] === 'held');

$a = rig($SECRET, $db, $clock);
$none = function ($seq, $repeat) { return $repeat ? null : (string) $seq; };
$a->number(spec(), at('1', ['key' => ['N-77'], 'label' => $none]));
$rn = $a->number(spec(), at('2', ['key' => ['N-77'], 'label' => $none]));
check('"repeat":"none": a repeat writes nothing', $rn['outcome'] === 'repeat' && $rn['label'] === null);

$a = rig($SECRET, $db, $clock);
$a->number(spec(), at('1', ['key' => ['N-77'], 'stratum' => $siteA]));
$c2 = $a->number(spec(), at('2', ['key' => ['N-77'], 'stratum' => $siteB]));
check('"distinct":"counter": a person counted at one site is a repeat at another', $c2['outcome'] === 'repeat');
$a = rig($SECRET, $db, $clock);
$a->number(spec(['distinct' => 'stratum']), at('1', ['key' => ['N-77'], 'stratum' => $siteA]));
$s2 = $a->number(spec(['distinct' => 'stratum']), at('2', ['key' => ['N-77'], 'stratum' => $siteB]));
$s3 = $a->number(spec(['distinct' => 'stratum']), at('3', ['key' => ['N-77'], 'stratum' => $siteA]));
check('"distinct":"stratum": counted once in each stratum', $s2['outcome'] === 'numbered' && $s2['seq'] === 1
    && $s3['outcome'] === 'repeat' && $s3['repeatOf'] === 1);

$a = rig($SECRET, $db, $clock);
$cs1 = $a->number(spec(['caseSensitive' => true]), at('1', ['key' => ['ab']]));
$cs2 = $a->number(spec(['caseSensitive' => true]), at('2', ['key' => ['AB']]));
check('"caseSensitive": AB and ab are two people', $cs2['outcome'] === 'numbered' && $cs2['seq'] === 2);

$a = rig($SECRET, $db, $clock);
$b = $a->number(spec(), at('1', ['key' => ['  ']]));
check('a blank key: not counted yet, no claim, no number', $b['outcome'] === 'blank-key' && !$db->entry && !$db->counter);

// ---- 5. secrets, claims, failures ------------------------------------------------

$a = rig($SECRET, $db, $clock);
$a->number(spec(), at('1'));
$other = new CounterAssigner(new CounterStore($db), $OTHER);
check('a counter started under one secret is paused under another', $other->number(spec(), at('2'))['outcome'] === 'paused'
    && !isset($db->entry['7|screen_seq|2|0|0']));
check('and numbers again when the first secret is back', $a->number(spec(), at('2'))['seq'] === 2);

// A fresh claim of another request: busy. A stale one: taken over.
$a = rig($SECRET, $db, $clock);
$db->entry['7|screen_seq|9|0|0'] = ['seq' => null, 'repeat_of' => null, 'status' => CounterStore::STATUS_CLAIMING,
    'stratum_key' => '', 'source' => 'save', 'username' => 'bob', 'claim_token' => 'deadbeef', 'claimed_at' => 990,
    'assigned_at' => 0, 'unit_key' => null, 'label' => null];
check('another request numbering the entry right now: busy', $a->number(spec(), at('9'))['outcome'] === 'busy');
$clock = 990 + CounterAssigner::STALE_CLAIM_SECONDS;
$t = $a->number(spec(), at('9'));
check('a claim older than the stale limit is taken over', $t['outcome'] === 'numbered' && $t['seq'] === 1);

// A claim with a number but no assignment (died between allocate and assign) is never reused.
$a = rig($SECRET, $db, $clock);
$db->entry['7|screen_seq|9|0|0'] = ['seq' => '5', 'repeat_of' => null, 'status' => CounterStore::STATUS_CLAIMING,
    'stratum_key' => '', 'source' => 'save', 'username' => 'bob', 'claim_token' => 'deadbeef', 'claimed_at' => 0,
    'assigned_at' => 0, 'unit_key' => null, 'label' => null];
check('a claim that holds a number is busy, however old', $a->number(spec(), at('9'))['outcome'] === 'busy');

// Void and deleted entries are not counted again.
foreach ([CounterStore::STATUS_VOID, CounterStore::STATUS_DELETED] as $st) {
    $a = rig($SECRET, $db, $clock);
    $db->entry['7|screen_seq|9|0|0'] = ['seq' => '3', 'repeat_of' => null, 'status' => $st, 'stratum_key' => '',
        'source' => 'save', 'username' => '', 'claim_token' => 'x', 'claimed_at' => 0, 'assigned_at' => 0, 'unit_key' => null, 'label' => '3'];
    check('a ' . $st . ' entry is not counted again', $a->number(spec(), at('9'))['outcome'] === 'void' && !$db->counter);
}

// The number could not be taken: both claims given back, the next save tries again.
$a = rig($SECRET, $db, $clock);
$db->failNext['INSERT INTO uv_counter '] = new ScanStoreUnavailable('deadlock');
$threw = false;
try { $a->number(spec(), at('1', ['key' => ['N-1']])); } catch (ScanStoreUnavailable $e) { $threw = true; }
check('a failed allocation throws', $threw);
check('and leaves no claim on the entry or the person', !$db->entry && !$db->unit);
check('the next save numbers it', $a->number(spec(), at('1', ['key' => ['N-1']]))['seq'] === 1);

// No LAST_INSERT_ID: never a guessed number.
$a = rig($SECRET, $db, $clock);
$db->noLastId = true;
$threw = false;
try { $a->number(spec(), at('1')); } catch (ScanStoreUnavailable $e) { $threw = true; }
check('a number the database did not report is never guessed', $threw && !$db->entry);
$a = rig($SECRET, $db, $clock);
$db->staleLastId = 0;
$threw = false;
try { $a->number(spec(['from' => 5]), at('1')); } catch (ScanStoreUnavailable $e) { $threw = true; }
check('a number below the start, as a stale LAST_INSERT_ID gives, is never taken', $threw && !$db->entry);

// A claim the database refuses for another reason is an error, never a lost race.
$a = rig($SECRET, $db, $clock);
$db->failNext['INSERT INTO uv_counter_entry'] = new \RuntimeException('Lock wait timeout exceeded', 1205);
$threw = false;
try { $a->number(spec(), at('1')); } catch (\RuntimeException $e) { $threw = strpos($e->getMessage(), 'Lock wait') !== false; }
check('a claim refused by a lock wait throws, not busy', $threw);
// Another request's claim on the entry is not this one's.
$a = rig($SECRET, $db, $clock);
$st = new CounterStore($db);
check('a claim on an entry another request claimed is refused', $st->claimEntry(7, 'screen_seq', '3', 0, 0, str_repeat("\0", 16), 'bob', 'save', 'aaaaaaaa', $clock) === true
    && $st->claimEntry(7, 'screen_seq', '3', 0, 0, str_repeat("\0", 16), 'cat', 'save', 'bbbbbbbb', $clock) === false);

// The person's own entry died before its number: the claim on the person is taken over once.
$a = rig($SECRET, $db, $clock);
$unit = CounterStore::unitKey($SECRET, 7, 'screen_seq', ['N-5']);
$db->unit['7|screen_seq|' . CounterStore::NO_PART . '|' . $unit] = ['record' => '4', 'event_id' => 0, 'instance' => 0, 'seq' => null, 'retired' => 0];
$o = $a->number(spec(), at('5', ['key' => ['N-5']]));
check('a person claimed by an entry that is gone is claimed again', $o['outcome'] === 'numbered' && $o['seq'] === 1
    && $db->unit['7|screen_seq|' . CounterStore::NO_PART . '|' . $unit]['record'] === '5'
    && $db->unit['7|screen_seq|' . CounterStore::NO_PART . '|' . $unit]['seq'] === 1);

// The person's own entry is still being numbered (a fresh claim): busy, and this claim is given back.
$a = rig($SECRET, $db, $clock);
$db->unit['7|screen_seq|' . CounterStore::NO_PART . '|' . $unit] = ['record' => '4', 'event_id' => 0, 'instance' => 0, 'seq' => null, 'retired' => 0];
$db->entry['7|screen_seq|4|0|0'] = ['seq' => null, 'repeat_of' => null, 'status' => CounterStore::STATUS_CLAIMING,
    'stratum_key' => '', 'source' => 'save', 'username' => 'bob', 'claim_token' => 'deadbeef', 'claimed_at' => $clock,
    'assigned_at' => 0, 'unit_key' => null, 'label' => null];
$w = $a->number(spec(), at('5', ['key' => ['N-5']]));
check('a person whose first entry is being numbered right now: busy, claim given back', $w['outcome'] === 'busy'
    && !isset($db->entry['7|screen_seq|5|0|0']) && !$db->counter);

// A value too long for its column is refused, never cut.
$a = rig($SECRET, $db, $clock);
$threw = false;
try { $a->number(spec(), at(str_repeat('r', 401))); } catch (\InvalidArgumentException $e) { $threw = true; }
check('a record id longer than its column is refused', $threw && !$db->entry);
$a = rig($SECRET, $db, $clock);
$threw = false;
try { $a->number(spec(), at('1', ['label' => function () { return str_repeat('x', 401); }])); } catch (\InvalidArgumentException $e) { $threw = true; }
check('a label longer than its column is refused', $threw);

// What the ledger never holds in clear.
$a = rig($SECRET, $db, $clock);
$a->number(spec(), at('1', ['key' => ['SECRET-ID-1'], 'stratum' => ['with' => ['clinic-north']]]));
$dump = serialize([$db->def, $db->counter, $db->entry, $db->unit]);
check('no key or with value is kept in clear', strpos($dump, 'SECRET-ID-1') === false && stripos($dump, 'secret-id-1') === false
    && strpos($dump, 'clinic-north') === false);

// ---- red-team regressions (2026-11-25) ---------------------------------------

/** Another request on ledger $db: a new assigner, so nothing is remembered from the last one. */
function again($secret, $db, &$clock)
{
    static $t = 1000;
    return new CounterAssigner(new CounterStore($db), $secret,
        function () use (&$clock) { return $clock; },
        function () use (&$t) { $t++; return str_pad((string) $t, 8, '0', STR_PAD_LEFT); });
}

// The grammar.
$e = $p('@UVCOUNTER={"from":1,"from":5}');
check('a setting named twice is refused (got ' . ($e['error'] ?? '') . ')', isset($e['error']) && strpos($e['error'], '"from" twice') !== false);
foreach (['right-to-left override' => '\\u202e', 'zero width space' => '\\u200b', 'line separator' => '\\u2028', 'byte order mark' => '\\ufeff'] as $what => $ch) {
    $e = $p('@UVCOUNTER={"format":"S' . $ch . '{seq}"}');
    check('refused: a ' . $what . ' in format', isset($e['error']) && strpos($e['error'], 'invisible') !== false);
}
check('kept: letters of any script in format', !isset($p('@UVCOUNTER={"format":"\\u00e9tude-\\u0928-{seq}"}')['error']));
$wide = str_repeat('\\ud83d\\ude00', 90);   // 90 four-byte characters: 360 bytes, with the group name and number on top
$e = $p('@UVCOUNTER={"format":"' . $wide . '{dag}{seq}"}');
check('refused: a format whose text with the longest number passes 400 bytes', isset($e['error']) && strpos($e['error'], 'too long') !== false);
$e = $p('@UVCOUNTER={"format":"' . str_repeat('x', 90) . '{dag}{seq}"}');
check('kept: 90 bytes with {dag} and {seq} fit', !isset($e['error']));
$e = $p('@UVCOUNTER={"scope":"event"}');
check('refused: scope event that numbers each record once', isset($e['error']) && strpos($e['error'], '"each":"event"') !== false);
check('kept: scope event with each event', !isset($p('@UVCOUNTER={"scope":"event","each":"event"}')['error']));
$e = $p('@UVCOUNTER={"key":["nid"],"scope":"dag"}');
check('refused: key, a count per group, one person once in the counter, and repeat same', isset($e['error'])
    && strpos($e['error'], '"distinct":"stratum"') !== false);
check('kept: the same with distinct stratum', !isset($p('@UVCOUNTER={"key":["nid"],"scope":"dag","distinct":"stratum"}')['error']));
check('kept: the same with repeat none', !isset($p('@UVCOUNTER={"key":["nid"],"scope":"dag","repeat":"none"}')['error']));
check('kept: key with one count for the project', !isset($p('@UVCOUNTER={"key":["nid"]}')['error']));

// counterNumber: the inverse of counterText.
check('counterNumber: digits alone', AnnotationRules::counterNumber(null, '007') === 7 && AnnotationRules::counterNumber(null, '0') === 0);
check('counterNumber: other text is no number', AnnotationRules::counterNumber(null, '12a') === null
    && AnnotationRules::counterNumber(null, '') === null && AnnotationRules::counterNumber(null, '-3') === null);
check('counterNumber: under a template', AnnotationRules::counterNumber('S{seq:3}', 'S007') === 7
    && AnnotationRules::counterNumber('S{seq:3}', 'S07') === null && AnnotationRules::counterNumber('S{seq:3}', 'S1234') === 1234);
check('counterNumber: with the group name', AnnotationRules::counterNumber('{dag}-{seq}', 'north-12') === 12
    && AnnotationRules::counterNumber('{dag}-{seq}', 'north-') === null);
check('counterNumber: a template character is no pattern', AnnotationRules::counterNumber('A.{seq}', 'AX5') === null
    && AnnotationRules::counterNumber('A.{seq}', 'A.5') === 5);
check('counterNumber: a number past the largest "from" is none', AnnotationRules::counterNumber(null, '99999999999') === null
    && AnnotationRules::counterNumber(null, (string) (AnnotationRules::MAX_COUNTER_FROM + 1)) === null);
foreach ([null, 'S{seq:4}', '{dag}/{seq}', 'x{seq}y'] as $fmt) {
    check('counterNumber reads back what counterText writes (' . var_export($fmt, true) . ')',
        AnnotationRules::counterNumber($fmt, AnnotationRules::counterText($fmt, 42, 'g1')) === 42);
}

// A deleted record: its number stays given and the id is numbered as new.
$a = rig($SECRET, $db, $clock);
$a->number(spec(), at('1'));
$asked = 0;
$r = again($SECRET, $db, $clock)->settle(spec(), at('1', ['counted' => true, 'value' => '',
    'ended' => function ($entry) use (&$asked) { $asked++; return 'yes'; }]));
check('a record deleted since it was numbered: retired, and numbered again as new', $r['outcome'] === 'numbered' && $r['seq'] === 2
    && $r['retired'] === true && $asked === 1);
check('and the old entry keeps number 1, retired', count($db->retired) === 1 && (int) $db->retired[0]['seq'] === 1
    && $db->retired[0]['status'] === CounterStore::STATUS_DELETED);
check('and no later record gets 1 again', $a->number(spec(), at('2'))['seq'] === 3);
$r = again($SECRET, $db, $clock)->settle(spec(), at('1', ['counted' => true, 'value' => '', 'ended' => function () { return 'unknown'; }]));
check('a log that cannot answer: unsure, nothing written', $r['outcome'] === 'unsure' && count($db->retired) === 1);
$r = again($SECRET, $db, $clock)->settle(spec(), at('1', ['counted' => true, 'value' => '', 'ended' => function () { return 'no'; }]));
check('a record not deleted: its number comes back', $r['outcome'] === 'held' && $r['seq'] === 2);
$asked = 0;
$r = again($SECRET, $db, $clock)->settle(spec(), at('1', ['counted' => true, 'value' => '2',
    'ended' => function () use (&$asked) { $asked++; return 'yes'; }]));
check('a field that holds its number: the log is not read', $r['outcome'] === 'held' && $asked === 0);
$r = again($SECRET, $db, $clock)->settle(spec(), at('1', ['counted' => false, 'value' => '', 'ended' => function () { return 'yes'; }]));
check('a deleted record that is not counted now: retired, no number', $r['outcome'] === 'not-counted' && $r['retired'] === true
    && count($db->retired) === 2);

// Two saves of a record made again (2026-12-14, MariaDB 10.5): A reads the
// old entry and stops inside "ended"; B retires it and numbers the record.
// A then retires only the entry it judged, which is gone: "busy". Without
// the claim token in retire's WHERE, A retired B's new number.
$a = rig($SECRET, $db, $clock);
$a->number(spec(), at('1'));
$b = null;
$inner = null;
$r = again($SECRET, $db, $clock)->settle(spec(), at('1', ['counted' => true, 'value' => '',
    'ended' => function ($entry) use (&$inner, $SECRET, $db, &$clock) {
        $inner = again($SECRET, $db, $clock)->settle(spec(), at('1', ['counted' => true, 'value' => '',
            'ended' => function () { return 'yes'; }]));
        return 'yes';
    }]));
check('race: the save in between retires the old entry and numbers the record (2)', $inner['outcome'] === 'numbered' && $inner['seq'] === 2);
check('race: the first save retires nothing more: busy', $r['outcome'] === 'busy');
check('race: one entry retired, the new number 2 live', count($db->retired) === 1 && (int) $db->retired[0]['seq'] === 1
    && isset($db->entry['7|screen_seq|1|0|0']) && $db->entry['7|screen_seq|1|0|0']['seq'] === '2');
$r = again($SECRET, $db, $clock)->settle(spec(), at('1', ['counted' => true, 'value' => '2', 'ended' => function () { return 'no'; }]));
check('race: the next save holds 2', $r['outcome'] === 'held' && $r['seq'] === 2);

// The same for a move: the entry found by its text is judged gone; meanwhile
// its record id is made again and numbered. Only the judged entry moves.
$a = rig($SECRET, $db, $clock);
$a->number(spec(), at('A'));
$r = again($SECRET, $db, $clock)->settle(spec(), at('C', ['counted' => true, 'value' => '1',
    'gone' => function ($rec) use ($SECRET, $db, &$clock) {
        if ($rec === 'A') {
            again($SECRET, $db, $clock)->settle(spec(), at('A', ['counted' => true, 'value' => '', 'ended' => function () { return 'yes'; }]));
        }
        return $rec === 'A';
    }]));
check('race: a move finds the judged entry retired: the new entry of A stays', $r['outcome'] !== 'moved'
    && isset($db->entry['7|screen_seq|A|0|0']) && $db->entry['7|screen_seq|A|0|0']['seq'] === '2'
    && !isset($db->entry['7|screen_seq|C|0|0']));

// A retired person: the next entry of that person is counted afresh.
$a = rig($SECRET, $db, $clock);
$a->number(spec(), at('1', ['key' => ['N-1']]));
$r = again($SECRET, $db, $clock)->settle(spec(), at('1', ['key' => ['N-1'], 'counted' => true, 'value' => '', 'ended' => function () { return 'yes'; }]));
check('a deleted record\'s person keeps their number: the new record repeats it', $r['outcome'] === 'repeat' && $r['repeatOf'] === 1);
check('and no number is taken for them', count($db->counter) === 1 && array_values($db->counter)[0] === 2);

// A renamed record: the entry follows the number to the new id.
$a = rig($SECRET, $db, $clock);
$a->number(spec(), at('A'));
$a->number(spec(), at('B'));
$r = again($SECRET, $db, $clock)->settle(spec(), at('C', ['counted' => true, 'value' => '1',
    'gone' => function ($rec) { return $rec === 'A'; }]));
check('a renamed record keeps its number', $r['outcome'] === 'moved' && $r['seq'] === 1
    && !isset($db->entry['7|screen_seq|A|0|0']) && isset($db->entry['7|screen_seq|C|0|0']));
$r = again($SECRET, $db, $clock)->settle(spec(), at('D', ['counted' => true, 'value' => '2',
    'gone' => function ($rec) { return false; }]));
check('a copy of a live record\'s number: foreign, nothing moves', $r['outcome'] === 'foreign' && isset($db->entry['7|screen_seq|B|0|0'])
    && !isset($db->entry['7|screen_seq|D|0|0']));
$r = again($SECRET, $db, $clock)->settle(spec(), at('E', ['counted' => true, 'value' => '2',
    'gone' => function ($rec) { return null; }]));
check('a record that cannot be read is not gone', $r['outcome'] === 'foreign');

// COUNTER-11: renamed A to C, and a new record A saved first: its save retired A's entry as a
// record made again. C shows the number; the log shows no delete of A, so the number comes back to C.
$a = rig($SECRET, $db, $clock);
$a->number(spec(), at('A'));
again($SECRET, $db, $clock)->settle(spec(), at('A', ['counted' => true, 'value' => '', 'ended' => function () { return 'yes'; }]));
$r = again($SECRET, $db, $clock)->settle(spec(), at('C', ['counted' => true, 'value' => '1', 'gone' => function () { return false; },
    'deletedOnly' => function ($rec) { return $rec === 'A' ? 'yes' : 'no'; }]));
check('a retired number whose record was deleted stays retired', $r['outcome'] === 'foreign' && !isset($db->entry['7|screen_seq|C|0|0']));
$r = again($SECRET, $db, $clock)->settle(spec(), at('C', ['counted' => true, 'value' => '1', 'gone' => function () { return false; },
    'deletedOnly' => function () { return 'no'; }]));
check('one renamed away, not deleted, comes back to the record that shows it', $r['outcome'] === 'moved' && $r['seq'] === 1
    && $db->entry['7|screen_seq|C|0|0']['status'] === CounterStore::STATUS_ASSIGNED && $db->entry['7|screen_seq|A|0|0']['seq'] === '2'
    && count($db->retired) === 0);
check('and no number is given twice', again($SECRET, $db, $clock)->number(spec(), at('D'))['seq'] === 3);

// Numbers the field held before the counter: adopted, never given again.
$a = rig($SECRET, $db, $clock);
$calls = 0;
$sp = spec(['adoptBelow' => function () use (&$calls) { $calls++; return 51; },
    'parse' => function ($t) { return AnnotationRules::counterNumber(null, $t); }]);
$r = $a->settle($sp, at('1', ['counted' => true, 'value' => '7']));
check('a number held before the counter is adopted', $r['outcome'] === 'adopted' && $r['seq'] === 7
    && (int) $db->entry['7|screen_seq|1|0|0']['seq'] === 7 && $db->entry['7|screen_seq|1|0|0']['source'] === CounterStore::SOURCE_ADOPTED);
check('the first number given is past every number held', $a->settle($sp, at('2', ['counted' => true, 'value' => '']))['seq'] === 51);
check('the field values are read once, when the counter is made', $calls === 1);
check('a number at or past the start is foreign', $a->settle($sp, at('3', ['counted' => true, 'value' => '60']))['outcome'] === 'foreign');
check('a second record showing an adopted number is foreign', $a->settle($sp, at('4', ['counted' => true, 'value' => '7']))['outcome'] === 'foreign'
    && !isset($db->entry['7|screen_seq|4|0|0']));
check('text that is no number is foreign', $a->settle($sp, at('5', ['counted' => true, 'value' => 'n/a']))['outcome'] === 'foreign');
check('a field holding text that is not counted: not-counted', $a->settle($sp, at('6', ['counted' => false, 'value' => '9']))['outcome'] === 'not-counted');
$calls = 0;
again($SECRET, $db, $clock)->settle($sp, at('9', ['counted' => true, 'value' => '']));
check('a counter already made does not read the field values again', $calls === 0);
// COUNTER-6: only a record as old as the counter adopts; one made since typed or copied the number.
$asked = [];
$made = function ($rec, $since) use (&$asked) { $asked[] = [$rec, $since]; return $rec === 'new' ? 'yes' : ($rec === 'odd' ? 'unknown' : 'no'); };
check('a record made since the counter adopts nothing: foreign', $a->settle($sp, at('new', ['counted' => true, 'value' => '8', 'madeSince' => $made]))['outcome'] === 'foreign'
    && !isset($db->entry['7|screen_seq|new|0|0']) && $asked === [['new', 1000]]);
check('a record as old as the counter adopts', $a->settle($sp, at('old', ['counted' => true, 'value' => '8', 'madeSince' => $made]))['outcome'] === 'adopted');
check('a log that cannot say adopts, as before', $a->settle($sp, at('odd', ['counted' => true, 'value' => '9', 'madeSince' => $made]))['outcome'] === 'adopted');
$a = rig($SECRET, $db, $clock);
$r = $a->settle(spec(['from' => 100, 'adoptBelow' => function () { return 51; }]), at('1', ['counted' => true, 'value' => '']));
check('"from" past the held numbers starts there', $r['seq'] === 100);
$a = rig($SECRET, $db, $clock);
$threw = false;
try { $a->settle(spec(['adoptBelow' => function () { throw new \RuntimeException('no data table'); }]), at('1', ['counted' => true, 'value' => ''])); }
catch (\RuntimeException $e) { $threw = true; }
check('field values that cannot be read: no counter is made, the save tries again', $threw && !$db->def);

// Adopting with "key": one person holds one number.
$a = rig($SECRET, $db, $clock);
$sp = spec(['adoptBelow' => function () { return 20; }, 'parse' => function ($t) { return AnnotationRules::counterNumber(null, $t); }]);
$r1 = $a->settle($sp, at('1', ['key' => ['N-1'], 'counted' => true, 'value' => '5']));
$r2 = $a->settle($sp, at('2', ['key' => ['N-1'], 'counted' => true, 'value' => '5']));
$r3 = $a->settle($sp, at('3', ['key' => ['N-1'], 'counted' => true, 'value' => '6']));
check('a person\'s held number is adopted once, a second entry of theirs repeats it', $r1['outcome'] === 'adopted' && $r1['seq'] === 5
    && $r2['outcome'] === 'adopted' && $r2['repeatOf'] === 5 && $r2['seq'] === null);
check('another number on the same person is foreign, and no claim is left', $r3['outcome'] === 'foreign' && !isset($db->entry['7|screen_seq|3|0|0']));

// Settings that change after numbers are given pause the counter.
$a = rig($SECRET, $db, $clock);
$a->number(spec(['configPrint' => 'aaaa']), at('1'));
$r = again($SECRET, $db, $clock)->number(spec(['configPrint' => 'bbbb']), at('2'));
check('a counter whose settings changed after it gave numbers is paused', $r['outcome'] === 'paused-config' && !isset($db->entry['7|screen_seq|2|0|0']));
check('and numbers again when they are put back', again($SECRET, $db, $clock)->number(spec(['configPrint' => 'aaaa']), at('2'))['seq'] === 2);
$a = rig($SECRET, $db, $clock);
$a->number(spec(['configPrint' => 'aaaa', 'key' => null]), at('1', ['key' => ['N-1'], 'counted' => false, 'value' => '']));
$r = again($SECRET, $db, $clock)->number(spec(['configPrint' => 'bbbb']), at('2'));
check('settings changed before any number was given are taken', $r['outcome'] === 'numbered' && $db->def['7|screen_seq']['config_print'] === 'bbbb');
check('configPrintOf: the order of the settings does not matter', CounterStore::configPrintOf(['each' => 'record', 'scope' => ['dag']])
    === CounterStore::configPrintOf(['scope' => ['dag'], 'each' => 'record']));
check('configPrintOf: another setting, another print', CounterStore::configPrintOf(['scope' => ['dag']]) !== CounterStore::configPrintOf(['scope' => ['user']])
    && CounterStore::configPrintOf(['with' => ['a', 'b']]) !== CounterStore::configPrintOf(['with' => ['ab']]));

// A person and their entry are numbered in one write.
$a = rig($SECRET, $db, $clock);
$r = $a->number(spec(), at('1', ['key' => ['N-1']]));
$u = array_values($db->unit);
check('the person row gets the number in the same write as the entry', $r['seq'] === 1 && count($u) === 1 && $u[0]['seq'] === 1);
// An older build's request that died between the two writes: the unit has no number, its owner has one.
$a = rig($SECRET, $db, $clock);
$a->number(spec(), at('1', ['key' => ['N-1']]));
foreach ($db->unit as $k => $row) $db->unit[$k]['seq'] = null;
$r = again($SECRET, $db, $clock)->number(spec(), at('2', ['key' => ['N-1']]));
$u = array_values($db->unit);
check('a person row missing its owner\'s number is repaired, and the entry repeats it', $r['outcome'] === 'repeat' && $r['repeatOf'] === 1
    && $u[0]['seq'] === 1);
// The person's owner was retired before it was numbered: the owner counts as gone.
$a = rig($SECRET, $db, $clock);
$unit = CounterStore::unitKey($SECRET, 7, 'screen_seq', ['N-9']);
$db->unit['7|screen_seq|' . CounterStore::NO_PART . '|' . $unit] = ['record' => '4', 'event_id' => 0, 'instance' => 0, 'seq' => null, 'retired' => 5];
$r = $a->number(spec(), at('5', ['key' => ['N-9']]));
check('a person whose owner was retired before it was numbered is claimed again', $r['outcome'] === 'numbered' && $r['seq'] === 1);
// The same, while the record made again in the owner's place is being numbered right now.
$a = rig($SECRET, $db, $clock);
$db->unit['7|screen_seq|' . CounterStore::NO_PART . '|' . $unit] = ['record' => '4', 'event_id' => 0, 'instance' => 0, 'seq' => null, 'retired' => 5];
$db->entry['7|screen_seq|4|0|0'] = ['seq' => null, 'repeat_of' => null, 'status' => CounterStore::STATUS_CLAIMING,
    'stratum_key' => '', 'source' => 'save', 'username' => 'bob', 'claim_token' => 'deadbeef', 'claimed_at' => $clock,
    'assigned_at' => 0, 'unit_key' => null, 'label' => null];
$r = $a->number(spec(), at('5', ['key' => ['N-9']]));
check('a retired owner is gone even while its place is numbered again', $r['outcome'] === 'numbered' && $r['seq'] === 1);

// Claims are timed by the database clock, not the web server's.
$a = rig($SECRET, $db, $clock);
$db->entry['7|screen_seq|9|0|0'] = ['seq' => null, 'repeat_of' => null, 'status' => CounterStore::STATUS_CLAIMING,
    'stratum_key' => '', 'source' => 'save', 'username' => 'bob', 'claim_token' => 'deadbeef', 'claimed_at' => $clock,
    'assigned_at' => 0, 'unit_key' => null, 'label' => null];
$web = $clock + 100000;   // a web server whose clock runs far ahead
$fast = new CounterAssigner(new CounterStore($db), $SECRET, function () use ($web) { return $web; }, function () { return 'ffffffff'; });
check('a fresh claim is busy whatever the web server\'s clock says', $fast->number(spec(), at('9'))['outcome'] === 'busy');
$clock += CounterAssigner::STALE_CLAIM_SECONDS + 1;
check('and is taken over once the database clock passes the limit', $fast->number(spec(), at('9'))['outcome'] === 'numbered');

// A record that is not counted, or has a blank key, leaves no claim.
$a = rig($SECRET, $db, $clock);
check('not counted: no claim, no counter row', $a->number(spec(), at('1', ['counted' => false]))['outcome'] === 'not-counted' && !$db->entry && !$db->counter);
$a = rig($SECRET, $db, $clock);
check('a stratum that cannot be read: unresolved, no claim', $a->number(spec(), at('1', ['stratum' => function () { return null; }]))['outcome'] === 'unresolved'
    && !$db->entry);
$a = rig($SECRET, $db, $clock);
$asked = 0;
$a->number(spec(), at('1', ['stratum' => function () use (&$asked) { $asked++; return ['dag' => 'n']; }]));
$a->number(spec(), at('1', ['stratum' => function () use (&$asked) { $asked++; return ['dag' => 'n']; }]));
check('the stratum is read only when a number is taken', $asked === 1);

// The field text is made before a number is taken: a text that cannot be made takes no number.
$a = rig($SECRET, $db, $clock);
$threw = false;
try { $a->number(spec(), at('1', ['label' => function () { throw new \RuntimeException('the group could not be read'); }])); }
catch (\RuntimeException $e) { $threw = true; }
check('a field text that cannot be made: no number taken, no claim left', $threw && !$db->counter && !$db->entry);
$a = rig($SECRET, $db, $clock);
$threw = false;
try { $a->number(spec(), at('1', ['key' => ['N-1'], 'label' => function () { return str_repeat('x', 401); }])); }
catch (\InvalidArgumentException $e) { $threw = true; }
check('a field text too long for its column: no number taken, neither claim left', $threw && !$db->counter && !$db->entry && !$db->unit);
$a = rig($SECRET, $db, $clock);
$calls = 0;
$threw = false;
try { $a->number(spec(), at('1', ['label' => function ($s) use (&$calls) { $calls++; if ($calls > 1) throw new \RuntimeException('late'); return (string) $s; }])); }
catch (\RuntimeException $e) { $threw = true; }
check('a text that fails after the number is taken leaves a gap and no claim', $threw && !$db->entry && array_values($db->counter) === [2]);
check('and the next save numbers the entry', $a->number(spec(), at('1'))['seq'] === 2);

// The person was claimed by this very entry, whose request died before it gave a number: it goes on.
$a = rig($SECRET, $db, $clock);
$unit = CounterStore::unitKey($SECRET, 7, 'screen_seq', ['N-5']);
$db->unit['7|screen_seq|' . CounterStore::NO_PART . '|' . $unit] = ['record' => '5', 'event_id' => 0, 'instance' => 0, 'seq' => null, 'retired' => 0];
$db->entry['7|screen_seq|5|0|0'] = ['seq' => null, 'repeat_of' => null, 'status' => CounterStore::STATUS_CLAIMING,
    'stratum_key' => CounterStore::stratumKey($SECRET, 7, 'screen_seq', []), 'source' => 'save', 'username' => 'bob', 'claim_token' => 'deadbeef',
    'claimed_at' => $clock - CounterAssigner::STALE_CLAIM_SECONDS - 1, 'assigned_at' => 0, 'unit_key' => null, 'label' => null];
$r = $a->number(spec(), at('5', ['key' => ['N-5']]));
check('an entry that claimed its person and died is numbered on its next save', $r['outcome'] === 'numbered' && $r['seq'] === 1
    && array_values($db->unit)[0]['seq'] === 1);
// The repeat write is fenced by the claim.
$a = rig($SECRET, $db, $clock);
$st = new CounterStore($db);
$st->claimEntry(7, 'screen_seq', '8', 0, 0, str_repeat("\0", 16), 'bob', 'save', 'aaaaaaaa', $clock);
check('a repeat written under another claim changes nothing', $st->markRepeat(7, 'screen_seq', '8', 0, 0, 'bbbbbbbb', 3, str_repeat("\1", 16), '3', $clock) === false
    && $db->entry['7|screen_seq|8|0|0']['status'] === CounterStore::STATUS_CLAIMING);
check('and is written under its own', $st->markRepeat(7, 'screen_seq', '8', 0, 0, 'aaaaaaaa', 3, str_repeat("\1", 16), '3', $clock) === true
    && $db->entry['7|screen_seq|8|0|0']['status'] === CounterStore::STATUS_REPEAT);

// A short key never makes a counter.
$a = rig('short', $db, $clock);
$threw = false;
try { $a->number(spec(), at('1')); } catch (\RuntimeException $e) { $threw = true; }
check('an assigner with a short key refuses before it writes anything', $threw && !$db->def && !$db->entry);

echo "counter_php: $n checks, $fails failure(s)\n";
exit($fails ? 1 : 0);
}
