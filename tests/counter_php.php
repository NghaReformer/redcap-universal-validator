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

// The person's own entry died before its number: the claim on the person is taken over once.
$a = rig($SECRET, $db, $clock);
$unit = CounterStore::unitKey($SECRET, 7, 'screen_seq', ['N-5']);
$db->unit['7|screen_seq|' . CounterStore::NO_PART . '|' . $unit] = ['record' => '4', 'event_id' => 0, 'instance' => 0, 'seq' => null];
$o = $a->number(spec(), at('5', ['key' => ['N-5']]));
check('a person claimed by an entry that is gone is claimed again', $o['outcome'] === 'numbered' && $o['seq'] === 1
    && $db->unit['7|screen_seq|' . CounterStore::NO_PART . '|' . $unit]['record'] === '5'
    && $db->unit['7|screen_seq|' . CounterStore::NO_PART . '|' . $unit]['seq'] === 1);

// The person's own entry is still being numbered (a fresh claim): busy, and this claim is given back.
$a = rig($SECRET, $db, $clock);
$db->unit['7|screen_seq|' . CounterStore::NO_PART . '|' . $unit] = ['record' => '4', 'event_id' => 0, 'instance' => 0, 'seq' => null];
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

echo "counter_php: $n checks, $fails failure(s)\n";
exit($fails ? 1 : 0);
}
