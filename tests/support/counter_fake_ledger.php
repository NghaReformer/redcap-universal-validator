<?php
/**
 * The @UVCOUNTER ledger in memory, for tests/counter_php.php and
 * tests/counter_module_php.php. It answers the statements CounterStore sends
 * and nothing else: a statement it does not know fails the test. It keeps the
 * tables' keys (an INSERT on a key already there throws, as InnoDB does) and
 * gives LAST_INSERT_ID(expr) the meaning MySQL gives it. It cannot show two
 * requests at once; tests/mysql/cases/counter.php runs those on real servers.
 */

namespace CounterTest;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

use INSPIRE\UniversalValidator\Scan\ScanDb;
use INSPIRE\UniversalValidator\Scan\ScanStoreUnavailable;

/** The ledger's four tables in memory, answering CounterStore's statements. */
final class CounterFakeDb implements ScanDb
{
    public $def = [];      // "pid|counter" => key_print
    public $counter = [];  // "pid|counter|stratum" => next_seq
    public $entry = [];    // "pid|counter|record|event|instance" => row
    public $unit = [];     // "pid|counter|part|unit" => row
    public $lastId = null;
    public $affected = null;
    /** Statement fragment => \Throwable to throw once when a statement holds it. */
    public $failNext = [];
    /** Whether "SELECT LAST_INSERT_ID()" answers nothing (a driver that lost it). */
    public $noLastId = false;
    public $log = [];

    private function maybeFail($sql)
    {
        foreach ($this->failNext as $frag => $e) {
            if (strpos($sql, $frag) !== false) { unset($this->failNext[$frag]); throw $e; }
        }
    }

    private static function norm($sql) { return preg_replace('/\s+/', ' ', trim($sql)); }

    public function select($sql, array $p = [])
    {
        $sql = self::norm($sql);
        $this->log[] = $sql;
        $this->maybeFail($sql);
        if ($sql === 'SELECT LAST_INSERT_ID()') return $this->noLastId ? [] : [[$this->lastId === null ? '0' : (string) $this->lastId]];
        if (strpos($sql, 'SELECT key_print FROM uv_counter_def ') === 0) {
            $k = $p[0] . '|' . $p[1];
            return isset($this->def[$k]) ? [[$this->def[$k]]] : [];
        }
        if (strpos($sql, 'SELECT seq, repeat_of, status, stratum_key, claim_token, claimed_at, assigned_at, username, source, label FROM uv_counter_entry ') === 0) {
            $k = implode('|', $p);
            if (!isset($this->entry[$k])) return [];
            $r = $this->entry[$k];
            return [[$r['seq'], $r['repeat_of'], $r['status'], $r['stratum_key'], $r['claim_token'], $r['claimed_at'],
                     $r['assigned_at'], $r['username'], $r['source'], $r['label']]];
        }
        if (strpos($sql, 'SELECT record, event_id, instance, seq FROM uv_counter_unit ') === 0) {
            $k = implode('|', $p);
            if (!isset($this->unit[$k])) return [];
            $r = $this->unit[$k];
            return [[$r['record'], (string) $r['event_id'], (string) $r['instance'], $r['seq'] === null ? null : (string) $r['seq']]];
        }
        throw new \LogicException('the fake ledger does not know: ' . $sql);
    }

    public function exec($sql, array $p = [])
    {
        $this->affected = $this->run(self::norm($sql), $p);
    }

    public function execNoCount($sql, array $p = [])
    {
        $this->run(self::norm($sql), $p);
        $this->affected = null;
    }

    public function affected()
    {
        if ($this->affected === null) throw new \LogicException('affected() after execNoCount()');
        return $this->affected;
    }

    public function begin() {}
    public function commit() {}
    public function rollback() {}

    /** The count of the last statement, for a module's "SELECT ROW_COUNT()". */
    private $rowCount = -1;

    /**
     * The module's query(), as ModuleDb sends it: every statement through one
     * entry. CREATE TABLE and the hash-key lock are answered and kept out of
     * the tables; anything else this ledger does not know still fails.
     */
    public function moduleQuery($sql, array $p = [])
    {
        $n = self::norm($sql);
        if ($n === 'SELECT ROW_COUNT()') return [[(string) $this->rowCount]];
        if (strpos($n, 'CREATE TABLE IF NOT EXISTS ') === 0) return [];
        if (strpos($n, 'SELECT GET_LOCK(') === 0 || strpos($n, 'SELECT RELEASE_LOCK(') === 0) return [['1']];
        if (strpos($n, 'SELECT ') === 0) return $this->select($sql, $p);
        $this->rowCount = $this->run($n, $p);
        return [];
    }

