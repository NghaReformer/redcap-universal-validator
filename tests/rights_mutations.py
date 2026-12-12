#!/usr/bin/env python3
"""Mutations the tests of REDCap's rights must kill, applied only to a copy.

Each mutation breaks one part of how the module reads what a person may do: the two ways REDCap
writes a form level (0 to 3, and from 15.6 128 plus a level), a level it does not write granting
nothing, the read-only page, the export level per instrument, the Data Access Group of the record
a lookup is asked about, of the person asking and of every record an export gives, and the reason a
refusal gives. The anchors are exact text and must occur
once. A mutation the suite survives is a hole in the tests.

Usage: PHP_BIN=php python tests/rights_mutations.py [--shard I/N]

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
SP = 'php/ScanPageView.php'
LL = 'php/LiveLookups.php'
LEVELS = ('tests/form_rights_php.php', 'exists_table_php')
SCOPE = ('tests/unique_scope_php.php',)
SECURITY = ('tests/scan_security_php.php',)
CROSSFORM = ('tests/crossform_php.php',)
EXISTS = ('tests/exists_table_php.php',)
CROSS = ('tests/exists_cross_php.php',)
EDGE = ('tests/lookup_edge_php.php', '--seeds=3', '--steps=80')

# (name, file, original, replacement, suite and its arguments)
MUTATIONS = [
    # ---- the levels ----
    ('the levels of REDCap 15.6 are not read', SP,
     "if ($n < self::FORM_LEVEL_BITS || $n > 255) return null;", "return null;", LEVELS),
    ('a level below 128 is read as a new one', SP,
     "if ($n < self::FORM_LEVEL_BITS || $n > 255) return null;", "if ($n > 255) return null;", LEVELS),
    ('a level above 255 is read as a new one', SP,
     "if ($n < self::FORM_LEVEL_BITS || $n > 255) return null;", "if ($n < self::FORM_LEVEL_BITS) return null;", LEVELS),
    ('a level may end in a line break', SP, "'/^[12][0-9][0-9]\\z/'", "'/^[12][0-9][0-9]$/'", LEVELS),
    ('any type of value is read as a level', SP,
     "if (!is_string($level)) return null;", "if (!is_scalar($level)) return null; $level = (string) $level;", LEVELS),
    ('no access is read as a level not known', SP, "case 0: return 'none';", "case 0: return null;", LEVELS),
    ('read only may edit', SP, "case self::FORM_READ_ONLY: return 'read';", "case self::FORM_READ_ONLY: return 'edit';", LEVELS),
    ('view and edit may only read', SP, "case self::FORM_VIEW_EDIT: return 'edit';", "case self::FORM_VIEW_EDIT: return 'read';", LEVELS),
    ('both bits read as view and edit', SP, "switch ($n & (self::FORM_READ_ONLY | self::FORM_VIEW_EDIT)) {",
     "switch (($n & self::FORM_VIEW_EDIT) ?: ($n & self::FORM_READ_ONLY)) {", LEVELS),
    ('the old read only may edit', SP, "'2' => 'read', '3' => 'edit'];", "'2' => 'edit', '3' => 'edit'];", LEVELS),
    ('editing survey responses asks for no right', SP,
     "return $n === 3 || ($n >= self::FORM_LEVEL_BITS && ($n & self::FORM_EDIT_RESPONSES) !== 0);", "return true;", LEVELS),
    ('only the old level edits survey responses', SP,
     "return $n === 3 || ($n >= self::FORM_LEVEL_BITS && ($n & self::FORM_EDIT_RESPONSES) !== 0);", "return $n === 3;", LEVELS),
    ('a read-only form is not drawn read only', UV,
     "if (ScanPageView::formLevelReads($right) && !ScanPageView::formLevelEdits($right)) return true;", "", LEVELS),
    ('the read-only page knows the old level only', UV,
     "if (ScanPageView::formLevelReads($right) && !ScanPageView::formLevelEdits($right)) return true;",
     "if ((string) $right === '2') return true;", LEVELS),
    # ---- the export level per instrument ----
    ('the levels per instrument are not read', SP,
     "return $low !== null ? $low['level'] : self::projectExportLevel($rights);", "return self::projectExportLevel($rights);", SECURITY),
    ('an instrument with no export level is passed over', SP,
     "        foreach ($forms as $form => $_) {\n", "        foreach ($forms as $form => $_) {\n            if (!isset($levels[$form])) continue;\n", SECURITY),
    ('a level of an instrument that is gone counts', SP,
     "$forms = (!empty($rights['forms']) && is_array($rights['forms'])) ? $rights['forms'] : $levels;",
     "$forms = $levels + ((!empty($rights['forms']) && is_array($rights['forms'])) ? $rights['forms'] : []);", SECURITY),
    ('an export level not known is full', SP, "(string) $levels[$form] : '0';", "(string) $levels[$form] : '1';", SECURITY),
    ('the last level read is the level', SP,
     "if ($low === null || $order[$level] < $order[$low['level']]) $low =", "$low =", SECURITY),
    ('the highest level is the level', SP, "$order[$level] < $order[$low['level']]", "$order[$level] > $order[$low['level']]", SECURITY),
    ('the last instrument at the lowest level is named', SP, "$order[$level] < $order[$low['level']]", "$order[$level] <= $order[$low['level']]", SECURITY),
    ('an administrator is bound by a row of levels', SP, "if (self::lowestFormExport($rights) !== null) {", "if (false) {", SECURITY),
    ('an administrator is bound by an older level left', SP,
     "                $rights['data_export_tool'] = '1';\n            }\n", "            }\n", SECURITY),
    # ---- the group of the record asked about ----
    ('the record of another group is not refused', LL,
     "return !$saved['found'] || in_array((string) $group_id, $saved['groups'], true) ? '' : $other;", "return '';", SCOPE),
    ('the table is not asked for the group', LL, "if ($saved !== null) return !$saved['found']", "if (false) return !$saved['found']", SCOPE),
    ('a record in no group is taken for one not saved', LL, "return !$saved['found'] || in_array(", "return !$saved['groups'] || in_array(", SCOPE),
    ('a record not saved yet is refused', LL, "return !$saved['found'] || in_array(", "return in_array(", SCOPE),
    ('the last group row decides', UV, "return ['found' => (bool) $rows, 'groups' => array_map('strval', array_keys($groups))];",
     "return ['found' => (bool) $rows, 'groups' => array_slice(array_map('strval', array_keys($groups)), -1)];", SCOPE),
    ('a group that cannot be read lets the lookup through', LL, "if ($rd === false || $mine === null) return ", "if ($rd === false || $mine === null) return ''; if (false) return ", EDGE),
    ('the export is not asked where there is no table', LL, "return $rd['dag'] === $mine ? '' : $other;", "return '';", SCOPE),
    ('the group of a record is read for each lookup', LL, "if (!isset($this->groupRefusals[$k])) $this", "$this", SCOPE),
    ('a new record whose id another group took is refused', LL,
     "return ($why !== null && self::drawnAsNew($payload)) ? [$group, null, null] : [$group, $record, $why];", "return [$group, $record, $why];", SCOPE),
    ('a page that is not new asks without its record', LL,
     "($why !== null && self::drawnAsNew($payload)) ? [$group, null, null]", "($why !== null) ? [$group, null, null]", SCOPE),
    ('the branch of a rule is chosen before the refusal', LL,
     "                if ($why !== null) {\n                    return ['error' => $why === self::RIGHTS_UNREAD_WHY",
     "                if ($why !== null && $this->uniqueRuleFor($this->getRules($project_id, [$field]), $field, $project_id, $record, $event_id, $instrument, $repeat_instance, true, $live, $limitedBranch, 'form') === null) return ['error' => $refused];\n"
     "                if ($why !== null) {\n                    return ['error' => $why === self::RIGHTS_UNREAD_WHY", SCOPE),
    ('the same for @UVEXISTS, refusal', LL,
     "                if ($why !== null) return $unknown($why);\n",
     "                if ($why !== null && $this->activeRuleFor($this->getRules($project_id, [$field]), 'exists', $field, $project_id, $record, $event_id, $instrument, $repeat_instance, false, $live, $limitedBranch, 'form') === null) return ['error' => $refused];\n"
     "                if ($why !== null) return $unknown($why);\n", EXISTS),
    ('a @UVEXISTS about a record of another group is answered', LL, "                if ($why !== null) return $unknown($why);\n", "", EXISTS),
    # ---- the group of every record an export gives ----
    ('an export with no group column is taken as it is', UV,
     "        $groups = $this->groupNamesOf($pid, (isset($params['records'])", "        return $data;\n        $groups = $this->groupNamesOf($pid, (isset($params['records'])", SCOPE),
    ('the same for @UVEXISTS "match" and "where"', UV,
     "        $groups = $this->groupNamesOf($pid, (isset($params['records'])", "        return $data;\n        $groups = $this->groupNamesOf($pid, (isset($params['records'])", EXISTS),
    ('the same for another project', UV,
     "if (!is_array($data) || !$data || !$this->callerInGroup($pid)) return $data;",
     "if (!is_array($data) || !$data || !$this->callerInGroup($pid) || $this->isOtherProject($pid)) return $data;", CROSS),
    ('the groups of another project are named as this one\'s', UV,
     "$other ? $this->groupNameIn($pid, $gid) : ScanPageView::dagNameOf($gid);", "ScanPageView::dagNameOf($gid);", CROSS),
    ('a person in no group has the groups read again', UV,
     "if (!is_array($data) || !$data || !$this->callerInGroup($pid)) return $data;", "if (!is_array($data) || !$data) return $data;", EXISTS),
    ('groups that cannot be read count as none', UV, "return ($must && !$told) ? false : $data;", "return $data;", EDGE),
    ('groups that cannot be read are not told', UV, "        if ($groups === null) $told = false;\n", "", CROSS),
    ('the last group row of a record is its group', UV,
     "if ($gid !== '' && !($mine !== null && isset($ids[$rec]) && $ids[$rec] === $mine)) $ids[$rec] = $gid;", "if ($gid !== '') $ids[$rec] = $gid;", SCOPE),
    ('the first group row of a record is its group', UV,
     "if ($gid !== '' && !($mine !== null && isset($ids[$rec]) && $ids[$rec] === $mine)) $ids[$rec] = $gid;", "if ($gid !== '' && !isset($ids[$rec])) $ids[$rec] = $gid;", SCOPE),
    # ---- a read kept for several rules ----
    ('a full read kept for one rule answers one that needs its groups', UV,
     "return ($must && !$told) ? false : $this->existsReads[$k]['data'];", "return $this->existsReads[$k]['data'];", EXISTS),
    ('the audit\'s shared read answers a rule that needs its groups', UV,
     "return ($read === false || ($must && !$read['told'])) ? false : $ek;", "return $read === false ? false : $ek;", SCOPE),
    ('the record IDs answer a rule that needs their groups', UV,
     "return ($kept === null || ($must && !$kept[1])) ? null : $kept[0];", "return $kept === null ? null : $kept[0];", EXISTS),
    ('a record whose group is not known is a sign of another group', UV,
     "            if ($g === null && !$told) $g = false;\n", "", CROSS),
    ('the scan index reads the groups with every chunk', UV,
     "                $data = \\REDCap::getData($params + ['records' => $chunk]);\n", "                $data = $this->dataWithGroups($params + ['records' => $chunk], true);\n", EXISTS),
    # ---- whose group ----
    ('the group named with the request counts before the rights', LL,
     "        if ($p !== null && ($p['told'] || $p['group'] !== null)) return $p['group'];\n", "", SCOPE),
    ('the group named with the request lifts none that the rights give', LL,
     "($p['told'] || $p['group'] !== null)", "$p['group'] !== null", SCOPE),
    ('the group named with the request never counts', LL,
     "        if ($group_id !== null && $group_id !== '') return (string) $group_id;\n        return $p", "        return $p", SCOPE),
    ('rights that cannot be read are rights in no group', LL, "return $p === null ? false : null;", "return null;", SCOPE),
    ('the group is not read where the form rights came from REDCap itself', UV,
     "        if ($row === null) return null;\n        $g = (isset($row['group_id'])", "        return null;\n        $g = (isset($row['group_id'])", SCOPE),
    # ---- the reason ----
    ('the refusal gives no reason', LL,
     "+ ($isSurvey ? [] : ['why' => $this->unreadableWhy($project_id, $user_id, $unread)]);", ";", SCOPE),
    ('a survey page is told the reason', LL,
     "+ ($isSurvey ? [] : ['why' => $this->unreadableWhy($project_id, $user_id, $unread)]);",
     "+ ['why' => $this->unreadableWhy($project_id, $user_id, $unread)];", SCOPE),
    ('the refusal of the record gives no reason', LL, " + ($isSurvey ? [] : ['why' => $why]);", ";", SCOPE),
    ('a survey page is told why the record is refused', LL, " + ($isSurvey ? [] : ['why' => $why]);", " + ['why' => $why];", SCOPE),
    ('rights that cannot be read are called a right the person lacks', LL,
     "if ($form === '' || !is_array($rights)) return self::RIGHTS_UNREAD_WHY;", "", SCOPE),
    ('a level not known is called a right the person lacks', LL,
     "&& !ScanPageView::formLevelKnown($rights[$form])) {", "&& false) {", SCOPE),
    ('no access is called a level not known', LL,
     "&& !ScanPageView::formLevelKnown($rights[$form])) {", "&& !ScanPageView::formLevelReads($rights[$form])) {", SCOPE),
    # ---- whose rights ----
    ('a username is looked up as it was typed', UV,
     "foreach ([(string) $user, strtolower((string) $user)] as $name) {", "foreach ([(string) $user] as $name) {", CROSSFORM),
]


def run(suite, cwd):
    """The suite's exit code, 1 when it ran past TIMEOUT."""
    try:
        r = subprocess.run([PHP, *suite], cwd=cwd, capture_output=True, text=True, encoding='utf-8', errors='replace',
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
    with tempfile.TemporaryDirectory(prefix='uv-rights-mutations-') as directory:
        copy = Path(directory)
        for folder in ['php', 'js', 'tests', 'data', 'docs', 'site']:
            shutil.copytree(ROOT / folder, copy / folder)
        for filename in [UV, 'config.json', 'README.md', 'CHANGELOG.md']:
            shutil.copy2(ROOT / filename, copy / filename)
        # in the copy, so a suite the copy alone breaks stops the run
        for suite in sorted({m[-1] for m in mine}):
            code, out = run(suite, copy)
            if code != 0:
                sys.exit(f'{suite[0]} fails in the copy before any mutation:\n{out}')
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
                print(f'SURVIVED: {name} ({suite[0]})', flush=True)
            else:
                print(f'killed: {name}', flush=True)
    if survived:
        sys.exit(f'rights_mutations: {len(survived)} of {len(mine)} mutations survived')
    print(f'rights_mutations: {len(mine)} mutations, every one killed')


if __name__ == '__main__':
    main()
