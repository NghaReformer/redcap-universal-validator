<?php
namespace INSPIRE\UniversalValidator;

use INSPIRE\UniversalValidator\Scan\ScanDb;
use INSPIRE\UniversalValidator\Scan\SourceFence;

/**
 * Every value a field held on one record, event and instance, read from
 * REDCap's own log, for @UVWRITEONCE: which value was saved first, who saved
 * each later one, and when.
 *
 * THE LOG. The same rows ValueStamps reads (the project's redcap_log_event
 * table, allowlisted by SourceFence::resolveTable), one record and event at a
 * time, newest first in pages of PAGE rows, with the record compared as bytes.
 * Each INSERT or UPDATE row of object type redcap_data is one save: the user
 * in `user`, the time in ts (YYYYMMDDHHMMSS, the server's wall-clock time),
 * and what the save wrote in data_values (parseRow).
 *
 * DELETES. A row whose description says the whole record was deleted
 * ("Delete record", or "Delete record (API)") ends the history in a project
 * with one arm: a record deleted and made again under the same name starts a
 * new history. In a project with more than one arm (where a record can be
 * deleted from one arm only), that row and any DELETE that names an arm make
 * the history "unknown". So does a DELETE that names no event: the reader
 * cannot tell what it removed. A DELETE of another event's data is no part
 * of this event's history when its description says it removed one form or
 * one event ("Delete all record data for single form", "... single event",
 * "Delete all data on event"); a DELETE of another event described
 * any other way may have removed the whole record, so it makes the history
 * "unknown" too.
 *
 * A DELETE OF PART OF THIS EVENT (one form, or the event itself, by the same
 * descriptions) is read as a blank save, by the row's user, of what it
 * removed, when the row says what that was (deleteScope). The instance is
 * the "[instance = N]" line that heads data_values, or the first when it has
 * none. The fields of a deleted form are the field lines of data_values, or,
 * when it has none, the field_name list of the DELETE statements in sql_log
 * that name this event. A form's DELETE that names its instance and no field
 * makes that one instance "unknown" ("delete") and leaves the others read. A
 * deleted event empties every kept field of the instance its row names; one
 * with no instance line may have removed every instance, so it makes the
 * history "unknown", and so does any DELETE of this event described another
 * way. One odd row costs the fields and the instance it touches, not the
 * record's whole history.
 *
 * REDCAP'S OWN LINES. data_values may hold a line that is no field of the
 * project: "__GROUPID__ = '12'", the record's Data Access Group
 * (SYSTEM_LINES). It is read past. A typed Text or Notes value can end with
 * the same text, so the value written just before such a line reads as not
 * plain when a person can type it.
 *
 * LINE BREAKS. A Notes value keeps the line breaks the browser sent (CR LF).
 * The reader splits data_values at LF or CR LF and joins a value's lines
 * with LF, and Logic::writeOnceVerdict folds CR LF and CR to LF on both
 * sides before it compares, so a value of several lines is the value saved.
 *
 * ERASED DATA. "Erase all data" (and deleting every record when a project
 * moves to production) writes one DELETE row for the whole project, with the
 * project id as its pk and no event, rather than one per record. Every
 * history starts after the newest such row (eraseFloor): a record made again
 * under a name the erased data used does not inherit its saves. A row of a
 * record named like the project id that deletes the whole record, or one
 * form or event of it, says so in its description and is not taken for an
 * erase; the project id is compared as bytes, so "１４９" is not "149".
 *
 * THE START OF A RECORD. When it is told the record id field, the reader
 * reads a history only when it holds the record's own beginning: an INSERT
 * row with a line for the record id field (REDCap's "Create record" in any of
 * its forms). Such a row is read whatever event it names; the rows read for
 * it match the record id field's line at the start of a line, so a field
 * named "prev_record_id" does not. A history without that row is "unknown"
 * ("start"): the record was renamed and its first saves are logged under its
 * old name, or it came with a copied project and has no log before the copy,
 * or an erase was placed after its creation. An UPDATE that writes the
 * record id field, as the first save of a record at another event may, is no
 * rename. The start is read from the row as written (startOf), not through
 * parseRow, so a field moved in the data dictionary since the record was
 * made, or a Notes value later in the row, does not hide it. A typed value
 * only adds lines after its own field's line, so the record id line counts
 * when it comes before every line of a Text or Notes field other than the
 * record id field itself.
 *
 * REDCAP 17 WRITES IT LAST. A data-entry or survey save that makes a record
 * on REDCap 17.0.6 writes the record id line after every field of the form
 * and after the form's status line ("..., wj_main_complete = '0', record_id
 * = 'WJ-1'"); an import writes it first. So the record id line also counts
 * when it is the row's last line (REDCap's own lines, SYSTEM_LINES, may
 * follow it), the row's description says REDCap made the record with it
 * ("Create record ...", "Create survey response ..."; MADE_DESCRIPTIONS), and
 * the value written just before it is a whole value of a field that is no
 * Text or Notes field, or a checkbox line (lastLineStart). A typed value
 * cannot write the description, and a line typed at the end of a Notes value
 * follows that Notes field's own line, never a status line. Any other row
 * whose only record id line comes after a Text or Notes line may hold a
 * typed copy of it, and its history is "unknown" ("startrow"). That last
 * line takes no part in the order check of parseRow either: it is where
 * REDCap writes it, not a line out of order.
 *
 * A ROW WITH NO EVENT that names a kept field makes the history of that
 * field "unknown" ("noevent"): it may hold the first save, and it cannot be
 * placed. The fields it does not name are read.
 *
 * THE INDEX. Both queries name the project and the record (pk = ?), so
 * MySQL reads them through REDCap's index on pk (KEY pk (pk(191))), a few
 * rows per record. They are sorted by "log_event_id + 0": sorted by the bare
 * column with a LIMIT, MySQL may walk the whole table backwards along its
 * primary key looking for rows of the record, and a record with fewer rows
 * than the LIMIT makes it read every row of the log. sql_log is read for
 * DELETE rows only.
 *
 * A HISTORY READ IN PART IS NO HISTORY. The first save of a value is the
 * oldest row, so a record and event whose log runs past MAX_ROWS_PER_RECORD
 * rows before its start (or its last whole-record DELETE) answers "capped",
 * and the caller does not judge it. A history of exactly that many rows is
 * read in full. Only this event's rows, DELETE rows and rows with no event
 * count toward that cap; a record whose log holds more than MAX_ROWS_READ
 * rows of any kind before its start is "capped" too. Only the fields named
 * when the reader is made are kept.
 *
 * PHP 7.4.
 */
