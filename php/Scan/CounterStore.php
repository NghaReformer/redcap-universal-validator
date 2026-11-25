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
 *
 * NO GAP LOCKS, NO SELECT ... FOR UPDATE. Every write is one statement under
 * InnoDB's row lock, as SqlScanStore::allocateSeq is, for the reason it gives:
 * a gap lock on a row that does not exist yet is not portable across the four
 * database servers this module supports. Who may number an entry is settled by
 * a claim row (claimEntry), and who may number a person by a unit row
 * (claimUnit). Each is an insert whose row count says whether this request won.
 *
 * Keys. A stratum (the counter's group, event, arm, user and "with" values)
 * and a unit (the "key" values of one person) are kept as the first 16 bytes
 * of an HMAC-SHA-256, keyed with the module's secret and the project id, so
 * the tables hold no study value in clear. A counter remembers which secret
 * made its keys (key_print): under another secret every key would differ, the
 * counter would start again at its first number and hand out numbers already
 * given, so it is paused instead (defOf).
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

    /** The part of a unit row under "distinct":"counter": every stratum shares one. */
    const NO_PART = "\0\0\0\0\0\0\0\0\0\0\0\0\0\0\0\0";

    /** Largest first number ("from"), as the tag's checker allows it. */
    const MAX_FROM = \INSPIRE\UniversalValidator\AnnotationRules::MAX_COUNTER_FROM;

    /** The shortest secret taken: the module's is 64 hex characters (UniversalValidator::hmacKey). */
    const SECRET_MIN = 32;

    /** @var ScanDb */
    private $db;

    public function __construct(ScanDb $db)
    {
        $this->db = $db;
    }

    // -- keys ----------------------------------------------------------------

    /**
     * Eight hex characters that name $secret and say nothing else about it.
     * Stored with each counter, so a changed secret is noticed (defOf).
     */
    public static function keyPrintOf($secret)
    {
        return substr(hash('sha256', 'uv-counter-key-id|' . (string) $secret), 0, 8);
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

    /** Canonical JSON of a part map or value list: one spelling per value. */
    private static function canon(array $v)
    {
        $s = json_encode($v, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR);
        return is_string($s) ? $s : '';
    }

    // -- the counter ---------------------------------------------------------

    /**
     * Whether counter $counter of $pid may number under $keyPrint: 'ok', or
     * 'paused' when it was started under another secret. The first call for a
     * counter records $keyPrint.
     */
    public function defOf($pid, $counter, $keyPrint, $now)
    {
        $t = Schema::table('counter_def');
        $this->db->execNoCount('INSERT INTO ' . $t . ' (project_id, counter_id, key_print, created_at)
            VALUES (?, ?, ?, ?) ON DUPLICATE KEY UPDATE project_id = project_id',
            [(int) $pid, (string) $counter, (string) $keyPrint, (int) $now]);
        $r = $this->db->select('SELECT key_print FROM ' . $t . ' WHERE project_id = ? AND counter_id = ?',
            [(int) $pid, (string) $counter]);
        if (!isset($r[0][0])) throw new ScanStoreUnavailable('the counter definition could not be read back');
        return (string) $r[0][0] === (string) $keyPrint ? 'ok' : 'paused';
    }

    /**
     * The next number of counter $counter in stratum $stratum: $from on its
     * first call, then one more each call. One statement, atomic under the
     * row lock (SqlScanStore::allocateSeq). LAST_INSERT_ID(expr) is read on
     * the same connection that wrote it.
     */
    public function allocate($pid, $counter, $stratum, $from, $now)
    {
        $from = (int) $from;
        if ($from < 0 || $from > self::MAX_FROM) throw new \InvalidArgumentException('a counter starts at 0 to ' . self::MAX_FROM);
        $this->db->execNoCount('INSERT INTO ' . Schema::table('counter') . '
            (project_id, counter_id, stratum_key, next_seq, created_at) VALUES (?, ?, ?, LAST_INSERT_ID(?) + 1, ?)
            ON DUPLICATE KEY UPDATE next_seq = LAST_INSERT_ID(next_seq) + 1',
            [(int) $pid, (string) $counter, (string) $stratum, $from, (int) $now]);
        $r = $this->db->select('SELECT LAST_INSERT_ID()', []);
        if (!isset($r[0][0]) || $r[0][0] === null || $r[0][0] === '') {
            // Never a guess: a number that may repeat is what this class exists to prevent.
            throw new ScanStoreUnavailable('the counter did not report the number it gave');
        }
        return (int) $r[0][0];
    }

    // -- entries ---------------------------------------------------------------

    /**
     * The ledger entry of one record, event and instance, or null:
     * ['seq' => ?int, 'repeat_of' => ?int, 'status', 'stratum_key', 'claim_token',
     *  'claimed_at' => int, 'assigned_at' => int, 'username', 'source', 'label' => ?string].
     */
    public function entry($pid, $counter, $record, $event, $instance)
    {
        $r = $this->db->select('SELECT seq, repeat_of, status, stratum_key, claim_token, claimed_at, assigned_at, username, source, label
            FROM ' . Schema::table('counter_entry') . '
            WHERE project_id = ? AND counter_id = ? AND record = ? AND event_id = ? AND instance = ?',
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
        ];
    }

    /**
     * Claim the entry of one record, event and instance for this request:
     * true when this request now holds it, false when the entry was already
     * there (another request numbers it, or numbered it). The claim holds no
     * number yet. $token fences the later writes of this claim.
     */
    public function claimEntry($pid, $counter, $record, $event, $instance, $stratum, $username, $source, $token, $now)
    {
        self::fits($record, 400, 'record id');
        self::fits($username, 255, 'user name');
        // A plain INSERT: it either adds the row or fails. "ON DUPLICATE KEY
        // UPDATE x = x" would say 1 for a row already there on a connection
        // opened with CLIENT_FOUND_ROWS, and INSERT IGNORE would cut a value
        // that is too long instead of refusing it. A failure is a lost race
        // only when the row is there afterwards.
        try {
            $this->db->execNoCount('INSERT INTO ' . Schema::table('counter_entry') . '
                (project_id, counter_id, record, event_id, instance, stratum_key, seq, repeat_of, status, source,
                 username, claim_token, claimed_at, assigned_at, unit_key)
                VALUES (?, ?, ?, ?, ?, ?, NULL, NULL, ?, ?, ?, ?, ?, 0, NULL)',
                [(int) $pid, (string) $counter, (string) $record, (int) $event, (int) $instance, (string) $stratum,
                 self::STATUS_CLAIMING, (string) $source, (string) $username, (string) $token, (int) $now]);
            return true;
        } catch (\Throwable $e) {
            if ($this->entry($pid, $counter, $record, $event, $instance) !== null) return false;
            throw $e;
        }
    }

    /** Refuse a value longer than its column, rather than let any server cut it. */
    private static function fits($value, $bytes, $what)
    {
        if (strlen((string) $value) > $bytes) {
            throw new \InvalidArgumentException('a ' . $what . ' longer than ' . $bytes . ' bytes cannot be counted');
        }
    }

    /**
     * Number a claimed entry: $seq, status assigned, $label the text the
     * field gets (null: the number itself). False when the claim is
     * no longer this request's ($token), which leaves $seq given to nobody:
     * a gap, never a second holder.
     */
    public function assign($pid, $counter, $record, $event, $instance, $token, $seq, $unitKey, $label, $now)
    {
        if ($label !== null) self::fits($label, 400, 'number text');
        $this->db->exec('UPDATE ' . Schema::table('counter_entry') . '
            SET seq = ?, status = ?, assigned_at = ?, unit_key = ?, label = ?
            WHERE project_id = ? AND counter_id = ? AND record = ? AND event_id = ? AND instance = ?
              AND status = ? AND claim_token = ?',
            [(int) $seq, self::STATUS_ASSIGNED, (int) $now, $unitKey, $label,
             (int) $pid, (string) $counter, (string) $record, (int) $event, (int) $instance,
             self::STATUS_CLAIMING, (string) $token]);
        return $this->db->affected() === 1;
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
            WHERE project_id = ? AND counter_id = ? AND record = ? AND event_id = ? AND instance = ?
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
            WHERE project_id = ? AND counter_id = ? AND record = ? AND event_id = ? AND instance = ?
              AND status = ? AND claim_token = ? AND seq IS NULL',
            [(int) $pid, (string) $counter, (string) $record, (int) $event, (int) $instance,
             self::STATUS_CLAIMING, (string) $token]);
        return $this->db->affected() === 1;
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
            $this->db->execNoCount('INSERT INTO ' . Schema::table('counter_unit') . '
                (project_id, counter_id, part, unit_key, record, event_id, instance, seq)
                VALUES (?, ?, ?, ?, ?, ?, ?, NULL)',
                [(int) $pid, (string) $counter, (string) $part, (string) $unit, (string) $record, (int) $event, (int) $instance]);
            return true;
        } catch (\Throwable $e) {
            if ($this->unitOwner($pid, $counter, $part, $unit) !== null) return false;
            throw $e;
        }
    }

    /**
     * Who owns unit $unit, or null: ['record', 'event_id' => int,
     * 'instance' => int, 'seq' => ?int]. A null seq means the owner is still
     * being numbered, or failed part way.
     */
    public function unitOwner($pid, $counter, $part, $unit)
    {
        $r = $this->db->select('SELECT record, event_id, instance, seq FROM ' . Schema::table('counter_unit') . '
            WHERE project_id = ? AND counter_id = ? AND part = ? AND unit_key = ?',
            [(int) $pid, (string) $counter, (string) $part, (string) $unit]);
        if (!$r) return null;
        return [
            'record' => (string) $r[0][0],
            'event_id' => (int) $r[0][1],
            'instance' => (int) $r[0][2],
            'seq' => ($r[0][3] === null || $r[0][3] === '') ? null : (int) $r[0][3],
        ];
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
}
