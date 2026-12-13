<?php
/**
 * CodeScanner — the camera scan button on @UVALIDATE fields: which fields of
 * a page get one, and how a code read by the camera goes into the field.
 *
 * Plan: reports/camera-scan-plan-2026-12-04.md, Part A, sections 3 and 5.
 * Settings: php/code_scanner.json (field types, separators, the files a page
 * loads). The browser part (the button, the camera, the decoder) reads the
 * page config this class helps write: "scanFields", field name =>
 * {"mode":"single"} or {"mode":"multiple","separator":", "}, and "scanner",
 * the URLs of the files it loads on the first press.
 *
 * The rule key "scan":
 *   absent       the project's default: a button unless the project setting
 *                camera-scan-hide-all is ticked
 *   true         a button, whatever the project's default
 *   false        no button
 *   "single"     a button that reads one code; a single-value rule only
 *   "multiple"   a button that reads several codes; a pooled rule only
 * Any other value, or a word that does not fit the rule's type, counts as
 * false and gives the field a configuration warning (warnings()): the rule's
 * checks keep running, since a typo in an input aid should not switch them off.
 *
 * The rule key "enter", pooled rules only (warnings() names any other use):
 *   absent or "separator"  Enter in the field's text box puts the separator
 *                          at the caret, so a hand-held scanner that ends
 *                          each code with Enter fills a rack without saving
 *                          after the first tube
 *   "save"                 Enter is left to REDCap, which saves the form
 * This holds whether or not the field has a camera button ("enter" in
 * fields()): a project that hides the buttons still scans with hand-held
 * scanners. A value other than the two keeps REDCap's Enter, with a warning.
 *
 * The button belongs to the field, not to one rule: when several rules share
 * a field (branches, a dialog rule beside a tag), one "scan":false on any of
 * them hides it, else any explicit request shows it, else the project's
 * default decides. A field with a configuration error in any of its rules
 * gets no button until the error is fixed: the rule that would say "false"
 * may be the one that cannot be read, and a broken tag's kind is not known
 * once it is read. "scan" is deliberately not a
 * uniformBranchKeys entry (php/modes.json): a difference there would switch
 * every check on the field off, a large penalty for an input aid.
 *
 * Multiple mode puts a separator between codes. The pooled parser drops
 * every character outside its keep set before it splits the value
 * (QRIDPooledInit clean(), CheckCharacter::pooledState), so the separator is
 * the first one of the field type's list in php/code_scanner.json with no
 * character in the keep set of any rule on the field. A field where none is
 * free gets no button, and fields() says why under "skipped".
 *
 * Pure static class with no REDCap dependency, unit-tested by
 * tests/code_scanner_php.php; UniversalValidator::scanButtons() feeds it the
 * page's rules, the field types and the settings.
 */

namespace INSPIRE\UniversalValidator;

require_once __DIR__ . '/CheckCharacter.php';
require_once __DIR__ . '/ModeRegistry.php';

class CodeScanner
{
    /** The rule key, in the tag's JSON and on the stored rule. */
    const KEY = 'scan';

    /** The words "scan" accepts besides true and false, each with the rule type it needs. */
    const WORDS = ['single' => 'single', 'multiple' => 'pooled'];

    /** The rule key for what Enter does in a pooled field's text box. */
    const ENTER_KEY = 'enter';

    /** The values "enter" accepts; the first is the default. */
    const ENTER_WORDS = ['separator', 'save'];

    /** The sentence each scan warning ends with. */
    const NO_BUTTON = ' The field shows no scan button until this is fixed; its checks run as usual.';

    /** The settings file, relative to this folder. */
    const CONFIG_FILE = 'code_scanner.json';

    /** The words of the button and the dialog, key => English, relative to this folder. */
    const TEXT_FILE = 'scanner_text.json';

    /** The most languages, and the most characters in one text, the project setting camera-scan-text takes. */
    const TEXT_MAX_LANGUAGES = 50;
    const TEXT_MAX_CHARS = 1000;

