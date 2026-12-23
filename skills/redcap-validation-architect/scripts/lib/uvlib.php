<?php
/**
 * Shared helpers for the redcap-validation-architect skill scripts.
 *
 * The scripts never re-implement the module's grammar: they load the module's
 * own PHP classes (the "engine") and ask them. The engine is looked for, in
 * this order:
 *   1. the folder named by the UV_MODULE_DIR environment variable (a checkout
 *      or install of the module: it holds php/AnnotationRules.php);
 *   2. the copy bundled with the skill, scripts/engine/ (written by
 *      tools/build_skill.py from the release the skill was built with);
 *   3. a checkout of the module found by walking up from the current folder.
 * Command-line only: a web request gets 404.
 */
namespace INSPIRE\UniversalValidator;

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

final class UvSkill
{
    /** @var string folder that holds php/AnnotationRules.php */
    public static $engine = '';
    public static $engineFrom = '';

    public static function boot()
    {
        // the module needs these two; without them its parser fails half-way with an obscure error
        $missing = array_values(array_filter(['mbstring', 'ctype'], function ($x) { return !extension_loaded($x); }));
        if (PHP_VERSION_ID < 70400 || $missing) {
            fwrite(STDERR, 'The checkers need PHP 7.4 or later with the mbstring and ctype extensions; this is PHP '
                . PHP_VERSION . ($missing ? ' without ' . implode(' and ', $missing) : '') . ".\n"
                . "Install them (for example php-mbstring), or check tags by hand against references/guide/refusals.md\n"
                . "and paste them into a REDCap test project, where the module shows any error under the field.\n");
            exit(2);
        }
        $cands = [];
        $env = getenv('UV_MODULE_DIR');
        if (is_string($env) && $env !== '') $cands[] = [rtrim($env, '/\\'), 'UV_MODULE_DIR'];
        $cands[] = [dirname(__DIR__) . '/engine', 'bundled engine'];
        $d = getcwd();
        for ($i = 0; $i < 8 && $d && $d !== dirname($d); $i++, $d = dirname($d)) {
            $cands[] = [$d, 'module checkout'];
        }
        foreach ($cands as $c) {
            if (is_file($c[0] . '/php/AnnotationRules.php')) {
                self::$engine = $c[0];
                self::$engineFrom = $c[1];
                break;
            }
        }
        if (self::$engine === '') {
            fwrite(STDERR, "No module engine found. Set UV_MODULE_DIR to a checkout of redcap-universal-validator,\n"
                . "or rebuild the skill (python3 tools/build_skill.py) so scripts/engine/ exists.\n");
            exit(2);
        }
        foreach (['AnnotationRules', 'CheckCharacter', 'Logic', 'GrowthReference', 'TemporalLogic', 'TemporalValue'] as $c) {
            require_once self::$engine . '/php/' . $c . '.php';
        }
    }

    /** The module version of the engine in use, or "unknown". */
    public static function version()
    {
        $v = self::$engine . '/VERSION';
        if (is_file($v)) return trim((string) file_get_contents($v));
        $cl = self::$engine . '/CHANGELOG.md';
        if (is_file($cl) && preg_match('/^## (\d+\.\d+\.\d+\S*)/m', (string) file_get_contents($cl), $m)) return $m[1];
        return 'unknown';
    }

    /**
     * Split text into tag statements, as the module's docs test does: a
     * statement starts on a line beginning with "@UV" and runs until a blank
     * line, a "#" comment line or the next tag. Returns [[line, text], ...].
     */
    public static function statements($text)
    {
        $out = [];
        $cur = null;
        foreach (preg_split('/\r\n|\n|\r/', (string) $text) as $i => $line) {
            $t = ltrim($line);
            if (strncmp($t, '@UV', 3) === 0) {
                if ($cur) $out[] = $cur;
                $cur = [$i + 1, $t];
            } elseif ($cur && $t !== '' && $t[0] !== '#') {
                $cur[1] .= "\n" . $t;
            } else {
                if ($cur) $out[] = $cur;
                $cur = null;
            }
        }
        if ($cur) $out[] = $cur;
        return $out;
    }

