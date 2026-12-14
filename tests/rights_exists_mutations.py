#!/usr/bin/env python3
"""Mutations of the fixes of the 2026-12-12 test of @UVEXISTS, applied only to a disposable copy.

Each one breaks one fix again. The named suite, or the named part of it, must then fail; a mutation
it survives is a hole in the tests. The anchors are exact text and must occur once.

Usage: PHP_BIN=php python tests/rights_exists_mutations.py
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
UV = 'UniversalValidator.php'
RET = 'php/ReturnedValues.php'
SCAN = 'php/ScanRuns.php'
SUITE = 'tests/rights_exists_php.php'
GROUP = (SUITE, 'the group of the record is not the group of the person')
LOCKS = (SUITE, 'locks')
MANY = (SUITE, 'a value many records hold')
IMPORT = (SUITE, 'an import brings a value and no copied values')
DOM = ('tests/exists_dom_js.cjs',)
DOM_RETURN = ('tests/exists_return_dom_js.cjs',)
WORKER = ('tests/scan_worker_php.php',)

# (name, file, original, replacement, suite and its arguments)
MUTATIONS = [
    # EXISTS-2
    ("the save judges as the record's group", 'php/LiveLookups.php',
     "        $user = $this->surveySave ? null : $this->currentUsername();\n        if ($user === null) return $group_id;\n",
     '        return $group_id;\n', GROUP),
    ("a person in no group is given the record's group", 'php/LiveLookups.php',
     'return $group === false ? $group_id : $group;', 'return $group ?: $group_id;', GROUP),
    # EXISTS-5
    ('the locks of forms are not read', RET,
     "$out['forms'][$r[0] . '|' . $r[1] . '|' . (int) (empty($r[2]) ? 1 : $r[2])] = true;", '', LOCKS),
    ('the instance of a lock is not looked at', RET,
     "(int) (empty($r[2]) ? 1 : $r[2])] = true;", '1] = true;', LOCKS),
    ('the lock of a whole record is not read', RET,
     "$out['events'][(string) $r[0]] = true;", ';', LOCKS),
    ('one value REDCap refuses keeps all others from being written', RET,
     'if (count($set) === 1) {', 'if (true) {', LOCKS),
    ('a locked form is not told in the log', RET,
     "foreach ($w['from'] as $ri => $rf) {", 'foreach ([] as $ri => $rf) {', LOCKS),
    # EXISTS-11
    ('no end to the records one lookup reads', UV,
     'if ($read >= self::EXISTS_CANDIDATES_MAX) {', 'if (false) {', MANY),
    ('every record that holds the value is confirmed before 2,000 are read', UV,
     '$value, $event, $accept, self::EXISTS_CANDIDATES_MAX);', '$value, $event, $accept);', MANY),
    # EXISTS-12
    ('the line for too many checks says nothing of the save', 'js/engine.js',
     '(throttled ? " You can save the form.', '(false ? " You can save the form.', DOM),
    ('a field the page cannot fill is named by its variable', 'js/engine.js',
     'return t === f ? "[" + f + "]"', 'return true ? "[" + f + "]"', DOM_RETURN),
    # EXISTS-8
    ('the scan compares no copied field', 'php/modes.json',
     '"noSurveySave": true, "scanCompare": true}', '"noSurveySave": true}', IMPORT),
    ('the scan does not say that the fields were read', SCAN,
     "['returns' => true, 'returnsHeld' => true]", "['returns' => true]", IMPORT),
    ("blank fields of another group's entry are reported", SCAN,
     'if ($group !== null && $group !== false && !in_array($group, $groups, true)) {', 'if (false) {', IMPORT),
    ('two rules share an answer whatever their "where"', SCAN,
     "$spec['where'] === null ? null : Logic::canonicalKey((string) $rule['existsWhere'], $spec['fold'])]);",
     'null]);', IMPORT),
    ('"scope":"dag" looks in every group', SCAN,
     '$hits = self::existsHitsIn($nodes, $spec, $scope, $group, $filtered);',
     "$hits = self::existsHitsIn($nodes, $spec, 'project', $group, $filtered);", IMPORT),
    ('entries that cannot be read are taken for none', SCAN,
     "$this->scanCopies[$ck][$k] = ($read === null || $field === '') ? false :", "$this->scanCopies[$ck][$k] = false ? false :", IMPORT),
    ('a value is given up on a list of the index nobody confirmed', SCAN,
     "if ($recs === null || count($read) + count($recs) > self::SCAN_COPIES_MAX) {", 'if ($recs === null) { $many[$k] = null; continue; } if (false) {', IMPORT),
    ('the index is asked for each value', SCAN,
     '$recs = $named[$k];', '$recs = null;', IMPORT),
    ('an index that is turned off names no record', SCAN,
     'if ($named === null) $read = null;', '', IMPORT),
    ('every record reads for itself', SCAN,
     "foreach ($reads as $read) $this->loadScanCopies(", "foreach ([] as $read) $this->loadScanCopies(", IMPORT),
    ('the worker reads nothing ahead', 'php/Scan/ScanWorker.php',
     "call_user_func($this->deps['prepare'], $data);", ';', WORKER),
]


def run(suite, cwd):
    cmd = [NODE if suite[0].endswith('.cjs') else PHP, *suite]
    return subprocess.run(cmd, cwd=cwd, capture_output=True, text=True, encoding='utf-8', errors='replace')


def main():
    for suite in sorted({m[-1] for m in MUTATIONS}):
        res = run(suite, ROOT)
        if res.returncode != 0:
            sys.exit(f'{suite} fails before any mutation:\n{res.stdout[-2000:]}{res.stderr[-2000:]}')
    survived = []
    with tempfile.TemporaryDirectory(prefix='uv-exists-mutations-') as directory:
        copy = Path(directory)
        for folder in ['php', 'js', 'tests', 'data']:
            shutil.copytree(ROOT / folder, copy / folder)
        for filename in [UV, 'config.json']:
            shutil.copy2(ROOT / filename, copy / filename)
        for name, filename, original, replacement, suite in MUTATIONS:
            path = copy / filename
            text = path.read_bytes().decode('utf-8')
            if text.count(original) != 1:
                sys.exit(f'{name}: the anchor occurs {text.count(original)} times in {filename}')
            path.write_bytes(text.replace(original, replacement).encode('utf-8'))
            killed = run(suite, copy).returncode != 0
            path.write_bytes(text.encode('utf-8'))
            print(('killed    ' if killed else 'SURVIVED  ') + name, flush=True)
            if not killed:
                survived.append(name)
    print(f'{len(MUTATIONS) - len(survived)} of {len(MUTATIONS)} mutations killed')
    sys.exit(1 if survived else 0)


if __name__ == '__main__':
    main()