final class ValueHistory
{
    /** Rows of this event (with DELETE rows and rows with no event) read for one record at most. */
    const MAX_ROWS_PER_RECORD = 5000;
    /** Rows of any kind read for one record and event at most. */
    const MAX_ROWS_READ = 20000;
    /** Rows per query. */
    const PAGE = 500;
    /** Histories (one record and event each) kept in memory; a scan asks record by record. */
    const RECORDS_KEPT = 16;
    /** REDCap's own lines in data_values that are no field of the project (REDCAP'S OWN LINES). Add a name here to read past it. */
    const SYSTEM_LINES = ['__GROUPID__'];
    /**
     * How the description of an INSERT row that made the record begins, as
     * REDCap writes it in English whatever the project's language (REDCAP 17
     * WRITES IT LAST): a save of a form, an import or the API ("Create record",
     * "Create record (API)"), and a survey's first page. Add a pattern here for
     * another way REDCap makes a record.
     */
    const MADE_DESCRIPTIONS = ['/^create record/i', '/^create survey response/i', '/^create response/i'];

    /** @var ScanDb */
    private $db;
    private $pid;
    /** @var string an allowlisted log table name */
    private $table;
    /** @var array<string,true> the fields kept */
    private $fields;
    /** @var \DateTimeZone the zone the log's ts is written in */
    private $logZone;
    /** @var \DateTimeZone the zone the answer's times are written in */
    private $clockZone;
    /** @var array<string,int> every field of the project => its place in the data dictionary */
    private $order;
    /** @var bool the project has more than one arm */
    private $multiArm;
    /** @var array<string,true> the Text and Notes fields of the project, whose value may hold a line break */
    private $freeText;
    /** @var string|null the record id field, whose line in an INSERT row is the record's start */
    private $idField;
    /** @var string|null|false the id of the newest project-wide erase row: null for none, false when it could not be read; unset until read */
    private $eraseFloor;
    /** @var bool whether eraseFloor was read */
    private $eraseRead = false;
    /** history key => state (read|capped|none|unknown) once the history was read */
    private $state = [];
    /**
     * history key => instance => field => list of [ts, user, value|null, log id,
     * whether REDCap's auto calculation wrote it, [ts, log id] of the row that
     * made it calculate or null], newest first
     */
    private $saves = [];
    /**
     * history key => what a history that ran past the cap read before it
     * stopped (THE NEWEST SAVES): [saves, voidInstance, voidField]
     */
    private $window = [];
    /** history key => list of [instance, field, index] of auto-calculation saves whose cause is not read yet */
    private $pendingCalc = [];
    /** history key => true, in the order the histories were first read */
    private $kept = [];
    /** history key => why it is "unknown": read (the log could not be read), delete, start, startrow */
    private $why = [];
    /** history key => instance => why that one instance is "unknown" (delete) */
    private $voidInstance = [];
    /** history key => field => why that one field is "unknown" (noevent) */
    private $voidField = [];
    /** history key => ts of the newest row of the record at that event, of any field */
    private $newest = [];

    private function __construct(ScanDb $db, $pid, $table, array $fields, \DateTimeZone $logZone, \DateTimeZone $clockZone, array $opts)
    {
        $this->db = $db;
        $this->pid = $pid;
        $this->table = $table;
        $this->fields = array_fill_keys(array_map('strval', $fields), true);
        $this->logZone = $logZone;
        $this->clockZone = $clockZone;
        $this->order = isset($opts['order']) && is_array($opts['order']) ? $opts['order'] : [];
        $this->multiArm = !empty($opts['multiArm']);
        $this->freeText = isset($opts['freeText']) && is_array($opts['freeText']) ? $opts['freeText'] : [];
        $this->idField = isset($opts['recordIdField']) && is_string($opts['recordIdField']) && preg_match('/^[a-z][a-z0-9_]*$/D', $opts['recordIdField'])
            ? $opts['recordIdField'] : null;
    }

    /**
     * A reader for this project's log that keeps $fields, or null when the
     * log table cannot be resolved (or its name could not be read). $opts:
     * order = every field of the project => its place in the data dictionary,
     * and freeText = its Text and Notes fields => true (parseRow refuses a
     * line out of that order after a free-text value); multiArm = the project
     * has more than one arm; recordIdField = the record id field (THE START OF
     * A RECORD).
     */
    public static function forProject(ScanDb $db, $pid, array $fields, \DateTimeZone $logZone, \DateTimeZone $clockZone, array $opts = [])
    {
        try {
            $table = SourceFence::resolveTable($db, $pid);
        } catch (\Throwable $e) {
            return null;
        }
        return $table === null ? null : new self($db, $pid, $table, $fields, $logZone, $clockZone, $opts);
    }

    /**
     * The saves of $field on this record, event and instance, oldest first.
     *
     * @return array{state:string, saves:list<array{at:?string, ts:string, user:string, value:?string}>}
     *   state "read" when the log of the record and event was read to its
     *   start or its last whole-record DELETE; "capped" when it runs past
     *   MAX_ROWS_PER_RECORD rows; "none" when the log holds no row for them;
     *   "unknown" when the log could not be read, holds a DELETE the reader
     *   cannot place (for the whole history or for this instance) or a row
     *   with no event that names this field, or the field was not named when
     *   the reader was made, or the log does not hold the record's start, or
     *   holds it only after a typed value. "why" says which: read, delete,
     *   noevent, unnamed, start or startrow.
     *   saves is empty unless the state is "read". value is null for a value
     *   the log does not say plainly (parseRow); at is ts as 'Y-m-d H:i:s' in
     *   the clock zone, or null when ts is not a time.
     */
    public function saves($record, $eventId, $instance, $field)
    {
        $record = (string) $record;
        $field = (string) $field;
        if (!isset($this->fields[$field])) return ['state' => 'unknown', 'saves' => [], 'why' => 'unnamed'];
        $eventId = (string) (int) $eventId;
        $key = $record . "\x1F" . $eventId;
        $this->keep($key);
        if (!isset($this->state[$key])) $this->state[$key] = $this->read($key, $record, $eventId);
        $state = $this->state[$key];
        if ($state === 'unknown') return ['state' => $state, 'saves' => [], 'why' => isset($this->why[$key]) ? $this->why[$key] : 'read'];
        if ($state !== 'read') return ['state' => $state, 'saves' => []];
        $instance = max(1, (int) $instance);
        if (isset($this->voidInstance[$key][$instance])) return ['state' => 'unknown', 'saves' => [], 'why' => $this->voidInstance[$key][$instance]];
        if (isset($this->voidField[$key][$field])) return ['state' => 'unknown', 'saves' => [], 'why' => $this->voidField[$key][$field]];
        $rows = isset($this->saves[$key][$instance][$field]) ? $this->saves[$key][$instance][$field] : [];
        $out = [];
        for ($i = count($rows) - 1; $i >= 0; $i--) {
            list($ts, $user, $value) = $rows[$i];
            $out[] = ['at' => $this->toClock($ts), 'ts' => $ts, 'user' => $user, 'value' => $value, 'id' => isset($rows[$i][3]) ? $rows[$i][3] : ''];
        }
        return ['state' => 'read', 'saves' => $out];
    }

