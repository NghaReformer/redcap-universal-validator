<?php
namespace INSPIRE\UniversalValidator\Scan;

use INSPIRE\UniversalValidator\Logic;

/**
 * The @UVCOUNTER ledger: which record, event or instance holds which number
 * of which counter, and the next number of each counter and stratum.
 *
 * THE LEDGER IS THE RECORD OF TRUTH; THE FIELD HOLDS A COPY. A number is given
 * once, on the server, after REDCap has written the record
 * (UniversalValidator::assignCounters), and never given again: a deleted
 * record, a voided entry or a failed save leaves a gap, never a reused number.
 * An entry whose record was deleted, or whose record id now names another
 * record, is retired (retire): it keeps its number, so uq_counter_seq still
 * holds it, and its place is free for the record that has the id now.
 *
 * NO GAP LOCKS, NO SELECT ... FOR UPDATE. Every write is one statement under
 * InnoDB's row lock, as SqlScanStore::allocateSeq is, for the reason it gives:
 * a gap lock on a row that does not exist yet is not portable across the four
 * database servers this module supports. Who may number an entry is settled by
 * a claim row (claimEntry), and who may number a person by a unit row
 * (claimUnit). Each is an insert whose row count says whether this request won;
 * a duplicate key is a lost race, any other error (a deadlock, a lock wait)
 * an error. A person's number is written to the entry and to its unit in one
 * statement (assignWithUnit), fenced by the claim token and by who owns the
 * person, so a request that lost either writes nothing.
 *
 * THE DATABASE'S CLOCK times a claim (claimed_at, and 'db_now' in entry()),
 * so web servers whose clocks differ agree on when a claim is stale.
 *
 * Keys. A stratum (the counter's group, event, arm, user and "with" values)
 * and a unit (the "key" values of one person) are kept as the first 16 bytes
 * of an HMAC-SHA-256, keyed with the module's secret and the project id, so
 * the tables hold no "key" or "with" value in clear. The message hashed is
 * the values' bytes, each with its length (canon), so text that is not
 * UTF-8 is a value of its own too. A counter remembers which secret made its
 * keys (key_print): under another secret every key would differ, the counter
 * would start again at its first number and hand out numbers already given,
 * so it is paused instead (def). It remembers the settings that decide where
 * a number goes in the same way (config_print).
 *
 * What is kept in clear: the record id, the event and instance, the user name
 * of the save that numbered an entry, and the text written into the field
 * (label), which holds the group's name when "format" has {dag}.
 *
 * PHP 7.4: no constructor promotion, no match, no enums.
 */
final class CounterStore
{
    const STATUS_CLAIMING = 'claiming';
    const STATUS_ASSIGNED = 'assigned';
    const STATUS_REPEAT   = 'repeat';
    const STATUS_VOID     = 'void';
    const STATUS_DELETED  = 'deleted';

    const SOURCE_SAVE    = 'save';
    const SOURCE_CATCHUP = 'catch-up';
    const SOURCE_STAFF   = 'staff';
    /** An entry made from a number the field held before the counter gave one (adopt). */
    const SOURCE_ADOPTED = 'adopted';

    /** The part of a unit row under "distinct":"counter": every stratum shares one. */
    const NO_PART = "\0\0\0\0\0\0\0\0\0\0\0\0\0\0\0\0";

    /** Largest first number ("from"), as the tag's checker allows it. */
    const MAX_FROM = \INSPIRE\UniversalValidator\AnnotationRules::MAX_COUNTER_FROM;

    /** The shortest secret taken: the module's is 64 hex characters (UniversalValidator::hmacKey). */
    const SECRET_MIN = 32;

    /** How many retired values retire() tries for one place: after the first, each is past the largest one there. */
    const RETIRE_TRIES = 8;

    /** Longest group token (groupToken): a unique group name, or "#" and the group id. */
    const GROUP_TOKEN_BYTES = 120;

    /** Most entries findByLabel() returns: more than one gone record is no answer anyway. */
    const LABEL_MATCHES = 3;

    /** Records per statement in entries(). */
    const ENTRIES_BATCH = 200;

    /** @var ScanDb */
    private $db;

    public function __construct(ScanDb $db)
    {
        $this->db = $db;
    }

    // -- keys ----------------------------------------------------------------

    /**
     * Eight hex characters that name $secret and say nothing else about it.
     * Stored with each counter, so a changed secret is noticed (def).
     */
    public static function keyPrintOf($secret)
    {
        return substr(hash('sha256', 'uv-counter-key-id|' . (string) $secret), 0, 8);
    }

    /**
     * Sixteen hex characters that name a counter's settings: the ones that
     * decide where a number goes ("each", "scope", "with", "key",
     * "distinct", "caseSensitive"), as the caller gives them. Not keyed:
     * the settings are in the data dictionary anyway.
     */
    public static function configPrintOf(array $settings)
    {
        ksort($settings);
        return substr(hash('sha256', 'uv-counter-config|' . self::canon($settings)), 0, 16);
    }

    /**
     * The stratum key of $parts in counter $counter of project $pid: 16 raw
     * bytes. $parts maps each part of the stratum to its value, e.g.
     * ['dag' => '12', 'with' => ['2', '35-44']]; the order of the keys does
     * not matter, the order inside "with" does (it is the order of the tag).
     * A counter with no parts has one stratum.
     */
    public static function stratumKey($secret, $pid, $counter, array $parts)
    {
        ksort($parts);
        return self::hash($secret, $pid, "stratum\0" . (string) $counter . "\0" . self::canon($parts));
    }

