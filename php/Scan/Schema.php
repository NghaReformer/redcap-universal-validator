<?php

namespace INSPIRE\UniversalValidator\Scan;

require_once __DIR__ . '/../Faults.php';

use INSPIRE\UniversalValidator\Faults;

/**
 * The durable scan's tables: what they are, and whether this installation has
 * them.
 *
 * WHY A CLASS AND NOT A .sql FILE. Two of the plan's non-negotiables are
 * enforced here rather than in prose: a migration failure DISABLES the new scan
 * path and shows an administrator diagnostic (it never falls back to framework
 * logs and never half-installs), and every dynamic table identifier is checked
 * against a strict allowlist before it can reach a statement. Both need code.
 *
 * IDEMPOTENT BY CONSTRUCTION. Every statement is CREATE TABLE IF NOT EXISTS,
 * and the applied version is recorded in the module's own version table. Running
 * migrate() twice is a no-op; running it against a half-created schema completes
 * it. There is no DROP anywhere in this file — a migration that can delete is a
 * migration that can delete the wrong thing during a retry.
 *
 * NOTHING HERE EXECUTES A SCAN. Task 5 of the rebuild plan installs the
 * foundation INERT: the tables exist, the health check answers, and no worker
 * runs until Task 6 enables one. That ordering is deliberate — a persistence bug
 * and a batching bug are indistinguishable if they arrive together.
 *
 * PHP 7.4: no constructor promotion, no match, no enums, no arrow-function
 * bodies with statements. The declared floor is exercised in CI, not assumed.
 */
final class Schema
{
    /**
     * The version this build knows how to install.
     *
     * Bumping it means adding a case to statements() and leaving every earlier
     * case untouched. An installation reports the version it is AT; migrate()
     * applies each missing version in order.
     */
    const VERSION = 11;

    // VERSION 1 IS FROZEN, BYTE FOR BYTE, FOREVER.
    //
    // The paragraph that used to stand here said the durable scan had never
    // been enabled on any installation, so version 1 could keep changing in
    // place. That stopped being true at 1.9.0, when it was enabled and piloted
    // on a live server - and it stayed in the file for five releases while
    // being false. It cost the whole of version 2: every DDL change written
    // into statements(1) between 1.9.0 and now was invisible to the piloted
    // installation, because migrate() is a no-op once the version row is
    // present and the tables exist.
    //
    // statements(1) is now the DEFINITION of what a field installation
    // contains. Editing it makes the code and the field disagree, silently,
    // with no way for either to notice.
    //
    // VERSION 2 IS ALTERs, NOT RE-ISSUED CREATEs. Re-issuing a CREATE TABLE IF
    // NOT EXISTS with a changed column list against an existing populated table
    // succeeds, emits one warning, and changes nothing - so a schema change
    // written that way reaches only installations that never had the table.
    //
    // AND VERSION 2 IS FROZEN TOO, now that 2.1.0 release candidates installed
    // it. A column added to statementsV2() reaches no installation already at
    // version 2, for the same reason version 1 had to freeze: migrate() does
    // nothing once the version row is present and the tables exist. Each later
    // change is a version of its own (statementsV3 onward).

    /**
     * Table prefix. One constant, because the plan requires the installation's
     * confirmed convention and this is the single place to change it if a site's
     * differs. It is NOT read from a setting: a prefix that can vary at runtime
     * is a prefix that can be pointed at REDCap's own tables.
     */
    const PREFIX = 'uv_';

    /**
     * Every table this module owns, in creation order.
     *
     * THIS IS THE ALLOWLIST. No identifier reaches a statement unless it is in
     * here — see table(). REDCap's own dynamic identifiers (the per-project log
     * shard) are matched by pattern elsewhere; these are ours and are literal.
     */
    private static $tables = [
        'schema_version',
        'scan_run',
        'scan_record',
        'finding',
        'unique_candidate',
        'unique_group',
        'scan_worker_slot',
        'scan_aggregate',
        'scan_dim',
        'scan_audit',
        // Version 2.
        'project_seq',
        'scan_plan',
        'rate_bucket',
        // Version 6: the value index of the live lookups (LookupIndex).
        'lookup_key',
        'lookup_field',
        'lookup_sync',
        'lookup_record',
        // Version 9: the definitions of the value index's composite entries.
        'lookup_def',
        // Version 10: the @UVCOUNTER ledger (CounterStore).
        'counter_def',
        'counter',
        'counter_entry',
        'counter_unit',
        // Version 11: what stands for each Data Access Group in a counter's strata.
        'counter_group',
    ];

    /**
     * The tables a system-wide disable never drops, even with
     * scan-system-drop-tables-on-disable on (ScanMaintenance::dropTables):
     * the @UVCOUNTER ledger is the record of which numbers were given, and
     * made again empty it would give them again. counter_group with it: made
     * again empty, a group renamed since would start its count again.
     */
    const KEPT_ON_DROP = ['counter_def', 'counter', 'counter_entry', 'counter_unit', 'counter_group'];

    /** The real names of KEPT_ON_DROP. */
    public static function keptOnDrop()
    {
        return array_map([self::class, 'table'], self::KEPT_ON_DROP);
    }

    /**
     * A table's real name, or a throw.
     *
     * Callers pass the short name; this is the only function that produces a
     * qualified identifier, and it refuses anything not declared above. A typo
     * therefore fails loudly at the call site instead of interpolating an
     * attacker-influenced or simply wrong name into DDL.
     */
    public static function table($short)
    {
        if (!in_array($short, self::$tables, true)) {
            throw new \InvalidArgumentException('unknown scan table: ' . (string) $short);
        }
        return self::PREFIX . $short;
    }

    /** Every qualified table name, for health checks and uninstall. */
    public static function tables()
    {
        $out = [];
        foreach (self::$tables as $t) $out[] = self::PREFIX . $t;
        return $out;
    }

    /**
     * The DDL for one schema version.
     *
     * Constraints that are correctness rather than taste, and are therefore
     * commented where they live:
     *
     *   - InnoDB with DYNAMIC row format. The plan's keys are binary and long;
     *     COMPACT caps an index prefix at 767 bytes and would silently truncate
     *     one of them on an older default.
     *   - utf8mb4 for text columns; VARBINARY for anything derived from record
     *     data. The module's own L-01 note records that values can carry invalid
     *     UTF-8 from a Latin-1 import, and a utf8mb4 column would reject or
     *     mangle exactly the evidence being stored.
     *   - No column holds an unbounded reason string or an assertion. Those
     *     belong to the RULE and are stored once in scan_dim.
     *
     * @return string[] statements, in order
     */
    public static function statements($version)
    {
        if ((int) $version === 11) return self::statementsV11();
        if ((int) $version === 10) return self::statementsV10();
        if ((int) $version === 9) return self::statementsV9();
        if ((int) $version === 8) return self::statementsV8();
        if ((int) $version === 7) return self::statementsV7();
        if ((int) $version === 6) return self::statementsV6();
        if ((int) $version === 5) return self::statementsV5();
        if ((int) $version === 4) return self::statementsV4();
        if ((int) $version === 3) return self::statementsV3();
        if ((int) $version === 2) return self::statementsV2();
        if ((int) $version !== 1) return [];

        $T = function ($s) { return self::table($s); };
        $opts = ' ENGINE=InnoDB ROW_FORMAT=DYNAMIC DEFAULT CHARSET=utf8mb4';

        $out = [];

        $out[] = 'CREATE TABLE IF NOT EXISTS ' . $T('schema_version') . ' (
            version SMALLINT UNSIGNED NOT NULL,
            applied_at DATETIME NOT NULL,
            PRIMARY KEY (version)
        )' . $opts;