    /** Parse one annotation with the project's settings. */
    public static function parse($annotation, array $opts)
    {
        return AnnotationRules::parseAllTags((string) $annotation, [
            'qualified' => !empty($opts['refs']),
            'arith' => !empty($opts['arith']),
        ]);
    }

    /** Errors of a parse result (null = no tag found). */
    public static function errors($frags)
    {
        $e = [];
        foreach ((array) $frags as $f) if (isset($f['error'])) $e[] = $f['error'];
        return $e;
    }

    /**
     * Common flags: --arith, --refs, --json, and the ones that take a value
     * (-f, --compare, --today, --module-version, --field, --dictionary, --on),
     * as "--x v" or "--x=v". Returns [opts, rest].
     */
    public static function flags(array $argv)
    {
        $opts = ['arith' => false, 'refs' => false, 'json' => false, 'file' => null, 'compare' => null, 'today' => null,
                 'moduleVersion' => null, 'field' => null, 'dictionary' => null, 'on' => null];
        $valued = ['-f' => 'file', '--file' => 'file', '--compare' => 'compare', '--today' => 'today',
                   '--module-version' => 'moduleVersion', '--field' => 'field', '--dictionary' => 'dictionary', '--on' => 'on'];
        $rest = [];
        for ($i = 0; $i < count($argv); $i++) {
            $a = $argv[$i];
            $eq = strpos($a, '=');
            $name = $eq === false ? $a : substr($a, 0, $eq);
            if ($a === '--arith') $opts['arith'] = true;
            elseif ($a === '--refs') $opts['refs'] = true;
            elseif ($a === '--json') $opts['json'] = true;
            elseif (isset($valued[$a])) $opts[$valued[$a]] = $argv[++$i] ?? ($a === '--module-version' ? '' : null);
            elseif ($eq !== false && strncmp($a, '--', 2) === 0 && isset($valued[$name])) $opts[$valued[$name]] = substr($a, $eq + 1);
            else $rest[] = $a;
        }
        return [$opts, $rest];
    }

    /**
     * A hint for a JSON tag that reached the script with no double quotes
     * left (cmd.exe and Windows PowerShell 5.1 strip them), or null.
     */
    public static function quoteHint($text)
    {
        if (!preg_match('/@UV[A-Z]+\s*=\s*\{/i', (string) $text) || strpos((string) $text, '"') !== false) return null;
        return 'the shell removed the double quotes from this tag (cmd.exe and Windows PowerShell 5.1 do). '
            . 'Put the tag in a file and use -f file.txt, or pipe it in with -f -.';
    }

    /**
     * Warnings read from the tag text itself, before defaults are filled in:
     * an @UVALIDATE with a pattern but no "algorithm" also checks an
     * ISO 7064 Mod 37,36 check character (the module's default), which
     * refuses most plain values.
     */
    public static function textWarnings($text)
    {
        $out = [];
        if (preg_match_all('/@UVALIDATE\s*=\s*(\{(?:[^{}]|\{[^{}]*\})*\})/i', (string) $text, $m)) {
            foreach ($m[1] as $json) {
                if (preg_match('/"(pattern|idPattern)"\s*:/', $json) && !preg_match('/"algorithm"\s*:/', $json)) {
                    $out[] = '@UVALIDATE: a pattern without "algorithm" also checks an ISO 7064 Mod 37,36 check character '
                        . '(the default). For a format with no check character write "algorithm":"none".';
                }
            }
        }
        return $out;
    }

    /** Whether a parsed rule asks the person to confirm before a browser save. */
    public static function asksOnSave(array $f)
    {
        if (($f['type'] ?? '') === 'range') {
            return ($f['rangeHardBlock'] ?? '') === 'confirm' || ($f['rangeSoftBlock'] ?? '') === 'confirm' || ($f['blockSave'] ?? '') === 'confirm';
        }
        return ($f['blockSave'] ?? '') === 'confirm';
    }

    /** Whether a parsed rule locks values once saved (@UVWRITEONCE, @UVCOUNTER: php/modes.json "lock"). */
    public static function locksValues(array $f)
    {
        return ModeRegistry::locks(ModeRegistry::modeOfType($f['type'] ?? 'single'));
    }