    /**
     * The unit key of one person in counter $counter: 16 raw bytes of the
     * key values, each in lookup form (unitValue). Null when any value is
     * blank: a person with a blank key is not counted yet.
     *
     * @param string[] $values the "key" fields' values, in the tag's order
     */
    public static function unitKey($secret, $pid, $counter, array $values, $caseSensitive = false, array $marks = [])
    {
        $norm = [];
        foreach (array_values($values) as $i => $v) {
            $u = self::unitValue($v, $caseSensitive, isset($marks[$i]) ? $marks[$i] : null);
            if ($u === null) return null;
            $norm[] = $u;
        }
        if (!$norm) return null;
        return self::hash($secret, $pid, "unit\0" . (string) $counter . "\0" . self::canon($norm));
    }

    /**
     * One "key" value in the form two are compared in: trimmed, A-Z folded
     * unless $caseSensitive, a number in number form when the field holds
     * numbers ($mark 'point' or 'comma'), as @UVUNIQUE compares
     * (Logic::lookupKey). Null for a blank value, or for anything that is
     * not text.
     */
    public static function unitValue($value, $caseSensitive = false, $mark = null)
    {
        if (!is_scalar($value)) return null;
        $value = (string) $value;
        if (Logic::lookupTrim($value) === '') return null;
        return Logic::lookupKey($value, !$caseSensitive, $mark);
    }

    private static function hash($secret, $pid, $message)
    {
        if (!is_string($secret) || strlen($secret) < self::SECRET_MIN) {
            // Never an unkeyed fallback (Hmac::raw gives the reason).
            throw new \RuntimeException('no key is available, so a counter cannot number anything');
        }
        return substr(hash_hmac('sha256', $message, $secret . '|counter|' . (int) $pid, true), 0, 16);
    }

    /**
     * One spelling per value, read as bytes: a string is "s<length>:" and its
     * bytes, an integer "i<digits>;", a list or map "a<count>{" and its keys
     * and values "}", true and false "b1" and "b0", null "n". JSON was used
     * before, and turned every value that is not UTF-8 into null, so two such
     * people were one.
     */
    private static function canon($v)
    {
        if (is_array($v)) {
            $s = 'a' . count($v) . '{';
            foreach ($v as $k => $x) $s .= self::canon($k) . self::canon($x);
            return $s . '}';
        }
        if (is_int($v)) return 'i' . $v . ';';
        if (is_bool($v)) return $v ? 'b1' : 'b0';
        if ($v === null) return 'n';
        $v = (string) $v;
        return 's' . strlen($v) . ':' . $v;
    }

    // -- the counter ---------------------------------------------------------

    /**
     * Whether counter $counter of $pid may number now, read first and made
     * on its first call: ['state' => 'ok' | 'paused-key' | 'paused-config',
     * 'adoptBelow' => int].
     *
     * paused-key: the counter was started under another secret.
     * paused-config: its settings ($configPrint) are not the ones it gave
     * numbers under; settings changed before it gave any are taken.
     * adoptBelow: computed once, by $adoptBelow(), when the counter is made:
     * one more than the largest number the field held then. Those numbers
     * are adopted (the caller's adopt path), and none below it is ever given.
     */
    public function def($pid, $counter, $keyPrint, $configPrint, callable $adoptBelow, $now)
    {
        $row = $this->defRow($pid, $counter);
        if ($row === null) {
            $below = (int) call_user_func($adoptBelow);
            if ($below < 0) $below = 0;
            $this->db->execNoCount('INSERT INTO ' . Schema::table('counter_def') . ' (project_id, counter_id, key_print, config_print, adopt_below, created_at)
                VALUES (?, ?, ?, ?, ?, ?) ON DUPLICATE KEY UPDATE project_id = project_id',
                [(int) $pid, (string) $counter, (string) $keyPrint, (string) $configPrint, $below, (int) $now]);
            $row = $this->defRow($pid, $counter);
            if ($row === null) throw new ScanStoreUnavailable('the counter definition could not be read back');
        }
        $out = ['state' => 'ok', 'adoptBelow' => $row['adoptBelow'], 'createdAt' => $row['createdAt']];
        if ($row['keyPrint'] !== (string) $keyPrint) {
            $out['state'] = 'paused-key';
        } elseif ($row['configPrint'] !== (string) $configPrint) {
            if ($this->hasEntries($pid, $counter)) {
                $out['state'] = 'paused-config';
            } else {
                // Nothing given under the old settings: the new ones are taken.
                $this->db->execNoCount('UPDATE ' . Schema::table('counter_def') . ' SET config_print = ?
                    WHERE project_id = ? AND counter_id = ? AND config_print = ?',
                    [(string) $configPrint, (int) $pid, (string) $counter, $row['configPrint']]);
            }
        }
        return $out;
    }

    /**
     * What counter $counter's definition says, without making it or taking
     * new settings: null when it was never made, else 'ok', 'paused-key'
     * (another secret) or 'paused-config' (other settings, and numbers
     * given). For the audit and the scan, which only read.
     */
    public function defState($pid, $counter, $keyPrint, $configPrint)
    {
        $row = $this->defRow($pid, $counter);
        if ($row === null) return null;
        if ($row['keyPrint'] !== (string) $keyPrint) return 'paused-key';
        if ($row['configPrint'] !== (string) $configPrint && $this->hasEntries($pid, $counter)) return 'paused-config';
        return 'ok';
    }

