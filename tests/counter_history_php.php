<?php
/**
 * counter_history_php.php — ValueHistory::endedSince, the question the
 * @UVCOUNTER save asks REDCap's log: was this record deleted, or its id made
 * again for another record, since its number was given?
 *
 * The log here (EndedLog) answers the two statements endedSince sends and
 * nothing else: a statement it does not know fails the test. Rows are
 * [id, pid, pk, event_id, ts, data_values, object_type, event, user,
 * description, sql_log], as tests/writeonce_fake_log.php keeps them.
 *
 * Run:  php tests/counter_history_php.php
 */

if (PHP_SAPI !== 'cli') {
    // A test or a tool, never a page: answer a web request with 404 and stop.
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../php/Autoload.php';
\INSPIRE\UniversalValidator\Autoload::register();

use INSPIRE\UniversalValidator\Scan\ScanDb;
use INSPIRE\UniversalValidator\ValueHistory;

$n = 0;
$fails = 0;
function check($label, $ok)
{
    global $n, $fails;
    $n++;
    if (!$ok) { $fails++; echo "FAIL: $label\n"; }
}

final class EndedLog implements ScanDb
{
    public $rows = [];
    public $table = 'redcap_log_event3';
    public $fail = false;
    public $sql = [];
    public function select($sql, array $params = [])
    {
        $this->sql[] = $sql;
        if (strpos($sql, 'FROM redcap_projects') !== false) return [[$this->table]];
        if ($this->fail) throw new \RuntimeException('down');
        if (strpos($sql, 'FROM ' . $this->table . ' ') === false) throw new \RuntimeException('wrong table');
        if (strpos($sql, "event = 'DELETE' AND event_id IS NULL") !== false && preg_match('/ AND ts >= \? ORDER BY ts DESC LIMIT 1$/', $sql)) {
            list($pid, $pk, $bytes, $ts) = $params;
            foreach ($this->rows as $r) {
                if ($r[1] !== $pid || $r[2] !== $bytes || $r[6] !== 'redcap_data' || $r[7] !== 'DELETE' || $r[3] !== null) continue;
                $d = $r[9];
                if ($d !== null && (stripos($d, 'delete record') === 0 || stripos($d, 'delete all record data for single') === 0
                        || stripos($d, 'delete all data on event') === 0)) continue;
                if (strcmp($r[4], $ts) >= 0 && (!isset($top) || strcmp($r[4], $top) > 0)) $top = (string) $r[4];
            }
            return isset($top) ? [[$top]] : [];
        }
        if (strpos($sql, "event IN ('INSERT', 'DELETE')") !== false && preg_match('/ AND ts >= \? ORDER BY log_event_id \+ 0 DESC LIMIT (\d+)$/', $sql, $m)) {
            list($pid, $pk, $bytes, $ts) = $params;
            $out = [];
            foreach ($this->rows as $r) {
                // pk = ? matches as the collation does; CAST(pk AS BINARY) = ? keeps the case apart
                if ($r[1] !== $pid || strtolower($r[2]) !== strtolower($pk) || $r[2] !== $bytes) continue;
                if ($r[6] !== 'redcap_data' || !in_array($r[7], ['INSERT', 'DELETE'], true) || strcmp($r[4], $ts) < 0) continue;
                $out[] = [(string) $r[0], $r[4], $r[3], $r[5], $r[2], $r[8], $r[7], $r[9], $r[7] === 'DELETE' ? $r[10] : null];
            }
            usort($out, function ($a, $b) { return (int) $b[0] - (int) $a[0]; });
            return array_slice($out, 0, (int) $m[1]);
        }
        throw new \RuntimeException('a statement the log does not know: ' . $sql);
    }
    public function exec($sql, array $params = []) {}
    public function execNoCount($sql, array $params = []) {}
    public function affected() { return 0; }
    public function begin() {}
    public function commit() {}
    public function rollback() {}
}

$utc = new \DateTimeZone('UTC');
$row = function ($id, $pk, $event, $ts, $dv, $verb, $descr = null, $sqlLog = null) {
    return [$id, 149, $pk, $event, $ts, $dv, 'redcap_data', $verb, 'ann', $descr, $sqlLog];
};
$since = (new \DateTimeImmutable('2026-10-01 09:00:00', $utc))->getTimestamp();   // the number was given then
$reader = function (array $rows, array $opts = ['recordIdField' => 'record_id']) use ($utc) {
    $db = new EndedLog();
    $db->rows = $rows;
    return [ValueHistory::forProject($db, 149, [], $utc, $utc, $opts), $db];
};
$create = function ($id, $pk, $ts) use ($row) { return $row($id, $pk, 380, $ts, "record_id = '" . $pk . "',\ndob = '2000-01-01'", 'INSERT', 'Create record'); };

// ---- the whole record ----------------------------------------------------------------
list($h) = $reader([$create(1, 'R1', '20261001090000')]);
check('a record made when it was numbered, nothing since: no', $h->endedSince('R1', $since) === 'no');
list($h) = $reader([$create(1, 'R1', '20261001085959')]);
check('a record made before it was numbered: no', $h->endedSince('R1', $since) === 'no');
list($h) = $reader([$create(1, 'R1', '20261001090000'), $row(2, 'R1', null, '20261002090000', "record_id = 'R1'", 'DELETE', 'Delete record')]);
check('a record deleted since: yes', $h->endedSince('R1', $since) === 'yes');
list($h) = $reader([$row(2, 'R1', null, '20261002090000', "record_id = 'R1'", 'DELETE', 'Delete record (API)')]);
check('a record deleted through the API since: yes', $h->endedSince('R1', $since) === 'yes');
list($h) = $reader([$create(1, 'R1', '20261001090000'), $create(3, 'R1', '20261003090000')]);
check('the id made again since (a delete the log no longer shows): yes', $h->endedSince('R1', $since) === 'yes');
list($h) = $reader([$row(2, 'R1', null, '20260901090000', "record_id = 'R1'", 'DELETE', 'Delete record')]);
check('a delete before the number was given: no', $h->endedSince('R1', $since) === 'no');
list($h) = $reader([$create(1, 'r1', '20261002090000'), $row(2, 'r1', null, '20261002100000', "record_id = 'r1'", 'DELETE', 'Delete record')]);
check('another record whose id differs only in case: no', $h->endedSince('R1', $since) === 'no');
list($h) = $reader([$row(5, '149', null, '20261005090000', '', 'DELETE', 'Erase all data')]);
check('"Erase all data" on the project since: yes', $h->endedSince('R1', $since) === 'yes');
list($h) = $reader([$row(5, '149', null, '20260905090000', '', 'DELETE', 'Erase all data')]);
check('an erase before: no', $h->endedSince('R1', $since) === 'no');
list($h) = $reader([$row(5, '149', null, '20261005090000', "record_id = '149'", 'DELETE', 'Delete record')]);
check('record "149" deleted whole is no erase of the project', $h->endedSince('R1', $since) === 'no');
list($h) = $reader([$row(2, 'R1', null, '20261002090000', "record_id = 'R1'", 'DELETE', 'Some other delete')]);
check('a delete the reader cannot place: unknown', $h->endedSince('R1', $since) === 'unknown');
list($h) = $reader([$row(2, 'R1', 380, '20261002090000', "dob = ''", 'DELETE', 'Delete all record data for single form')]);
check('a form deleted, asked of the whole record: no', $h->endedSince('R1', $since) === 'no');
list($h) = $reader([$row(3, 'R1', 380, '20261003090000', "dob = '2000-01-01'", 'INSERT', 'Create record')]);
check('an INSERT with no record id line is no new record: no', $h->endedSince('R1', $since) === 'no');
list($h) = $reader([$row(3, 'R1', 380, '20261003090000', "dob = '2000-01-01',\nrecord_id = 'R1'", 'INSERT', 'Create record')]);
check('an INSERT whose record id line follows a typed value: unknown', $h->endedSince('R1', $since) === 'unknown');
// REDCap 17.0.6 writes the record id line last when a form save makes the record (wargame 2026-12-03, D2).
$free = ['recordIdField' => 'record_id', 'freeText' => ['record_id' => true, 'notes' => true]];
list($h) = $reader([$row(3, 'R1', 380, '20261003090000', "notes = 'x',\nvisit_complete = '0',\nrecord_id = 'R1'", 'INSERT', 'Create record')], $free);
check('REDCap 17: the record made again since by a form save, its record id line last: yes', $h->endedSince('R1', $since) === 'yes');
list($h) = $reader([$row(3, 'R1', 380, '20261003090000', "dob = '2000-01-01',\nnotes = 'x',\nrecord_id = 'R1'", 'INSERT', 'Create record')], $free);
check('REDCap 17: ... a record id line after a Notes value: unknown', $h->endedSince('R1', $since) === 'unknown');
list($h) = $reader([$row(3, 'R1', 380, '20261003090000', "notes = 'x',\nvisit_complete = '0',\nrecord_id = 'R1'", 'INSERT', 'Update record')], $free);
check('REDCap 17: ... a row not described as making the record: unknown', $h->endedSince('R1', $since) === 'unknown');
// A record whose first save REDCap cut off after the data and before its "Create record" row (wargame
// 2026-12-03, D3, pid 160 record 106): the log holds later saves of it and no INSERT. Nothing ended it.
list($h) = $reader([$row(4, 'R1', 380, '20261003090000', "dob = '2000-01-01'", 'UPDATE', 'Update record'),
    $row(5, 'R1', 380, '20261004090000', "dob = '2000-01-02'", 'UPDATE', 'Update record')], $free);
check('a record with saves logged and no INSERT row (a first save cut off): no', $h->endedSince('R1', $since) === 'no');
list($h) = $reader([$row(3, 'R1', 380, '20261003090000', "dob = '2000-01-01'", 'INSERT', 'Create record')], []);
check('with no record id field named, any INSERT since is a new record: yes', $h->endedSince('R1', $since) === 'yes');

// ---- one instance (each "instance") ------------------------------------------------------
$formFields = ['dob', 'wt'];
list($h) = $reader([$row(2, 'R1', 380, '20261002090000', "[instance = 2],\ndob = '',\nwt = ''", 'DELETE', 'Delete all record data for single form')]);
check('the instance\'s form deleted since: yes', $h->endedSince('R1', $since, 380, 2, $formFields) === 'yes');
check('another instance of that form: no', $h->endedSince('R1', $since, 380, 3, $formFields) === 'no');
check('another event: no', $h->endedSince('R1', $since, 381, 2, $formFields) === 'no');
check('another form of that instance: no', $h->endedSince('R1', $since, 380, 2, ['visit_note']) === 'no');
list($h) = $reader([$row(2, 'R1', 380, '20261002090000', "record_id = 'R1'", 'DELETE', 'Delete all data on event')]);
check('the whole event deleted: yes', $h->endedSince('R1', $since, 380, 2, $formFields) === 'yes');
list($h) = $reader([$row(2, 'R1', null, '20261002090000', "[instance = 2],\ndob = ''", 'DELETE', 'Delete all record data for single form')]);
check('a form delete with no event: unknown', $h->endedSince('R1', $since, 380, 2, $formFields) === 'unknown');

// ---- what cannot be read ----------------------------------------------------------------
list($h, $db) = $reader([]);
$db->fail = true;
check('a log that cannot be read: unknown', $h->endedSince('R1', $since) === 'unknown');
$many = [];
for ($i = 1; $i <= ValueHistory::ENDED_ROWS + 1; $i++) $many[] = $row($i, 'R1', 380, '20261002090000', "dob = ''", 'DELETE', 'Delete all record data for single form');
list($h) = $reader($many);
check('more rows since than the reader reads: unknown', $h->endedSince('R1', $since) === 'unknown');
list($h, $db) = $reader([]);
$h->endedSince('R1', $since);
check('two statements, both bounded and by the record', count($db->sql) === 3 && strpos($db->sql[1], 'LIMIT 1') !== false
    && strpos($db->sql[2], 'LIMIT ' . (ValueHistory::ENDED_ROWS + 1)) !== false);

echo "counter_history_php: $n checks, $fails failure(s)\n";
exit($fails ? 1 : 0);