    /** The tag of a parsed rule ("@UVRANGE"). */
    public static function tagOf(array $f)
    {
        return ModeRegistry::tag(ModeRegistry::modeOfType($f['type'] ?? 'single'));
    }

    /**
     * --module-version X.Y.Z: the version installed on the person's REDCap
     * server. Returns null when it matches the engine, else the problem.
     */
    public static function versionProblem($given)
    {
        if ($given === null) return null;
        $g = ltrim(trim((string) $given), 'vV');
        if (preg_match('/^universal_validator_v(.+)$/', $g, $m)) $g = $m[1];
        $e = self::version();
        if ($g === $e) return null;
        return 'the module on the server is ' . ($g === '' ? '(not given)' : $g) . ', but this skill checks with ' . $e
            . '. Tags and rules can differ between versions: use the skill built for ' . ($g === '' ? 'that version' : $g)
            . ' (its VERSION file), or upgrade the module, before relying on these checks.';
    }

    /**
     * Strictness notes for one parsed rule: a rule with no strictness set
     * only shows a message (most tags), or holds the save (@UVRANGE hard
     * limits). The skill's rule is confirm unless the person asked.
     */
    public static function strictnessNote(array $f)
    {
        $type = $f['type'] ?? 'validate';
        if (in_array($type, ['writeonce', 'justify', 'counter', 'confirm'], true)) return null;
        if ($type === 'range') {
            $hasHard = isset($f['rangeHardLo']) || isset($f['rangeHardHi']) || isset($f['rangeReference']);
            if ($hasHard && !isset($f['rangeHardBlock'])) {
                return '@UVRANGE: outside the hard limits the save is held (hardBlock "hard" by default). If the person did not ask to block, set "hardBlock":"confirm" and say so.';
            }
            return null;
        }
        if (!isset($f['blockSave'])) {
            return 'no "blockSave": this rule only shows a message. If the person did not say how strict to be, use "blockSave":"confirm" and say so; use "hard" only when they asked to block the save.';
        }
        return null;
    }

    /** Whether a parsed rule can hold a browser save. */
    public static function holdsSave(array $f)
    {
        $type = $f['type'] ?? 'validate';
        if ($type === 'range') {
            $hasHard = isset($f['rangeHardLo']) || isset($f['rangeHardHi']) || isset($f['rangeReference']);
            return $hasHard && (($f['rangeHardBlock'] ?? 'hard') === 'hard');
        }
        return ($f['blockSave'] ?? '') === 'hard';
    }

    /** "a=1, b=2, cb(1)=1" -> values map for Logic::evaluate (checkbox as [code => '0'|'1']). */
    public static function values($text)
    {
        $vals = [];
        if (trim($text) === '') return $vals;
        // split on commas not inside quotes
        $parts = preg_split('/,(?=(?:[^"\']*["\'][^"\']*["\'])*[^"\']*$)/', $text);
        foreach ($parts as $p) {
            if (!preg_match('/^\s*([A-Za-z][A-Za-z0-9_]*)(?:\(([^()]+)\))?\s*=(.*)$/s', $p, $m)) {
                throw new \InvalidArgumentException('"' . trim($p) . '" is not <field>=<value> or <field>(<code>)=<value>');
            }
            $v = trim($m[3]);
            if (strlen($v) >= 2 && ($v[0] === '"' || $v[0] === "'") && substr($v, -1) === $v[0]) $v = substr($v, 1, -1);
            if ($m[2] !== '') $vals[$m[1]][$m[2]] = $v;
            else $vals[$m[1]] = $v;
        }
        return $vals;
    }
}

/**
 * A REDCap data dictionary CSV and the checks that need it, shared by
 * uv_lint_dictionary.php and uv_lint.php --dictionary. Every verdict is the
 * module's: Logic, ModeRegistry and AnnotationRules answer, this class only
 * gathers what they need from the CSV.
 */
