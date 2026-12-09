#!/usr/bin/env python3
"""Mutations the hostile and random tests of @UVUNIQUE and @UVEXISTS must kill, applied only to a copy.

Each mutation breaks one guarantee tests/lookup_edge_php.php claims to hold: a setting written
as null refused (LKE-4, and LKE-6 in ten other tags' parsers, whose grammar suites
tests/annotation_php.php and tests/choices_php.php must kill those), a "with"
naming the record ID field refused (LKE-5), and the lookups'
comparison as its random walk checks it against an oracle (a saved Missing Data Code is no
duplicate, the record being checked is left out, the
Data Access Group of a "dag" rule, a blank "with" part matches only a blank, a full "max",
the endpoints' limit of 1024 bytes). The suite runs with a short walk here. A mutation it
survives is a hole in the tests. The anchors are exact text and must occur once.

Usage: PHP_BIN=php python tests/lookup_edge_mutations.py [--shard I/N]

--shard I/N runs every Nth mutation from the Ith (1-based), so two copies can share the work.
"""
import os
from pathlib import Path
import shutil
import subprocess
import sys
import tempfile

ROOT = Path(__file__).resolve().parent.parent
PHP = os.environ.get('PHP_BIN', 'php')
TIMEOUT = 600
UV = 'UniversalValidator.php'
AR = 'php/AnnotationRules.php'
LL = 'php/LiveLookups.php'
EDGE = 'tests/lookup_edge_php.php'
ANNOTATION = 'tests/annotation_php.php'
CHOICES = 'tests/choices_php.php'
# A walk long enough to meet every mutation below, short enough to run 33 times.
EDGE_ARGS = ['--seeds=3', '--steps=80']