    /**
     * The newest save of $field on this record, event and instance, for a
     * question that needs no more than that, such as whether a reason is older
     * than its value (@UVJUSTIFY):
     * ['state' => read|window|capped|none|unknown, 'save' => null or
     * ['ts' => ..., 'id' => log id, 'order' => log id that orders it]].
     *
     * THE NEWEST SAVES. A history that runs past the cap still holds its
     * newest rows: state "window" answers from them, and save null then means
     * the field was saved, if ever, before every row read. A save whose value
     * the log does not say plainly (parseRow) is passed over for an older one
     * that it does say plainly: text typed in a Notes field can look like a
     * line of this field (JUSTIFY-5). Only when the field has no plain save
     * does the doubtful one count.
     *
     * THE CAUSE OF A CALCULATION. A value REDCap's auto calculation wrote, in
     * a row of its own after the save that changed its inputs (an import does
     * so, seconds later), is ordered by that save: the record's next older
     * row that is no calculation (JUSTIFY-2). "order" is that row's log id.
     */
    public function newestSave($record, $eventId, $instance, $field)
    {
        $record = (string) $record;
        $field = (string) $field;
        if (!isset($this->fields[$field])) return ['state' => 'unknown', 'save' => null];
        $eventId = (string) (int) $eventId;
        $key = $record . "\x1F" . $eventId;
        $this->keep($key);
        if (!isset($this->state[$key])) $this->state[$key] = $this->read($key, $record, $eventId);
        $state = $this->state[$key];
        if ($state === 'read') {
            list($saves, $voidI, $voidF) = [isset($this->saves[$key]) ? $this->saves[$key] : [],
                isset($this->voidInstance[$key]) ? $this->voidInstance[$key] : [], isset($this->voidField[$key]) ? $this->voidField[$key] : []];
        } elseif ($state === 'capped' && isset($this->window[$key])) {
            list($saves, $voidI, $voidF) = $this->window[$key];
            $state = 'window';
        } else {
            return ['state' => $state, 'save' => null];
        }
        $instance = max(1, (int) $instance);
        if (isset($voidI[$instance]) || isset($voidF[$field])) return ['state' => 'unknown', 'save' => null];
        $rows = isset($saves[$instance][$field]) ? $saves[$instance][$field] : [];
        $pick = null;
        foreach ($rows as $r) {
            if ($r[2] !== null) { $pick = $r; break; }
        }
        if ($pick === null && $rows) $pick = $rows[0];
        if ($pick === null) return ['state' => $state, 'save' => null];
        $id = isset($pick[3]) ? (string) $pick[3] : '';
        $order = !empty($pick[4]) && is_array($pick[5]) && $pick[5][1] !== '' ? (string) $pick[5][1] : $id;
        return ['state' => $state, 'save' => ['ts' => (string) $pick[0], 'id' => $id, 'order' => $order]];
    }

    /**
     * Drop what was read of $record, at every event, so the next question
     * reads its log again: a second save of the record in one request wrote
     * rows after the first read (JUSTIFY-9).
     */
    public function forget($record)
    {
        $head = (string) $record . "\x1F";
        foreach (array_keys($this->kept) as $key) {
            $key = (string) $key;
            if (strncmp($key, $head, strlen($head)) !== 0) continue;
            unset($this->kept[$key], $this->state[$key], $this->saves[$key], $this->why[$key], $this->voidInstance[$key], $this->voidField[$key],
                  $this->window[$key], $this->pendingCalc[$key], $this->newest[$key]);
        }
    }

    /** Whether log id $a was written before log id $b (ids are whole numbers of any length). */
    public static function logIdBefore($a, $b)
    {
        $a = ltrim((string) $a, '0');
        $b = ltrim((string) $b, '0');
        return strlen($a) !== strlen($b) ? strlen($a) < strlen($b) : strcmp($a, $b) < 0;
    }

    /**
     * The instances of the record at this event whose log shows a save of one
     * of $fields, or a deletion it cannot place, as a sorted list of numbers.
     * The scan asks it for the instances of a repeating form that the record
     * no longer holds: a deleted instance with a locked value is a change
     * too (WRITEONCE-3). An empty list when the history is not "read".
     */
    public function instancesSaved($record, $eventId, array $fields)
    {
        $record = (string) $record;
        $eventId = (string) (int) $eventId;
        $key = $record . "\x1F" . $eventId;
        $this->keep($key);
        if (!isset($this->state[$key])) $this->state[$key] = $this->read($key, $record, $eventId);
        if ($this->state[$key] !== 'read') return [];
        $out = isset($this->voidInstance[$key]) ? array_fill_keys(array_keys($this->voidInstance[$key]), true) : [];
        foreach (isset($this->saves[$key]) ? $this->saves[$key] : [] as $inst => $byField) {
            foreach ($fields as $f) {
                if (!empty($byField[(string) $f])) { $out[(int) $inst] = true; break; }
            }
        }
        $out = array_keys($out);
        sort($out);
        return $out;
    }

    /**
     * The ts of the newest row of the record at this event, of any field, once
     * its history was read (saves()), or null. In the save hook it is the row
     * of the save being audited (WRITEONCE-4).
     */
    public function newestRow($record, $eventId)
    {
        $key = (string) $record . "\x1F" . (string) (int) $eventId;
        return isset($this->newest[$key]) && $this->newest[$key] !== '' ? $this->newest[$key] : null;
    }

    /** The log time (YYYYMMDDHHMMSS, log zone) that a clock-zone date starts at, or null. */
    public function logTimeOf($date)
    {
        if (!is_string($date) || !preg_match('/^\d{4}-\d{2}-\d{2}$/D', $date)) return null;
        $d = \DateTimeImmutable::createFromFormat('!Y-m-d', $date, $this->clockZone);
        if ($d === false || $d->format('Y-m-d') !== $date) return null;
        return $d->setTimezone($this->logZone)->format('YmdHis');
    }

    /** Most rows endedSince() reads for one record; more answer "unknown". */
    const ENDED_ROWS = 200;

