<?php
/**
 * annotation_php.php — unit tests for the @UVALIDATE annotation parser.
 *
 * AnnotationRules is pure PHP with no REDCap dependency, so the whole
 * annotation-configuration channel (extract -> parse -> validate -> group) is
 * tested here without a REDCap runtime.
 *
 * Run:  php tests/annotation_php.php
 */

if (PHP_SAPI !== 'cli') {
    // A test or a tool, never a page: answer a web request with 404 and stop.
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../php/AnnotationRules.php';
require_once __DIR__ . '/../php/Branching.php';

use INSPIRE\UniversalValidator\AnnotationRules;
use INSPIRE\UniversalValidator\CheckCharacter;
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

// ---- the first tag's value ----
// $firstTag() returned it, for the module only, until QUA-3
// found nothing in the module called it; the first of extractTags() is the same.
$firstTag = function ($annotation) {
    $tags = AnnotationRules::extractTags($annotation);
    return $tags ? $tags[0] : null;
};
check('absent tag -> null', $firstTag('@READONLY @HIDDEN') === null);
check('bare tag', $firstTag('@UVALIDATE') === '');
check('bare tag among others', $firstTag('@READONLY @UVALIDATE @HIDDEN-SURVEY') === '');
check('lowercase tag accepted', $firstTag('@uvalidate=damm') === 'damm');
check('bare token value', $firstTag('@UVALIDATE=iso7064_mod11_10') === 'iso7064_mod11_10');
check('token ends at whitespace', $firstTag('@UVALIDATE=damm @READONLY') === 'damm');
check('double-quoted value', $firstTag('@UVALIDATE="damm" @X') === 'damm');
check('single-quoted value', $firstTag("@UVALIDATE='damm'") === 'damm');
check('json value balanced', $firstTag('@UVALIDATE={"algorithm":"damm"} @READONLY')
    === '{"algorithm":"damm"}');
check('json with nested braces in string', $firstTag('@UVALIDATE={"pattern":"a{2}b}c"}')
    === '{"pattern":"a{2}b}c"}');
check('@UVALIDATED is a different tag', $firstTag('@UVALIDATED=x') === null);
check('@UVALIDATED then real tag', $firstTag('@UVALIDATED=x @UVALIDATE=luhn') === 'luhn');

// ---- parseField ----
check('untagged -> null', AnnotationRules::parseField('@READONLY') === null);
check('bare -> defaults', AnnotationRules::parseField('@UVALIDATE') === []);
$r = AnnotationRules::parseField('@UVALIDATE=verhoeff');
check('algorithm shorthand', $r === ['algorithm' => 'verhoeff']);
$r = AnnotationRules::parseField('@UVALIDATE=notanalgo');
check('unknown algorithm -> error', isset($r['error']) && strpos($r['error'], 'notanalgo') !== false);
$r = AnnotationRules::parseField('@UVALIDATE=none');
check('bare none -> error (needs pattern)', isset($r['error']));
$r = AnnotationRules::parseField('@UVALIDATE={"algorithm":"none","pattern":"FC[0-9]{4}","blockSave":"hard"}');
check('regex-only json ok', !isset($r['error']) && $r['idPattern'] === 'FC[0-9]{4}' && $r['blockSave'] === 'hard');
$r = AnnotationRules::parseField('@UVALIDATE={"type":"pooled","idLengths":"10, 12","expectedIds":3}');
check('pooled json with csv lengths', !isset($r['error']) && $r['idLengths'] === [10, 12] && $r['expectedIds'] === 3);
$r = AnnotationRules::parseField('@UVALIDATE={"algoritm":"damm"}');
check('typo key -> error listing it', isset($r['error']) && strpos($r['error'], 'algoritm') !== false);
$r = AnnotationRules::parseField("@UVALIDATE={'algorithm':'damm'}");
check('single-quoted json -> parse error with hint', isset($r['error']) && strpos($r['error'], 'double quotes') !== false);
$r = AnnotationRules::parseField('@UVALIDATE={"pattern":"(a+)+"}');
check('catastrophic pattern -> error', isset($r['error']) && strpos($r['error'], 'backtracking') !== false);
// F1: a long chain of overlapping BOUNDED quantifiers (freezes the browser engine
// even though PCRE stays fast) is now gated by riskyPattern stage two-b.
$r = AnnotationRules::parseField('@UVALIDATE={"algorithm":"none","pattern":"A{1,20}A{1,20}A{1,20}A{1,20}A{1,20}9"}');
check('F1: long bounded-quantifier chain -> backtracking error',
    isset($r['error']) && strpos($r['error'], 'backtracking') !== false);
// The deliberate 3-factor residue stays under the budget and still passes.
$r = AnnotationRules::parseField('@UVALIDATE={"algorithm":"none","pattern":"A{1,40}A{1,40}A{1,40}9"}');
check('F1: 3-factor bounded residue still passes', !isset($r['error']) && $r['idPattern'] === 'A{1,40}A{1,40}A{1,40}9');
// F2: \p{}/\u{}/\k<> need JS's "u" flag; the browser compiles ID patterns without
// it, so the value would validate differently in the browser and on the server.
$r = AnnotationRules::parseField('@UVALIDATE={"algorithm":"none","pattern":"\\\\p{Lu}{3}\\\\p{Nd}{5}"}');
check('F2: \\p{} unicode-property pattern -> u-flag dialect error',
    isset($r['error']) && strpos($r['error'], 'flag') !== false);
$r = AnnotationRules::parseField('@UVALIDATE={"algorithm":"none","pattern":"\\\\u{41}[0-9]{3}"}');
check('F2: \\u{} code-point escape -> u-flag dialect error',
    isset($r['error']) && strpos($r['error'], 'flag') !== false);
// F2-BYPASS-01: \x{...} is the same u-flag-only brace escape as \u{...} (\x{41}
// is code point 'A' under PCRE /u but literal x{41}=41 x's in the browser).
$r = AnnotationRules::parseField('@UVALIDATE={"algorithm":"none","pattern":"\\\\x{41}[0-9]{3}"}');
check('F2-BYPASS-01: \\x{} code-point escape -> u-flag dialect error',
    isset($r['error']) && strpos($r['error'], 'flag') !== false);
// F2-OVERREJECT-02: a LITERAL backslash pair before u{ is not a \u escape -> accepted.
// Asked of the pattern gate: the rule itself is refused since VAL-9 (2026-11-13)
// for its lower-case u, which an upper-cased value can never match.
check('F2-OVERREJECT-02: literal-backslash \\\\u{ is not a u-flag escape -> accepted',
    CheckCharacter::gatePattern('\\\\u{2}', $why) !== null);
// F1/F2 control: a plain bounded pattern with disjoint classes is still accepted.
$r = AnnotationRules::parseField('@UVALIDATE={"algorithm":"none","pattern":"[A-Z]{3}[0-9]{5}"}');
check('F1/F2 control: disjoint bounded pattern still passes',
    !isset($r['error']) && $r['idPattern'] === '[A-Z]{3}[0-9]{5}');
// M-03: regex-only pooled + expectedIds over a VARIABLE length is ambiguous (no
// check character to disambiguate the split) -> config error.
$r = AnnotationRules::parseField('@UVALIDATE={"type":"pooled","algorithm":"none","pattern":"[A-Z]{2,3}","idLengths":[2,3],"expectedIds":2}');
check('M-03: regex-only pooled + expectedIds + variable length -> ambiguity error',
    isset($r['error']) && strpos($r['error'], 'expectedIds') !== false && strpos($r['error'], 'ambiguous') !== false);
// control: a single EXACT length is unambiguous -> fine.
$r = AnnotationRules::parseField('@UVALIDATE={"type":"pooled","algorithm":"none","pattern":"[A-Z]{3}","idLengths":[3],"expectedIds":2}');
check('M-03 control: regex-only pooled + expectedIds + single exact length is fine', !isset($r['error']));
// control: a CHECK algorithm disambiguates by verification -> variable + expectedIds fine.
$r = AnnotationRules::parseField('@UVALIDATE={"type":"pooled","idLengths":[10,12],"expectedIds":3}');
check('M-03 control: check-mode pooled + expectedIds + variable length is fine', !isset($r['error']));
$r = AnnotationRules::parseField('@UVALIDATE={"blockSave":"maybe"}');
check('bad blockSave -> error', isset($r['error']));
$r = AnnotationRules::parseField('@UVALIDATE={"expectedIds":"three"}');
check('bad expectedIds -> error', isset($r['error']));
$r = AnnotationRules::parseField('@UVALIDATE={"type":"multi"}');
check('bad type -> error', isset($r['error']));
$r = AnnotationRules::parseField('@UVALIDATE={"source":"digits_only","blockSave":"confirm"}');
check('source + blockSave pass through', !isset($r['error']) && $r['source'] === 'digits_only');

// ---- algorithm synonyms (ease-of-use shorthands) ----
check('numeric shorthand 3736 -> mod37_36',
    AnnotationRules::canonicalAlgorithm('3736') === 'iso7064_mod37_36');
check('underscore shorthand mod11_10 -> canonical',
    AnnotationRules::canonicalAlgorithm('mod11_10') === 'iso7064_mod11_10');
check('comma shorthand 97,10 -> canonical',
    AnnotationRules::canonicalAlgorithm('97,10') === 'iso7064_mod97_10');
check('luhn shorthand mod10 -> luhn', AnnotationRules::canonicalAlgorithm('mod10') === 'luhn');
check('regex shorthand -> none', AnnotationRules::canonicalAlgorithm('regex') === 'none');
check('canonical name passes through unchanged',
    AnnotationRules::canonicalAlgorithm('damm') === 'damm');
check('canonical name is case-normalized',
    AnnotationRules::canonicalAlgorithm('ISO7064_MOD37_36') === 'iso7064_mod37_36');
check('shorthand is case-insensitive', AnnotationRules::canonicalAlgorithm('MOD37_36') === 'iso7064_mod37_36');
check('unknown value returned unchanged (whitelist still errors later)',
    AnnotationRules::canonicalAlgorithm('bogus') === 'bogus');
check('non-string is returned unchanged', AnnotationRules::canonicalAlgorithm(null) === null);
// end-to-end through the annotation parser
check('bare-tag shorthand parses to the canonical rule',
    AnnotationRules::parseField('@UVALIDATE=3736') === ['algorithm' => 'iso7064_mod37_36']);
$r = AnnotationRules::parseField('@UVALIDATE={"algorithm":"mod97_10"}');
check('json shorthand is canonicalized', !isset($r['error']) && $r['algorithm'] === 'iso7064_mod97_10');
$r = AnnotationRules::parseField('@UVALIDATE={"algorithm":"regex","pattern":"FC[0-9]{4}"}');
check('regex shorthand + pattern behaves like algorithm none',
    !isset($r['error']) && $r['algorithm'] === 'none' && $r['idPattern'] === 'FC[0-9]{4}');
$r = AnnotationRules::parseField('@UVALIDATE=regex');
check('bare regex shorthand without a pattern is still rejected', isset($r['error']));
// maintenance guard: no shorthand may collide with a canonical name or another shorthand
$seenSyn = [];
$synCollision = false;
foreach (AnnotationRules::ALGORITHM_SYNONYMS as $canon => $syns) {
    if (!in_array($canon, AnnotationRules::ALGORITHMS, true)) $synCollision = true; // maps to a real algorithm
    foreach ($syns as $s) {
        if ($s !== strtolower($s)) $synCollision = true;                             // must be stored lowercase
        if (in_array($s, AnnotationRules::ALGORITHMS, true)) $synCollision = true;   // clashes a canonical name
        if (isset($seenSyn[$s])) $synCollision = true;                               // duplicate shorthand
        $seenSyn[$s] = $canon;
    }
}
check('no shorthand collides with a canonical name or another shorthand', !$synCollision);

// ---- checkFragment: the one semantic validator shared by all channels ----
function fragErrors($frag) { return AnnotationRules::checkFragment($frag); }
check('sound single fragment -> no errors', fragErrors(['algorithm' => 'damm']) === []);
check('sound pooled fragment -> no errors',
    fragErrors(['type' => 'pooled', 'idLengths' => [10, 12], 'expectedIds' => 3]) === []);
check('unknown algorithm rejected', count(fragErrors(['algorithm' => 'bogus'])) === 1);
check('bad type rejected', count(fragErrors(['type' => 'multi'])) === 1);
check('none without pattern rejected', count(fragErrors(['algorithm' => 'none'])) === 1);
check('repeated-alternation pattern rejected with backtracking message',
    strpos(implode(' ', fragErrors(['idPattern' => '(a|aa)+'])), 'backtracking') !== false);
check('non-ASCII pattern rejected (parity subset)',
    strpos(implode(' ', fragErrors(['idPattern' => "FC[0-9]{4}\u{2013}"])), 'ASCII') !== false);
check('Python \\A anchor rejected',
    strpos(implode(' ', fragErrors(['idPattern' => '\\AFC[0-9]{4}'])), 'JavaScript regex') !== false);
check('Python (?P<name>) group rejected',
    count(fragErrors(['idPattern' => '(?P<x>FC)[0-9]{4}'])) === 1);
check('uncompilable pattern rejected',
    strpos(implode(' ', fragErrors(['idPattern' => 'FC[0-9'])), 'compile') !== false);
check('non-ASCII strip rejected', count(fragErrors(['strip' => "-\u{2013}"])) === 1);
check('overlong keepChars rejected', count(fragErrors(['keepChars' => str_repeat('-', 65)])) === 1);
check('ID length beyond the cap rejected',
    strpos(implode(' ', fragErrors(['idLengths' => [100]])), '64') !== false);
check('too many exact lengths rejected', count(fragErrors(['idLengths' => range(1, 40)])) >= 1);
check('idMaxLen beyond the cap rejected', count(fragErrors(['idMaxLen' => 200])) >= 1);
check('expectedIds beyond the cap rejected', count(fragErrors(['expectedIds' => 100000])) === 1);
check('pooled sum-swallow lengths rejected',
    strpos(implode(' ', fragErrors(['type' => 'pooled', 'idLengths' => [8, 16]])), 'swallow') !== false);
// A length reachable by adding THREE or more of the others is just as unsafe as
// a pairwise sum, and the pairwise-only test used to accept it: [4,12] passed,
// and a valid 4-char member plus eight characters of debris then read back as
// one verified 12-character ID with zero junk.
check('pooled 3-term sum-swallow rejected (12 = 4+4+4)',
    strpos(implode(' ', fragErrors(['type' => 'pooled', 'idLengths' => [4, 12]])), 'swallow') !== false);
check('pooled 3-term sum-swallow names the whole decomposition',
    strpos(implode(' ', fragErrors(['type' => 'pooled', 'idLengths' => [4, 12]])), '12 = 4 + 4 + 4') !== false);
check('pooled mixed-term sum-swallow rejected (8 = 3+5)',
    strpos(implode(' ', fragErrors(['type' => 'pooled', 'idLengths' => [3, 5, 8]])), 'swallow') !== false);
// The driving multi-format case must survive: no length in {8,9,10} is the sum
// of two or more of them (the smallest such sum is 16).
check('pooled 8/9/10 accepted (no reachable sum)',
    fragErrors(['type' => 'pooled', 'idLengths' => [8, 9, 10]]) === []);
check('pooled non-contiguous 10/12 accepted (10+10=20, 12+12=24, 10+12=22)',
    fragErrors(['type' => 'pooled', 'idLengths' => [10, 12]]) === []);
check('pooled max >= 2*min rejected',
    strpos(implode(' ', fragErrors(['type' => 'pooled', 'idMinLen' => 8, 'idMaxLen' => 16])), 'LESS than 2 x') !== false);
check('pooled max < min rejected',
    count(fragErrors(['type' => 'pooled', 'idMinLen' => 10, 'idMaxLen' => 9])) === 1);
check('single rule ignores pooled range relationship',
    fragErrors(['idMinLen' => 8, 'idMaxLen' => 16]) === []);
check('pooled defaults (8..14) pass the relationship check',
    fragErrors(['type' => 'pooled']) === []);
check('annotation JSON path uses checkFragment (pooled unsafe lengths -> error)',
    ($r = AnnotationRules::parseField('@UVALIDATE={"type":"pooled","idLengths":[8,16]}'))
    && isset($r['error']) && strpos($r['error'], 'swallow') !== false);

// ---- the "when" condition key (carriage + validation through this channel) ----
$r = AnnotationRules::parseField('@UVALIDATE={"algorithm":"damm","when":"[stype]=\'2\'"}');
check('when carried on the fragment', !isset($r['error']) && $r['when'] === "[stype]='2'"
    && $r['algorithm'] === 'damm');
$r = AnnotationRules::parseField('@UVALIDATE={"when":"[a]="}');
check('bad when syntax -> error naming when', isset($r['error']) && strpos($r['error'], '"when"') !== false);
$r = AnnotationRules::parseField('@UVALIDATE={"when":123}');
check('non-string when -> error', isset($r['error']) && strpos($r['error'], '"when"') !== false);
$r = AnnotationRules::parseField('@UVALIDATE={"when":""}');
check('empty when -> error (never a silent no-op)',
    isset($r['error']) && stripos($r['error'], 'non-empty') !== false);
$r = AnnotationRules::parseField('@UVALIDATE={"whenn":"[a]=\'1\'"}');
check('typo key lists when among valid keys',
    isset($r['error']) && strpos($r['error'], 'whenn') !== false && strpos($r['error'], 'when') !== false);
check('checkFragment: sound when -> no errors', fragErrors(['when' => "[a]='1'"]) === []);
check('checkFragment: function in when rejected',
    strpos(implode(' ', fragErrors(['when' => "datediff([a],[b],'d')>'3'"])), 'function') !== false);
check('checkFragment: event prefix in when rejected',
    strpos(implode(' ', fragErrors(['when' => "[event_1_arm_1][age]>'3'"])), '[event][field]') !== false);
check('checkFragment: non-string when rejected',
    count(fragErrors(['when' => ['x']])) === 1);

// ---- multi-tag annotations (branched validation, 0.9.0) ----
$tags = AnnotationRules::extractTags('@UVALIDATE=verhoeff @UVALIDATE={"algorithm":"damm","when":"[a]=\'1\'"}');
check('two tags extracted in order', count($tags) === 2 && $tags[0] === 'verhoeff'
    && $tags[1] === '{"algorithm":"damm","when":"[a]=\'1\'"}');
check('no tags -> empty list', AnnotationRules::extractTags('@READONLY @HIDDEN') === []);
check('bare tag contributes empty string', AnnotationRules::extractTags('@UVALIDATE @UVALIDATE=damm') === ['', 'damm']);
$tags = AnnotationRules::extractTags('@UVALIDATED=x @UVALIDATE=damm @UVALIDATE2 @UVALIDATE=luhn');
check('near-misses between real tags are skipped', $tags === ['damm', 'luhn']);
check('tag-like text inside a quoted value is not re-read',
    AnnotationRules::extractTags('@UVALIDATE="@UVALIDATE" @UVALIDATE=damm') === ['@UVALIDATE', 'damm']);
$frags = AnnotationRules::parseFieldAll('@UVALIDATE=verhoeff @UVALIDATE={"when":"[a]=\'1\'"}');
check('parseFieldAll: two fragments', count($frags) === 2
    && $frags[0] === ['algorithm' => 'verhoeff'] && $frags[1]['when'] === "[a]='1'");
check('parseFieldAll: untagged -> null', AnnotationRules::parseFieldAll('@READONLY') === null);
$frags = AnnotationRules::parseFieldAll('@UVALIDATE=notanalgo @UVALIDATE=damm');
check('bad + good tag -> error fragment then config fragment',
    isset($frags[0]['error']) && $frags[1] === ['algorithm' => 'damm']);
check('parseField still reads only the first tag',
    AnnotationRules::parseField('@UVALIDATE=verhoeff @UVALIDATE=damm') === ['algorithm' => 'verhoeff']);
// groupMulti: a field with two different tags joins two rules
$rules = AnnotationRules::groupMulti([
    'sid'   => [['algorithm' => 'verhoeff', 'when' => "[a]='1'"], ['algorithm' => 'damm', 'when' => "[a]='2'"]],
    'other' => [['algorithm' => 'damm', 'when' => "[a]='2'"]],
]);
check('groupMulti: field with two tags joins two rules', count($rules) === 2
    && $rules[0]['fields'] === ['sid'] && $rules[1]['fields'] === ['sid', 'other']);
// two byte-identical tags on one field collapse to a single claim
$rules = AnnotationRules::groupMulti(['sid' => [['algorithm' => 'damm'], ['algorithm' => 'damm']]]);
check('identical tags on one field collapse', count($rules) === 1 && $rules[0]['fields'] === ['sid']);
// ... but not for a mode that takes no "when": a field takes it once, so the second copy is a claim of its
// own and Branching refuses the field as given the tag twice (wargame 2026-12-03, D1)
foreach (['justify' => ['justifyReason' => 'why'], 'writeonce' => [], 'counter' => []] as $type => $keys) {
    $frag = ['type' => $type] + $keys;
    $rules = AnnotationRules::groupMulti(['sid' => [$frag, $frag], 'other' => [$frag]]);
    check('identical ' . $type . ' tags on one field stay two claims (got ' . json_encode($rules) . ')', count($rules) === 2
        && $rules[0]['fields'] === ['sid', 'other'] && $rules[1]['fields'] === ['sid'] && $rules[1]['type'] === $type);
    $conf = \INSPIRE\UniversalValidator\Branching::fieldConflicts($rules);
    check('... refused as given twice', isset($conf['sid']) && $conf['sid']['kind'] === 'twice' && !isset($conf['other']));
    // the second claim is the twice-tagged field's alone, also when another field took the tag first
    $rules = AnnotationRules::groupMulti(['other' => [$frag], 'sid' => [$frag, $frag]]);
    $conf = \INSPIRE\UniversalValidator\Branching::fieldConflicts($rules);
    check('... and only that field, when another field with the same ' . $type . ' tag comes first (got ' . json_encode($rules) . ')',
        count($rules) === 2 && $rules[0]['fields'] === ['other', 'sid'] && $rules[1]['fields'] === ['sid']
        && isset($conf['sid']) && !isset($conf['other']));
}
// error fragments still become per-field configError rules
$rules = AnnotationRules::groupMulti(['sid' => [['error' => 'boom'], ['algorithm' => 'damm']]]);
check('error fragment + live fragment coexist', count($rules) === 2
    && strpos($rules[0]['configError'], 'boom') !== false && $rules[1]['fields'] === ['sid']);

// ---- the "suggestFix" key (opt-in check-character hint) ----
$r = AnnotationRules::parseField('@UVALIDATE={"algorithm":"damm","suggestFix":true}');
check('suggestFix true carried', !isset($r['error']) && $r['suggestFix'] === true);
$r = AnnotationRules::parseField('@UVALIDATE={"suggestFix":false}');
check('suggestFix false carried', !isset($r['error']) && $r['suggestFix'] === false);
$r = AnnotationRules::parseField('@UVALIDATE={"suggestFix":"yes"}');
check('quoted suggestFix -> error', isset($r['error']) && strpos($r['error'], 'suggestFix') !== false
    && strpos($r['error'], 'unquoted') !== false);
$r = AnnotationRules::parseField('@UVALIDATE={"suggestFix":1}');
check('numeric suggestFix -> error', isset($r['error']) && strpos($r['error'], 'suggestFix') !== false);

// ---- group ----
$rules = AnnotationRules::group([
    'pid_1' => ['algorithm' => 'damm'],
    'pid_2' => ['algorithm' => 'damm'],
    'pid_3' => [],
    'bad_1' => ['error' => 'boom'],
]);
check('grouping: 3 rules out', count($rules) === 3);
check('identical fragments share a rule', $rules[0]['fields'] === ['pid_1', 'pid_2']);
check('defaults rule separate', $rules[1]['fields'] === ['pid_3'] && $rules[1]['type'] === 'single');
check('error rule carries configError on its field',
    $rules[2]['fields'] === ['bad_1'] && strpos($rules[2]['configError'], 'boom') !== false);

// grouping with when: identical conditions share a rule, different ones split
$rules = AnnotationRules::group([
    'w_1' => ['algorithm' => 'damm', 'when' => "[stype]='2'"],
    'w_2' => ['algorithm' => 'damm', 'when' => "[stype]='2'"],
    'w_3' => ['algorithm' => 'damm', 'when' => "[stype]='3'"],
    'w_4' => ['algorithm' => 'damm'],
]);
check('when grouping: 3 rules out', count($rules) === 3);
check('identical when shares a rule', $rules[0]['fields'] === ['w_1', 'w_2'] && $rules[0]['when'] === "[stype]='2'");
check('different when splits the rule', $rules[1]['fields'] === ['w_3'] && $rules[1]['when'] === "[stype]='3'");
check('when-less rule stays separate', $rules[2]['fields'] === ['w_4'] && !isset($rules[2]['when']));

// ---- @UVASSERT constraint mode (parseAllTags) ----
$f = AnnotationRules::parseAllTags('@UVASSERT="[end]>=[start]"');
check('assert bare -> constraint frag', is_array($f) && count($f) === 1
    && $f[0]['type'] === 'constraint' && $f[0]['assert'] === '[end]>=[start]');
$f = AnnotationRules::parseAllTags('@UVASSERT={"assert":"[a]<[b]","message":"A before B","blockSave":"hard"}');
check('assert json -> keys carried', $f[0]['type'] === 'constraint' && $f[0]['message'] === 'A before B'
    && $f[0]['blockSave'] === 'hard');
$f = AnnotationRules::parseAllTags('@UVASSERT');
check('assert with no condition -> error tagged @UVASSERT',
    isset($f[0]['error']) && $f[0]['_tag'] === '@UVASSERT');
$f = AnnotationRules::parseAllTags('@UVASSERT="[a]"'); // bare ref, no operator
check('assert bad condition -> error', isset($f[0]['error']));
$f = AnnotationRules::parseAllTags('@UVASSERT={"assert":"[a]=[b]","frob":1}');
check('assert unknown key -> error', isset($f[0]['error']) && strpos($f[0]['error'], 'frob') !== false);
$f = AnnotationRules::parseAllTags('@UVASSERT={"assert":"datediff([a],[b],\'d\')>3"}');
check('assert function -> rejected (dialect subset)', isset($f[0]['error']));
// "caseSensitive": the assert matches text case-insensitively unless it is true
$f = AnnotationRules::parseAllTags("@UVASSERT=\"[a]='yes'\"");
check('assert bare -> no caseSensitive key (case-insensitive default)',
    !isset($f[0]['error']) && !array_key_exists('caseSensitive', $f[0]));
$f = AnnotationRules::parseAllTags('@UVASSERT={"assert":"[a]=[b]","caseSensitive":true}');
check('assert caseSensitive:true carried', !isset($f[0]['error']) && $f[0]['caseSensitive'] === true);
$f = AnnotationRules::parseAllTags('@UVASSERT={"assert":"[a]=[b]","caseSensitive":false}');
check('assert caseSensitive:false dropped (it is the default)',
    !isset($f[0]['error']) && !array_key_exists('caseSensitive', $f[0]));
check('assert caseSensitive:false groups with the bare form',
    count(AnnotationRules::groupMulti(['x' => AnnotationRules::parseAllTags('@UVASSERT="[a]=[b]"'),
        'y' => $f])) === 1);
$f = AnnotationRules::parseAllTags('@UVASSERT={"assert":"[a]=[b]","caseSensitive":"true"}');
check('assert caseSensitive quoted -> error', isset($f[0]['error'])
    && strpos($f[0]['error'], 'caseSensitive') !== false && $f[0]['_tag'] === '@UVASSERT');
$f = AnnotationRules::parseAllTags('@UVASSERT={"assert":"[a]=[b]","caseSensitive":1}');
check('assert caseSensitive:1 -> error', isset($f[0]['error']));
// "exact" (AST-2): = and <> of the assert compare character for character
$f = AnnotationRules::parseAllTags('@UVASSERT={"assert":"[id]=[id_confirm]","exact":true}');
check('assert exact:true carried', !isset($f[0]['error']) && ($f[0]['exact'] ?? null) === true);
$f = AnnotationRules::parseAllTags('@UVASSERT={"assert":"[id]=[id_confirm]","exact":false}');
check('assert exact:false dropped (it is the default)', !isset($f[0]['error']) && !array_key_exists('exact', $f[0]));
$f = AnnotationRules::parseAllTags('@UVASSERT={"assert":"[id]=[id_confirm]","exact":"true"}');
check('assert exact quoted -> error', isset($f[0]['error']) && strpos($f[0]['error'], '"exact" must be true or false') !== false);
$f = AnnotationRules::parseAllTags('@UVREQUIRED={"when":"[a]=\'1\'","exact":true}');
check('exact on @UVREQUIRED -> unknown option', isset($f[0]['error']) && strpos($f[0]['error'], 'exact') !== false);
check('checkFragment: exact on a non-constraint fragment is refused',
    strpos(implode(' ', AnnotationRules::checkFragment(['type' => 'required', 'exact' => true])), 'applies only to @UVASSERT') !== false);
check('checkFragment: exact on a constraint is fine',
    AnnotationRules::checkFragment(['type' => 'constraint', 'assert' => '[a]=[b]', 'exact' => true]) === []);
// Every tag with a "when" takes the flag; each refuses a non-boolean. One
// sample per mode in php/modes.json (tests/mode_samples.json), so a new mode
// is covered here the day it is added.
$modeSamples = json_decode(file_get_contents(__DIR__ . '/mode_samples.json'), true)['modes'];
$tagForms = [];
$noWhen = [];   // modes that take no condition (php/modes.json "when": false)
$ownWhen = [];  // of those, modes that read "when" and "caseSensitive" as keys of their own (mode_samples "ownWhen")
foreach (ModeRegistry::all() as $m) {
    if (ModeRegistry::takesWhen($m['mode'])) $tagForms[$m['tag']] = $modeSamples[$m['mode']]['tagForm'];
    elseif (isset($modeSamples[$m['mode']]['ownWhen'])) $ownWhen[$m['tag']] = $modeSamples[$m['mode']];
    else $noWhen[$m['tag']] = $modeSamples[$m['mode']]['tagForm'];
}
check('every mode has a tagForm sample', count($tagForms) + count($noWhen) + count($ownWhen) === count(ModeRegistry::all()));
// A tag whose "when" is its own (@UVCOUNTER: who is counted) keeps it under
// its own key, never as the rule's gate, which would branch and fold it.
foreach ($ownWhen as $tag => $sample) {
    $f = AnnotationRules::parseAllTags(sprintf($sample['tagForm'], "\"when\":\"[a]='x'\",\"caseSensitive\":true"));
    check($tag . ' keeps its own when', !isset($f[0]['error']) && !isset($f[0]['when']) && !isset($f[0]['caseSensitive'])
        && $f[0][$sample['ownWhen']['when']] === "[a]='x'" && $f[0][$sample['ownWhen']['caseSensitive']] === true);
}
// A tag that takes no condition refuses "when" and "caseSensitive" by name.
foreach ($noWhen as $tag => $form) {
    $f = AnnotationRules::parseAllTags(sprintf($form, '"caseSensitive":true'));
    check($tag . ' takes no condition: caseSensitive refused', isset($f[0]['error']) && strpos($f[0]['error'], 'caseSensitive') !== false);
    $f = AnnotationRules::parseAllTags(sprintf($form, "\"when\":\"[a]='x'\""));
    check($tag . ' takes no condition: when refused', isset($f[0]['error']) && strpos($f[0]['error'], 'when') !== false);
}
foreach ($tagForms as $tag => $form) {
    $f = AnnotationRules::parseAllTags(sprintf($form, '"caseSensitive":true'));
    check($tag . ' caseSensitive:true carried', !isset($f[0]['error']) && $f[0]['caseSensitive'] === true);
    $f = AnnotationRules::parseAllTags(sprintf($form, '"caseSensitive":false'));
    check($tag . ' caseSensitive:false dropped', !isset($f[0]['error']) && !array_key_exists('caseSensitive', $f[0]));
    $f = AnnotationRules::parseAllTags(sprintf($form, '"caseSensitive":"yes"'));
    check($tag . ' caseSensitive non-boolean -> error', isset($f[0]['error'])
        && strpos($f[0]['error'], 'caseSensitive') !== false);
}
// Every tag's "when" reads one condition dialect: AND, OR, NOT and
// parentheses together, keywords in any case.
$compound = "([a]='x' OR [b]='2') and NOT ([c]='3' Or [d]<>'')";
foreach ($tagForms as $tag => $form) {
    $f = AnnotationRules::parseAllTags(str_replace("\"when\":\"[a]='x'\"", '"when":"' . $compound . '"', sprintf($form, '"caseSensitive":true')));
    check($tag . ' takes a compound "when"', !isset($f[0]['error']) && $f[0]['when'] === $compound);
    $f = AnnotationRules::parseAllTags(str_replace("\"when\":\"[a]='x'\"", "\"when\":\"[a]='x' && [b]='2'\"", sprintf($form, '"caseSensitive":true')));
    check($tag . ' refuses && in "when", naming "and"', isset($f[0]['error']) && strpos($f[0]['error'], 'write "and" instead') !== false);
}
foreach (ModeRegistry::all() as $m) foreach ($m['types'] as $t) {
    if (!ModeRegistry::takesWhen($m['mode'])) {
        $frag = array_merge(['type' => $t, 'caseSensitive' => true], $modeSamples[$m['mode']]['fragment']);
        check('checkFragment (' . $t . ', settings channel) refuses caseSensitive on a mode with no condition',
            (bool) array_filter(AnnotationRules::checkFragment($frag), function ($e) { return strpos($e, 'caseSensitive') !== false; }));
        continue;
    }
    $frag = array_merge(['type' => $t, 'caseSensitive' => 'yes'], $modeSamples[$m['mode']]['fragment']);
    $errs = AnnotationRules::checkFragment($frag);
    check('checkFragment (' . $t . ', settings channel) refuses a non-boolean caseSensitive',
        (bool) array_filter($errs, function ($e) { return strpos($e, 'caseSensitive') !== false; }));
}

// mode composition: @UVALIDATE + @UVASSERT on one field are two frags, distinct modes
$f = AnnotationRules::parseAllTags('@UVALIDATE=verhoeff @UVASSERT="[x]=[y]"');
check('compose: two tags -> two frags', count($f) === 2);
check('compose: check frag first', ($f[0]['algorithm'] ?? '') === 'verhoeff' && !isset($f[0]['type']));
check('compose: constraint frag second', ($f[1]['type'] ?? '') === 'constraint');

// checkFragment routes constraint fragments to the constraint validator
check('checkFragment: sound constraint -> []',
    AnnotationRules::checkFragment(['type' => 'constraint', 'assert' => '[a]>=[b]', 'message' => 'x']) === []);
check('checkFragment: constraint missing assert -> error',
    AnnotationRules::checkFragment(['type' => 'constraint']) !== []);
check('checkFragment: constraint bad blockSave -> error',
    AnnotationRules::checkFragment(['type' => 'constraint', 'assert' => '[a]=[b]', 'blockSave' => 'nope']) !== []);

// groupMulti: constraint frags carry type='constraint' into the rule
$rules = AnnotationRules::groupMulti(['fx' => AnnotationRules::parseAllTags('@UVASSERT="[fx]>0"')]);
check('groupMulti: constraint rule typed', count($rules) === 1 && $rules[0]['type'] === 'constraint'
    && $rules[0]['assert'] === '[fx]>0' && $rules[0]['fields'] === ['fx']);

// ---- @UVREQUIRED required mode (parseAllTags) ----
$f = AnnotationRules::parseAllTags('@UVREQUIRED');
check('required bare -> required frag', is_array($f) && count($f) === 1
    && $f[0]['type'] === 'required' && !isset($f[0]['when']));
$f = AnnotationRules::parseAllTags('@UVREQUIRED="[consent]=\'1\'"');
check('required condition shorthand -> when', $f[0]['type'] === 'required'
    && $f[0]['when'] === "[consent]='1'");
$f = AnnotationRules::parseAllTags('@UVREQUIRED={"when":"[site]<>\'9\'","message":"Needed at real sites","blockSave":"hard"}');
check('required json -> keys carried', $f[0]['type'] === 'required'
    && $f[0]['when'] === "[site]<>'9'" && $f[0]['message'] === 'Needed at real sites'
    && $f[0]['blockSave'] === 'hard');
$f = AnnotationRules::parseAllTags('@UVREQUIRED="datediff([a],[b],\'d\')>3"');
check('required bad shorthand condition -> error tagged @UVREQUIRED',
    isset($f[0]['error']) && $f[0]['_tag'] === '@UVREQUIRED');
$f = AnnotationRules::parseAllTags('@UVREQUIRED={"frob":"x"}');
check('required unknown key -> error', isset($f[0]['error']) && strpos($f[0]['error'], 'frob') !== false);
$f = AnnotationRules::parseAllTags('@UVREQUIRED={"blockSave":"nope"}');
check('required bad blockSave -> error', isset($f[0]['error']));

// @UVREQUIRED does not collide with @UVREQUIREDX (boundary rule)
check('@UVREQUIREDX is a different tag', AnnotationRules::parseAllTags('@UVREQUIREDX=1') === null);

// ---- an unquoted condition is read whole (it used to end at the first space) ----
$f = AnnotationRules::parseAllTags("@UVREQUIRED=[a]='1' and [b]='2'");
check('unquoted required: and-condition read whole', $f[0]['type'] === 'required' && $f[0]['when'] === "[a]='1' and [b]='2'");
$f = AnnotationRules::parseAllTags("@UVREQUIRED=([a]='1' OR [b]='2') AND not [c]='x y' @HIDDEN");
check('unquoted required: parentheses, any-case keywords, quoted space, stops at the next tag',
    $f[0]['when'] === "([a]='1' OR [b]='2') AND not [c]='x y'");
$f = AnnotationRules::parseAllTags("@UVASSERT=[end]>=[start] or [start]=''");
check('unquoted assert: or-condition read whole', $f[0]['type'] === 'constraint' && $f[0]['assert'] === "[end]>=[start] or [start]=''");
$f = AnnotationRules::parseAllTags("@UVREQUIRED=[a]='1' Needed once consent is given");
check('unquoted required: a note after the condition is still ignored', $f[0]['when'] === "[a]='1'" && !isset($f[0]['error']));
$f = AnnotationRules::parseAllTags("@UVREQUIRED=[a]='1'\nThe PI reviews it on the next line");
check('unquoted required: reading stops at the end of the line', $f[0]['when'] === "[a]='1'" && !isset($f[0]['error']));
foreach (["@UVREQUIRED=[a]='1'\nand [b]='2'", "@UVREQUIRED=[a]='1'\r\n  OR [b]='2'", "@UVASSERT=[x]>0\n\n|| [y]>0"] as $ann) {
    $f = AnnotationRules::parseAllTags($ann);
    check('unquoted condition that ends its line and goes on at the next is refused, not cut: ' . json_encode($ann),
        isset($f[0]['error']) && strpos($f[0]['error'], 'in quotes') !== false);
}
$f = AnnotationRules::parseAllTags("@UVREQUIRED=[a]='1'\n@HIDDEN");
check('unquoted required: an action tag on the next line is not a continuation', $f[0]['when'] === "[a]='1'" && !isset($f[0]['error']));
$f = AnnotationRules::parseAllTags("@UVREQUIRED=[a]='1' see the SOP\nand the lab manual");
check('unquoted required: a note on the condition\'s own line keeps the next line a note too',
    $f[0]['when'] === "[a]='1'" && !isset($f[0]['error']));
$f = AnnotationRules::parseAllTags("@UVREQUIRED=[a]='1' and then the PI decides");
check('unquoted required: text that goes on with "and" is refused, not cut',
    isset($f[0]['error']) && $f[0]['_tag'] === '@UVREQUIRED' && strpos($f[0]['error'], 'in quotes') !== false);
$f = AnnotationRules::parseAllTags("@UVASSERT=[a]>1 OR [b]");
check('unquoted assert: "OR" with nothing complete after it is refused', isset($f[0]['error']) && strpos($f[0]['error'], 'in quotes') !== false);
$f = AnnotationRules::parseAllTags("@UVASSERT=[a]>1 =2");
check('unquoted assert: an operator after the condition is refused', isset($f[0]['error']) && strpos($f[0]['error'], 'in quotes') !== false);
$f = AnnotationRules::parseAllTags("@UVREQUIRED=[a]='1' (see the SOP)");
check('unquoted required: a parenthesised note is ignored', $f[0]['when'] === "[a]='1'" && !isset($f[0]['error']));
$f = AnnotationRules::parseAllTags("@UVREQUIRED=([a]='1' or");
check('unquoted required: an unreadable condition keeps its own error', isset($f[0]['error'])
    && strpos($f[0]['error'], 'in quotes') === false);
$f = AnnotationRules::parseAllTags('@UVREQUIRED="[a]=\'1\' and [b]=\'2\'" @UVASSERT=[x]>0');
// parseAllTags lists fragments in mode order: constraint before required
check('quoted required unchanged, and the next tag is still found',
    $f[1]['when'] === "[a]='1' and [b]='2'" && $f[0]['assert'] === '[x]>0');
check('extractTagsFor keeps token values for other tags',
    AnnotationRules::extractTagsFor("@UVUNIQUE=event and more", '@UVUNIQUE') === ['event']);
$d = AnnotationRules::extractTagsDetailed("@UVREQUIRED=[a]='1' and [b]='2' @UVREQUIRED=[c]='3'", '@UVREQUIRED', 'condition');
check('extractTagsDetailed: two condition values, offsets right',
    array_column($d, 'value') === ["[a]='1' and [b]='2'", "[c]='3'"] && $d[0]['error'] === null && $d[1]['error'] === null);
check('Logic::parsePrefix: no condition at all', Logic::parsePrefix('hello world') === ['length' => 0, 'continues' => false, 'hint' => null, 'extra' => null]);
// "&&", "||", "&", "|", "!" and "not [field]" after a complete condition go on
// with it: refused, never cut, and "&&"/"||"/"!" name the word to write.
foreach ([
    "@UVREQUIRED=[a]='1' && [b]='2'"           => 'write "and" instead',
    "@UVASSERT=[x]>0 || [y]>0"                 => 'write "or" instead',
    "@UVREQUIRED=[a]='1' AND [b]='2' && [c]='3'" => 'write "and" instead',
    "@UVREQUIRED=[a]='1' & [b]='2'"            => 'write "and" instead',
    "@UVASSERT=[x]>0 | [y]>0"                  => 'write "or" instead',
    "@UVREQUIRED=[a]='1' ! [b]='2'"            => 'write "not" instead',
    "@UVREQUIRED=[a]='1' NOT [b]='2'"          => 'in quotes',
    "@UVREQUIRED=[a]='1' not([b]='2')"         => 'in quotes',
] as $ann => $want) {
    $f = AnnotationRules::parseAllTags($ann);
    check('unquoted condition going on with ' . json_encode($ann) . ' is refused naming ' . json_encode($want),
        isset($f[0]['error']) && strpos($f[0]['error'], $want) !== false && strpos($f[0]['error'], 'in quotes') !== false);
}
$f = AnnotationRules::parseAllTags("@UVREQUIRED=[a]='1' not needed at screening");
check('unquoted required: a note that starts with "not" is still a note', $f[0]['when'] === "[a]='1'" && !isset($f[0]['error']));
$f = AnnotationRules::parseAllTags("@UVASSERT=[x]>0 !=1");
check('unquoted assert: "!=" after the condition is refused without the "!" advice',
    isset($f[0]['error']) && strpos($f[0]['error'], 'in quotes') !== false && strpos($f[0]['error'], 'write "not"') === false);
// A long annotation line costs one pass: no prefix past the 500-character cap is parsed.
$long = "[a]='1' " . str_repeat('x ', 40000);
$t0 = microtime(true);
$p = Logic::parsePrefix($long);
check('Logic::parsePrefix: an 80 KB line is read in well under a second', $p['length'] === 7 && microtime(true) - $t0 < 0.5);
// AST-1: text after an unquoted condition that is neither more of a condition
// nor a note in plain words refuses the rule. It was dropped, and the shorter
// rule enforced: "[a] <= [b] * 2" checked "[a] <= [b]".
foreach ([
    '@UVASSERT=[a] <= [b] * 2'                         => '"* 2"',
    '@UVASSERT=[a] >= [b] + 7'                         => '"+ 7"',
    '@UVASSERT=[a] <= [b] - [c]'                       => '"- [c]"',
    '@UVASSERT=[a] <= [b] , [a] >= 0'                  => '", [a] >= 0"',
    '@UVASSERT=[a] <= [b] xor [a] >= 0'                => '"xor [a] >= 0"',
    '@UVASSERT=[a] <= [b] if [c] = 1'                  => '"if [c] = 1"',
    '@UVASSERT=[a] <= [b] blockSave=hard'              => '"blockSave=hard"',
    '@UVASSERT=[a] <= [b] ([c] = 1)'                   => '"([c] = 1)"',
    '@UVASSERT=[a] <= [b] (2)'                         => '"(2)"',
    '@UVASSERT=[a] <= [b] 2 visits'                    => '"2 visits"',
    "@UVREQUIRED=[a]='1' + [b]='2'"                    => '"+ [b]=\'2\'"',
    "@UVREQUIRED=[a]='1' , [b]='2' @HIDDEN"            => '", [b]=\'2\'"',
    "@UVREQUIRED=[a]='1' needed when [b] is set"       => '"needed when [b] is set"',
    "@UVREQUIRED=[a]='1' 'quoted'"                     => '"\'quoted\'"',
] as $ann => $want) {
    $f = AnnotationRules::parseAllTags($ann);
    check('AST-1: ' . json_encode($ann) . ' is refused, naming ' . $want,
        isset($f[0]['error']) && strpos($f[0]['error'], 'followed by ' . $want) !== false && strpos($f[0]['error'], 'in quotes') !== false
        && !isset($f[0]['assert']) && !isset($f[0]['when']));
}
foreach ([
    "@UVREQUIRED=[a]='1' Needed once consent is given",
    "@UVREQUIRED=[a]='1' (see the SOP, part 2)",
    "@UVREQUIRED=[a]='1' \xC3\x80 remplir au d\xC3\xA9pistage",
    "@UVREQUIRED=[a]='1' patient's end @HIDDEN",
    "@UVREQUIRED=[a]='1' @HIDDEN @DEFAULT='[x] = 2'",
    "@UVREQUIRED=[a]='1'\n* a bullet on the next line\n+ 7 more",
    "@UVREQUIRED=[a]='1'   ",
] as $ann) {
    $f = AnnotationRules::parseAllTags($ann);
    check('AST-1: a note in plain words, the next tag or the next line is still not part of the rule: ' . json_encode($ann),
        !isset($f[0]['error']) && $f[0]['when'] === "[a]='1'");
}
$f = AnnotationRules::parseAllTags("@UVREQUIRED=[a]='1' \xC3\xA9\xC3\xA9\xC3\xA9\xC3\xA9\xC3\xA9\xC3\xA9\xC3\xA9\xC3\xA9\xC3\xA9\xC3\xA9\xC3\xA9\xC3\xA9\xC3\xA9 = 1");
check('AST-1: the refused text is cut at a whole character', isset($f[0]['error']) && json_encode($f[0]['error']) !== false);
$d = AnnotationRules::extractTagsDetailed("@UVASSERT=[a] <= [b] * 2 @UVASSERT=[c]>0", '@UVASSERT', 'condition');
check('AST-1: a refused value does not hide the next tag', count($d) === 2 && $d[0]['error'] !== null && $d[1] === ['value' => '[c]>0', 'error' => null]);
// AST-3: the line is lexed and parsed once. Each word boundary used to parse
// the prefix again from its start: 486 characters took 45 ms, and one
// annotation of 120 such tags 4.7 s.
$cond = '[a]=1 or ' . substr(str_repeat('1=1 or ', 70), 0, 476);
$cond = preg_replace('/ or *$/', '', $cond);
$p = Logic::parsePrefix($cond);
check('AST-3: a condition at the length cap is read whole', $p['length'] === strlen($cond) && !$p['continues'] && $p['extra'] === null);
$ann = str_repeat('@UVASSERT=' . $cond . "\n", 120);
// 120 tags of 480 characters are timed against 1,200 tags of 48, the same
// characters in all: a parse that read each prefix again would take about ten
// times as long for the long tags. The best of three runs of each is taken, so
// a busy machine slows both alike.
$short = '[a]=1 or ' . substr(str_repeat('1=1 or ', 6), 0, 36);
$short = preg_replace('/ or *$/', '', $short);
$annShort = str_repeat('@UVASSERT=' . $short . "\n", 1200);
$best = function ($text) {
    $low = INF;
    $out = null;
    for ($k = 0; $k < 3; $k++) { $t0 = microtime(true); $out = AnnotationRules::parseAllTags($text); $low = min($low, microtime(true) - $t0); }
    return [$out, $low];
};
list($f, $took) = $best($ann);
list($fs, $tookShort) = $best($annShort);
check('AST-3: 120 unquoted tags of 480 characters each cost no more than three times 1,200 tags of 48 ('
    . round($took * 1000) . ' ms against ' . round($tookShort * 1000) . ' ms)',
    count($f) === 120 && !isset($f[0]['error']) && $f[119]['assert'] === $cond && count($fs) === 1200
    && $took < 3 * $tookShort + 0.05);
// Nothing past the 500 characters a condition may hold is read as one: the
// longest condition found ends inside them, and what follows goes on with "or".
$p = Logic::parsePrefix(str_repeat('1=1 or ', 200) . '1=1');
check('AST-3: a line longer than any condition is read up to the length cap only', $p['length'] > 400 && $p['length'] <= 500 && $p['continues']);
$real = "[visit_date] >= [enrol_date] and [visit_date] <= [exit_date] and ([arm] = '1' or [arm] = '2') and [age] >= 18";
$p = Logic::parsePrefix($real . ' and');
check('AST-3: the longest complete condition before a dangling "and" is found', $p['length'] === strlen($real) && $p['continues']);
// AST-8: what @UVASSERT accepted without a word.
$f = AnnotationRules::parseAllTags('@UVASSERT={"assert":"1=0","blockSave":"hard"}');
check('AST-8: an assert that names no field is refused (1=0 held every save)',
    isset($f[0]['error']) && strpos($f[0]['error'], 'names no [field]') !== false);
$f = AnnotationRules::parseAllTags("@UVASSERT=\"'a'<>'b' or 2>1\"");
check('AST-8: so is one of literals only, whatever its shape', isset($f[0]['error']) && strpos($f[0]['error'], 'names no [field]') !== false);
$f = AnnotationRules::parseAllTags('@UVASSERT="[a]>=1 or 1=0"');
check('AST-8: a literal comparison beside a field is still accepted', !isset($f[0]['error']) && $f[0]['assert'] === '[a]>=1 or 1=0');
$f = AnnotationRules::parseAllTags('@UVREQUIRED={"when":"1=1"}');
check('AST-8: a "when" of literals is untouched', !isset($f[0]['error']));
// A setting written twice: json_decode kept the last one without a word in every
// tag but @UVASSERT and @UVCOUNTER (docs review 2026-11-26).
foreach ([
    '@UVALIDATE={"algorithm":"damm","algorithm":"luhn"}' => 'algorithm',
    '@UVREQUIRED={"when":"[a]=\'1\'","when":"[a]=\'2\'"}' => 'when',
    '@UVUNIQUE={"scope":"dag","scope":"event"}' => 'scope',
    '@UVWRITEONCE={"roles":["pi"],"roles":["dm"]}' => 'roles',
    '@UVJUSTIFY={"reason":"why","reason":"why2"}' => 'reason',
    '@UVDELTA={"vs":"previous","max":5,"max":10}' => 'max',
] as $tagText => $key) {
    $f = AnnotationRules::parseAllTags($tagText);
    check('a setting written twice is refused: ' . $tagText,
        isset($f[0]['error']) && strpos($f[0]['error'], 'names "' . $key . '" twice') !== false);
}
$f = AnnotationRules::parseAllTags('@UVRANGE={"soft":[1,5],"hard":[0,9],"unit":"kg"}');
check('a setting written once is not refused by the twice check', !isset($f[0]['error']) || strpos($f[0]['error'], 'twice') === false);
$f = AnnotationRules::parseAllTags('@UVWRITEONCE={"roles":["pi"],"message":"Locked"}');
check('nested lists do not count as a key written twice', !isset($f[0]['error']));
// The @UVUNIQUE scope refusal lists the scopes the project accepts: "record"
// only with event and instance references on.
$f = AnnotationRules::parseAllTags('@UVUNIQUE=site', ['qualified' => true]);
check('@UVUNIQUE=site with references on names record among the scopes',
    isset($f[0]['error']) && strpos($f[0]['error'], 'use project, dag, event, record,') !== false);
$f = AnnotationRules::parseAllTags('@UVUNIQUE=site');
check('@UVUNIQUE=site with references off does not name record',
    isset($f[0]['error']) && strpos($f[0]['error'], 'use project, dag, event,') !== false && strpos($f[0]['error'], 'record') === false);
$f = AnnotationRules::parseAllTags('@UVASSERT={"assert":"[a]>=[b]","exact":true}');
check('AST-8: "exact" on a test with no = or <> is refused', isset($f[0]['error']) && strpos($f[0]['error'], '"exact" makes = and <>') !== false);
foreach (['[a]=[b]', '[a]<>[b]', '[a]!=[b]', '[a]>=[b] and not([c]=[d])'] as $cond1) {
    $f = AnnotationRules::parseAllTags('@UVASSERT={"assert":"' . $cond1 . '","exact":true}');
    check('AST-8: "exact" is accepted with ' . $cond1, !isset($f[0]['error']) && $f[0]['exact'] === true);
}
$f = AnnotationRules::parseAllTags('@UVASSERT={"assert":"[a]>=[b]","exact":false}');
check('AST-8: "exact": false on an ordered test is the default, not an error', !isset($f[0]['error']));
$f = AnnotationRules::parseAllTags('@UVASSERT={"assert":"[a]>=[b]","assert":"[a]<[b]"}');
check('AST-8: "assert" written twice is refused (the last one won)', isset($f[0]['error']) && strpos($f[0]['error'], 'names "assert" twice') !== false);
$f = AnnotationRules::parseAllTags('@UVASSERT={"assert":"[a]>=[b]","message":"x","when":"[c]=1","message":"y"}');
check('AST-8: a key repeated behind an escape is the same key', isset($f[0]['error']) && strpos($f[0]['error'], 'names "message" twice') !== false);
$f = AnnotationRules::parseAllTags('@UVASSERT={"assert":"[a]=\'assert\'","message":{"default":"a","fr":"b"},"references":{"message":{"field":"b"}}}', ['qualified' => true]);
check('AST-8: a key name inside a value, or one level down, is not a repeat (got ' . json_encode($f[0]['error'] ?? null) . ')',
    !isset($f[0]['error']) || strpos($f[0]['error'], 'twice') === false);
$f = AnnotationRules::parseAllTags('@UVASSERT={"assert":"[a]>=[b]","message":"a \"quoted\" word: \\\\","when":"[c]=1"}');
check('AST-8: escaped quotes and a backslash in a text do not confuse the reader', !isset($f[0]['error']) && $f[0]['when'] === '[c]=1');
$f = AnnotationRules::parseAllTags('@UVASSERT={"assert":"[a]>=[b]","message":"' . str_repeat('x', 60000) . '"}');
check('AST-8: a 60,000 character message is refused', isset($f[0]['error']) && strpos($f[0]['error'], '"message" is 60000 characters long; the most is 2000') !== false);
$f = AnnotationRules::parseAllTags('@UVASSERT={"assert":"[a]>=[b]","message":"' . str_repeat("\u{e9}", 2000) . '"}');
check('AST-8: 2,000 characters are accepted, counted as characters', !isset($f[0]['error']));
$f = AnnotationRules::parseAllTags('@UVASSERT={"assert":"[a]>=[b]","message":{"default":"ok","fr":"' . str_repeat('y', 2001) . '"}}');
check('AST-8: each language of a message is held to the limit (got ' . json_encode(substr((string) ($f[0]['error'] ?? ''), 0, 80)) . ')',
    isset($f[0]['error']) && strpos($f[0]['error'], 'language "fr"') !== false);
check('AST-8: checkFragment gives the settings channel the same refusals',
    count(AnnotationRules::checkFragment(['type' => 'constraint', 'assert' => '1=0', 'message' => str_repeat('x', 2001)])) === 2
    && count(AnnotationRules::checkFragment(['type' => 'constraint', 'assert' => '[a]>[b]', 'exact' => true])) === 1);
check('Logic::comparisonOps lists the operators of a condition',
    Logic::comparisonOps(Logic::parse("[a]>=1 and not([b]!='x' or [c]<2)")['ast']) === ['>=' => true, '<>' => true, '<' => true]);
// AST-4: a form's status is not a field of the dictionary, and the refusal says so.
$errs = Logic::checkRefs(Logic::parse("[f_complete]='2'")['ast'], ['a' => 'text'], [], 'when');
check('AST-4: [f_complete] is refused as a form status, not only as an unknown field (got ' . json_encode($errs) . ')',
    count($errs) === 1 && strpos($errs[0], 'not a field in this project') !== false
    && strpos($errs[0], 'the status of the form "f"') !== false && strpos($errs[0], 'cannot read a form status') !== false);
$errs = Logic::checkRefs(Logic::parse("[typo]='2'")['ast'], ['a' => 'text'], [], 'when');
check('AST-4: any other unknown field keeps the plain refusal', count($errs) === 1 && strpos($errs[0], 'form status') === false);
$errs = Logic::checkRefs(Logic::parse("[is_complete]='2'")['ast'], ['is_complete' => 'yesno'], [], 'when');
check('AST-4: a real field whose name ends in _complete is accepted', $errs === []);
$p = Logic::parsePrefix("[a]='1' or ([b]='2' and");
check('AST-3: an unfinished parenthesis leaves the condition before it', $p['length'] === 7 && $p['continues']);
$p = Logic::parsePrefix("[a]='1' and [b]='2'xyz");
check('AST-3: a condition never ends inside a word', $p['length'] === 7 && $p['continues']);
$p = Logic::parsePrefix("[a]='x\ny' and [b]='2'\nnext line");
check('AST-3: a quoted value may hold a line break', $p['length'] === 21 && !$p['continues']);
$p = Logic::parsePrefix(str_repeat("[a]='1' and ", 21) . "[a]='1'");
check('AST-3: the condition stops before the reference past the limit', $p['length'] === 20 * 12 - 5 && $p['continues']);
// Only a mode flagged "bareValue":"condition" reads a condition whole; any
// other mode keeps one word, even when the words make a condition.
check('extractTagsDetailed: a token mode reads one word of a condition-shaped value',
    AnnotationRules::extractTagsDetailed("@UVEXISTS=[specimen_id]='SP-1' and [site]='2'", '@UVEXISTS', 'token')
    === [['value' => "[specimen_id]='SP-1'", 'error' => null]]);
$f = AnnotationRules::parseAllTags("@UVEXISTS=[specimen_id]='SP-1' and [site]='2'", ['qualified' => true]);
check('a token mode (@UVEXISTS) is refused on its first word, not read as a condition',
    strpos((string) ($f[0]['error'] ?? ''), "@UVEXISTS=[specimen_id]='SP-1' is not a place to look") !== false);

// three modes on one field -> three frags, three distinct modes
$f = AnnotationRules::parseAllTags('@UVALIDATE=verhoeff @UVASSERT="[x]=[y]" @UVREQUIRED');
check('three modes -> three frags', count($f) === 3);
check('  mode set is check+constraint+required',
    ($f[0]['algorithm'] ?? '') === 'verhoeff'
    && ($f[1]['type'] ?? '') === 'constraint'
    && ($f[2]['type'] ?? '') === 'required');

// checkFragment routes required fragments
check('checkFragment: bare required -> []',
    AnnotationRules::checkFragment(['type' => 'required']) === []);
check('checkFragment: required with sound when -> []',
    AnnotationRules::checkFragment(['type' => 'required', 'when' => "[a]='1'"]) === []);
check('checkFragment: required bad when -> error',
    AnnotationRules::checkFragment(['type' => 'required', 'when' => '[a]']) !== []);

// ---- @UVUNIQUE unique mode (parseAllTags) ----
$f = AnnotationRules::parseAllTags('@UVUNIQUE');
check('unique bare -> unique frag, project scope default', is_array($f) && count($f) === 1
    && $f[0]['type'] === 'unique' && !isset($f[0]['uniqueScope']));
$f = AnnotationRules::parseAllTags('@UVUNIQUE=event');
check('unique scope shorthand', $f[0]['type'] === 'unique' && $f[0]['uniqueScope'] === 'event');
$f = AnnotationRules::parseAllTags('@UVUNIQUE=DAG');
check('unique scope shorthand case-insensitive', $f[0]['uniqueScope'] === 'dag');
$f = AnnotationRules::parseAllTags('@UVUNIQUE=weekly');
check('unique bad scope -> error', isset($f[0]['error']) && $f[0]['_tag'] === '@UVUNIQUE');
$f = AnnotationRules::parseAllTags('@UVUNIQUE={"with":["Site","batch"],"scope":"event","message":"Dup","blockSave":"hard","surveys":true}');
check('unique json -> keys carried + with lowercased', $f[0]['type'] === 'unique'
    && $f[0]['uniqueWith'] === ['site', 'batch'] && $f[0]['uniqueScope'] === 'event'
    && $f[0]['message'] === 'Dup' && $f[0]['blockSave'] === 'hard' && $f[0]['uniqueSurveys'] === true);
$f = AnnotationRules::parseAllTags('@UVUNIQUE={"with":"site"}');
check('unique with must be a list', isset($f[0]['error']));
$f = AnnotationRules::parseAllTags('@UVUNIQUE={"with":["a","b","c","d","e","f"]}');
check('unique with capped at 5', isset($f[0]['error']));
$f = AnnotationRules::parseAllTags('@UVUNIQUE={"with":["site","site"]}');
check('unique with duplicate entry -> error', isset($f[0]['error']));
$f = AnnotationRules::parseAllTags('@UVUNIQUE={"surveys":"yes"}');
check('unique surveys must be a real boolean', isset($f[0]['error']));
$f = AnnotationRules::parseAllTags('@UVUNIQUE={"frob":1}');
check('unique unknown key -> error', isset($f[0]['error']) && strpos($f[0]['error'], 'frob') !== false);

// @UVUNIQUE does not collide with the boundary rule
check('@UVUNIQUEX is a different tag', AnnotationRules::parseAllTags('@UVUNIQUEX=1') === null);

// all four modes on one field -> four frags
$f = AnnotationRules::parseAllTags('@UVALIDATE=verhoeff @UVASSERT="[x]=[y]" @UVREQUIRED @UVUNIQUE');
check('four modes -> four frags', count($f) === 4
    && ($f[0]['algorithm'] ?? '') === 'verhoeff'
    && ($f[1]['type'] ?? '') === 'constraint'
    && ($f[2]['type'] ?? '') === 'required'
    && ($f[3]['type'] ?? '') === 'unique');

// checkFragment routes unique fragments
check('checkFragment: bare unique -> []', AnnotationRules::checkFragment(['type' => 'unique']) === []);
check('checkFragment: unique bad scope -> error',
    AnnotationRules::checkFragment(['type' => 'unique', 'uniqueScope' => 'weekly']) !== []);
check('checkFragment: unique empty with -> error',
    AnnotationRules::checkFragment(['type' => 'unique', 'uniqueWith' => []]) !== []);

// @UVUNIQUE "also": other fields the value is looked for in
$f = AnnotationRules::parseAllTags('@UVUNIQUE={"also":["Typed_ID"," legacy_id "],"with":["site"]}');
check('unique also -> uniqueAlso, lowercased and trimmed', !isset($f[0]['error'])
    && $f[0]['uniqueAlso'] === ['typed_id', 'legacy_id'] && $f[0]['uniqueWith'] === ['site']);
$f = AnnotationRules::parseAllTags('@UVUNIQUE={"also":"typed_id"}');
check('unique also must be a list', isset($f[0]['error']) && strpos($f[0]['error'], '"also" must be a list') !== false);
$f = AnnotationRules::parseAllTags('@UVUNIQUE={"also":[]}');
check('unique also must not be empty', isset($f[0]['error']) && strpos($f[0]['error'], 'non-empty') !== false);
$f = AnnotationRules::parseAllTags('@UVUNIQUE={"also":["a","b","c","d","e","f"]}');
check('unique also capped at 5', isset($f[0]['error']) && strpos($f[0]['error'], 'limited to 5') !== false);
$f = AnnotationRules::parseAllTags('@UVUNIQUE={"also":["a","b","c","d","e"]}');
check('unique also: 5 fields are fine', !isset($f[0]['error']) && count($f[0]['uniqueAlso']) === 5);
$f = AnnotationRules::parseAllTags('@UVUNIQUE={"also":["a","A"]}');
check('unique also duplicate entry (any case) -> error', isset($f[0]['error']) && strpos($f[0]['error'], 'twice') !== false);
$f = AnnotationRules::parseAllTags('@UVUNIQUE={"also":["1abc"]}');
check('unique also entry must be a field name', isset($f[0]['error']) && strpos($f[0]['error'], 'not a valid REDCap field name') !== false);
$f = AnnotationRules::parseAllTags('@UVUNIQUE={"also":[7]}');
check('unique also entry must be a string', isset($f[0]['error']));
$f = AnnotationRules::parseAllTags('@UVUNIQUE={"also":["site"],"with":["Site"]}');
check('unique also and with must not share a field', isset($f[0]['error'])
    && strpos($f[0]['error'], 'in both "with" and "also"') !== false);
$f = AnnotationRules::parseAllTags('@UVUNIQUE={"also":["b"],"scope":"record"}', ['qualified' => true]);
check('unique also is refused under the record scope', isset($f[0]['error'])
    && strpos($f[0]['error'], '"also" cannot be used with "scope":"record"') !== false);
$f = AnnotationRules::parseAllTags('@UVUNIQUE={"also":["b"],"scope":"dag"}');
check('unique also with the dag scope is fine', !isset($f[0]['error']) && $f[0]['uniqueScope'] === 'dag');
check('checkFragment: unique also reaches the checker',
    AnnotationRules::checkFragment(['type' => 'unique', 'uniqueAlso' => 'x']) !== []
    && AnnotationRules::checkFragment(['type' => 'unique', 'uniqueAlso' => ['x']]) === []);

// @UVUNIQUE "max": how many records may share the value (tests/unique_max_php.php has the rest)
$f = AnnotationRules::parseAllTags('@UVUNIQUE={"max":40,"with":["site"]}');
check('unique max -> uniqueMax, a whole number', !isset($f[0]['error']) && $f[0]['uniqueMax'] === 40 && $f[0]['uniqueWith'] === ['site']);
check('unique max 1 is the rule without it',
    AnnotationRules::parseAllTags('@UVUNIQUE={"max":1,"scope":"dag"}') === AnnotationRules::parseAllTags('@UVUNIQUE={"scope":"dag"}'));
$f = AnnotationRules::parseAllTags('@UVUNIQUE={"max":"40"}');
check('unique max must be unquoted', isset($f[0]['error']) && strpos($f[0]['error'], '"max" must be a whole number from 1 to 10000') !== false);
$f = AnnotationRules::parseAllTags('@UVUNIQUE={"max":10001}');
check('unique max capped at 10000', isset($f[0]['error']) && strpos($f[0]['error'], 'from 1 to 10000') !== false);
$f = AnnotationRules::parseAllTags('@UVUNIQUE={"max":0}');
check('unique max of 0 -> error', isset($f[0]['error']));
$f = AnnotationRules::parseAllTags('@UVUNIQUE={"max":5,"message":"At most {max} per site"}');
check('unique max fills {max} in the message', !isset($f[0]['error']) && $f[0]['message'] === 'At most 5 per site');
check('checkFragment: unique max reaches the checker',
    AnnotationRules::checkFragment(['type' => 'unique', 'uniqueMax' => 3]) === []
    && AnnotationRules::checkFragment(['type' => 'unique', 'uniqueMax' => '3']) !== []
    && AnnotationRules::checkFragment(['type' => 'unique', 'uniqueMax' => 1]) !== []);

// ---- multi-format rules ("alternates") ------------------------------------
// The sample-transportation case: four ID families in one field, three of them
// carrying ISO 7064 Mod 37,36 and one (GHIT) carrying no check character.
$ALT4 = [
    ['label' => 'GHIT',       'pattern' => 'FC[1-9]-[0-9]{4}',         'algorithm' => 'none', 'lengths' => [8]],
    ['label' => 'START4KIDS', 'pattern' => 'SK[1-5]-[0-9]{4}[0-9A-Z]', 'algorithm' => 'iso7064_mod37_36', 'lengths' => [9]],
    ['label' => 'DARETB',     'pattern' => 'DT[1-2]-[0-9]{5}[0-9A-Z]', 'algorithm' => 'iso7064_mod37_36', 'lengths' => [10]],
    ['label' => 'SCREENTB',   'pattern' => 'ST[1-5]-[0-9]{5}[0-9A-Z]', 'algorithm' => 'iso7064_mod37_36', 'lengths' => [10]],
];
$altErr = function (array $alts, array $extra = []) {
    return implode(' ', fragErrors(array_merge(['type' => 'pooled', 'alternates' => $alts], $extra)));
};

check('four-family pooled rule accepted',
    fragErrors(['type' => 'pooled', 'alternates' => $ALT4, 'strip' => '-']) === []);
check('four-family SINGLE rule accepted (no lengths needed)',
    fragErrors(['type' => 'single', 'strip' => '-', 'alternates' => array_map(function ($a) {
        unset($a['lengths']); return $a;
    }, $ALT4)]) === []);

// per-alternate algorithm shorthands resolve like the rule-level one
$r = AnnotationRules::parseField('@UVALIDATE={"type":"pooled","alternates":[{"pattern":"A[0-9]{4}","algorithm":"3736","lengths":[5]}]}');
check('alternate algorithm shorthand resolves to canonical',
    !isset($r['error']) && $r['alternates'][0]['algorithm'] === 'iso7064_mod37_36');

// R6 - a pattern-less alternate would accept everything and hide the rest
check('alternate without a pattern rejected',
    strpos(implode(' ', fragErrors(['type' => 'pooled',
        'alternates' => [['algorithm' => 'none', 'lengths' => [8]]]])), 'needs a non-empty "pattern"') !== false);
$r = AnnotationRules::parseField('@UVALIDATE={"alternates":[{"algorithm":"none"}]}');
check('alternate without a pattern rejected in the JSON channel too',
    isset($r['error']) && strpos($r['error'], 'pattern') !== false);
check('pooled alternate without lengths rejected',
    strpos($altErr([['pattern' => 'A[0-9]{4}', 'algorithm' => 'none']]), 'needs "lengths"') !== false);

// R7 - a JSON object would be ordered differently by the two runtimes
$r = AnnotationRules::parseField('@UVALIDATE={"alternates":{"a":{"pattern":"A[0-9]{4}"}}}');
check('alternates as a JSON object rejected',
    isset($r['error']) && strpos($r['error'], 'not an object') !== false);

// unknown option inside an alternate must name it, not be silently dropped
check('unknown key inside an alternate rejected',
    ($r = AnnotationRules::parseField('@UVALIDATE={"alternates":[{"pattern":"A[0-9]{4}","algoritm":"none"}]}'))
    && isset($r['error']) && strpos($r['error'], 'algoritm') !== false);

// R5 - two sources of truth for one fact
// validateConfig renames the JSON key "pattern" to "idPattern", so that is what
// the fragment carries by the time checkFragment sees it.
check('alternates + rule-level pattern rejected',
    strpos($altErr($ALT4, ['idPattern' => 'A[0-9]{4}']), 'must not also set a rule-level "pattern"') !== false);
check('alternates + rule-level idLengths rejected',
    strpos($altErr($ALT4, ['idLengths' => [8]]), 'must not also set rule-level') !== false);
check('alternates + rule-level idMinLen rejected',
    strpos($altErr($ALT4, ['idMinLen' => 8]), 'must not also set rule-level') !== false);

// R9 - caps
check('more than 8 alternates rejected', strpos($altErr(array_map(function ($i) {
    return ['pattern' => 'A' . $i . '[0-9]{4}', 'algorithm' => 'none', 'lengths' => [6]];
}, range(1, 9))), 'at most') !== false);
check('over-long alternate label rejected',
    strpos($altErr([['label' => str_repeat('x', 41), 'pattern' => 'A[0-9]{4}',
        'algorithm' => 'none', 'lengths' => [5]]]), 'label') !== false);

// R8 - a bad pattern on ANY alternate fails the WHOLE rule, and names it
check('a risky pattern in alternate 2 fails the rule and names the alternate',
    strpos($altErr([
        ['label' => 'ok',  'pattern' => 'A[0-9]{4}', 'algorithm' => 'none', 'lengths' => [5]],
        ['label' => 'bad', 'pattern' => '(a+)+$',    'algorithm' => 'none', 'lengths' => [7]],
    ]), 'bad: ') !== false);
check('an unknown algorithm on an alternate names the alternate',
    strpos($altErr([['label' => 'z', 'pattern' => 'A[0-9]{4}',
        'algorithm' => 'nosuchalgo', 'lengths' => [5]]]), 'z: unknown algorithm') !== false);

// R1 - the union is what the sum-swallow proof runs over. Individually safe,
// jointly unsafe: 9 = 5 + 4.
check('cross-alternate sum-swallow rejected (9 = 5 + 4)',
    strpos($altErr([
        ['pattern' => 'A[0-9A-Z]{8}', 'algorithm' => 'none', 'lengths' => [9]],
        ['pattern' => 'B[0-9A-Z]{4}', 'algorithm' => 'none', 'lengths' => [5]],
        ['pattern' => 'C[0-9A-Z]{3}', 'algorithm' => 'none', 'lengths' => [4]],
    ]), 'swallow') !== false);
check('the four-family union 8/9/10 is safe', $altErr($ALT4) === '');

// Helpers for the shape-ownership tests below: a minted ID, the same ID with
// its check character corrupted (same character class, so the shape still
// matches), and compact views of the two runtime verdicts.
$withCheck = function ($body) {
    return $body . CheckCharacter::compute('iso7064_mod37_36', str_replace('-', '', $body));
};
$breakCheck = function ($id) {
    $c = substr($id, -1);
    return substr($id, 0, -1) . ($c === 'A' ? 'B' : 'A');
};
$pooledSegs = function (array $alts, $v) {
    $segs = CheckCharacter::pooledParse(['type' => 'pooled', 'alternates' => $alts], $v);
    if ($segs === null) return 'null';
    return implode(' ', array_map(function ($s) {
        return $s['type'] === 'id' ? $s['id'] . ':' . ($s['valid'] ? 'ok' : 'bad') . ':' . $s['alt']
                                   : 'junk:' . $s['text'];
    }, $segs));
};
$singleReason = function (array $alts, $v) {
    $r = CheckCharacter::validateSingleField(['strip' => '-', 'alternates' => $alts], $v);
    return ($r['ok'] ? 'ok' : 'bad') . ':' . $r['reason'];
};

// R3 - a format-only alternate may share a length with a check-bearing one
// when the shapes are disjoint. The blunt shared-length refusal this replaced
// could not tell AA/BB apart from a real overlap.
$R3 = [
    ['pattern' => 'AA[0-9]{7}',         'algorithm' => 'none',             'lengths' => [9]],
    ['pattern' => 'BB[0-9]{6}[0-9A-Z]', 'algorithm' => 'iso7064_mod37_36', 'lengths' => [9]],
];
$bb = $withCheck('BB123456');
check('R3 format-only and check-bearing alternates may share a length', $altErr($R3) === '');
check('R3 pooled: a good check-bearing ID verifies', $pooledSegs($R3, $bb) === $bb . ':ok:1');
check('R3 pooled: a corrupted check-bearing ID is flagged',
    $pooledSegs($R3, $breakCheck($bb)) === $breakCheck($bb) . ':bad:1');
check('R3 pooled: a format-only ID of the same length is accepted',
    $pooledSegs($R3, 'AA1234567') === 'AA1234567:ok:0');
check('R3 pooled: a mixed run splits at the right boundaries',
    $pooledSegs($R3, 'AA1234567' . $bb . $breakCheck($bb))
    === 'AA1234567:ok:0 ' . $bb . ':ok:1 ' . $breakCheck($bb) . ':bad:1');

// The driving real-world case: HIV viral-load sample codes. C-Z codes carry a
// check character, legacy A/B codes do not, and both are 6 characters long.
$HIV = [
    ['label' => 'Check character verified code',     'pattern' => '[C-Z][0-9]{4}[0-9A-Z]',
     'algorithm' => 'iso7064_mod37_36', 'lengths' => [6]],
    ['label' => 'Non Check character verified code', 'pattern' => '[AB][0-9]{5}',
     'algorithm' => 'none', 'lengths' => [6]],
];
$hivTag = '@UVALIDATE={"type":"pooled","strip":"-","blockSave":"hard","alternates":['
    . '{"label":"Check character verified code","pattern":"[C-Z][0-9]{4}[0-9A-Z]","algorithm":"3736","lengths":[6]},'
    . '{"label":"Non Check character verified code","pattern":"[AB][0-9]{5}","algorithm":"none","lengths":[6]}]}';
$r = AnnotationRules::parseField($hivTag);
check('HIV the pooled action tag parses clean', !isset($r['error']) && count($r['alternates']) === 2);
$hivSingle = array_map(function ($a) { unset($a['lengths']); return $a; }, $HIV);
check('HIV the single-value rule parses clean',
    fragErrors(['type' => 'single', 'alternates' => $hivSingle]) === []);
$c1 = $withCheck('C1234');
$z9 = $withCheck('Z9876');
check('HIV pooled: a check-character code verifies', $pooledSegs($HIV, $c1) === $c1 . ':ok:0');
check('HIV pooled: a corrupted check-character code is flagged',
    $pooledSegs($HIV, $breakCheck($c1)) === $breakCheck($c1) . ':bad:0');
check('HIV pooled: a legacy A/B code is accepted on format',
    $pooledSegs($HIV, 'A12345') === 'A12345:ok:1' && $pooledSegs($HIV, 'B00001') === 'B00001:ok:1');
check('HIV pooled: a jammed mixed run splits and verifies',
    $pooledSegs($HIV, $c1 . 'A12345' . $z9) === $c1 . ':ok:0 A12345:ok:1 ' . $z9 . ':ok:0');
check('HIV pooled: a corrupted member inside a run is still caught',
    $pooledSegs($HIV, $breakCheck($c1) . 'A12345') === $breakCheck($c1) . ':bad:0 A12345:ok:1');
check('HIV single: a check-character code verifies', $singleReason($hivSingle, $c1) === 'ok:valid');
check('HIV single: a corrupted check-character code is a check error',
    $singleReason($hivSingle, $breakCheck($c1)) === 'bad:check-character');
check('HIV single: a legacy A/B code is accepted', $singleReason($hivSingle, 'A12345') === 'ok:valid');
check('HIV single: anything else is a format error', $singleReason($hivSingle, 'A1234X') === 'bad:format');

// Review 3, H5: regex syntax is not a separator that cleaning must keep. The
// comma of a {n,m} quantifier and the ":" "=" "!" "<" ">" and group name of a
// "(?..." prefix used to be collected as literal characters.
check('patternLiterals: separators are kept', CheckCharacter::patternLiterals('FC[1-9]-[0-9]{4}') === '-');
check('patternLiterals: a {n,m} comma is syntax', CheckCharacter::patternLiterals('Ad{6,7}') === '');
check('patternLiterals: (?: (?= (?! (?<= (?<! (?<name> prefixes are syntax',
    CheckCharacter::patternLiterals('(?:P-)?(?=S)(?!X)(?<=Y)?(?<!Z)?(?<grp>SK)[0-9]{4}') === '-');
check('patternLiterals: escaped metacharacters are literal, so an escaped {2,3} keeps its comma',
    CheckCharacter::patternLiterals('A\.B\{2,3\}') === '.{,}');
check('patternLiterals: a "{" that is not a quantifier is left alone (it is a metacharacter)',
    CheckCharacter::patternLiterals('A{B') === '');
check('patternLiterals: an escaped separator is literal', CheckCharacter::patternLiterals('A\:B') === ':'
    && CheckCharacter::patternLiterals('A\x3AB') === ':' && CheckCharacter::patternLiterals('A\/B\d') === '/');
check('patternLiterals legacy: the pre-rc.2 reader, kept only to grandfather KEEP verdicts',
    CheckCharacter::patternLiterals('(?:SK)\d{2,3}', true) === ':,' && CheckCharacter::patternLiterals('A\:B', true) === '');
// Review 4, I1: main counted syntax characters as kept, so these siblings agreed
// by accident and saved. Their runtime KEEP union is unchanged, so they stay
// accepted rather than turning a working field into a configuration notice.
foreach ([
    [['(?:SK)[0-9]{4}[0-9A-Z]', [7]],    ['A:B[0-9]{3}', [6]]],
    [['(?=D)[A-Z0-9]{5}[0-9A-Z]', [6]],  ['A=[0-9]{2}', [4]]],
    [['(?<p>ST)[0-9]{3}[0-9A-Z]', [6]],  ['Q<[0-9]{2}>', [5]]],
    [['[A-Z][0-9]{5,6}', [6, 7]],        ['X,[0-9]{3}', [5]]],
] as $g) {
    check('I1 a KEEP verdict main reached is grandfathered: ' . $g[0][0] . ' / ' . $g[1][0],
        $altErr([
            ['label' => 'K', 'pattern' => $g[0][0], 'algorithm' => 'none', 'lengths' => $g[0][1]],
            ['label' => 'F', 'pattern' => $g[1][0], 'algorithm' => 'none', 'lengths' => $g[1][1]],
        ]) === '');
}
// Review 5, J1: the grandfather clause must not admit a rule whose runtime
// cleaning changes. LG\/ is now kept as a separator, which would keep "/" for
// the SK sibling too and turn "SK1234Z/SK5678S" - clean before - into junk.
$J1 = [['label' => 'SK', 'pattern' => 'SK[0-9]{4}[0-9A-Z]', 'algorithm' => 'iso7064_mod37_36', 'lengths' => [7]],
       ['label' => 'LG', 'pattern' => 'LG\/[0-9]{5}',       'algorithm' => 'none',             'lengths' => [8]]];
check('J1 a newly kept escaped separator is not grandfathered',
    strpos($altErr($J1), 'disagree about which characters survive cleaning (/)') !== false
    && strpos($altErr($J1, ['keepChars' => ';']), 'disagree about which characters survive cleaning (/)') !== false);
check('J1 ... declaring it in keepChars is still the escape hatch', $altErr($J1, ['keepChars' => '/']) === '');
check('J1 ... and a sibling that already keeps "/" literally leaves the union unchanged, so it stands',
    $altErr([['label' => 'SK', 'pattern' => 'SK/[0-9]{4}[0-9A-Z]', 'algorithm' => 'iso7064_mod37_36', 'lengths' => [8]],
             ['label' => 'LG', 'pattern' => 'LG\/[0-9]{5}',        'algorithm' => 'none',             'lengths' => [8]]]) === '');
check('KEEP gate: a (?:...) alternate beside a plain one is not refused',
    $altErr([
        ['label' => 'GRP', 'pattern' => '(?:SK)[1-5][0-9]{4}[0-9A-Z]', 'algorithm' => 'iso7064_mod37_36', 'lengths' => [8]],
        ['label' => 'OLD', 'pattern' => 'FC[1-9][0-9]{4}',             'algorithm' => 'none',             'lengths' => [7]],
    ]) === '');
check('KEEP gate: a {n,m} alternate beside a fixed-length one is not refused',
    $altErr([
        ['label' => 'CHK', 'pattern' => '[A-Z][0-9A-Z]{7,8}', 'algorithm' => 'iso7064_mod37_36', 'lengths' => [9]],
        ['label' => 'OLD', 'pattern' => '[A-Z][0-9]{7}',      'algorithm' => 'none',             'lengths' => [8]],
    ]) === '');
check('KEEP: commas typed between {n,m} pooled members are dropped, not junk',
    CheckCharacter::validatePooledField(['type' => 'pooled', 'algorithm' => 'none',
        'idPattern' => '[A-Z][0-9]{6,7}', 'idLengths' => [7, 8]], 'A123456,B1234567')['ok'] === true);

// R2 - KEEP is computed once for the whole field, so an algorithm that can emit
// "*" changes what survives cleaning for its siblings too
check('alternates disagreeing about the kept character set rejected',
    strpos($altErr([
        ['pattern' => 'AA[0-9]{6}[0-9A-Z]', 'algorithm' => 'iso7064_mod37_2',  'lengths' => [9]],
        ['pattern' => 'BB[0-9]{7}[0-9A-Z]', 'algorithm' => 'iso7064_mod37_36', 'lengths' => [10]],
    ]), 'disagree about which characters survive') !== false);
check('declaring the union in keepChars is the escape hatch',
    $altErr([
        ['pattern' => 'AA[0-9]{6}[0-9A-Z]', 'algorithm' => 'iso7064_mod37_2',  'lengths' => [9]],
        ['pattern' => 'BB[0-9]{7}[0-9A-Z]', 'algorithm' => 'iso7064_mod37_36', 'lengths' => [10]],
    ], ['keepChars' => '*']) === '');

// R4 (M-03 generalised) - only the FORMAT-ONLY alternates can create count
// ambiguity, so the driving case keeps expectedIds while two unpinned
// format-only families lose it.
check('expectedIds kept when only ONE format-only length exists (the GHIT case)',
    $altErr($ALT4, ['expectedIds' => 4]) === '');
check('expectedIds refused when two format-only alternates differ in length',
    strpos($altErr([
        ['pattern' => 'A[0-9A-Z]{3}', 'algorithm' => 'none', 'lengths' => [4]],
        ['pattern' => 'B[0-9A-Z]{4}', 'algorithm' => 'none', 'lengths' => [5]],
    ], ['expectedIds' => 2]), 'ambiguous') !== false);
check('expectedIds kept when every alternate carries a check character',
    $altErr([
        ['pattern' => 'A[0-9]{3}[0-9A-Z]', 'algorithm' => 'iso7064_mod37_36', 'lengths' => [5]],
        ['pattern' => 'B[0-9]{5}[0-9A-Z]', 'algorithm' => 'iso7064_mod37_36', 'lengths' => [7]],
    ], ['expectedIds' => 2]) === '');

// the whole tag, end to end through the annotation channel
$tag = '@UVALIDATE={"type":"pooled","strip":"-","blockSave":"hard","alternates":['
    . '{"label":"GHIT","pattern":"FC[1-9]-[0-9]{4}","algorithm":"none","lengths":[8]},'
    . '{"label":"START4KIDS","pattern":"SK[1-5]-[0-9]{4}[0-9A-Z]","algorithm":"3736","lengths":[9]},'
    . '{"label":"DARETB","pattern":"DT[1-2]-[0-9]{5}[0-9A-Z]","algorithm":"3736","lengths":[10]},'
    . '{"label":"SCREENTB","pattern":"ST[1-5]-[0-9]{5}[0-9A-Z]","algorithm":"3736","lengths":[10]}]}';
$r = AnnotationRules::parseField($tag);
check('the four-family action tag parses clean end to end',
    !isset($r['error']) && count($r['alternates']) === 4
    && $r['alternates'][1]['algorithm'] === 'iso7064_mod37_36'
    && $r['blockSave'] === 'hard' && $r['type'] === 'pooled');


// ---- adversarial review 2026-08-27: the config-time gates it got past ------
$MOD = 'iso7064_mod37_36';

// H-01: a format-only alternate accepts on shape alone and the first accept
// wins, so a permissive one silently disables a check-bearing sibling. Pattern
// subsumption is undecidable; the guard asks the decidable question instead -
// is there a CONCRETE string both accept?
check('H-01 permissive format-only alternate refused (declared first)',
    strpos($altErr([
        ['label' => 'catchall', 'pattern' => '[A-Z0-9-]+',              'algorithm' => 'none'],
        ['label' => 'SK',       'pattern' => 'SK[1-5]-[0-9]{4}[0-9A-Z]', 'algorithm' => $MOD],
    ], ['type' => 'single']), 'its check character never tested') !== false);
check('H-01 caught regardless of declaration order',
    strpos($altErr([
        ['label' => 'SK',       'pattern' => 'SK[1-5]-[0-9]{4}[0-9A-Z]', 'algorithm' => $MOD],
        ['label' => 'catchall', 'pattern' => '[A-Z0-9-]+',              'algorithm' => 'none'],
    ], ['type' => 'single']), 'its check character never tested') !== false);
check('H-01 the error names a concrete overlapping value',
    strpos($altErr([
        ['label' => 'catchall', 'pattern' => '[A-Z0-9-]+',              'algorithm' => 'none'],
        ['label' => 'SK',       'pattern' => 'SK[1-5]-[0-9]{4}[0-9A-Z]', 'algorithm' => $MOD],
    ], ['type' => 'single']), 'SK1-00000') !== false);
// The reviewer's repro of why the refusal stays even with shape ownership: an
// O for a 0, a dropped digit, a 1 for an I all break the SK shape, so the
// catch-all takes them on format. Ownership only covers corruptions that keep
// the check-bearing shape, so the save-time refusal is what protects these.
$CATCH = ['label' => 'catchall', 'pattern' => '[A-Z0-9-]+',              'algorithm' => 'none'];
$SK    = ['label' => 'SK',       'pattern' => 'SK[1-5]-[0-9]{4}[0-9A-Z]', 'algorithm' => $MOD];
$sk    = $withCheck('SK1-0427');
foreach (['SK1-O427', 'SK1-427', 'SKI-0427'] as $broken) {
    check('H-01 runtime: a shape-breaking mis-scan (' . $broken . ') passes the catch-all, hence the refusal',
        $singleReason([$CATCH, $SK], $broken . substr($sk, -1)) === 'ok:valid');
}
// Shape ownership is the runtime backstop when an overlap slips past the save
// gate (a stale rule, a probe that cannot reach the overlap): inside the SK
// shape the check decides, in either declaration order.
foreach ([[$CATCH, $SK], [$SK, $CATCH]] as $oi => $pair) {
    check('ownership: a good SK ID verifies, order ' . $oi, $singleReason($pair, $sk) === 'ok:valid');
    check('ownership: a bad check inside the SK shape is a check error, order ' . $oi,
        $singleReason($pair, $breakCheck($sk)) === 'bad:check-character');
    check('ownership: a non-SK value falls to the catch-all, order ' . $oi,
        $singleReason($pair, 'XYZ-123') === 'ok:valid');
}
// ...and disjoint prefixes are still fine, single AND pooled: the driving case
// declares its format-only family FIRST and must keep working.
check('H-01 the driving case (disjoint shapes) still accepted, single',
    fragErrors(['type' => 'single', 'strip' => '-', 'alternates' => array_map(function ($a) {
        unset($a['lengths']); return $a;
    }, $ALT4)]) === []);
check('H-01 the driving case still accepted, pooled',
    fragErrors(['type' => 'pooled', 'strip' => '-', 'alternates' => $ALT4]) === []);
// no value fits both, so no claim is made (the alternation is read, not skipped)
check('H-01 stays silent when no witness can be built',
    $altErr([
        ['label' => 'wild', 'pattern' => '[C-Z][A-Z0-9-]*', 'algorithm' => 'none'],
        ['label' => 'grp',  'pattern' => '(A|B)[0-9]{3}', 'algorithm' => $MOD],
    ], ['type' => 'single']) === '');

// H-02: the KEEP map was keyed by display name, so two alternates sharing a
// label overwrote each other - and when every entry shared one label the map
// collapsed to a single row and the comparison was skipped outright.
$keepPair = function ($l1, $l2) {
    return implode(' ', fragErrors(['type' => 'pooled', 'alternates' => [
        ['label' => $l1, 'pattern' => 'AA[0-9]{6}[0-9A-Z]', 'algorithm' => 'iso7064_mod37_2',  'lengths' => [9]],
        ['label' => $l2, 'pattern' => 'BB[0-9]{7}[0-9A-Z]', 'algorithm' => 'iso7064_mod37_36', 'lengths' => [10]],
    ]]));
};
check('H-02 distinct labels: KEEP disagreement refused',
    strpos($keepPair('QR', 'QR2'), 'disagree about which characters survive') !== false);
check('H-02 DUPLICATE labels no longer collapse the gate',
    strpos($keepPair('QR', 'QR'), 'disagree about which characters survive') !== false);
check('H-02 the duplicate-label message still distinguishes the two entries',
    strpos($keepPair('QR', 'QR'), 'alternate 2') !== false);

// M-01: alternatesOf refuses a non-ASCII label at RUNTIME, so one that only
// passed a length check here would save clean and kill the rule on the form.
check('M-01 non-ASCII alternate label refused at config time',
    strpos($altErr([['label' => "A\xE2\x80\x94B", 'pattern' => 'A[0-9]{4}', 'algorithm' => 'none']],
        ['type' => 'single']), 'printable ASCII') !== false);
// M-04: an alternate's own strip reaches normalize() exactly as the rule-level
// one does, and the runtimes split it differently outside printable ASCII.
check('M-04 non-ASCII alternate strip refused at config time',
    strpos($altErr([['pattern' => 'A[0-9]{4}', 'algorithm' => 'none', 'strip' => "\xE2\x80\x94"]],
        ['type' => 'single']), 'printable ASCII') !== false);
check('M-04 an ASCII alternate strip is still accepted',
    $altErr([['pattern' => 'A[0-9]{4}', 'algorithm' => 'none', 'strip' => '-']], ['type' => 'single']) === '');

// L-01: the union cap only runs on the POOLED path, so without a per-entry
// bound a single-type rule could carry an arbitrarily long list into config.
check('L-01 an over-long per-alternate lengths list is refused',
    ($r = AnnotationRules::parseField('@UVALIDATE={"type":"single","alternates":[{"pattern":"A[0-9]{4}",'
        . '"algorithm":"none","lengths":[' . implode(',', range(1, 40)) . ']}]}'))
    && isset($r['error']) && strpos($r['error'], 'at most') !== false);
check('L-01 a list at the cap is still accepted',
    !isset(AnnotationRules::parseField('@UVALIDATE={"type":"single","alternates":[{"pattern":"A[0-9]{4}",'
        . '"algorithm":"none","lengths":[' . implode(',', range(1, 32)) . ']}]}')['error']));

// Round 2 lows: checkFragment is public and documented as THE shared
// validator returning a list of error strings, so a malformed alternates must
// be REPORTED there, not throw (validateSettings swallows a throw into an
// allowed save) and not be skipped while both runtimes refuse it.
check('L-1 a non-list alternates is reported, not thrown',
    ($e = AnnotationRules::checkFragment(['type' => 'single', 'alternates' => ['a' => ['pattern' => 'A[0-9]{4}']]]))
    && is_array($e) && count($e) === 1 && strpos($e[0], 'JSON list') !== false);
check('L-2 an empty alternates list is reported',
    count(AnnotationRules::checkFragment(['type' => 'single', 'alternates' => []])) === 1);
check('L-4 alternates on a rule kind that never reads it is refused',
    strpos(implode(' ', AnnotationRules::checkFragment(
        ['type' => 'unique', 'alternates' => [['pattern' => 'A[0-9]{4}']]])), 'applies only to ID checks') !== false);
foreach (['constraint', 'required', 'choices'] as $mode) {
    check('L-4 ... and on ' . $mode,
        strpos(implode(' ', AnnotationRules::checkFragment(
            ['type' => $mode, 'alternates' => [['pattern' => 'A[0-9]{4}']]])), 'applies only to ID checks') !== false);
}
check('L-5 the alternate count is refused before the list is normalized',
    isset(AnnotationRules::normalizeAlternates(
        array_fill(0, 20000, ['pattern' => 'A[0-9]{4}', 'algorithm' => 'none']))['error']));

// patternOverlap decides overlap exactly. It reads the ordinary ways an ID
// family is written - a group, an alternation of prefixes, a negated class, an
// optional non-capturing group, a named group - and gives a concrete example.
$ovEx = function ($a, $b, $len = null) {
    $r = CheckCharacter::patternOverlap($a, $b, $len);
    return $r['overlap'] === null ? 'unknown' : ($r['overlap'] ? $r['example'] : 'disjoint');
};
check('patternOverlap: a group', in_array($ovEx('(SK|DT)[1-5]-[0-9]{4}[0-9A-Z]', '[A-Z0-9-]+'), ['SK1-00000', 'DT1-00000'], true));
check('patternOverlap: top-level alternation, either branch',
    $ovEx('SK1-[0-9]{4}[0-9A-Z]|SK2-[0-9]{4}[0-9A-Z]', 'SK2-[0-9]{5}') === 'SK2-00000');
check('patternOverlap: a negated class', $ovEx('[^a-z]K[1-5]-[0-9]{4}[0-9A-Z]', '[A-Z0-9-]+') === '0K1-00000');
check('patternOverlap: an optional non-capturing group',
    $ovEx('(?:P-)?SK[1-5]-[0-9]{4}[0-9A-Z]', 'P-[A-Z0-9-]+') === 'P-SK1-00000');
check('patternOverlap: a named group is an ordinary group', $ovEx('(?<x>[A-Z])[0-9]{8}', '[0-9A-Z]{9}') === 'A00000000');
check('patternOverlap: disjoint prefixes', $ovEx('(SK|DT)[1-5]-[0-9]{4}[0-9A-Z]', 'FC[1-9]-[0-9]{4}') === 'disjoint');
check('patternOverlap: the HIV families are disjoint at their length and at any length',
    $ovEx('[C-Z][0-9]{4}[0-9A-Z]', '[AB][0-9]{5}', 6) === 'disjoint'
    && $ovEx('[C-Z][0-9]{4}[0-9A-Z]', '[AB][0-9]{5}') === 'disjoint');
// lookaround is read as a superset; an overlap found there is reported only if
// the real patterns confirm it, otherwise the answer is unknown
check('patternOverlap: lookaround overlap whose first example the real pattern rejects is unknown',
    $ovEx('(?=SK)[A-Z]{2}[0-9]{5}', '[A-Z0-9]{7}') === 'unknown');
check('patternOverlap: lookaround overlap the real patterns confirm',
    $ovEx('(?=A)[A-Z]{2}[0-9]{5}', '[A-Z0-9]{7}') === 'AA00000');
check('patternOverlap: lookaround overlap the real patterns refute is unknown',
    $ovEx('(?=[A-Z])[0-9A-Z]{9}', '[0-9]{9}') === 'unknown');
check('patternOverlap: a lookaround superset that is disjoint proves disjoint',
    $ovEx('(?=SK)[A-Z]{2}[0-9]{5}', '[0-9]{7}') === 'disjoint');
check('patternOverlap: a backreference is unknown', $ovEx('([A-Z])\\1[0-9]{7}', '[0-9A-Z]{9}') === 'unknown');
// The reviewer's misses of the sampling probe: overlaps neither sample reached.
check('patternOverlap: an overlap at the shared length only (SK[0-9]+ vs 9 chars)',
    $ovEx('SK[0-9]+[0-9A-Z]', '[A-Z0-9]{9}', 9) === 'SK0000000');
check('patternOverlap: an overlap in the middle of a range ([A-Z] vs [B-Y0-9])',
    $ovEx('[A-Z][0-9]{4}[0-9A-Z]', '[B-Y0-9][0-9]{5}', 6) === 'B00000');
check('patternOverlap: a subset family (M-codes inside [A-Z])',
    $ovEx('[A-Z][0-9]{4}[0-9A-Z]', 'M[0-9]{5}', 6) === 'M00000');
check('patternOverlap: values are uppercased, so lowercase-only shapes never meet',
    $ovEx('[a-z]{3}', '[a-z]{3}') === 'disjoint');
// every example it DOES return is a genuine member of both patterns
foreach ([['SK[1-5]-[0-9]{4}[0-9A-Z]', '[A-Z0-9-]+'], ['(SK|DT)[1-5]-[0-9]{4}[0-9A-Z]', 'DT[0-9-]{6}[A-Z0-9]'],
          ['[^a-z]K[1-5]-[0-9]{4}[0-9A-Z]', '.{9}'], ['\D[0-9A-Z]{8}', '[0-9A-Z]{9}'],
          ['A(B(C|D)E)?[0-9]{2}', 'ABDE[0-9]+'], ['FC[1-9]-[0-9]{4}', 'F[A-Z][0-9]-[0-9]*']] as $pair) {
    $why = '';
    $ex = $ovEx($pair[0], $pair[1]);
    check('patternOverlap example is a member of both: ' . $pair[0] . ' / ' . $pair[1],
        $ex !== 'unknown' && $ex !== 'disjoint'
        && CheckCharacter::patTest(CheckCharacter::gatePattern($pair[0], $why, true), $ex)
        && CheckCharacter::patTest(CheckCharacter::gatePattern($pair[1], $why, true), $ex));
}

// ---- review 2026-11-13, VAL-3: one search budget per rule, answers kept ----
// Every request builds its rules again, and four wide formats beside four
// asked 64 questions of up to 400,000 visits each: 1.1 s per request for one
// accepted annotation. The budget is counted in product states visited, so
// these checks hold on any machine.
$wideK = function ($letter) { return '[A-Z0-9]{0,30}' . $letter . '[E-Z0-9]{0,30}'; };
$wideF = function ($n) { return '[E-Z0-9]{0,31}[E-Z0-9]{0,' . $n . '}'; };
$full = 1000000;
$b1 = $full;
$r1 = CheckCharacter::patternOverlap($wideK('A'), $wideF(31), 40, $b1);
$cost = $full - $b1;
check('VAL-3: a wide pair is proven disjoint, and the visits it took come off the caller\'s budget (' . $cost . ')',
    $r1 === ['overlap' => false, 'example' => null] && $cost > 100 && $cost < CheckCharacter::OVERLAP_RULE_VISITS / 10);
$b2 = $full;
$r2 = CheckCharacter::patternOverlap($wideK('A'), $wideF(31), 40, $b2);
check('VAL-3: the same question again gets the same answer and is charged the same', $r2 === $r1 && $full - $b2 === $cost);
$b3 = $cost - 1;
$r3 = CheckCharacter::patternOverlap($wideK('A'), $wideF(31), 40, $b3);
check('VAL-3: a budget one visit short gives "unknown" and is spent, kept answer or not', $r3['overlap'] === null && $b3 === 0);
$b4 = $cost;
$r4 = CheckCharacter::patternOverlap($wideK('A'), $wideF(31), 40, $b4);
check('VAL-3: a budget of exactly the cost is enough', $r4['overlap'] === false && $b4 === 0);
$b5 = 10;
$r5 = CheckCharacter::patternOverlap($wideK('B'), $wideF(31), 40, $b5);
$r6 = CheckCharacter::patternOverlap($wideK('B'), $wideF(31), 40);
check('VAL-3: a search that ran out is not kept as the answer to a caller with more visits',
    $r5['overlap'] === null && $b5 === 0 && $r6['overlap'] === false);
check('VAL-3: without a budget a question still has ' . CheckCharacter::OVERLAP_MAX_VISITS . ' visits of its own',
    CheckCharacter::patternOverlap($wideK('C'), $wideF(31), 44)['overlap'] === false);
$wideRule = function (array $lens) use ($wideK, $wideF, $MOD) {
    $alts = [];
    foreach (['A', 'B', 'C', 'D'] as $p) $alts[] = ['label' => 'K' . $p, 'pattern' => $wideK($p), 'algorithm' => $MOD, 'lengths' => $lens];
    foreach ([31, 32, 33, 34] as $nF) $alts[] = ['label' => 'F' . $nF, 'pattern' => $wideF($nF), 'algorithm' => 'none', 'lengths' => $lens];
    return $alts;
};
check('VAL-3: four wide formats beside four, at one length, fit the rule\'s budget', $altErr($wideRule([40])) === '');
$past = $altErr($wideRule([40, 44, 48, 52]));
check('VAL-3: at four lengths the 64 questions are past the rule\'s budget and the rule is refused, each question well inside it',
    strpos($past, 'too complex to prove') !== false && 64 * $cost > CheckCharacter::OVERLAP_RULE_VISITS);
check('VAL-3: validated again, with every answer in memory, the rule gets the same verdict',
    $altErr($wideRule([40, 44, 48, 52])) === $past && $altErr($wideRule([40])) === '');
// one pattern on four format-only alternates is one question per check-bearing sibling, not four
$sameF = $wideRule([40, 44, 48, 52]);
foreach ([4, 5, 6, 7] as $ix) $sameF[$ix]['pattern'] = $wideF(31);
check('VAL-3: alternates that share a pattern share its questions (the reviewed 711-byte rule passes)', $altErr($sameF) === '');
// ...and the guard now fires on all three shapes that bypassed it in round 1
foreach (['(SK|DT)[1-5]-[0-9]{4}[0-9A-Z]',
          'SK1-[0-9]{4}[0-9A-Z]|SK2-[0-9]{4}[0-9A-Z]',
          '[^a-z]K[1-5]-[0-9]{4}[0-9A-Z]'] as $ck) {
    check('H-1 the overlap guard fires on ' . $ck,
        strpos($altErr([
            ['label' => 'legacy', 'pattern' => '[A-Z0-9-]+', 'algorithm' => 'none'],
            ['label' => 'SK',     'pattern' => $ck,          'algorithm' => $MOD],
        ], ['type' => 'single']), 'its check character never tested') !== false);
}
// a genuinely disjoint alternation family is still accepted
check('H-1 a disjoint alternation family is not refused',
    $altErr([
        ['label' => 'GHIT', 'pattern' => 'FC[1-9]-[0-9]{4}',              'algorithm' => 'none'],
        ['label' => 'SKDT', 'pattern' => '(SK|DT)[1-5]-[0-9]{4}[0-9A-Z]', 'algorithm' => $MOD],
    ], ['type' => 'single']) === '');

// ---- round 3 ------------------------------------------------------------
// H-1: "cannot tell" is UNKNOWN, not "safe". A check-bearing pattern the old
// builder could not analyse silenced the guard completely, and every
// mis-scanned ID of that family was recorded as clean. Each of these overlaps
// LEGACY or cannot be proved not to, so each is refused.
foreach (['(?=[A-Z])[0-9A-Z]{9}', '(?![0])[0-9A-Z]{9}', '(?<x>[A-Z])[0-9]{8}', '([A-Z])\\1[0-9]{7}'] as $opaque) {
    check('H-1 a lookaround/backreference/named-group pattern overlapping LEGACY is refused: ' . $opaque,
        $altErr([
            ['label' => 'LEGACY', 'pattern' => '[0-9A-Z]{9}', 'algorithm' => 'none'],
            ['label' => 'MINTED', 'pattern' => $opaque,       'algorithm' => $MOD],
        ], ['type' => 'single']) !== '');
}
// The negated shorthands are ordinary regex, so the reader covers them rather
// than refusing the rule that uses them.
check('H-1 the overlap reader covers the negated shorthands and \b',
    $ovEx('\D[0-9A-Z]{8}', '[0-9A-Z]{9}') === 'A00000000'
    && $ovEx('\S[0-9]{8}', '[0-9]{9}') === '000000000'
    && $ovEx('\b[A-Z]{9}', '[0-9]{9}') === 'disjoint');
check('H-1 a rule using them is still accepted when the shapes are disjoint',
    $altErr([
        ['label' => 'GHIT', 'pattern' => '[^a-z]C[1-9]-[0-9]{4}',   'algorithm' => 'none'],
        ['label' => 'S4K',  'pattern' => '\D[0-9]{4}[0-9A-Z]{4}',   'algorithm' => $MOD],
    ], ['type' => 'single']) === '');
// A pooled parser only tries a format at its declared lengths, so alternates
// with no length in common never compete and need no proof - an unanalysable
// pattern is fine there...
// (The unanalysable pattern was a backreference until the gate refused those
// outright, review 2026-11-13 VAL-5; a quantifier past the reader's cap is one
// the gate still admits.)
check('H-1 pooled is not refused for an unanalysable pattern at a different length',
    $altErr([
        ['label' => 'GHIT',   'pattern' => 'FC[1-9]-[0-9]{4}', 'algorithm' => 'none', 'lengths' => [8]],
        ['label' => 'MINTED', 'pattern' => '[A-Z]{2,300}[1-9]-[0-9]{5}', 'algorithm' => $MOD, 'lengths' => [9]],
    ]) === '');
check('VAL-5: a backreference in an alternate is refused by the pattern gate',
    strpos($altErr([
        ['label' => 'GHIT',   'pattern' => 'FC[1-9]-[0-9]{4}', 'algorithm' => 'none', 'lengths' => [8]],
        ['label' => 'MINTED', 'pattern' => '([A-Z])\1[1-9]-[0-9]{5}', 'algorithm' => $MOD, 'lengths' => [9]],
    ]), 'MINTED: the format pattern uses PCRE syntax that a browser cannot run or reads as other characters') !== false);
check('H-1 ... a pooled overlap at a shared length is refused by the probe',
    strpos($altErr([
        ['label' => 'GHIT',   'pattern' => '[0-9A-Z]{9}',      'algorithm' => 'none', 'lengths' => [9]],
        ['label' => 'MINTED', 'pattern' => '\D[0-9A-Z]{8}',    'algorithm' => $MOD,   'lengths' => [9]],
    ]), 'its check character never tested') !== false);
// ...but at a SHARED length the probe runs, and unknown is refused as in the
// single path.
check('H-1 pooled: an unanalysable pattern at a shared length is refused',
    strpos($altErr([
        ['label' => 'LEGACY', 'pattern' => '[0-9A-Z]{9}',          'algorithm' => 'none', 'lengths' => [9]],
        ['label' => 'MINTED', 'pattern' => '[A-Z]{2,300}[0-9A-Z]{7}', 'algorithm' => $MOD, 'lengths' => [9]],
    ]), 'too complex to prove') !== false);
// The reviewer's F2: a format-only family wholly inside a check-bearing one
// would be dead - every legacy value owned, and failing, by the check.
check('H-1 a format-only family subsumed by a check-bearing one is refused, single and pooled',
    strpos($altErr([
        ['label' => 'NEW',    'pattern' => '[A-Z0-9]{8}[0-9A-Z]', 'algorithm' => $MOD],
        ['label' => 'LEGACY', 'pattern' => '[0-9]{9}',            'algorithm' => 'none'],
    ], ['type' => 'single']), 'its check character never tested') !== false
    && strpos($altErr([
        ['label' => 'NEW',    'pattern' => '[A-Z0-9]{8}[0-9A-Z]', 'algorithm' => $MOD,   'lengths' => [9]],
        ['label' => 'LEGACY', 'pattern' => '[0-9]{9}',            'algorithm' => 'none', 'lengths' => [9]],
    ]), 'its check character never tested') !== false);
// Runtime backstop, exhaustively, on the round-3 LEGACY/MINTED pair (refused at
// save, see above): of the 36 final characters after ABCDEFGH exactly one is
// the real check character, and ownership accepts only that one.
$R3X = [['label' => 'LEGACY', 'pattern' => '[0-9A-Z]{9}',   'algorithm' => 'none'],
        ['label' => 'MINTED', 'pattern' => '\D[0-9A-Z]{8}', 'algorithm' => $MOD]];
$R3P = [['label' => 'LEGACY', 'pattern' => '[0-9A-Z]{9}',   'algorithm' => 'none', 'lengths' => [9]],
        ['label' => 'MINTED', 'pattern' => '\D[0-9A-Z]{8}', 'algorithm' => $MOD,   'lengths' => [9]]];
$good = $withCheck('ABCDEFGH');
$singleOk = 0; $pooledOk = 0; $singleChk = 0; $pooledBad = 0;
foreach (str_split('0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZ') as $ch) {
    $v = 'ABCDEFGH' . $ch;
    if ($singleReason($R3X, $v) === 'ok:valid') $singleOk++;
    if ($singleReason($R3X, $v) === 'bad:check-character') $singleChk++;
    if ($pooledSegs($R3P, $v) === $v . ':ok:1') $pooledOk++;
    if ($pooledSegs($R3P, $v) === $v . ':bad:1') $pooledBad++;
}
check('ownership single: only the real check character is accepted (1 of 36)',
    $singleOk === 1 && $singleChk === 35 && $singleReason($R3X, $good) === 'ok:valid');
check('ownership pooled: only the real check character is accepted (1 of 36)',
    $pooledOk === 1 && $pooledBad === 35 && $pooledSegs($R3P, $good) === $good . ':ok:1');
// Ownership is per LENGTH in a pooled field: a check-bearing family whose
// pattern could match 8 characters but which only declares 9 does not own an
// 8-character token, so the format-only family at 8 keeps it.
$PL = [['label' => 'CHK', 'pattern' => '[A-Z][0-9A-Z]{7}[0-9A-Z]?', 'algorithm' => $MOD,   'lengths' => [9]],
       ['label' => 'OLD', 'pattern' => '[A-Z][0-9]{7}',      'algorithm' => 'none', 'lengths' => [8]]];
check('ownership pooled: a check-bearing family owns only its declared lengths',
    $altErr($PL) === '' && $pooledSegs($PL, 'A1234567') === 'A1234567:ok:1');
// A subset overlap anywhere in the pattern is found, not just at a sampled point.
check('H-1 a subset format-only alternate is refused, naming an example',
    strpos($altErr([
        ['label' => 'SUB', 'pattern' => 'SK5-[0-9]{4}[0-9A-Z]',      'algorithm' => 'none'],
        ['label' => 'S4K', 'pattern' => 'SK[1-5]-[0-9]{4}[0-9A-Z]',  'algorithm' => $MOD],
    ], ['type' => 'single']), 'SK5-00000') !== false);
// The reviewer's G1 rules: all refused by main's blunt shared-length guard,
// passed by the sampling probe, refused again by the exact test.
foreach ([
    [['SK[0-9]+[0-9A-Z]', [9]],              ['[A-Z0-9]{9}', [9]]],
    [['SK[1-5]X?[0-9]{2}[0-9A-Z]', [7]],     ['[A-Z0-9]{7}', [7]]],
    [['[A-Z][0-9]{4}[0-9A-Z]', [6]],         ['[B-Y0-9][0-9]{5}', [6]]],
    [['[A-Z][0-9]{4}[0-9A-Z]', [6]],         ['M[0-9]{5}', [6]]],
] as $g) {
    check('G1 pooled overlap at a shared length refused: ' . $g[0][0] . ' / ' . $g[1][0],
        strpos($altErr([
            ['label' => 'K', 'pattern' => $g[0][0], 'algorithm' => $MOD,   'lengths' => $g[0][1]],
            ['label' => 'F', 'pattern' => $g[1][0], 'algorithm' => 'none', 'lengths' => $g[1][1]],
        ]), 'its check character never tested') !== false);
}
// Only the shared length counts in a pooled rule: SK[0-9]+[0-9A-Z] and a
// 9-character catch-all do overlap at 9, but not at 8.
check('G1 pooled: no overlap at the lengths actually shared means no refusal',
    $altErr([
        ['label' => 'K', 'pattern' => 'SK[0-9]+[0-9A-Z]', 'algorithm' => $MOD,   'lengths' => [8]],
        ['label' => 'F', 'pattern' => '[0-9]{8}',         'algorithm' => 'none', 'lengths' => [8]],
    ]) === '');
// L-4: the empty string proves nothing - both patterns accepting "" is not an
// overlap a value could hit.
check('L-4 an empty-string overlap is no claim', $ovEx('A{0,9}', 'B{0,3}') === 'disjoint');
// Review 3, H1: two patterns that both accept "" must still be searched for a
// NON-empty common value - the empty-string accept at the start hid it.
check('patternOverlap: both accepting "" does not hide a real overlap',
    $ovEx('0?', '0*') === '0' && $ovEx('[A-Z0-9]*', '[0-9]*') === '0'
    && $ovEx('[^AB]?', '\w*') === '0');
// Review 3, H2: escaped range endpoints outside the value alphabet still bound
// the range, and octal escapes read as both engines read them.
foreach ([['[\x00-\x7F]{5}[0-9A-Z]', '[0-9]{6}'], ['[\x20-\x7F]{5}[0-9A-Z]', '[A-Z0-9]{6}'],
          ['[\x21-\x7A]{5}[0-9A-Z]', '[A-Z0-9]{6}'], ['[\0-9]{5}[0-9A-Z]', '[0-8]{6}'],
          ['SK\061[0-9]{3}[0-9A-Z]', 'SK[0-9]{5}'], ['[\060-\071]{4}[0-9A-Z]', '[2-5]{5}'],
          ['[\t-~]{3}', '[A-Z]{3}']] as $pair) {
    $why = '';
    $ex = $ovEx($pair[0], $pair[1]);
    check('patternOverlap: escape endpoints and octal read correctly: ' . $pair[0] . ' / ' . $pair[1],
        $ex !== 'unknown' && $ex !== 'disjoint'
        && CheckCharacter::patTest(CheckCharacter::gatePattern($pair[0], $why, true), $ex)
        && CheckCharacter::patTest(CheckCharacter::gatePattern($pair[1], $why, true), $ex));
}
check('patternOverlap: an octal escape outside a class that could be a backreference is unknown',
    $ovEx('([A-Z])\101', 'AA') === 'unknown');
// With a length, only values of exactly that length count: these two meet at
// 5 characters and nowhere at 8.
check('patternOverlap: an overlap at another length does not count',
    $ovEx('SK[0-9]+', 'SK[0-9]{3}|[0-9]{8}', 8) === 'disjoint'
    && $ovEx('SK[0-9]+', 'SK[0-9]{3}|[0-9]{8}', 5) === 'SK000'
    && $ovEx('SK[0-9]+', 'SK[0-9]{3}|[0-9]{8}') === 'SK000');
// L-1: checkFragment is documented as THE gate every channel goes through, so
// it has to report on a hostile shape rather than throw - validateSettings
// swallows a throw into an ALLOWED save of a rule nothing validated.
foreach ([['label' => ['x'], 'pattern' => 'A[0-9]{4}'],
          ['label' => 'L', 'pattern' => 'A[0-9]{4}', 'algorithm' => ['damm']],
          ['label' => 'L', 'pattern' => 'A[0-9]{4}', 'strip' => ['-']],
          ['label' => 'L', 'pattern' => 'A[0-9]{4}', 'source' => ['x']],
          ['label' => 'L', 'pattern' => ['A']],
          'not-an-object'] as $ai => $hostile) {
    $threw = false;
    $errs  = [];
    try {
        $errs = AnnotationRules::checkFragment(['type' => 'single', 'alternates' => [$hostile]]);
    } catch (\Throwable $e) {
        $threw = true;
    }
    check('L-1 hostile alternate ' . $ai . ' is reported, not thrown', !$threw && count($errs) > 0);
}
foreach ([['algorithm' => ['damm']], ['strip' => ['-']], ['source' => [1]], ['idPattern' => ['A']]] as $ci => $cfg) {
    $threw = false;
    $res   = null;
    try {
        $res = CheckCharacter::validateSingleField($cfg, 'FC1-0589');
    } catch (\Throwable $e) {
        $threw = true;
    }
    check('L-1 validateSingleField survives hostile cfg ' . $ci,
        !$threw && $res['reason'] === 'unconfigurable');
}
// L-2: the standalone claimedBy twins were dead in both runtimes - the parser
// records the winning alternate on the segment, which is what reporting reads.
check('L-2 the dead pooledClaimedBy twin is gone',
    !method_exists('INSPIRE\\UniversalValidator\\CheckCharacter', 'pooledClaimedBy'));

// L-3: swallowSum and alternatesOf are hand-mirrored across the two runtimes
// and neither had a direct cross-runtime test - swallowSum was reachable only
// through configError text. tests/alternates_dom_js.cjs reads the same corpus
// and asserts the same expectations, written from the definitions.
$fx = json_decode(file_get_contents(__DIR__ . '/alternates_fixture.json'), true);
check('L-3 the shared alternates corpus loads', is_array($fx) && count($fx['swallow']) && count($fx['normalize']));
foreach ($fx['swallow'] as $c) {
    $got  = CheckCharacter::swallowSum($c['lens']);
    $want = $c['target'] === null ? 'safe' : json_encode(['target' => $c['target'], 'parts' => $c['parts']]);
    $has  = $got === null ? 'safe' : json_encode(['target' => $got['target'], 'parts' => $got['parts']]);
    check('swallowSum [' . implode(',', $c['lens']) . ']: ' . $c['why'], $has === $want);
}
foreach ($fx['normalize'] as $c) {
    $got = CheckCharacter::alternatesOf($c['cfg']);
    if (empty($c['ok'])) {
        check('alternatesOf refuses: ' . $c['why'], $got === null);
        continue;
    }
    // The js twin reports an error string where this one returns null, so the
    // corpus compares the NORMALIZED entries, which both runtimes must agree on.
    check('alternatesOf normalizes: ' . $c['why'],
        $got !== null && json_encode($got) === json_encode($c['entries']));
}

// ---- VAL-2: spaces around "=" and a line break after it keep the settings ----
// Read as a bare tag, "@UVALIDATE = {...}" lost its hard block and its pattern
// without a word, and the field went on validating with the defaults.
$pat = 'FC[1-9]-[0-9]{4}[0-9A-Z]';
$tight = AnnotationRules::parseAllTags('@UVALIDATE={"blockSave":"hard","pattern":"' . $pat . '"}');
foreach (['@UVALIDATE = {"blockSave":"hard","pattern":"' . $pat . '"}',
          "@UVALIDATE\t={\"blockSave\":\"hard\",\"pattern\":\"" . $pat . "\"}",
          "@UVALIDATE=\n{\"blockSave\":\"hard\",\"pattern\":\"" . $pat . "\"}",
          "@UVALIDATE =\r\n  {\"blockSave\":\"hard\",\"pattern\":\"" . $pat . "\"}"] as $spaced) {
    check('VAL-2: ' . json_encode($spaced) . ' reads as the tight form', AnnotationRules::parseAllTags($spaced) === $tight);
}
check('VAL-2: "@UVALIDATE= luhn" keeps its algorithm', AnnotationRules::parseAllTags('@UVALIDATE= luhn') === [['algorithm' => 'luhn']]);
check('VAL-2: other tags read the same way',
    AnnotationRules::parseAllTags('@UVUNIQUE = event') === [['type' => 'unique', 'uniqueScope' => 'event']]
    && AnnotationRules::parseAllTags("@UVASSERT =\n\"[a]>1\"") === [['type' => 'constraint', 'assert' => '[a]>1']]);
check('VAL-2: the compatibility parser agrees', AnnotationRules::parseField('@UVALIDATE = luhn') === ['algorithm' => 'luhn']);
check('VAL-2: a bare tag followed by another tag stays bare',
    AnnotationRules::parseAllTags('@UVALIDATE @UVREQUIRED') === [[], ['type' => 'required']]);
check('VAL-2: "=" with nothing after it, or only the next tag, is an empty value, as before',
    AnnotationRules::parseAllTags('@UVALIDATE=') === [[]]
    && AnnotationRules::parseAllTags('@UVALIDATE= @UVREQUIRED') === [[], ['type' => 'required']]);
$ex = AnnotationRules::parseAllTags('@UVEXISTS = ');
check('VAL-2: ...so a tag that needs a value still says so', isset($ex[0]['error']) && strpos($ex[0]['error'], 'where to look') !== false);
check('VAL-2: a word after a bare tag is not read as its value', AnnotationRules::parseAllTags('@UVALIDATE luhn') === [[]]);

// ---- AST-6: a module tag inside REDCap's @IF(...) is refused ----
// The module does not read @IF, so the rule applied whatever the condition
// said: a hard block at the sites the rule was not meant for.
$ifErr = function ($frags, $tag) {
    if (!is_array($frags)) return false;
    foreach ($frags as $f) {
        if (($f['_tag'] ?? '') === $tag && strpos($f['error'] ?? '', 'sits inside @IF(...)') === 0 + strlen($tag) + 1
            && strpos($f['error'], '"when"') !== false) return true;
    }
    return false;
};
$r = AnnotationRules::parseAllTags("@IF([site]='1', @UVASSERT={\"assert\":\"[a]>10\",\"message\":\"Site (1) can't go below 10\",\"blockSave\":\"hard\"}, '')");
check('AST-6: @UVASSERT inside @IF is a configuration error that points to "when"', is_array($r) && count($r) === 1 && $ifErr($r, '@UVASSERT'));
$r = AnnotationRules::parseAllTags('@IF([s]="1", @UVALIDATE=luhn, @UVALIDATE=verhoeff)');
check('AST-6: both branches of @IF are refused', is_array($r) && count($r) === 2 && !isset($r[0]['algorithm']) && !isset($r[1]['algorithm']) && $ifErr($r, '@UVALIDATE'));
$r = AnnotationRules::parseAllTags('@IF([s]=1, @UVREQUIRED, @UVUNIQUE)');
check('AST-6: a bare tag ended by "," or ")" inside @IF is found and refused',
    is_array($r) && count($r) === 2 && $ifErr($r, '@UVREQUIRED') && $ifErr($r, '@UVUNIQUE'));
check('AST-6: lower-case @if and a space before "(" are @IF too',
    $ifErr(AnnotationRules::parseAllTags('@if ([s]=1, @UVREQUIRED, @HIDDEN)'), '@UVREQUIRED'));
check('AST-6: a tag after the closing parenthesis is an ordinary rule',
    AnnotationRules::parseAllTags("@IF([s]=')', @HIDDEN, '') @UVREQUIRED") === [['type' => 'required']]);
check('AST-6: an @IF that is never closed covers the rest of the annotation',
    $ifErr(AnnotationRules::parseAllTags('@IF([s]=1, @HIDDEN, @UVREQUIRED'), '@UVREQUIRED'));
check('AST-6: the word @IF in a message, with no parenthesis, changes nothing',
    AnnotationRules::parseAllTags('@UVREQUIRED={"message":"answer @IF you can"}') === [['type' => 'required', 'message' => 'answer @IF you can']]);
check('outside @IF a comma ends a tag too (VALIDATE-3)',
    AnnotationRules::parseAllTags('@UVREQUIRED, @HIDDEN') === [['type' => 'required']]);
check('AST-6: the compatibility parser refuses it too',
    isset(AnnotationRules::parseFieldAll('@IF([s]=1, @UVALIDATE=luhn, @HIDDEN)')[0]['error']));

// ---- VALIDATE-3: punctuation beside a tag is no part of its name ----
// "@UVALIDATE, @READONLY" made no rule and no error: the field went unchecked
// and nobody was told.
foreach (['@UVALIDATE,', '@UVALIDATE, @READONLY', '@UVALIDATE; see the manual', '(@UVALIDATE)', '[@UVALIDATE]', '<b>@UVALIDATE</b>', '@READONLY,@UVALIDATE',
          '@UVALIDATE.', '@UVALIDATE- see the manual', "@READONLY\xC2\xA0@UVALIDATE\xC2\xA0@HIDDEN"] as $text) {
    check('VALIDATE-3: ' . $text . ' holds the bare tag', AnnotationRules::parseAllTags($text) === [[]]);
}
foreach (['@UVALIDATED', '@UVALIDATE2', '@UVALIDATE_2', '@UVALIDATE-ID', "@UVALIDATE\xC3\x89", 'a@UVALIDATE', 'me@UVALIDATE.org', '"@UVALIDATE"', "'@UVALIDATE'",
          "@DEFAULT='(@UVALIDATE)'"] as $text) {
    check('VALIDATE-3: ' . $text . ' holds no tag', AnnotationRules::parseAllTags($text) === null);
}
check('VALIDATE-3: a no-break space before "=" is a space',
    AnnotationRules::parseAllTags("@UVALIDATE\xC2\xA0=verhoeff") === [['algorithm' => 'verhoeff']]);
foreach (['@UVALIDATE:verhoeff', '@UVALIDATE{"algorithm":"verhoeff"}', '@UVALIDATE("verhoeff")', '@UVALIDATE"verhoeff"'] as $text) {
    $r = AnnotationRules::parseAllTags($text);
    check('VALIDATE-3: a value without "=" is an error: ' . $text,
        is_array($r) && count($r) === 1 && isset($r[0]['error']) && strpos($r[0]['error'], 'Write "="') !== false);
}

// CONFIRM-13: the same for every tag. "@UVCONFIRM([phone])" and
// "@UVCONFIRM:[phone]" made no rule and no error.
foreach (array_keys(\INSPIRE\UniversalValidator\ModeRegistry::tagMap()) as $tag) {
    foreach (['([phone])', ':[phone]', '[phone]', '{"of":"[phone]"}', '"[phone]"'] as $value) {
        $r = AnnotationRules::parseAllTags($tag . $value);
        check('CONFIRM-13: a value without "=" is an error: ' . $tag . $value,
            is_array($r) && count($r) === 1 && isset($r[0]['error']) && strpos($r[0]['error'], $tag . '="..." or ' . $tag . '={...}') !== false);
    }
    $bare = AnnotationRules::parseAllTags($tag);
    foreach ([$tag . ', see the manual', $tag . '; see the manual', $tag . '.', '(' . $tag . ')'] as $text) {
        check('CONFIRM-13: ' . $text . ' is read as the bare tag', $bare !== null && AnnotationRules::parseAllTags($text) === $bare);
    }
    check('CONFIRM-13: ' . $tag . 'X and ' . $tag . '_2 are other tags',
        AnnotationRules::parseAllTags($tag . 'X=1') === null && AnnotationRules::parseAllTags($tag . '_2') === null);
}

// ---- VALIDATE-9, 10: what "algorithm" and a format hold is read or refused ----
foreach (['{"algorithm":""}', '{"algorithm":" "}', '{"alternates":[{"pattern":"[0-9]{4}","algorithm":""}]}'] as $json) {
    $r = AnnotationRules::parseField('@UVALIDATE=' . $json);
    check('VALIDATE-9: an empty algorithm is refused: ' . $json, isset($r['error']) && strpos($r['error'], '"algorithm" is empty') !== false);
}
foreach (['algorithm', 'source', 'strip', 'label', 'lengths'] as $k) {
    $r = AnnotationRules::parseField('@UVALIDATE={"alternates":[{"pattern":"[0-9]{4}","' . $k . '":null}]}');
    check('VALIDATE-10: null in a format is refused: ' . $k, isset($r['error']) && strpos($r['error'], '"' . $k . '" must be') !== false);
}
$r = AnnotationRules::parseAllTags('@UVALIDATE={"alternates":[{"pattern":"[0-9]{4}","algorithm":"none","algorithm":"verhoeff"}]}');
check('VALIDATE-10: a setting written twice in one format is refused', isset($r[0]['error']) && strpos($r[0]['error'], 'names "algorithm" twice') !== false);
$r = AnnotationRules::parseField('@UVALIDATE={"alternates":[{"pattern":"A[0-9]{4}","algorithm":"none"},{"pattern":"B[0-9]{4}","algorithm":"none"}]}');
check('VALIDATE-10: the same setting in two formats is not', !isset($r['error']));
$r = AnnotationRules::parseField('@UVALIDATE={"type":"pooled","idLengths":[8.0]}');
check('VALIDATE-16: a length written 8.0 is quoted as 8.0', isset($r['error']) && strpos($r['error'], 'got 8.0') !== false);

// ---- VALIDATE-6, 13: patterns refused for the wrong reason ----
foreach (['[\\d\\s]{3}', '[\\w]{3}', 'A[0-9]\\$', 'A[0-9]\\\\$'] as $p) {
    check('VALIDATE-6: the pattern ' . $p . ' is accepted', CheckCharacter::gatePattern($p, $why) !== null);
}
check('VALIDATE-13: a pattern over 512 characters is refused for its length',
    CheckCharacter::gatePattern(str_repeat('A', 513), $why) === null && strpos((string) $why, '513') !== false && strpos((string) $why, 'backtrack') === false);
check('VALIDATE-13: one of 512 characters is accepted', CheckCharacter::gatePattern(str_repeat('A', 512), $why) !== null);

// ---- VAL-7, AST-9, REQ-11: a tag name inside another tag's value is text ----
// A "message" that named @UVREQUIRED made a second rule, and
// @DEFAULT='see @UVALIDATE rules' made an ID check of a plain text field.
check('VAL-7: a tag named inside a module tag\'s JSON message makes no second rule',
    AnnotationRules::parseAllTags('@UVREQUIRED={"message":"see @UVALIDATE"}') === [['type' => 'required', 'message' => 'see @UVALIDATE']]);
check('VAL-7: a tag named inside REDCap\'s @DEFAULT=\'...\' makes no rule',
    AnnotationRules::parseAllTags("@DEFAULT='see @UVALIDATE rules'") === null);
check('VAL-7: a tag named inside @CALCTEXT(...) makes no rule',
    AnnotationRules::parseAllTags("@CALCTEXT(if([a]='1','@UVREQUIRED',''))") === null);
check('VAL-7: a tag name right after a letter is text (an e-mail address)',
    AnnotationRules::parseAllTags('contact x@UVREQUIRED now') === null);
check('AST-9: an @UVASSERT message that names @UVREQUIRED, and a real @UVREQUIRED after it, make two rules',
    AnnotationRules::parseAllTags('@UVASSERT={"assert":"[a]>1","message":"use @UVREQUIRED too"} @UVREQUIRED')
    === [['type' => 'constraint', 'assert' => '[a]>1', 'message' => 'use @UVREQUIRED too'], ['type' => 'required']]);
check('REQ-11: a tag right after the closing quote or brace of another value is still read',
    AnnotationRules::parseAllTags("@DEFAULT='x'@UVREQUIRED") === [['type' => 'required']]
    && AnnotationRules::parseAllTags('@HIDDEN{"a":1}@UVREQUIRED') === [['type' => 'required']]);
check('REQ-11: a value that never closes hides no tag after it',
    AnnotationRules::parseAllTags("@DEFAULT='open @UVREQUIRED") === [['type' => 'required']]);

// ---- VAL-9: an @UVALIDATE "type" is single or pooled ----
foreach (['required', 'unique', 'constraint'] as $t) {
    $r = AnnotationRules::parseAllTags('@UVALIDATE={"type":"' . $t . '"}');
    check("VAL-9: @UVALIDATE with \"type\":\"$t\" is refused",
        is_array($r) && count($r) === 1 && ($r[0]['error'] ?? '') === '"type" must be "single" or "pooled".');
}
check('VAL-9: "type":"single" is still accepted',
    AnnotationRules::parseAllTags('@UVALIDATE={"type":"single","algorithm":"luhn"}') === [['type' => 'single', 'algorithm' => 'luhn']]);

// ---- VAL-8: a pooled length range must leave a length to try ----
$r = AnnotationRules::parseAllTags('@UVALIDATE={"type":"pooled","algorithm":"luhn","idMinLen":1,"idMaxLen":1}');
check('VAL-8: pooled luhn with IDs of at most 1 character is refused',
    is_array($r) && strpos($r[0]['error'] ?? '', 'no ID length is left to try') === 0 && strpos($r[0]['error'], 'at least 2') !== false);
$r = AnnotationRules::parseAllTags('@UVALIDATE={"type":"pooled","algorithm":"iso7064_mod97_10","idMinLen":2,"idMaxLen":2}');
check('VAL-8: a 2-digit check needs IDs of 3 characters',
    is_array($r) && strpos($r[0]['error'] ?? '', 'at least 3') !== false);
check('VAL-8: pooled regex-only IDs of 1 character are accepted (no check character)',
    !isset(AnnotationRules::parseAllTags('@UVALIDATE={"type":"pooled","algorithm":"none","pattern":"[A-Z]","idMinLen":1,"idMaxLen":1}')[0]['error']));
check('VAL-8: pooled luhn with IDs of 2 to 3 characters is accepted',
    !isset(AnnotationRules::parseAllTags('@UVALIDATE={"type":"pooled","algorithm":"luhn","idMinLen":2,"idMaxLen":3}')[0]['error']));

// ---- VAL-11: a named group compiles in both runtimes ----
check('VAL-11: a format with named groups is accepted',
    AnnotationRules::parseAllTags('@UVALIDATE={"algorithm":"none","pattern":"(?<site>[A-Z]{2})(?<num>[0-9]{4})"}')
    === [['algorithm' => 'none', 'idPattern' => '(?<site>[A-Z]{2})(?<num>[0-9]{4})']]);

// ---- AST-11: a value cut by its own quote mark, and a field compared with itself ----
$r = AnnotationRules::parseAllTags('@UVASSERT="[h]=\'a\' or [h]="b""');
check('AST-11: a quoted value that holds its own quote mark is refused with a word on the quoting',
    is_array($r) && count($r) === 1 && strpos($r[0]['error'] ?? '', 'has a quoted value that ends at its second "') !== false
    && strpos($r[0]['error'], 'JSON form') !== false);
check('AST-11: a quoted value right before the next tag is still read',
    AnnotationRules::parseAllTags('@UVREQUIRED="[a]=\'1\'"@HIDDEN') === [['type' => 'required', 'when' => "[a]='1'"]]);
check('AST-11: the other quote mark inside the value is fine',
    AnnotationRules::parseAllTags('@UVASSERT=\'[h]="a"\'') === [['type' => 'constraint', 'assert' => '[h]="a"']]);
$r = AnnotationRules::parseAllTags('@UVASSERT="[h]>[h]"');
check('AST-11: an assert that compares a field with itself is refused',
    is_array($r) && strpos($r[0]['error'] ?? '', 'compares "[h]" with itself') !== false);
$r = AnnotationRules::parseAllTags('@UVREQUIRED={"when":"[a]<>[a]"}');
check('AST-11: so is a "when" that does', is_array($r) && strpos($r[0]['error'] ?? '', 'with itself') !== false);

// ---- review 2026-11-13: VAL-6, VAL-7, VAL-9, VAL-10 ----
$uvErr = function ($json) {
    $r = AnnotationRules::parseField('@UVALIDATE=' . $json);
    return isset($r['error']) ? $r['error'] : '';
};
// VAL-6: the cap both runtimes enforce is on (format, length) pairs. Eight
// formats of five lengths each are five distinct lengths and forty pairs.
$pairAlts = function ($formats) {
    $alts = [];
    foreach (array_slice(str_split('ABCDEFGH'), 0, $formats) as $letter) {
        $alts[] = ['label' => 'F' . $letter, 'pattern' => $letter . '[0-9]{9,13}', 'algorithm' => 'none',
                   'lengths' => [10, 11, 12, 13, 14]];
    }
    return $alts;
};
check('VAL-6: more format-and-length pairs than the parser tries are refused when the rule is saved',
    strpos($altErr($pairAlts(8)), '40 format-and-length combinations') !== false);
check('VAL-6: a rule under the pair cap gets no such error',
    strpos($altErr($pairAlts(6)), 'format-and-length') === false);
// VAL-7: an exact pooled length too short to hold a check character and one more
check('VAL-7: idLengths below the check character plus one is refused',
    strpos($uvErr('{"type":"pooled","idLengths":[1]}'), 'leaves no room for an ID') !== false);
check('VAL-7: an alternate length below it is refused too',
    strpos($altErr([['label' => 'tiny', 'pattern' => '[0-9A-Z]', 'lengths' => [1]]]), 'leaves no room for an ID') !== false);
check('VAL-7: a format-only alternate of one character is still allowed',
    strpos($altErr([['label' => 'flag', 'pattern' => '[XYZ]', 'algorithm' => 'none', 'lengths' => [1]]]),
        'leaves no room') === false);
check('VAL-7: a usual exact length is accepted', $uvErr('{"type":"pooled","idLengths":[9]}') === '');
// VAL-9: options that no part of the rule reads
check('VAL-9: lower-case text in a pattern is refused',
    strpos($uvErr('{"algorithm":"none","pattern":"fc[0-9]{4}"}'), 'lower-case "fc"') !== false);
check('VAL-9: so is a class of lower-case letters only',
    strpos($uvErr('{"algorithm":"none","pattern":"[a-z0-9]{4}"}'), 'lower-case "[a-z0-9]"') !== false);
check('VAL-9: a lower-case alternate pattern is refused under its name',
    strpos($altErr([['label' => 'low', 'pattern' => 'ab[0-9]{4}', 'algorithm' => 'none', 'lengths' => [6]]]),
        'low: the format pattern has the lower-case "ab"') !== false);
check('VAL-9: a class with both cases, a negated class and an escape letter are not lower-case text',
    $uvErr('{"algorithm":"none","pattern":"[A-Za-z0-9]{4}"}') === ''
    && $uvErr('{"algorithm":"none","pattern":"[^a-z]{4}"}') === ''
    && $uvErr('{"algorithm":"none","pattern":"FC\\\\d{4}"}') === '');
check('VAL-9: a pooled-only key on a single-value rule is refused',
    strpos($uvErr('{"idLengths":[9]}'), '"idLengths" applies to a pooled field only') !== false
    && strpos($uvErr('{"type":"single","expectedIds":2,"keepChars":"#"}'), '"expectedIds", "keepChars" apply') !== false);
check('VAL-9: suggestFix on a pooled rule is refused',
    strpos($uvErr('{"type":"pooled","suggestFix":true}'), '"suggestFix" does nothing on a pooled field') !== false);
check('VAL-9: suggestFix on a format-only rule is refused',
    strpos($uvErr('{"algorithm":"none","pattern":"A[0-9]{4}","suggestFix":true}'), 'has nothing to suggest') !== false);
check('VAL-9: suggestFix on a rule with a check character is accepted',
    $uvErr('{"suggestFix":true}') === '' && $uvErr('{"suggestFix":false,"type":"pooled"}') === '');
// VAL-10: a single backslash in the tag's JSON
$e = $uvErr('{"algorithm":"none","pattern":"FC\d{4}"}');
check('VAL-10: a single backslash in the tag JSON is named in the error',
    strpos($e, 'JSON does not parse') !== false && strpos($e, 'must be doubled') !== false
    && strpos($e, 'write "\\\\d" where the pattern needs \d') !== false);
$e = $uvErr('{"algorithm":"none" "pattern":"FC[0-9]{4}"}');
check('VAL-10: another JSON mistake gets no backslash advice',
    strpos($e, 'JSON does not parse') !== false && strpos($e, 'doubled') === false);
$e = $uvErr('{"algorithm":"none","pattern":"FC\\\\d{4}" "x"}');
check('VAL-10: a doubled backslash is not blamed for another mistake',
    strpos($e, 'JSON does not parse') !== false && strpos($e, 'doubled') === false);

// ---- LKE-6: a setting written as null is refused, never read as left out ----
// isset() read "when":null as no condition, so the rule applied always, and
// "message":null or "blockSave":null as the defaults, with no word to the designer.
// Each tag: a sound value, and every setting it takes. Each setting is set to
// null in turn (in place of its value where the sound value has one).
$nullCases = [
    '@UVREQUIRED'  => [[], ['when', 'message', 'blockSave', 'caseSensitive', 'references']],
    '@UVASSERT'    => [['assert' => '[a]=1'], ['assert', 'message', 'blockSave', 'when', 'caseSensitive', 'exact', 'references']],
    '@UVWINDOW'    => [['notFuture' => true], ['from', 'window', 'unit', 'period', 'offset', 'weekStart', 'notFuture', 'notPast',
                        'when', 'message', 'blockSave', 'caseSensitive', 'references']],
    // "scan" and "enter" are left out: a wrong value of theirs, null too, is a
    // warning under the field, not a refusal (review SR-32).
    // A check algorithm needs no pattern, so "pattern":null meets its own refusal.
    '@UVALIDATE'   => [['algorithm' => 'luhn'], ['type', 'algorithm', 'source', 'pattern', 'alternates',
                        'strip', 'keepChars', 'idLengths', 'idMinLen', 'idMaxLen', 'expectedIds', 'blockSave', 'when',
                        'suggestFix', 'note', 'caseSensitive']],
    '@UVRANGE'     => [['soft' => [1, 5]], ['soft', 'hard', 'softBlock', 'hardBlock', 'unit', 'when', 'message', 'caseSensitive',
                        'reference', 'sex', 'male', 'female', 'age', 'by', 'measured', 'plausible', 'measureScale',
                        'return', 'returnLimits', 'decimals', 'percentileDecimals', 'show']],
    '@UVDELTA'     => [['vs' => '[w]', 'max' => 1], ['vs', 'max', 'maxPct', 'direction', 'previous', 'unit', 'when', 'message',
                        'blockSave', 'caseSensitive', 'references']],
    '@UVWRITEONCE' => [[], ['roles', 'since', 'message']],
    '@UVJUSTIFY'   => [['reason' => '[r]'], ['reason', 'message', 'when', 'caseSensitive', 'blockSave', 'references']],
    '@UVCONFIRM'   => [['of' => '[x]'], ['of', 'compare', 'paste', 'blockSave', 'when', 'message', 'caseSensitive', 'references']],
];
$nullOpts = ['qualified' => true, 'arith' => true];
foreach ($nullCases as $tag => $case) {
    list($base, $keys) = $case;
    $f = AnnotationRules::parseAllTags($tag . '=' . json_encode((object) $base), $nullOpts);
    check('LKE-6: the sound value of ' . $tag . ' parses (got ' . json_encode($f[0] ?? null) . ')', !isset($f[0]['error']));
    foreach ($keys as $k) {
        $cfg = $base;
        $cfg[$k] = null;
        $ann = $tag . '=' . json_encode($cfg);
        $f = AnnotationRules::parseAllTags($ann, $nullOpts);
        check('LKE-6: ' . $ann . ' is refused, not read as left out (got ' . json_encode($f[0] ?? null) . ')',
            isset($f[0]['error']) && $f[0]['_tag'] === $tag);
    }
}
// The refusal names the setting with the message of its type.
$f = AnnotationRules::parseAllTags('@UVREQUIRED={"when":null}');
check('LKE-6: "when":null is refused with "must be a string"', strpos($f[0]['error'] ?? '', '"when" must be a string') !== false);
// The settings themselves still read as before.
$f = AnnotationRules::parseAllTags('@UVREQUIRED={"when":"[a]=\'1\'","message":"Needed","blockSave":"hard"}');
check('LKE-6: @UVREQUIRED with string settings still parses', !isset($f[0]['error']) && $f[0]['when'] === "[a]='1'"
    && $f[0]['message'] === 'Needed' && $f[0]['blockSave'] === 'hard');
$f = AnnotationRules::parseAllTags('@UVWINDOW={"notFuture":true,"when":"[a]=\'1\'","message":"Not ahead"}');
check('LKE-6: @UVWINDOW with string settings still parses', !isset($f[0]['error']) && $f[0]['when'] === "[a]='1'"
    && $f[0]['message'] === 'Not ahead');

echo sprintf("annotation_php: %d checks, %d failure(s)\n", $n, $fail);
exit($fail === 0 ? 0 : 1);
