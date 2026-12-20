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

    /** Common flags: --arith, --refs, --json. Returns [opts, rest]. */
    public static function flags(array $argv)
    {
        $opts = ['arith' => false, 'refs' => false, 'json' => false, 'file' => null, 'compare' => null, 'today' => null, 'moduleVersion' => null];
        $rest = [];
        for ($i = 0; $i < count($argv); $i++) {
            $a = $argv[$i];
            if ($a === '--arith') $opts['arith'] = true;
            elseif ($a === '--refs') $opts['refs'] = true;
            elseif ($a === '--json') $opts['json'] = true;
            elseif ($a === '-f' || $a === '--file') $opts['file'] = $argv[++$i] ?? null;
            elseif ($a === '--compare') $opts['compare'] = $argv[++$i] ?? null;
            elseif ($a === '--today') $opts['today'] = $argv[++$i] ?? null;
            elseif (strncmp($a, '--compare=', 10) === 0) $opts['compare'] = substr($a, 10);
            elseif (strncmp($a, '--today=', 8) === 0) $opts['today'] = substr($a, 8);
            elseif ($a === '--module-version') $opts['moduleVersion'] = $argv[++$i] ?? '';
            elseif (strncmp($a, '--module-version=', 17) === 0) $opts['moduleVersion'] = substr($a, 17);
            else $rest[] = $a;
        }
        return [$opts, $rest];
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