    /** @var array|null php/code_scanner.json, read once per request */
    private static $config = null;

    /** @var array|null the "texts" of php/scanner_text.json, read once per request */
    private static $catalog = null;

    /**
     * php/code_scanner.json, checked. Throws for a file that is missing or
     * malformed: it ships with the module, so that is a packaging fault, and
     * tests/code_scanner_php.php fails on it before a release.
     */
    public static function config()
    {
        if (self::$config !== null) return self::$config;
        $file = __DIR__ . '/' . self::CONFIG_FILE;
        $raw = @file_get_contents($file);
        if (!is_string($raw)) throw new \RuntimeException(self::CONFIG_FILE . ' could not be read');
        $j = json_decode($raw, true);
        $problem = self::configProblem($j);
        if ($problem !== null) throw new \RuntimeException(self::CONFIG_FILE . ' ' . $problem);
        return self::$config = $j;
    }

    /**
     * What is wrong with a decoded php/code_scanner.json, or null when it is
     * sound. Public so tests/code_scanner_php.php can hand it broken shapes
     * without writing a file.
     *
     * @param mixed $j the decoded JSON
     * @return string|null
     */
    public static function configProblem($j)
    {
        if (!is_array($j) || !isset($j['fieldTypes']) || !is_array($j['fieldTypes']) || !$j['fieldTypes']
                || !isset($j['assets']) || !is_array($j['assets']) || !$j['assets']) {
            return 'is not valid JSON with "fieldTypes" and "assets"';
        }
        foreach ($j['fieldTypes'] as $type => $spec) {
            $seps = is_array($spec) && isset($spec['separators']) ? $spec['separators'] : null;
            if (!is_string($type) || $type === '' || !is_array($seps) || !$seps || array_values($seps) !== $seps) {
                return ': field type "' . $type . '" has no "separators" list';
            }
            foreach ($seps as $sep) {
                // The parser keeps every letter and digit (lower case too: it
                // upper-cases first), so a separator holding one would join IDs.
                if (!is_string($sep) || $sep === '' || preg_match('/[A-Za-z0-9]/', $sep) || preg_match('/[^\x20-\x7E\n\t]/', $sep)) {
                    return ': field type "' . $type . '" has a separator that is empty, '
                        . 'holds a letter or digit, or a character other than printable ASCII, a line break or a tab';
                }
            }
        }
        foreach ($j['assets'] as $name => $path) {
            // Folders and a file name of letters, digits, "_" and "-", one
            // extension: no "." or ".." segment, no empty one.
            if (!is_string($name) || !preg_match('/^[a-z][A-Za-z0-9]*$/D', $name)
                    || !is_string($path) || !preg_match('#^js/(?:[A-Za-z0-9_-]+/)*[A-Za-z0-9_-]+\.[A-Za-z0-9]+$#D', $path)) {
                return ': asset "' . $name . '" is not a name and a path under js/';
            }
        }
        return null;
    }

    /**
     * The English of every word the button and the dialog show, key => text,
     * from php/scanner_text.json. Throws for a file that is missing or
     * malformed, a packaging fault that tests/code_scanner_php.php catches.
     *
     * @return array<string, string>
     */
    public static function catalog()
    {
        if (self::$catalog !== null) return self::$catalog;
        $raw = @file_get_contents(__DIR__ . '/' . self::TEXT_FILE);
        $j = is_string($raw) ? json_decode($raw, true) : null;
        $texts = is_array($j) && isset($j['texts']) && is_array($j['texts']) ? $j['texts'] : null;
        if (!$texts || array_values($texts) === $texts) throw new \RuntimeException(self::TEXT_FILE . ' has no "texts" object');
        foreach ($texts as $k => $v) {
            if (!is_string($k) || !preg_match('/^[a-z]+\.[A-Za-z]+$/D', $k) || !is_string($v) || $v === '') {
                throw new \RuntimeException(self::TEXT_FILE . ': "' . $k . '" is not a key with a text');
            }
        }
        return self::$catalog = $texts;
    }

