<?php
/**
 * code_scanner_php.php — the camera scan button's server side (php/CodeScanner.php).
 *
 * Covers the "scan" key of @UVALIDATE in both channels (the tag's JSON and
 * the fragment the Configure dialog builds, which share
 * AnnotationRules::checkFragment), which fields of a page get a button and
 * in which mode, the precedence when several rules share a field ("false"
 * on any of them wins), the project setting that hides the buttons by
 * default, and the separator multiple mode puts between codes. The page
 * config itself (scanFields, scanner, the settings read through REDCap) is
 * tested in tests/hook_php.php, section "camera scan buttons".
 *
 * Plan: reports/camera-scan-plan-2026-12-04.md, Part A, sections 3 and 5.
 *
 * Run:  php tests/code_scanner_php.php
 */

if (PHP_SAPI !== 'cli') {
    // A test or a tool, never a page: answer a web request with 404 and stop.
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../php/Autoload.php';
\INSPIRE\UniversalValidator\Autoload::register();

use INSPIRE\UniversalValidator\AnnotationRules;
use INSPIRE\UniversalValidator\Branching;
use INSPIRE\UniversalValidator\CheckCharacter;
use INSPIRE\UniversalValidator\CodeScanner;
use INSPIRE\UniversalValidator\ModeRegistry;

$n = 0;
$fail = 0;

function check($label, $cond, $got = null)
{
    global $n, $fail;
    $n++;
    if (!$cond) {
        $fail++;
        fwrite(STDERR, "FAIL: $label" . ($got !== null ? ' (got ' . json_encode($got) . ')' : '') . "\n");
    }
}

/** The fragment of one @UVALIDATE tag holding $json. */
function tag($json)
{
    return AnnotationRules::parseField('@UVALIDATE=' . $json);
}

function errorOf($frag)
{
    return is_array($frag) && isset($frag['error']) ? $frag['error'] : null;
}

/** CodeScanner::fields over $rules, with every listed field a Text field unless $types says otherwise. */
function buttons(array $rules, array $types = [], $hideAll = false)
{
    $all = [];
    foreach ($rules as $r) foreach ($r['fields'] as $f) $all[$f] = 'text';
    return CodeScanner::fields($rules, array_merge($all, $types), $hideAll);
}

// ---- 1) the settings file ---------------------------------------------------
$cfg = CodeScanner::config();
check('config: a Text and a Notes field get a button', isset($cfg['fieldTypes']['text'], $cfg['fieldTypes']['notes']));
check('config: a Notes field puts a line break between codes first', $cfg['fieldTypes']['notes']['separators'][0] === "\n");
check('config: a Text field puts ", " between codes first', $cfg['fieldTypes']['text']['separators'][0] === ', ');
foreach ($cfg['fieldTypes'] as $type => $spec) {
    foreach ($spec['separators'] as $sep) {
        check('config: separator ' . json_encode($sep) . ' of ' . $type . ' holds no letter or digit', !preg_match('/[A-Za-z0-9]/', $sep));
    }
}
$assets = CodeScanner::assets(__DIR__ . '/..');
check('config: every asset is in the module folder', is_array($assets) && count($assets) === count($cfg['assets']), $assets);
check('config: the decoder and its .wasm are assets',
    is_array($assets) && isset($assets['decoder'], $assets['wasm']) && substr($assets['wasm'], -5) === '.wasm');
check('assets: a folder without them gives null (no button on a partial deploy)', CodeScanner::assets(sys_get_temp_dir() . '/no-such-module-' . getmypid()) === null);
check('configProblem: the shipped file is sound', CodeScanner::configProblem($cfg) === null);
// a broken settings file is refused whole (review 2026-12-04, mutants P9 and P9b)
$withAsset = function ($path) use ($cfg) { $c = $cfg; $c['assets']['camera'] = $path; return $c; };
foreach (['js/../UniversalValidator.php', 'js/./camera.js', 'js//camera.js', 'js/vendor/../camera.js', 'php/CodeScanner.php',
          '/js/camera.js', 'js/camera', 'js/camera.js?x=1', 'js\\camera.js', 'js/cam era.js'] as $bad) {
    check('configProblem: asset path ' . json_encode($bad) . ' is refused', is_string(CodeScanner::configProblem($withAsset($bad))));
}
check('configProblem: a nested asset path is accepted', CodeScanner::configProblem($withAsset('js/vendor/zxing-wasm/zxing-reader.js')) === null);
$withSep = function ($sep) use ($cfg) { $c = $cfg; $c['fieldTypes']['text']['separators'] = [$sep]; return $c; };
foreach (["a", ", x", "1", "", "\u{00A0}", "\u{2028}", "\r", "\x1D"] as $bad) {
    check('configProblem: separator ' . json_encode($bad) . ' is refused', is_string(CodeScanner::configProblem($withSep($bad))));
}
foreach ([", ", "\n", "\t", "|", "; "] as $ok) {
    check('configProblem: separator ' . json_encode($ok) . ' is accepted', CodeScanner::configProblem($withSep($ok)) === null);
}
foreach ([null, [], ['fieldTypes' => [], 'assets' => $cfg['assets']], ['fieldTypes' => $cfg['fieldTypes'], 'assets' => []],
          ['fieldTypes' => ['text' => ['separators' => ['a' => ', ']]], 'assets' => $cfg['assets']],
          ['fieldTypes' => $cfg['fieldTypes'], 'assets' => ['Camera' => 'js/camera.js']]] as $i => $bad) {
    check('configProblem: malformed shape ' . $i . ' is refused', is_string(CodeScanner::configProblem($bad)));
}

// ---- 2) the "scan" key in the tag ---------------------------------------------
check('no key: the fragment carries none (the default decides)', !array_key_exists('scan', tag('{"algorithm":"3736"}')));
check('bare tag: no key', AnnotationRules::parseField('@UVALIDATE') === []);
foreach ([[true, '{"scan":true}'], [false, '{"scan":false}'], ['single', '{"scan":"single"}'],
          [true, '{"type":"pooled","scan":true}'], [false, '{"type":"pooled","scan":false}'],
          ['multiple', '{"type":"pooled","scan":"multiple"}'], ['single', '{"type":"single","scan":"single"}']] as $case) {
    $f = tag($case[1]);
    check('accepted: ' . $case[1], is_array($f) && !isset($f['error']) && array_key_exists('scan', $f) && $f['scan'] === $case[0], $f);
}
// review SR-32: a wrong "scan" is a warning, not an error, and the rule keeps checking
foreach (['"true"', '"false"', '1', '0', 'null', '"yes"', '"Single"', '"MULTIPLE"', '[]', '{}', '"on"'] as $bad) {
    $f = tag('{"scan":' . $bad . '}');
    check('kept, not refused: "scan":' . $bad, is_array($f) && !isset($f['error']) && array_key_exists('scan', $f) && $f['scan'] === json_decode($bad, true), $f);
    $w = CodeScanner::warnings($f, 'single');
    check('...its warning names the four values and says the checks run',
        count($w) === 1 && strpos($w[0], '"scan" must be true, false, "single" or "multiple"') !== false
        && strpos($w[0], 'no scan button') !== false && strpos($w[0], 'its checks run as usual') !== false, $w);
}
$f = tag('{"scan":"multiple"}');
check('"multiple" on a single-value rule (the default type) is kept', is_array($f) && !isset($f['error']) && $f['scan'] === 'multiple', $f);
$w = CodeScanner::warnings($f, 'single');
check('...with a warning that it needs a pooled field', count($w) === 1 && strpos($w[0], 'needs a pooled field') !== false, $w);
$w = CodeScanner::warnings(tag('{"type":"pooled","scan":"single"}'), 'pooled');
check('"single" on a pooled rule: a warning that it does not fit', count($w) === 1 && strpos($w[0], 'does not fit a pooled field') !== false, $w);
check('the right word for the type: no warning', CodeScanner::warnings(['scan' => 'multiple'], 'pooled') === []
    && CodeScanner::warnings(['scan' => 'single'], 'single') === [] && CodeScanner::warnings(['scan' => true], 'pooled') === []);
check('a type that is neither: no word warning (the type has its own refusal)', CodeScanner::warnings(['scan' => 'multiple'], 'bogus') === []);
$e = errorOf(AnnotationRules::parseAllTags('@UVALIDATE={"scan":false,"scan":true}')[0] ?? null);
check('a key written twice is refused, as for every key (parseAllTags, the reader of the project)', is_string($e) && stripos($e, 'scan') !== false, $e);
$e = errorOf(AnnotationRules::parseAllTags('@UVASSERT={"assert":"[a]=1","scan":true}')[0] ?? null);
check('"scan" is an @UVALIDATE key only: another tag refuses it', is_string($e), $e);

// the "enter" key (review P3-5)
foreach (['save', 'separator'] as $word) {
    $f = tag('{"type":"pooled","enter":"' . $word . '"}');
    check('accepted: "enter":"' . $word . '" on a pooled rule', is_array($f) && !isset($f['error']) && ($f['enter'] ?? null) === $word
        && CodeScanner::warnings($f, 'pooled') === [], $f);
}
foreach (['"Save"', 'true', '1', 'null', '"newline"', '[]'] as $bad) {
    $f = tag('{"type":"pooled","enter":' . $bad . '}');
    $w = is_array($f) ? CodeScanner::warnings($f, 'pooled') : null;
    check('kept with a warning: "enter":' . $bad, is_array($f) && !isset($f['error']) && count($w) === 1
        && strpos($w[0], '"enter" must be "separator" or "save"') !== false, $w);
}
$w = CodeScanner::warnings(tag('{"enter":"save"}'), 'single');
check('"enter" on a single-value rule: a warning that it is for pooled fields', count($w) === 1 && strpos($w[0], 'pooled fields only') !== false, $w);
$w = CodeScanner::warnings(['scan' => 'yes', 'enter' => 'no'], 'pooled');
check('a wrong "scan" and a wrong "enter": two warnings', count($w) === 2, $w);
$e = errorOf(AnnotationRules::parseAllTags('@UVASSERT={"assert":"[a]=1","enter":"save"}')[0] ?? null);
check('"enter" is an @UVALIDATE key only: another tag refuses it', is_string($e), $e);
check('"scan" and "enter" are server keys: the page never gets them',
    !array_diff(['scan', 'enter'], ModeRegistry::serverKeys()), ModeRegistry::serverKeys());

// ---- 3) the dialog's fragment: the same validator, which no longer refuses -----------------
check('checkFragment: scan false on a single rule', AnnotationRules::checkFragment(['type' => 'single', 'scan' => false]) === []);
check('checkFragment: scan false on a pooled rule', AnnotationRules::checkFragment(['type' => 'pooled', 'scan' => false]) === []);
check('checkFragment: a word that does not fit is no error (SR-32)', AnnotationRules::checkFragment(['type' => 'pooled', 'scan' => 'single']) === []);
check('checkFragment: a quoted true is no error either', AnnotationRules::checkFragment(['type' => 'single', 'scan' => 'true']) === []);
check('checkFragment: "enter" of any value is no error', AnnotationRules::checkFragment(['type' => 'pooled', 'enter' => 'save']) === []
    && AnnotationRules::checkFragment(['type' => 'pooled', 'enter' => 7]) === []);

// ---- 4) which fields get a button, in which mode --------------------------------
$single = ['type' => 'single', 'fields' => ['sid']];
$pooled = ['type' => 'pooled', 'fields' => ['rack'], 'idLengths' => [9]];
$r = buttons([$single, $pooled]);
check('default: a single-value field reads one code', ($r['fields']['sid'] ?? null) === ['mode' => 'single'], $r);
check('default: a pooled field reads several, ", " between them', ($r['fields']['rack'] ?? null) === ['mode' => 'multiple', 'separator' => ', '], $r);
$r = buttons([$single + ['scan' => false], $pooled + ['scan' => false]]);
check('"scan":false: no button', $r['fields'] === [], $r);
$r = buttons([$single + ['scan' => true], $pooled + ['scan' => 'multiple']], [], false);
check('explicit requests: buttons as by default', count($r['fields']) === 2, $r);

// the project hides the buttons by default
$r = buttons([$single, $pooled], [], true);
check('hide-all: a rule without the key gets no button', $r['fields'] === [], $r);
$r = buttons([$single + ['scan' => true], $pooled + ['scan' => 'multiple'], ['type' => 'single', 'fields' => ['s2'], 'scan' => 'single']], [], true);
check('hide-all: true, "single" and "multiple" still get one',
    isset($r['fields']['sid'], $r['fields']['rack'], $r['fields']['s2']) && $r['fields']['rack']['mode'] === 'multiple', $r);
$r = buttons([$single + ['scan' => false]], [], true);
check('hide-all: false stays off', $r['fields'] === [], $r);

// field types
$r = buttons([['type' => 'pooled', 'fields' => ['notes_rack'], 'idLengths' => [9]]], ['notes_rack' => 'notes']);
check('a pooled Notes field puts a line break between codes', ($r['fields']['notes_rack'] ?? null) === ['mode' => 'multiple', 'separator' => "\n"], $r);
$r = buttons([['type' => 'single', 'fields' => ['n1']]], ['n1' => 'notes']);
check('a single-value Notes field reads one code', ($r['fields']['n1'] ?? null) === ['mode' => 'single'], $r);
$r = buttons([['type' => 'single', 'fields' => ['dd']]], ['dd' => 'dropdown']);
check('a field type with no button (dropdown) gets none', $r['fields'] === [], $r);
$r = CodeScanner::fields([$single], [], false);
check('a field not on the page gets none', $r['fields'] === [] && $r['skipped'] === [], $r);
$r = CodeScanner::fields(['junk', null, ['type' => 'single', 'fields' => 'sid'], ['type' => 'single'], $single], ['sid' => 'text'], false);
check('entries that are not rules, or whose fields are not a list, are passed over (mutant P23)',
    $r['fields'] === ['sid' => ['mode' => 'single']] && $r['skipped'] === [], $r);

// other modes and broken rules
$r = buttons([['type' => 'constraint', 'fields' => ['sid'], 'assert' => '[sid]<>""']]);
check('an @UVASSERT rule alone gives no button', $r['fields'] === [], $r);
$r = buttons([['type' => 'constraint', 'fields' => ['sid'], 'assert' => '[sid]<>""'], $single]);
check('...and does not stop the @UVALIDATE rule beside it', ($r['fields']['sid'] ?? null) === ['mode' => 'single'], $r);
$r = buttons([['type' => 'single', 'fields' => ['sid'], 'configError' => 'unknown check algorithm "x"']]);
check('a field with a configuration error gets no button, and says why',
    $r['fields'] === [] && isset($r['skipped']['sid']) && strpos($r['skipped']['sid'], 'configuration error') !== false, $r);
$r = buttons([['type' => 'single', 'fields' => ['sid'], 'configError' => 'x'], $single]);
check('a broken rule beside a sound one still takes the button away', $r['fields'] === [], $r);
$r = buttons([['type' => 'constraint', 'fields' => ['sid'], 'configError' => 'the assert does not parse'], $single]);
check('a broken rule of another kind (a dialog constraint) takes it away too', $r['fields'] === [] && isset($r['skipped']['sid']), $r);
// a malformed @UVASSERT beside a sound @UVALIDATE: the broken rule is typed "single" (groupMulti)
$grouped = AnnotationRules::groupMulti(['sid' => AnnotationRules::parseAllTags('@UVALIDATE @UVASSERT={"bogus":1}')]);
$r = buttons(Branching::resolve($grouped));
check('a malformed tag of another kind on the field takes the button away until it is fixed', $r['fields'] === [] && isset($r['skipped']['sid']), $r);

// review SR-32: a wrong "scan" hides the button and gives the field a warning
$r = buttons([$single + ['scan' => 'yes']]);
check('a wrong "scan": no button, not skipped as broken, and a warning for the field',
    $r['fields'] === [] && $r['skipped'] === [] && isset($r['warnings']['sid'][0]) && strpos($r['warnings']['sid'][0], '"scan" must be') !== false, $r);
$r = buttons([$single + ['scan' => 'yes']], [], true);
check('...with hide-all too', $r['fields'] === [] && isset($r['warnings']['sid']), $r);
$r = buttons([$single + ['scan' => 'multiple'], $pooled + ['scan' => 'single']]);
check('a word that does not fit the type: no button on either field, a warning on each',
    $r['fields'] === [] && count($r['warnings']) === 2 && strpos($r['warnings']['rack'][0], 'does not fit') !== false, $r);
$r = CodeScanner::fields([$single + ['scan' => 'yes']], [], false);
check('a warning for a field not on the page is left out', $r['warnings'] === [], $r);
$r = buttons([$single + ['scan' => 'yes'], ['type' => 'single', 'fields' => ['sid'], 'scan' => 'yes', 'when' => "[k]='1'"]]);
check('the same warning twice on one field is said once', isset($r['warnings']['sid']) && count($r['warnings']['sid']) === 1, $r);
$r = buttons([['type' => 'constraint', 'fields' => ['sid'], 'scan' => 'yes']]);
check('a rule of another mode is not read for "scan" (its own tag refuses the key)', $r['warnings'] === [], $r);

// ---- 5) several rules on one field: "false" wins --------------------------------
function branched(array $rules)
{
    return Branching::resolve($rules);
}
$a = ['type' => 'single', 'fields' => ['sid'], 'when' => "[k]='1'", 'algorithm' => 'luhn'];
$b = ['type' => 'single', 'fields' => ['sid'], 'algorithm' => 'iso7064_mod37_36'];
$res = branched([$a, $b + ['scan' => false]]);
check('branches keep their own "scan"', isset($res[0]['branches'][1]['scan']) && $res[0]['branches'][1]['scan'] === false, $res);
check('one false branch hides the button for the field', buttons($res)['fields'] === []);
$res = branched([$a + ['scan' => false], $b]);
check('...whichever branch says it (the conditional one too)', buttons($res)['fields'] === []);
$res = branched([$a + ['scan' => true], $b]);
check('one true branch, no false: a button', (buttons($res)['fields']['sid'] ?? null) === ['mode' => 'single']);
check('...and with hide-all, the true branch still asks for it', (buttons($res, [], true)['fields']['sid'] ?? null) === ['mode' => 'single']);
$res = branched([$a, $b]);
check('no branch says: the default (on)', (buttons($res)['fields']['sid'] ?? null) === ['mode' => 'single']);
check('no branch says, hide-all: none', buttons($res, [], true)['fields'] === []);
$res = branched([$a + ['scan' => true], $b + ['scan' => false]]);
check('true on one branch and false on another: false wins', buttons($res)['fields'] === []);
$res = branched([$a + ['scan' => false], ['type' => 'pooled', 'fields' => ['sid']]]);
check('rules of two types on one field: a configuration error, so no button',
    isset($res[0]['configError']) && buttons($res)['fields'] === [], $res);
// one dialog rule over several fields, a tag on one of them
$dialog = ['type' => 'single', 'fields' => ['s1', 's2'], 'when' => "[k]='1'", 'scan' => false, '_origin' => 'settings'];
$tagRule = ['type' => 'single', 'fields' => ['s2'], '_origin' => 'annotation'];
$r = buttons(branched([$dialog, $tagRule]));
check('a dialog rule with the box ticked hides the button on each of its fields, beside a tag too', $r['fields'] === [], $r);
$r = buttons(branched([['type' => 'single', 'fields' => ['s1', 's2'], 'when' => "[k]='1'"], $tagRule + ['scan' => false]]));
check('a tag with false hides its own field only', isset($r['fields']['s1']) && !isset($r['fields']['s2']), $r);

// ---- 6) the separator multiple mode uses ------------------------------------------
$p = function (array $extra, $field = 'rack') { return ['type' => 'pooled', 'fields' => [$field], 'idLengths' => [9]] + $extra; };
$sepOf = function (array $rules, $field = 'rack', array $types = []) {
    $r = buttons($rules, $types);
    return isset($r['fields'][$field]) ? $r['fields'][$field]['separator'] : null;
};
check('keepChars keeps a comma: a space', $sepOf([$p(['keepChars' => ','])]) === ' ');
check('keepChars keeps a space: a comma', $sepOf([$p(['keepChars' => ' '])]) === ',');
check('keepChars keeps both: a semicolon', $sepOf([$p(['keepChars' => ', '])]) === ';');
check('keepChars keeps ", ;": a bar', $sepOf([$p(['keepChars' => ', ;'])]) === '|');
$r = buttons([$p(['keepChars' => ', ;|'])]);
check('keepChars keeps every separator: no button, and fields() says why',
    $r['fields'] === [] && isset($r['skipped']['rack']) && strpos($r['skipped']['rack'], 'separator') !== false, $r);
check('a Notes field keeps its line break whatever keepChars holds', $sepOf([$p(['keepChars' => ', ;|'])], 'rack', ['rack' => 'notes']) === "\n");
// the keep set counts every format's literal separators, not keepChars alone
check('a format whose pattern has a literal "|" (escaped) and keepChars "," : a space',
    $sepOf([$p(['idPattern' => 'AB\\|[0-9]{6}', 'algorithm' => 'none', 'keepChars' => ','])]) === ' ');
$alts = [['pattern' => 'FC[0-9]{4};[0-9]', 'algorithm' => 'none', 'lengths' => [10]]];
$kp = CheckCharacter::pooledKeep(CheckCharacter::ruleConfig(['alternates' => $alts]));
check('pooledKeep holds a format\'s literal ";"', is_string($kp) && strpos($kp, ';') !== false, $kp);
check('an alternate with a literal ";" and keepChars ", ": a bar',
    $sepOf([['type' => 'pooled', 'fields' => ['rack'], 'alternates' => $alts, 'keepChars' => ', ']]) === '|');
// branches: the union of their keep sets
$res = branched([$p(['when' => "[k]='1'", 'keepChars' => ',']), $p(['keepChars' => ' '])]);
check('two branches keeping a comma and a space: a semicolon, free in both', $sepOf($res) === ';', $res);
// a pooled rule the parser cannot read
$r = buttons([['type' => 'pooled', 'fields' => ['rack'], 'idMinLen' => 5, 'idMaxLen' => 12]]);
check('a pooled rule the parser cannot read gets no button, and fields() says why',
    $r['fields'] === [] && isset($r['skipped']['rack']) && strpos($r['skipped']['rack'], 'cannot be read') !== false, $r);
check('pooledKeep is null for that rule', CheckCharacter::pooledKeep(CheckCharacter::ruleConfig(['idMinLen' => 5, 'idMaxLen' => 12])) === null);

// ---- 6b) Enter in a pooled text box (review P3-5) ------------------------------------
$r = buttons([$single, $pooled]);
check('a pooled field puts the separator on Enter by default; a single-value field does not',
    $r['enter'] === ['rack' => ', '], $r);
$r = buttons([$pooled + ['scan' => false]]);
check('...with the camera button off too ("scan":false)', $r['fields'] === [] && $r['enter'] === ['rack' => ', '], $r);
$r = buttons([$pooled], [], true);
check('...and with the project hiding the buttons', $r['fields'] === [] && $r['enter'] === ['rack' => ', '], $r);
$r = buttons([$pooled + ['enter' => 'save']]);
check('"enter":"save": Enter is REDCap\'s, the button stays', $r['enter'] === [] && isset($r['fields']['rack']), $r);
$r = buttons([$pooled + ['enter' => 'separator']]);
check('"enter":"separator" is the default, said out loud', $r['enter'] === ['rack' => ', '], $r);
$r = buttons([$pooled + ['enter' => 'Save']]);
check('a wrong "enter": REDCap\'s Enter, a warning, and the button stays',
    $r['enter'] === [] && isset($r['fields']['rack'], $r['warnings']['rack'][0]) && strpos($r['warnings']['rack'][0], '"enter" must be') !== false, $r);
$r = buttons([$single + ['enter' => 'save']]);
check('"enter" on a single-value rule: a warning, nothing else changes', $r['enter'] === [] && isset($r['fields']['sid'], $r['warnings']['sid']), $r);
$res = branched([$p(['when' => "[k]='1'", 'enter' => 'save']), $p([])]);
check('one branch saying "save": Enter is REDCap\'s for the field', buttons($res)['enter'] === [], $res);
$r = buttons([$p(['keepChars' => ','])]);
check('the separator Enter puts is the one the button would use', $r['enter'] === ['rack' => ' '], $r);
$r = buttons([$p(['keepChars' => ', ;|'])]);
check('no free separator: Enter is REDCap\'s', $r['enter'] === [], $r);
$r = buttons([['type' => 'pooled', 'fields' => ['rack'], 'idMinLen' => 5, 'idMaxLen' => 12]]);
check('a pooled rule the parser cannot read: Enter is REDCap\'s', $r['enter'] === [], $r);
$r = buttons([$pooled + ['configError' => 'x']]);
check('a field with a configuration error: Enter is REDCap\'s', $r['enter'] === [], $r);
$r = buttons([['type' => 'pooled', 'fields' => ['dd'], 'idLengths' => [9]]], ['dd' => 'dropdown']);
check('a field type with no text box (dropdown): no Enter', $r['enter'] === [], $r);

// ---- 6c) the wording of the button and the dialog (review SR-9) ---------------------------
$cat = CodeScanner::catalog();
check('catalog: php/scanner_text.json holds the English of every key', count($cat) > 50 && $cat['engine.button'] === 'Scan', count($cat));
check('texts: blank is nothing, no problem', CodeScanner::texts('') === ['texts' => [], 'problems' => []] && CodeScanner::texts(null) === ['texts' => [], 'problems' => []]);
$t = CodeScanner::texts('{"FR":{"engine.button":"Scanner","scanner.titleOne":"Scanner un code dans {field}"},"default":{"camera.close":"Shut"}}');
check('texts: a language id is lower-cased, a sound text kept',
    $t['problems'] === [] && $t['texts'] === ['fr' => ['engine.button' => 'Scanner', 'scanner.titleOne' => 'Scanner un code dans {field}'], 'default' => ['camera.close' => 'Shut']], $t);
foreach (['[1]', '"x"', '{', '[]', '{}'] as $bad) {
    $t = CodeScanner::texts($bad);
    check('texts: ' . $bad . ' is not an object of languages', $t['texts'] === [] && count($t['problems']) === 1, $t);
}
$t = CodeScanner::texts('{"fr":{"engine.nope":"X","engine.button":"Scanner"}}');
check('texts: an unknown key is named, the others kept', $t['texts'] === ['fr' => ['engine.button' => 'Scanner']] && count($t['problems']) === 1
    && strpos($t['problems'][0], 'engine.nope') !== false, $t);
$t = CodeScanner::texts('{"fr":{"scanner.titleOne":"Scanner un code"}}');
check('texts: a text that leaves out a placeholder is refused, naming it', $t['texts'] === [] && strpos($t['problems'][0] ?? '', '{field}') !== false, $t);
$t = CodeScanner::texts('{"fr":{"engine.button":"Scan {field}"}}');
check('texts: a text with a placeholder its English lacks is refused', $t['texts'] === [] && count($t['problems']) === 1, $t);
$t = CodeScanner::texts('{"fr":{"scanner.countOf":"{expected} : {n}"}}');
check('texts: placeholders in another order are fine', $t['problems'] === [] && isset($t['texts']['fr']['scanner.countOf']), $t);
$t = CodeScanner::texts(json_encode(['fr' => ['engine.button' => str_repeat('é', CodeScanner::TEXT_MAX_CHARS + 1)]]));
check('texts: a text over the limit is refused', $t['texts'] === [] && count($t['problems']) === 1, $t);
$t = CodeScanner::texts(json_encode(['fr' => ['engine.button' => str_repeat('é', CodeScanner::TEXT_MAX_CHARS)]]));
check('texts: the limit counts characters, not bytes', $t['problems'] === [], $t);
foreach (['{"fr":{"engine.button":""}}', '{"fr":{"engine.button":"  "}}', '{"fr":{"engine.button":5}}', '{"fr":["Scanner"]}', '{"fr":"Scanner"}',
          '{"f r":{"engine.button":"S"}}', '{"1fr":{"engine.button":"S"}}', '{"12":{"engine.button":"S"}}', '{"fr":{"engine.button":"S"},"FR":{"engine.button":"T"}}'] as $bad) {
    $t = CodeScanner::texts($bad);
    check('texts: refused with a problem: ' . $bad, count($t['problems']) === 1 && (!isset($t['texts']['fr']) || $t['texts']['fr'] === ['engine.button' => 'S']), $t);
}
$many = [];
for ($i = 0; $i <= CodeScanner::TEXT_MAX_LANGUAGES; $i++) $many['l' . $i] = ['engine.button' => 'S'];
$t = CodeScanner::texts(json_encode($many));
check('texts: more languages than the limit are refused whole', $t['texts'] === [] && count($t['problems']) === 1, $t);

// ---- 7) ruleConfig, shared with the post-save audit -----------------------------------
$rc = CheckCharacter::ruleConfig([]);
check('ruleConfig defaults: Mod 37,36 over the normalized ID, the default strip list',
    $rc['algorithm'] === 'iso7064_mod37_36' && $rc['source'] === 'normalized_id' && $rc['strip'] === "-/ _|\\"
    && $rc['idPattern'] === null && $rc['keepChars'] === '' && $rc['alternates'] === null);
$rc = CheckCharacter::ruleConfig(['algorithm' => 'luhn', 'source' => 'digits_only', 'strip' => '', 'keepChars' => '.', 'idLengths' => [8]]);
check('ruleConfig keeps what the rule gives, an empty strip list included',
    $rc['algorithm'] === 'luhn' && $rc['source'] === 'digits_only' && $rc['strip'] === '' && $rc['keepChars'] === '.' && $rc['idLengths'] === [8]);

// ---- 8) @CHARLIMIT, which REDCap 17 shows with a counter and no maxlength --------------
// (live test 2026-12-08, check 13: a 9-character code went into a box limited to 6)
$cl = [
    ['@CHARLIMIT=6', 6], ['@UVALIDATE @CHARLIMIT=6', 6], ['@charlimit=6', 6], ['@CHARLIMIT = 12', 12],
    ["@CHARLIMIT='6'", 6], ['@CHARLIMIT="6"', 6], ["@CHARLIMIT=' 6 '", 6], ["x\n@CHARLIMIT=7", 7],
    ['@CHARLIMIT=10 @CHARLIMIT=4', 4], ["@IF([a]='1', @CHARLIMIT=5, @CHARLIMIT=9)", 5], ['@IF([a]=1,@CHARLIMIT=8,@HIDDEN)', 8],
    ['', null], [null, null], [6, null], ['@HIDDEN', null], ['@CHARLIMIT', null], ['@CHARLIMIT=', null], ['@CHARLIMIT=0', null],
    ['@CHARLIMIT=[lim]', null], ['@CHARLIMIT=6.5', null], ['@CHARLIMIT=6x', null], ['@CHARLIMIT=-6', null], ["@CHARLIMIT='6", null],
    ['@CHARLIMITS=6', null], ['@WORDLIMIT=6', null], ['x@CHARLIMIT=6', null], ['@UVALIDATE={"note":"@CHARLIMIT=3"}', null],
    ['@UVALIDATE={"note":"@CHARLIMIT=3"} @CHARLIMIT=20', 20], ["'@CHARLIMIT=3' @CHARLIMIT=20", 20], ['@CHARLIMIT=1234567890', null],
    ['@UVALIDATE={"note":"see @CHARLIMIT=3"}', null], ["@PLACEHOLDER='max @CHARLIMIT=2' @CHARLIMIT=8", 8],
    ["Don't scan @CHARLIMIT=6", 6], ["@CHARLIMIT=6 it's", 6],
    // two apostrophes are no pair of quotes (VALIDATE-12)
    ["Patient's ID @CHARLIMIT=6 isn't long", 6], ["the mothers' @CHARLIMIT=6 and fathers' IDs", 6], ["5' 6\" @CHARLIMIT=6 7' 8\"", 6],
];
foreach ($cl as $c) {
    $got = CodeScanner::charLimit($c[0]);
    check('charLimit(' . json_encode($c[0]) . ') = ' . json_encode($c[1]), $got === $c[1], $got);
}
$dd = [
    'a' => ['field_annotation' => '@UVALIDATE @CHARLIMIT=6'],
    'b' => ['field_annotation' => '@UVALIDATE'],
    'c' => ['field_annotation' => '@CHARLIMIT=9'],
    'd' => ['field_type' => 'text'],
    'e' => 'not a row',
];
$got = CodeScanner::charLimits($dd, ['a', 'b', 'd', 'e', 'missing', 7]);
check('charLimits: only the named fields with a limit, field => int', $got === ['a' => 6], $got);
check('charLimits: no fields, nothing', CodeScanner::charLimits($dd, []) === []);

echo sprintf("code_scanner_php: %d checks, %d failure(s)\n", $n, $fail);
exit($fail === 0 ? 0 : 1);
