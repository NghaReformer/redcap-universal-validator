<?php
/**
 * The @UVCOUNTER ledger in memory, for tests/counter_php.php and
 * tests/counter_module_php.php. It answers the statements CounterStore sends
 * and nothing else: a statement it does not know fails the test. It keeps the
 * tables' keys (an INSERT or UPDATE onto a key already there throws, with
 * errno 1062, as InnoDB does), gives LAST_INSERT_ID(expr) and GREATEST the
 * meaning MySQL gives them, and answers UNIX_TIMESTAMP() from $clock. It
 * cannot show two requests at once; tests/mysql/cases/counter.php runs those
 * on real servers.
 */

namespace CounterTest;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

use INSPIRE\UniversalValidator\Scan\ScanDb;

/** A duplicate key, as the framework reports it: errno 1062 and the server's sentence. */
final class FakeDuplicateKey extends \RuntimeException
{
    public function __construct($key)
    {
        parent::__construct("Duplicate entry 'x' for key '" . $key . "'", 1062);
    }
}

/** The ledger's four tables in memory, answering CounterStore's statements. */
final class CounterFakeDb implements ScanDb
{
    public $def = [];      // "pid|counter" => ['key_print', 'config_print', 'adopt_below']
    public $counter = [];  // "pid|counter|stratum" => next_seq
    public $entry = [];    // "pid|counter|record|event|instance" => row (retired = 0)
    public $retired = [];  // list of rows, each with 'k' (the live key it had) and 'mark'
    public $unit = [];     // "pid|counter|part|unit" => row
    public $group = [];    // "pid|group_id" => token
    public $lastId = null;
    public $affected = null;
    /** Statement fragment => \Throwable to throw once when a statement holds it. */
    public $failNext = [];
    /** Whether "SELECT LAST_INSERT_ID()" answers nothing (a driver that lost it). */
    public $noLastId = false;
    /** What "SELECT LAST_INSERT_ID()" answers instead, as a connection the upsert did not set would. */
    public $staleLastId = null;
    /** What "SELECT @@autocommit" answers. */
    public $autocommit = '1';
    /** What "SELECT @@in_transaction" answers (MariaDB: START TRANSACTION leaves autocommit at 1). */
    public $inTransaction = '0';
    /** What "VERSION()" answers: @@in_transaction is asked on MariaDB only. */
    public $version = '10.11.18-MariaDB';
    /** The database's clock (UNIX_TIMESTAMP()): a callable, or the time in $now. */
    public $clock = null;
    public $now = 1000;
    public $log = [];

    private function dbNow()
    {
        return $this->clock !== null ? (int) call_user_func($this->clock) : (int) $this->now;
    }

    private function maybeFail($sql)
    {
        foreach ($this->failNext as $frag => $e) {
            if (strpos($sql, $frag) !== false) { unset($this->failNext[$frag]); throw $e; }
        }
    }

    private static function norm($sql) { return preg_replace('/\s+/', ' ', trim($sql)); }

    private function entryRow(array $r)
    {
        return [$r['seq'], $r['repeat_of'], $r['status'], $r['stratum_key'], $r['claim_token'], (string) $r['claimed_at'],
                (string) $r['assigned_at'], $r['username'], $r['source'], $r['label'], (string) $this->dbNow(), $r['unit_key']];
    }