# (name, file, original, replacement, suite)
MUTATIONS = [
    # ---- LKE-4: a setting written as null ----
    ('@UVUNIQUE "scope":null read as left out', AR,
     "if (array_key_exists('scope', $cfg)) {\n            if (!is_string($cfg['scope'])) return ['error' => '\"scope\" must be a string.'];\n            $out['uniqueScope']",
     "if (isset($cfg['scope'])) {\n            if (!is_string($cfg['scope'])) return ['error' => '\"scope\" must be a string.'];\n            $out['uniqueScope']", EDGE),
    ('@UVUNIQUE "when":null read as left out', AR,
     "foreach (['when', 'message', 'blockSave'] as $k) {\n            if (array_key_exists($k, $cfg)) {",
     "foreach (['when', 'message', 'blockSave'] as $k) {\n            if (isset($cfg[$k])) {", EDGE),
    ('@UVEXISTS "project":null read as left out', AR,
     "if (array_key_exists('project', $cfg)) {", "if (isset($cfg['project'])) {", EDGE),
    ('@UVEXISTS "when":null read as left out', AR,
     "foreach (['when', 'message', 'blockSave', 'whereMessage'] as $k) {\n            if (array_key_exists($k, $cfg)) {",
     "foreach (['when', 'message', 'blockSave', 'whereMessage'] as $k) {\n            if (isset($cfg[$k])) {", EDGE),
    ('"references":null passes', AR,
     "if (array_key_exists('references', $frag) && $frag['references'] === null) {",
     "if (false && array_key_exists('references', $frag) && $frag['references'] === null) {", EDGE),
    # ---- LKE-6: the same in @UVCHOICES, @UVREQUIRED, @UVASSERT and @UVWINDOW ----
    ('@UVCHOICES "hide":null read as left out', AR,
     "            // A list written as null is refused, never read as left out (LKE-6).\n            if (!array_key_exists($k, $cfg)) continue;",
     "            // A list written as null is refused, never read as left out (LKE-6).\n            if (!isset($cfg[$k])) continue;", CHOICES),
    ('@UVCHOICES "when":null read as left out', AR,
     "            $out[$ruleKey] = $codes;\n        }\n        if (($e = self::takeTexts($cfg, $out)) !== null) return ['error' => $e];\n"
     "        foreach (['when', 'message', 'blockSave'] as $k) {\n            // null is refused, never read as left out (LKE-6).\n            if (array_key_exists($k, $cfg)) {",
     "            $out[$ruleKey] = $codes;\n        }\n        if (($e = self::takeTexts($cfg, $out)) !== null) return ['error' => $e];\n"
     "        foreach (['when', 'message', 'blockSave'] as $k) {\n            // null is refused, never read as left out (LKE-6).\n            if (isset($cfg[$k])) {", CHOICES),
    ('@UVREQUIRED "when":null read as left out', AR,
     "        $out = ['type' => 'required'];\n        if (($e = self::takeTexts($cfg, $out)) !== null) return ['error' => $e];\n"
     "        foreach ($strings as $k) {\n            // null is refused, never read as left out (LKE-6).\n            if (array_key_exists($k, $cfg)) {",
     "        $out = ['type' => 'required'];\n        if (($e = self::takeTexts($cfg, $out)) !== null) return ['error' => $e];\n"
     "        foreach ($strings as $k) {\n            // null is refused, never read as left out (LKE-6).\n            if (isset($cfg[$k])) {", ANNOTATION),
    ('@UVASSERT "when":null read as left out', AR,
     "        $out = ['type' => 'constraint'];\n        if (($e = self::takeTexts($cfg, $out)) !== null) return ['error' => $e];\n"
     "        foreach ($strings as $k) {\n            // null is refused, never read as left out (LKE-6).\n            if (array_key_exists($k, $cfg)) {",
     "        $out = ['type' => 'constraint'];\n        if (($e = self::takeTexts($cfg, $out)) !== null) return ['error' => $e];\n"
     "        foreach ($strings as $k) {\n            // null is refused, never read as left out (LKE-6).\n            if (isset($cfg[$k])) {", ANNOTATION),
    ('@UVWINDOW "when":null read as left out', AR,
     "$out['windowNotPast'] = $cfg['notPast'];\n        if (($e = self::takeTexts($cfg, $out)) !== null) return ['error' => $e];\n"
     "        foreach (['when', 'message', 'blockSave'] as $k) {\n            // null is refused, never read as left out (LKE-6).\n            if (array_key_exists($k, $cfg)) {",
     "$out['windowNotPast'] = $cfg['notPast'];\n        if (($e = self::takeTexts($cfg, $out)) !== null) return ['error' => $e];\n"
     "        foreach (['when', 'message', 'blockSave'] as $k) {\n            // null is refused, never read as left out (LKE-6).\n            if (isset($cfg[$k])) {", ANNOTATION),
    ('@UVRANGE "when":null read as left out', AR,
     "'when' => 'when', 'message' => 'message'] as $k => $key) {\n            // null is refused, never read as left out (LKE-6).\n            if (!array_key_exists($k, $cfg)) continue;",
     "'when' => 'when', 'message' => 'message'] as $k => $key) {\n            // null is refused, never read as left out (LKE-6).\n            if (!isset($cfg[$k])) continue;", ANNOTATION),
    ('@UVDELTA "when":null read as left out', AR,
     "'blockSave' => 'blockSave'] as $k => $key) {\n            // null is refused, never read as left out (LKE-6).\n            if (!array_key_exists($k, $cfg)) continue;",
     "'blockSave' => 'blockSave'] as $k => $key) {\n            // null is refused, never read as left out (LKE-6).\n            if (!isset($cfg[$k])) continue;", ANNOTATION),
    ('@UVWRITEONCE "message":null read as left out', AR,
     "            // null is refused, never read as left out (LKE-6).\n            if (array_key_exists('message', $cfg)) {",
     "            // null is refused, never read as left out (LKE-6).\n            if (isset($cfg['message'])) {", ANNOTATION),
    ('@UVJUSTIFY "message":null read as left out', AR,
     "        // null is refused, never read as left out (LKE-6).\n        if (array_key_exists('message', $cfg)) {",
     "        // null is refused, never read as left out (LKE-6).\n        if (isset($cfg['message'])) {", ANNOTATION),
    ('@UVCONFIRM "when":null read as left out', AR,
     "if (array_key_exists($k, $cfg) && !is_string($cfg[$k])) return ['error' => '\"' . $k . '\" must be a string.'];",
     "if (isset($cfg[$k]) && !is_string($cfg[$k])) return ['error' => '\"' . $k . '\" must be a string.'];", ANNOTATION),
    ('@UVALIDATE "blockSave":null read as left out', AR,
     "foreach (['type', 'algorithm', 'source', 'blockSave'] as $k) {\n            if (array_key_exists($k, $cfg)) {",
     "foreach (['type', 'algorithm', 'source', 'blockSave'] as $k) {\n            if (isset($cfg[$k])) {", ANNOTATION),
    ('@UVALIDATE "pattern":null read as left out', AR,
     "if (array_key_exists('pattern', $cfg)) {",
     "if (isset($cfg['pattern'])) {", ANNOTATION),
    ('@UVALIDATE "alternates":null read as left out', AR,
     "if (array_key_exists('alternates', $cfg)) {",
     "if (isset($cfg['alternates'])) {", ANNOTATION),
    ('@UVALIDATE "suggestFix":null read as left out', AR,
     "if (array_key_exists('suggestFix', $cfg)) {",
     "if (isset($cfg['suggestFix'])) {", ANNOTATION),
    ('@UVALIDATE "when":null read as left out', AR,
     "foreach (['strip', 'keepChars', 'when', 'note'] as $k) {\n            if (array_key_exists($k, $cfg)) {",
     "foreach (['strip', 'keepChars', 'when', 'note'] as $k) {\n            if (isset($cfg[$k])) {", ANNOTATION),
    ('@UVALIDATE "idLengths":null read as left out', AR,
     "if (array_key_exists('idLengths', $cfg)) {",
     "if (isset($cfg['idLengths'])) {", ANNOTATION),
    ('@UVALIDATE "idMinLen":null read as left out', AR,
     "foreach (['idMinLen', 'idMaxLen', 'expectedIds'] as $k) {\n            if (array_key_exists($k, $cfg)) {",
     "foreach (['idMinLen', 'idMaxLen', 'expectedIds'] as $k) {\n            if (isset($cfg[$k])) {", ANNOTATION),
    # ---- LKE-5: a "with" naming the record ID field ----
    ('"with" may name the record ID field', UV,
     "            if ($pk !== null && $w === $pk) {\n",
     "            if (false && $pk !== null && $w === $pk) {\n", EDGE),
    # ---- the comparison the walk checks against its oracle ----
    ('a saved Missing Data Code is a duplicate', UV,
     "if ($rv === '' || ($codes && self::isMissingCode($rv, $codes))) continue;", "if ($rv === '') continue;", EDGE),
    ('the record being checked is not left out', UV,
     "if ($excludeRecord !== null && $excludeRecord !== '' && (string) $rec === (string) $excludeRecord) continue;",
     "if (false) continue;", EDGE),
    ('a "dag" rule compares every group', UV,
     "if ($currentDag !== null && (string) $dag !== $currentDag) continue;", '', EDGE),
    ('a blank "with" part matches any value', UV,
     "                    if ($rv === $tv) continue;\n", "                    if ($rv === $tv || $tv === '') continue;\n", EDGE),
    ('a code is counted toward "max"', UV,
     "return !($codes && self::isMissingCode(Logic::lookupTrim($v), $codes));", 'return true;', EDGE),
    ('"max" is full one holder late', LL,
     "return ['used' => $held >= $max, 'record' => null];", "return ['used' => $held > $max, 'record' => null];", EDGE),
    ('a Missing Data Code typed is looked up as a value', LL,
     "if (self::isMissingCode(isset($values[$field]) ? $values[$field] : null, $this->missingDataCodes($project_id))) {",
     'if (false) {', EDGE),
    ('unique-check counts the limit in characters', LL,
     "if (strlen($v) > 1024) return ['error' => 'value too long'];\n                $values[strtolower($k)] = $v;\n            }\n\n"
     "            // A caller REDCap did not sign in meets the throttle before any\n            // work is done for it (UNQ-8)",
     "if (mb_strlen($v, 'UTF-8') > 1024) return ['error' => 'value too long'];\n                $values[strtolower($k)] = $v;\n            }\n\n"
     "            // A caller REDCap did not sign in meets the throttle before any\n            // work is done for it (UNQ-8)", EDGE),
    ('exists-check takes 1025 bytes', LL,
     "if (strlen($v) > 1024) return ['error' => 'value too long'];\n                $values[strtolower($k)] = $v;\n            }\n"
     "            // A caller REDCap did not sign in meets the throttle before any\n            // work is done for it, as in unique-check",
     "if (strlen($v) > 1025) return ['error' => 'value too long'];\n                $values[strtolower($k)] = $v;\n            }\n"
     "            // A caller REDCap did not sign in meets the throttle before any\n            // work is done for it, as in unique-check", EDGE),
]