    /**
     * Whether, after unix time $since, the record's id was ended for what it
     * held then, for @UVCOUNTER (UniversalValidator::counterEnded): 'yes',
     * 'no', or 'unknown' when the log cannot be read or holds a row it
     * cannot place. Ended means:
     *   - the whole record was deleted ("Delete record"), or the project's
     *     data erased (ERASED DATA), at or after $since;
     *   - the record was made again: an INSERT row that holds its start
     *     (THE START OF A RECORD) after $since, as when a record was renamed
     *     away and its old id used for a new one. The INSERT of the save
     *     that numbered it is logged before the module's hook runs, in the
     *     same second or earlier, so only a later second counts;
     *   - with $instance not null, that instance of event $eventId was
     *     deleted: a DELETE of that event (one form of it, with $form among
     *     its fields or no field named, or the whole event) whose instance
     *     line names $instance, since "Add new" then gives the next instance
     *     the same number.
     * A DELETE described any other way, or one with no event that is no
     * erase, may have removed the record: "unknown". So does a record with
     * more than ENDED_ROWS such rows since then.
     *
     * @param ?string[] $formFields the fields of the deleted form that count (null: any)
     * @param bool $starts false: a new start of the id is no end, only a delete
     *                     or an erase is (deletedSince)
     */
    public function endedSince($record, $since, $eventId = null, $instance = null, ?array $formFields = null, $starts = true)
    {
        $record = (string) $record;
        $ts = (new \DateTimeImmutable('@' . (int) $since))->setTimezone($this->logZone)->format('YmdHis');
        // The log keeps wall-clock text. When the clock went back after $since
        // (the end of summer time), a row of the repeated hour reads earlier
        // than $since though it came later, and was not read: a delete then
        // went unseen (COUNTER-16). Rows from the start of the repeated hour
        // are read too; one of them that would end the record cannot be placed
        // before or after $since, so it answers 'unknown', never 'no'.
        $from = $this->foldStart((int) $since, $ts);
        try {
            $erase = $this->db->select('SELECT ts FROM ' . $this->table . self::eraseWhere()
                . ' AND ts >= ? ORDER BY ts DESC LIMIT 1', [$this->pid, (string) $this->pid, (string) $this->pid, $from]);
            if (!is_array($erase)) return 'unknown';
            if ($erase) return isset($erase[0][0]) && (string) $erase[0][0] < $ts ? 'unknown' : 'yes';
            $rows = $this->db->select($this->rowColumns()
                . ' WHERE project_id = ? AND pk = ? AND CAST(pk AS BINARY) = ? AND event IN (\'INSERT\', \'DELETE\') AND object_type = \'redcap_data\''
                . ' AND ts >= ? ORDER BY log_event_id + 0 DESC LIMIT ' . (self::ENDED_ROWS + 1), [$this->pid, $record, $record, $from]);
        } catch (\Throwable $e) {
            return 'unknown';
        }
        if (!is_array($rows) || count($rows) > self::ENDED_ROWS) return 'unknown';
        $unknown = false;
        foreach ($rows as $row) {
            if (!is_array($row)) return 'unknown';
            if ((string) $row[1] < $ts) {
                // a row of the repeated hour: before or after $since, nobody can say
                $v = isset($row[6]) ? strtoupper((string) $row[6]) : '';
                if ($v === 'DELETE' || ($starts && $v === 'INSERT' && $this->idField !== null && $this->startOf(isset($row[3]) ? $row[3] : null) !== null)) $unknown = true;
                continue;
            }
            $verb = isset($row[6]) ? strtoupper((string) $row[6]) : '';
            if ($verb === 'INSERT') {
                if (!$starts || (string) $row[1] <= $ts) continue;
                $start = $this->idField === null || $this->madeLast(isset($row[3]) ? $row[3] : null, isset($row[7]) ? $row[7] : null)
                    ? true : $this->startOf(isset($row[3]) ? $row[3] : null);
                if ($start === true) return 'yes';
                if ($start === false) $unknown = true;
                continue;
            }
            if (self::wholeRecordDelete($row)) return 'yes';
            if (!self::partDelete($row)) { $unknown = true; continue; }
            if ($instance === null) continue;
            $ev = isset($row[2]) && $row[2] !== null && $row[2] !== '' ? (int) $row[2] : null;
            if ($ev === null) { $unknown = true; continue; }
            if ($ev !== (int) $eventId) continue;
            $text = isset($row[3]) && is_string($row[3]) ? $row[3] : '';
            if (!preg_match('/^delete all record data for single form/i', trim((string) $row[7]))
                    && !preg_match('/^\[instance = \d+\],?(?:\r?\n|$)/', $text)) {
                return 'yes';                               // the event's data, every instance of it
            }
            $scope = self::deleteScope($row, (string) (int) $eventId);
            if ($scope === null) { $unknown = true; continue; }
            if ((int) $scope[0] !== (int) $instance) continue;
            $fields = $scope[1];
            if ($fields === null) return 'yes';            // the whole event's instance
            if ($fields === false) { $unknown = true; continue; }
            if ($formFields === null) return 'yes';
            foreach ($formFields as $f) if (isset($fields[(string) $f])) return 'yes';
        }
        return $unknown ? 'unknown' : 'no';
    }

    /**
     * Whether the whole record $record was deleted, or the project's data
     * erased, after unix time $since: endedSince() without a new start of the
     * id. A record renamed away and its old id used again is no delete
     * (COUNTER-11). 'yes', 'no' or 'unknown'.
     */
    public function deletedSince($record, $since)
    {
        return $this->endedSince($record, $since, null, null, null, false);
    }

    /**
     * The log text endedSince() reads from: $ts, the wall-clock text of
     * $since, or, when the log zone's clock went back within two hours
     * after $since, the text the repeated hour starts at, when that is
     * earlier than $ts.
     */
    private function foldStart($since, $ts)
    {
        $from = $ts;
        try {
            foreach ($this->logZone->getTransitions($since, $since + 7200) ?: [] as $i => $t) {
                if ($i === 0 || !isset($t['ts'], $t['offset'])) continue;
                $before = $this->logZone->getOffset(new \DateTimeImmutable('@' . ((int) $t['ts'] - 1)));
                if ((int) $t['offset'] >= $before) continue;
                $text = (new \DateTimeImmutable('@' . (int) $t['ts']))->setTimezone($this->logZone)->format('YmdHis');
                if ($text < $from) $from = $text;
            }
        } catch (\Throwable $e) {
            return $ts;
        }
        return $from;
    }

    /**
     * The WHERE of a project-wide erase row (see ERASED DATA): a DELETE of
     * the project's own id with no event, whose description is none of a
     * record's, form's or event's delete. Its three parameters are the
     * project id, then the project id as text twice.
     */
    private static function eraseWhere()
    {
        return ' WHERE project_id = ? AND pk = ? AND CAST(pk AS BINARY) = ? AND object_type = \'redcap_data\' AND event = \'DELETE\' AND event_id IS NULL'
            . ' AND (description IS NULL OR (description NOT LIKE \'Delete record%\' AND description NOT LIKE \'Delete all record data for single%\' AND description NOT LIKE \'Delete all data on event%\'))';
    }

    /** The columns a log row is read with, sql_log for a DELETE row only, up to FROM the log table. */
    private function rowColumns()
    {
        return 'SELECT log_event_id, ts, event_id, data_values, CAST(pk AS BINARY) AS p, `user`, event, description,'
             . ' IF(event = \'DELETE\', sql_log, NULL) AS s FROM ' . $this->table;
    }

    /** How many histories are held in memory (for tests). */
    public function recordsHeld()
    {
        return count($this->kept);
    }