    public function select($sql, array $p = [])
    {
        $sql = self::norm($sql);
        $this->log[] = $sql;
        $this->maybeFail($sql);
        if ($sql === 'SELECT LAST_INSERT_ID()') {
            if ($this->staleLastId !== null) return [[(string) $this->staleLastId]];
            return $this->noLastId ? [] : [[$this->lastId === null ? '0' : (string) $this->lastId]];
        }
        if ($sql === 'SELECT @@autocommit, VERSION()') return [[$this->autocommit, $this->version]];
        if ($sql === 'SELECT @@in_transaction') return [[$this->inTransaction]];
        if (strpos($sql, 'SELECT key_print, config_print, adopt_below, created_at FROM uv_counter_def ') === 0) {
            $k = $p[0] . '|' . $p[1];
            if (!isset($this->def[$k])) return [];
            $d = $this->def[$k];
            return [[$d['key_print'], $d['config_print'], (string) $d['adopt_below'], (string) (isset($d['created_at']) ? $d['created_at'] : 0)]];
        }
        if (strpos($sql, 'SELECT 1 FROM uv_counter_entry WHERE project_id = ? AND counter_id = ? LIMIT 1') === 0) {
            $pre = $p[0] . '|' . $p[1] . '|';
            foreach ($this->entry as $k => $r) if (strpos($k, $pre) === 0) return [['1']];
            foreach ($this->retired as $r) if (strpos($r['k'], $pre) === 0) return [['1']];
            return [];
        }
        if (strpos($sql, 'SELECT seq, repeat_of, status, stratum_key, claim_token, claimed_at, assigned_at, username, source, label, UNIX_TIMESTAMP(), unit_key FROM uv_counter_entry ') === 0) {
            $k = implode('|', $p);
            return isset($this->entry[$k]) ? [$this->entryRow($this->entry[$k])] : [];
        }
        if (strpos($sql, 'SELECT counter_id, record, event_id, instance, seq, repeat_of, status, stratum_key, claim_token, claimed_at, assigned_at, username, source, label, UNIX_TIMESTAMP(), unit_key FROM uv_counter_entry ') === 0) {
            $nc = substr_count(substr($sql, 0, strpos($sql, ') AND record IN')), '?') - 1;
            $pid = (string) $p[0];
            $counters = array_map('strval', array_slice($p, 1, $nc));
            $records = array_map('strval', array_slice($p, 1 + $nc));
            $out = [];
            foreach ($this->entry as $k => $r) {
                $parts = explode('|', $k);
                if ($parts[0] !== $pid || !in_array($parts[1], $counters, true) || !in_array($parts[2], $records, true)) continue;
                $out[] = array_merge([$parts[1], $parts[2], $parts[3], $parts[4]], array_slice($this->entryRow($r), 0, 10), [(string) $this->dbNow(), $r['unit_key']]);
            }
            return $out;
        }
        if (strpos($sql, 'SELECT MAX(retired) FROM uv_counter_entry ') === 0) {
            $k = implode('|', $p);
            $top = null;
            foreach ($this->retired as $r) if ($r['k'] === $k && ($top === null || $r['mark'] > $top)) $top = $r['mark'];
            return [[$top === null ? null : (string) $top]];
        }
        if (strpos($sql, 'SELECT token FROM uv_counter_group ') === 0) {
            $k = $p[0] . '|' . $p[1];
            return isset($this->group[$k]) ? [[$this->group[$k]]] : [];
        }
        if (strpos($sql, 'SELECT u.part, u.unit_key, u.record, u.event_id, u.instance, u.seq, u.retired, e.unit_key FROM uv_counter_unit u LEFT JOIN uv_counter_entry e ') === 0) {
            // unitOwners: each person asked for, with the person its owner's live entry names now
            $out = [];
            for ($i = 2; $i + 1 < count($p); $i += 2) {
                $k = $p[0] . '|' . $p[1] . '|' . $p[$i] . '|' . $p[$i + 1];
                if (!isset($this->unit[$k])) continue;
                $u = $this->unit[$k];
                $ek = $p[0] . '|' . $p[1] . '|' . $u['record'] . '|' . $u['event_id'] . '|' . $u['instance'];
                $names = ($u['retired'] === 0 && isset($this->entry[$ek])) ? $this->entry[$ek]['unit_key'] : null;
                $out[] = [$p[$i], $p[$i + 1], $u['record'], (string) $u['event_id'], (string) $u['instance'],
                          $u['seq'] === null ? null : (string) $u['seq'], (string) $u['retired'], $names];
            }
            return $out;
        }
        if (strpos($sql, 'SELECT record, event_id, instance, status, assigned_at, claim_token FROM uv_counter_entry ') === 0) {
            list($pid, $counter, $stratum, $label, $s1, $s2) = $p;
            $out = [];
            foreach ($this->entry as $k => $r) {
                $parts = explode('|', $k);
                if ($parts[0] !== (string) $pid || $parts[1] !== (string) $counter) continue;
                if ($r['stratum_key'] !== $stratum || $r['label'] !== $label || !in_array($r['status'], [$s1, $s2], true)) continue;
                $out[] = [$parts[2], $parts[3], $parts[4], $r['status'], (string) $r['assigned_at'], (string) $r['claim_token']];
                if (count($out) >= 3) break;
            }
            return $out;
        }
        if (strpos($sql, 'SELECT record, event_id, instance, retired, assigned_at, claim_token FROM uv_counter_entry ') === 0) {
            list($pid, $counter, $stratum, $label, $status) = $p;
            $out = [];
            foreach ($this->retired as $r) {
                $parts = explode('|', $r['k']);
                if ($parts[0] !== (string) $pid || $parts[1] !== (string) $counter || (int) $parts[4] !== 0) continue;
                if ($r['stratum_key'] !== $stratum || $r['label'] !== $label || $r['status'] !== $status) continue;
                $out[] = [$parts[2], $parts[3], $parts[4], (string) $r['mark'], (string) $r['assigned_at'], (string) $r['claim_token']];
                if (count($out) >= 3) break;
            }
            return $out;
        }
        if (strpos($sql, 'SELECT record, event_id, instance, seq, retired FROM uv_counter_unit ') === 0) {
            $k = implode('|', $p);
            if (!isset($this->unit[$k])) return [];
            $r = $this->unit[$k];
            return [[$r['record'], (string) $r['event_id'], (string) $r['instance'], $r['seq'] === null ? null : (string) $r['seq'], (string) $r['retired']]];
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

    /** Whether number $seq of stratum $stratum is held by an entry of the counter other than $self (uq_counter_seq). */
    private function seqTaken($pre, $stratum, $seq, $self)
    {
        foreach ($this->entry as $k => $r) {
            if ($k !== $self && strpos($k, $pre) === 0 && $r['seq'] !== null && (string) $r['seq'] === (string) $seq && $r['stratum_key'] === $stratum) return true;
        }
        foreach ($this->retired as $r) {
            if (strpos($r['k'], $pre) === 0 && $r['seq'] !== null && (string) $r['seq'] === (string) $seq && $r['stratum_key'] === $stratum) return true;
        }
        return false;
    }

    private function run($sql, array $p)
    {
        $this->log[] = $sql;
        $this->maybeFail($sql);
        if (strpos($sql, 'INSERT INTO uv_counter_def ') === 0) {
            $k = $p[0] . '|' . $p[1];
            if (!isset($this->def[$k])) { $this->def[$k] = ['key_print' => $p[2], 'config_print' => $p[3], 'adopt_below' => (int) $p[4], 'created_at' => (int) $p[5]]; return 1; }
            return 0;
        }
        if (strpos($sql, 'UPDATE uv_counter_def SET config_print = ?') === 0) {
            $k = $p[1] . '|' . $p[2];
            if (!isset($this->def[$k]) || $this->def[$k]['config_print'] !== $p[3]) return 0;
            $this->def[$k]['config_print'] = $p[0];
            return 1;
        }
        if (strpos($sql, 'INSERT INTO uv_counter ') === 0) {
            // VALUES (pid, counter, stratum, LAST_INSERT_ID(start) + 1, now)
            // ON DUPLICATE KEY UPDATE next_seq = LAST_INSERT_ID(GREATEST(next_seq, start)) + 1
            $k = $p[0] . '|' . $p[1] . '|' . $p[2];
            if (!isset($this->counter[$k])) { $this->lastId = (int) $p[3]; $this->counter[$k] = (int) $p[3] + 1; return 1; }
            $this->lastId = max($this->counter[$k], (int) $p[5]);
            $this->counter[$k] = $this->lastId + 1;
            return 2;
        }
        if (strpos($sql, 'INSERT INTO uv_counter_entry ') === 0) {
            $k = $p[0] . '|' . $p[1] . '|' . $p[2] . '|' . $p[3] . '|' . $p[4];
            if (isset($this->entry[$k])) throw new FakeDuplicateKey('PRIMARY');
            $this->entry[$k] = ['seq' => null, 'repeat_of' => null, 'status' => $p[6], 'stratum_key' => $p[5],
                'source' => $p[7], 'username' => $p[8], 'claim_token' => $p[9], 'claimed_at' => $this->dbNow(),
                'assigned_at' => 0, 'unit_key' => null, 'label' => null];
            return 1;
        }
        if (strpos($sql, 'UPDATE uv_counter_entry e JOIN uv_counter_unit u ') === 0) {
            list($part, $unit, $seq, $status, $now, $unitKey, $label, $useq) = $p;
            $pre = $p[8] . '|' . $p[9] . '|';
            $k = $p[8] . '|' . $p[9] . '|' . $p[10] . '|' . $p[11] . '|' . $p[12];
            $uk = $p[8] . '|' . $p[9] . '|' . $part . '|' . $unit;
            if (!isset($this->entry[$k]) || $this->entry[$k]['status'] !== $p[13] || $this->entry[$k]['claim_token'] !== $p[14]) return 0;
            if (!isset($this->unit[$uk])) return 0;
            $u = $this->unit[$uk];
            if ($u['record'] !== (string) $p[10] || $u['event_id'] !== (int) $p[11] || $u['instance'] !== (int) $p[12] || $u['seq'] !== null || $u['retired'] !== 0) return 0;
            if ($this->seqTaken($pre, $this->entry[$k]['stratum_key'], $seq, $k)) throw new FakeDuplicateKey('uq_counter_seq');
            $this->entry[$k] = array_merge($this->entry[$k], ['seq' => (string) $seq, 'status' => $status,
                'assigned_at' => $now, 'unit_key' => $unitKey, 'label' => $label]);
            $this->unit[$uk]['seq'] = (int) $useq;
            return 2;
        }
        if (strpos($sql, 'UPDATE uv_counter_entry SET seq = ?, status = ?') === 0) {
            list($seq, $status, $now, $unitKey, $label) = $p;
            $pre = $p[5] . '|' . $p[6] . '|';
            $k = $p[5] . '|' . $p[6] . '|' . $p[7] . '|' . $p[8] . '|' . $p[9];
            if (!isset($this->entry[$k]) || $this->entry[$k]['status'] !== $p[10] || $this->entry[$k]['claim_token'] !== $p[11]) return 0;
            if ($this->seqTaken($pre, $this->entry[$k]['stratum_key'], $seq, $k)) throw new FakeDuplicateKey('uq_counter_seq');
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
        if (strpos($sql, 'UPDATE uv_counter_entry SET retired = ?, status = ?') === 0) {
            list($mark, $status) = $p;
            $k = $p[2] . '|' . $p[3] . '|' . $p[4] . '|' . $p[5] . '|' . $p[6];
            if (!isset($this->entry[$k]) || $this->entry[$k]['status'] === $p[7] || $this->entry[$k]['claim_token'] !== (string) $p[8]) return 0;
            foreach ($this->retired as $r) if ($r['k'] === $k && $r['mark'] === (int) $mark) throw new FakeDuplicateKey('PRIMARY');
            $row = $this->entry[$k];
            $row['status'] = $status;
            $row['k'] = $k;
            $row['mark'] = (int) $mark;
            $this->retired[] = $row;
            unset($this->entry[$k]);
            return 1;
        }
        if (strpos($sql, 'UPDATE uv_counter_unit SET retired = ?') === 0) {
            $n = 0;
            foreach ($this->unit as $uk => $u) {
                if (strpos($uk, $p[1] . '|' . $p[2] . '|') !== 0) continue;
                if ($u['record'] !== (string) $p[3] || $u['event_id'] !== (int) $p[4] || $u['instance'] !== (int) $p[5] || $u['retired'] !== 0) continue;
                $this->unit[$uk]['retired'] = (int) $p[0];
                $n++;
            }
            return $n;
        }
        if (strpos($sql, 'UPDATE uv_counter_entry SET record = ?, retired = 0') === 0) {
            list($to, $sRepeat, $sAssigned, $pid, $counter, $from, $event, $instance, $mark, $sDeleted, $token) = $p;
            $k = $pid . '|' . $counter . '|' . $from . '|' . $event . '|' . $instance;
            $live = $pid . '|' . $counter . '|' . $to . '|' . $event . '|' . $instance;
            foreach ($this->retired as $i => $r) {
                if ($r['k'] !== $k || $r['mark'] !== (int) $mark || $r['status'] !== $sDeleted || $r['claim_token'] !== (string) $token) continue;
                if (isset($this->entry[$live])) throw new FakeDuplicateKey('PRIMARY');
                $row = $r;
                unset($row['k'], $row['mark']);
                $row['status'] = $row['seq'] === null ? $sRepeat : $sAssigned;
                $this->entry[$live] = $row;
                array_splice($this->retired, $i, 1);
                return 1;
            }
            return 0;
        }
        if (strpos($sql, 'UPDATE uv_counter_unit SET record = ?, retired = 0') === 0) {
            $n = 0;
            foreach ($this->unit as $uk => $u) {
                if (strpos($uk, $p[1] . '|' . $p[2] . '|') !== 0) continue;
                if ($u['record'] !== (string) $p[3] || $u['event_id'] !== (int) $p[4] || $u['instance'] !== (int) $p[5] || $u['retired'] !== (int) $p[6]) continue;
                $this->unit[$uk]['record'] = (string) $p[0];
                $this->unit[$uk]['retired'] = 0;
                $n++;
            }
            return $n;
        }
        if (strpos($sql, 'UPDATE uv_counter_entry SET record = ?') === 0) {
            $from = $p[1] . '|' . $p[2] . '|' . $p[3] . '|' . $p[4] . '|' . $p[5];
            $to = $p[1] . '|' . $p[2] . '|' . $p[0] . '|' . $p[4] . '|' . $p[5];
            if (!isset($this->entry[$from]) || !in_array($this->entry[$from]['status'], [$p[6], $p[7]], true)
                || $this->entry[$from]['claim_token'] !== (string) $p[8]) return 0;
            if (isset($this->entry[$to])) throw new FakeDuplicateKey('PRIMARY');
            $this->entry[$to] = $this->entry[$from];
            unset($this->entry[$from]);
            return 1;
        }
        if (strpos($sql, 'UPDATE uv_counter_unit SET record = ?') === 0) {
            $n = 0;
            foreach ($this->unit as $uk => $u) {
                if (strpos($uk, $p[1] . '|' . $p[2] . '|') !== 0) continue;
                if ($u['record'] !== (string) $p[3] || $u['event_id'] !== (int) $p[4] || $u['instance'] !== (int) $p[5] || $u['retired'] !== 0) continue;
                $this->unit[$uk]['record'] = (string) $p[0];
                $n++;
            }
            return $n;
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
            if (isset($this->unit[$k])) throw new FakeDuplicateKey('PRIMARY');
            $this->unit[$k] = ['record' => (string) $p[4], 'event_id' => (int) $p[5], 'instance' => (int) $p[6], 'seq' => null, 'retired' => 0];
            return 1;
        }
        if (strpos($sql, 'UPDATE uv_counter_unit SET seq = ?') === 0) {
            $k = $p[1] . '|' . $p[2] . '|' . $p[3] . '|' . $p[4];
            if (!isset($this->unit[$k]) || $this->unit[$k]['seq'] !== null) return 0;
            $this->unit[$k]['seq'] = (int) $p[0];
            return 1;
        }
        if (strpos($sql, 'DELETE FROM uv_counter_unit ') === 0 && strpos($sql, 'AND NOT EXISTS (SELECT 1 FROM uv_counter_entry e ') !== false) {
            // dropUnit: the owner lets go of the person, numbered or not, unless
            // another live entry (of the same stratum, when the part is one) names them
            $k = $p[0] . '|' . $p[1] . '|' . $p[2] . '|' . $p[3];
            if (!isset($this->unit[$k])) return 0;
            $r = $this->unit[$k];
            if ($r['record'] !== (string) $p[4] || $r['event_id'] !== (int) $p[5] || $r['instance'] !== (int) $p[6] || $r['retired'] !== 0) return 0;
            $inPart = isset($p[13]);
            foreach ($this->entry as $ek => $e) {
                $parts = explode('|', $ek);
                if ($parts[0] !== (string) $p[7] || $parts[1] !== (string) $p[8] || $e['unit_key'] !== $p[9]) continue;
                if ($parts[2] === (string) $p[10] && (int) $parts[3] === (int) $p[11] && (int) $parts[4] === (int) $p[12]) continue;
                if ($inPart && $e['stratum_key'] !== $p[13]) continue;
                return 0;
            }
            unset($this->unit[$k]);
            return 1;
        }
        if (strpos($sql, 'UPDATE uv_counter_entry SET unit_key = ?') === 0) {
            $k = $p[1] . '|' . $p[2] . '|' . $p[3] . '|' . $p[4] . '|' . $p[5];
            if (!isset($this->entry[$k]) || !in_array($this->entry[$k]['status'], [$p[6], $p[7]], true)
                || $this->entry[$k]['claim_token'] !== (string) $p[8]) return 0;
            if ($this->entry[$k]['unit_key'] === $p[0]) return 0;
            $this->entry[$k]['unit_key'] = $p[0];
            return 1;
        }
        if (strpos($sql, 'INSERT INTO uv_counter_group ') === 0) {
            $k = $p[0] . '|' . $p[1];
            if (isset($this->group[$k])) throw new FakeDuplicateKey('PRIMARY');
            foreach ($this->group as $gk => $tok) {
                if (strpos($gk, $p[0] . '|') === 0 && $tok === (string) $p[2]) throw new FakeDuplicateKey('uq_counter_group_token');
            }
            $this->group[$k] = (string) $p[2];
            return 1;
        }
        if (strpos($sql, 'DELETE FROM uv_counter_unit ') === 0) {
            $k = $p[0] . '|' . $p[1] . '|' . $p[2] . '|' . $p[3];
            if (!isset($this->unit[$k])) return 0;
            $r = $this->unit[$k];
            if ($r['record'] !== (string) $p[4] || $r['event_id'] !== (int) $p[5] || $r['instance'] !== (int) $p[6] || $r['seq'] !== null) return 0;
            unset($this->unit[$k]);
            return 1;
        }
        throw new \LogicException('the fake ledger does not know: ' . $sql);
    }
}