    /** The {name} placeholders of a text, sorted, each once. */
    private static function placeholders($text)
    {
        preg_match_all('/\{([A-Za-z0-9_]+)\}/', $text, $m);
        $out = array_values(array_unique($m[1]));
        sort($out);
        return $out;
    }

    /**
     * The project setting camera-scan-text, the button's and the dialog's
     * words in other languages (review SR-9), checked against catalog():
     * JSON of language id => key => text, a language id as Multi-Language
     * Management names it (case does not matter) or "default" for every
     * language. A text is refused when its key is not in the catalog, it is
     * blank or longer than TEXT_MAX_CHARS, or it does not name the same
     * {placeholders} as its English (the page fills those in). A refused
     * text, or a refused language, keeps the English, and "problems" names it.
     *
     * @param mixed $raw the setting as REDCap stores it
     * @return array ['texts' => lower-case language id => key => text, 'problems' => [sentence, ...]]
     */
    public static function texts($raw)
    {
        if ($raw === null || (is_string($raw) && trim($raw) === '')) return ['texts' => [], 'problems' => []];
        $j = is_string($raw) ? json_decode($raw, true) : null;
        if (!is_array($j) || !$j || array_values($j) === $j) {
            return ['texts' => [], 'problems' => ['it is not a JSON object of language id => {key: text}, such as '
                . '{"fr": {"engine.button": "Scanner"}}' . (is_string($raw) && json_last_error() !== JSON_ERROR_NONE
                    ? ' (' . json_last_error_msg() . ')' : '') . '.']];
        }
        if (count($j) > self::TEXT_MAX_LANGUAGES) {
            return ['texts' => [], 'problems' => ['it names more than ' . self::TEXT_MAX_LANGUAGES . ' languages.']];
        }
        $catalog = self::catalog();
        $texts = [];
        $problems = [];
        foreach ($j as $lang => $table) {
            // PHP turns a key such as "12" into an integer: not a language id either.
            if (!is_string($lang) || !preg_match('/^[A-Za-z][A-Za-z0-9_-]{0,49}$/D', $lang)) {
                $problems[] = 'language id ' . json_encode((string) $lang) . ' is not valid: use the id the project\'s '
                    . 'Multi-Language Management shows (letters, digits, "-" or "_"), or "default".';
                continue;
            }
            $id = strtolower($lang);
            if (isset($texts[$id])) {
                $problems[] = 'language "' . $id . '" is named twice (language ids ignore case).';
                continue;
            }
            if (!is_array($table) || !$table || array_values($table) === $table) {
                $problems[] = 'language "' . $lang . '" must be an object of key => text, such as {"engine.button": "Scanner"}.';
                continue;
            }
            $texts[$id] = [];
            foreach ($table as $key => $text) {
                $where = '"' . $lang . '" "' . $key . '"';
                if (!is_string($key) || !isset($catalog[$key])) {
                    $problems[] = $where . ' is not a key of php/' . self::TEXT_FILE . ' (the keys are listed there, with their English).';
                } elseif (!is_string($text) || trim($text) === '') {
                    $problems[] = $where . ' must be a non-empty text.';
                } elseif ((function_exists('mb_strlen') ? mb_strlen($text, 'UTF-8') : strlen($text)) > self::TEXT_MAX_CHARS) {
                    $problems[] = $where . ' is longer than ' . self::TEXT_MAX_CHARS . ' characters.';
                } elseif (!preg_match('//u', $text)) {
                    $problems[] = $where . ' is not valid UTF-8.';
                } elseif (self::placeholders($text) !== self::placeholders($catalog[$key])) {
                    $want = self::placeholders($catalog[$key]);
                    $problems[] = $where . ' must name ' . ($want ? '{' . implode('}, {', $want) . '}' : 'no {placeholder}')
                        . ', as its English does: "' . $catalog[$key] . '".';
                } else {
                    $texts[$id][$key] = $text;
                }
            }
            if (!$texts[$id]) unset($texts[$id]);
        }
        return ['texts' => $texts, 'problems' => $problems];
    }

