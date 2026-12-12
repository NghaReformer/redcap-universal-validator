#!/usr/bin/env python3
"""Mutations the tests of the common minute must kill, applied only to a copy.

A condition compares a time to the minute, alone (HH:MM) or after a date
(YYYY-MM-DD HH:MM), with one to the second at the minute both hold
(Logic::commonMinute, its twin QRID_whenCommonMinute, and the same answer from
a whole collection, CollectionIndex). The configuration check lets those two
kinds meet in a condition and still refuses every other pair of kinds
(UniversalValidator::conditionKindsMeet). Each mutation breaks one of those
guarantees: the reading itself, either way round, the shapes it is limited to,
the two directions and the two pairs the check lets meet, and the refusals it
keeps. The named suite must then fail. A mutation it survives is a hole in the
tests. The anchors are exact text and must occur once.

Two guards only save work, so leaving one out is no mutation here: the lengths
(5, 16, 8, 19 and the difference of 3), and asking whether the shorter value is a
time to the minute. A cut value that equals the shorter one makes it such a time,
and one that does not differs from it before the cut.

Usage: PHP_BIN=php NODE_BIN=node python tests/minute_read_mutations.py
"""
import os
from pathlib import Path
import shutil
import subprocess
import sys
import tempfile

ROOT = Path(__file__).resolve().parent.parent
PHP = os.environ.get('PHP_BIN', 'php')
NODE = os.environ.get('NODE_BIN', 'node')
TIMEOUT = 600
UV = 'UniversalValidator.php'
LOGIC = 'php/Logic.php'
CI = 'php/CollectionIndex.php'
ENGINE = 'js/engine.js'
WHEN_PHP = 'tests/when_php.php'
WHEN_JS = 'tests/when_js.cjs'
DOM_JS = 'tests/constraint_dom_js.cjs'
KINDS = 'tests/condition_kinds_php.php'
INDEX = 'tests/collection_index_php.php'

PHP_FIRST = "if (self::isMinute($b) && ($m = self::minuteOf($a)) !== null) $a = $m;"
PHP_SECOND = "if (self::isMinute($a) && ($m = self::minuteOf($b)) !== null) $b = $m;"
PHP_CALL = "        self::commonMinute($a, $b);\n"
PHP_IS = "return ($l === 5 || $l === 16) && preg_match(self::MINUTE_RE, $v) === 1;"
PHP_OF = "return ($l === 8 || $l === 19) && preg_match(self::SECOND_RE, $v) === 1 ? substr($v, 0, -3) : null;"
PHP_MIN_RE = "const MINUTE_RE = '/^(?:[0-9]{4}-[0-9]{2}-[0-9]{2} )?[0-9]{2}:[0-9]{2}$/D';"
PHP_SEC_RE = "const SECOND_RE = '/^(?:[0-9]{4}-[0-9]{2}-[0-9]{2} )?[0-9]{2}:[0-9]{2}:[0-9]{2}$/D';"
JS_FIRST = 'if(a.length - b.length === 3) a = QRID_whenCommonMinute(a, b);'
JS_SECOND = 'else if(b.length - a.length === 3) b = QRID_whenCommonMinute(b, a);'
JS_SHAPE = ('return (shorter.length === 5 || shorter.length === 16) && QRID_WHEN_MINUTE_RE.test(shorter) '
            '&& QRID_WHEN_SECOND_RE.test(longer)\n    ? longer.slice(0, -3) : longer;')
JS_MIN_RE = 'var QRID_WHEN_MINUTE_RE = /^(?:[0-9]{4}-[0-9]{2}-[0-9]{2} )?[0-9]{2}:[0-9]{2}$/;'
JS_SEC_RE = 'var QRID_WHEN_SECOND_RE = /^(?:[0-9]{4}-[0-9]{2}-[0-9]{2} )?[0-9]{2}:[0-9]{2}:[0-9]{2}$/;'
MEET = "return $a === $b || (isset($s[$a]) && $s[$a] === $b) || (isset($s[$b]) && $s[$b] === $a);"
PAIRS = ("    const MINUTE_KIND_TO_SECOND = ['dates with a time to the minute' => 'dates with a time to the second',\n"
         "                                   'times to the minute' => 'times to the second'];")