final class UvDictionary
{
    /** column key => [Online Designer export header, API header], lower case */
    const COLUMNS = [
        'name' => ['variable / field name', 'field_name'],
        'form' => ['form name', 'form_name'],
        'section' => ['section header', 'section_header'],
        'type' => ['field type', 'field_type'],
        'label' => ['field label', 'field_label'],
        'choices' => ['choices, calculations, or slider labels', 'select_choices_or_calculations'],
        'note' => ['field note', 'field_note'],
        'validation' => ['text validation type or show slider number', 'text_validation_type_or_show_slider_number'],
        'min' => ['text validation min', 'text_validation_min'],
        'max' => ['text validation max', 'text_validation_max'],
        'identifier' => ['identifier?', 'identifier'],
        'branching' => ['branching logic (show field only if...)', 'branching_logic'],
        'required' => ['required field?', 'required_field'],
        'alignment' => ['custom alignment', 'custom_alignment'],
        'question' => ['question number (surveys only)', 'question_number'],
        'matrix' => ['matrix group name', 'matrix_group_name'],
        'ranking' => ['matrix ranking?', 'matrix_ranking'],
        'annotation' => ['field annotation', 'field_annotation'],
    ];
    const MAX_COMBINATIONS = 4096;

    public $header = [];
    public $rows = [];
    public $col = [];
    /** per field name: type, text validation, form, annotation; choice codes of radio/dropdown/checkbox/yesno/truefalse */
    public $types = [], $validation = [], $formOf = [], $annotation = [], $codesOf = [];
    /** checkbox field => its codes, as Logic::checkRefs wants them */
    public $checkbox = [];
    /** field names on more than one row; header cells REDCap's dictionary does not have */
    public $duplicates = [], $unknownColumns = [];

    /** Read a dictionary CSV; exit 2 when it cannot be read or is not a dictionary. */
    public static function load($path)
    {
        $h = @fopen($path, 'r');
        if (!$h) { fwrite(STDERR, "cannot read $path\n"); exit(2); }
        $rows = [];
        while (($r = fgetcsv($h, 0, ',', '"', '')) !== false) if ($r !== [null]) $rows[] = $r;
        fclose($h);
        if (!$rows) { fwrite(STDERR, "$path is empty\n"); exit(2); }
        $d = new self();
        $d->header = array_shift($rows);
        $d->header[0] = preg_replace('/^\xEF\xBB\xBF/', '', (string) $d->header[0]);
        foreach ($d->header as $i => $name) {
            $k = strtolower(trim((string) $name));
            $key = null;
            foreach (self::COLUMNS as $ck => $names) if (in_array($k, $names, true)) { $key = $ck; break; }
            if ($key === null) $d->unknownColumns[] = trim((string) $name);
            elseif (!isset($d->col[$key])) $d->col[$key] = $i;
        }
        foreach (['name', 'type', 'annotation'] as $need) {
            if (!isset($d->col[$need])) { fwrite(STDERR, "$path: no \"$need\" column; is this a REDCap data dictionary?\n"); exit(2); }
        }
        $d->rows = $rows;
        foreach ($rows as $r) {
            $n = trim($d->cell($r, 'name'));
            if ($n === '') continue;
            if (isset($d->types[$n])) { $d->duplicates[$n] = true; continue; }
            $t = trim($d->cell($r, 'type'));
            $d->types[$n] = $t;
            $d->validation[$n] = trim($d->cell($r, 'validation'));
            $d->formOf[$n] = trim($d->cell($r, 'form'));
            $d->annotation[$n] = $d->cell($r, 'annotation');
            if (in_array($t, ['checkbox', 'radio', 'dropdown'], true)) $d->codesOf[$n] = Logic::parseChoiceCodes($d->cell($r, 'choices'));
            if ($t === 'yesno' || $t === 'truefalse') $d->codesOf[$n] = ['0', '1'];
            if ($t === 'checkbox') $d->checkbox[$n] = $d->codesOf[$n];
        }
        $d->duplicates = array_keys($d->duplicates);
        return $d;
    }

    public function cell(array $r, $key)
    {
        return isset($this->col[$key], $r[$this->col[$key]]) ? (string) $r[$this->col[$key]] : '';
    }