    /**
     * The configuration warnings of a rule fragment's "scan" and "enter"
     * keys, [] when it has neither or both are sound. A "scan" value other
     * than true, false, "single" or "multiple" (strict, as "suggestFix": the
     * string "true" or the number 1 would hide a typo), or a word that does
     * not fit the rule's type, hides the button; an "enter" value other than
     * "separator" or "save" keeps REDCap's Enter. Neither stops the rule's
     * checks (review SR-32): fields() reads them and the page shows them
     * under the field as warnings, not as configuration errors.
     *
     * @param array  $frag the rule fragment or branch, in engine keys
     * @param string $type the rule's type; a branch carries none of its own
     * @return string[]
     */
    public static function warnings(array $frag, $type)
    {
        $out = [];
        if (array_key_exists(self::KEY, $frag)) {
            $scan = $frag[self::KEY];
            $bad = self::valueError($scan);
            if ($bad !== null) {
                $out[] = $bad . self::NO_BUTTON;
            } elseif (is_string($scan) && in_array($type, self::WORDS, true) && self::WORDS[$scan] !== $type) {
                $out[] = ($scan === 'multiple'
                    ? '"scan":"multiple" needs a pooled field ("type":"pooled"): a single-value rule checks the whole '
                        . 'value as one ID, so several codes in it would all fail. Use "scan":true or "scan":"single", '
                        . 'or set "type":"pooled".'
                    : '"scan":"single" does not fit a pooled field: a pooled rule holds several IDs, and the scanner '
                        . 'adds each code it reads after the ones already there. Use "scan":true or "scan":"multiple", '
                        . 'or remove "type":"pooled".') . self::NO_BUTTON;
            }
        }
        if (array_key_exists(self::ENTER_KEY, $frag)) {
            $enter = $frag[self::ENTER_KEY];
            if (!is_string($enter) || !in_array($enter, self::ENTER_WORDS, true)) {
                $out[] = '"enter" must be "separator" or "save". Enter saves the form from this field until this is '
                    . 'fixed; its checks run as usual.';
            } elseif ($type !== 'pooled') {
                $out[] = '"enter" applies to pooled fields only ("type":"pooled"): Enter in a single-value field '
                    . 'always saves the form, as REDCap has it.';
            }
        }
        return $out;
    }

    /** The refusal for a "scan" value other than true, false, "single" or "multiple", or null. */
    public static function valueError($scan)
    {
        if (is_bool($scan) || (is_string($scan) && isset(self::WORDS[$scan]))) return null;
        return '"scan" must be true, false, "single" or "multiple" (true and false unquoted).';
    }