    /** Hold history $key, dropping the one read longest ago past RECORDS_KEPT. */
    private function keep($key)
    {
        if (isset($this->kept[$key])) return;
        $this->kept[$key] = true;
        if (count($this->kept) <= self::RECORDS_KEPT) return;
        reset($this->kept);
        $old = (string) key($this->kept);
        unset($this->kept[$old], $this->state[$old], $this->saves[$old], $this->why[$old], $this->voidInstance[$old], $this->voidField[$old],
              $this->window[$old], $this->pendingCalc[$old]);
    }

    /**
     * One page of the record's rows for $eventId, newest first, after the
     * newest project-wide erase: deletes, rows with no event, and rows with a
     * line for the record id field (the record's start) included. That line
     * is matched at the start of data_values or after a line break, with the
     * field name's "_" escaped, so "prev_record_id" and "recordXid" do not
     * match. The last column is sql_log, for a DELETE row only (THE INDEX
     * says why the rows are sorted by an expression).
     */
    private function page($record, $eventId, $cursor, $limit)
    {
        $sql = $this->rowColumns()
             . ' WHERE project_id = ? AND pk = ? AND object_type = \'redcap_data\' AND event IN (\'INSERT\', \'UPDATE\', \'DELETE\')'
             . ' AND (event = \'DELETE\' OR event_id = ? OR event_id IS NULL'
             . ($this->idField !== null ? ' OR data_values LIKE ? ESCAPE \'!\' OR data_values LIKE ? ESCAPE \'!\'' : '') . ')';
        $params = [$this->pid, $record, (int) $eventId];
        if ($this->idField !== null) {
            $line = str_replace('_', '!_', $this->idField) . " = '%";
            $params[] = $line;
            $params[] = "%\n" . $line;
        }
        if ($this->eraseFloor !== null && $this->eraseFloor !== false) {
            $sql .= ' AND log_event_id > ?';
            $params[] = $this->eraseFloor;
        }
        if ($cursor !== null) {
            $sql .= ' AND log_event_id < ?';
            $params[] = $cursor;
        }
        return $this->db->select($sql . ' ORDER BY log_event_id + 0 DESC LIMIT ' . (int) $limit, $params);
    }

    /** Whether a DELETE row says the whole record was deleted. */
    private static function wholeRecordDelete(array $row)
    {
        $d = isset($row[7]) ? trim((string) $row[7]) : '';
        return (bool) preg_match('/^delete record(?: \(api\))?$/iD', $d);
    }

    /** Whether a DELETE row's description says it removed one form or one event of the record. */
    private static function partDelete(array $row)
    {
        $d = isset($row[7]) ? trim((string) $row[7]) : '';
        return (bool) preg_match('/^delete all (?:record data for single (?:form|event)|data on event)(?: \(api\))?$/iD', $d);
    }

    /**
     * The id of the newest project-wide erase row (see ERASED DATA), read once
     * per reader: null when there is none, false when it could not be read.
     */
    private function eraseFloor()
    {
        // (eraseWhere and rowColumns below are shared with endedSince)
        if ($this->eraseRead) return $this->eraseFloor;
        $this->eraseRead = true;
        try {
            $rows = $this->db->select('SELECT log_event_id FROM ' . $this->table . self::eraseWhere()
                . ' ORDER BY log_event_id + 0 DESC LIMIT 1', [$this->pid, (string) $this->pid, (string) $this->pid]);
        } catch (\Throwable $e) {
            return $this->eraseFloor = false;
        }
        if (!is_array($rows)) return $this->eraseFloor = false;
        if (!$rows) return $this->eraseFloor = null;
        $id = isset($rows[0][0]) ? (string) $rows[0][0] : '';
        return $this->eraseFloor = ($id !== '' && ctype_digit($id)) ? $id : false;
    }

    /**
     * Read one row into $saves[$key]. Returns null to read on, or what ends
     * the read: "read" at a whole-record DELETE; "delete" at a DELETE of this
     * event the reader cannot place (takePartDelete), of no event or of an
     * arm, at one of another event described as neither one form nor one
     * event, and at any whole-record DELETE in a project of several arms. A
     * row with no event that names a kept field makes that field "unknown"
     * (noevent) and the read goes on. $started turns true at the
     * record's start, and false at an INSERT whose record id line may have
     * been typed, unless a start was met (THE START OF A RECORD, REDCAP 17
     * WRITES IT LAST).
     */
    private function take($key, $record, $eventId, array $row, &$started)
    {
        // pk compared as bytes: the column's collation may match "abc" for "ABC".
        if (!isset($row[4]) || (string) $row[4] !== $record) return null;
        $event = isset($row[2]) && $row[2] !== null && $row[2] !== '' ? (string) (int) $row[2] : null;
        $verb = isset($row[6]) ? strtoupper((string) $row[6]) : '';
        if ($verb === 'DELETE') {
            $whole = self::wholeRecordDelete($row);
            // another event's form or event data: not this event's history
            if ($event !== null && $event !== $eventId && !$whole && self::partDelete($row)) return null;
            // one form or the event itself, of this event: a blank save of what the row says it removed
            if ($event === $eventId && !$whole && self::partDelete($row) && $this->takePartDelete($key, $eventId, $row)) return null;
            return !$this->multiArm && $whole ? 'read' : 'delete';
        }
        $text = isset($row[3]) ? $row[3] : '';
        $last = false;
        if ($verb === 'INSERT' && $this->idField !== null) {
            // REDCap 17's creating row, with the record id line last (REDCAP 17 WRITES IT LAST)
            $last = $this->madeLast($text, isset($row[7]) ? $row[7] : null);
            if ($started !== true) {
                $start = $last ? true : $this->startOf($text);
                if ($start !== null) $started = $start;
            }
        }
        $parsed = self::parseRow($text, $this->order, $this->freeText, $this->idField, $last);
        if ($event === null) {
            foreach ($parsed as $values) foreach ($values as $f => $v) if (isset($this->fields[$f])) $this->voidField[$key][$f] = 'noevent';
            return null;
        }
        if ($event !== $eventId) return null;
        $ts = isset($row[1]) ? (string) $row[1] : '';
        $user = isset($row[5]) && $row[5] !== null ? (string) $row[5] : '';
        $id = isset($row[0]) ? (string) $row[0] : '';
        $calc = self::autoCalculation($row);
        foreach ($parsed as $inst => $values) {
            foreach ($values as $f => $v) {
                if (!isset($this->fields[$f])) continue;
                $this->saves[$key][$inst][$f][] = [$ts, $user, $v, $id, $calc, null];
                if ($calc) $this->pendingCalc[$key][] = [$inst, $f, count($this->saves[$key][$inst][$f]) - 1];
            }
        }
        return null;
    }

