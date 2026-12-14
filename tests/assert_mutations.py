#!/usr/bin/env python3
"""Mutations the tests of @UVASSERT's answers must kill, applied only to a copy.

A comparison of a field a person may not read with a field of another form or entry
that they may know or change gives them no answer, on the page and over events: the
answer let them work the hidden value out, one saved guess after another (ASSERT-1:
Logic::fold's $controlled, UniversalValidator::knownFields, TemporalRules::compile's
$mixed). A save checks only the rules with a field on the saved form and those that
read one (ASSERT-5). Each mutation breaks one of these, and the named suite must then
fail. A mutation it survives is a hole in the tests. The anchors are exact text and
must occur once.

Usage: PHP_BIN=php NODE_BIN=node python tests/assert_mutations.py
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
LOGIC = 'php/Logic.php'
UV = 'UniversalValidator.php'
TEMPORAL = 'php/TemporalRules.php'
INTEGRATION = 'php/TemporalIntegration.php'
ORACLE = 'tests/rights_assert_oracle_php.php'
FINDINGS = 'tests/rights_assert_findings_php.php'
PAIR = "if (!isset($controlled[$g]) || $controlled[$g] === ($controlled[$f] ?? null)) continue;"
MIXES = 'if($other!==$entry&&$known)$mixed=true;'
KNOWN = '!$hidden||$anyone===true||isset($anyone[(string)$form])'

# (name, file, original, replacement, suite)
MUTATIONS = [
    ('page: two other forms compared from the saved values', LOGIC, 'if ($controlled && $live === 0) {', 'if (false) {', ORACLE),
    ('page: two fields of one other form give no answer', LOGIC, PAIR, 'if (!isset($controlled[$g]) || $f === $g) continue;', ORACLE),
    ('page: the rule is not marked as left to the save', LOGIC,
     "$controlled[$g] === ($controlled[$f] ?? null)) continue;\n                            $frozen = true;",
     "$controlled[$g] === ($controlled[$f] ?? null)) continue;", ORACLE),
    ('page: on a survey nobody may know another field', UV, "$rights = $context === 'form' ? $this->userFormRights($pid) : null;",
     "$rights = $context === 'form' ? $this->userFormRights($pid) : true;", ORACLE),
    ('rights that cannot be read count as no knowledge', UV, 'if ($rights === null) return true;', 'if ($rights === null) return [];', ORACLE),
    ('page: a form the rights do not name counts as hidden', UV, "isset($disclosable[$f]) || self::formsNotNamed($rights, [$form])",
     "isset($disclosable[$f]) || $rights === null", ORACLE),
    ('page: a field the person may read is not known to them', UV, "isset($disclosable[$f]) || self::formsNotNamed($rights, [$form])", 'self::formsNotNamed($rights, [$form])', ORACLE),
    ('events: entries compared from the saved values', TEMPORAL, MIXES, ';', ORACLE),
    ('events: on a survey the other entry counts as hidden', TEMPORAL, KNOWN, '!$hidden||isset($anyone[(string)$form])', ORACLE),
    ('events: a form the rights do not name counts as hidden', TEMPORAL, KNOWN, '!$hidden||$anyone===true', ORACLE),
    ('events: one entry against a fixed value gives no answer on a survey', TEMPORAL, MIXES, 'if($known)$mixed=true;', ORACLE),
    ('events: the answer is sent all the same', TEMPORAL, "if($live||$mixed)$problems=['unauthorized'];", "if($live)$problems=['unauthorized'];", ORACLE),
    ('events: an event reference is not counted as read', TEMPORAL,
     "{$form=$shape->field($op[1])['form']??null;$reads($form,array_slice($op,3),$protected($form));}", '{}', ORACLE),
    ('events: a named reference is not counted as read', TEMPORAL, "$reads($form,array_diff_key($b,['field'=>1,'code'=>1]),$protected($form));", ';', ORACLE),
    ('events: the field a match looks for is not counted as read', TEMPORAL, '$reads($mf,[],$protected($mf));', '', ORACLE),
    ('events: the start of an elapsed time is not counted as read', TEMPORAL, "$reads($ff,array_slice($p['ast'][2],3),$protected($ff));", ';', ORACLE),
    ('events: what one comparison read counts for the next', TEMPORAL, "$read=[];try{return Logic::mapOperands($ast,$operand);}",
     'try{return Logic::mapOperands($ast,$operand);}', ORACLE),
    ('events: a survey is treated as a person with rights', INTEGRATION, "'anyone'=>self::formsNotNamed($rights,array_keys(array_column($dd,null,'form_name')))", "'anyone'=>[]", ORACLE),
    ('audit: a rule with no field on the saved form is checked', UV, "$onForm)) continue;\n                // 'page': where", "$onForm)) {}\n                // 'page': where", FINDINGS),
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
    with tempfile.TemporaryDirectory(prefix='uv-assert-mutations-') as directory:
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
        sys.exit(f'assert_mutations: {len(survived)} of {len(MUTATIONS)} mutations survived')
    print(f'assert_mutations: {len(MUTATIONS)} mutations, every one killed')


if __name__ == '__main__':
    main()