    /**
     * What the dictionary refuses in one parsed rule on field $f ($f null:
     * the tagged field is not known, so its type is not checked): the tag
     * suits the field type and text validation; every field a condition or
     * setting names exists and has a value; checkbox references carry a real
     * code; @UVCHOICES codes are choices of the field. Returns messages.
     */
    public function ruleProblems($f, array $frag, array $opts)
    {
        $out = [];
        $mode = ModeRegistry::modeOfType($frag['type'] ?? 'single');
        $tag = ModeRegistry::tag($mode);
        if ($f !== null && isset($this->types[$f])) {
            $ftype = $this->types[$f];
            $val = $this->validation[$f];
            $why = ModeRegistry::ineligibleWhy($mode, $ftype);
            if ($why !== null) $out[] = $why;
            $elig = ModeRegistry::eligibility($mode);
            if ($why === null && $ftype === 'text' && isset($elig['textValidations']) && !preg_match('/' . $elig['textValidations'] . '/', $val)) {
                $out[] = $tag . ' needs a number field: this Text field has validation "' . $val . '" (use integer or number).';
            }
            if ($tag === '@UVWINDOW' && $ftype === 'text' && !preg_match('/^(date|datetime)/', $val)) {
                $out[] = '@UVWINDOW needs a Text field with date or datetime validation (this one has "' . $val . '").';
            }
        }
        $cond = function ($key, $expr) use (&$out, $opts) {
            $p = Logic::parse($expr, ['qualified' => !empty($opts['refs']), 'arith' => !empty($opts['arith'])]);
            if (empty($p['ok'])) { $out[] = 'the "' . $key . '" condition: ' . ($p['error'] ?? 'does not parse'); return; }
            foreach (Logic::checkRefs($p['ast'], $this->types, $this->checkbox, $key) as $e) $out[] = $e;
        };
        $name = function ($label, $n) use (&$out) {
            if (!isset($this->types[$n])) { $out[] = $label . ' names "' . $n . '", which is not a field in this dictionary.'; return; }
            $t = $this->types[$n];
            if ($t === 'file' || $t === 'descriptive') $out[] = $label . ' names "' . $n . '", a ' . $t . ' field, which holds no comparable value.';
        };
        if (isset($frag['when']) && is_string($frag['when'])) $cond('when', $frag['when']);
        foreach (ModeRegistry::mode($mode)['refKeys'] as $rk) {
            $k = $rk['key'];
            if (!isset($frag[$k])) continue;
            if ($rk['kind'] === 'cond' && is_string($frag[$k])) $cond($rk['label'] ?? $k, $frag[$k]);
            if ($rk['kind'] === 'fieldList' && is_array($frag[$k])) {
                if (!empty($frag['existsProject']) && $rk['role'] === 'lookup') continue;   // fields of the other project
                foreach ($frag[$k] as $n) if (is_string($n)) $name('"' . $k . '"', $n);
            }
            if ($rk['kind'] === 'operand' && is_string($frag[$k])
                    && preg_match('/\[([A-Za-z][A-Za-z0-9_]*)(?:\([^()]*\))?\]$/', trim($frag[$k]), $m)) {
                $name('"' . $k . '"', $m[1]);
            }
        }
        if (isset($frag['existsWhere']) && empty($frag['existsProject'])) $cond('where', $frag['existsWhere']);
        if (isset($frag['existsIn']) && !isset($frag['existsTargets']) && empty($frag['existsProject']) && $frag['existsIn'] !== 'record') $name('"in"', $frag['existsIn']);
        if (isset($frag['justifyReason'])) {
            $r = $frag['justifyReason'];
            $name('"reason"', $r);
            if ($f !== null && isset($this->formOf[$r], $this->formOf[$f]) && $this->formOf[$r] !== $this->formOf[$f]) {
                $out[] = 'the reason field "' . $r . '" is on form "' . $this->formOf[$r] . '", not on this field\'s form "' . $this->formOf[$f] . '".';
            }
        }
        if ($f !== null && isset($frag['confirmOf']) && in_array($f, (array) $frag['confirmOf'], true)) {
            $out[] = '@UVCONFIRM names the field itself; name the field that holds the first entry.';
        }
        foreach (['choicesHide' => 'hide', 'choicesShow' => 'show'] as $k => $word) {
            if ($f === null || !isset($frag[$k]) || empty($this->codesOf[$f])) continue;
            $codes = array_map('strval', $this->codesOf[$f]);
            foreach ((array) $frag[$k] as $code) if (!in_array((string) $code, $codes, true)) {
                $out[] = '"' . $word . '" names code "' . $code . '", which is not a choice of this field (codes: ' . implode(', ', $codes) . ').';
            }
        }
        return $out;
    }