    /**
     * Read a DELETE of one form or of the event itself, at this event, as a
     * blank save by the row's user of what it removed (A DELETE OF PART OF
     * THIS EVENT). A form's DELETE that names its instance and no field
     * makes that instance "unknown". False when the row does not say what it
     * removed; the caller then ends the read.
     */
    private function takePartDelete($key, $eventId, array $row)
    {
        $scope = self::deleteScope($row, $eventId);
        if ($scope === null) return false;
        list($instance, $fields) = $scope;
        if ($fields === false) {
            $this->voidInstance[$key][$instance] = 'delete';
            return true;
        }
        $ts = isset($row[1]) ? (string) $row[1] : '';
        $user = isset($row[5]) && $row[5] !== null ? (string) $row[5] : '';
        foreach ($this->fields as $f => $kept) {
            $f = (string) $f;
            if ($fields !== null && !isset($fields[$f])) continue;
            $this->saves[$key][$instance][$f][] = [$ts, $user, '', isset($row[0]) ? (string) $row[0] : '', false, null];
        }
        return true;
    }

    /**
     * What a DELETE row of one form or one event removed at $eventId, as
     * [instance, fields]: fields is field => true for a form whose fields the
     * row names, null for every field (the event itself), or false when the
     * row names the instance and not the fields. Null when the row does not
     * say: a deleted event with no "[instance = N]" line (it may have
     * removed every instance), or a line of data_values that is no field
     * line. The instance is the "[instance = N]" line, or 1. The fields are
     * the field lines of data_values; when it has none, the field_name list
     * of sql_log (sqlDeleteScope), whose instance must then agree with the
     * line when both name one.
     */
    public static function deleteScope(array $row, $eventId)
    {
        $d = isset($row[7]) ? trim((string) $row[7]) : '';
        $form = (bool) preg_match('/^delete all record data for single form/i', $d);
        $text = isset($row[3]) && is_string($row[3]) ? $row[3] : '';
        $instance = null;
        $fields = [];
        foreach ($text === '' ? [] : preg_split('/\r?\n/', $text) as $i => $line) {
            if ($i === 0 && preg_match('/^\[instance = (\d+)\],?$/D', $line, $m)) {
                $instance = max(1, (int) $m[1]);
                continue;
            }
            if ($line === '' || self::systemLine($line)) continue;
            if (preg_match('/^([a-z][a-z0-9_]*)(?:\([^)]*\) = (?:checked|unchecked)| = \'.*\'),?$/D', $line, $m)) {
                $fields[$m[1]] = true;
                continue;
            }
            return null;
        }
        if (!$form) return $instance === null ? null : [$instance, null];
        if ($fields) return [$instance === null ? 1 : $instance, $fields];
        $sql = self::sqlDeleteScope(isset($row[8]) ? $row[8] : null, $eventId);
        if ($sql !== null && ($instance === null || $instance === $sql[0])) return $sql;
        return [$instance === null ? 1 : $instance, false];
    }

    /**
     * [instance, field => true] from the "DELETE FROM redcap_data..."
     * statements of a row's sql_log, or null when there is none or one of
     * them cannot be read: each must name $eventId (event_id = N), a list
     * of quoted field names (field_name IN ('a', 'b')) and an instance
     * ("instance IS NULL" is the first), and all must name the same
     * instance. A record name is written into the statement with its quotes
     * escaped, so it cannot hold a quoted list of its own.
     */
    private static function sqlDeleteScope($sql, $eventId)
    {
        if (!is_string($sql) || $sql === '') return null;
        $instance = null;
        $fields = [];
        foreach (preg_split('/;\s*/', $sql) as $st) {
            if (!preg_match('/^\s*DELETE\s+FROM\s+`?redcap_data\d*`?\s+WHERE\s/i', $st)) continue;
            if (!preg_match('/\bevent_id\s*=\s*\'?(\d+)\'?/i', $st, $m) || (string) (int) $m[1] !== (string) $eventId) return null;
            if (!preg_match('/\bfield_name\s+IN\s*\(\s*((?:\'[a-z][a-z0-9_]*\'\s*,\s*)*\'[a-z][a-z0-9_]*\')\s*\)/', $st, $m)) return null;
            $names = $m[1];
            if (preg_match('/\binstance\s+IS\s+NULL\b/i', $st)) $n = 1;
            elseif (preg_match('/\binstance\s*=\s*\'?(\d+)\'?/i', $st, $m)) $n = max(1, (int) $m[1]);
            else return null;
            if ($instance !== null && $instance !== $n) return null;
            $instance = $n;
            foreach (explode(',', $names) as $name) $fields[trim($name, " \t\r\n'")] = true;
        }
        return $instance === null ? null : [$instance, $fields];
    }

    /** Whether a block is one form status line as REDCap writes it: "<form>_complete = '0'" (or 1, 2), whole. */
    private static function statusLine(array $block)
    {
        return !$block[2] && empty($block[4]) && count($block[1]) === 1
            && preg_match("/^[a-z][a-z0-9_]*_complete = '[0-2]',?$/D", $block[1][0]) === 1;
    }

    /** Whether a line of data_values is one of REDCap's own (SYSTEM_LINES), written whole. */
    private static function systemLine($line)
    {
        return preg_match('/^(__[A-Z][A-Z0-9_]*__) = \'[^\']*\',?$/D', $line, $m) === 1 && in_array($m[1], self::SYSTEM_LINES, true);
    }

    /** Whether a row counts toward MAX_ROWS_PER_RECORD: a DELETE, a row of $eventId, or one with no event. */
    private static function counted(array $row, $eventId)
    {
        if (isset($row[6]) && strtoupper((string) $row[6]) === 'DELETE') return true;
        if (!isset($row[2]) || $row[2] === null || $row[2] === '') return true;
        return (string) (int) $row[2] === $eventId;
    }

    /**
     * "read", or "unknown" when the reader knows the record id field and met
     * no start: "startrow" when it met an INSERT whose record id line may
     * have been typed ($started false), "start" when it met none (null).
     */
    private function started($key, $started)
    {
        if ($this->idField === null || $started === true) return 'read';
        $this->saves[$key] = [];
        unset($this->voidInstance[$key], $this->voidField[$key]);
        $this->why[$key] = $started === false ? 'startrow' : 'start';
        return 'unknown';
    }

