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
        $opts = ['arith' => false, 'refs' => false, 'json' => false, 'file' => null, 'compare' => null, 'today' => null];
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
            else $rest[] = $a;
        }
        return [$opts, $rest];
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
