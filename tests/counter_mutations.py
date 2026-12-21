#!/usr/bin/env python3
"""Mutations of @UVCOUNTER, applied only to a disposable copy.

Each mutation breaks one guarantee the counter suites claim to hold (most
from the four red teams of 2026-11-25). The named suite must then fail; a
mutation it survives is a hole in the tests. The anchors are exact text and
must occur once.

Usage: PHP_BIN=php python tests/counter_mutations.py [part of a mutation's name ...]
       python tests/counter_mutations.py --check   (the anchors only, no suite run)

The mutations of the SQL (suite tests/mysql/run.php, case counter) run only
when UV_DB_HOST and the other UV_DB_* variables name a MySQL or MariaDB
server; without one they are reported as skipped, never as killed.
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
STORE = 'php/Scan/CounterStore.php'
ASSIGNER = 'php/Scan/CounterAssigner.php'
RULES = 'php/AnnotationRules.php'
HISTORY = 'php/ValueHistory.php'
DBERROR = 'php/Scan/DbError.php'
MAINT = 'php/Scan/ScanMaintenance.php'
SCHEMA = 'php/Scan/Schema.php'
ENGINE = 'js/engine.js'

CP = 'tests/counter_php.php'
CM = 'tests/counter_module_php.php'
CH = 'tests/counter_history_php.php'
CE = 'tests/counter_edge_php.php'
CS = 'tests/scan_schema_php.php'
CD = 'tests/counter_dom_js.cjs'
CRON = 'tests/scan_cron_php.php'
RCP = 'tests/rights_counter_php.php'
MYSQL = 'tests/mysql/run.php'

MUTATIONS = [
    # ---- the grammar (AnnotationRules) ------------------------------------------------
    ('a setting named twice kept', RULES,
     "            $twice = self::duplicateKey($val);\n            if ($twice !== null) {\n                return ['error' => self::TAG_COUNTER . ' names",
     "            $twice = null;\n            if ($twice !== null) {\n                return ['error' => self::TAG_COUNTER . ' names", CP),
    ('an invisible character in format kept', RULES,
     "if (preg_match('/[\\x00-\\x1F\\x7F]|[\\p{Cc}\\p{Cf}\\p{Zl}\\p{Zp}]/u', $t))",
     "if (preg_match('/[\\x00-\\x1F\\x7F]/', $t))", CP),
    ('a format too long for its column kept', RULES,
     "        if ($bytes > self::MAX_COUNTER_LABEL_BYTES) {",
     "        if (false) {", CP),
    ('scope event with each record kept', RULES,
     "        if ($eachOk && in_array('event', $scope, true) && (!isset($frag['counterEach']) || $frag['counterEach'] === 'record')) {",
     "        if (false) {", CP),
    ('key with a count per group and repeat same kept', RULES,
     "        if ($hasKey && $strata && (!isset($frag['counterDistinct']) || $frag['counterDistinct'] === 'counter')",
     "        if (false && (!isset($frag['counterDistinct']) || $frag['counterDistinct'] === 'counter')", CP),
    ('counterNumber reads past the pad', RULES,
     "                    $re .= '([0-9]{' . (isset($p[1]) && $p[1] !== '' ? (int) $p[1] : 1) . ',})';",
     "                    $re .= '([0-9]{1,})';", CP),
    ('counterNumber takes a number past the largest "from"', RULES,
     "        return $n <= self::MAX_COUNTER_FROM ? $n : null;",
     "        return $n;", CP),

    # ---- the ledger (CounterStore) -------------------------------------------------------
    ('a claim lost to an error other than a duplicate key taken for a lost race', STORE,
     "            if ($this->db->affected() === 1) return true;\n        } catch (\\Throwable $e) {\n            if (!DbError::isDuplicateKey($e)) throw $e;\n        }\n        $there",
     "            if ($this->db->affected() === 1) return true;\n        } catch (\\Throwable $e) {\n        }\n        $there", CP),
    ("another request's claim read as this one's", STORE,
     "        return $there !== null && $there['status'] === self::STATUS_CLAIMING && $there['claim_token'] === (string) $token;",
     "        return $there !== null && $there['status'] === self::STATUS_CLAIMING;", CP),
    ('a number below the start taken', STORE,
     "        if ($seq < $start) throw new ScanStoreUnavailable('the counter reported a number below its start');",
     "", CP),
    # (a write of one row of the two cannot happen: the join changes both or neither)
    ('the joined write taken without its rows', STORE,
     "        return $this->db->affected() === 2;",
     "        return true;", MYSQL),
    ('a retired entry read as live', STORE,
     "            WHERE project_id = ? AND counter_id = ? AND record = ? AND event_id = ? AND instance = ? AND retired = 0',\n            [(int) $pid, (string) $counter, (string) $record, (int) $event, (int) $instance]);\n        if (!$r) return null;",
     "            WHERE project_id = ? AND counter_id = ? AND record = ? AND event_id = ? AND instance = ?',\n            [(int) $pid, (string) $counter, (string) $record, (int) $event, (int) $instance]);\n        if (!$r) return null;", MYSQL),
    ("a retire that leaves the person's row live", STORE,
     "            if ($this->db->affected() !== 1) return false;\n            $this->db->exec('UPDATE ' . Schema::table('counter_unit') . ' SET retired = ?",
     "            if ($this->db->affected() !== 1) return false;\n            if (false) $this->db->exec('UPDATE ' . Schema::table('counter_unit') . ' SET retired = ?", CP),
    ('the audit reads a changed setting as no pause', STORE,
     "        if ($row['configPrint'] !== (string) $configPrint && $this->hasEntries($pid, $counter)) return 'paused-config';",
     "", CM),
    ('a changed setting taken although numbers were given', STORE,
     "            if ($this->hasEntries($pid, $counter)) {\n                $out['state'] = 'paused-config';",
     "            if (false) {\n                $out['state'] = 'paused-config';", CP),
    ('a field text too long only refused after the number', STORE,
     "    public static function fitsLabel($label)\n    {\n        self::fits($label, 400, 'number text');",
     "    public static function fitsLabel($label)\n    {\n        return;", CP),
    ('a duplicate key read as another error', DBERROR,
     "            if ((int) $e->getCode() === 1062) return true;",
     "            if ((int) $e->getCode() === 1062) return false;", CP),

    # ---- the assigner (CounterAssigner) --------------------------------------------------
    ('a short key goes on to the ledger', ASSIGNER,
     "        if (strlen($this->secret) < CounterStore::SECRET_MIN) {",
     "        if (false) {", CP),
    ('a paused change of settings numbers on', ASSIGNER,
     "        if ($def['state'] === 'paused-config') return self::out('paused-config');",
     "", CP),
    ('a log that cannot answer taken for no delete', ASSIGNER,
     "                if ($ended === 'unknown') return self::out('unsure');",
     "", CP),
    ('a deleted record keeps its number', ASSIGNER,
     "                if ($ended === 'yes') {",
     "                if (false) {", CP),
    ('the log read for a field that holds its number', ASSIGNER,
     "            if ($value === '') {\n                $ended =",
     "            if (true) {\n                $ended =", CP),
    ("a claim timed by the web server's clock", ASSIGNER,
     "if ($entry['seq'] !== null || $entry['db_now'] - $entry['claimed_at'] < self::STALE_CLAIM_SECONDS)",
     "if ($entry['seq'] !== null || $now - $entry['claimed_at'] < self::STALE_CLAIM_SECONDS)", CP),
    ('a field holding text numbered over', ASSIGNER,
     "        if ($value !== '') {\n            $r = $this->takeOver(",
     "        if (false) {\n            $r = $this->takeOver(", CP),
    ('a number past the held ones adopted', ASSIGNER,
     "if (!is_int($n) || $n < 0 || $n >= (int) $def['adoptBelow']) return self::out('foreign');",
     "if (!is_int($n) || $n < 0) return self::out('foreign');", CP),
    ("a live record's number moved", ASSIGNER,
     "                if (call_user_func($gone, $c['record']) !== true) continue;",
     "", CP),
    ('the counter starts below the held numbers', ASSIGNER,
     "        return max(isset($spec['from']) ? (int) $spec['from'] : 1, (int) $def['adoptBelow']);",
     "        return isset($spec['from']) ? (int) $spec['from'] : 1;", CP),
    ('the field text made only after a number is taken', ASSIGNER,
     "            $probe = call_user_func($labelOf, self::WIDEST_SEQ, false);\n            if ($probe !== null) CounterStore::fitsLabel($probe);",
     "", CP),
    ('a late failure leaves its claim', ASSIGNER,
     "            // $seq stays a gap; the claims go back, so the next save numbers the entry.\n            $this->store->releaseClaim($pid, $counter, $record, $event, $instance, $token);",
     "            // $seq stays a gap.", CP),
    ('an entry that claimed its person and died stays busy', ASSIGNER,
     "                    // This entry claimed the person before and died: it goes on.\n                    $ownUnit = true;",
     "                    return self::out('busy', null, null, null, $retired);", CP),
    ("a person row missing its owner's number left as it is", ASSIGNER,
     "                        $this->store->setUnitSeq($pid, $counter, $part, $unit, $oe['seq']);",
     "", CP),
    ('a retired owner kept as the person', ASSIGNER,
     "        if ($owner['retired'] !== 0) return true;",
     "", CP),

    # ---- the log (ValueHistory::endedSince) ----------------------------------------------
    ('an erase of the project since read as none', HISTORY,
     "            if ($erase) return isset($erase[0][0]) && (string) $erase[0][0] < $ts ? 'unknown' : 'yes';",
     "", CH),
    ('a new record of that id read as none', HISTORY,
     "                if ($start === true) return 'yes';",
     "", CH),
    ('an INSERT at the moment of the number read as a new record', HISTORY,
     "                if (!$starts || (string) $row[1] <= $ts) continue;",
     "                if (!$starts || (string) $row[1] < $ts) continue;", CH),
    ('a record delete read as none', HISTORY,
     "            if (self::wholeRecordDelete($row)) return 'yes';",
     "", CH),
    ('a delete the reader cannot place read as none', HISTORY,
     "            if (!self::partDelete($row)) { $unknown = true; continue; }",
     "            if (!self::partDelete($row)) continue;", CH),
    ("another instance's delete read as this one's", HISTORY,
     "            if ((int) $scope[0] !== (int) $instance) continue;",
     "", CH),
    ('more rows than read taken as all', HISTORY,
     "        if (!is_array($rows) || count($rows) > self::ENDED_ROWS) return 'unknown';",
     "        if (!is_array($rows)) return 'unknown';", CH),

    # ---- the module ----------------------------------------------------------------------
    ('the record ID field numbered', UV,
     "        if ($pid !== null && $name === $this->recordIdFieldOf($pid)) {",
     "        if (false) {", CM),
    ('each record on a repeating form kept', UV,
     "        if ($each !== 'instance' && $this->formRepeatsAnywhere($pid, $form) === true) {",
     "        if (false) {", CM),
    ('an Identifier key on a survey kept', UV,
     "        if (isset($frag['counterKey']) && is_array($frag['counterKey']) && $this->instrumentIsSurvey($pid, $form) === true) {",
     "        if (false) {", CM),
    ('counters that read each other kept', UV,
     "            if ($via === null || !empty($rules[$start]['configError'])) continue;",
     "            continue;", CM),
    ('counters numbered in the order they are written', UV,
     "                if (array_diff_key($deps, $out)) continue;",
     "", CM),
    ('a counter reads a number not written yet', UV,
     "            if ($queue && array_intersect_key($queue, self::counterReads($r, $dd))) {",
     "            if (false) {", CM),
    ('an open survey response numbered', UV,
     "        if ($this->surveySave && $this->surveyResponseOpen($pid, $record, $instrument, $event_id, $instance)) return;",
     "", CM),
    ("a save inside a caller's transaction numbered", UV,
     "        if ($this->inOpenTransaction()) {",
     "        if (false) {", CM),
    ('a Missing Data Code in key counted', UV,
     "                if (self::isMissingCode($v, $codes)) return ['state' => 'blank', 'mdc' => (string) $f] + $out;\n                if (Logic::lookupTrim($v) === '') return ['state' => 'blank'] + $out;",
     "                if (Logic::lookupTrim($v) === '') return ['state' => 'blank'] + $out;", CM),
    ('a survey save counted under scope user', UV,
     "                if (!is_string($u) || $u === '') return ['state' => 'blank', 'why' => 'the save has no user'] + $out;",
     "", CM),
    ('a fresh claim reported', UV,
     "                    && $entry['db_now'] - $entry['claimed_at'] < Scan\\CounterAssigner::STALE_CLAIM_SECONDS) continue;",
     "                    && false) continue;", CM),
    ('a number "when" no longer holds for not reported', UV,
     "                    if ($assigned && $in['state'] === 'not-counted'\n",
     "                    if (false\n", CM),
    ('a paused counter reported as not-numbered', UV,
     "                if ($state === 'paused-key' || $state === 'paused-config') {",
     "                if (false) {", CM),
    ('the read ahead left incomplete', UV,
     "        foreach (array_keys($fields) as $f) foreach ($recordIds as $rec) $this->counterEntryLoaded[$pid . '|' . $f . '|' . $rec] = true;",
     "", CM),
    ('the number in clear under log mode hashed', UV,
     "            } elseif ($mode !== 'none' && $shown !== '') {",
     "            } elseif ($mode !== 'none' && $shown !== '') {\n                $entry['value'] = $shown;", CM),
    ('no note of the number after the save', UV,
     "        if ($o === 'numbered' || $o === 'repeat') {\n            $note = ",
     "        if (false) {\n            $note = ", CM),
    ("the module's own write audited as a person's save", UV,
     "        if (self::$returnWriting) return;",
     "", CM),
    ('the ledger dropped with the scan tables', MAINT,
     "array_diff(Schema::tables(), [$last], Schema::keptOnDrop())",
     "array_diff(Schema::tables(), [$last])", CRON),

    # ---- a saved record REDCap returns nothing for (live wargame 2026-12-03, D3) ------------
    ('an empty read of a saved record taken for a blank record (D3)', UV,
     "            if (!$data && !$this->savedRecordUnseen($project_id, $record)) return [];",
     "            if (!$data) return [];", CM),
    ('a record not being saved asked about as one (D3)', UV,
     '        if ($this->savingRecord !== (string) $pid . "\\x1F" . (string) $record) return false;',
     '', CM),
    ('a record REDCap returns taken for one it returns nothing for (D3)', UV,
     "        return $this->savedUnseen = is_array($d) && !isset($d[(string) $record]);",
     "        return $this->savedUnseen = is_array($d);", CM),
    ('no entry for a saved record REDCap returns nothing for (D3)', UV,
     "            if ($this->savedUnseen === true) {\n                $this->logAuditError(",
     "            if (false) {\n                $this->logAuditError(", CM),
    ('the record being saved left marked after the save (D3)', UV,
     "            list($this->savingRecord, $this->savedUnseen) = $was;",
     "", CM),
    ('a second entry for the rules of a saved record REDCap returns nothing for (D3)', UV,
     "                if ($this->savedUnseen === true) return;\n",
     "", CM),
    ('counter numbers with no record to write to dropped in silence (D3)', UV,
     "                throw new \\RuntimeException('the counter numbers could not be written into \"'",
     "                return;\n                throw new \\RuntimeException('the counter numbers could not be written into \"'", CM),
    ('the reason of an audit entry left out (D3)', UV,
     "            if ($reason !== null) $entry['reason'] = (string) $reason;",
     "", CM),
    ('the words of a saved record REDCap returns nothing for left out (D3)', UV,
     "        return 'REDCap returns no data for this record, not even its record ID, though this save wrote to it'",
     "        return ''", CM),

    # ---- the edge tests of 2026-12-08 (F1-F7, and the kept person the random walk found) ----
    ('a label written untrimmed (F3)', RULES,
     "        return trim(preg_replace_callback('/\\{(seq(?::([0-9]+))?|dag)\\}/', function ($m) use ($seq, $dag) {",
     "        return (preg_replace_callback('/\\{(seq(?::([0-9]+))?|dag)\\}/', function ($m) use ($seq, $dag) {", CE),
    ('the largest held number refused as a start (F5)', STORE,
     "        if ($start < 0 || $start > self::MAX_FROM + 1) throw",
     "        if ($start < 0 || $start > self::MAX_FROM) throw", CE),
    ('a retire burst tries one second after another (F6)', STORE,
     "                $mark = max($mark + 1, $top + 1);",
     "                $mark = $mark + 1;", CE),
    ('a group token never falls back to its id (F1)', STORE,
     "        foreach ([$name, '#' . $groupId] as $token) {",
     "        foreach ([$name] as $token) {", CM),
    ('a stratum keyed by the group name, not its token (F1)', UV,
     "            $token = $this->counterGroupToken($pid, (string) $d);",
     "            $token = (string) $d;", CM),
    ('a group with an id keyed by its name (F1)', UV,
     "        if ($id === null || !ctype_digit((string) $id)) return $name;",
     "        return $name;", CM),
    ('a deleted record read as renamed when the log cannot say (F7)', ASSIGNER,
     "                if ($deleted !== null && (string) call_user_func($deleted, $c['record'], (int) $c['assigned_at']) !== 'no') continue;",
     "                if ($deleted !== null && (string) call_user_func($deleted, $c['record'], (int) $c['assigned_at']) === 'yes') continue;", CE),
    ("the module's move asks no log (F7)", UV,
     "                return $log === false ? 'unknown' : (string) $log->endedSince((string) $other, (int) $since);",
     "                return 'no';", CM),
    ('a corrected key not followed (F2)', ASSIGNER,
     "        if ($unit === null || $unit === $was) return $out;",
     "        return $out;", CE),
    ('a corrected key keeps the wrong value (F2)', ASSIGNER,
     "        if ($was !== null) $this->store->dropUnit($pid, $counter, $part, $was, $record, $event, $instance);",
     "", CE),
    ('a corrected key never written to the entry (F2)', STORE,
     "    public function setEntryUnit($pid, $counter, $record, $event, $instance, $unit, $token)\n    {\n",
     "    public function setEntryUnit($pid, $counter, $record, $event, $instance, $unit, $token)\n    {\n        return true;\n", CE),

    # ---- the retire race of 2026-12-14: a write acts only on the entry that was judged ----
    ('a retire fenced by the entry read again, not the one judged', ASSIGNER,
     "if (!$this->store->retire($pid, $counter, $record, $event, $instance, $now, $entry['claim_token'])) return self::out('busy');",
     "if (!$this->store->retire($pid, $counter, $record, $event, $instance, $now, $this->store->entry($pid, $counter, $record, $event, $instance)['claim_token'])) return self::out('busy');", CP),
    ('a retire with no token in its WHERE (server)', STORE,
     "                      AND status <> ? AND claim_token = ?',",
     "                      AND status <> ? AND ? IS NOT NULL',", MYSQL),
    ('a move fenced by the entry read again, not the one found', ASSIGNER,
     "$this->store->moveEntry($pid, $counter, $from['record'], $record, $event, $instance, $from['claim_token'])",
     "$this->store->moveEntry($pid, $counter, $from['record'], $record, $event, $instance, (string) @$this->store->entry($pid, $counter, $from['record'], $event, $instance)['claim_token'])", CP),
    ('a move with no token in its WHERE (server)', STORE,
     "                  AND status IN (?, ?) AND claim_token = ?',\n                [(string) $to,",
     "                  AND status IN (?, ?) AND ? IS NOT NULL',\n                [(string) $to,", MYSQL),
    ('a repeat corrected to someone counted nowhere is no conflict', ASSIGNER,
     "            $conflict = $owner === null || $owner['seq'] === null || $owner['seq'] !== $entry['repeat_of'];",
     "            $conflict = $owner !== null && $owner['seq'] !== null && $owner['seq'] !== $entry['repeat_of'];", CE),
    ('the audit calls a repeat of nobody fine', UV,
     "            if ($owner === null || $owner['seq'] === null || $owner['seq'] !== $entry['repeat_of']) return 'key-changed';",
     "            if ($owner !== null && $owner['seq'] !== null && $owner['seq'] !== $entry['repeat_of']) return 'key-changed';", CM),
    ('a person dropped while other strata name a person of their own', STORE,
     "        $inPart = (string) $part === self::NO_PART ? '' : ' AND e.stratum_key = ?';",
     "        $inPart = '';", CE),
    ('a person dropped while a repeat still names them (server)', STORE,
     "AND (e.record <> ? OR e.event_id <> ? OR e.instance <> ?)",
     "AND (e.record = ? OR e.event_id <> ? OR e.instance <> ?)", MYSQL),
    ("the holder's corrected key not read", STORE,
     "                    'owner_unit' => ($row[7] === null || $row[7] === '') ? null : (string) $row[7],",
     "                    'owner_unit' => null,", CM),
    ('a repeat of a corrected holder not reported', UV,
     "            return ($owner['retired'] === 0 && isset($owner['owner_unit']) && $owner['owner_unit'] !== $unit) ? 'holder-changed' : null;",
     "            return null;", CM),
    ("a repeat's stratum not handed to the audit", ASSIGNER,
     "                                return self::in(self::out('repeat', null, $owner['seq'], $label, $retired), $stratum);",
     "                                return self::out('repeat', null, $owner['seq'], $label, $retired);", CM),
    ("this save's answer taken for an entry it did not correct", UV,
     "        if (!empty($res['rekeyed'])) $this->counterEntryMemo[",
     "        if (true) $this->counterEntryMemo[", CM),
    ('the scan reads no person ahead', UV,
     "                foreach ($this->counterStore()->unitOwners((int) $pid, (string) $f, array_values($list)) as $pu => $owner) {",
     "                foreach ($this->counterStore()->unitOwners((int) $pid, (string) $f, []) as $pu => $owner) {", CM),
    ('the index of corrected keys never added outside the scan', SCHEMA,
     "            if (!self::alreadyApplied($module, $ix['skipIf'])) $module->query($ix['sql'], []);",
     "", CS),

    # ---- the page ----------------------------------------------------------------------
    ('the counter shown on a survey page', ENGINE,
     '    if(typeof QRID_IS_SURVEY === "undefined" || !QRID_IS_SURVEY || !document.head) return;',
     '    if(!document.head) return;', CD),
    ('a name that is no field name put in the style rule', ENGINE,
     '    var rows = fields.filter(function(f){ return /^[a-z][a-z0-9_]*$/.test(String(f)); })',
     '    var rows = fields.filter(function(f){ return true; })', CD),
    ('a counter box drawn late left as it is', ENGINE,
     '    QRID_lateAttach(function(){ pending = pending.filter(function(f){ return !attach(f); }); return !pending.length; });\n  }\n  if(document.readyState === "loading") document.addEventListener("DOMContentLoaded", boot);\n  else boot();\n}\n/* ---- required validator (@UVREQUIRED)',
     '    pending.filter(function(f){ return !attach(f); });\n  }\n  if(document.readyState === "loading") document.addEventListener("DOMContentLoaded", boot);\n  else boot();\n}\n/* ---- required validator (@UVREQUIRED)', CD),
    # ---- the tag test of 2026-12-12 (COUNTER-n), on every kind of person ----
    ('a number REDCap did not write told as written (COUNTER-1)', UV,
     "                    $this->noteAfterSave($pid, $record, $instrument, ['reason' => 'unwritten'] + $note, $conditions);",
     "                    $this->noteAfterSave($pid, $record, $instrument, $note, $conditions);", RCP),
    ('the numbers of every form in one save again (COUNTER-1)', UV,
     "                $k = $ctx['event_id'] . '|' . $ctx['repeatKey'] . '|' . $ctx['instance'] . '|' . $w['form'];",
     "                $k = 'one';", RCP),
    ('a note of a number kept before it is written (COUNTER-1)', UV,
     "            if ($queued) $queue[$field]['note'] = $note;\n            else $this->noteAfterSave($pid, $record, $instrument, $note, $conditions);",
     "            $this->noteAfterSave($pid, $record, $instrument, $note, $conditions);", RCP),
    ('a paused counter tells the person nothing (COUNTER-3)', UV,
     "            if ($in['state'] === 'counted') {\n                $this->noteAfterSave($pid, $record, $instrument, ['field' => $field, 'type' => 'counter', 'reason' => 'not-given'], $conditions);",
     "            if (false) {\n                $this->noteAfterSave($pid, $record, $instrument, ['field' => $field, 'type' => 'counter', 'reason' => 'not-given'], $conditions);", RCP),
    ('a field that could not be read tells the person nothing (COUNTER-3)', UV,
     "                    if (!array_key_exists('value', $in)) {\n                        // the person who saved hears that no number was given (COUNTER-3)\n                        $this->noteAfterSave(",
     "                    if (!array_key_exists('value', $in)) {\n                        // the person who saved hears that no number was given (COUNTER-3)\n                        if (false) $this->noteAfterSave(", RCP),
    ('a Missing Data Code read as a number held (COUNTER-5)', UV,
     "            if (self::isMissingCode(trim((string) $v), $codes)) continue;\n",
     "", RCP),
    ('a record made since the counter adopts (COUNTER-6)', ASSIGNER,
     "        if ($made === 'yes') return self::out('foreign');",
     "", CP),
    ('the scan reports old numbers a save will adopt (COUNTER-6)', UV,
     "                    && $this->counterAwaitsAdoption($project_id, $field, $rule, $record, $cur)) continue;",
     "                    && false) continue;", RCP),
    ('a number in an entry not counted left unreported (COUNTER-8)', UV,
     "            } elseif ($in['state'] === 'not-counted' && $cur !== '' && $this->counterLooksGiven(",
     "            } elseif (false && $this->counterLooksGiven(", RCP),
    ('only the saved event read for "no longer counted" (COUNTER-9)', UV,
     "        if ($each !== 'record') return false;\n        try {\n            $shape = $this->temporalShape($pid);\n            $here",
     "        return false;\n        try {\n            $shape = $this->temporalShape($pid);\n            $here", RCP),
    ('the repeated hour not read (COUNTER-16)', HISTORY,
     "        $from = $this->foldStart((int) $since, $ts);",
     "        $from = $ts;", RCP),
    ('a row of the repeated hour read as after the number (COUNTER-16)', HISTORY,
     "                if ($v === 'DELETE' || ($starts && $v === 'INSERT' && $this->idField !== null && $this->startOf(isset($row[3]) ? $row[3] : null) !== null)) $unknown = true;\n                continue;",
     "", RCP),
    ('a deadlock never tried again (COUNTER-17)', UV,
     "                        if (!Scan\\DbError::isLockConflict($e)) throw $e;",
     "                        throw $e;", RCP),
    ('START TRANSACTION not asked on MariaDB (COUNTER-14)', UV,
     "            $r = $db->select('SELECT @@in_transaction', []);\n            return isset($r[0][0]) && (string) $r[0][0] === '1';",
     "            return false;", RCP),
    ('every counter reads the record for itself (COUNTER-18)', UV,
     "$in = $this->counterInputs($r, $field, $form, $pid, $record, $event_id, $instance, null, $preOf($form));",
     "$in = $this->counterInputs($r, $field, $form, $pid, $record, $event_id, $instance, null, null);", RCP),
    ('a shared read kept after numbers were written into it (COUNTER-18)', UV,
     "                $this->flushCounterWrites($logMode, $pid, $record, $instrument, $event_id, $instance, $queue);\n                $pre = [];",
     "                $this->flushCounterWrites($logMode, $pid, $record, $instrument, $event_id, $instance, $queue);", CM),
    ('a counter box with no title (COUNTER-13)', ENGINE,
     '    if(el.getAttribute && el.setAttribute && !el.getAttribute("title")) el.setAttribute("title", TITLE);\n',
     '', CD),
    ('a retired number brought back though its record was deleted (COUNTER-11)', ASSIGNER,
     "                    if ((string) call_user_func($deletedOnly, $c['record'], (int) $c['assigned_at']) !== 'no') continue;\n",
     "", CP),
    ('a retired entry brought back under any token (server, COUNTER-11)', STORE,
     "                  AND status = ? AND claim_token = ?',\n                [(string) $to, self::STATUS_REPEAT",
     "                  AND status = ? AND ? IS NOT NULL',\n                [(string) $to, self::STATUS_REPEAT", MYSQL),
]


def run(suite, cwd):
    """The suite's result, or None for the database suite when no server is named."""
    env = None
    if suite == MYSQL:
        if not os.environ.get('UV_DB_HOST'):
            return None
        cmd = [PHP, '-d', 'extension=mysqli', suite]
        env = dict(os.environ, UV_CASES='counter')
    else:
        cmd = [NODE, suite] if suite.endswith('.cjs') else [PHP, suite]
    return subprocess.run(cmd, cwd=cwd, capture_output=True, text=True, encoding='utf-8', errors='replace', env=env)