    /**
     * What a counter adopts, for the audit and the scan, without making it:
     * ['adoptBelow' => int, 'createdAt' => int, unix time the counter was
     * made], or null when it was never made.
     */
    public function adoptInfo($pid, $counter)
    {
        $row = $this->defRow($pid, $counter);
        return $row === null ? null : ['adoptBelow' => $row['adoptBelow'], 'createdAt' => $row['createdAt']];
    }

    /** The definition row of a counter, or null. */
    private function defRow($pid, $counter)
    {
        $r = $this->db->select('SELECT key_print, config_print, adopt_below, created_at FROM ' . Schema::table('counter_def') . '
            WHERE project_id = ? AND counter_id = ?', [(int) $pid, (string) $counter]);
        if (!isset($r[0][0])) return null;
        return ['keyPrint' => (string) $r[0][0], 'configPrint' => (string) $r[0][1], 'adoptBelow' => (int) $r[0][2],
                'createdAt' => isset($r[0][3]) ? (int) $r[0][3] : 0];
    }

    /** Whether counter $counter has any entry: a claim, a number, a retired one. */
    private function hasEntries($pid, $counter)
    {
        $r = $this->db->select('SELECT 1 FROM ' . Schema::table('counter_entry') . '
            WHERE project_id = ? AND counter_id = ? LIMIT 1', [(int) $pid, (string) $counter]);
        return (bool) $r;
    }

    /**
     * The next number of counter $counter in stratum $stratum: $start on its
     * first call, then one more each call, and never less than $start (a
     * "from" raised later moves every stratum up to it). One statement,
     * atomic under the row lock (SqlScanStore::allocateSeq).
     * LAST_INSERT_ID(expr) is read on the same connection that wrote it.
     */
    public function allocate($pid, $counter, $stratum, $start, $now)
    {
        $start = (int) $start;
        // One past MAX_FROM: a field that held the largest number "from" takes
        // (MAX_FROM) before the counter was made starts the counter after it.
        if ($start < 0 || $start > self::MAX_FROM + 1) throw new \InvalidArgumentException('a counter starts at 0 to ' . (self::MAX_FROM + 1));
        $this->db->execNoCount('INSERT INTO ' . Schema::table('counter') . '
            (project_id, counter_id, stratum_key, next_seq, created_at) VALUES (?, ?, ?, LAST_INSERT_ID(?) + 1, ?)
            ON DUPLICATE KEY UPDATE next_seq = LAST_INSERT_ID(GREATEST(next_seq, ?)) + 1',
            [(int) $pid, (string) $counter, (string) $stratum, $start, (int) $now, $start]);
        $r = $this->db->select('SELECT LAST_INSERT_ID()', []);
        if (!isset($r[0][0]) || $r[0][0] === null || $r[0][0] === '' || !ctype_digit((string) $r[0][0])) {
            // Never a guess: a number that may repeat is what this class exists to prevent.
            throw new ScanStoreUnavailable('the counter did not report the number it gave');
        }
        $seq = (int) $r[0][0];
        // A number below the start is no number this statement gave (another
        // statement on the connection moved LAST_INSERT_ID): never written.
        if ($seq < $start) throw new ScanStoreUnavailable('the counter reported a number below its start');
        return $seq;
    }

    // -- entries ---------------------------------------------------------------

    /**
     * The ledger entry of one record, event and instance, or null; a retired
     * entry is none:
     * ['seq' => ?int, 'repeat_of' => ?int, 'status', 'stratum_key', 'claim_token',
     *  'claimed_at' => int, 'assigned_at' => int, 'username', 'source', 'label' => ?string,
     *  'db_now' => int, the database's clock as it read the row,
     *  'unit_key' => ?string, the person the entry numbered or repeats ("key")].
     */
    public function entry($pid, $counter, $record, $event, $instance)
    {
        $r = $this->db->select('SELECT seq, repeat_of, status, stratum_key, claim_token, claimed_at, assigned_at, username, source, label,
                UNIX_TIMESTAMP(), unit_key
            FROM ' . Schema::table('counter_entry') . '
            WHERE project_id = ? AND counter_id = ? AND record = ? AND event_id = ? AND instance = ? AND retired = 0',
            [(int) $pid, (string) $counter, (string) $record, (int) $event, (int) $instance]);
        if (!$r) return null;
        $row = $r[0];
        return [
            'seq' => ($row[0] === null || $row[0] === '') ? null : (int) $row[0],
            'repeat_of' => ($row[1] === null || $row[1] === '') ? null : (int) $row[1],
            'status' => (string) $row[2],
            'stratum_key' => (string) $row[3],
            'claim_token' => (string) $row[4],
            'claimed_at' => (int) $row[5],
            'assigned_at' => (int) $row[6],
            'username' => (string) $row[7],
            'source' => (string) $row[8],
            'label' => ($row[9] === null) ? null : (string) $row[9],
            'db_now' => (int) $row[10],
            'unit_key' => (!isset($row[11]) || $row[11] === null || $row[11] === '') ? null : (string) $row[11],
        ];
    }

    /**
     * Every entry of counters $counters for records $records, none retired,
     * as entry() gives each, with 'counter', 'record', 'event_id' and
     * 'instance' too: one statement per ENTRIES_BATCH records, through the
     * primary key (the scan reads ahead with it).
     *
     * @param string[] $counters
     * @param string[] $records
     * @return array[]
     */
    public function entries($pid, array $counters, array $records)
    {
        $counters = array_values(array_unique(array_map('strval', $counters)));
        $records = array_values(array_unique(array_map('strval', $records)));
        if (!$counters || !$records) return [];
        $out = [];
        foreach (array_chunk($records, self::ENTRIES_BATCH) as $chunk) {
            $rows = $this->db->select('SELECT counter_id, record, event_id, instance, seq, repeat_of, status, stratum_key, claim_token,
                    claimed_at, assigned_at, username, source, label, UNIX_TIMESTAMP(), unit_key
                FROM ' . Schema::table('counter_entry') . '
                WHERE project_id = ? AND counter_id IN (' . implode(', ', array_fill(0, count($counters), '?')) . ')
                  AND record IN (' . implode(', ', array_fill(0, count($chunk), '?')) . ') AND retired = 0',
                array_merge([(int) $pid], $counters, $chunk));
            foreach ($rows ?: [] as $row) {
                $out[] = [
                    'counter' => (string) $row[0], 'record' => (string) $row[1],
                    'event_id' => (int) $row[2], 'instance' => (int) $row[3],
                    'seq' => ($row[4] === null || $row[4] === '') ? null : (int) $row[4],
                    'repeat_of' => ($row[5] === null || $row[5] === '') ? null : (int) $row[5],
                    'status' => (string) $row[6], 'stratum_key' => (string) $row[7], 'claim_token' => (string) $row[8],
                    'claimed_at' => (int) $row[9], 'assigned_at' => (int) $row[10], 'username' => (string) $row[11],
                    'source' => (string) $row[12], 'label' => $row[13] === null ? null : (string) $row[13],
                    'db_now' => (int) $row[14],
                    'unit_key' => (!isset($row[15]) || $row[15] === null || $row[15] === '') ? null : (string) $row[15],
                ];
            }
        }
        return $out;
    }

    /**
     * Claim the entry of one record, event and instance for this request:
     * true when this request now holds it, false when the entry was already
     * there (another request numbers it, or numbered it). The claim holds no
     * number yet. $token fences the later writes of this claim. The claim is
     * timed by the database's clock.
     */
    public function claimEntry($pid, $counter, $record, $event, $instance, $stratum, $username, $source, $token, $now)
    {
        self::fits($record, 400, 'record id');
        self::fits($username, 255, 'user name');
        // A plain INSERT: it either adds the row or fails. "ON DUPLICATE KEY
        // UPDATE x = x" would say 1 for a row already there on a connection
        // opened with CLIENT_FOUND_ROWS, and INSERT IGNORE would cut a value
        // that is too long instead of refusing it. Only a duplicate key is a
        // lost race, and only when the row there is not this claim's own (an
        // error after the row went in); a deadlock or a lock wait is an error.
        try {
            $this->db->exec('INSERT INTO ' . Schema::table('counter_entry') . '
                (project_id, counter_id, record, event_id, instance, stratum_key, seq, repeat_of, status, source,
                 username, claim_token, claimed_at, assigned_at, unit_key, retired)
                VALUES (?, ?, ?, ?, ?, ?, NULL, NULL, ?, ?, ?, ?, UNIX_TIMESTAMP(), 0, NULL, 0)',
                [(int) $pid, (string) $counter, (string) $record, (int) $event, (int) $instance, (string) $stratum,
                 self::STATUS_CLAIMING, (string) $source, (string) $username, (string) $token]);
            if ($this->db->affected() === 1) return true;
        } catch (\Throwable $e) {
            if (!DbError::isDuplicateKey($e)) throw $e;
        }
        $there = $this->entry($pid, $counter, $record, $event, $instance);
        return $there !== null && $there['status'] === self::STATUS_CLAIMING && $there['claim_token'] === (string) $token;
    }

    /** Refuse a value longer than its column, rather than let any server cut it. */
    private static function fits($value, $bytes, $what)
    {
        if (strlen((string) $value) > $bytes) {
            throw new \InvalidArgumentException('a ' . $what . ' longer than ' . $bytes . ' bytes cannot be counted');
        }
    }

    /** Throws when $label does not fit the entry's label column (checked before a number is taken). */
    public static function fitsLabel($label)
    {
        self::fits($label, 400, 'number text');
    }

    /**
     * Number a claimed entry: $seq, status assigned, $label the text the
     * field gets (null: the number itself). False when the claim is
     * no longer this request's ($token), which leaves $seq given to nobody:
     * a gap, never a second holder. A $seq another entry of the stratum
     * holds is refused by uq_counter_seq, and throws.
     */
    public function assign($pid, $counter, $record, $event, $instance, $token, $seq, $unitKey, $label, $now)
    {
        if ($label !== null) self::fits($label, 400, 'number text');
        $this->db->exec('UPDATE ' . Schema::table('counter_entry') . '
            SET seq = ?, status = ?, assigned_at = ?, unit_key = ?, label = ?
            WHERE project_id = ? AND counter_id = ? AND record = ? AND event_id = ? AND instance = ? AND retired = 0
              AND status = ? AND claim_token = ?',
            [(int) $seq, self::STATUS_ASSIGNED, (int) $now, $unitKey, $label,
             (int) $pid, (string) $counter, (string) $record, (int) $event, (int) $instance,
             self::STATUS_CLAIMING, (string) $token]);
        return $this->db->affected() === 1;
    }

    /**
     * Number a claimed entry and the person it owns in one statement: the
     * entry gets $seq as assign() gives it, and unit $unit gets $seq, only
     * while this request still holds the claim ($token) and the unit is
     * still this entry's and holds no number. Both rows change, or neither:
     * false leaves $seq a gap. A multi-table UPDATE counts both rows.
     */
    public function assignWithUnit($pid, $counter, $record, $event, $instance, $token, $seq, $part, $unit, $label, $now)
    {
        if ($label !== null) self::fits($label, 400, 'number text');
        $this->db->exec('UPDATE ' . Schema::table('counter_entry') . ' e JOIN ' . Schema::table('counter_unit') . ' u
              ON u.project_id = e.project_id AND u.counter_id = e.counter_id AND u.part = ? AND u.unit_key = ?
             AND u.record = e.record AND u.event_id = e.event_id AND u.instance = e.instance AND u.seq IS NULL AND u.retired = 0
            SET e.seq = ?, e.status = ?, e.assigned_at = ?, e.unit_key = ?, e.label = ?, u.seq = ?
            WHERE e.project_id = ? AND e.counter_id = ? AND e.record = ? AND e.event_id = ? AND e.instance = ? AND e.retired = 0
              AND e.status = ? AND e.claim_token = ?',
            [(string) $part, (string) $unit, (int) $seq, self::STATUS_ASSIGNED, (int) $now, (string) $unit, $label, (int) $seq,
             (int) $pid, (string) $counter, (string) $record, (int) $event, (int) $instance,
             self::STATUS_CLAIMING, (string) $token]);
        return $this->db->affected() === 2;
    }

    /**
     * Mark a claimed entry as a repeat of number $of: the person was counted
     * before, in another record or instance. $label is the text the field
     * gets, or null when it stays blank ("repeat":"none"). A repeat holds no number of its
     * own (seq stays NULL), so uq_counter_seq never sees it.
     */
    public function markRepeat($pid, $counter, $record, $event, $instance, $token, $of, $unitKey, $label, $now)
    {
        if ($label !== null) self::fits($label, 400, 'number text');
        $this->db->exec('UPDATE ' . Schema::table('counter_entry') . '
            SET repeat_of = ?, status = ?, assigned_at = ?, unit_key = ?, label = ?
            WHERE project_id = ? AND counter_id = ? AND record = ? AND event_id = ? AND instance = ? AND retired = 0
              AND status = ? AND claim_token = ?',
            [(int) $of, self::STATUS_REPEAT, (int) $now, $unitKey, $label,
             (int) $pid, (string) $counter, (string) $record, (int) $event, (int) $instance,
             self::STATUS_CLAIMING, (string) $token]);
        return $this->db->affected() === 1;
    }

    /**
     * Give back a claim that holds no number yet, so the next save tries
     * again. Fenced by $token: a claim taken over by someone else stays.
     */
    public function releaseClaim($pid, $counter, $record, $event, $instance, $token)
    {
        $this->db->exec('DELETE FROM ' . Schema::table('counter_entry') . '
            WHERE project_id = ? AND counter_id = ? AND record = ? AND event_id = ? AND instance = ? AND retired = 0
              AND status = ? AND claim_token = ? AND seq IS NULL',
            [(int) $pid, (string) $counter, (string) $record, (int) $event, (int) $instance,
             self::STATUS_CLAIMING, (string) $token]);
        return $this->db->affected() === 1;
    }

    /**
     * Retire the entry of one record, event and instance: its record was
     * deleted, or its record id now names another record. It becomes
     * "deleted" under a retired value of its own (a time, a second later for
     * each try that finds the value taken), so it keeps its number and frees
     * the place; the person it numbered (its unit) follows it. A claim is
     * never retired: a request is numbering it. False when there was no such
     * entry to retire.
     *
     * $token is the claim token of the entry that was judged (entry()): only
     * that entry is retired. Between the read and this write another save
     * may have retired it and numbered the record made again; without the
     * token this UPDATE found that new entry and retired a number just given
     * (the race of 2026-12-14, tests/mysql/cases/counter.php part 5). Every
     * entry gets a token of 8 random bytes when it is claimed, so the token
     * names one entry.
     */
    public function retire($pid, $counter, $record, $event, $instance, $now, $token)
    {
        $t = Schema::table('counter_entry');
        $mark = max(1, (int) $now);
        for ($i = 0; $i < self::RETIRE_TRIES; $i++) {
            if ($i > 0) {
                // That value is taken: one past the largest this place holds, so a
                // record deleted and made again many times in one second finds a
                // free one at once (one second later each try ran out after
                // RETIRE_TRIES deletes within a second).
                $r = $this->db->select('SELECT MAX(retired) FROM ' . $t . '
                    WHERE project_id = ? AND counter_id = ? AND record = ? AND event_id = ? AND instance = ?',
                    [(int) $pid, (string) $counter, (string) $record, (int) $event, (int) $instance]);
                $top = isset($r[0][0]) && $r[0][0] !== null && $r[0][0] !== '' ? (int) $r[0][0] : 0;
                $mark = max($mark + 1, $top + 1);
            }
            try {
                $this->db->exec('UPDATE ' . $t . ' SET retired = ?, status = ?
                    WHERE project_id = ? AND counter_id = ? AND record = ? AND event_id = ? AND instance = ? AND retired = 0
                      AND status <> ? AND claim_token = ?',
                    [$mark, self::STATUS_DELETED, (int) $pid, (string) $counter, (string) $record, (int) $event, (int) $instance,
                     self::STATUS_CLAIMING, (string) $token]);
            } catch (\Throwable $e) {
                // That place was retired at this very time before: the next second.
                if (DbError::isDuplicateKey($e)) continue;
                throw $e;
            }
            if ($this->db->affected() !== 1) return false;
            $this->db->exec('UPDATE ' . Schema::table('counter_unit') . ' SET retired = ?
                WHERE project_id = ? AND counter_id = ? AND record = ? AND event_id = ? AND instance = ? AND retired = 0',
                [$mark, (int) $pid, (string) $counter, (string) $record, (int) $event, (int) $instance]);
            return true;
        }
        throw new ScanStoreUnavailable('the counter entry could not be retired');
    }

    /**
     * The entries of a stratum that hold text $label in the field, at most
     * LABEL_MATCHES: ['record', 'event_id' => int, 'instance' => int,
     * 'status', 'assigned_at' => int, 'claim_token'], numbered or repeats,
     * none retired.
     */
    public function findByLabel($pid, $counter, $stratum, $label)
    {
        $r = $this->db->select('SELECT record, event_id, instance, status, assigned_at, claim_token FROM ' . Schema::table('counter_entry') . '
            WHERE project_id = ? AND counter_id = ? AND stratum_key = ? AND label = ? AND retired = 0
              AND status IN (?, ?) LIMIT ' . self::LABEL_MATCHES,
            [(int) $pid, (string) $counter, (string) $stratum, (string) $label, self::STATUS_ASSIGNED, self::STATUS_REPEAT]);
        $out = [];
        foreach ($r ?: [] as $row) {
            $out[] = ['record' => (string) $row[0], 'event_id' => (int) $row[1], 'instance' => (int) $row[2], 'status' => (string) $row[3],
                      'assigned_at' => isset($row[4]) ? (int) $row[4] : 0,
                      'claim_token' => isset($row[5]) ? (string) $row[5] : ''];
        }
        return $out;
    }

    /**
     * The retired entries of a stratum, of a whole record or event (instance
     * 0), that hold text $label, at most LABEL_MATCHES: ['record', 'event_id'
     * => int, 'instance' => int, 'retired' => int, 'assigned_at' => int,
     * 'claim_token']. Found through ix_label.
     */
    public function findRetiredByLabel($pid, $counter, $stratum, $label)
    {
        $r = $this->db->select('SELECT record, event_id, instance, retired, assigned_at, claim_token FROM ' . Schema::table('counter_entry') . '
            WHERE project_id = ? AND counter_id = ? AND stratum_key = ? AND label = ? AND retired > 0 AND status = ? AND instance = 0
            LIMIT ' . self::LABEL_MATCHES,
            [(int) $pid, (string) $counter, (string) $stratum, (string) $label, self::STATUS_DELETED]);
        $out = [];
        foreach ($r ?: [] as $row) {
            $out[] = ['record' => (string) $row[0], 'event_id' => (int) $row[1], 'instance' => (int) $row[2], 'retired' => (int) $row[3],
                      'assigned_at' => (int) $row[4], 'claim_token' => (string) $row[5]];
        }
        return $out;
    }

    /**
     * Bring back a retired entry of record $from as the live entry of record
     * $to, with the person it owned: the record was renamed to $to, and its
     * old id was used for a new record whose save retired the entry before
     * $to was saved (COUNTER-11). Fenced by the retired value and the claim
     * token of the entry that was found. False when it is no longer there,
     * or $to holds an entry there already.
     */
    public function reviveEntry($pid, $counter, $from, $to, $event, $instance, $mark, $token)
    {
        self::fits($to, 400, 'record id');
        try {
            $this->db->exec('UPDATE ' . Schema::table('counter_entry') . ' SET record = ?, retired = 0, status = IF(seq IS NULL, ?, ?)
                WHERE project_id = ? AND counter_id = ? AND record = ? AND event_id = ? AND instance = ? AND retired = ?
                  AND status = ? AND claim_token = ?',
                [(string) $to, self::STATUS_REPEAT, self::STATUS_ASSIGNED, (int) $pid, (string) $counter, (string) $from, (int) $event, (int) $instance,
                 (int) $mark, self::STATUS_DELETED, (string) $token]);
        } catch (\Throwable $e) {
            if (DbError::isDuplicateKey($e)) return false;
            throw $e;
        }
        if ($this->db->affected() !== 1) return false;
        $this->db->exec('UPDATE ' . Schema::table('counter_unit') . ' SET record = ?, retired = 0
            WHERE project_id = ? AND counter_id = ? AND record = ? AND event_id = ? AND instance = ? AND retired = ?',
            [(string) $to, (int) $pid, (string) $counter, (string) $from, (int) $event, (int) $instance, (int) $mark]);
        return true;
    }

    /**
     * Move a numbered entry from record $from to record $to (the record was
     * renamed), with the person it owns. False when there was no such entry,
     * or $to holds an entry there already. $token is the claim token of the
     * entry that was judged (findByLabel): an entry made at $from since then
     * is another one and stays (retire() says why).
     */
    public function moveEntry($pid, $counter, $from, $to, $event, $instance, $token)
    {
        self::fits($to, 400, 'record id');
        try {
            $this->db->exec('UPDATE ' . Schema::table('counter_entry') . ' SET record = ?
                WHERE project_id = ? AND counter_id = ? AND record = ? AND event_id = ? AND instance = ? AND retired = 0
                  AND status IN (?, ?) AND claim_token = ?',
                [(string) $to, (int) $pid, (string) $counter, (string) $from, (int) $event, (int) $instance,
                 self::STATUS_ASSIGNED, self::STATUS_REPEAT, (string) $token]);
        } catch (\Throwable $e) {
            if (DbError::isDuplicateKey($e)) return false;
            throw $e;
        }
        if ($this->db->affected() !== 1) return false;
        $this->db->exec('UPDATE ' . Schema::table('counter_unit') . ' SET record = ?
            WHERE project_id = ? AND counter_id = ? AND record = ? AND event_id = ? AND instance = ? AND retired = 0',
            [(string) $to, (int) $pid, (string) $counter, (string) $from, (int) $event, (int) $instance]);
        return true;
    }

    // -- units (distinct "key") ----------------------------------------------------

    /**
     * Claim unit $unit of counter $counter for one record, event and
     * instance: true when this request now owns the person, false when
     * someone counted them before.
     */
    public function claimUnit($pid, $counter, $part, $unit, $record, $event, $instance)
    {
        self::fits($record, 400, 'record id');
        try {
            $this->db->exec('INSERT INTO ' . Schema::table('counter_unit') . '
                (project_id, counter_id, part, unit_key, record, event_id, instance, seq, retired)
                VALUES (?, ?, ?, ?, ?, ?, ?, NULL, 0)',
                [(int) $pid, (string) $counter, (string) $part, (string) $unit, (string) $record, (int) $event, (int) $instance]);
            if ($this->db->affected() === 1) return true;
        } catch (\Throwable $e) {
            // Only a duplicate key is someone else's person (claimEntry).
            if (!DbError::isDuplicateKey($e)) throw $e;
        }
        return false;
    }

    /**
     * Who owns unit $unit, or null: ['record', 'event_id' => int,
     * 'instance' => int, 'seq' => ?int, 'retired' => int]. A null seq means
     * the owner is still being numbered, or failed part way. A retired owner
     * is the entry of a deleted record: the person keeps its number.
     */
    public function unitOwner($pid, $counter, $part, $unit)
    {
        $r = $this->db->select('SELECT record, event_id, instance, seq, retired FROM ' . Schema::table('counter_unit') . '
            WHERE project_id = ? AND counter_id = ? AND part = ? AND unit_key = ?',
            [(int) $pid, (string) $counter, (string) $part, (string) $unit]);
        if (!$r) return null;
        return [
            'record' => (string) $r[0][0],
            'event_id' => (int) $r[0][1],
            'instance' => (int) $r[0][2],
            'seq' => ($r[0][3] === null || $r[0][3] === '') ? null : (int) $r[0][3],
            'retired' => (int) $r[0][4],
        ];
    }

    /** Units per statement in unitOwners(). */
    const UNITS_BATCH = 100;

    /**
     * Who owns each of $units of counter $counter, as unitOwner() gives one,
     * plus 'owner_unit': the person the owner's entry names now (its
     * unit_key; null for a retired owner, or an entry that names nobody). It
     * differs from the unit when the owner's "key" was corrected and another
     * entry still names the person (dropUnit kept them). "part|unit" (raw
     * bytes) => owner, every unit asked for, null when nobody owns it. One
     * statement per UNITS_BATCH units, each found through the primary keys
     * (the scan reads ahead with it).
     *
     * @param array[] $units list of [part, unit_key]
     * @return array
     */
    public function unitOwners($pid, $counter, array $units)
    {
        $out = [];
        foreach ($units as $u) $out[(string) $u[0] . '|' . (string) $u[1]] = null;
        foreach (array_chunk(array_keys($out), self::UNITS_BATCH) as $chunk) {
            $where = [];
            $params = [(int) $pid, (string) $counter];
            foreach ($chunk as $k) {
                $where[] = '(u.part = ? AND u.unit_key = ?)';
                $params[] = substr($k, 0, 16);
                $params[] = substr($k, 17);
            }
            $rows = $this->db->select('SELECT u.part, u.unit_key, u.record, u.event_id, u.instance, u.seq, u.retired, e.unit_key
                FROM ' . Schema::table('counter_unit') . ' u
                LEFT JOIN ' . Schema::table('counter_entry') . ' e
                  ON e.project_id = u.project_id AND e.counter_id = u.counter_id AND e.record = u.record
                 AND e.event_id = u.event_id AND e.instance = u.instance AND e.retired = 0 AND u.retired = 0
                WHERE u.project_id = ? AND u.counter_id = ? AND (' . implode(' OR ', $where) . ')', $params);
            foreach ($rows ?: [] as $row) {
                $out[(string) $row[0] . '|' . (string) $row[1]] = [
                    'record' => (string) $row[2], 'event_id' => (int) $row[3], 'instance' => (int) $row[4],
                    'seq' => ($row[5] === null || $row[5] === '') ? null : (int) $row[5], 'retired' => (int) $row[6],
                    'owner_unit' => ($row[7] === null || $row[7] === '') ? null : (string) $row[7],
                ];
            }
        }
        return $out;
    }

    /** Record the number of the person who owns unit $unit. Only once: a set number stays. */
    public function setUnitSeq($pid, $counter, $part, $unit, $seq)
    {
        $this->db->exec('UPDATE ' . Schema::table('counter_unit') . ' SET seq = ?
            WHERE project_id = ? AND counter_id = ? AND part = ? AND unit_key = ? AND seq IS NULL',
            [(int) $seq, (int) $pid, (string) $counter, (string) $part, (string) $unit]);
        return $this->db->affected() === 1;
    }

    /** Give back a unit whose owner holds no number, so the next save tries again. */
    public function releaseUnit($pid, $counter, $part, $unit, $record, $event, $instance)
    {
        $this->db->exec('DELETE FROM ' . Schema::table('counter_unit') . '
            WHERE project_id = ? AND counter_id = ? AND part = ? AND unit_key = ?
              AND record = ? AND event_id = ? AND instance = ? AND seq IS NULL',
            [(int) $pid, (string) $counter, (string) $part, (string) $unit, (string) $record, (int) $event, (int) $instance]);
        return $this->db->affected() === 1;
    }

    /**
     * Let go of person $unit, numbered or not, when the entry of one record,
     * event and instance owns them and no other entry names them: its "key"
     * was corrected, so that value no longer names whoever it numbered, and
     * the next record of that value is someone counted for the first time.
     * While another entry still names the person (a repeat saved before the
     * correction), the person keeps the number, so the next record of that
     * value repeats it as that entry does; the audit reports that entry
     * (holder-changed). Another entry names the person within the same part
     * only: with "distinct":"stratum" the part is the stratum. Found through
     * ix_unit. False when the person stays.
     */
    public function dropUnit($pid, $counter, $part, $unit, $record, $event, $instance)
    {
        $inPart = (string) $part === self::NO_PART ? '' : ' AND e.stratum_key = ?';
        $params = [(int) $pid, (string) $counter, (string) $part, (string) $unit, (string) $record, (int) $event, (int) $instance,
                   (int) $pid, (string) $counter, (string) $unit, (string) $record, (int) $event, (int) $instance];
        if ($inPart !== '') $params[] = (string) $part;
        $this->db->exec('DELETE FROM ' . Schema::table('counter_unit') . '
            WHERE project_id = ? AND counter_id = ? AND part = ? AND unit_key = ?
              AND record = ? AND event_id = ? AND instance = ? AND retired = 0
              AND NOT EXISTS (SELECT 1 FROM ' . Schema::table('counter_entry') . ' e
                  WHERE e.project_id = ? AND e.counter_id = ? AND e.unit_key = ? AND e.retired = 0
                    AND (e.record <> ? OR e.event_id <> ? OR e.instance <> ?)' . $inPart . ')',
            $params);
        return $this->db->affected() === 1;
    }

    /**
     * Record that the entry of one record, event and instance, numbered or a
     * repeat, now names person $unit: its "key" was corrected. The audit
     * reads it back (key-changed) when that person holds another number.
     * $token is the claim token of the entry that was read: an entry made
     * at the same place since then is another one (retire() says why).
     */
    public function setEntryUnit($pid, $counter, $record, $event, $instance, $unit, $token)
    {
        $this->db->exec('UPDATE ' . Schema::table('counter_entry') . ' SET unit_key = ?
            WHERE project_id = ? AND counter_id = ? AND record = ? AND event_id = ? AND instance = ? AND retired = 0
              AND status IN (?, ?) AND claim_token = ?',
            [(string) $unit, (int) $pid, (string) $counter, (string) $record, (int) $event, (int) $instance,
             self::STATUS_ASSIGNED, self::STATUS_REPEAT, (string) $token]);
        return true;
    }

    // -- groups ("scope":"dag") -----------------------------------------------

    /**
     * The text that stands for Data Access Group $groupId in a counter's
     * strata, for good. REDCap makes a group's unique name from its name,
     * so renaming the group renames it ("edge_rename" became
     * "edge_site_moved" on pid 160, 2026-12-08), and a stratum keyed by that
     * name would start the group's count again at "from". The token is the
     * unique name the group had when a counter of the project first saw it,
     * so counters that began before this token existed go on as they were;
     * once another group holds that text, "#" and the group id. Made with
     * one insert under (project_id, group_id) and a unique token, so two
     * saves that see a group at once agree. Null when it cannot be read.
     */
    public function groupToken($pid, $groupId, $name, $now)
    {
        $groupId = (int) $groupId;
        $t = Schema::table('counter_group');
        $read = function () use ($t, $pid, $groupId) {
            $r = $this->db->select('SELECT token FROM ' . $t . ' WHERE project_id = ? AND group_id = ?', [(int) $pid, $groupId]);
            return isset($r[0][0]) && $r[0][0] !== null ? (string) $r[0][0] : null;
        };
        $have = $read();
        if ($have !== null) return $have;
        $name = (string) $name;
        foreach ([$name, '#' . $groupId] as $token) {
            if ($token === '' || strlen($token) > self::GROUP_TOKEN_BYTES) continue;
            try {
                $this->db->exec('INSERT INTO ' . $t . ' (project_id, group_id, token, created_at) VALUES (?, ?, ?, ?)',
                    [(int) $pid, $groupId, $token, (int) $now]);
                if ($this->db->affected() === 1) return $token;
            } catch (\Throwable $e) {
                if (!DbError::isDuplicateKey($e)) throw $e;
            }
            // Another save made this group's token first, or another group holds this text.
            $have = $read();
            if ($have !== null) return $have;
        }
        return null;
    }
}