    /**
     * The fields of a page that get a scan button.
     *
     * @param array $rules   the page's rules after Branching::resolve (getRules),
     *                       before ModeRegistry::clientShape drops "scan"
     * @param array $types   field name => REDCap field type, for the fields on the page
     * @param bool  $hideAll the project setting camera-scan-hide-all: only a
     *                       rule that asks for a button gets one
     * @return array ['fields' => field => {mode, separator?}, the camera buttons;
     *               'skipped' => field => why a field that could have one has none;
     *               'enter' => field => separator, the pooled fields whose text box
     *               puts the separator on Enter, button or not;
     *               'warnings' => field => [sentence, ...], from warnings()]
     */
    public static function fields(array $rules, array $types, $hideAll)
    {
        $cfg = self::config();
        $claims = [];   // field => ['types' => [type => true], 'parts' => [rule or branch, ...]]
        $broken = [];   // field => true: a rule of any kind on it has a configuration error
        $warned = [];   // field => [sentence => true]
        foreach ($rules as $r) {
            if (!is_array($r) || !isset($r['fields']) || !is_array($r['fields'])) continue;
            // A broken tag's rule is typed "single" whatever its tag
            // (AnnotationRules::groupMulti), so its kind cannot be told here:
            // every configuration error on the field counts.
            if (isset($r['configError']) && $r['configError'] !== '' && $r['configError'] !== null) {
                foreach ($r['fields'] as $f) if (is_string($f) && $f !== '') $broken[$f] = true;
                continue;
            }
            $type = isset($r['type']) && is_string($r['type']) && $r['type'] !== '' ? $r['type'] : 'single';
            if (!in_array($type, ModeRegistry::types('check'), true)) continue;
            $parts = (isset($r['branches']) && is_array($r['branches'])) ? array_values(array_filter($r['branches'], 'is_array')) : [$r];
            // A part whose "scan" or "enter" is wrong votes for no button and
            // for REDCap's Enter, and its fields carry the warning.
            $says = [];
            foreach ($parts as $i => $p) {
                $w = self::warnings($p, $type);
                if (!$w) continue;
                foreach ($w as $sentence) $says[$sentence] = true;
                if (array_key_exists(self::KEY, $p)) $parts[$i][self::KEY] = false;
                if (array_key_exists(self::ENTER_KEY, $p)) $parts[$i][self::ENTER_KEY] = 'save';
            }
            foreach ($r['fields'] as $f) {
                if (!is_string($f) || $f === '') continue;
                if (!isset($claims[$f])) $claims[$f] = ['types' => [], 'parts' => []];
                $claims[$f]['types'][$type] = true;
                foreach ($parts as $p) $claims[$f]['parts'][] = $p;
                if ($says) $warned[$f] = (isset($warned[$f]) ? $warned[$f] : []) + $says;
            }
        }
        $out = [];
        $skipped = [];
        $enter = [];
        $warnings = [];
        foreach ($warned as $field => $set) {
            if (isset($types[$field])) $warnings[$field] = array_keys($set);
        }
        foreach ($claims + $broken as $field => $c) {
            $ftype = isset($types[$field]) ? $types[$field] : null;
            if ($ftype === null || !isset($cfg['fieldTypes'][$ftype])) continue;   // not on the page, or no button for its type
            if (isset($broken[$field])) { $skipped[$field] = 'the field has a configuration error'; continue; }
            if (count($c['types']) !== 1) { $skipped[$field] = 'the rules on the field differ in type'; continue; }
            $type = key($c['types']);
            // A pooled field's separator: the first of its type's list that
            // no rule on the field keeps. The button and Enter both use it.
            $sep = null;
            $noSep = null;
            if ($type === 'pooled') {
                $keep = '';
                foreach ($c['parts'] as $p) {
                    $k = CheckCharacter::pooledKeep(CheckCharacter::ruleConfig($p));
                    if ($k === null) { $noSep = 'the pooled rule cannot be read'; break; }
                    $keep .= $k;
                }
                if ($noSep === null) {
                    foreach ($cfg['fieldTypes'][$ftype]['separators'] as $s) {
                        if (strpbrk($s, $keep) === false) { $sep = $s; break; }
                    }
                    if ($sep === null) $noSep = 'the pooled rule keeps every separator the scanner could put between two codes';
                }
                $saves = false;
                foreach ($c['parts'] as $p) {
                    if (array_key_exists(self::ENTER_KEY, $p) && $p[self::ENTER_KEY] === 'save') $saves = true;   // save wins
                }
                if ($sep !== null && !$saves) $enter[$field] = $sep;
            }
            $votes = [];
            foreach ($c['parts'] as $p) {
                if (array_key_exists(self::KEY, $p)) $votes[] = $p[self::KEY];
            }
            if (in_array(false, $votes, true)) continue;                     // off wins
            $asked = false;
            foreach ($votes as $v) {
                if ($v === true || (is_string($v) && isset(self::WORDS[$v]))) $asked = true;
            }
            if ($hideAll && !$asked) continue;
            if ($type !== 'pooled') { $out[$field] = ['mode' => 'single']; continue; }
            if ($sep === null) { $skipped[$field] = $noSep; continue; }
            $out[$field] = ['mode' => 'multiple', 'separator' => $sep];
        }
        return ['fields' => $out, 'skipped' => $skipped, 'enter' => $enter, 'warnings' => $warnings];
    }