# (name, file, original, replacement, suite)
MUTATIONS = [
    # ---- the server's reading (Logic::commonMinute) ----
    ('server: the two are compared as stored', LOGIC, PHP_CALL, '', WHEN_PHP),
    ('server: only a value on the left loses its seconds', LOGIC, PHP_SECOND, '', WHEN_PHP),
    ('server: only a value on the right loses its seconds', LOGIC, PHP_FIRST, '', WHEN_PHP),
    ('server: two times to the second lose their seconds', LOGIC, PHP_CALL,
     PHP_CALL + '        if (($x = self::minuteOf($a)) !== null && ($y = self::minuteOf($b)) !== null) { $a = $x; $b = $y; }\n', WHEN_PHP),
    ('server: anything 3 longer than a time to the minute is cut', LOGIC, PHP_FIRST,
     'if (self::isMinute($b)) $a = substr($a, 0, -3);', WHEN_PHP),
    ('server: a datetime to the minute is not known', LOGIC, PHP_IS, PHP_IS.replace(' || $l === 16', ''), WHEN_PHP),
    ('server: a time alone to the minute is not known', LOGIC, PHP_IS, PHP_IS.replace('$l === 5 || ', ''), WHEN_PHP),
    ('server: a datetime to the second is not known', LOGIC, PHP_OF, PHP_OF.replace(' || $l === 19', ''), WHEN_PHP),
    ('server: a time alone to the second is not known', LOGIC, PHP_OF, PHP_OF.replace('$l === 8 || ', ''), WHEN_PHP),
    ('server: the separator stays after the cut', LOGIC, PHP_OF, PHP_OF.replace('-3', '-2'), WHEN_PHP),
    ('server: the minute takes any date separator', LOGIC, PHP_MIN_RE,
     PHP_MIN_RE.replace('[0-9]{4}-[0-9]{2}-[0-9]{2} ', '[0-9]{4}.[0-9]{2}.[0-9]{2} '), WHEN_PHP),
    ('server: the minute takes any separator before the time', LOGIC, PHP_MIN_RE,
     PHP_MIN_RE.replace('[0-9]{2} )?', '[0-9]{2}.)?'), WHEN_PHP),
    ('server: the second takes any date separator', LOGIC, PHP_SEC_RE,
     PHP_SEC_RE.replace('[0-9]{4}-[0-9]{2}-[0-9]{2} ', '[0-9]{4}.[0-9]{2}.[0-9]{2} '), WHEN_PHP),
    ('server: the second takes any separator before the time', LOGIC, PHP_SEC_RE,
     PHP_SEC_RE.replace('[0-9]{2} )?', '[0-9]{2}.)?'), WHEN_PHP),
    ('server: the seconds may be letters', LOGIC, PHP_SEC_RE, PHP_SEC_RE.replace(':[0-9]{2}$', ':..$'), WHEN_PHP),
    # ---- the same from a whole collection (CollectionIndex) ----
    ('index: a value to the minute is compared with whole seconds', CI,
     'Logic::isMinute($t) ? $this->secondsCut : $this->seconds', '$this->seconds', INDEX),
    ('index: every value is compared with members cut to the minute', CI,
     'Logic::isMinute($t) ? $this->secondsCut : $this->seconds', '$this->secondsCut', INDEX),
    ('index: a value to the second is not cut for members to the minute', CI, '$m === null ? $x : $m', '$x', INDEX),
    ('index: "exact" counts no member in the minute asked', CI,
     '$same += $this->exactMinute[$t] ?? 0;', '$same += 0;', INDEX),
    ('index: "exact" counts no member to the minute of the second asked', CI,
     '$same += $this->exact[$m] ?? 0;', '$same += 0;', INDEX),
    ('index: the times are left out against a number or a blank', CI,
     "$count += $apart(count($this->minutes) + count($this->seconds), $kind === 'blank');", '$count += 0;', INDEX),
    ('index: the times are not sorted', CI,
     "foreach (['minutes', 'seconds', 'secondsCut'] as $list) sort($this->{$list}, SORT_STRING);", '', INDEX),
    # ---- the page's reading (QRID_whenCommonMinute) ----
    ('page: only a value on the right loses its seconds', ENGINE, JS_FIRST + '\n  else ', '', WHEN_JS),
    ('page: only a value on the left loses its seconds', ENGINE, JS_SECOND, '', WHEN_JS),
    ('page: a datetime to the minute is not known', ENGINE, JS_SHAPE, JS_SHAPE.replace(' || shorter.length === 16', ''), WHEN_JS),
    ('page: a time alone to the minute is not known', ENGINE, JS_SHAPE, JS_SHAPE.replace('shorter.length === 5 || ', ''), WHEN_JS),
    ('page: anything 3 longer than a time to the minute is cut', ENGINE, JS_SHAPE,
     JS_SHAPE.replace(' && QRID_WHEN_SECOND_RE.test(longer)', ''), WHEN_JS),
    ('page: the separator stays after the cut', ENGINE, JS_SHAPE, JS_SHAPE.replace('-3', '-2'), WHEN_JS),
    ('page: a time takes any separator after its date', ENGINE, JS_MIN_RE + '\n' + JS_SEC_RE,
     (JS_MIN_RE + '\n' + JS_SEC_RE).replace('[0-9]{2} )?', '[0-9]{2}.)?'), WHEN_JS),
    ('page: the seconds may be letters', ENGINE, JS_SEC_RE, JS_SEC_RE.replace(':[0-9]{2}$', ':..$'), WHEN_JS),
    ('page: D-M-Y fields are compared as stored', ENGINE, JS_SHAPE, 'return longer;', DOM_JS),
    # ---- the configuration check (conditionKindsMeet) ----
    ('check: a minute kind never meets a second kind', UV, MEET, 'return $a === $b;', KINDS),
    ('check: only a minute field on the left meets a second field', UV, MEET,
     "return $a === $b || (isset($s[$a]) && $s[$a] === $b);", KINDS),
    ('check: only a second field on the left meets a minute field', UV, MEET,
     "return $a === $b || (isset($s[$b]) && $s[$b] === $a);", KINDS),
    ('check: a minute kind on the left meets any kind', UV, MEET,
     "return $a === $b || isset($s[$a]) || (isset($s[$b]) && $s[$b] === $a);", KINDS),
    ('check: a minute kind on the right meets any kind', UV, MEET,
     "return $a === $b || (isset($s[$a]) && $s[$a] === $b) || isset($s[$b]);", KINDS),
    ('check: any two kinds meet', UV, MEET, 'return true;', KINDS),
    ('check: two times no longer meet', UV, PAIRS,
     "    const MINUTE_KIND_TO_SECOND = ['dates with a time to the minute' => 'dates with a time to the second'];", KINDS),
    ('check: two datetimes no longer meet', UV, PAIRS,
     "    const MINUTE_KIND_TO_SECOND = ['times to the minute' => 'times to the second'];", KINDS),
    ('check: a time to the minute meets minutes and seconds', UV, PAIRS,
     "    const MINUTE_KIND_TO_SECOND = ['dates with a time to the minute' => 'dates with a time to the second',\n"
     "                                   'times to the minute' => 'minutes and seconds'];", KINDS),
    ('check: a date meets a datetime to the second', UV, PAIRS,
     "    const MINUTE_KIND_TO_SECOND = ['dates with a time to the minute' => 'dates with a time to the second',\n"
     "                                   'times to the minute' => 'times to the second', 'dates' => 'dates with a time to the second'];", KINDS),
]