def check_anchors(base):
    bad = []
    for name, filename, original, replacement, suite in MUTATIONS:
        count = (base / filename).read_text(encoding='utf-8').count(original)
        if count != 1:
            bad.append(f'{name}: the anchor must occur once in {filename}, found {count}')
    return bad


def main():
    bad = check_anchors(ROOT)
    if bad:
        sys.exit('\n'.join(bad))
    if '--check' in sys.argv:
        print(f'counter_mutations: {len(MUTATIONS)} anchors, each found once')
        return
    only = [a for a in sys.argv[1:] if not a.startswith('--')]
    chosen = [m for m in MUTATIONS if not only or any(o in m[0] for o in only)]
    survived = []
    skipped = []
    with tempfile.TemporaryDirectory(prefix='uv-counter-mutations-') as directory:
        copy = Path(directory)
        for folder in ['php', 'js', 'tests', 'data', 'docs', 'site', 'pages']:
            shutil.copytree(ROOT / folder, copy / folder)
        for filename in [UV, 'config.json']:
            shutil.copy2(ROOT / filename, copy / filename)
        # in the copy, so a suite the copy alone breaks stops the run
        for suite in sorted({m[-1] for m in chosen}):
            res = run(suite, copy)
            if res is not None and res.returncode != 0:
                sys.exit(f'{suite} fails in the copy before any mutation:\n{res.stdout[-2000:]}{res.stderr[-2000:]}')
        for name, filename, original, replacement, suite in chosen:
            path = copy / filename
            source = path.read_text(encoding='utf-8')
            path.write_text(source.replace(original, replacement), encoding='utf-8', newline='')
            if filename.endswith('.php'):
                subprocess.run([PHP, '-l', str(path)], check=True, stdout=subprocess.DEVNULL)
            result = run(suite, copy)
            path.write_text(source, encoding='utf-8', newline='')
            if result is None:
                skipped.append(name)
                print(f'skipped (no UV_DB_HOST): {name}')
            elif result.returncode == 0:
                survived.append(name)
                print(f'SURVIVED: {name} ({suite})')
            else:
                print(f'killed: {name}')
    if survived:
        sys.exit(f'counter_mutations: {len(survived)} of {len(chosen)} mutations survived')
    ran = len(chosen) - len(skipped)
    print(f'counter_mutations: {ran} mutations, every one killed' + (f'; {len(skipped)} skipped (no database)' if skipped else ''))


if __name__ == '__main__':
    main()