    /**
     * Warnings for one parsed rule: a "when", "assert" or "where" that
     * compares a @CALCTEXT field with a text its expression never holds as a
     * quoted literal. Only for a calc whose every result is a quoted literal
     * (nested if()s of literals), so the list is complete.
     */
    public function ruleWarnings(array $frag, array $opts)
    {
        $out = [];
        $po = ['qualified' => !empty($opts['refs']), 'arith' => !empty($opts['arith'])];
        $cs = !empty($frag['caseSensitive']);
        $low = function ($s) use ($cs) { return $cs ? (string) $s : strtolower((string) $s); };
        $conds = ['when' => $frag['when'] ?? null, 'assert' => $frag['assert'] ?? null];
        if (empty($frag['existsProject'])) $conds['where'] = $frag['existsWhere'] ?? null;
        foreach ($conds as $key => $text) {
            if (!is_string($text) || $text === '') continue;
            $p = Logic::parse($text, $po);
            if (empty($p['ok'])) continue;
            foreach (self::comparisons($p['ast']) as $pair) {
                foreach ([[$pair[0], $pair[1]], [$pair[1], $pair[0]]] as list($ref, $lit)) {
                    if ($ref[0] !== 'ref' || $ref[2] !== null || $lit[0] !== 'lit' || $lit[1] === '') continue;
                    $calc = $this->calcLiterals($ref[1]);
                    if ($calc === null || in_array($low($lit[1]), array_map($low, $calc), true)) continue;
                    $out[] = 'the "' . $key . '" compares the @CALCTEXT field "' . $ref[1] . "\" with '" . $lit[1]
                        . "', which its expression never gives (its texts: " . ($calc ? "'" . implode("', '", $calc) . "'" : 'none') . ').';
                }
            }
        }
        return array_values(array_unique($out));
    }

    /** Fields on another form that a rule on $f reads in a condition or as an input it counts from: [field => form]. */
    public function otherFormReads($f, array $frag)
    {
        $out = [];
        $home = $this->formOf[$f] ?? '';
        if ($home === '') return $out;
        foreach (ModeRegistry::refFields($frag, ['cond', 'operand']) as $n) {
            if (($this->formOf[$n] ?? '') !== '' && $this->formOf[$n] !== $home) $out[$n] = $this->formOf[$n];
        }
        return $out;
    }

    /**
     * Several rules of one kind on one field branch (the rule whose "when"
     * holds applies). Returns [problems, warnings]: problems for what the
     * module refuses at save time (two without a "when", two with the same
     * "when", a second tag that takes no "when"); a warning for two "when"s
     * that can be true together, found by evaluating both with the module's
     * Logic over value combinations.
     */
    public function branchIssues(array $frags, array $opts)
    {
        $problems = []; $warnings = []; $groups = [];
        foreach ($frags as $fr) {
            if (isset($fr['error'])) continue;
            $mode = ModeRegistry::modeOfType($fr['type'] ?? 'single');
            $gk = ModeRegistry::branchGroup($mode);
            $groups[$mode . "\0" . ($gk !== null && isset($fr[$gk]) ? (string) $fr[$gk] : '')][] = $fr;
        }
        foreach ($groups as $g) {
            if (count($g) < 2) continue;
            $mode = ModeRegistry::modeOfType($g[0]['type'] ?? 'single');
            $tag = ModeRegistry::tag($mode);
            if (!ModeRegistry::takesWhen($mode)) { $problems[] = $tag . ' may appear once per field; this field has ' . count($g) . '.'; continue; }
            $when = [];
            foreach ($g as $fr) if (isset($fr['when']) && is_string($fr['when']) && $fr['when'] !== '') $when[] = $fr;
            if (count($g) - count($when) > 1) {
                $problems[] = (count($g) - count($when)) . ' ' . $tag . ' tags without a "when" on one field: the module refuses this at save time. Give each but one a "when".';
            }
            for ($i = 0; $i < count($when); $i++) for ($j = $i + 1; $j < count($when); $j++) {
                $a = $when[$i]['when']; $b = $when[$j]['when'];
                $cs = !empty($when[$i]['caseSensitive']) && !empty($when[$j]['caseSensitive']);
                $pair = $tag . ' "when" ' . $a . ' and "when" ' . $b;
                if (Logic::canonicalKey($a, !$cs) === Logic::canonicalKey($b, !$cs)) {
                    $problems[] = $pair . ' say the same thing: the module refuses this at save time.';
                    continue;
                }
                $r = $this->together($a, $b, $opts, $cs);
                if ($r[0] === 'both') $warnings[] = $pair . ' are both true for ' . $r[1] . ': the field then shows a "Validation conflict" and checks nothing. Make the conditions exclusive.';
                elseif ($r[0] === 'unchecked') $warnings[] = $pair . ': could not check whether they can be true together (' . $r[1] . ').';
            }
        }
        return [$problems, $warnings];
    }