def run(suite, cwd):
    """The suite's exit code and the tail of its output; 1 when it ran past TIMEOUT."""
    cmd = [NODE, suite] if suite.endswith('.cjs') else [PHP, suite]
    try:
        r = subprocess.run(cmd, cwd=cwd, capture_output=True, text=True, encoding='utf-8', errors='replace',
                           timeout=TIMEOUT)
    except subprocess.TimeoutExpired:
        return 1, f'ran past {TIMEOUT} s'
    return r.returncode, r.stdout[-2000:] + r.stderr[-2000:]


def parses(path):
    cmd = [NODE, '--check', str(path)] if path.suffix == '.js' else [PHP, '-l', str(path)]
    return subprocess.run(cmd, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL).returncode == 0


def main():
    survived = []
    with tempfile.TemporaryDirectory(prefix='uv-minute-read-mutations-') as directory:
        copy = Path(directory)
        for folder in ['php', 'js', 'tests', 'data', 'docs', 'site', 'pages']:
            shutil.copytree(ROOT / folder, copy / folder)
        for filename in [UV, 'config.json', 'README.md', 'CHANGELOG.md']:
            shutil.copy2(ROOT / filename, copy / filename)
        # in the copy, so a suite the copy alone breaks stops the run
        for suite in sorted({m[-1] for m in MUTATIONS}):
            code, out = run(suite, copy)
            if code != 0:
                sys.exit(f'{suite} fails in the copy before any mutation:\n{out}')
        for name, filename, original, replacement, suite in MUTATIONS:
            path = copy / filename
            source = path.read_text(encoding='utf-8')
            if source.count(original) != 1:
                sys.exit(f'{name}: the anchor must occur once in {filename}, found {source.count(original)}')
            path.write_text(source.replace(original, replacement), encoding='utf-8', newline='')
            # A mutant that does not parse is killed for the wrong reason.
            if not parses(path):
                path.write_text(source, encoding='utf-8', newline='')
                sys.exit(f'{name}: the mutant does not parse')
            code, _ = run(suite, copy)
            path.write_text(source, encoding='utf-8', newline='')
            if code == 0:
                survived.append(name)
                print(f'SURVIVED: {name} ({suite})', flush=True)
            else:
                print(f'killed: {name}', flush=True)
    if survived:
        sys.exit(f'minute_read_mutations: {len(survived)} of {len(MUTATIONS)} mutations survived')
    print(f'minute_read_mutations: {len(MUTATIONS)} mutations, every one killed')


if __name__ == '__main__':
    main()
