#!/usr/bin/env python3
"""Mutations the tests of compared dates and times must kill, applied only to a copy.

A condition compares two dates, with a time or without, at the part both hold, and
two times alone likewise: a date and a datetime by the day, 14:21 and 14:21:18 by the
minute. "by" and a unit after the comparison names a coarser part ([a]>=[b] by day).
That is Logic::sharedWhenLength, its twin QRID_whenSharedLength, and the same answer
from a whole collection (CollectionIndex) and from typed references (TemporalLogic).
The configuration check lets two dates or two times meet and refuses every other pair
of kinds, and a unit one side does not hold (UniversalValidator::conditionKindsMeet,
conditionUnitProblem). Each mutation breaks one of those guarantees, and the named
suite must then fail. A mutation it survives is a hole in the tests. The anchors are
exact text and must occur once.

Two guards only save work, so leaving one out is no mutation here: WHEN_RE's "D" (no
form with a line break after it has the length of another form) and the early return for
two values of one length without a unit.

Usage: PHP_BIN=php NODE_BIN=node python tests/date_unit_mutations.py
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

TEMPORAL = 'php/TemporalLogic.php'
TEMPORAL_PHP = 'tests/temporal_logic_php.php'
TEMPORAL_JS = 'tests/temporal_logic_js.cjs'

PHP_RE = "const WHEN_RE = '/^(?:[0-9]{4}-[0-9]{2}-[0-9]{2}(?: [0-9]{2}:[0-9]{2}(?::[0-9]{2})?)?|[0-9]{2}:[0-9]{2}(?::[0-9]{2})?)$/D';"
JS_RE = 'var QRID_WHEN_DATE_RE = /^(?:[0-9]{4}-[0-9]{2}-[0-9]{2}(?: [0-9]{2}:[0-9]{2}(?::[0-9]{2})?)?|[0-9]{2}:[0-9]{2}(?::[0-9]{2})?)$/;'
PHP_LENGTHS = "const WHEN_LENGTHS = [5 => 'time', 8 => 'time', 10 => 'date', 16 => 'date', 19 => 'date'];"
JS_LENGTHS = 'var QRID_WHEN_DATE_LENGTHS = { 5: "time", 8: "time", 10: "date", 16: "date", 19: "date" };'
PHP_PAIR = 'if ($family === null || $family !== self::whenFamily($b)) return null;'
JS_PAIR = 'if(family === null || family !== QRID_whenFamily(b)) return null;'
PHP_MIN = 'return min($la, $lb, $named);'
JS_MIN = 'return Math.min(a.length, b.length, named === undefined ? a.length : named);'
PHP_CUT = '            $a = substr($a, 0, $k);\n            $b = substr($b, 0, $k);\n'
JS_CUT = 'if(shared !== null){ a = a.slice(0, shared); b = b.slice(0, shared); }'
MEET = 'return $a === $b || (isset($k[$a], $k[$b]) && $k[$a][0] === $k[$b][0]);'
SIDE_LIT = "if ($op[0] === 'lit') return [\"'\" . $op[1] . \"'\", self::literalKindOf($op[1])];"
BOUND = "if (isset($b['elapsedFrom']) || !in_array($b['aggregate'] ?? 'any', ['any', 'all'], true)) return [$name, $none];"

# (name, file, original, replacement, suite)
MUTATIONS = [
    # ---- the server's reading (Logic::sharedWhenLength, compare, the grammar) ----
    ('server: values are compared as stored', LOGIC, '$k = self::sharedWhenLength($a, $b, $unit);', '$k = null;', WHEN_PHP),
    ('server: the unit named is not read', LOGIC, '$k = self::sharedWhenLength($a, $b, $unit);',
     '$k = self::sharedWhenLength($a, $b);', WHEN_PHP),
    ('server: evaluate drops the unit', LOGIC, '                    $ast[4] ?? null\n', '                    null\n', WHEN_PHP),
    ('server: only the left value is cut', LOGIC, PHP_CUT, '            $a = substr($a, 0, $k);\n', WHEN_PHP),
    ('server: only the right value is cut', LOGIC, PHP_CUT, '            $b = substr($b, 0, $k);\n', WHEN_PHP),
    ('server: a date and a time alone are cut to one length', LOGIC, PHP_PAIR, 'if ($family === null) return null;', WHEN_PHP),
    ('server: two values of one length ignore the unit', LOGIC, 'if ($unit === null && $la === $lb) return null;',
     'if ($la === $lb) return null;', WHEN_PHP),
    ('server: the right value may be the shorter one', LOGIC, PHP_MIN, 'return min($la, $named);', WHEN_PHP),
    ('server: the left value may be the shorter one', LOGIC, PHP_MIN, 'return min($lb, $named);', WHEN_PHP),
    ('server: a unit finer than a side is taken', LOGIC, PHP_MIN, 'return $unit === null ? min($la, $lb) : $named;', WHEN_PHP),
    ('server: any date separator', LOGIC, PHP_RE, PHP_RE.replace('[0-9]{4}-[0-9]{2}-', '[0-9]{4}.[0-9]{2}.'), WHEN_PHP),
    ('server: any separator before the time', LOGIC, PHP_RE, PHP_RE.replace('(?: [0-9]', '(?:.[0-9]'), WHEN_PHP),
    ('server: letters for seconds', LOGIC, PHP_RE, PHP_RE.replace('(?::[0-9]{2})?)$', '(?::..)?)$'), WHEN_PHP),
    ('server: an hour alone keeps its minutes', LOGIC, "'hour' => ['date' => 13, 'time' => 2]", "'hour' => ['date' => 13, 'time' => 5]", WHEN_PHP),
    ('server: a minute alone keeps its seconds', LOGIC, "'minute' => ['date' => 16, 'time' => 5]", "'minute' => ['date' => 16, 'time' => 8]", WHEN_PHP),
    ('server: a unit in capitals is not known', LOGIC, "isset(self::WHEN_UNITS[self::lower($m[1])])", 'isset(self::WHEN_UNITS[$m[1]])', WHEN_PHP),
    ('server: a unit may be the start of a word', LOGIC, "'/^ +([A-Za-z]+)(?![A-Za-z0-9_])/'", "'/^ +([A-Za-z]+)/'", WHEN_PHP),
    ('server: a unit after arithmetic is dropped', LOGIC,
     "        if ($lhs['node'][0] === 'arith' || $rhs['node'][0] === 'arith') {\n            return ['error' => 'has \"by '",
     "        if (false) {\n            return ['error' => 'has \"by '", WHEN_PHP),
    ('server: the key of a condition leaves the unit out', LOGIC, "return ['cmp', $mirror[$n[1]], $n[3], $n[2]] + $n;",
     "return ['cmp', $mirror[$n[1]], $n[3], $n[2]];", WHEN_PHP),
    ('server: a rebuilt condition loses the unit', LOGIC, '            return $ast;   // the unit it names ("by day") stays with it\n',
     '            unset($ast[4]); return $ast;\n', WHEN_PHP),
    ('server: "=" by a unit counts as one value', LOGIC, "$ast[1] !== '=' || isset($ast[4])) return $out;", "$ast[1] !== '=') return $out;", WHEN_PHP),
    ('server: two times of one day exclude each other', LOGIC, '        if ($k !== null) return strncmp($a, $b, $k) !== 0;\n', '', WHEN_PHP),
    ('server: two seconds of one minute exclude each other', LOGIC, "self::whenFamily($a) === 'time' ? 'minute' : 'day'", "'day'", WHEN_PHP),
    # ---- typed references, sets of entries (TemporalLogic) ----
    ('references: the unit is dropped', TEMPORAL, '$blank,$case,$charge,$mixed,$ast[4]??null);', '$blank,$case,$charge,$mixed);', TEMPORAL_PHP),
    ('references: a date against a datetime is unknown', TEMPORAL, "!isset($a['date'],$b['date']))return null;",
     "!isset($a['date'],$b['date'])||$a['date']!==$b['date'])return null;", TEMPORAL_PHP),
    ('references: two typed dates ignore the unit', TEMPORAL, "['lit',$b['value']],$unit]", "['lit',$b['value']]]", TEMPORAL_PHP),
    ('references: a time to the minute gets 00 seconds', TEMPORAL, "$op[1]==='datetime'?substr($r['value'],0,16):$r['value']", "$r['value']", TEMPORAL_PHP),
    ('references: a set ignores the unit', TEMPORAL, '$left?$b:$v,$blank,$case,$charge,$mixed,$unit);if', '$left?$b:$v,$blank,$case,$charge,$mixed);if', TEMPORAL_PHP),
    ('references: the index is not told the unit', TEMPORAL, '$x,$blank,$case,$mixed,$unit);', '$x,$blank,$case,$mixed);', INDEX),
    ('references: the entry left out ignores the unit', TEMPORAL, '$blank,$case,$charge,$mixed,$unit))$held--;', '$blank,$case,$charge,$mixed))$held--;', INDEX),
    # ---- the same from a whole collection (CollectionIndex) ----
    ('index: a form is compared whole', CI, 'Logic::sharedWhenLength($list[0], $t, $unit);', 'null;', INDEX),
    ('index: the unit is not read', CI, 'Logic::sharedWhenLength($list[0], $t, $unit);', 'Logic::sharedWhenLength($list[0], $t);', INDEX),
    ('index: "exact" counts only the same text', CI, "Logic::whenFamily($t) === null ? ($this->exact[$t] ?? 0) : $this->whenCount('=', $t, $unit)",
     '$this->exact[$t] ?? 0', INDEX),
    ('index: the dates are left out against a number or a blank', CI, "$apart(array_sum(array_map('count', $this->whens)), $kind === 'blank')", '0', INDEX),
    ('index: the dates are not sorted', CI, 'sort($this->whens[$length], SORT_STRING);', ';', INDEX),
    # ---- the page's reading (QRID_whenSharedLength, QRID_whenCompare, the grammar) ----
    ('page: values are compared as stored', ENGINE, 'var shared = QRID_whenSharedLength(a, b, unit);', 'var shared = null;', WHEN_JS),
    ('page: the unit named is not read', ENGINE, 'var shared = QRID_whenSharedLength(a, b, unit);', 'var shared = QRID_whenSharedLength(a, b);', WHEN_JS),
    ('page: evaluate drops the unit', ENGINE, '        blank, caseSensitive, mixed, ast[4]);\n', '        blank, caseSensitive, mixed);\n', WHEN_JS),
    ('page: only the left value is cut', ENGINE, JS_CUT, 'if(shared !== null){ a = a.slice(0, shared); }', WHEN_JS),
    ('page: only the right value is cut', ENGINE, JS_CUT, 'if(shared !== null){ b = b.slice(0, shared); }', WHEN_JS),
    ('page: a date and a time alone are cut to one length', ENGINE, JS_PAIR, 'if(family === null) return null;', WHEN_JS),
    ('page: two values of one length ignore the unit', ENGINE, 'if(!unit && a.length === b.length) return null;', 'if(a.length === b.length) return null;', WHEN_JS),
    ('page: a unit finer than a side is taken', ENGINE, JS_MIN, 'return named === undefined ? Math.min(a.length, b.length) : named;', WHEN_JS),
    ('page: any date separator', ENGINE, JS_RE, JS_RE.replace('[0-9]{4}-[0-9]{2}-', '[0-9]{4}.[0-9]{2}.'), WHEN_JS),
    ('page: any separator before the time', ENGINE, JS_RE, JS_RE.replace('(?: [0-9]', '(?:.[0-9]'), WHEN_JS),
    ('page: letters for seconds', ENGINE, JS_RE, JS_RE.replace('(?::[0-9]{2})?)$', '(?::..)?)$'), WHEN_JS),
    ('page: an hour alone keeps its minutes', ENGINE, '{ date: 13, time: 2 }', '{ date: 13, time: 5 }', WHEN_JS),
    ('page: a minute alone keeps its seconds', ENGINE, '{ date: 16, time: 5 }', '{ date: 16, time: 8 }', WHEN_JS),
    ('page: a unit in capitals is not known', ENGINE, 'QRID_WHEN_UNITS[um[1].toLowerCase()]', 'QRID_WHEN_UNITS[um[1]]', WHEN_JS),
    ('page: a unit may be the start of a word', ENGINE, '/^ +([A-Za-z]+)(?![A-Za-z0-9_])/', '/^ +([A-Za-z]+)/', WHEN_JS),
    ('page: a unit after arithmetic is dropped', ENGINE,
     '  if(lhs.node[0] === "arith" || rhs.node[0] === "arith"){\n    return { error: \'has "by ', '  if(false){\n    return { error: \'has "by ', WHEN_JS),
    ('page: fields in another display format are compared as stored', ENGINE, 'var shared = QRID_whenSharedLength(a, b, unit);', 'var shared = null;', DOM_JS),
    ('page references: the unit is dropped', ENGINE, 'QRID_temporalValue(ast[3],read,false,ordered),blank,cs,mixed,ast[4]);', 'QRID_temporalValue(ast[3],read,false,ordered),blank,cs,mixed);', TEMPORAL_JS),
    ('page references: a date against a datetime is unknown', ENGINE, 'if(!a.date||!b.date)return null;', 'if(!a.date||a.date!==b.date)return null;', TEMPORAL_JS),
    ('page references: two typed dates ignore the unit', ENGINE, 'QRID_whenCompare(op,a.value,b.value,blank,cs,mixed,unit)', 'QRID_whenCompare(op,a.value,b.value,blank,cs,mixed)', TEMPORAL_JS),
    ('page references: a time to the minute gets 00 seconds', ENGINE, "if(dt!==null&&op[1]==='datetime')dt.value=dt.value.slice(0,16);", '', TEMPORAL_JS),
    ('page references: a set ignores the unit', ENGINE, 'left?b:set.values[i],blank,cs,mixed,unit);', 'left?b:set.values[i],blank,cs,mixed);', TEMPORAL_JS),
    # ---- the configuration check (conditionKindsMeet, conditionUnitProblem, operandKind) ----
    ('check: only one kind meets itself', UV, MEET, 'return $a === $b;', KINDS),
    ('check: a date meets a time alone', UV, MEET, 'return $a === $b || isset($k[$a], $k[$b]);', KINDS),
    ('check: any two kinds meet', UV, MEET, 'return true;', KINDS),
    ('check: minutes and seconds count as a time', UV, "        'times to the second' => ['time', 'second'],\n",
     "        'times to the second' => ['time', 'second'], 'minutes and seconds' => ['time', 'minute'],\n", KINDS),
    ('check: a date holds its minutes', UV, "'dates' => ['date', 'day']", "'dates' => ['date', 'minute']", KINDS),
    ('check: a time to the minute holds its seconds', UV, "'dates with a time to the minute' => ['date', 'minute']", "'dates with a time to the minute' => ['date', 'second']", KINDS),
    ('check: the unit is not checked', UV, "return self::conditionUnitProblem($unit, $sides, '\"' . $key . '\"');", 'return null;', KINDS),
    ('check: a unit hides a mismatch of kinds', UV, '            unset($n[4]);\n', '', KINDS),
    ('check: a side that holds no date takes a unit', UV, 'if (!isset(self::WHEN_KINDS[$kind])) {\n                return $label',
     'if (!isset(self::WHEN_KINDS[$kind])) {\n                continue;\n                return $label', KINDS),
    ('check: a time takes a day', UV, 'function ($u) use ($family) { return isset(Logic::WHEN_UNITS[$u][$family]); }', 'function ($u) { return true; }', KINDS),
    ('check: only the last side must hold the unit', UV, 'if ($lacks === null && !in_array($unit, $has, true)) $lacks =', 'if ($name !== $sides[0][0] && !in_array($unit, $has, true)) $lacks =', KINDS),
    ('check: the units offered are those of one side', UV, '$both = array_intersect($both, $has);', '$both = $has;', KINDS),
    ('check: a literal holds no date', UV, SIDE_LIT, SIDE_LIT.replace('self::literalKindOf($op[1])', "'no date or time'"), KINDS),
    ('check: a count takes a unit', UV, BOUND, '', KINDS),
    ('check: a checkbox box takes a unit', UV, "if ($op[2] !== null) return ['\"[' . $f . '(' . $op[2] . ')]\"', $none];", '', KINDS),
    ('check: a plain text field is not named for repair', UV, '$bare = \' If "[\' . $f . \']" holds a date or a time, give it that validation.\';', ';', KINDS),
    ('check: a number field is named for repair', UV, "($dd[$f]['field_type'] ?? '') !== 'text' || $mark($f) !== null) continue;", "($dd[$f]['field_type'] ?? '') !== 'text') continue;", KINDS),
    # ---- what each unit keeps, and the forms known ----
    ('server: a date by the year keeps 7 characters', LOGIC, "'year' => ['date' => 4", "'year' => ['date' => 7", WHEN_PHP),
    ('server: a date by the month keeps 10 characters', LOGIC, "'month' => ['date' => 7", "'month' => ['date' => 10", WHEN_PHP),
    ('server: a date by the day keeps 13 characters', LOGIC, "'day' => ['date' => 10", "'day' => ['date' => 13", WHEN_PHP),
    ('server: a date by the hour keeps 16 characters', LOGIC, "'hour' => ['date' => 13", "'hour' => ['date' => 16", WHEN_PHP),
    ('server: a date by the minute keeps 19 characters', LOGIC, "'minute' => ['date' => 16", "'minute' => ['date' => 19", WHEN_PHP),
    ('server: a date by the second keeps 16 characters', LOGIC, "'second' => ['date' => 19", "'second' => ['date' => 16", WHEN_PHP),
    ('server: the form of 5 characters is not known', LOGIC, PHP_LENGTHS, PHP_LENGTHS.replace("5 => 'time', ", ''), WHEN_PHP),
    ('server: the form of 8 characters is not known', LOGIC, PHP_LENGTHS, PHP_LENGTHS.replace("8 => 'time', ", ''), WHEN_PHP),
    ('server: the form of 10 characters is not known', LOGIC, PHP_LENGTHS, PHP_LENGTHS.replace("10 => 'date', ", ''), WHEN_PHP),
    ('server: the form of 16 characters is not known', LOGIC, PHP_LENGTHS, PHP_LENGTHS.replace("16 => 'date', ", ''), WHEN_PHP),
    ('server: the form of 19 characters is not known', LOGIC, PHP_LENGTHS, PHP_LENGTHS.replace(", 19 => 'date'", ''), WHEN_PHP),
    ('page: a date by the year keeps 7 characters', ENGINE, 'QRID_WHEN_UNITS.year = { date: 4', 'QRID_WHEN_UNITS.year = { date: 7', WHEN_JS),
    ('page: a date by the month keeps 10 characters', ENGINE, 'QRID_WHEN_UNITS.month = { date: 7', 'QRID_WHEN_UNITS.month = { date: 10', WHEN_JS),
    ('page: a date by the day keeps 13 characters', ENGINE, 'QRID_WHEN_UNITS.day = { date: 10', 'QRID_WHEN_UNITS.day = { date: 13', WHEN_JS),
    ('page: a date by the hour keeps 16 characters', ENGINE, 'QRID_WHEN_UNITS.hour = { date: 13', 'QRID_WHEN_UNITS.hour = { date: 16', WHEN_JS),
    ('page: a date by the minute keeps 19 characters', ENGINE, 'QRID_WHEN_UNITS.minute = { date: 16', 'QRID_WHEN_UNITS.minute = { date: 19', WHEN_JS),
    ('page: a date by the second keeps 16 characters', ENGINE, 'QRID_WHEN_UNITS.second = { date: 19', 'QRID_WHEN_UNITS.second = { date: 16', WHEN_JS),
    ('page: the form of 5 characters is not known', ENGINE, JS_LENGTHS, JS_LENGTHS.replace('5: "time", ', ''), WHEN_JS),
    ('page: the form of 8 characters is not known', ENGINE, JS_LENGTHS, JS_LENGTHS.replace('8: "time", ', ''), WHEN_JS),
    ('page: the form of 10 characters is not known', ENGINE, JS_LENGTHS, JS_LENGTHS.replace('10: "date", ', ''), WHEN_JS),
    ('page: the form of 16 characters is not known', ENGINE, JS_LENGTHS, JS_LENGTHS.replace('16: "date", ', ''), WHEN_JS),
    ('page: the form of 19 characters is not known', ENGINE, JS_LENGTHS, JS_LENGTHS.replace(', 19: "date"', ''), WHEN_JS),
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
    with tempfile.TemporaryDirectory(prefix='uv-date-unit-mutations-') as directory:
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
        sys.exit(f'date_unit_mutations: {len(survived)} of {len(MUTATIONS)} mutations survived')
    print(f'date_unit_mutations: {len(MUTATIONS)} mutations, every one killed')


if __name__ == '__main__':
    main()