    /**
     * Whether two conditions can hold at once: ['both', "a=1, b=''"],
     * ['never'] or ['unchecked', why]. Each field takes '' and every literal
     * it is compared with (with the numbers and dates either side, and the
     * midpoints between numbers, so "> 5" and "< 10" meet), its choice codes
     * when known, and the values of the fields it is compared with; a checkbox
     * option takes 0 and 1.
     */
    private function together($a, $b, array $opts, $cs)
    {
        $po = ['qualified' => !empty($opts['refs']), 'arith' => !empty($opts['arith'])];
        $asts = [];
        foreach ([$a, $b] as $t) {
            $p = Logic::parse($t, $po);
            if (empty($p['ok'])) return ['unchecked', 'a condition does not parse'];
            $asts[] = $p['ast'];
        }
        $vars = []; $cands = []; $links = [];
        foreach ($asts as $ast) {
            foreach (Logic::leaves($ast) as $lf) if ($lf[0] === 'qref' || $lf[0] === 'binding') return ['unchecked', 'a condition reads another event or instance'];
            foreach (Logic::referencedFields($ast) as $ref) {
                $k = $ref[1] === null ? $ref[0] : $ref[0] . '(' . $ref[1] . ')';
                $vars[$k] = $ref;
                if (!isset($cands[$k])) $cands[$k] = $ref[1] !== null ? ['0', '1'] : array_merge([''], array_map('strval', $this->codesOf[$ref[0]] ?? []));
            }
            foreach (self::comparisons($ast) as list($x, $y)) {
                if ($x[0] === 'ref' && $x[2] === null && $y[0] === 'lit') $cands[$x[1]][] = (string) $y[1];
                if ($y[0] === 'ref' && $y[2] === null && $x[0] === 'lit') $cands[$y[1]][] = (string) $x[1];
                if ($x[0] === 'ref' && $y[0] === 'ref' && $x[2] === null && $y[2] === null) $links[] = [$x[1], $y[1]];
            }
        }
        foreach ($links as list($x, $y)) $cands[$x] = $cands[$y] = array_merge($cands[$x], $cands[$y]);
        $total = 1;
        foreach ($cands as $k => $vs) {
            $cands[$k] = $vars[$k][1] === null ? self::neighbours($vs) : $vs;
            $total *= count($cands[$k]);
            if ($total > self::MAX_COMBINATIONS) return ['unchecked', 'over ' . self::MAX_COMBINATIONS . ' value combinations'];
        }
        $keys = array_keys($cands);
        $idx = array_fill(0, count($keys), 0);
        try {
            for ($n = 0; $n < $total; $n++) {
                $vals = []; $combo = [];
                foreach ($keys as $i => $k) {
                    $v = $cands[$k][$idx[$i]];
                    list($fld, $code) = $vars[$k];
                    if ($code === null) $vals[$fld] = $v; else $vals[$fld][$code] = $v;
                    $combo[] = $k . '=' . ($v === '' ? "''" : $v);
                }
                if (Logic::evaluate($asts[0], $vals, Logic::BLANK_INERT, $cs) && Logic::evaluate($asts[1], $vals, Logic::BLANK_INERT, $cs)) {
                    return ['both', $combo ? implode(', ', $combo) : 'every value'];
                }
                for ($i = 0; $i < count($keys); $i++) { if (++$idx[$i] < count($cands[$keys[$i]])) break; $idx[$i] = 0; }
            }
        } catch (\Throwable $e) {
            return ['unchecked', $e->getMessage()];
        }
        return ['never'];
    }