    private function run($sql, array $p)
    {
        $this->log[] = $sql;
        $this->maybeFail($sql);
        if (strpos($sql, 'INSERT INTO uv_counter_def ') === 0) {
            $k = $p[0] . '|' . $p[1];
            if (!isset($this->def[$k])) { $this->def[$k] = $p[2]; return 1; }
            return 0;
        }
        if (strpos($sql, 'INSERT INTO uv_counter ') === 0) {
            // VALUES (pid, counter, stratum, LAST_INSERT_ID(from) + 1, now)
            // ON DUPLICATE KEY UPDATE next_seq = LAST_INSERT_ID(next_seq) + 1
            $k = $p[0] . '|' . $p[1] . '|' . $p[2];
            if (!isset($this->counter[$k])) { $this->lastId = (int) $p[3]; $this->counter[$k] = (int) $p[3] + 1; return 1; }
            $this->lastId = $this->counter[$k];
            $this->counter[$k]++;
            return 2;
        }
        if (strpos($sql, 'INSERT INTO uv_counter_entry ') === 0) {
            $k = $p[0] . '|' . $p[1] . '|' . $p[2] . '|' . $p[3] . '|' . $p[4];
            if (isset($this->entry[$k])) throw new ScanStoreUnavailable('Duplicate entry for key PRIMARY');
            $this->entry[$k] = ['seq' => null, 'repeat_of' => null, 'status' => $p[6], 'stratum_key' => $p[5],
                'source' => $p[7], 'username' => $p[8], 'claim_token' => $p[9], 'claimed_at' => (int) $p[10],
                'assigned_at' => 0, 'unit_key' => null, 'label' => null];
            return 1;
        }
        if (strpos($sql, 'UPDATE uv_counter_entry SET seq = ?, status = ?') === 0) {
            list($seq, $status, $now, $unitKey, $label) = $p;
            $k = $p[5] . '|' . $p[6] . '|' . $p[7] . '|' . $p[8] . '|' . $p[9];
            if (!isset($this->entry[$k]) || $this->entry[$k]['status'] !== $p[10] || $this->entry[$k]['claim_token'] !== $p[11]) return 0;
            foreach ($this->entry as $ok => $row) {
                if ($ok !== $k && $row['seq'] !== null && (string) $row['seq'] === (string) $seq
                    && strpos($ok, $p[5] . '|' . $p[6] . '|') === 0 && $row['stratum_key'] === $this->entry[$k]['stratum_key']) {
                    throw new ScanStoreUnavailable('Duplicate entry for key uq_counter_seq');
                }
            }
            $this->entry[$k] = array_merge($this->entry[$k], ['seq' => (string) $seq, 'status' => $status,
                'assigned_at' => $now, 'unit_key' => $unitKey, 'label' => $label]);
            return 1;
        }
        if (strpos($sql, 'UPDATE uv_counter_entry SET repeat_of = ?, status = ?') === 0) {
            list($of, $status, $now, $unitKey, $label) = $p;
            $k = $p[5] . '|' . $p[6] . '|' . $p[7] . '|' . $p[8] . '|' . $p[9];
            if (!isset($this->entry[$k]) || $this->entry[$k]['status'] !== $p[10] || $this->entry[$k]['claim_token'] !== $p[11]) return 0;
            $this->entry[$k] = array_merge($this->entry[$k], ['repeat_of' => (string) $of, 'status' => $status,
                'assigned_at' => $now, 'unit_key' => $unitKey, 'label' => $label]);
            return 1;
        }
        if (strpos($sql, 'DELETE FROM uv_counter_entry ') === 0) {
            $k = $p[0] . '|' . $p[1] . '|' . $p[2] . '|' . $p[3] . '|' . $p[4];
            if (!isset($this->entry[$k])) return 0;
            $r = $this->entry[$k];
            if ($r['status'] !== $p[5] || $r['claim_token'] !== $p[6] || $r['seq'] !== null) return 0;
            unset($this->entry[$k]);
            return 1;
        }
        if (strpos($sql, 'INSERT INTO uv_counter_unit ') === 0) {
            $k = $p[0] . '|' . $p[1] . '|' . $p[2] . '|' . $p[3];
            if (isset($this->unit[$k])) throw new ScanStoreUnavailable('Duplicate entry for key PRIMARY');
            $this->unit[$k] = ['record' => $p[4], 'event_id' => (int) $p[5], 'instance' => (int) $p[6], 'seq' => null];
            return 1;
        }
        if (strpos($sql, 'UPDATE uv_counter_unit SET seq = ?') === 0) {
            $k = $p[1] . '|' . $p[2] . '|' . $p[3] . '|' . $p[4];
            if (!isset($this->unit[$k]) || $this->unit[$k]['seq'] !== null) return 0;
            $this->unit[$k]['seq'] = (int) $p[0];
            return 1;
        }
        if (strpos($sql, 'DELETE FROM uv_counter_unit ') === 0) {
            $k = $p[0] . '|' . $p[1] . '|' . $p[2] . '|' . $p[3];
            if (!isset($this->unit[$k])) return 0;
            $r = $this->unit[$k];
            if ($r['record'] !== $p[4] || $r['event_id'] !== (int) $p[5] || $r['instance'] !== (int) $p[6] || $r['seq'] !== null) return 0;
            unset($this->unit[$k]);
            return 1;
        }
        throw new \LogicException('the fake ledger does not know: ' . $sql);
    }
}