def run(suite, cwd):
    """The suite's exit code, 1 when it ran past TIMEOUT."""
    cmd = [PHP, suite] + (EDGE_ARGS if suite == EDGE else [])
    try:
        r = subprocess.run(cmd, cwd=cwd, capture_output=True, text=True, encoding='utf-8', errors='replace',
                           timeout=TIMEOUT)
    except subprocess.TimeoutExpired:
        return 1, f'ran past {TIMEOUT} s'
    return r.returncode, r.stdout[-2000:] + r.stderr[-2000:]


def main():
    shard, of = 1, 1
    if len(sys.argv) == 3 and sys.argv[1] == '--shard':
        shard, of = (int(x) for x in sys.argv[2].split('/'))
    mine = [m for i, m in enumerate(MUTATIONS) if i % of == shard - 1]
    survived = []
    with tempfile.TemporaryDirectory(prefix='uv-lookup-edge-mutations-') as directory:
        copy = Path(directory)
        for folder in ['php', 'js', 'tests', 'data', 'docs', 'site']:
            shutil.copytree(ROOT / folder, copy / folder)
        for filename in [UV, 'config.json', 'README.md', 'CHANGELOG.md']:
            shutil.copy2(ROOT / filename, copy / filename)
        # in the copy, so a suite the copy alone breaks stops the run
        for suite in sorted({m[-1] for m in mine}):
            code, out = run(suite, copy)
            if code != 0:
                sys.exit(f'{suite} fails in the copy before any mutation:\n{out}')
        for name, filename, original, replacement, suite in mine:
            path = copy / filename
            source = path.read_text(encoding='utf-8')
            if source.count(original) != 1:
                sys.exit(f'{name}: the anchor must occur once in {filename}, found {source.count(original)}')
            path.write_text(source.replace(original, replacement), encoding='utf-8', newline='')
            # A mutant that does not parse is killed for the wrong reason.
            subprocess.run([PHP, '-l', str(path)], check=True, stdout=subprocess.DEVNULL)
            code, _ = run(suite, copy)
            path.write_text(source, encoding='utf-8', newline='')
            if code == 0:
                survived.append(name)
                print(f'SURVIVED: {name} ({suite})', flush=True)
            else:
                print(f'killed: {name}', flush=True)
    if survived:
        sys.exit(f'lookup_edge_mutations: {len(survived)} of {len(mine)} mutations survived')
    print(f'lookup_edge_mutations: {len(mine)} mutations, every one killed')


if __name__ == '__main__':
    main()