    /**
     * The files a page loads on the first press of a button, asset name =>
     * path relative to $dir, or null when one of them is missing (a partial
     * deploy): a button whose decoder cannot load would only fail.
     */
    public static function assets($dir)
    {
        $out = [];
        foreach (self::config()['assets'] as $name => $path) {
            if (!is_file($dir . '/' . $path)) return null;
            $out[$name] = $path;
        }
        return $out;
    }

    /**
     * The character limit REDCap's @CHARLIMIT puts on a field, from its
     * annotation: the smallest positive whole number given to any
     * @CHARLIMIT in it, written bare or in quotes (@CHARLIMIT=6,
     * @CHARLIMIT = '6'), or null when there is none.
     *
     * The page cannot always see it: REDCap 17 enforces @CHARLIMIT with a
     * character counter and puts no maxlength on the box, so a scan or an
     * Enter separator would go past it (live test 2026-12-08, check 13).
     *
     * Text inside quotes is skipped, so a @CHARLIMIT named in a note or in a
     * JSON value is not read. A mark after a letter or a digit opens no quote:
     * in "Patient's ID @CHARLIMIT=6 isn't long" the limit between the two
     * apostrophes was skipped (VALIDATE-12). A limit inside @IF(...) counts, the smallest
     * of all: refusing a long code costs a retype, a code cut short costs a
     * wrong ID. A piped or non-numeric value ([limit_field]) gives no limit.
     *
     * @param mixed $annotation a field's field_annotation
     * @return int|null
     */
    public static function charLimit($annotation)
    {
        if (!is_string($annotation) || stripos($annotation, '@CHARLIMIT') === false) return null;
        $n = strlen($annotation);
        $best = null;
        $i = 0;
        while ($i < $n) {
            $c = $annotation[$i];
            if (($c === '"' || $c === "'") && !($i > 0 && preg_match('/[A-Za-z0-9\x80-\xFF]/', $annotation[$i - 1]))) {
                $end = strpos($annotation, $c, $i + 1);
                // a quote that never closes is a stray apostrophe ("Don't"), not a value
                $i = $end === false ? $i + 1 : $end + 1;
                continue;
            }
            if ($c === '@' && ($i === 0 || strpos(" \t\r\n(,", $annotation[$i - 1]) !== false)
                    && preg_match('/\G@CHARLIMIT[ \t]*=[ \t]*(?:([0-9]{1,9})(?![\w.-])|([\'"])[ \t]*([0-9]{1,9})[ \t]*\2)/i', $annotation, $m, 0, $i)) {
                $v = (int) (isset($m[3]) && $m[3] !== '' ? $m[3] : $m[1]);
                if ($v > 0 && ($best === null || $v < $best)) $best = $v;
                $i += strlen($m[0]);
                continue;
            }
            $i++;
        }
        return $best;
    }

    /**
     * The @CHARLIMIT of each named field, field => limit, for the fields
     * that have one; the page config's "charLimits".
     *
     * @param array $dd     field name => data dictionary row (field_annotation)
     * @param array $fields field names: the scan buttons and the Enter fields
     */
    public static function charLimits(array $dd, array $fields)
    {
        $out = [];
        foreach ($fields as $f) {
            if (!is_string($f) || !isset($dd[$f]) || !is_array($dd[$f]) || !isset($dd[$f]['field_annotation'])) continue;
            $v = self::charLimit($dd[$f]['field_annotation']);
            if ($v !== null) $out[$f] = $v;
        }
        return $out;
    }
}