        // ONE ACTIVE RUN PER PROJECT, enforced by the storage engine rather than
        // by a read-then-write check in PHP, which is a race by construction.
        // active_slot is 1 while the run is live and NULL on every terminal
        // transition; MySQL permits unlimited NULLs in a UNIQUE index, so "at
        // most one active run per project" becomes structurally unviolatable.
        $out[] = 'CREATE TABLE IF NOT EXISTS ' . $T('scan_run') . ' (
            run_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            run_uuid BINARY(16) NOT NULL,
            project_id INT UNSIGNED NOT NULL,
            run_seq BIGINT UNSIGNED NOT NULL,
            generation_id BIGINT UNSIGNED NOT NULL,
            created_by VARCHAR(255) NOT NULL,
            scope_dag VARCHAR(255) NULL,
            scope_kind VARCHAR(16) NOT NULL,
            run_kind VARCHAR(16) NOT NULL,
            baseline_generation BIGINT UNSIGNED NULL,
            phase VARCHAR(24) NOT NULL,
            terminal VARCHAR(16) NULL,
            coverage VARCHAR(32) NOT NULL,
            detail VARCHAR(16) NOT NULL,
            values_state VARCHAR(24) NOT NULL,
            policy_json MEDIUMTEXT NOT NULL,
            policy_revision INT UNSIGNED NOT NULL,
            fingerprint CHAR(64) NOT NULL,
            fence_open VARCHAR(64) NULL,
            fence_target VARCHAR(64) NULL,
            manifest_total BIGINT UNSIGNED NOT NULL DEFAULT 0,
            manifest_done BIGINT UNSIGNED NOT NULL DEFAULT 0,
            cursor_ordinal BIGINT UNSIGNED NOT NULL DEFAULT 0,
            -- Catch-up walks the change log by record id and rolls up findings
            -- by finding id, and both must survive the request they started in.
            -- A cursor that lived only in a variable would make every reconciler
            -- restart from the beginning, which on a project with a long change
            -- log is a phase that never finishes.
            catchup_cursor VARBINARY(255) NULL,
            catchup_round SMALLINT UNSIGNED NOT NULL DEFAULT 0,
            catchup_dirty TINYINT UNSIGNED NOT NULL DEFAULT 0,
            rollup_cursor BIGINT UNSIGNED NOT NULL DEFAULT 0,
            detail_rows BIGINT UNSIGNED NOT NULL DEFAULT 0,
            detail_bytes BIGINT UNSIGNED NOT NULL DEFAULT 0,
            lease_owner VARBINARY(64) NULL,
            lease_epoch BIGINT UNSIGNED NOT NULL DEFAULT 0,
            lease_expires_at DATETIME NULL,
            cancel_requested_at DATETIME NULL,
            error_summary TEXT NULL,
            terminal_reason VARCHAR(255) NULL,
            created_at DATETIME NOT NULL,
            updated_at DATETIME NOT NULL,
            active_slot TINYINT UNSIGNED NULL,
            PRIMARY KEY (run_id),
            UNIQUE KEY uq_run_uuid (run_uuid),
            UNIQUE KEY uq_project_active (project_id, active_slot),
            KEY ix_project_created (project_id, created_at)
        )' . $opts;

        // (run_id, ordinal) is the traversal key: the worker claims a bounded
        // ordinal range, so progress is a cursor rather than a scan of states.
        // record_id_bin is the WORKER LOCATOR and is never hashed - a hashed
        // presentation id cannot be handed back to REDCap to read a record.
        $out[] = 'CREATE TABLE IF NOT EXISTS ' . $T('scan_record') . ' (
            run_id BIGINT UNSIGNED NOT NULL,
            ordinal BIGINT UNSIGNED NOT NULL,
            record_id_bin VARBINARY(255) NOT NULL,
            record_hash BINARY(32) NOT NULL,
            dag_at_fence VARCHAR(255) NULL,
            state TINYINT UNSIGNED NOT NULL DEFAULT 0,
            attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
            version_before VARCHAR(64) NULL,
            version_after VARCHAR(64) NULL,
            version_scanned VARCHAR(64) NULL,
            error_code VARCHAR(64) NULL,
            updated_at DATETIME NOT NULL,
            PRIMARY KEY (run_id, ordinal),
            UNIQUE KEY uq_run_record (run_id, record_hash),
            KEY ix_run_state (run_id, state)
        )' . $opts;

        // Sequence intervals, so an incremental run closes and reopens only the
        // rows its changed records touch while an "as of run N" view stays
        // reproducible. One active version per identity is enforced the same way
        // as the run slot: active rows carry active_slot=1, closed rows NULL.
        $out[] = 'CREATE TABLE IF NOT EXISTS ' . $T('finding') . ' (
            finding_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            generation_id BIGINT UNSIGNED NOT NULL,
            finding_identity BINARY(32) NOT NULL,
            valid_from_seq BIGINT UNSIGNED NOT NULL,
            valid_to_seq BIGINT UNSIGNED NULL,
            active_slot TINYINT UNSIGNED NULL,
            record_hash BINARY(32) NOT NULL,
            record_id_bin VARBINARY(255) NOT NULL,
            event_id INT UNSIGNED NULL,
            arm_id INT UNSIGNED NULL,
            instance INT UNSIGNED NOT NULL DEFAULT 1,
            host_form VARCHAR(128) NOT NULL,
            field VARCHAR(128) NOT NULL,
            rule_source_id VARBINARY(128) NOT NULL,
            rule_revision CHAR(64) NOT NULL,
            rule_ord INT UNSIGNED NOT NULL,
            check_type VARCHAR(32) NOT NULL,
            reason_code VARCHAR(64) NOT NULL,
            reason_bits INT UNSIGNED NOT NULL DEFAULT 0,
            severity TINYINT UNSIGNED NOT NULL DEFAULT 0,
            dag_key VARCHAR(255) NULL,
            status_key TINYINT NULL,
            value_bin VARBINARY(255) NULL,
            value_len INT UNSIGNED NULL,
            value_fingerprint BINARY(32) NULL,
            value_truncated TINYINT UNSIGNED NOT NULL DEFAULT 0,
            value_binary TINYINT UNSIGNED NOT NULL DEFAULT 0,
            value_expires_at DATETIME NULL,
            -- Duplicate findings are produced by a finalizer that may have to
            -- restart a group, so they carry which group they belong to and
            -- which finalizer pass wrote them. A staged row has active_slot NULL
            -- and is invisible to every report query; publication flips it. Both
            -- are NULL for every ordinary finding, which is most of them.
            group_hmac BINARY(32) NULL,
            stage_epoch BIGINT UNSIGNED NULL,
            PRIMARY KEY (finding_id),
            UNIQUE KEY uq_active_identity (generation_id, finding_identity, active_slot),
            -- ONE STAGED ROW PER IDENTITY PER FINALIZER PASS. The active-identity
            -- key above cannot do this job: a staged row has active_slot NULL,
            -- and MySQL treats every NULL in a unique index as distinct, so a
            -- retried emission page would insert a second copy of every row it
            -- had already written. Ordinary findings have a NULL stage_epoch and
            -- are unconstrained by this key, which is exactly right - their
            -- uniqueness is the active one.
            UNIQUE KEY uq_staged_identity (generation_id, finding_identity, stage_epoch),
            KEY ix_page (generation_id, active_slot, finding_id),
            KEY ix_group_stage (generation_id, group_hmac, stage_epoch, finding_id),
            KEY ix_filter_form (generation_id, active_slot, host_form, finding_id),
            KEY ix_filter_reason (generation_id, active_slot, reason_code, finding_id),
            KEY ix_filter_dag (generation_id, active_slot, dag_key, finding_id),
            KEY ix_record (generation_id, record_hash)
        )' . $opts;

        // The group key is the HMAC, never the value: a Notes field can be 64 KB
        // and holding it per candidate is a second copy of the project. The full
        // tuple is re-read for a group that actually collides, under the stable
        // -read protocol, and compared byte-for-byte in PHP - MySQL's TRIM and
        // PAD SPACE collations do not agree with PHP's trim().
        $out[] = 'CREATE TABLE IF NOT EXISTS ' . $T('unique_candidate') . ' (
            candidate_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            generation_id BIGINT UNSIGNED NOT NULL,
            rule_source_id VARBINARY(128) NOT NULL,
            rule_revision CHAR(64) NOT NULL,
            group_hmac BINARY(32) NOT NULL,
            scope_key VARCHAR(255) NOT NULL,
            record_hash BINARY(32) NOT NULL,
            record_id_bin VARBINARY(255) NOT NULL,
            event_id INT UNSIGNED NULL,
            instance INT UNSIGNED NOT NULL DEFAULT 1,
            host_form VARCHAR(128) NOT NULL,
            field VARCHAR(128) NOT NULL,
            version_scanned VARCHAR(64) NULL,
            PRIMARY KEY (candidate_id),
            UNIQUE KEY uq_candidate (generation_id, group_hmac, record_hash, field, event_id, instance),
            KEY ix_group (generation_id, group_hmac)
        )' . $opts;

        $out[] = 'CREATE TABLE IF NOT EXISTS ' . $T('unique_group') . ' (
            group_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            generation_id BIGINT UNSIGNED NOT NULL,
            group_hmac BINARY(32) NOT NULL,
            candidate_epoch BIGINT UNSIGNED NOT NULL DEFAULT 0,
            verify_cursor BIGINT UNSIGNED NOT NULL DEFAULT 0,
            emit_cursor BIGINT UNSIGNED NOT NULL DEFAULT 0,
            phase VARCHAR(24) NOT NULL,
            representative VARBINARY(255) NULL,
            staged_epoch BIGINT UNSIGNED NULL,
            published_epoch BIGINT UNSIGNED NULL,
            distinct_records INT UNSIGNED NOT NULL DEFAULT 0,
            collision_state TINYINT UNSIGNED NOT NULL DEFAULT 0,
            PRIMARY KEY (group_id),
            UNIQUE KEY uq_group (generation_id, group_hmac)
        )' . $opts;

        // Installation-wide, not per project: the resource being rationed is the
        // server, and two projects scanning at once cost the same as one project
        // scanning twice. Rows are precreated so leasing is an UPDATE with a
        // predicate rather than an INSERT that can race.
        $out[] = 'CREATE TABLE IF NOT EXISTS ' . $T('scan_worker_slot') . ' (
            slot_no SMALLINT UNSIGNED NOT NULL,
            owner VARBINARY(64) NULL,
            epoch BIGINT UNSIGNED NOT NULL DEFAULT 0,
            run_id BIGINT UNSIGNED NULL,
            expires_at DATETIME NULL,
            PRIMARY KEY (slot_no)
        )' . $opts;

        // Counted and sampled, never listed. 100,000 unreadable records is one
        // row here; it was 100,000 strings in RAM in the legacy path.
        $out[] = 'CREATE TABLE IF NOT EXISTS ' . $T('scan_aggregate') . ' (
            aggregate_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            run_id BIGINT UNSIGNED NOT NULL,
            kind VARCHAR(48) NOT NULL,
            -- NOT NULL with an empty default, and that is correctness rather
            -- than tidiness. The unique key below is what makes an aggregate
            -- ACCUMULATE across bounded pages, and MySQL counts every NULL in a
            -- unique index as distinct - so a nullable axis would give every
            -- page a row of its own and the summary would report the count of
            -- one page as the whole. No Data Access Group is a real answer and
            -- the empty string is how it is written. (Second time this trap has
            -- been found here; the first was the staged findings key.)
            axis1 VARCHAR(255) NOT NULL DEFAULT \'\',
            axis2 VARCHAR(255) NOT NULL DEFAULT \'\',
            cnt BIGINT UNSIGNED NOT NULL DEFAULT 0,
            samples TEXT NULL,
            blocks_coverage TINYINT UNSIGNED NOT NULL DEFAULT 0,
            PRIMARY KEY (aggregate_id),
            UNIQUE KEY uq_aggregate (run_id, kind, axis1, axis2),
            KEY ix_run_kind (run_id, kind)
        )' . $opts;

        // Labels once per run, never once per finding. At 4.9M findings the
        // difference between a joined label and a stored one is the difference
        // between a report and a second copy of the project.
        $out[] = 'CREATE TABLE IF NOT EXISTS ' . $T('scan_dim') . ' (
            dim_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            generation_id BIGINT UNSIGNED NOT NULL,
            kind VARCHAR(32) NOT NULL,
            dim_key VARBINARY(191) NOT NULL,
            label TEXT NULL,
            meta MEDIUMTEXT NULL,
            PRIMARY KEY (dim_id),
            UNIQUE KEY uq_dim (generation_id, kind, dim_key)
        )' . $opts;

        $out[] = 'CREATE TABLE IF NOT EXISTS ' . $T('scan_audit') . ' (
            audit_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            project_id INT UNSIGNED NOT NULL,
            run_id BIGINT UNSIGNED NULL,
            event VARCHAR(48) NOT NULL,
            actor VARCHAR(255) NULL,
            detail TEXT NULL,
            created_at DATETIME NOT NULL,
            PRIMARY KEY (audit_id),
            KEY ix_project_created (project_id, created_at)
        )' . $opts;

        return $out;
    }

    /**
     * Version 2: project scoping, the identity fix's storage, and three tables.
     *
     * RETURNS DESCRIPTORS, NOT STRINGS, and that difference is load-bearing.
     * ALTER TABLE x ADD COLUMN y FAILS if y already exists, and migrate() fails
     * closed on the first statement error - so a migration interrupted between
     * two ALTERs could never be resumed, which breaks this class's promise that
     * running it against a half-created schema completes it, and kills the
     * repair branch that re-applies every version when a table has gone
     * missing. Each descriptor carries a skipIf predicate, checked against
     * information_schema in the same preparable form health() already uses.
     *
     * "Idempotent by construction" becomes idempotent BY CHECK from here on.
     * Allow-listing MySQL's 1060/1061/1091 would have been cheaper and is
     * wrong: those codes are shared with real errors, and this class's whole
     * design is to fail loud.
     *
     * NO ALGORITHM=INPLACE, LOCK=NONE. Naming the algorithm turns "this server
     * cannot do it online" into a migration FAILURE. Let the server choose.
     *
     * @return array[] each ['sql' => string, 'skipIf' => ?array]
     */
    private static function statementsV2()
    {
        $T = function ($s) { return self::table($s); };
        $opts = ' ENGINE=InnoDB ROW_FORMAT=DYNAMIC DEFAULT CHARSET=utf8mb4';
        $out = [];

        $create = function ($sql) use (&$out) { $out[] = ['sql' => $sql, 'skipIf' => null]; };
        $col = function ($table, $column, $sql) use (&$out) {
            $out[] = ['sql' => $sql, 'skipIf' => ['column', $table, $column]];
        };
        $idx = function ($table, $index, $sql) use (&$out) {
            $out[] = ['sql' => $sql, 'skipIf' => ['index', $table, $index]];
        };

        // -- new tables ------------------------------------------------------

        // THE GENERATION IS A PER-PROJECT SEQUENCE, which is the whole of the
        // root cause. It was the literal 1 for every run of every project, so
        // the second scan of any project re-inserted identities that were
        // already there and the batch was refused - forty times, identically,
        // in the pilot, with no exit, because a rolled-back commit could not
        // increment the attempt counter that was supposed to give up.
        //
        // ONE counter, not two: run_seq and generation_id are the same
        // monotonic number for a full run, and that is what makes
        // valid_from_seq/valid_to_seq a real interval rather than two columns
        // that happen to be filled in.
        $create('CREATE TABLE IF NOT EXISTS ' . $T('project_seq') . ' (
            project_id INT UNSIGNED NOT NULL,
            next_seq BIGINT UNSIGNED NOT NULL DEFAULT 1,
            PRIMARY KEY (project_id)
        )' . $opts);

        // Planning becomes a resumable phase. It used to walk, hash and insert
        // the entire record list inside the single scan-start request, with
        // both of ScanPlanner::stream()'s guards passed as null - so a project
        // large enough to exceed max_execution_time died mid-walk, an
        // uncatchable fatal, leaving a run in `planning` holding the project's
        // only slot with nothing anywhere able to reap it.
        //
        // plan_carry is MEDIUMBLOB because it must be: it holds a tie page of
        // record ids at up to 255 bytes each, hex-encoded and joined, which
        // exceeds BLOB's 65,535 limit.
        $create('CREATE TABLE IF NOT EXISTS ' . $T('scan_plan') . ' (
            run_id BIGINT UNSIGNED NOT NULL,
            plan_cursor VARBINARY(255) NULL,
            plan_carry MEDIUMBLOB NULL,
            plan_pages INT UNSIGNED NOT NULL DEFAULT 0,
            plan_listed BIGINT UNSIGNED NOT NULL DEFAULT 0,
            plan_out_of_scope BIGINT UNSIGNED NOT NULL DEFAULT 0,
            plan_attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
            plan_done TINYINT UNSIGNED NOT NULL DEFAULT 0,
            updated_at DATETIME NOT NULL,
            PRIMARY KEY (run_id)
        )' . $opts);

        // The survey uniqueness endpoint is unauthenticated and rate-limits
        // itself with a read-modify-write over a system setting, so concurrent
        // requests lose increments - worst exactly under the flood the tier was
        // written for. A counter the database owns cannot lose one.
        $create('CREATE TABLE IF NOT EXISTS ' . $T('rate_bucket') . ' (
            project_id INT UNSIGNED NOT NULL,
            bucket INT UNSIGNED NOT NULL,
            hits INT UNSIGNED NOT NULL DEFAULT 0,
            PRIMARY KEY (project_id, bucket)
        )' . $opts);

        // -- scan_run --------------------------------------------------------

        $r = $T('scan_run');
        // How far the previous generation's active rows have been closed, so
        // superseding is resumable rather than one unbounded statement.
        $col($r, 'supersede_cursor',
            'ALTER TABLE ' . $r . ' ADD COLUMN supersede_cursor BIGINT UNSIGNED NOT NULL DEFAULT 0');
        // updated_at moves on every touch, including a touch that did nothing.
        // "Has this run made PROGRESS" is a different question, and the
        // stale-run reaper is the caller that needs it.
        $col($r, 'progress_at',
            'ALTER TABLE ' . $r . ' ADD COLUMN progress_at DATETIME NULL');
        // The outcome, persisted rather than re-derived on every read. NULL is
        // "not yet decided", which is distinct from decided-and-false.
        $col($r, 'clean',
            'ALTER TABLE ' . $r . ' ADD COLUMN clean TINYINT UNSIGNED NULL');
        $col($r, 'gap_count',
            'ALTER TABLE ' . $r . ' ADD COLUMN gap_count BIGINT UNSIGNED NOT NULL DEFAULT 0');
        $col($r, 'rule_problem_count',
            'ALTER TABLE ' . $r . ' ADD COLUMN rule_problem_count BIGINT UNSIGNED NOT NULL DEFAULT 0');
        // Records that reached a terminal state WITHOUT being examined, counted
        // apart from manifest_done. A progress figure that counts them reads
        // 100% over a run that examined a fraction, which is how a wedged run
        // came to look finished.
        $col($r, 'not_examined',
            'ALTER TABLE ' . $r . ' ADD COLUMN not_examined BIGINT UNSIGNED NOT NULL DEFAULT 0');

        // -- scan_record -----------------------------------------------------

        // PER-RECORD CLAIM TOKENS. lease_epoch is incremented in exactly one
        // statement in the whole codebase, inside cancel(), so takeover fencing
        // did not exist: a second worker could re-claim a stale worker's rows
        // while both held the same epoch, and the first worker's later commit
        // passed the fence. Bumping the epoch on takeover was the obvious fix
        // and is wrong - it invalidates the whole run's fence rather than the
        // records that actually moved. The claim belongs on the row.
        $rec = $T('scan_record');
        $col($rec, 'claim_owner',
            'ALTER TABLE ' . $rec . ' ADD COLUMN claim_owner VARBINARY(64) NULL');
        $col($rec, 'claim_seq',
            'ALTER TABLE ' . $rec . ' ADD COLUMN claim_seq BIGINT UNSIGNED NOT NULL DEFAULT 0');

        // -- finding ---------------------------------------------------------

        // uv_finding, uv_unique_candidate, uv_unique_group and uv_scan_dim
        // carried NO project_id at all, and every query over them filtered by
        // generation alone. Reproduced against MySQL 8.0.46: one project's
        // rollup wrote another project's instrument and Data Access Group names
        // into its summary; one project's retention purge deleted every
        // project's findings installation-wide; and one project's unfinished
        // duplicate group blocked a different project's run from ever
        // finishing. The finding IDENTITY was always project-safe, which is
        // exactly why the corruption was silent instead of a key error.
        //
        // DEFAULT 0 IS PERMANENT, not a migration convenience. It is what lets
        // ADD COLUMN succeed against a populated table, and removing it later
        // would make every insert written before the code catches up fail under
        // STRICT_TRANS_TABLES. The fail-loud lives in PHP: the writers refuse a
        // missing or zero project id.
        $f = $T('finding');
        $col($f, 'project_id',
            'ALTER TABLE ' . $f . ' ADD COLUMN project_id INT UNSIGNED NOT NULL DEFAULT 0 AFTER finding_id');

        // Every key rebuilt with project_id LEADING, so a project-scoped query
        // can use it. Dropped and added in one statement each, so the table is
        // walked once per key rather than twice.
        $idx($f, 'uq_active_identity_v2', 'ALTER TABLE ' . $f . '
            DROP INDEX uq_active_identity,
            ADD UNIQUE KEY uq_active_identity_v2 (project_id, generation_id, finding_identity, active_slot)');
        $idx($f, 'uq_staged_identity_v2', 'ALTER TABLE ' . $f . '
            DROP INDEX uq_staged_identity,
            ADD UNIQUE KEY uq_staged_identity_v2 (project_id, generation_id, finding_identity, stage_epoch)');
        $idx($f, 'ix_page_v2', 'ALTER TABLE ' . $f . '
            DROP INDEX ix_page,
            ADD KEY ix_page_v2 (project_id, generation_id, active_slot, finding_id)');
        $idx($f, 'ix_group_stage_v2', 'ALTER TABLE ' . $f . '
            DROP INDEX ix_group_stage,
            ADD KEY ix_group_stage_v2 (project_id, generation_id, group_hmac, stage_epoch, finding_id)');
        $idx($f, 'ix_filter_form_v2', 'ALTER TABLE ' . $f . '
            DROP INDEX ix_filter_form,
            ADD KEY ix_filter_form_v2 (project_id, generation_id, active_slot, host_form, finding_id)');
        $idx($f, 'ix_filter_reason_v2', 'ALTER TABLE ' . $f . '
            DROP INDEX ix_filter_reason,
            ADD KEY ix_filter_reason_v2 (project_id, generation_id, active_slot, reason_code, finding_id)');
        $idx($f, 'ix_filter_dag_v2', 'ALTER TABLE ' . $f . '
            DROP INDEX ix_filter_dag,
            ADD KEY ix_filter_dag_v2 (project_id, generation_id, active_slot, dag_key, finding_id)');

        // ix_record IS WIDENED, NOT DROPPED, and three separate specs asked for
        // it to be dropped as pure write cost. They were right about the tree
        // as it shipped - no query filtered uv_finding by record_hash - and
        // wrong from the moment a re-examined record has to close its own prior
        // findings, which is exactly "WHERE <project/generation> AND
        // record_hash = ? AND active_slot = 1", run once per record per batch.
        // Measured on 125,000 findings: 1.690 ms with this key, 333.527 ms
        // without it, because the optimiser falls back to the identity key and
        // examines 61,268 rows. The trailing active_slot is the part that must
        // not be lost.
        $idx($f, 'ix_record_v2', 'ALTER TABLE ' . $f . '
            DROP INDEX ix_record,
            ADD KEY ix_record_v2 (project_id, generation_id, record_hash, active_slot)');

        // The report filters by check type. Without this it filters by scan.
        $idx($f, 'ix_filter_type', 'ALTER TABLE ' . $f . '
            ADD KEY ix_filter_type (project_id, generation_id, active_slot, check_type, finding_id)');

        // -- unique_candidate ------------------------------------------------

        $uc = $T('unique_candidate');
        $col($uc, 'project_id',
            'ALTER TABLE ' . $uc . ' ADD COLUMN project_id INT UNSIGNED NOT NULL DEFAULT 0 AFTER candidate_id');
        // event_id BECOMES NOT NULL WITH A ZERO SENTINEL, and this is
        // correctness rather than tidiness. It is NULL on every classic
        // project, MySQL counts each NULL in a unique index as distinct, so
        // insertCandidate's ON DUPLICATE KEY UPDATE never fired there and
        // duplicate candidate rows accumulated. Harmless only because
        // discover() counts DISTINCT record hashes - one line away from
        // reporting a duplicate that is one record counted twice. Every reader
        // maps 0 back to null at the boundary.
        $out[] = ['sql' => 'ALTER TABLE ' . $uc . ' MODIFY COLUMN event_id INT UNSIGNED NOT NULL DEFAULT 0',
                  'skipIf' => ['notnull', $uc, 'event_id']];
        $idx($uc, 'uq_candidate_v2', 'ALTER TABLE ' . $uc . '
            DROP INDEX uq_candidate,
            ADD UNIQUE KEY uq_candidate_v2 (project_id, generation_id, group_hmac, record_hash, field, event_id, instance)');
        $idx($uc, 'ix_group_v2', 'ALTER TABLE ' . $uc . '
            DROP INDEX ix_group,
            ADD KEY ix_group_v2 (project_id, generation_id, group_hmac)');

        // -- unique_group ----------------------------------------------------

        $ug = $T('unique_group');
        $col($ug, 'project_id',
            'ALTER TABLE ' . $ug . ' ADD COLUMN project_id INT UNSIGNED NOT NULL DEFAULT 0 AFTER group_id');
        $idx($ug, 'uq_group_v2', 'ALTER TABLE ' . $ug . '
            DROP INDEX uq_group,
            ADD UNIQUE KEY uq_group_v2 (project_id, generation_id, group_hmac)');
        // nextUnfinished() filters on phase and had no index for it, so it
        // walked the group index and got slower as groups were published:
        // measured 2.88 ms with none settled, 283.82 ms with all settled, and a
        // flat 1.49-1.73 ms with this key.
        $idx($ug, 'ix_pending', 'ALTER TABLE ' . $ug . '
            ADD KEY ix_pending (project_id, generation_id, phase, group_hmac)');

        // -- scan_dim --------------------------------------------------------

        $d = $T('scan_dim');
        $col($d, 'project_id',
            'ALTER TABLE ' . $d . ' ADD COLUMN project_id INT UNSIGNED NOT NULL DEFAULT 0 AFTER dim_id');
        $idx($d, 'uq_dim_v2', 'ALTER TABLE ' . $d . '
            DROP INDEX uq_dim,
            ADD UNIQUE KEY uq_dim_v2 (project_id, generation_id, kind, dim_key)');

        return $out;
    }

    /**
     * Version 3: the day a @UVWINDOW verdict was judged against (the day the
     * value was saved) on each finding, for the report's "Judged against"
     * sentence. NULL for every other finding. A descriptor like version 2's,
     * so an interrupted migration resumes.
     *
     * @return array[] each ['sql' => string, 'skipIf' => ?array]
     */
    private static function statementsV3()
    {
        $f = self::table('finding');
        return [
            ['sql' => 'ALTER TABLE ' . $f . ' ADD COLUMN as_of VARCHAR(16) NULL',
             'skipIf' => ['column', $f, 'as_of']],
        ];
    }

    /**
     * Version 4: uv_unique_candidate.lookup.
     *
     * A candidate with lookup = 1 is a value a @UVUNIQUE rule looks in - an
     * "also" field, or a field of a record the rule's "when" does not check -
     * rather than a value it checks. It counts towards its group's records and
     * is re-read with them, and it is never reported. discover() settles a
     * group with no checked value without verifying it, and emit() writes
     * findings for checked values only.
     *
     * DEFAULT 0, so every row written before the column existed stays what it
     * was: a checked value. One ALTER, skipped when the column is there, like
     * every version-2 statement.
     *
     * @return array[] each ['sql' => string, 'skipIf' => ?array]
     */
    private static function statementsV4()
    {
        $uc = self::table('unique_candidate');
        return [['sql' => 'ALTER TABLE ' . $uc . ' ADD COLUMN lookup TINYINT UNSIGNED NOT NULL DEFAULT 0',
                 'skipIf' => ['column', $uc, 'lookup']]];
    }

    /**
     * Version 5: the z-score of a growth-reference (@UVRANGE "reference")
     * finding, as the text both runtimes print ("-3.40"), and the id of the
     * reference it was judged against, for the report. A rule may hold one
     * branch per reference, so the reference is the finding's, not the rule's.
     * NULL for every other finding. Two ALTERs, each skipped when its column is
     * there.
     *
     * @return array[] each ['sql' => string, 'skipIf' => ?array]
     */
    private static function statementsV5()
    {
        $f = self::table('finding');
        return [['sql' => 'ALTER TABLE ' . $f . ' ADD COLUMN z_score VARCHAR(16) NULL',
                 'skipIf' => ['column', $f, 'z_score']],
                ['sql' => 'ALTER TABLE ' . $f . ' ADD COLUMN growth_reference VARCHAR(64) NULL',
                 'skipIf' => ['column', $f, 'growth_reference']]];
    }

    /**
     * Version 6: the value index of the live @UVUNIQUE and @UVEXISTS lookups
     * (LookupIndex). Four CREATE TABLE IF NOT EXISTS, the same statements
     * ensureLookupIndex() runs on an installation that never turns the scan on.
     *
     * @return array[] each ['sql' => string, 'skipIf' => ?array]
     */
    private static function statementsV6()
    {
        $out = [];
        foreach (self::lookupIndexDdl() as $sql) $out[] = ['sql' => $sql, 'skipIf' => null];
        return $out;
    }

    /**
     * The lookup index's tables.
     *
     * uv_lookup_key: one row per (project, field, key, record). The key is 16
     * bytes of a keyed hash of the value's lookup key (LookupIndex::keyOf; a
     * plain MD5 up to key version 1, FRM-7), so a value of any length fits and
     * two keys that collide only add a record the caller confirms. Record ids and field
     * names are VARBINARY: compared as bytes, as the data table's rows are
     * matched, and a record id of 100 characters can take 400 bytes. `gen` is
     * the build that wrote the key, so a rebuild can clear the keys it did not
     * write. uv_lookup_field: how each field's keys were built, whether they
     * are complete, the build running now, when a lookup asked for a build
     * the cron must do and when a lookup last asked for the field.
     * uv_lookup_sync: how far each project's log has been read.
     * uv_lookup_record: the log position each record was last indexed at.
     *
     * @return string[]
     */
    private static function lookupIndexDdl()
    {
        $opts = ' ENGINE=InnoDB ROW_FORMAT=DYNAMIC DEFAULT CHARSET=utf8mb4';
        return [
            'CREATE TABLE IF NOT EXISTS ' . self::table('lookup_key') . ' (
                project_id INT UNSIGNED NOT NULL,
                field_name VARBINARY(100) NOT NULL,
                key_hash BINARY(16) NOT NULL,
                record VARBINARY(400) NOT NULL,
                gen INT UNSIGNED NOT NULL DEFAULT 0,
                PRIMARY KEY (project_id, field_name, key_hash, record),
                KEY ix_record (project_id, record, field_name)
            )' . $opts,
            'CREATE TABLE IF NOT EXISTS ' . self::table('lookup_field') . ' (
                project_id INT UNSIGNED NOT NULL,
                field_name VARBINARY(100) NOT NULL,
                spec VARCHAR(80) NOT NULL,
                ready TINYINT UNSIGNED NOT NULL DEFAULT 0,
                built_at INT UNSIGNED NOT NULL DEFAULT 0,
                gen INT UNSIGNED NOT NULL DEFAULT 0,
                building_at INT UNSIGNED NOT NULL DEFAULT 0,
                wanted_at INT UNSIGNED NOT NULL DEFAULT 0,
                asked_at INT UNSIGNED NOT NULL DEFAULT 0,
                wipe TINYINT UNSIGNED NOT NULL DEFAULT 0,
                PRIMARY KEY (project_id, field_name)
            )' . $opts,
            'CREATE TABLE IF NOT EXISTS ' . self::table('lookup_sync') . ' (
                project_id INT UNSIGNED NOT NULL,
                log_table VARCHAR(64) NOT NULL,
                data_table VARCHAR(64) NOT NULL,
                synced_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
                meta_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
                build_after INT UNSIGNED NOT NULL DEFAULT 0,
                samples VARCHAR(1000) NOT NULL,
                PRIMARY KEY (project_id)
            )' . $opts,
            'CREATE TABLE IF NOT EXISTS ' . self::table('lookup_record') . ' (
                project_id INT UNSIGNED NOT NULL,
                record VARBINARY(400) NOT NULL,
                version BIGINT UNSIGNED NOT NULL,
                PRIMARY KEY (project_id, record)
            )' . $opts,
        ];
    }

    /**
     * Version 7: whether a reason (@UVJUSTIFY) stands for the finding, 1 or
     * 0. The rollup counts the two apart and a scan whose findings all have a
     * reason is clean (ScanPromotion::tally). 0 for every existing row, which
     * is what every finding stored before the tag existed was. And the run's
     * count of the stored rows that carry it, beside detail_rows, so a run
     * still working says its open findings and those saved with a reason
     * apart (ScanPromotion::findingsOf, justifiedOf). 0 for every existing
     * run. Two ALTERs, each skipped when its column is there.
     *
     * VERSION 7 shipped in 2.4.0 and is frozen, as 1 and 2 are. Before that
     * it stayed open. 2.3.0-rc.3 ships version 6 (the lookup index), so these
     * columns, which this branch first wrote as version 6, are version 7. A
     * test database made on this branch before then says version 6 and has
     * no lookup tables: drop it and create it again.
     */
    private static function statementsV7()
    {
        $f = self::table('finding');
        $r = self::table('scan_run');
        return [['sql' => 'ALTER TABLE ' . $f . ' ADD COLUMN justified TINYINT UNSIGNED NOT NULL DEFAULT 0',
                 'skipIf' => ['column', $f, 'justified']],
                ['sql' => 'ALTER TABLE ' . $r . ' ADD COLUMN detail_justified BIGINT UNSIGNED NOT NULL DEFAULT 0',
                 'skipIf' => ['column', $r, 'detail_justified']]];
    }

    /**
     * Version 8: what a run holds open (reviews rvf1-3, W5F-N2, W5F-N1).
     *
     * uv_scan_record.unstored is how many findings the detail budget left out
     * of the record's latest examination in the run, and
     * uv_scan_record.stored_findings how many it stored. They are set when the
     * record is committed done, kept when catch-up sends it back to be read
     * again (its findings stay active until a new reading replaces them,
     * review rvc1-2), replaced by the next reading's or withdrawn when that
     * reading ends unread, and zeroed when the record is deleted, leaves the
     * run's group or is retired. 0 on every row that exists when they are added,
     * which is what those rows hold under the old counting too, since nothing
     * read them per record.
     *
     * uv_scan_run.open_unstored and uv_scan_run.open_findings are the run's
     * sums of them, kept in the same transactions. NULL, WITH NO DEFAULT, and
     * written 0 by this build's startRun() (review rvc1-3). A NULL run is
     * counted the old way (the run-wide detail-unstored aggregate and
     * detail_rows), because it did not keep the counts from its start: every
     * run that exists at the upgrade, and every run the previous build starts
     * while the upgrade runs. The previous build passes health() until the
     * version row is written, and its INSERT names neither column, so a
     * DEFAULT 0 set mid-migration (as this version first did) made such a run
     * read as one that kept counts no commit of its build maintained.
     *
     * uv_scan_record.stored_justified and uv_scan_record.unstored_justified
     * are how many of those two a reason (@UVJUSTIFY) stands for, and
     * uv_scan_run.open_justified and uv_scan_run.open_unstored_justified the
     * run's sums of them. They are written in the same statements as the
     * columns they qualify and sit in the same two ALTERs, NULL and 0 as
     * those are, so a run that keeps counts says its open findings and the
     * ones saved with a reason apart without reading its aggregates
     * (ScanPromotion::findingsOf, justifiedOf).
     *
     * ONE ALTER PER TABLE for the counts, so MySQL 5.7, which rebuilds a
     * table for every ADD COLUMN, rebuilds uv_scan_record once; 8.0 and
     * MariaDB add the columns in place either way. Each is skipped when its
     * first column is there: the columns of one ALTER arrive together or not
     * at all.
     *
     * uv_unique_candidate.branch is the branch of the @UVUNIQUE rule that
     * offered the candidate, NULL for a rule with none (review rv11a2-2).
     * UniqueFinalizer writes a duplicate's reason_bits from it, as every other
     * writer does from its finding's branch; with no column it wrote 0, and a
     * branched rule's duplicate read with the rule's top-level wording.
     *
     * uv_unique_candidate.ix_record (project_id, generation_id, record_hash)
     * is what lets catch-up delete the candidates of a record it sends back
     * to be read again, deletes or takes out of the run's group (W5F-N1):
     * record_hash is a prefix of neither uq_candidate_v2 nor ix_group_v2, so
     * without it that DELETE reads every candidate of the generation. An
     * index only; skipped once it exists. Its own statement, not the branch
     * column's: 8.0 adds the column in place and builds the index online,
     * where one ALTER holding both would rebuild the table.
     *
     * The data step after these is upgradeDataV8().
     *
     * VERSION 8 shipped in 2.4.0 and is frozen, as 1 and 2 are. Before that
     * it stayed open. scan/finish first wrote these changes as version 6, which
     * 2.3.0-rc.3 shipped as the lookup index, and version 7 is @UVJUSTIFY's,
     * so they are version 8. A test database made on that branch says
     * version 6, has these columns and no lookup tables: drop it and create
     * it again.
     *
     * @return array[] each ['sql' => string, 'skipIf' => ?array]
     */
    private static function statementsV8()
    {
        $run = self::table('scan_run');
        $rec = self::table('scan_record');
        $uc  = self::table('unique_candidate');
        return [['sql' => 'ALTER TABLE ' . $rec . ' ADD COLUMN unstored INT UNSIGNED NOT NULL DEFAULT 0, '
                        . 'ADD COLUMN stored_findings INT UNSIGNED NOT NULL DEFAULT 0, '
                        . 'ADD COLUMN stored_justified INT UNSIGNED NOT NULL DEFAULT 0, '
                        . 'ADD COLUMN unstored_justified INT UNSIGNED NOT NULL DEFAULT 0',
                 'skipIf' => ['column', $rec, 'unstored']],
                ['sql' => 'ALTER TABLE ' . $run . ' ADD COLUMN open_unstored BIGINT UNSIGNED NULL, '
                        . 'ADD COLUMN open_findings BIGINT UNSIGNED NULL, '
                        . 'ADD COLUMN open_justified BIGINT UNSIGNED NULL, '
                        . 'ADD COLUMN open_unstored_justified BIGINT UNSIGNED NULL',
                 'skipIf' => ['column', $run, 'open_unstored']],
                ['sql' => 'ALTER TABLE ' . $uc . ' ADD COLUMN branch TINYINT UNSIGNED NULL',
                 'skipIf' => ['column', $uc, 'branch']],
                ['sql' => 'ALTER TABLE ' . $uc . ' ADD KEY ix_record (project_id, generation_id, record_hash)',
                 'skipIf' => ['index', $uc, 'ix_record']]];
    }

    /**
     * Version 9: uv_lookup_def, the definitions of the value index's composite
     * entries (LookupIndex::compositeCandidates()). One CREATE TABLE IF NOT
     * EXISTS, which ensureLookupIndex() runs too, on an installation that
     * never turns the scan on.
     *
     * FROZEN as 2.5.0 shipped it. A change added to a version after some
     * installation recorded it never reaches that installation: migrate()
     * trusts the number, and health() reads tables, not columns (review of
     * 2026-10-31). So the next change is the next version.
     *
     * @return array[] each ['sql' => string, 'skipIf' => ?array]
     */
    private static function statementsV9()
    {
        $out = [];
        foreach (self::lookupDefDdl() as $sql) $out[] = ['sql' => $sql, 'skipIf' => null];
        return $out;
    }

    /**
     * uv_lookup_def: one row per composite entry of the value index. `def` is
     * the entry's definition as JSON (its fields, their number marks, its
     * scope, and for each field the events where it repeats, with its form or
     * '' for a repeating event); the entry's spec in uv_lookup_field holds its
     * MD5, so a changed definition rebuilds it. `build_cursor` is where a
     * paused build goes on: one byte for its way through the records ('l' a
     * listing in byte order, 'w' a walk of REDCap's record index in its
     * collation's order), then the id of the last record it wrote, in clear
     * as uv_lookup_key.record is; up to 401 bytes, as a record id takes up to
     * 400. It is '' when no build is paused, and `build_gen` the generation
     * that build writes; a reset raises the entry's generation, so a cursor of
     * another one is ignored.
     *
     * @return string[]
     */
    private static function lookupDefDdl()
    {
        return ['CREATE TABLE IF NOT EXISTS ' . self::table('lookup_def') . ' (
                project_id INT UNSIGNED NOT NULL,
                field_name VARBINARY(100) NOT NULL,
                def MEDIUMBLOB NOT NULL,
                build_cursor VARBINARY(401) NOT NULL DEFAULT \'\',
                build_gen INT UNSIGNED NOT NULL DEFAULT 0,
                PRIMARY KEY (project_id, field_name)
            ) ENGINE=InnoDB ROW_FORMAT=DYNAMIC DEFAULT CHARSET=utf8mb4'];
    }

    /**
     * Version 10: the @UVCOUNTER ledger (CounterStore). Four CREATE TABLE IF
     * NOT EXISTS, which ensureCounterTables() runs too, on an installation
     * that never turns the scan on.
     *
     * FROZEN as 2.5.0 shipped it, as version 9 is.
     *
     * @return array[] each ['sql' => string, 'skipIf' => ?array]
     */
    private static function statementsV10()
    {
        $out = [];
        foreach (self::counterDdl() as $sql) $out[] = ['sql' => $sql, 'skipIf' => null];
        return $out;
    }

    /**
     * Version 11: uv_unique_candidate.cap, how many records may share the
     * candidate's value (@UVUNIQUE "max"). UniqueFinalizer settles a group
     * of no more records than that without reading it, and reports the rest
     * as "over-limit". Every candidate of a group has the same cap, since
     * "max" is part of the group key (ScanRuns::uniqueShape). DEFAULT 1, so
     * every row written before it keeps meaning what it meant. One ALTER,
     * skipped when the column is there (an installation that ran a test build
     * of @UVUNIQUE "max", which wrote it as version 9 or 10).
     *
     * Also uv_counter_group (counterGroupDdl), what stands for each Data
     * Access Group in a @UVCOUNTER's strata (CounterStore::groupToken), and
     * ix_unit on uv_counter_entry (counterUnitIndex).
     *
     * VERSION 11 STAYS OPEN until the release that ships it, then freezes as
     * the earlier versions did.
     *
     * @return array[] each ['sql' => string, 'skipIf' => ?array]
     */
    private static function statementsV11()
    {
        $uc = self::table('unique_candidate');
        $out = [['sql' => 'ALTER TABLE ' . $uc . ' ADD COLUMN cap SMALLINT UNSIGNED NOT NULL DEFAULT 1',
                 'skipIf' => ['column', $uc, 'cap']]];
        foreach (self::counterGroupDdl() as $sql) $out[] = ['sql' => $sql, 'skipIf' => null];
        $out[] = self::counterUnitIndex();
        return $out;
    }

    /**
     * ix_unit on uv_counter_entry: the entries that name one person of a
     * counter. CounterStore::dropUnit asks it whether another entry still
     * names a person whose owner's "key" was corrected (a rare save, but one
     * that would otherwise read every entry of the counter). Not part of
     * counterDdl(), which version 10 froze; skipped when the index is there.
     *
     * @return array ['sql' => string, 'skipIf' => array]
     */
    private static function counterUnitIndex()
    {
        $e = self::table('counter_entry');
        return ['sql' => 'ALTER TABLE ' . $e . ' ADD KEY ix_unit (project_id, counter_id, unit_key)',
                'skipIf' => ['index', $e, 'ix_unit']];
    }

    /**
     * uv_counter_group: one row per project and Data Access Group, the text
     * that stands for the group in a counter's strata. REDCap makes a
     * group's unique name from its name, so a rename renames it; the token
     * is the unique name the group had when a counter first saw it (or "#"
     * and its id when another group holds that text), and never changes.
     * Not part of counterDdl(), which version 10 froze with the tables of
     * 2.5.0.
     *
     * @return string[]
     */
    private static function counterGroupDdl()
    {
        return [
            'CREATE TABLE IF NOT EXISTS ' . self::table('counter_group') . ' (
                project_id INT UNSIGNED NOT NULL,
                group_id INT UNSIGNED NOT NULL,
                token VARBINARY(120) NOT NULL,
                created_at INT UNSIGNED NOT NULL,
                PRIMARY KEY (project_id, group_id),
                UNIQUE KEY uq_counter_group_token (project_id, token)
            ) ENGINE=InnoDB ROW_FORMAT=DYNAMIC DEFAULT CHARSET=utf8mb4',
        ];
    }

    /**
     * The @UVCOUNTER ledger. Record ids and field names are VARBINARY, as in
     * the lookup index. Stratum, part and unit keys are 16 bytes of a keyed
     * hash (CounterStore::stratumKey, unitKey), so no study value is kept in
     * clear.
     *
     * uv_counter_def: one row per counter (project, field). key_print says
     * which secret its keys were made with; a counter whose secret changed is
     * paused, never restarted (CounterStore::defOf). config_print names the
     * settings that decide where a number goes ("each", "scope", "with",
     * "key", "distinct", "caseSensitive"); a counter whose settings changed
     * after it gave a number is paused too. adopt_below: the numbers below it
     * were in the field before the counter was made, and no number below it
     * is ever given (CounterStore::allocate).
     * uv_counter: one row per counter and stratum, holding the next number.
     * uv_counter_entry: one row per counted record, event or instance. A
     * number is unique within its counter and stratum (uq_counter_seq); a
     * claim and a repeat hold no number of their own, and NULLs do not clash
     * in a UNIQUE key. claim_token fences the request that claimed the row.
     * label is the text written into the field (the number, or its "format").
     * retired is 0 for the entry of a record that is there; an entry whose
     * record was deleted, or whose record id was made again for another
     * record, is retired (CounterStore::retire): it keeps its number, so the
     * number is never given again, and frees its place for the new record.
     * uv_counter_unit: one row per distinct "key" value of a counter, so two
     * saves of one person cannot both get a number. retired follows the
     * owning entry.
     *
     * @return string[]
     */
    private static function counterDdl()
    {
        $opts = ' ENGINE=InnoDB ROW_FORMAT=DYNAMIC DEFAULT CHARSET=utf8mb4';
        return [
            'CREATE TABLE IF NOT EXISTS ' . self::table('counter_def') . ' (
                project_id INT UNSIGNED NOT NULL,
                counter_id VARBINARY(100) NOT NULL,
                key_print CHAR(8) NOT NULL,
                config_print CHAR(16) NOT NULL,
                adopt_below BIGINT UNSIGNED NOT NULL DEFAULT 0,
                created_at INT UNSIGNED NOT NULL,
                PRIMARY KEY (project_id, counter_id)
            )' . $opts,
            'CREATE TABLE IF NOT EXISTS ' . self::table('counter') . ' (
                project_id INT UNSIGNED NOT NULL,
                counter_id VARBINARY(100) NOT NULL,
                stratum_key BINARY(16) NOT NULL,
                next_seq BIGINT UNSIGNED NOT NULL,
                created_at INT UNSIGNED NOT NULL,
                PRIMARY KEY (project_id, counter_id, stratum_key)
            )' . $opts,
            'CREATE TABLE IF NOT EXISTS ' . self::table('counter_entry') . ' (
                project_id INT UNSIGNED NOT NULL,
                counter_id VARBINARY(100) NOT NULL,
                record VARBINARY(400) NOT NULL,
                event_id INT UNSIGNED NOT NULL,
                instance INT UNSIGNED NOT NULL,
                stratum_key BINARY(16) NOT NULL,
                seq BIGINT UNSIGNED NULL,
                repeat_of BIGINT UNSIGNED NULL,
                status VARCHAR(10) NOT NULL,
                source VARCHAR(10) NOT NULL,
                username VARBINARY(255) NOT NULL,
                claim_token BINARY(8) NOT NULL,
                claimed_at INT UNSIGNED NOT NULL,
                assigned_at INT UNSIGNED NOT NULL DEFAULT 0,
                unit_key BINARY(16) NULL,
                label VARBINARY(400) NULL,
                retired INT UNSIGNED NOT NULL DEFAULT 0,
                PRIMARY KEY (project_id, counter_id, record, event_id, instance, retired),
                UNIQUE KEY uq_counter_seq (project_id, counter_id, stratum_key, seq),
                KEY ix_status (project_id, status, claimed_at),
                KEY ix_label (project_id, counter_id, stratum_key, label)
            )' . $opts,
            'CREATE TABLE IF NOT EXISTS ' . self::table('counter_unit') . ' (
                project_id INT UNSIGNED NOT NULL,
                counter_id VARBINARY(100) NOT NULL,
                part BINARY(16) NOT NULL,
                unit_key BINARY(16) NOT NULL,
                record VARBINARY(400) NOT NULL,
                event_id INT UNSIGNED NOT NULL,
                instance INT UNSIGNED NOT NULL,
                seq BIGINT UNSIGNED NULL,
                retired INT UNSIGNED NOT NULL DEFAULT 0,
                PRIMARY KEY (project_id, counter_id, part, unit_key)
            )' . $opts,
        ];
    }

    /** The scan_run rows one page of upgradeDataV8() covers, by run_id. */
    const DATA_V8_PAGE = 5000;

    /**
     * Version 8's data step (review rvfix-N1): a run that left catch-up
     * before this build is marked as having left it.
     *
     * advancePhase() writes catchup_dirty = ScanStore::CAUGHT_UP with the
     * move out of catch-up (rvf1-1), because a group-scoped run stopped,
     * expired or failed later shows its counts only with that mark
     * (ScanAuthorization::scopeProved()). The previous build did not write
     * it, so a run in unique-finalize or rollup-finalize at the upgrade, and
     * stopped or ended after it, was withheld for good.
     *
     * WHAT THE ROW CAN TELL. A run in either finalizer has left catch-up. So
     * has a stopped or ended run whose rollup cursor moved: only the summary
     * phase moves it (RollupBuilder). A stopped or ended run whose cursor did
     * not move cannot say which phase it stopped in (a summary with nothing
     * to page never moves it either), so it is left as it is: withheld, the
     * weaker claim. A run that finished complete or partial is proved by its
     * terminal and needs no mark.
     *
     * IDEMPOTENT AND BOUNDED: a row already marked is not matched, and the
     * table is walked by primary-key range, DATA_V8_PAGE runs a statement.
     */
    private static function upgradeDataV8($module)
    {
        $t = self::table('scan_run');
        $q = $module->query('SELECT MAX(run_id) FROM ' . $t, []);
        $row = $q ? self::firstRow($q) : null;
        if ($row === null) throw new \RuntimeException('could not read how many scan runs there are');
        $top = (int) (isset($row[0]) ? $row[0] : 0);
        list($where, $args) = self::leftCatchUpWhere();
        for ($from = 0; $from < $top; $from += self::DATA_V8_PAGE) {
            $module->query('UPDATE ' . $t . ' SET catchup_dirty = ? WHERE run_id > ? AND run_id <= ? AND '
                . $where, array_merge([ScanStore::CAUGHT_UP, $from, $from + self::DATA_V8_PAGE], $args));
        }
    }

    /**
     * upgradeDataV8()'s rows: runs the row shows left catch-up, not yet marked.
     *
     * @return array{0:string, 1:array}
     */
    private static function leftCatchUpWhere()
    {
        return ['catchup_dirty <> ? AND (phase IN (?, ?) OR (phase IN (?, ?) AND rollup_cursor > 0))',
                [ScanStore::CAUGHT_UP, ScanPhase::UNIQUE, ScanPhase::ROLLUP,
                 ScanPhase::CANCELLING, ScanPhase::TERMINAL]];
    }

    /**
     * Prove version 8 is on the server before saying so: its columns, its
     * index, and no run left unmarked that the data step marks.
     *
     * A run the previous build moves out of catch-up after the data step,
     * before the version row ends that build's work, is unmarked; the step
     * is run again once for it, and only a run still unmarked after that
     * fails the check.
     *
     * @return ?string null when everything holds, otherwise what does not
     */
    private static function verifyV8($module)
    {
        foreach ([['scan_record', 'unstored'], ['scan_run', 'open_unstored'],
                  ['scan_record', 'stored_findings'], ['scan_run', 'open_findings'],
                  ['scan_record', 'stored_justified'], ['scan_record', 'unstored_justified'],
                  ['scan_run', 'open_justified'], ['scan_run', 'open_unstored_justified'],
                  ['unique_candidate', 'branch']] as $tc) {
            if (!self::alreadyApplied($module, ['column', self::table($tc[0]), $tc[1]])) {
                return 'the ' . $tc[0] . ' table has no ' . $tc[1] . ' column';
            }
        }
        if (!self::alreadyApplied($module, ['index', self::table('unique_candidate'), 'ix_record'])) {
            return 'the unique_candidate table has no ix_record index';
        }
        list($where, $args) = self::leftCatchUpWhere();
        for ($try = 0; $try < 2; $try++) {
            $q = $module->query('SELECT COUNT(*) FROM ' . self::table('scan_run') . ' WHERE ' . $where, $args);
            $row = $q ? self::firstRow($q) : null;
            if ($row === null) return 'the scan runs could not be checked for the mark the data step writes';
            if ((int) (isset($row[0]) ? $row[0] : 0) === 0) return null;
            if ($try === 0) self::upgradeDataV8($module);
        }
        return 'a scan run that left catch-up is still not marked as having left it';
    }

    /**
     * Every statement needed to bring an installation from $from to VERSION.
     *
     * Separate from statements() so a caller can see the whole plan before
     * executing any of it - which is what lets an administrator run the DDL by
     * hand when the module's own database user holds no CREATE grant.
     */
    public static function plan($from = 0)
    {
        $out = [];
        for ($v = ((int) $from) + 1; $v <= self::VERSION; $v++) {
            // Version 2 onwards returns DESCRIPTORS so migrate() can skip a
            // change already made. An administrator running this by hand wants
            // the statement, and gets every one of them: a conditional skipped
            // here would be a statement they never saw and never ran.
            foreach (self::statements($v) as $item) {
                $out[] = is_array($item) ? $item['sql'] : $item;
            }
        }
        return $out;
    }

    // -- installation ------------------------------------------------------

    /**
     * The schema version this installation is AT, or null when it cannot be
     * established.
     *
     * NULL is not zero. Zero means "nothing installed, install it"; null means
     * "we could not ask", and the two must not lead to the same action - one
     * installs, the other refuses and says why. A failed read that installs is
     * how a half-migrated schema gets migrated again from the beginning.
     */
    public static function currentVersion($module)
    {
        try {
            if (!is_callable([$module, 'query'])) return null;
            $q = $module->query('SELECT MAX(version) FROM ' . self::table('schema_version'), []);
            if (!$q) return null;
            $row = self::firstRow($q);
            if ($row === null) return 0;
            $v = isset($row[0]) ? $row[0] : null;
            return ($v === null || $v === '') ? 0 : (int) $v;
        } catch (\Throwable $e) {
            // The version table not existing is the ordinary fresh-install case
            // and is NOT a failure to read - but only when the error says so.
            $msg = $e->getMessage();
            if (stripos($msg, "doesn't exist") !== false || stripos($msg, 'not exist') !== false
                || stripos($msg, '1146') !== false) {
                return 0;
            }
            return null;
        }
    }

    /**
     * Bring the schema up to VERSION, or explain why not.
     *
     * FAILS CLOSED AND LOUD. A statement that errors stops the migration where
     * it stands and returns ok=false; it does not continue to the next table, it
     * does not retry, and it never writes a version row for work it did not
     * finish. Every statement is CREATE TABLE IF NOT EXISTS, so the next attempt
     * resumes rather than conflicts.
     *
     * @return array{ok: bool, from: ?int, to: int, applied: int, why: ?string}
     */
    /**
     * The one table that is NOT part of the durable scan, installed whether or
     * not the scan was asked for.
     *
     * WHY IT IS SEPARATE. uv_rate_bucket backs the survey uniqueness throttle,
     * and that throttle runs on every installation that has this module
     * enabled - including every installation that will never turn the scan on.
     * Its DDL nevertheless shipped inside statementsV2(), reachable only
     * through installScanSchema(), which returns early unless the scan flag is
     * set. The flag is off by default and config.json tells the administrator
     * to leave it off until they have piloted the scan. So on the recommended
     * configuration the table did not exist, the increment threw, and the
     * catch in surveyRateLimited() returned false: the only rate limit on the
     * module's only unauthenticated endpoint was inert by default.
     *
     * This is deliberately NOT a version bump and writes no version row. It is
     * one CREATE TABLE IF NOT EXISTS, so calling it on every save and every
     * enable costs one no-op statement. statementsV2() keeps its own copy, so
     * an installation that has already migrated is unaffected and a scan
     * installation whose DB user later loses CREATE rights still has the table.
     *
     * THE SCAN'S OPT-IN IS NOT WEAKENED. The docblock on installScanSchema()
     * is a contract - "ten tables in the database of an administrator who never
     * asked for the feature is not a default" - and it still holds: no scan
     * table is created with the flag off. One throttle table for a throttle
     * that always runs is a different thing from the scan's schema, which is
     * why this is called BESIDE installScanSchema() and not inside it.
     *
     * Returns nothing and throws nothing: both callers are framework hooks
     * during a settings save, and an exception here would fail the SAVE.
     *
     * @return bool whether the statement was issued without error
     */
    public static function ensureRateBucket($module)
    {
        if (!is_callable([$module, 'query'])) return false;
        try {
            $module->query('CREATE TABLE IF NOT EXISTS ' . self::table('rate_bucket') . ' (
                project_id INT UNSIGNED NOT NULL,
                bucket INT UNSIGNED NOT NULL,
                hits INT UNSIGNED NOT NULL DEFAULT 0,
                PRIMARY KEY (project_id, bucket)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4', []);
            return true;
        } catch (\Throwable $e) {
            // An installation whose database user has no CREATE right is a
            // real deployment, not a broken one. The throttle logs its own
            // unavailability from the request path; there is nothing useful to
            // do here except decline to fail the administrator's save.
            return false;
        }
    }

    /**
     * The lookup index's tables, installed whether or not the scan was asked
     * for, for the reason ensureRateBucket() gives: the live lookups run on
     * every installation. No version row; one no-op statement per table once
     * they exist. False when a statement failed (a database user without
     * CREATE): the lookups then read the data table, as before.
     *
     * @return bool
     */
    public static function ensureLookupIndex($module)
    {
        if (!is_callable([$module, 'query'])) return false;
        try {
            foreach (array_merge(self::lookupIndexDdl(), self::lookupDefDdl()) as $sql) $module->query($sql, []);
            return true;
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * The @UVCOUNTER ledger's tables, installed whether or not the scan was
     * asked for: a counter numbers records on every installation. No version
     * row; one no-op statement per table once they exist, then ix_unit
     * (counterUnitIndex) when it is missing. False when a CREATE failed (a
     * database user without CREATE): counters then number nothing and say so
     * (UniversalValidator::assignCounters). The index only speeds up a
     * corrected "key", so a database user without ALTER leaves it out and
     * counters still number.
     *
     * @return bool
     */
    public static function ensureCounterTables($module)
    {
        if (!is_callable([$module, 'query'])) return false;
        try {
            foreach (array_merge(self::counterDdl(), self::counterGroupDdl()) as $sql) $module->query($sql, []);
        } catch (\Throwable $e) {
            return false;
        }
        try {
            $ix = self::counterUnitIndex();
            if (!self::alreadyApplied($module, $ix['skipIf'])) $module->query($ix['sql'], []);
        } catch (\Throwable $e) {
            Faults::swallow($e, 'Schema::ensureCounterTables');
        }
        return true;
    }

    public static function migrate($module)
    {
        $from = self::currentVersion($module);
        if ($from === null) {
            return ['ok' => false, 'from' => null, 'to' => self::VERSION, 'applied' => 0,
                    'why' => 'the schema version could not be read, so no migration was attempted'];
        }
        // THE VERSION ROW IS NOT EVIDENCE THAT THE TABLES ARE THERE, and this
        // is where trusting it costs most. A partial drop, a restore from a
        // dump taken mid-uninstall, or a botched manual cleanup can leave the
        // version row standing over tables that are gone - and migrate() would
        // then look at "already at version 1" and do nothing, forever, while
        // health() correctly reported the schema broken and nothing on the
        // installation was able to repair it.
        //
        // Found while cleaning up after an interrupted test run, which is the
        // same accident an administrator can have with a database restore.
        //
        // Cheap to be right: every statement is CREATE TABLE IF NOT EXISTS or
        // is skipped when its change is there (skipIf), so re-applying costs
        // one no-op per existing table and rebuilds whatever is missing. The
        // data steps (versions 2 and 8) run only for versions above the one
        // on record: below it they ran when it was reached, and version 2's
        // would end every scan run in progress over again. Ask the facts,
        // not the flag.
        $missing = self::missingTables($module);
        if ($from >= self::VERSION && $missing === []) {
            return ['ok' => true, 'from' => $from, 'to' => self::VERSION, 'applied' => 0, 'why' => null];
        }
        // Below the current version too: a table the recorded version should
        // have made, and no later version makes, is lost (a part-way drop, a
        // restore), and a later version's ALTER of it would fail for good. A
        // table a later version makes is only not made yet.
        // The answer names the version on record as 'from', with 'rebuilt'
        // when every version was applied again.
        $recorded = $from;
        $rebuilt = false;
        if ($missing !== null && array_diff($missing, array_keys(self::tablesMadeAfter($from))) !== []) {
            $from = 0;
            $rebuilt = true;
        }
        if (!is_callable([$module, 'query'])) {
            return ['ok' => false, 'from' => $recorded, 'to' => self::VERSION, 'applied' => 0,
                    'why' => 'this framework build exposes no query() method, so the module cannot '
                           . 'install its own schema'];
        }

        // ONE REQUEST MIGRATES AT A TIME (JUS-9). Two web nodes that enable
        // the module together both read the old version and both ran the
        // statements: the second ALTER of a pair failed on a duplicate
        // column and left the scan off until the next hook. A named lock of
        // the database lets one of them work. The other returns at once,
        // without waiting, and finds the schema done on its next request.
        // A server that gives no answer about the lock migrates as before:
        // every statement is still safe to run twice.
        $lock = self::migrationLock($module);
        if ($lock === false) {
            return ['ok' => false, 'from' => $recorded, 'to' => self::VERSION, 'applied' => 0,
                    'why' => 'another request is installing the schema now, so this one left it alone. '
                           . 'The next request finds it installed.'];
        }
        try {
            if ($lock === true && $from > 0) {
                // what the request that held the lock before this one finished
                $now = self::currentVersion($module);
                if ($now !== null && $now > $from) $from = $recorded = $now;
            }
            $r = self::migrateFrom($module, $from, $recorded);
            if ($rebuilt) $r = ['from' => $recorded, 'rebuilt' => true] + $r;
            return $r;
        } finally {
            if ($lock === true) self::migrationUnlock($module);
        }
    }

    /**
     * The tables the versions after $from make (a CREATE TABLE in their
     * statements), as qualified name => true: migrate() reads one of them
     * missing at version $from as not made yet, not as lost.
     */
    private static function tablesMadeAfter($from)
    {
        $out = [];
        for ($v = max(0, (int) $from) + 1; $v <= self::VERSION; $v++) {
            foreach (self::statements($v) as $item) {
                $sql = is_array($item) ? (string) $item['sql'] : (string) $item;
                if (preg_match('/^\s*CREATE\s+TABLE\s+IF\s+NOT\s+EXISTS\s+`?([A-Za-z0-9_]+)`?/i', $sql, $m)) $out[$m[1]] = true;
            }
        }
        return $out;
    }

    /**
     * Take the migration lock without waiting: true when this request holds
     * it, false when another connection does, null when the server gave no
     * answer (migrate() then goes on without one).
     */
    private static function migrationLock($module)
    {
        try {
            $q = $module->query("SELECT GET_LOCK(CONCAT('uvschema', MD5(COALESCE(DATABASE(), ''))), 0)", []);
            $row = $q ? self::firstRow($q) : null;
            if ($row === null || !isset($row[0])) return null;
            return (string) $row[0] === '1';
        } catch (\Throwable $e) {
            return null;
        }
    }

    private static function migrationUnlock($module)
    {
        try {
            $module->query("SELECT RELEASE_LOCK(CONCAT('uvschema', MD5(COALESCE(DATABASE(), ''))))", []);
        } catch (\Throwable $e) {
            // The connection ends with the request, and the lock with it.
            Faults::swallow($e, 'Schema::migrationUnlock');
        }
    }

    /**
     * Apply every version after $from (migrate(), under its lock). The data
     * steps run only for versions above $recorded, the version on record
     * ($from unless every version is applied again).
     */
    private static function migrateFrom($module, $from, $recorded = null)
    {
        if ($recorded === null) $recorded = $from;
        $applied = 0;
        for ($v = $from + 1; $v <= self::VERSION; $v++) {
            foreach (self::statements($v) as $item) {
                $sql  = is_array($item) ? $item['sql'] : $item;
                $skip = (is_array($item) && isset($item['skipIf'])) ? $item['skipIf'] : null;
                try {
                    // IDEMPOTENT BY CHECK from version 2 on. Version 1 is every
                    // statement a CREATE TABLE IF NOT EXISTS, so re-running it
                    // is free; an ALTER is not, and a migration interrupted
                    // between two of them has to be resumable or this class's
                    // promise to complete a half-created schema is a lie.
                    if ($skip !== null && self::alreadyApplied($module, $skip)) continue;
                    $module->query($sql, []);
                } catch (\Throwable $e) {
                    return ['ok' => false, 'from' => $from, 'to' => self::VERSION, 'applied' => $applied,
                            'why' => 'schema version ' . $v . ' could not be installed (' . get_class($e)
                                   . '). The scan stays disabled; an administrator can install the '
                                   . 'schema by hand from Schema::plan().'];
                }
                $applied++;
            }
            // DDL FIRST, THEN WHAT THE DDL MEANS. Version 2 gives four tables a
            // project_id they did not have; the rows already in them belong to
            // no project and cannot be attributed after the fact, so they go.
            if ($v === 2) {
                try {
                    if ($v > $recorded) self::upgradeDataV2($module);
                } catch (\Throwable $e) {
                    return ['ok' => false, 'from' => $from, 'to' => self::VERSION, 'applied' => $applied,
                            'why' => 'schema version 2 was installed but its data could not be '
                                   . 'brought forward (' . get_class($e) . '), so the version is NOT '
                                   . 'recorded and the scan stays disabled. Re-saving the '
                                   . 'configuration retries it.'];
                }
                $bad = self::verifyV2($module);
                if ($bad !== null) {
                    return ['ok' => false, 'from' => $from, 'to' => self::VERSION, 'applied' => $applied,
                            'why' => 'schema version 2 did not verify after it was applied: ' . $bad
                                   . '. The version is NOT recorded and the scan stays disabled.'];
                }
            }
            if ($v === 3 && !self::alreadyApplied($module, ['column', self::table('finding'), 'as_of'])) {
                return ['ok' => false, 'from' => $from, 'to' => self::VERSION, 'applied' => $applied,
                        'why' => 'schema version 3 did not verify after it was applied: the finding table '
                               . 'has no as_of column. The version is NOT recorded and the scan stays disabled.'];
            }
            if ($v === 4 && !self::alreadyApplied($module, ['column', self::table('unique_candidate'), 'lookup'])) {
                return ['ok' => false, 'from' => $from, 'to' => self::VERSION, 'applied' => $applied,
                        'why' => 'schema version 4 did not verify after it was applied: the unique candidate table '
                               . 'has no lookup column. The version is NOT recorded and the scan stays disabled.'];
            }
            if ($v === 5) {
                foreach (['z_score', 'growth_reference'] as $col) {
                    if (self::alreadyApplied($module, ['column', self::table('finding'), $col])) continue;
                    return ['ok' => false, 'from' => $from, 'to' => self::VERSION, 'applied' => $applied,
                            'why' => 'schema version 5 did not verify after it was applied: the finding table '
                                   . 'has no ' . $col . ' column. The version is NOT recorded and the scan stays disabled.'];
                }
            }
            if ($v === 7) {
                foreach ([['finding', 'the finding table', 'justified'], ['scan_run', 'the run table', 'detail_justified']] as $c) {
                    if (self::alreadyApplied($module, ['column', self::table($c[0]), $c[2]])) continue;
                    return ['ok' => false, 'from' => $from, 'to' => self::VERSION, 'applied' => $applied,
                            'why' => 'schema version 7 did not verify after it was applied: ' . $c[1]
                                   . ' has no ' . $c[2] . ' column. The version is NOT recorded and the scan stays disabled.'];
                }
            }
            if ($v === 11 && !self::alreadyApplied($module, ['column', self::table('unique_candidate'), 'cap'])) {
                return ['ok' => false, 'from' => $from, 'to' => self::VERSION, 'applied' => $applied,
                        'why' => 'schema version 11 did not verify after it was applied: the unique candidate table '
                               . 'has no cap column. The version is NOT recorded and the scan stays disabled.'];
            }
            if ($v === 8) {
                // The data step first, as version 2's: it reads catchup_dirty,
                // phase and rollup_cursor, which version 1 created.
                try {
                    if ($v > $recorded) self::upgradeDataV8($module);
                    $bad = self::verifyV8($module);
                } catch (\Throwable $e) {
                    return ['ok' => false, 'from' => $from, 'to' => self::VERSION, 'applied' => $applied,
                            'why' => 'schema version 8 was installed but its data could not be brought '
                                   . 'forward (' . get_class($e) . '), so the version is NOT recorded and the '
                                   . 'scan stays disabled. Re-saving the configuration retries it.'];
                }
                if ($bad !== null) {
                    return ['ok' => false, 'from' => $from, 'to' => self::VERSION, 'applied' => $applied,
                            'why' => 'schema version 8 did not verify after it was applied: ' . $bad
                                   . '. The version is NOT recorded and the scan stays disabled.'];
                }
            }
            try {
                // UTC, as every store write is (W7-N13). date() wrote the
                // server's zone, so on a server away from Greenwich the
                // version row disagreed with every other stamp by hours.
                $module->query('INSERT IGNORE INTO ' . self::table('schema_version')
                    . ' (version, applied_at) VALUES (?, ?)', [$v, gmdate('Y-m-d H:i:s')]);
            } catch (\Throwable $e) {
                return ['ok' => false, 'from' => $from, 'to' => self::VERSION, 'applied' => $applied,
                        'why' => 'version ' . $v . ' installed but could not be recorded ('
                               . get_class($e) . '), so the schema state is unknown and the scan '
                               . 'stays disabled'];
            }
        }
        return ['ok' => true, 'from' => $from, 'to' => self::VERSION, 'applied' => $applied, 'why' => null];
    }

    /**
     * What an administrator needs to see on the diagnostic page.
     *
     * Reports rather than repairs. The one thing it must never do is claim the
     * durable scan is usable when a table is missing, because that claim is the
     * input to enabling the feature.
     *
     * ON EVERY SCAN REQUEST, SO TWO STATEMENTS (M11). ScanService::available()
     * asks this before every work request, deliberately - a migration nobody
     * chose is worse than a slow check - and it used to send one
     * information_schema read per table plus the version: fourteen statements
     * a request, for an answer that is one question. It is now the version
     * and one read naming every table at once. The verdicts are the ones it
     * always gave, and an answer it cannot read is still never a healthy one.
     *
     * @return array{ok: bool, version: ?int, expected: int, missing: string[], why: ?string}
     */
    public static function health($module)
    {
        $v = self::currentVersion($module);
        if ($v === null) {
            return ['ok' => false, 'version' => null, 'expected' => self::VERSION, 'missing' => [],
                    'why' => 'the schema version could not be read'];
        }
        try {
            $present = self::presentTables($module);
        } catch (\Throwable $e) {
            return ['ok' => false, 'version' => $v, 'expected' => self::VERSION, 'missing' => [],
                    'why' => 'the table list could not be read: ' . get_class($e)];
        }
        if ($present === null) {
            // No answer is not "nothing is missing". It used to fall out as
            // every table missing; it is said as what it is.
            return ['ok' => false, 'version' => $v, 'expected' => self::VERSION, 'missing' => [],
                    'why' => 'the table list could not be read'];
        }
        $missing = [];
        foreach (self::tables() as $t) {
            if (!isset($present[$t])) $missing[] = $t;
        }
        if ($missing) {
            return ['ok' => false, 'version' => $v, 'expected' => self::VERSION, 'missing' => $missing,
                    'why' => count($missing) . ' table(s) are missing; the durable scan stays disabled'];
        }
        if ($v !== self::VERSION) {
            return ['ok' => false, 'version' => $v, 'expected' => self::VERSION, 'missing' => [],
                    'why' => 'the schema is at version ' . $v . ' but this build expects '
                           . self::VERSION];
        }
        return ['ok' => true, 'version' => $v, 'expected' => self::VERSION, 'missing' => [], 'why' => null];
    }

    /**
     * Which of our tables exist, as a set of their names, in ONE statement; or
     * null when the answer cannot be read. A failed statement throws.
     *
     * information_schema, NOT `SHOW TABLES LIKE ?`. The database matrix caught
     * that on its first run, on MySQL 5.7 and 8.0 alike: SHOW is not
     * preparable in the client protocol, so a bound parameter makes the
     * statement fail rather than match, and health() reported a complete
     * schema as broken. This form is preparable everywhere, scopes to the
     * current database explicitly, and - unlike LIKE - reads the underscores in
     * our names as underscores rather than as wildcards. The names are our own
     * allowlist (tables()), bound, never interpolated.
     *
     * NAMES ARE COMPARED BYTE FOR BYTE (wave 8 review R8-2). The IN list is
     * matched with the information_schema collation, which ignores case on
     * MySQL 5.7 and MariaDB, so on a server with lower_case_table_names=0 a
     * table that exists only as UV_FINDING comes back for uv_finding - and
     * every statement the module sends names uv_finding and fails there with
     * "doesn't exist". This read used to fold case and called that table
     * present, so health() answered ok over a schema the scan cannot use; the
     * per-table read it replaced did not. A row counts only when it is the
     * name we use. A server that folds case (lower_case_table_names=1) stores
     * our names lowercased, which is how tables() spells them, and one that
     * keeps case (=2) stores them as we created them.
     *
     * @return array<string,bool>|null
     */
    private static function presentTables($module)
    {
        $names = self::tables();
        $q = $module->query('SELECT table_name FROM information_schema.tables
            WHERE table_schema = DATABASE() AND table_name IN ('
            . implode(', ', array_fill(0, count($names), '?')) . ')', $names);
        if ($q === false || $q === null) return null;
        $rows = [];
        if (is_array($q)) {
            $rows = $q;
        } elseif (is_object($q) && (is_callable([$q, 'fetch_row']) || is_callable([$q, 'fetch_assoc']))) {
            // Bounded: no more rows than there are names to match, twice over.
            $byRow = is_callable([$q, 'fetch_row']);
            for ($i = 0; $i < 2 * count($names); $i++) {
                $r = $byRow ? $q->fetch_row() : $q->fetch_assoc();
                if ($r === null || $r === false) break;
                $rows[] = $byRow ? $r : array_values($r);
            }
        } else {
            return null;
        }
        $ours = array_fill_keys($names, true);
        $present = [];
        foreach ($rows as $r) {
            $n = (is_array($r) && isset($r[0])) ? (string) $r[0] : '';
            if (isset($ours[$n])) $present[$n] = true;
        }
        return $present;
    }

    /**
     * Which of our tables are absent, or NULL when that cannot be established.
     *
     * NULL is not an empty list. "Nothing is missing" and "we could not ask"
     * lead to opposite actions - one proceeds, the other must not pretend the
     * schema is sound - and this file has the same distinction at every other
     * boundary.
     *
     * health()'s one read (presentTables()), not a probe per table (W8-N11):
     * one statement where there were as many as tables(). It is also health()'s
     * answer in the one case the probes gave another: a table the server
     * holds only in another letter case is missing here too (R8-2), so
     * migrate() creates the table the module names, where it used to report a
     * complete schema that health() refused.
     *
     * @return string[]|null
     */
    private static function missingTables($module)
    {
        if (!is_callable([$module, 'query'])) return null;
        try {
            $present = self::presentTables($module);
        } catch (\Throwable $e) {
            return null;
        }
        if ($present === null) return null;
        $missing = [];
        foreach (self::tables() as $t) {
            if (!isset($present[$t])) $missing[] = $t;
        }
        return $missing;
    }

    /**
     * Has this descriptor's change already been made?
     *
     * A probe that cannot be read is NOT "no". Returning false there would run
     * an ALTER that then fails on a duplicate column, and the migration would
     * report a schema fault when the real fault was an unreadable
     * information_schema. It throws instead, and migrate() turns that into a
     * refusal naming the probe that could not be answered.
     *
     * @param array $skipIf [kind, table, name]; kind is column|index|notnull
     */
    private static function alreadyApplied($module, array $skipIf)
    {
        $kind  = isset($skipIf[0]) ? (string) $skipIf[0] : '';
        $table = isset($skipIf[1]) ? (string) $skipIf[1] : '';
        $name  = isset($skipIf[2]) ? (string) $skipIf[2] : '';

        if ($kind === 'column') {
            $sql = 'SELECT COUNT(*) FROM information_schema.columns
                    WHERE table_schema = DATABASE() AND table_name = ? AND column_name = ?';
        } elseif ($kind === 'index') {
            $sql = 'SELECT COUNT(*) FROM information_schema.statistics
                    WHERE table_schema = DATABASE() AND table_name = ? AND index_name = ?';
        } elseif ($kind === 'notnull') {
            $sql = 'SELECT COUNT(*) FROM information_schema.columns
                    WHERE table_schema = DATABASE() AND table_name = ? AND column_name = ?
                      AND is_nullable = "NO"';
        } else {
            throw new \RuntimeException('unknown skipIf kind: ' . $kind);
        }

        $q = $module->query($sql, [$table, $name]);
        $row = $q ? self::firstRow($q) : null;
        if ($row === null) {
            throw new \RuntimeException('the schema could not be inspected for '
                . $kind . ' ' . $table . '.' . $name);
        }
        return ((int) (isset($row[0]) ? $row[0] : 0)) > 0;
    }

    /**
     * Bring version-1 DATA to what version 2 means, after version 2's DDL.
     *
     * VERSION-1 SCAN ROWS ARE DELETED, NOT MIGRATED, and that is a decision
     * rather than an omission. Three things changed underneath them in this
     * release: every rule_source_id changed (the naming pass re-indexed a
     * sparse list densely, and every settings rule was named through the
     * annotation branch), the finding tuple gained a locus, and the generation
     * became a per-project sequence. A version-1 finding_identity is therefore
     * not comparable with a post-upgrade one, so superseding across the
     * boundary is impossible and attempting it would match the wrong rows.
     * Keeping them would leave a report mixing two identity schemes whose rows
     * can never be closed - and on a multi-project server they are additionally
     * wrong about which project they describe. The findings are re-derivable by
     * running a scan; the corruption is not detectable by a reader.
     *
     * PAGED, because the one unpaged statement in this module measured 160
     * seconds over 500,000 rows while holding row locks throughout, and this
     * runs inside an administrator's settings save.
     */
    private static function upgradeDataV2($module)
    {
        // Every version-1 row carries project_id = 0: that is the default the
        // ADD COLUMN gave it, and nothing else can have written a zero.
        foreach (['finding', 'unique_candidate', 'unique_group', 'scan_dim'] as $short) {
            $t = self::table($short);
            for ($page = 0; $page < 100000; $page++) {
                $module->query('DELETE FROM ' . $t . ' WHERE project_id = 0 LIMIT 5000', []);
                $q = $module->query('SELECT COUNT(*) FROM ' . $t . ' WHERE project_id = 0', []);
                $row = $q ? self::firstRow($q) : null;
                if ($row === null) {
                    throw new \RuntimeException('could not confirm the version-1 rows were '
                        . 'removed from ' . $t);
                }
                if ((int) (isset($row[0]) ? $row[0] : 0) === 0) break;
            }
        }

        // RETIRE EVERY PRE-EXISTING RUN. Each is holding its project's only
        // slot - the pilot's wedged runs are still there, because nothing reaps
        // them - and none can be resumed: its manifest describes a generation
        // that no longer means anything. Expired is what this module already
        // says for a run whose evidence has gone, and it releases the slot.
        // updated_at in UTC (W7-N13): progressOf() reads every run stamp as
        // UTC, and date() put a retired run hours off on a server east or
        // west of Greenwich.
        $module->query('UPDATE ' . self::table('scan_run') . '
            SET active_slot = NULL, phase = ?, terminal = ?, coverage = ?, clean = NULL,
                terminal_reason = ?, updated_at = ?
            WHERE active_slot = 1 OR terminal IS NULL',
            [ScanPhase::TERMINAL, ScanOutcome::EXPIRED, ScanOutcome::COV_PARTIAL,
             'ended by the upgrade to schema version 2, which changed what a finding is named',
             gmdate('Y-m-d H:i:s')]);

        // SEED THE SEQUENCE SO NO PROJECT REUSES A GENERATION. The retired runs
        // are gone as reports, but their generation numbers were real and a new
        // run reusing one would collide with whatever survived.
        $module->query('INSERT INTO ' . self::table('project_seq') . ' (project_id, next_seq)
            SELECT project_id, MAX(generation_id) + 1 FROM ' . self::table('scan_run') . '
            GROUP BY project_id
            ON DUPLICATE KEY UPDATE next_seq = GREATEST(next_seq, VALUES(next_seq))', []);
    }

    /**
     * Prove version 2 really is what is on the server before saying so.
     *
     * migrate() used to report ok on the strength of having executed its
     * statements without an error. With conditional ALTERs that stops being
     * evidence: a skipIf that answered wrongly would skip a change and the
     * migration would report success over a schema that never got it.
     *
     * @return ?string null when everything holds, otherwise what does not
     */
    private static function verifyV2($module)
    {
        foreach (['finding', 'unique_candidate', 'unique_group', 'scan_dim'] as $short) {
            $t = self::table($short);
            if (!self::alreadyApplied($module, ['column', $t, 'project_id'])) {
                return $t . ' has no project_id column, so the migration did not take';
            }
            $q = $module->query('SELECT COUNT(*) FROM ' . $t . ' WHERE project_id = 0', []);
            $row = $q ? self::firstRow($q) : null;
            if ($row === null) return $t . ' could not be checked for unattributed rows';
            if ((int) (isset($row[0]) ? $row[0] : 0) > 0) {
                return $t . ' still holds rows belonging to no project';
            }
        }
        if (!self::alreadyApplied($module, ['index', self::table('finding'), 'ix_record_v2'])) {
            return 'the finding table has no ix_record_v2, so closing a re-examined record'
                 . ' would scan the whole generation';
        }
        return null;
    }

    /** One row from whatever shape the framework's query() returned, or null. */
    private static function firstRow($q)
    {
        if (is_array($q)) return isset($q[0]) ? $q[0] : null;
        if (is_object($q) && is_callable([$q, 'fetch_row'])) {
            $r = $q->fetch_row();
            return $r === null ? null : $r;
        }
        if (is_object($q) && is_callable([$q, 'fetch_assoc'])) {
            $r = $q->fetch_assoc();
            return $r === null ? null : array_values($r);
        }
        return null;
    }
}
