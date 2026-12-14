#!/usr/bin/env python3
"""Mutations of @UVUNIQUE "max", applied only to a disposable copy.

Each mutation breaks one guarantee the suites claim to hold: the count, its limits and pages,
what the answer discloses, the record scope, the scan's groups and the finalizer's cap. The
named suite must then fail; a mutation it survives is a hole in the tests. The anchors are
exact text and must occur once. A suite that runs past TIMEOUT seconds counts as failing, since
a mutation that removes a bound can make the count go round for ever.

Usage: PHP_BIN=php python tests/unique_max_mutations.py [--shard I/N]

--shard I/N runs every Nth mutation from the Ith (1-based), so two copies can share the work.
"""
import os
from pathlib import Path
import shutil
import subprocess
import sys
import json
import tempfile

ROOT = Path(__file__).resolve().parent.parent
PHP = os.environ.get('PHP_BIN', 'php')
NODE = os.environ.get('NODE_BIN', 'node')
TIMEOUT = 300
UV = 'UniversalValidator.php'
AR = 'php/AnnotationRules.php'
LL = 'php/LiveLookups.php'
TI = 'php/TemporalIntegration.php'
SR = 'php/ScanRuns.php'
UF = 'php/Scan/UniqueFinalizer.php'
SS = 'php/Scan/SqlScanStore.php'
SC = 'php/Scan/Schema.php'
JS = 'js/engine.js'
MAXP = 'tests/unique_max_php.php'
SCAN = 'tests/unique_max_scan_php.php'
ALSO = 'tests/unique_also_scan_php.php'
DOM = 'tests/unique_dom_js.cjs'
TEMPORAL = 'tests/temporal_integration_php.php'
SCOPE = 'tests/unique_scope_php.php'
EXT = 'tests/exists_table_php.php'
CRON = 'tests/scan_cron_php.php'
MODES = 'php/modes.json'
SCHEMA = 'tests/scan_schema_php.php'
EXISTS = 'tests/exists_php.php'
ANSWER = 'tests/lookup_answer_dom_js.cjs'

