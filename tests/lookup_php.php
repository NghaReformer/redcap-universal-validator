<?php
/**
 * lookup_php.php — PHP side of the @UVEXISTS / @UVUNIQUE comparison contract.
 *
 * Drives Logic::lookupKey and TemporalLogic::sameFlags over every case in
 * tests/lookup_fixture.json. tests/lookup_js.cjs drives the JS twins
 * (QRID_lookupKey, QRID_sameFlags) over the SAME file, so a key that drifts
 * between the runtimes cannot pass both: the browser's record-scope
 * uniqueness check and the server's would then disagree about what "the
 * same value" means.
 *
 * Run:  php tests/lookup_php.php
 */

if (PHP_SAPI !== 'cli') {
    // A test or a tool, never a page: answer a web request with 404 and stop.
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../php/Logic.php';
require_once __DIR__ . '/../php/TemporalLogic.php';

use INSPIRE\UniversalValidator\Logic;
use INSPIRE\UniversalValidator\TemporalLogic;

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

$fx = json_decode(file_get_contents(__DIR__ . '/lookup_fixture.json'), true);
if (!is_array($fx) || empty($fx['keys']) || empty($fx['same'])) {
    fwrite(STDERR, "lookup_fixture.json is missing or empty\n");
    exit(1);
}

foreach ($fx['keys'] as $c) {
    $got = Logic::lookupKey($c['in'], $c['fold'], $c['mark']);
    check('key ' . json_encode([$c['in'], $c['fold'], $c['mark']]) . ' = ' . json_encode($c['key']) . ', got ' . json_encode($got),
        $got === $c['key']);
}
foreach ($fx['same'] as $c) {
    $got = TemporalLogic::sameFlags($c['op']);
    check('sameFlags ' . $c['op'], $got === $c['flags']);
    if ($got !== null) check('sameOp is the inverse of sameFlags for ' . $c['op'],
        TemporalLogic::sameFlags(TemporalLogic::sameOp($got[0], $got[1])) === $got);
}

// Equal keys mean equal values for the comparison, nothing more: a number
// never equals a text, even one spelled the same.
check('a number key never equals a text key', Logic::lookupKey('7', true, 'point') !== Logic::lookupKey('7', true, null));
check('the trim keeps a no-break space inside a value', Logic::lookupTrim("a\xC2\xA0b") === "a\xC2\xA0b");
check('the trim takes no byte of another character ending in A0', Logic::lookupTrim("x\xE0\xA0") === "x\xE0\xA0");
// Long runs of space at either end or inside: a regex trim ran out of stack here
// and gave back an empty value.
$sp = str_repeat(" \t", 10000);
$nb = str_repeat("\xC2\xA0", 10000);
check('the trim takes a long run of space and no-break spaces off each end',
    Logic::lookupTrim($sp . $nb . 'SP-1' . $nb . $sp) === 'SP-1');
check('the trim keeps a long run of space inside a value', Logic::lookupTrim('A' . $sp . 'B') === 'A' . $sp . 'B');
check('a line break inside is one LF, saved as CR LF, CR or LF, and several stay several',
    Logic::lookupTrim("a\r\nb\rc\nd") === "a\nb\nc\nd" && Logic::lookupTrim("a\r\n\r\nb") === "a\n\nb" && Logic::lookupTrim("\r\na\r\n") === 'a');
check('the trim leaves nothing of a value that is all space', Logic::lookupTrim($sp . $nb) === '');
check('the trim keeps a lone C2 or A0 byte at an end', Logic::lookupTrim("\xA0x\xC2") === "\xA0x\xC2");
// lookupTrim takes each run of spaces with strspn. It must give what the
// walk one byte at a time gave (the code before 2.6.0, kept here as the
// reference) on short strings of every mix of the space set, the halves of a
// no-break space, whole no-break spaces and other characters. Since
// UNIQUE-7 each CR LF and each CR is read as one LF first.
function lookupTrimByByte($s)
{
    $s = str_replace("\r", "\n", str_replace("\r\n", "\n", (string) $s));
    $n = strlen($s);
    $i = 0;
    while ($i < $n) {
        if (strpos(Logic::LOOKUP_SPACE, $s[$i]) !== false) $i++;
        elseif ($s[$i] === "\xC2" && $i + 1 < $n && $s[$i + 1] === "\xA0") $i += 2;
        else break;
    }
    $j = $n;
    while ($j > $i) {
        if (strpos(Logic::LOOKUP_SPACE, $s[$j - 1]) !== false) $j--;
        elseif ($j - 2 >= $i && $s[$j - 1] === "\xA0" && $s[$j - 2] === "\xC2") $j -= 2;
        else break;
    }
    return ($i === 0 && $j === $n) ? $s : (string) substr($s, $i, $j - $i);
}
mt_srand(20261205);
$parts = [' ', "\t", "\r", "\n", "\0", "\x0B", "\xC2", "\xA0", "\xC2\xA0", 'a', '1', "\xE0\xA0"];
$differ = 0;
for ($k = 0; $k < 30000; $k++) {
    $str = '';
    for ($len = mt_rand(0, 10), $q = 0; $q < $len; $q++) $str .= $parts[mt_rand(0, count($parts) - 1)];
    if (Logic::lookupTrim($str) !== lookupTrimByByte($str)) $differ++;
}
check('the trim gives what the walk one byte at a time gave, on 30,000 random strings (' . $differ . ' differ)', $differ === 0);

// REQ-8: the one blank test of @UVREQUIRED, row by row (tests/blank_fixture.json;
// required_dom_js.cjs runs the same rows through the page).
$bf = json_decode(file_get_contents(__DIR__ . '/blank_fixture.json'), true);
check('blank_fixture.json has rows', is_array($bf) && !empty($bf['rows']));
foreach ((array) ($bf['rows'] ?? []) as $row) {
    check('isBlank "' . $row['name'] . '"', Logic::isBlank($row['value']) === $row['blank']);
}
check('isBlank: a value that is not valid UTF-8 holds something', Logic::isBlank("\xA0") === false && Logic::isBlank("\xC2") === false);
check('isBlank: a long run of spaces with one letter is an answer, quickly',
    (function () { $t = microtime(true); $r = Logic::isBlank(str_repeat(' ', 200000) . 'x'); return $r === false && microtime(true) - $t < 0.5; })());

echo "lookup_php: $n checks, $fail failure(s)\n";
exit($fail ? 1 : 0);