    /**
     * Whether an INSERT row's data_values holds the record's start, read from
     * the lines as written: true when a line "<record id field> = '<value>'"
     * that ends the value (with "'," or at the row's end) comes before any
     * line of a Text or Notes field other than the record id field
     * ($freeText; every field when none was given). An "[instance = N]"
     * first line, checkbox lines, REDCap's own lines (SYSTEM_LINES) and lines
     * of other fields that end their value may come before it. False when the row's only record id line
     * comes after such a line, a line of no known shape or a value that runs
     * on, where a typed value may have written it; null when it has none.
     * The order REDCap 17 writes is madeLast's.
     */
    private function startOf($text)
    {
        if (!is_string($text) || $text === '') return null;
        $lines = preg_split('/\r?\n/', $text);
        $last = count($lines) - 1;
        $head = $this->idField . " = '";
        $plain = true;    // no line a person may have typed so far
        $seen = false;
        foreach ($lines as $i => $line) {
            if ($i === 0 && preg_match('/^\[instance = \d+\],?$/D', $line)) continue;
            $ends = substr($line, $i === $last ? -1 : -2) === ($i === $last ? "'" : "',");
            if (strncmp($line, $head, strlen($head)) === 0) {
                if ($plain && $ends && strlen($line) >= strlen($head) + ($i === $last ? 1 : 2)) return true;
                $seen = true;
                $plain = false;
                continue;
            }
            if (!$plain) continue;
            if (preg_match('/^[a-z][a-z0-9_]*\([^)]*\) = (?:checked|unchecked),?$/D', $line)) continue;
            if (self::systemLine($line)) continue;
            if ($ends && preg_match("/^([a-z][a-z0-9_]*) = '/", $line, $m) && $this->freeText && !isset($this->freeText[$m[1]])) continue;
            $plain = false;
        }
        return $seen ? false : null;
    }

    /**
     * Whether an INSERT row is the one REDCap 17 writes when a save makes the
     * record (REDCAP 17 WRITES IT LAST): its description is one of
     * MADE_DESCRIPTIONS, its last value (REDCap's own lines may follow) is
     * one whole line "<record id field> = '<value>'", and the value before
     * it, if any, is one line of a field that is no Text or Notes field
     * ($freeText; none counts when none was given), or a checkbox line. The
     * row is read as parseRow reads it, so a value of several lines is one.
     */
    private function madeLast($text, $description)
    {
        if (!is_string($text) || !is_string($description)) return false;
        $made = false;
        foreach (self::MADE_DESCRIPTIONS as $re) $made = $made || preg_match($re, trim($description)) === 1;
        if (!$made) return false;
        list(, $blocks, $stray) = self::blocks($text);
        foreach ($blocks as $b) if (!empty($b[4]) && ($b[0] === $this->idField || ($this->freeText && !isset($this->freeText[$b[0]])))) $stray = true;
        $n = count($blocks);
        if ($stray || $n === 0) return false;
        // A survey's first page on REDCap 17.0.6 writes the form's status line
        // after the record id line ("..., record_id = '2', t_main_complete =
        // '0'"; seen live 2026-12-13). Typed text ends at the latest with the
        // last value before REDCap's own lines, so a record id line with a
        // status line after it, both whole, are REDCap's: the value before
        // them may be a Text or Notes value.
        if ($n >= 2 && self::statusLine($blocks[$n - 1]) && $blocks[$n - 2][0] === $this->idField) {
            $id = $blocks[$n - 2];
            return count($id[1]) === 1 && empty($id[4]) && preg_match("/ = '.+',?$/D", $id[1][0]) === 1;
        }
        $id = $blocks[$n - 1];
        if ($id[0] !== $this->idField || count($id[1]) !== 1 || !preg_match("/ = '.+',?$/D", $id[1][0])) return false;
        if ($n === 1) return true;   // the record id line alone (startOf says so too)
        $before = $blocks[$n - 2];
        return $before[2] || (count($before[1]) === 1 && $this->freeText && !isset($this->freeText[$before[0]]));
    }

    /**
     * "capped": the history ran past the cap. What was read so far is kept
     * apart (THE NEWEST SAVES) and saves() answers nothing.
     */
    private function capped($key)
    {
        $this->window[$key] = [$this->saves[$key],
            isset($this->voidInstance[$key]) ? $this->voidInstance[$key] : [],
            isset($this->voidField[$key]) ? $this->voidField[$key] : []];
        $this->saves[$key] = [];
        unset($this->voidInstance[$key], $this->voidField[$key], $this->pendingCalc[$key]);
        return 'capped';
    }

    /** Whether REDCap's own calculation wrote the row ("Update record (Auto calculation)"), not a person or an import. */
    private static function autoCalculation(array $row)
    {
        return isset($row[7]) && preg_match('/\\(auto[ -]?calculation\\)/i', (string) $row[7]) === 1;
    }

    /** Read the log of one record and event, newest first, into $saves. Returns its state. */
    private function read($key, $record, $eventId)
    {
        $this->saves[$key] = [];
        unset($this->newest[$key], $this->window[$key], $this->pendingCalc[$key]);
        unset($this->voidInstance[$key], $this->voidField[$key]);
        if ($this->eraseFloor() === false) return 'unknown';
        $cursor = null;
        $rows = 0;
        $fetched = 0;
        $any = false;
        $started = null;
        while (true) {
            try {
                $page = $this->page($record, $eventId, $cursor, self::PAGE);
            } catch (\Throwable $e) {
                $this->saves[$key] = [];
                return 'unknown';
            }
            if (!is_array($page)) {
                $this->saves[$key] = [];
                return 'unknown';
            }
            $n = 0;
            foreach ($page as $row) {
                $n++;
                $id = isset($row[0]) ? (string) $row[0] : '';
                if ($id === '' || !ctype_digit($id)) {
                    $this->saves[$key] = [];
                    return 'unknown';
                }
                $cursor = $id;
                if (++$fetched > self::MAX_ROWS_READ) return $this->capped($key);
                $mine = isset($row[4]) && (string) $row[4] === $record;
                if ($mine) $any = true;
                if ($mine && !isset($this->newest[$key]) && isset($row[2]) && (string) $row[2] === $eventId) $this->newest[$key] = isset($row[1]) ? (string) $row[1] : '';
                if ($mine && self::counted($row, $eventId)) {
                    if ($rows >= self::MAX_ROWS_PER_RECORD) {
                        // A history of exactly the cap is whole: what lies
                        // just past it decides, a whole-record DELETE (or
                        // nothing at all, when the log ends here).
                        if (isset($row[6]) && strtoupper((string) $row[6]) === 'DELETE' && !$this->multiArm && self::wholeRecordDelete($row)) {
                            return $this->started($key, $started);
                        }
                        return $this->capped($key);
                    }
                    $rows++;
                }
                $end = $this->take($key, $record, $eventId, $row, $started);
                // the row that made REDCap calculate: the record's next older save of its own (THE CAUSE OF A CALCULATION)
                if ($mine && !empty($this->pendingCalc[$key]) && in_array(isset($row[6]) ? strtoupper((string) $row[6]) : '', ['INSERT', 'UPDATE'], true)
                    && !self::autoCalculation($row)) {
                    foreach ($this->pendingCalc[$key] as $p) {
                        if (isset($this->saves[$key][$p[0]][$p[1]][$p[2]])) $this->saves[$key][$p[0]][$p[1]][$p[2]][5] = [isset($row[1]) ? (string) $row[1] : '', $id];
                    }
                    unset($this->pendingCalc[$key]);
                }
                if ($end === 'read') return $this->started($key, $started);
                if ($end !== null) {
                    $this->saves[$key] = [];
                    $this->why[$key] = $end;
                    return 'unknown';
                }
            }
            if ($n < self::PAGE) return $any ? $this->started($key, $started) : 'none';
        }
    }