# (name, file, original, replacement, suite)
MUTATIONS = [
    # ---- reading the rule ----
    ('"max":1 kept on the rule', AR,
     "if ($cfg['max'] > 1) $out['uniqueMax'] = $cfg['max'];", "$out['uniqueMax'] = $cfg['max'];", MAXP),
    ('{max} left in the message', AR,
     "$rule['message'] = str_replace('{max}', $n, $rule['message']);", '', MAXP),
    # ---- the count ----
    ('a count at max answered free', LL,
     "return ['used' => $held >= $max, 'record' => null];",
     "return ['used' => $held > $max, 'record' => null];", MAXP),
    ('the answer names the max, and with it the branch', LL,
     "return ['used' => $held >= $max, 'record' => null];",
     "return ['used' => $held >= $max, 'record' => null, 'max' => $max];", MAXP),
    ('the audit lets a count at max pass', UV,
     '} elseif ($held >= $max) {', '} elseif ($held > $max) {', MAXP),
    ('a page asks for every candidate', UV,
     '$limit = $want + self::HOLDER_PAGE_SLACK + count($skip);', '$limit = 0;', MAXP),
    ('the pages past the first are not bounded', UV,
     'if ($n > 0 && ++$more > self::HOLDER_PAGES) { $answered = false; break 2; }',
     'if ($n > 0 && ++$more > 1000) { $answered = false; break 2; }', MAXP),
    ('pages that run out give up instead of reading the table', UV,
     'if ($n > 0 && ++$more > self::HOLDER_PAGES) { $answered = false; break 2; }',
     "if ($n > 0 && ++$more > self::HOLDER_PAGES) return 'unread';", MAXP),
    ('the page cursor never moves', UV,
     "if (count($recs) < $limit) break;\n                    $after = (string) end($recs);",
     "if (count($recs) < $limit) break;\n                    $after = '';", MAXP),
    ('the "also" fields are not paged', UV,
     "            foreach ($slots as $s) {\n                $after = '';",
     "            foreach ([$field] as $s) {\n                $after = '';", MAXP),
    ('a record counted again on a later page', UV,
     "                    $held[$this->holderOf($pid, $rec)] = true;\n                }\n            }\n            $unseen = [];",
     "                    $held[] = true;\n                }\n            }\n            $unseen = [];", MAXP),
    ('a max above the live limit counted', UV,
     "if ($max > $this->uniqueMaxLimit('unique-max-live-limit', self::UNIQUE_MAX_LIVE_LIMIT)) return 'limit';", '', MAXP),
    ('the data table read not bounded', UV,
     "            if ($at >= $limit) return 'many';\n            $chunk = array_slice($cand, $at, min($size, $limit - $at));",
     '            $chunk = array_slice($cand, $at, $size);', MAXP),
    ('the table read refuses before it counts', UV,
     "        $limit = $this->uniqueMaxLimit('unique-max-table-limit', self::UNIQUE_MAX_TABLE_LIMIT);",
     "        $limit = $this->uniqueMaxLimit('unique-max-table-limit', self::UNIQUE_MAX_TABLE_LIMIT);\n"
     "        if (count($cand) > $limit) return 'many';", MAXP),
    ('the table read does not stop at max', UV,
     '            if (count($held) >= $max) return $max;\n            $at += count($chunk);',
     '            $at += count($chunk);', MAXP),
    ('the table read\'s chunks do not double', UV,
     'for ($at = 0, $all = count($cand); $at < $all; $size *= 2) {',
     'for ($at = 0, $all = count($cand); $at < $all; ) {', MAXP),
    ('the table read is not narrowed by "with"', UV,
     "            if ($target[$w] === '') continue;", '            continue;', MAXP),
    ('the table read is not narrowed by group', UV,
     "        if ($scope !== 'dag' || !$cand) return $cand;", '        return $cand;', MAXP),
    ('records in no group narrowed to every record', UV,
     "return $dagId === '' ? array_values(array_diff($cand, $grouped)) : $grouped;",
     "return $dagId === '' ? $cand : $grouped;", MAXP),
    ('a blank "with" part narrows to nothing', UV,
     "            if ($target[$w] === '') continue;", "            if ($target[$w] === '') return [];", MAXP),
    ('the stratum told among any number of candidates', UV,
     "        if ($narrows && count($cand) > self::HOLDER_STRATUM_TIMES * $limit) return 'many';", '', MAXP),
    ('scope dag alone does not bound the stratum', UV,
     "        $narrows = $scope === 'dag';", '        $narrows = false;', MAXP),
    ('a blank "with" part bounds the stratum', UV,
     "            if ($target[$w] !== '') $narrows = true;", '            $narrows = true;', MAXP),
    ('the table read keeps Missing Data Codes', UV,
     "$cand = $this->collisionCandidates($pid, $target[$field], $slots, $marks, $fold, $skip, $eventId, 'table', $codes);",
     "$cand = $this->collisionCandidates($pid, $target[$field], $slots, $marks, $fold, $skip, $eventId, 'table');", MAXP),
    ('a rule without "max" reads back Missing Data Codes', UV,
     "$skip, $eventOnly, 'table', $codes);", "$skip, $eventOnly, 'table');", MAXP),
    ('the table read forgets the event under scope event', UV,
     "        $eventId = $scope === 'event' ? $event_id : null;", '        $eventId = null;', MAXP),
    ('a rule without "max" forgets the event under scope event', UV,
     "        $eventOnly = $scope === 'event' ? $event_id : null;", '        $eventOnly = null;', MAXP),
    ('holders the index confirmed forgotten when the table finishes', UV,
     '            if ($answered) return $answer();', '            if ($answered) return $answer();\n            $held = [];', MAXP),
    # ---- records getData leaves out (UNQ-2: beyondReachNodes) ----
    ('a record getData leaves out is never counted', UV,
     "            if (!$unseen) return null;\n            $nodes = $this->beyondReachNodes(",
     "            return null;\n            $nodes = $this->beyondReachNodes(", MAXP),
    ('a record getData leaves out counted without its value', UV,
     "            foreach ($nodes as $rec => $node) {\n"
     "                if (self::collisionIn([$rec => $node], $target, $keys, $marks, $fold, $currentDag, $skip, $codes, $also) !== null) {\n"
     "                    $held[$this->holderOf($pid, $rec)] = true;\n                }\n            }",
     "            foreach ($nodes as $rec => $node) {\n                $held[$this->holderOf($pid, $rec)] = true;\n            }", MAXP),
    ('a record getData leaves out read in every event', UV,
     '$nodes = $this->beyondReachNodes($pid, $unseen, $need, $also, $currentDag, $eventId);',
     '$nodes = $this->beyondReachNodes($pid, $unseen, $need, $also, $currentDag, null);', MAXP),
    ('a record getData leaves out read in the field alone', UV,
     '$nodes = $this->beyondReachNodes($pid, $unseen, $need, $also, $currentDag, $eventId);',
     '$nodes = $this->beyondReachNodes($pid, $unseen, $need, [], $currentDag, $eventId);', MAXP),
    ('a record getData leaves out read without its "with" values', UV,
     '$nodes = $this->beyondReachNodes($pid, $unseen, $need, $also, $currentDag, $eventId);',
     '$nodes = $this->beyondReachNodes($pid, $unseen, [$field], $also, $currentDag, $eventId);', MAXP),
    ('a failed read of left-out records taken as no holders', UV,
     "                $failed = true;\n                return null;", '                return null;', MAXP),
    ('a failed read of left-out records wins over holders that fill max', UV,
     "                $failed = true;\n                return null;", "                return 'unread';", MAXP),
    ('a count reads a failed read as its holders', UV,
     "            return $failed ? 'unread' : $n;", '            return $n;', MAXP),
    ('the data table keeps a failed read of the index pages', UV,
     "        $failed = false;\n        // Chunks that double", '        // Chunks that double', MAXP),
    ('the group rows read for records with no row', UV,
     "        if (!$rows) return [];\n        $dagOf = $this->groupNamesOf(", "        $dagOf = $this->groupNamesOf(", MAXP),
    ('a failed read of the rows taken as none', UV,
     "        $rows = $fv->rowsOf($pid, array_merge($need, $also), $records, $eventId);\n        if ($rows === null) return false;",
     "        $rows = $fv->rowsOf($pid, array_merge($need, $also), $records, $eventId);\n        if ($rows === null) return [];", MAXP),
    ("a failed read of the groups taken as none", UV,
     "        if ($dagOf === null) return false;", "        if ($dagOf === null) $dagOf = [];", MAXP),
    ('a project where nothing repeats read as a failed read', UV,
     '        if ($rep === false) $rep = [];\n', '', MAXP),
    ('rows of other records taken from the collation', UV,
     "            list($rec, $evt, $f, $v, $inst) = $r;\n            if (!isset($want[$rec])) continue;",
     "            list($rec, $evt, $f, $v, $inst) = $r;", MAXP),
    ('a left-out record read without its group', UV,
     "            $dag = isset($dagOf[$rec]) ? ['redcap_data_access_group' => $dagOf[$rec]] : [];",
     '            $dag = [];', MAXP),
    ("the live count forgets the caller's group", LL,
     '$held = $this->countHolders($project_id, $field, $with, $scope, $values, $exclude, $event_id, $group_id, $max,',
     '$held = $this->countHolders($project_id, $field, $with, $scope, $values, $exclude, $event_id, null, $max,', MAXP),
    ('a field too large to read whole is a failed read', UV,
     "        if ($cand === null) return $this->liveReadSkipped ? 'skipped' : 'unread';",
     "        if ($cand === null) return 'unread';", MAXP),
    ('the live answer does not say the field is being prepared', UV,
     "            case 'skipped': return $this->liveReadSkippedWhy();\n", '', MAXP),
    ('the audit does not say the field was left unchecked', UV,
     "'why' => $held === 'skipped' ? $this->auditReadSkippedWhy()\n                        : 'the records sharing the value were not counted: ' . $this->holderProblem($held, true)];",
     "'why' => 'the records sharing the value were not counted: ' . $this->holderProblem($held, true)];", MAXP),
    ('the table read keeps records it was not asked for', UV,
     "        return array_values(array_filter(array_map('strval', $got), function ($r) use ($asked) { return isset($asked[$r]); }));",
     "        return array_values(array_map('strval', $got));", MAXP),
    ('the stratum bound refuses at exactly 10 times the limit', UV,
     'if ($narrows && count($cand) > self::HOLDER_STRATUM_TIMES * $limit)',
     'if ($narrows && count($cand) >= self::HOLDER_STRATUM_TIMES * $limit)', MAXP),
    ('the audit reads for a saved Missing Data Code', 'php/modes.json',
     '"evaluator": "findingsUnique",\n      "missingCodes": "skip",',
     '"evaluator": "findingsUnique",\n      "missingCodes": "answer",', MAXP),
    # ---- the repeat map the index is told ----
    ('a repeating event is not told to the index', UV,
     "                if ($whole) $out[$f][(string) $ev] = '';\n                elseif",
     '                if (false) $out[$f][(string) $ev] = \'\';\n                elseif', MAXP),
    ('a repeating form is not told to the index', UV,
     '                elseif (isset($node[$form])) $out[$f][(string) $ev] = $form;', '', MAXP),
    ('an index that stops answering ends the count', UV,
     'if ($recs === null) { $answered = false; break 2; }', "if ($recs === null) return 'unread';", MAXP),
    ('a rule with "with" counted from the field entry', UV,
     "$composite = $with || $scope !== 'project';", '$composite = false;', MAXP),
    ("the group's own key left out of a dag count", UV,
     "['value' => $target[$field], 'with' => $wv, 'event' => (string) $event_id, 'dag' => $dagId],",
     "['value' => $target[$field], 'with' => $wv, 'event' => (string) $event_id, 'dag' => ''],", MAXP),
    ('a max rule joins the save\'s shared read', UV,
     "if (isset($v['uniqueMax']) && (int) $v['uniqueMax'] > 1) continue;", '', MAXP),
    # ---- what the answer says ----
    ('a survey told why a count failed', LL,
     "+ ($isAuthenticated && !$isSurvey ? ['why' => $this->holderProblem($held)] : []);\n                return ['used'",
     "+ ['why' => $this->holderProblem($held)];\n                return ['used'", MAXP),
    ('the page says "already recorded" for a full max rule', JS,
     ': V.max > 1 ? "All " + V.max', ': false ? "All " + V.max', DOM),
    ('the page says "not used before" under max', JS,
     'if(V.max > 1) return "Fewer than " + V.max + " other records hold this " + what(V) + ".";', '', DOM),
    # ---- record scope ----
    ('record scope refuses at one other entry', TI,
     '$results[$field]=count($holders)<$max;', '$results[$field]=!$holders;', TEMPORAL),
    ('the page refuses every tuple under max', TI,
     'if($max>1){$others=$index[\'holders\'][$key]??[];unset($others[$own]);if(count($others)<$max)continue;}', '', TEMPORAL),
    # ---- the scan ----
    ('two caps share a group', SR,
     'if ($max > 1) $shape[] = (int) $max;', '', SCAN),
    ('a checked value carries no cap', SR,
     "+ ($branch !== null ? ['branch' => (int) $branch] : [])\n                           + ($max > 1 ? ['cap' => $max] : []);",
     "+ ($branch !== null ? ['branch' => (int) $branch] : []);", SCAN),
    ('a looked-in rule loses its max', SR,
     '$shapes[self::uniqueShape($with, $scope, $fold, $max)] = [$with, $scope, $fold, $max];',
     '$shapes[self::uniqueShape($with, $scope, $fold, $max)] = [$with, $scope, $fold];', SCAN),
    ('a looked-in shape read with no max', SR,
     '$max = isset($sh[3]) ? (int) $sh[3] : 1;', '$max = 1;', SCAN),
    ('a group scan checks scope event inside the group', SR,
     "if ($scope !== 'dag' && $scope !== 'record') $across[$bi] = $scope;",
     "if ($scope === 'project') $across[$bi] = $scope;", SCAN),
    ('version 11 recorded without its column', SC,
     "if ($v === 11 && !self::alreadyApplied($module, ['column', self::table('unique_candidate'), 'cap'])) {",
     "if (false) {", SCHEMA),
    ('a looked-in value carries no cap', SR,
     "'scope' => (string) $scope] + ($max > 1 ? ['cap' => $max] : []);", "'scope' => (string) $scope];", SCAN),
    ('a durable candidate written with no cap', SR,
     "'cap' => isset($row['cap']) ? (int) $row['cap'] : 1,", "'cap' => 1,", SCAN),
    ('the store writes cap 1', SS,
     "isset($c['cap']) ? max(1, min(65535, (int) $c['cap'])) : 1,", '1,', ALSO),
    ('discover ignores the cap', UF,
     '$phase = ($records > self::capOf(isset($r[4]) ? $r[4] : null) && (int) $r[3] === 0)',
     '$phase = ($records > 1 && (int) $r[3] === 0)', SCAN),
    ('the recount ignores the cap', UF,
     '$phase = ($records > self::capOf(isset($c[0][2]) ? $c[0][2] : null) && isset($c[0][1])',
     '$phase = ($records > 1 && isset($c[0][1])', SCAN),
    ('a group over its cap reported as a duplicate', UF,
     '$reason = self::capOf(isset($r[10]) ? $r[10] : null) > 1 ? self::REASON_OVER : self::REASON;',
     '$reason = self::REASON;', SCAN),
    # ---- the branch a live check answers from, and whom it answers ----
    ('the live branch takes the sent value against a field the caller cannot read', LL,
     '$on = Logic::evaluate($folded, $sent,', '$on = Logic::evaluate($ast, $sent,', MAXP),
    ('the live branch bakes in no field the caller may read', LL,
     '$disclosable = $this->disclosableFields($pid, $context, array_keys($refs), $instrument);', '$disclosable = [];', MAXP),
    ('unique-check folds a survey as a data entry form', LL,
     "$live, $limitedBranch,\n                ($isAuthenticated && !$isSurvey) ? 'form' : 'survey');", "$live, $limitedBranch,\n                'form');", MAXP),
    ('exists-check folds a survey as a data entry form', LL,
     "false, $live, $limitedBranch, ($isAuthenticated && !$isSurvey) ? 'form' : 'survey');", "false, $live, $limitedBranch, 'form');", EXISTS),
    ('unique-check answers staff about a field of another form', LL,
     "                if (!self::onCallerInstrument($this->dataDictionary($project_id), $field, $instrument)) {\n"
     "                    return ['error' => 'not a checkable field'];\n                }\n", '', MAXP),
    ('exists-check answers staff about a field of another form', LL,
     "                if (!self::onCallerInstrument($this->dataDictionary($project_id), $field, $instrument)) {\n"
     "                    return ['error' => $refused];\n                }\n", '', EXISTS),
    # Dropping $blocked from that test is no mutant: Logic::fold sets $frozen
    # whenever it adds to $blocked. Passing no unresolved field, below, is.
    ('the live branch answers from a condition the page defers', LL,
     'if ($blocked || $frozen) { $limited = true; return null; }', 'if ($blocked) { $limited = true; return null; }', MAXP),
    ('staff told "not a checkable field" for a condition not worked out', LL,
     'if ($blocked || $frozen) { $limited = true; return null; }', 'if ($blocked || $frozen) return null;', MAXP),
    ('a rule without branches answered whatever its "when" reads', LL,
     "if (!$branched && (!isset($r['when']) || !is_string($r['when']) || $r['when'] === '')) return $r;",
     'if (!$branched) return $r;', MAXP),
    ('the live branch is told no field it could not read', LL,
     '$folded = Logic::fold($ast, $values, $onPage, $disclosable, $frozen, $unresolved, $blocked,',
     '$folded = Logic::fold($ast, $values, $onPage, $disclosable, $frozen, [], $blocked,', MAXP),
    ('the live branch reads every page of a survey as on the page', LL,
     "                        $onPage = array_intersect_key($onPage, $pageFields);\n", '', MAXP),
    ('the live branch reads the other pages of a survey as nobody\'s', LL,
     '$controlled = $this->knownFields($pid, $context, array_keys($refs), $disclosable);', '$controlled = [];', MAXP),
    ('the page reads the other pages of a survey as nobody\'s', UV,
     '$controlled = $this->knownFields($pid, $context, array_keys($refs), $disclosable);', '$controlled = [];', MAXP),
    ('a respondent\'s other-page answer compared with a hidden field settled from the saved values', 'php/Logic.php',
     'if ($controlled && $live === 0) {', 'if (false) {', MAXP),
    ('a respondent\'s other-page answer compared with a literal deferred too', 'php/Logic.php',
     'if (!isset($controlled[$g]) || $controlled[$g] === ($controlled[$f] ?? null)) continue;',
     'if (!isset($controlled[$g])) continue;', MAXP),
    # ---- the pages of the value index go to getData through the table rows ----
    ('a page of candidates goes to getData unfiltered', UV,
     'if (($w = $confirm($hold)) !== null) return $w;', 'if (($w = $confirm($recs)) !== null) return $w;', MAXP),
    ('a failed read of a page of candidates taken as none', UV,
     'if ($hold === null) $hold = $recs;', 'if ($hold === null) $hold = [];', MAXP),
    ('a failed read of a page of candidates leaves the count to the data table', UV,
     'if ($hold === null) $hold = $recs;', 'if ($hold === null) { $answered = false; break 2; }', MAXP),
    # ---- what the save audit and the next page say ----
    ('the audit says a max above the limit is not counted while typing', UV,
     '$this->holderProblem($held, true)', '$this->holderProblem($held)', MAXP),
    ('the next page says nothing of a value held too often', UV,
     "            'over-limit' => 'this value, or the combination it is part of, is held more often than this field allows.',\n", '', SCOPE),
    ('record scope over max logged as a duplicate', UV,
     "+ ($max > 1 ? ['reason'=>'over-limit','max'=>$max] : ['reason'=>'duplicate-value']) + $reads;",
     "+ ['reason'=>'duplicate-value'] + $reads;", TEMPORAL),
    ('record scope over max says "duplicates another event"', TI,
     "($max>1?'This value is already held by '.$max.' other events or repeats in this record.':",
     "(false?'This value is already held by '.$max.' other events or repeats in this record.':", TEMPORAL),
    # ---- reading "max" ----
    ('a "max" of 0 or above 10000 taken', AR,
     "if (!is_int($cfg['max']) || $cfg['max'] < 1 || $cfg['max'] > self::MAX_UNIQUE_MAX) {",
     "if (!is_int($cfg['max'])) {", MAXP),
    ('checkUnique takes any "max"', AR,
     "&& (!is_int($frag['uniqueMax']) || $frag['uniqueMax'] < 2 || $frag['uniqueMax'] > self::MAX_UNIQUE_MAX)) {",
     "&& false) {", MAXP),
    ('{max} filled in the default language only', AR,
     "                if (is_string($text)) $rule['i18n']['message'][$lang] = str_replace('{max}', $n, $text);\n", '', MAXP),
    ('{max} of a rule with no "max" left as written', AR,
     "            $n = '1';\n", '            return;\n', MAXP),
    ('{max} filled in a rule of another kind', AR,
     "} elseif ($unique || (isset($rule['type']) && $rule['type'] === 'unique')) {", '} elseif (true) {', MAXP),
    ("a settings row's max dropped", UV,
     "                    $rule['uniqueMax'] = (ctype_digit($max) && strlen($max) <= 6) ? (int) $max : $max;\n", '', MAXP),
    ('a settings row of 1 kept as a limit', UV,
     "if ($max !== '' && !(ctype_digit($max) && (int) $max === 1)) {", "if ($max !== '') {", MAXP),
    ("a settings row's {max} left as written", UV,
     "        AnnotationRules::fillUniqueMax($rule);\n", '', MAXP),
    ('a survey page carries the max of a rule not opted into surveys', MODES,
     '"surveyOptInKeys": ["uniqueMax", "message", "i18n"],', '"surveyOptInKeys": ["message", "i18n"],', MAXP),
    ('a survey page carries the message of a rule not opted into surveys', MODES,
     '"surveyOptInKeys": ["uniqueMax", "message", "i18n"],', '"surveyOptInKeys": ["uniqueMax", "i18n"],', MAXP),
    ('the scan detail of scope record speaks of records', MODES,
     ',\n               "detailDerive": "AnnotationRules::uniqueDetail"}', '}', SCAN),
    ('the scan detail of every scope speaks of entries', AR,
     "        if (!isset($r['uniqueScope']) || $r['uniqueScope'] !== 'record') return [];\n", '', SCAN),
    ('the scan labels a value held too often as a duplicate', MODES,
     '"over-limit": "Value held too often", ', '', SCAN),
    # ---- the page ----
    ('the page reads no max from the rule', JS,
     'max: (typeof cfg.uniqueMax === "number" && cfg.uniqueMax > 1) ? Math.floor(cfg.uniqueMax) : 1,', 'max: 1,', DOM),
    ('the page says "value" for a combination', JS,
     'return V.uniqueWith && V.uniqueWith.length ? "combination" : "value";', 'return "value";', DOM),
    ('record scope speaks of other records', JS,
     '"&#10003; Fewer than " + V.max + " other saved entries in this record hold this value."',
     '"&#10003; Fewer than " + V.max + " other records hold this value."', DOM),
    ('a max rule says it could not check whether the value is recorded', JS,
     '(V && V.max > 1 ? "Could not count the other records holding this "',
     '(false ? "Could not count the other records holding this "', DOM),
    ('a failed count is told without its rule', JS,
     'unknown(failedWhy, V); return;   /* fail open', 'unknown(failedWhy); return;   /* fail open', DOM),
    # ---- the scan ----
    ('a confined scan evaluates a rule it reports as not evaluated', SR,
     "                        $out['skip'][$i] = true;\n                        $unconf[$i . '|dag-scoped-unique'] = [",
     "                        $unconf[$i . '|dag-scoped-unique'] = [", SCAN),
    ('a confined scan skips the scope dag branches of a rule with a scope event branch', SR,
     "if (!$branched || count($across) === count($r['branches'])) {", 'if (true) {', SCAN),
    ('a confined scan checks a branch it reports as not evaluated', SR,
     "        if ($branch !== null && isset($plan['uniqueScanRefused'][$ruleIndex][$branch])) return;\n", '', SCAN),
    ('a rebuild runs version 2\'s data step again', SC,
     '                    if ($v > $recorded) self::upgradeDataV2($module);', '                    self::upgradeDataV2($module);', SCHEMA),
    ('a rebuild names version 0 as the one on record', SC,
     "            if ($rebuilt) $r = ['from' => $recorded, 'rebuilt' => true] + $r;\n", '', SCHEMA),
    ('a table lost below the current version is never made again', SC,
     'array_diff($missing, array_keys(self::tablesMadeAfter($from))) !== []', 'false', SCHEMA),
    ('a table a later version makes read as lost', SC,
     'array_diff($missing, array_keys(self::tablesMadeAfter($from)))', '$missing', SCHEMA),
    # ---- the cron asks ahead for the fields rules look in (2026-12-10) ----
    ('the cron asks ahead once and never again', UV,
     'if ($cursor <= 0 && $now - (int) $this->getSystemSetting(self::LOOKUP_PREBUILD_AT) < self::LOOKUP_PREBUILD_EVERY) return $out;',
     'if ($cursor <= 0 && (int) $this->getSystemSetting(self::LOOKUP_PREBUILD_AT) > 0) return $out;', MAXP),
    ('a lap cut short starts again from the first project', UV,
     'if (is_numeric($p) && (int) $p > $cursor) $pids[(int) $p] = true;',
     'if (is_numeric($p)) $pids[(int) $p] = true;', MAXP),
    ('a lap cut short counts as ended', UV,
     '                    $ended = false;\n                    break;',
     '                    break;', MAXP),
    ('a project whose entries cannot be written ends the lap', UV,
     "                } catch (\\Throwable $e) {\n                    Faults::swallow($e, 'UniversalValidator::lookupPrebuild');\n                }\n                $out['projects']++;",
     "                } finally {\n                }\n                $out['projects']++;", MAXP),
    ('the also fields are not asked ahead', UV,
     '                            $plain($pid, $slots);\n',
     '                            $plain($pid, [$field]);\n', MAXP),
    ('a max key with a group is asked ahead as a plain field', UV,
     "$composite = $with || $scope !== 'project';",
     '$composite = $with;', MAXP),
    ('number marks are not asked ahead', UV,
     "foreach ($fields as $f) $out[(int) $p]['fields'][(string) $f] = $marks[$f];",
     "foreach ($fields as $f) $out[(int) $p]['fields'][(string) $f] = null;", MAXP),
    ('a max past the live limit is asked ahead', UV,
     "                    if ($max > 1 && $max > $this->uniqueMaxLimit('unique-max-live-limit', self::UNIQUE_MAX_LIVE_LIMIT)) continue;\n",
     '', MAXP),
    ('a record id lookup is not asked ahead', UV,
     "if ($pk !== '') $plain($p, [$pk]);",
     '', EXT),
    ('an exists field is not asked ahead', UV,
     '                        $plain($p, [$in]);\n                        continue;',
     '                        continue;', EXT),
    ('the cron does not ask ahead', UV,
     '$pre = $this->lookupPrebuild($idx, $until);',
     "$pre = ['projects' => 0, 'entries' => 0];", CRON),
    # ---- the tag test of 2026-12-12 (UNIQUE-2 to UNIQUE-16) ----
    ('the note after a save goes to a person with no access', UV,
     "if ($this->firstUnreadableField($pid, $this->currentUsername(), array_merge([(string) $finding['field']], $reads)) !== null) return;", '', SCOPE),
    ('the note asks for the field\'s own form only', UV,
     "array_merge([(string) $finding['field']], $reads)) !== null) return;", "[(string) $finding['field']]) !== null) return;", SCOPE),
    ('a unique finding does not say what it compared', UV,
     "$reads = isset($meta['logMode']) ? ['reads' => array_merge($with, $also)] : [];", '$reads = [];', SCOPE),
    ('an exists finding does not say what it looked in', UV,
     "+ (isset($meta['logMode']) ? ['reads' => self::existsReadFields($rule, $field)] : []);", '+ [];', SCOPE),
    ('the entries of a participant are holders of their own', UV,
     "return $this->doubleEntry($pid) && preg_match('/^(.+)--[12]$/Ds', $r, $m) ? $m[1] : $r;", 'return $r;', SCOPE),
    ('the other entries of the participant are not left out', UV,
     "return [$h => true, $h . '--1' => true, $h . '--2' => true];", 'return [(string) $record => true];', SCOPE),
    ('names ending in --1 are entries in every project', UV,
     "        if (!$this->doubleEntry($pid)) return [(string) $record => true];\n", '', SCOPE),
    ('a second entry not saved yet is told of the first', LL,
     '$twins = ($isNew && $this->doubleEntry($project_id)) ? $this->entriesOf($project_id, $pageRecord) : [];', '$twins = [];', SCOPE),
    ('a line break saved as CR LF is another text', 'php/Logic.php',
     'if (strpos($s, "\\r") !== false) $s = str_replace(["\\r\\n", "\\r"], "\\n", $s);', '', SCOPE),
    ('a page drawn as new answers about the colleague\'s record', LL,
     "        if (self::drawnAsNew($payload)) return [$group, null, null];\n", '', SCOPE),
    ('the first holder is named, whatever its group', UV,
     "$prefer = ($mayFullRead === null && $groupId !== null && $groupId !== '') ? ScanPageView::dagNameOf($groupId) : null;", '$prefer = null;', SCOPE),
    ('the page that holds the own record is not looked through', UV,
     "                        if ($prefer === null || $dag === $prefer) return $hit;", '                        return $hit;', SCOPE),
    ('candidates are not told apart before they are built', UV,
     "if (count($recs) <= self::COLLISION_FEW || (!$with && $scope !== 'dag')) return $recs;", 'return $recs;', SCOPE),
    ('a combination is looked up by its value alone', UV,
     "foreach ($with || $scope !== 'project' ? [true, false] : [false] as $composite) {", 'foreach ([false] as $composite) {', SCOPE),
    ('the field\'s own entry does not answer for the combined one', UV,
     "foreach ($with || $scope !== 'project' ? [true, false] : [false] as $composite) {",
     "foreach ($with || $scope !== 'project' ? [true] : [false] as $composite) {", SCOPE),
    ('the pages of a duplicate search do not grow', UV,
     'self::COLLISION_PAGE * (4 ** $n));', 'self::COLLISION_PAGE);', SCOPE),
    ('the tag on the record ID field is taken', UV,
     "            $p = self::uniqueRecordIdProblem([$name], $this->dataDictionary($pid));\n", "            $p = null;\n", SCOPE),
    ('a settings row on the record ID field is taken', UV,
     "                $p = self::uniqueRecordIdProblem($fields, $dd);\n", "                $p = null;\n", MAXP),
    ('a record\'s own saved values use up the limit', LL,
     "            if ($own !== null && $own()) return false;\n", '', SCOPE),
    ('any value counts as the record\'s own', LL,
     "            if ($v === '' ? isset($saved[$f]) : !isset($saved[$f][$v])) return false;\n", '', SCOPE),
    ('a date is compared as the page shows it', LL,
     'foreach ($this->storedFormOf($pid, $values) as $f => $v) {', 'foreach ($values as $f => $v) {', SCOPE),
    ('the index turned off is said to be preparing', UV,
     'return $this->lookupIndex() === null ? self::LIVE_READ_OFF_WHY : self::LIVE_READ_SKIPPED_WHY;', 'return self::LIVE_READ_SKIPPED_WHY;', SCOPE),
    ('a note of some pages is too long again', UV,
     'const LOOKUP_VALUE_MAX = 65535;', 'const LOOKUP_VALUE_MAX = 1024;', SCOPE),
    ('an old answer is never asked again', JS,
     "if(saving !== true && QRID_answerStale(cached)) askAgain(key, payload, V);\n        return;\n      }\n      if(pendingKey === key) return;                    /* already asked",
     "return;\n      }\n      if(pendingKey === key) return;                    /* already asked", ANSWER),
    ('an answer of the server that does not know replaces the old one', JS,
     'var usable = !!resp && !resp.error && resp.unknown !== true && typeof resp.used !== "undefined";', 'var usable = !!resp;', ANSWER),
    ('a question asked anew is shown for a value typed since', JS,
     'if(usable && shownKey === key && activeVariant === V) renderResp(resp, V);', 'if(usable) renderResp(resp, V);', ANSWER),
    ('the free line does not name the event', JS,
     '(V.scope === "event" ? " in this event" : "")', '""', ANSWER),
]


def run(suite, cwd):
    """The suite's exit code, 1 when it ran past TIMEOUT."""
    cmd = [NODE, suite] if suite.endswith('.cjs') else [PHP, suite]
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
    with tempfile.TemporaryDirectory(prefix='uv-unique-max-mutations-') as directory:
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
            if filename.endswith('.php'):
                subprocess.run([PHP, '-l', str(path)], check=True, stdout=subprocess.DEVNULL)
            elif filename.endswith('.json'):
                json.loads(path.read_text(encoding='utf-8'))
            elif filename.endswith('.js'):
                subprocess.run([NODE, '--check', str(path)], check=True, stdout=subprocess.DEVNULL)
            code, _ = run(suite, copy)
            path.write_text(source, encoding='utf-8', newline='')
            if code == 0:
                survived.append(name)
                print(f'SURVIVED: {name} ({suite})', flush=True)
            else:
                print(f'killed: {name}', flush=True)
    if survived:
        sys.exit(f'unique_max_mutations: {len(survived)} of {len(mine)} mutations survived')
    print(f'unique_max_mutations: {len(mine)} mutations, every one killed')


if __name__ == '__main__':
    main()
