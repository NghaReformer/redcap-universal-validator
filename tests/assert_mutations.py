#!/usr/bin/env python3
"""Mutations the tests of what an answer tells must kill, applied only to a copy.

Whether a rule on a field holds says what the field holds, so a person who may not read
the field gets no answer from the page, the live lookups or the note after a save
(ASSERT-2: Logic::fold, UniversalValidator::fieldReader and answerableFields,
TemporalRules::compile's $barred). Where an answer may be told, on a survey, a second
field the person may know or change would let them work the first one out, one saved guess
after another (ASSERT-1). A save checks only the rules with a field on the saved form and
those that read one (ASSERT-5). A Missing Data Code in another event gives no answer to
< > <= >= (ASSERT-6). Each mutation breaks one of these, and the named suite must then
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
LL = 'php/LiveLookups.php'
TEMPORAL = 'php/TemporalRules.php'
INTEGRATION = 'php/TemporalIntegration.php'
ENGINE = 'js/engine.js'
ORACLE = 'tests/rights_assert_oracle_php.php'
FINDINGS = 'tests/rights_assert_findings_php.php'
HIDDEN = 'tests/hidden_answers_php.php'
CODES = 'tests/missing_codes_events_php.php'
VALIDATE = 'tests/rights_validate_php.php'
EVENTS = 'tests/temporal_integration_php.php'
TOLD = "$of = isset($disclosable[$f]) ? '' : (isset($answerable[$f]) ? (string) $answerable[$f] : null);"
REFUSE = 'if ($of === null || ($told !== null && $of !== $told)) {'
ANSWERABLE = "if ($form !== '' && ($form === $instrument || isset($shared[$f]))) $out[$f] = $form;"
MIXES = 'if($live||count($read)>1)$barred=true;'
ORDERED = 'isset(Logic::ORDERED_OPS[$ast[1]])'
PAGE_ORDERED = 'var ordered=QRID_WHEN_ORDERED[ast[1]]===true;'

# (name, file, original, replacement, suite)
MUTATIONS = [
    ('page: the answer about a form the person may not open is told', LOGIC, TOLD, "$of = '';", HIDDEN),
    ('page: a field nobody may be told about counts as one that may', LOGIC, REFUSE, 'if ($told !== null && $of !== $told) {', HIDDEN),
    ('survey: fields of two other forms compared from the saved values', LOGIC, REFUSE, 'if ($of === null) {', ORACLE),
    ('page: the rule is not marked as left to the save', LOGIC,
     REFUSE + "\n                        $frozen = true;", REFUSE, HIDDEN),
    ('survey: every other form may be told about', UV, ANSWERABLE, "if ($form !== '') $out[$f] = $form;", HIDDEN),
    ('survey: an answer on another page of it may not be told about', UV, ANSWERABLE,
     "if ($form !== '' && isset($shared[$f])) $out[$f] = $form;", HIDDEN),
    ('survey: a shared field may not be told about', UV, ANSWERABLE, "if ($form !== '' && $form === $instrument) $out[$f] = $form;", HIDDEN),
    ('survey: whoever is signed in there reads as on a form', UV, "if ($context !== 'form') return function () { return false; };", '', VALIDATE),
    ('form: a shared field is not read for everybody', UV, "return isset($shared[$field]) || self::mayReadForm(", 'return self::mayReadForm(', HIDDEN),
    ('the note after a save tells the answer', UV,
     "if ($conditions && count(array_filter($conditions, $this->fieldReader($pid, 'form'))) < count($conditions)) return;", '', HIDDEN),
    ('the log names a shared field as one that keeps the rule silent', UV,
     "$read = array_filter($read, function ($f) use ($shared) { return !isset($shared[$f]); });", '', HIDDEN),
    ('the live lookup answers from a branch of an event the person may not read', LL,
     '$mayRead=$this->fieldReader($pid,$context);', '$mayRead=function(){return true;};', HIDDEN),
    ('events: the answer about a form the person may not open is told', TEMPORAL, 'if(!isset($answerable[$field]))$barred=true;', '', HIDDEN),
    ('events: one the page may be told about is refused all the same', TEMPORAL, 'if(!isset($answerable[$field]))$barred=true;', '$barred=true;', EVENTS),
    ('events: the survey is told of no field', INTEGRATION, "'answerable'=>$this->answerableFields($pid,$context,array_values($named),$instrument)", "'answerable'=>[]", EVENTS),
    ('events: two entries compared from the saved values', TEMPORAL, MIXES, 'if($live)$barred=true;', ORACLE),
    ('events: a typed value compared with a hidden one', TEMPORAL, MIXES, 'if(count($read)>1)$barred=true;', ORACLE),
    ('events: the answer is sent all the same', TEMPORAL, "if($barred)$problems=['unauthorized'];", '', HIDDEN),
    ('events: an event reference is not counted as read', TEMPORAL,
     "if($r['state']!=='ok'||empty($r['self']))$reads($op[1],array_slice($op,3));", '', ORACLE),
    ('events: a named reference is not counted as read', TEMPORAL, "$reads($b['field'],array_diff_key($b,['field'=>1,'code'=>1]));", '', ORACLE),
    ('events: the fields a match looks at may be hidden ones', TEMPORAL, "foreach(array_merge([$b['field']],array_keys($b['match']??[])) as $bf)", "foreach([$b['field']] as $bf)", ORACLE),
    ('events: the start of an elapsed time is not counted as read', TEMPORAL, "if($fr['state']!=='ok'||empty($fr['self']))$reads($ff,array_slice($p['ast'][2],3));", '', ORACLE),
    ('events: what one comparison read counts for the next', TEMPORAL, '$live=$denied=false;$read=[];', '$live=$denied=false;', ORACLE),
    ('audit: a rule with no field on the saved form is checked', UV, "$onForm)) continue;\n                // 'page': where", "$onForm)) {}\n                // 'page': where", FINDINGS),
    ('codes: one saved in another event is compared as text', TEMPORAL, ORDERED, 'false', CODES),
    ('codes: "=" and "<>" no longer read one', TEMPORAL, ORDERED, 'true', CODES),
    ('codes: a set read one way is reused for the other', TEMPORAL, ",$ordered?'ordered':'');", ",'');", CODES),
    ('codes, page: a live one is compared as text', ENGINE, PAGE_ORDERED, 'var ordered=false;', CODES),
    ('codes, page: "=" and "<>" no longer read a live one', ENGINE, PAGE_ORDERED, 'var ordered=true;', CODES),
    ('codes, page: a live date that holds one is unknown', ENGINE, 'QRID_temporalValue(op[3],read,true,ordered)', 'QRID_temporalValue(op[3],read,true)', CODES),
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