    /** The values with each number's and date's neighbours and the midpoints between the numbers, distinct. */
    private static function neighbours(array $vs)
    {
        $num = function ($x) { return rtrim(rtrim(sprintf('%.6F', $x), '0'), '.'); };
        $out = $vs; $nums = [];
        foreach ($vs as $v) {
            if (is_numeric($v)) {
                $nums[] = $v + 0;
                $out[] = $num($v - 1); $out[] = $num($v + 1);
            } elseif (preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) && ($d = \DateTime::createFromFormat('!Y-m-d', $v))) {
                $out[] = (clone $d)->modify('-1 day')->format('Y-m-d');
                $out[] = (clone $d)->modify('+1 day')->format('Y-m-d');
            }
        }
        sort($nums);
        for ($i = 1; $i < count($nums); $i++) $out[] = $num(($nums[$i - 1] + $nums[$i]) / 2);
        return array_values(array_unique($out));
    }

    /** The [left, right] operands of every comparison in a parsed condition. */
    private static function comparisons(array $ast)
    {
        $out = []; $stack = [$ast];
        while ($stack) {
            $n = array_pop($stack);
            if (($n[0] ?? '') === 'cmp') { $out[] = [$n[2], $n[3]]; continue; }
            if (Logic::isLeafOperand($n) || ($n[0] ?? '') === 'arith') continue;
            foreach (Logic::children($n) as $c) $stack[] = $c;
        }
        return $out;
    }

    /** The quoted texts of field $n's @CALCTEXT, or null when it has none or a result that is not a quoted text. */
    private function calcLiterals($n)
    {
        $ann = $this->annotation[$n] ?? '';
        $p = stripos($ann, '@CALCTEXT(');
        if ($p === false) return null;
        $args = self::splitArgs(substr($ann, $p + 9));
        if ($args === null || count($args) !== 1 || !self::literalResults($args[0])) return null;
        preg_match_all('/\'([^\']*)\'|"([^"]*)"/', $args[0], $m, PREG_SET_ORDER);
        $out = [];
        foreach ($m as $x) $out[] = isset($x[2]) ? $x[2] : $x[1];
        return array_values(array_unique($out));
    }

    /** Whether every result of a calc expression is a quoted text: a literal, or if(cond, result, result). */
    private static function literalResults($e)
    {
        $e = trim($e);
        if (preg_match('/^(\'[^\']*\'|"[^"]*")$/', $e)) return true;
        if (!preg_match('/^if\s*(\(.*)$/is', $e, $m)) return false;
        $args = self::splitArgs($m[1], true);
        return $args !== null && count($args) === 3 && self::literalResults($args[1]) && self::literalResults($args[2]);
    }

    /**
     * The comma-separated arguments of "(a, b, ...)" at the start of $s, quotes
     * respected; null when the parentheses do not close ($whole: or when text
     * follows them).
     */
    private static function splitArgs($s, $whole = false)
    {
        if (($s[0] ?? '') !== '(') return null;
        $args = []; $cur = ''; $depth = 0; $q = null;
        for ($i = 0, $len = strlen($s); $i < $len; $i++) {
            $c = $s[$i];
            if ($q !== null) { $cur .= $c; if ($c === $q) $q = null; continue; }
            if ($c === '"' || $c === "'") { $q = $c; $cur .= $c; continue; }
            if ($c === '(') { if ($depth++ > 0) $cur .= $c; continue; }
            if ($c === ')') {
                if (--$depth === 0) { $args[] = $cur; return (!$whole || trim(substr($s, $i + 1)) === '') ? $args : null; }
                $cur .= $c; continue;
            }
            if ($c === ',' && $depth === 1) { $args[] = $cur; $cur = ''; continue; }
            $cur .= $c;
        }
        return null;
    }
}