    /**
     * One row's data_values as instance => field => value. REDCap writes one
     * "field = 'value'" line per field joined by ",\n" (a checkbox as
     * "field(code) = checked"), after an "[instance = N]" line for a
     * repeating instance past the first. A value runs until a line that ends
     * with "'," (or the row's end), so a notes value that spans lines is read
     * whole. These map to null (the log does not say plainly what was saved):
     *  - a value that does not end with a quote, or a field written twice;
     *  - every field of a row with a line of no known shape (one of REDCap's
     *    own lines, SYSTEM_LINES, is a known shape and no field);
     *  - a free-text value written just before one of REDCap's own lines,
     *    since a typed value can end with that line's text;
     *  - the fields of a row from its first free-text value ($freeText,
     *    field => true: a field whose value a person can type) to its end,
     *    when a line after that value is out of the data dictionary's order
     *    ($order, field => place): a value typed to look like lines of other
     *    fields ("x',\nsite = 'C") reads as more entries. It is caught here
     *    unless every such line comes later in the dictionary and the row
     *    holds no line of it already. The lines before the first free-text
     *    value cannot be typed, so they are kept, and so is a row whose line
     *    out of order follows no free-text value (the dictionary may have
     *    changed since the row was written, or the save wrote its fields in
     *    another order). With no $freeText given, every field counts. The
     *    record id field ($idField) never counts: a record name holds no line
     *    break, so its value cannot look like more lines. With $last (the
     *    row is REDCap 17's creating row, madeLast) its last value, the
     *    record id line, takes no part in that check: REDCap writes it there.
     * Each line is looked at once, so a long value costs one pass.
     */
    public static function parseRow($text, array $order = [], array $freeText = [], $idField = null, $last = false)
    {
        $out = [];
        if (!is_string($text) || $text === '') return $out;
        list($instance, $blocks, $stray, $doubt) = self::blocks($text);
        foreach ($blocks as $b) {
            // only a value a person types can hold such a line
            if (!empty($b[4]) && ($b[0] === $idField || ($freeText && !isset($freeText[$b[0]])))) $stray = true;
        }
        $place = -1;
        $prev = null;
        $firstFree = null;   // the first block a person may have typed
        $cut = null;         // the first block the order check does not trust
        $skip = $last ? count($blocks) - 1 : -1;
        // a survey's creating row writes the status line after the record id line (madeLast)
        if ($skip >= 1 && self::statusLine($blocks[$skip]) && $blocks[$skip - 1][0] === $idField) $skip--;
        foreach ($blocks as $k => $b) {
            if ($k === $skip) continue;
            if ($cut === null && isset($order[$b[0]])) {
                $p = (int) $order[$b[0]];
                // a checkbox writes one line per option, so its own lines may follow it
                if (($p < $place || ($p === $place && !($b[2] && $prev === $b[0]))) && $firstFree !== null) $cut = $firstFree;
                $place = $p;
            }
            if ($firstFree === null && !$b[2] && $b[0] !== $idField && (!$freeText || isset($freeText[$b[0]]))) $firstFree = $k;
            $prev = $b[0];
        }
        foreach ($blocks as $k => $b) {
            if ($b[2]) continue;
            $v = ($stray || ($cut !== null && $k >= $cut)) ? null
               : (preg_match("/^[a-z][a-z0-9_]* = '(.*)',?$/sD", implode("\n", $b[1]), $m) ? $m[1] : null);
            if (isset($doubt[$k]) && !($b[0] === $idField || ($freeText && !isset($freeText[$b[0]])))) $v = null;
            $out[$instance][$b[0]] = (isset($out[$instance]) && array_key_exists($b[0], $out[$instance])) ? null : $v;
        }
        return $out;
    }

    /**
     * One row's data_values as REDCap wrote it: [instance, blocks, stray,
     * doubt]. A block is [field, its lines, whether it is a checkbox line,
     * whether its last line ends the value with "',", whether a line of no
     * known shape was taken into it]: a value runs on until a line that ends
     * it, and a line of no known shape after a value that ended is more of
     * that value (TYPED "'," AT A LINE'S END). stray is true when a line has
     * no known shape and no value before it can take it;
     * doubt holds the blocks written just before one of REDCap's own lines
     * (SYSTEM_LINES), which are read past. The instance is the "[instance =
     * N]" first line, or 1.
     */
    private static function blocks($text)
    {
        $instance = 1;
        $blocks = [];
        $stray = false;
        $doubt = [];
        foreach (preg_split('/\r?\n/', $text) as $i => $line) {
            if ($i === 0 && preg_match('/^\[instance = (\d+)\],?$/D', $line, $m)) {
                $instance = max(1, (int) $m[1]);
                continue;
            }
            $last = count($blocks) - 1;
            if ($last >= 0 && !$blocks[$last][2] && !$blocks[$last][3]) {
                $blocks[$last][1][] = $line;   // the value goes on
                $blocks[$last][3] = substr($line, -2) === "',";
                continue;
            }
            if (preg_match('/^([a-z][a-z0-9_]*)\([^)]*\) = (?:checked|unchecked),?$/D', $line, $m)) {
                $blocks[] = [$m[1], [$line], true, true, false];
            } elseif (preg_match("/^([a-z][a-z0-9_]*) = '/", $line, $m)) {
                $blocks[] = [$m[1], [$line], false, substr($line, -2) === "',", false];
            } elseif (self::systemLine($line)) {
                if ($last >= 0) $doubt[$last] = true;
            } elseif ($line !== '' && $last >= 0 && !$blocks[$last][2] && !isset($doubt[$last])) {
                // REDCap writes no such line: it is the rest of the value
                // before it, typed with "'," at the end of a line (WRITEONCE-1).
                // parseRow and madeLast accept it only after a field a person
                // can type into.
                $blocks[$last][1][] = $line;
                $blocks[$last][3] = substr($line, -2) === "',";
                $blocks[$last][4] = true;
            } elseif ($line !== '') {
                $stray = true;
            }
        }
        return [$instance, $blocks, $stray, $doubt];
    }

    /** A log ts (YYYYMMDDHHMMSS, log zone) as 'Y-m-d H:i:s' in the clock zone, or null. */
    private function toClock($ts)
    {
        if (!is_string($ts) || !preg_match('/^\d{14}$/D', $ts)) return null;
        $d = \DateTimeImmutable::createFromFormat('!YmdHis', $ts, $this->logZone);
        if ($d === false || $d->format('YmdHis') !== $ts) return null;
        return $d->setTimezone($this->clockZone)->format('Y-m-d H:i:s');
    }
}
