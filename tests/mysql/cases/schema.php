<?php
/**
 * tests/mysql/cases/schema.php — what the storage engine itself guarantees.
 *
 * Four invariants live in UNIQUE keys rather than in PHP, and this case asserts
 * them the only way they can be asserted: from a second connection, against a
 * real server. A read-then-write "is one already running?" check in PHP is a
 * race; a UNIQUE key is not.
 *
 * TWO PROJECTS, NAMED. 900 is the project under test and 901 is its neighbour,
 * and the neighbour is here to answer the question the rest of the suite could
 * not: whether a constraint that looks project-scoped actually is. See
 * support/fixture.php for why every case carries one.
 */

if (PHP_SAPI !== 'cli') {
    // A test or a tool, never a page: answer a web request with 404 and stop.
    http_response_code(404);
    exit;
}

use INSPIRE\UniversalValidator\Scan\Schema;

$PID = 900;
$NEIGHBOUR = uv_neighbour($PID);

// -- clean slate, then migrate -----------------------------------------------
foreach (array_reverse(Schema::tables()) as $t) $A->query('DROP TABLE IF EXISTS ' . $t);

$r = Schema::migrate($ca);
check('migrate: a fresh install succeeds on this server', $r['ok'] === true);
check('migrate: reaching the build version', $r['to'] === Schema::VERSION);

$h = Schema::health($ca);
check('health: reports ok immediately after migrate', $h['ok'] === true);
if (!$h['ok']) {
    // A bare pass/fail on a schema check is unactionable: the whole point is
    // WHICH table is missing, or which read failed.
    fwrite(STDERR, '  health said: ' . (string) $h['why']
        . ' | missing: ' . implode(', ', $h['missing']) . "\n");
}

// IDEMPOTENT: the second connection re-runs it and changes nothing.
$r2 = Schema::migrate($cb);
check('migrate: re-running from another connection is a no-op',
    $r2['ok'] === true && $r2['applied'] === 0);

// -- ONE ACTIVE RUN PER PROJECT ----------------------------------------------
// The whole design rests on this being enforced by the storage engine. A
// read-then-write "is one running?" check in PHP is a race; a UNIQUE key is not.
$run = Schema::table('scan_run');
$ins = function ($conn, $pid, $uuid, $slot) use ($run) {
    $now = date('Y-m-d H:i:s');
    $st = $conn->raw()->prepare('INSERT INTO ' . $run . ' (run_uuid, project_id, run_seq,
        generation_id, created_by, scope_kind, run_kind, phase, coverage, detail, values_state,
        policy_json, policy_revision, fingerprint, created_at, updated_at, active_slot)
        VALUES (?,?,1,1,?,?,?,?,?,?,?,?,1,?,?,?,?)');
    $b = ['uuid' => $uuid, 'pid' => $pid, 'by' => 'tester', 'sk' => 'global', 'rk' => 'full',
          'ph' => 'planning', 'cov' => 'partial', 'det' => 'complete', 'vs' => 'none',
          'pj' => '{}', 'fp' => str_repeat('a', 64), 'c' => $now, 'u' => $now, 'slot' => $slot];
    bindAll($st, array_values($b));
    try { $st->execute(); $st->close(); return true; }
    catch (\Throwable $e) { $st->close(); return false; }
};

check('one-active-run: the first start on a project succeeds',
    $ins($ca, $PID, random_bytes(16), 1) === true);
check('one-active-run: a SECOND active run on the same project is refused by the engine',
    $ins($cb, $PID, random_bytes(16), 1) === false);
check('one-active-run: a different project is unaffected',
    $ins($cb, $NEIGHBOUR, random_bytes(16), 1) === true);

// A terminal transition releases the slot by setting it NULL, and MySQL permits
// unlimited NULLs in a UNIQUE index - which is what makes history retainable.
$A->query('UPDATE ' . $run . " SET active_slot = NULL, terminal = 'complete', phase = 'terminal'
    WHERE project_id = " . $PID);
check('one-active-run: a terminal run frees the slot for the next start',
    $ins($cb, $PID, random_bytes(16), 1) === true);
$rows = $ca->query('SELECT COUNT(*) FROM ' . $run . ' WHERE project_id = ' . $PID, []);
check('one-active-run: and the finished run is still on record, not overwritten',
    (int) $rows[0][0] === 2);
// AND THE NEIGHBOUR IS STILL THERE. Every assertion above is about a slot that
// is supposed to be per-project, and a per-project claim proved in a schema
// holding one project is not proved at all. This check exists so that a later
// edit which quietly drops the second project fails here rather than silently
// removing the only thing that makes the three above mean anything.
$nbRuns = $ca->query('SELECT COUNT(*) FROM ' . $run . ' WHERE project_id = ' . $NEIGHBOUR, []);
check('one-active-run: the neighbouring project still holds its own run throughout',
    (int) $nbRuns[0][0] === 1);

// -- WORKER SLOTS: an installation-wide semaphore ----------------------------
$slots = Schema::table('scan_worker_slot');
foreach ([1, 2, 5] as $limit) {
    $A->query('DELETE FROM ' . $slots);
    for ($i = 1; $i <= $limit; $i++) {
        $A->query('INSERT INTO ' . $slots . ' (slot_no, epoch) VALUES (' . $i . ', 0)');
    }
    // Leasing is an UPDATE with a predicate, never an INSERT that can race.
    $take = function ($conn, $owner) use ($slots) {
        $conn->raw()->query("UPDATE " . $slots . " SET owner = '" . $conn->raw()->real_escape_string($owner)
            . "', epoch = epoch + 1, expires_at = DATE_ADD(NOW(), INTERVAL 60 SECOND)
            WHERE owner IS NULL ORDER BY slot_no LIMIT 1");
        return $conn->raw()->affected_rows === 1;
    };
    $got = 0;
    for ($i = 0; $i < $limit + 3; $i++) {
        if ($take($i % 2 ? $cb : $ca, 'w' . $i)) $got++;
    }
    check("worker-slots: limit $limit hands out exactly $limit leases", $got === $limit);

    // A stale lease can be taken over; a live one cannot.
    $A->query('UPDATE ' . $slots . ' SET expires_at = DATE_SUB(NOW(), INTERVAL 1 SECOND) WHERE slot_no = 1');
    $B->query("UPDATE " . $slots . " SET owner = 'takeover', epoch = epoch + 1,
        expires_at = DATE_ADD(NOW(), INTERVAL 60 SECOND)
        WHERE slot_no = 1 AND expires_at < NOW()");
    check("worker-slots: limit $limit lets an EXPIRED lease be taken over",
        $B->affected_rows === 1);
    $B->query("UPDATE " . $slots . " SET owner = 'thief' WHERE slot_no = 1 AND expires_at < NOW()");
    check("worker-slots: limit $limit refuses to steal a LIVE lease", $B->affected_rows === 0);
}

// -- LEASE EPOCH FENCING -----------------------------------------------------
// A worker that was overtaken must not be able to commit. The cursor advance is
// the last write of its transaction and is conditioned on its own old value AND
// the epoch it started with; if either moved, zero rows change and it rolls back.
$A->query('UPDATE ' . $run . ' SET lease_epoch = 7, cursor_ordinal = 100 WHERE project_id = ' . $NEIGHBOUR);
$rid = (int) $ca->query('SELECT run_id FROM ' . $run . ' WHERE project_id = ' . $NEIGHBOUR, [])[0][0];

$B->query('UPDATE ' . $run . ' SET lease_epoch = 8 WHERE run_id = ' . $rid);   // someone took over
$A->query('UPDATE ' . $run . ' SET cursor_ordinal = 200
    WHERE run_id = ' . $rid . ' AND cursor_ordinal = 100 AND lease_epoch = 7');
check('lease-fencing: a worker whose epoch moved changes NOTHING', $A->affected_rows === 0);

$A->query('UPDATE ' . $run . ' SET cursor_ordinal = 200
    WHERE run_id = ' . $rid . ' AND cursor_ordinal = 100 AND lease_epoch = 8');
check('lease-fencing: and the current epoch holder advances normally', $A->affected_rows === 1);

// Cancellation is the same mechanism: it bumps the epoch, so an already
// evaluating worker fails its final CAS and rolls back everything it buffered.
$B->query('UPDATE ' . $run . " SET cancel_requested_at = NOW(), phase = 'cancelling',
    lease_epoch = lease_epoch + 1 WHERE run_id = " . $rid);
$A->query('UPDATE ' . $run . ' SET cursor_ordinal = 300
    WHERE run_id = ' . $rid . ' AND cursor_ordinal = 200 AND lease_epoch = 8
      AND cancel_requested_at IS NULL');
check('cancellation: an in-flight worker cannot commit after a cancel', $A->affected_rows === 0);

// -- ONE ACTIVE VERSION PER FINDING IDENTITY ---------------------------------
$fnd = Schema::table('finding');
$insF = function ($conn, $identity, $slot) use ($fnd) {
    $sql = 'INSERT INTO ' . $fnd . ' (generation_id, finding_identity, valid_from_seq, active_slot,
        record_hash, record_id_bin, host_form, field, rule_source_id, rule_revision, rule_ord,
        check_type, reason_code) VALUES (1, ?, 1, ?, ?, ?, ?, ?, ?, ?, 1, ?, ?)';
    $st = $conn->raw()->prepare($sql);
    $rh = hash('sha256', 'r1', true); $rid = 'r1'; $hf = 'fa'; $f = 'x';
    $rs = 'rule1'; $rv = str_repeat('b', 64); $ct = 'required'; $rc = 'required-blank';
    bindAll($st, [$identity, $slot, $rh, $rid, $hf, $f, $rs, $rv, $ct, $rc]);
    try { $st->execute(); $st->close(); return true; }
    catch (\Throwable $e) { $st->close(); return false; }
};
$id1 = hash('sha256', 'identity-1', true);
check('finding-versions: the first active version inserts', $insF($ca, $id1, 1) === true);
check('finding-versions: a SECOND active version of the same identity is refused',
    $insF($cb, $id1, 1) === false);
$A->query('UPDATE ' . $fnd . ' SET active_slot = NULL, valid_to_seq = 2 WHERE finding_identity = 0x'
    . bin2hex($id1));
check('finding-versions: closing the old one lets the new generation insert',
    $insF($cb, $id1, 1) === true);
$cnt = (int) $ca->query('SELECT COUNT(*) FROM ' . $fnd . ' WHERE finding_identity = 0x'
    . bin2hex($id1), [])[0][0];
check('finding-versions: history is retained, not replaced', $cnt === 2);

// -- the upgrade an installation that ALREADY RAN 1.9.x actually takes --------
//
// Every other check in this file migrates from nothing. That is the one path a
// piloted server will never take, and it is the path where version 1's frozen
// comment ("the durable scan has never been enabled on any installation") cost
// five releases of invisible schema changes.
//
// So: build version 1 ALONE, put rows in it the way 1.9.x did, record version 1,
// and migrate for real.
foreach (array_reverse(Schema::tables()) as $t) $A->query('DROP TABLE IF EXISTS ' . $t);
foreach (Schema::statements(1) as $sql) $A->query($sql);
$A->query('INSERT INTO ' . Schema::table('schema_version') . ' (version, applied_at) VALUES (1, NOW())');

// A version-1 run and its findings, in the shape 1.9.10 wrote them: generation 1
// for every project, and no project_id on the finding at all.
$A->query('INSERT INTO ' . Schema::table('scan_run') . '
    (run_uuid, project_id, run_seq, generation_id, created_by, scope_kind, run_kind, phase,
     coverage, detail, values_state, policy_json, policy_revision, fingerprint,
     created_at, updated_at, active_slot)
    VALUES (UNHEX(REPLACE(UUID(), "-", "")), 900, 1, 1, "alice", "project", "full", "scanning",
            "partial", "complete", "none", "{}", 1, REPEAT("a", 64), NOW(), NOW(), 1)');
$A->query('INSERT INTO ' . Schema::table('scan_run') . '
    (run_uuid, project_id, run_seq, generation_id, created_by, scope_kind, run_kind, phase,
     coverage, detail, values_state, policy_json, policy_revision, fingerprint,
     created_at, updated_at, active_slot)
    VALUES (UNHEX(REPLACE(UUID(), "-", "")), 901, 1, 1, "bob", "project", "full", "scanning",
            "partial", "complete", "none", "{}", 1, REPEAT("b", 64), NOW(), NOW(), 1)');
for ($i = 1; $i <= 3; $i++) {
    $A->query('INSERT INTO ' . Schema::table('finding') . '
        (generation_id, finding_identity, valid_from_seq, active_slot, record_hash,
         record_id_bin, instance, host_form, field, rule_source_id, rule_revision, rule_ord,
         check_type, reason_code)
        VALUES (1, UNHEX(SHA2(' . $i . ', 256)), 1, 1, UNHEX(SHA2(' . $i . ', 256)),
                "R' . $i . '", 1, "fa", "x", "r1", REPEAT("c", 64), 1, "required", "required-blank")');
}
$A->query('INSERT INTO ' . Schema::table('unique_group') . '
    (generation_id, group_hmac, phase) VALUES (1, UNHEX(SHA2("g", 256)), "new")');
$A->query('INSERT INTO ' . Schema::table('scan_dim') . '
    (generation_id, kind, dim_key, label) VALUES (1, "form", "fa", "Form A")');

$before = (int) $ca->query('SELECT COUNT(*) FROM ' . Schema::table('finding'))[0][0];
check('upgrade: the version-1 fixture really has findings to lose', $before === 3);
check('upgrade: and it reports itself at version 1', Schema::currentVersion($ca) === 1);

$r = Schema::migrate($ca);
check('upgrade: an installation at version 1 migrates rather than sitting still',
    $r['ok'] === true && $r['from'] === 1 && $r['to'] === Schema::VERSION);
check('upgrade: and every later version is applied on the way, version 3 included',
    Schema::currentVersion($ca) === Schema::VERSION
    && (int) $ca->query('SELECT COUNT(*) FROM information_schema.columns
        WHERE table_schema = DATABASE() AND table_name = "' . Schema::table('finding') . '"
          AND column_name = "as_of"')[0][0] === 1);
// Version 5: a growth finding's z-score, NULL for every row already there.
check('upgrade: uv_finding now carries z_score and growth_reference, NULL by default',
    (int) $ca->query('SELECT COUNT(*) FROM information_schema.columns
        WHERE table_schema = DATABASE() AND table_name = "' . Schema::table('finding') . '"
          AND column_name IN ("z_score", "growth_reference") AND is_nullable = "YES"')[0][0] === 2);
// Version 7: whether a reason (@UVJUSTIFY) stands for the finding, 0 for every
// row already there. tests/mysql/cases/justified.php migrates from version 6.
check('upgrade: uv_finding now carries justified, NOT NULL DEFAULT 0',
    (int) $ca->query('SELECT COUNT(*) FROM information_schema.columns
        WHERE table_schema = DATABASE() AND table_name = "' . Schema::table('finding') . '"
          AND column_name = "justified" AND is_nullable = "NO" AND column_default = "0"')[0][0] === 1);
// Version 4: the @UVUNIQUE lookup flag, 0 for every row already there.
check('upgrade: uv_unique_candidate now carries lookup, NOT NULL DEFAULT 0',
    (int) $ca->query('SELECT COUNT(*) FROM information_schema.columns
        WHERE table_schema = DATABASE() AND table_name = "' . Schema::table('unique_candidate') . '"
          AND column_name = "lookup" AND is_nullable = "NO" AND column_default = "0"')[0][0] === 1);

// The four tables gain the column, and the rows that predate it go: their
// identities were computed by a naming pass that has since changed, so they can
// never be matched against a new run's rows and could never be closed.
check('upgrade: uv_finding now carries project_id',
    (int) $ca->query('SELECT COUNT(*) FROM information_schema.columns
        WHERE table_schema = DATABASE() AND table_name = "' . Schema::table('finding') . '"
          AND column_name = "project_id"')[0][0] === 1);
check('upgrade: and the version-1 findings are gone rather than mis-attributed',
    (int) $ca->query('SELECT COUNT(*) FROM ' . Schema::table('finding'))[0][0] === 0);
check('upgrade: with nothing left belonging to no project, in any of the four tables',
    (int) $ca->query('SELECT COUNT(*) FROM ' . Schema::table('unique_group')
        . ' WHERE project_id = 0')[0][0] === 0
    && (int) $ca->query('SELECT COUNT(*) FROM ' . Schema::table('scan_dim')
        . ' WHERE project_id = 0')[0][0] === 0);

// Both wedged runs are retired, which is what releases the project slot the
// pilot's runs have been holding since 1.9.0 with nothing able to reap them.
check('upgrade: every pre-existing run is retired, for every project',
    (int) $ca->query('SELECT COUNT(*) FROM ' . Schema::table('scan_run')
        . ' WHERE active_slot = 1')[0][0] === 0);
check('upgrade: and each is expired rather than silently deleted',
    (int) $ca->query('SELECT COUNT(*) FROM ' . Schema::table('scan_run')
        . ' WHERE terminal = "expired"')[0][0] === 2);

// The sequence starts ABOVE what those runs used, so a new run on either
// project cannot reuse a generation number that already appears in the tables.
check('upgrade: the generation sequence is seeded per project',
    (int) $ca->query('SELECT COUNT(*) FROM ' . Schema::table('project_seq'))[0][0] === 2);
check('upgrade: and starts past the generation the retired run used',
    (int) $ca->query('SELECT next_seq FROM ' . Schema::table('project_seq')
        . ' WHERE project_id = 900')[0][0] === 2);

// The index the supersede query needs is the one three specs asked to drop.
check('upgrade: ix_record survives the migration, widened rather than dropped',
    // COUNT over information_schema.statistics counts one row PER COLUMN of an
    // index, so a four-column key answers 4. The question is whether the key
    // exists, not how wide it is.
    (int) $ca->query('SELECT COUNT(DISTINCT index_name) FROM information_schema.statistics
        WHERE table_schema = DATABASE() AND table_name = "' . Schema::table('finding') . '"
          AND index_name = "ix_record_v2"')[0][0] === 1);

// And running it again changes nothing. An ALTER that ran twice would fail the
// whole migration, which is why every version-2 statement carries a predicate.
$r2 = Schema::migrate($ca);
check('upgrade: migrating an already-migrated installation succeeds', $r2['ok'] === true);
check('upgrade: and leaves the retired runs retired',
    (int) $ca->query('SELECT COUNT(*) FROM ' . Schema::table('scan_run')
        . ' WHERE terminal = "expired"')[0][0] === 2);

// -- VERSION 7 TO 8 (reviews rvf1-3, W5F-N2), on a server that holds a run ------
//
// A run in flight across the upgrade did not keep its open counts from its
// start, so the columns are NULL on it and it is counted the old way; a run
// created after starts at 0. Built at version 7 and migrated for real. (Built as
// version 6 on the scan branch, renumbered when it joined main.)
foreach (array_reverse(Schema::tables()) as $t) $A->query('DROP TABLE IF EXISTS ' . $t);
for ($v7 = 1; $v7 <= 7; $v7++) {
    foreach (Schema::statements($v7) as $item) $A->query(is_array($item) ? $item['sql'] : $item);
}
$A->query('INSERT INTO ' . Schema::table('schema_version') . ' (version, applied_at) VALUES (7, NOW())');
$A->query('INSERT INTO ' . Schema::table('scan_run') . '
    (run_uuid, project_id, run_seq, generation_id, created_by, scope_kind, run_kind, phase,
     coverage, detail, values_state, policy_json, policy_revision, fingerprint,
     created_at, updated_at, active_slot)
    VALUES (UNHEX(REPLACE(UUID(), "-", "")), ' . $PID . ', 1, 1, "alice", "project", "full", "scanning",
            "partial", "complete", "none", "{}", 1, REPEAT("a", 64), NOW(), NOW(), 1)');
$v7run = (int) $A->insert_id;
$A->query('INSERT INTO ' . Schema::table('scan_record') . '
    (run_id, ordinal, record_id_bin, record_hash, state, updated_at)
    VALUES (' . $v7run . ', 1, "R1", UNHEX(SHA2("R1", 256)), 100, NOW())');
check('v8 upgrade: the fixture is at version 7', Schema::currentVersion($ca) === 7);
$r6 = Schema::migrate($ca);
check('v8 upgrade: an installation at version 7 moves to version 8',
    $r6['ok'] === true && $r6['from'] === 7 && $r6['to'] === Schema::VERSION
    && Schema::currentVersion($ca) === Schema::VERSION);
$colOf = function ($table, $col) use ($ca) {
    $r = $ca->query('SELECT is_nullable, column_default FROM information_schema.columns
        WHERE table_schema = DATABASE() AND table_name = ? AND column_name = ?', [Schema::table($table), $col]);
    return isset($r[0]) ? [$r[0][0], $r[0][1]] : null;
};
foreach (['unstored', 'stored_findings', 'stored_justified', 'unstored_justified'] as $rc) {
    check('v8 upgrade: uv_scan_record.' . $rc . ' is NOT NULL DEFAULT 0, and 0 on the row already there',
        $colOf('scan_record', $rc) === ['NO', '0']
        && (int) $ca->query('SELECT ' . $rc . ' FROM ' . Schema::table('scan_record')
            . ' WHERE run_id = ?', [$v7run])[0][0] === 0);
}
foreach (['open_unstored', 'open_findings', 'open_justified', 'open_unstored_justified'] as $oc) {
    // No default (review rvc1-3): MySQL reports SQL NULL, MariaDB the word.
    $def = $colOf('scan_run', $oc);
    check('v8 upgrade: uv_scan_run.' . $oc . ' is nullable with no default, and NULL on the run in flight, so it is counted the old way',
        is_array($def) && $def[0] === 'YES' && ($def[1] === null || strtoupper((string) $def[1]) === 'NULL')
        && $ca->query('SELECT ' . $oc . ' FROM ' . Schema::table('scan_run')
            . ' WHERE run_id = ?', [$v7run])[0][0] === null);
}
check('v8 upgrade: uv_unique_candidate gains ix_record (project_id, generation_id, record_hash) (W5F-N1)',
    uv_index_columns($A, Schema::table('unique_candidate'), 'ix_record')
        === ['project_id', 'generation_id', 'record_hash']);
$brCol = $colOf('unique_candidate', 'branch');
check('v8 upgrade: uv_unique_candidate gains branch, nullable with no default, so a candidate already there has none (rv11a2-2)',
    is_array($brCol) && $brCol[0] === 'YES' && ($brCol[1] === null || strtoupper((string) $brCol[1]) === 'NULL'));
$v6store = new \INSPIRE\UniversalValidator\Scan\SqlScanStore($dbA);
$v6new = $v6store->startRun($NEIGHBOUR, ['created_by' => 'bob']);
$zeroAll = function (array $run) {
    foreach (['open_unstored', 'open_findings', 'open_justified', 'open_unstored_justified'] as $oc) {
        if (!isset($run[$oc]) || (int) $run[$oc] !== 0) return false;
    }
    return true;
};
check('v8 upgrade: and a run created after it starts at 0, on all four counts',
    $v6new['ok'] === true && $zeroAll($v6new['run']));
$r6b = Schema::migrate($ca);
check('v8 upgrade: migrating again applies nothing',
    $r6b['ok'] === true && $r6b['applied'] === 0
    && $ca->query('SELECT open_unstored, open_findings, open_justified, open_unstored_justified FROM '
        . Schema::table('scan_run') . ' WHERE run_id = ?', [$v7run])[0] === [null, null, null, null]);

// -- A RUN THE PREVIOUS BUILD STARTS WHILE THE UPGRADE RUNS (review rvc1-3) ----
//
// The version 7 build passes health() until the version row is written, and
// its INSERT names none of the run counts. With DEFAULT 0 set mid-migration, such a
// run read as one keeping counts that no commit of its build maintained, and
// dropped its left-out findings from the working count (the reviewer's
// window repro: 1 where the old rule says 3). With no default it is NULL and
// counted the old way.
foreach (array_reverse(Schema::tables()) as $t) $A->query('DROP TABLE IF EXISTS ' . $t);
for ($v7 = 1; $v7 <= 7; $v7++) {
    foreach (Schema::statements($v7) as $item) $A->query(is_array($item) ? $item['sql'] : $item);
}
$A->query('INSERT INTO ' . Schema::table('schema_version') . ' (version, applied_at) VALUES (7, NOW())');
$v6sql = Schema::statements(8);
// Every version 8 statement that touches a run's columns has run; the
// version row has not.
foreach ($v6sql as $item) {
    if (strpos($item['sql'], Schema::table('scan_run')) !== false || strpos($item['sql'], Schema::table('scan_record')) !== false) {
        $A->query($item['sql']);
    }
}
check('rvc1-3 window: the server still reports version 7, so the version 7 build still answers Start',
    Schema::currentVersion($ca) === 7);
$A->query('INSERT INTO ' . Schema::table('scan_run') . '
    (run_uuid, project_id, run_seq, generation_id, created_by, scope_kind, run_kind, phase,
     coverage, detail, values_state, policy_json, policy_revision, fingerprint,
     created_at, updated_at, active_slot)
    VALUES (UNHEX(REPLACE(UUID(), "-", "")), ' . $PID . ', 1, 1, "alice", "global", "full", "scanning",
            "partial", "complete", "none", "{}", 1, REPEAT("a", 64), NOW(), NOW(), 1)');
$winRun = (int) $A->insert_id;
$rWin = Schema::migrate($ca);
check('rvc1-3 window: the migration then completes', $rWin['ok'] === true && Schema::currentVersion($ca) === Schema::VERSION);
$winStore = new \INSPIRE\UniversalValidator\Scan\SqlScanStore($dbA);
$winRow = $winStore->run($PID, $winRun);
check('rvc1-3 window: the run the version 7 build made keeps NULL on all four counts',
    $winRow !== null && $winRow['open_unstored'] === null && $winRow['open_findings'] === null
    && $winRow['open_justified'] === null && $winRow['open_unstored_justified'] === null);
// What a version 7 commit wrote while the run was in flight: one row stored,
// two left out, counted only in the detail-unstored aggregate.
$A->query('UPDATE ' . Schema::table('scan_run') . ' SET detail_rows = 1 WHERE run_id = ' . $winRun);
$winStore->addAggregate($winRun, \INSPIRE\UniversalValidator\Scan\ScanStore::DETAIL_UNSTORED, '', '', 2);
check('rvc1-3 window: and is counted the old way while it works: 1 stored and 2 left out',
    \INSPIRE\UniversalValidator\Scan\ScanPromotion::findingsOf($winStore, $winStore->run($PID, $winRun)) === 3);
$winNew = $winStore->startRun($NEIGHBOUR, ['created_by' => 'bob']);
check('rvc1-3 window: while a run this build starts writes 0 on all four counts itself',
    $winNew['ok'] === true && $zeroAll($winNew['run']));

// -- RUNS THAT LEFT CATCH-UP UNDER THE PREVIOUS BUILD (review rvfix-N1) --------
//
// advancePhase() marks the move out of catch-up (catchup_dirty = CAUGHT_UP),
// and a stopped group-scoped run shows its counts only with that mark. The
// version 7 build did not write it, so version 8's data step marks the runs
// whose row shows they left: a finalizer phase, or stopped or ended with the
// rollup cursor moved. One past the first primary-key page proves the paging.
foreach (array_reverse(Schema::tables()) as $t) $A->query('DROP TABLE IF EXISTS ' . $t);
for ($v7 = 1; $v7 <= 7; $v7++) {
    foreach (Schema::statements($v7) as $item) $A->query(is_array($item) ? $item['sql'] : $item);
}
$A->query('INSERT INTO ' . Schema::table('schema_version') . ' (version, applied_at) VALUES (7, NOW())');
$CU = \INSPIRE\UniversalValidator\Scan\ScanStore::CAUGHT_UP;
// name => [run_id, phase, terminal, catchup_dirty, rollup_cursor, active, the mark after]
$n1runs = ['in unique-finalize'                  => [11, 'unique-finalize', null, 0, 0, 1, $CU],
           'in rollup-finalize'                  => [12, 'rollup-finalize', null, 1, 3, 1, $CU],
           'stopping after the summary began'    => [13, 'cancelling', null, 0, 5, 1, $CU],
           'expired after the summary began'     => [14, 'terminal', 'expired', 0, 7, 0, $CU],
           'past the first page, in unique-finalize' => [Schema::DATA_V8_PAGE + 7, 'unique-finalize', null, 0, 0, 1, $CU],
           'stopping, cursor not moved'          => [15, 'cancelling', null, 0, 0, 1, 0],
           'failed, cursor not moved'            => [16, 'terminal', 'failed', 1, 0, 0, 1],
           'in catch-up'                         => [17, 'catch-up', null, 1, 0, 1, 1],
           'scanning'                            => [18, 'scanning', null, 0, 0, 1, 0]];
$n1pid = 950;
foreach ($n1runs as $name => $rr) {
    $A->query('INSERT INTO ' . Schema::table('scan_run') . '
        (run_id, run_uuid, project_id, run_seq, generation_id, created_by, scope_kind, scope_dag, run_kind, phase,
         terminal, coverage, detail, values_state, policy_json, policy_revision, fingerprint, fence_target,
         catchup_dirty, rollup_cursor, created_at, updated_at, active_slot)
        VALUES (' . (int) $rr[0] . ', UNHEX(REPLACE(UUID(), "-", "")), ' . ($n1pid++) . ', 1, 1, "alice", "dag", "7",
                "full", "' . $rr[1] . '", ' . ($rr[2] === null ? 'NULL' : '"' . $rr[2] . '"') . ', "partial",
                "complete", "none", "{}", 1, REPEAT("a", 64), "42", ' . (int) $rr[3] . ', ' . (int) $rr[4] . ',
                NOW(), NOW(), ' . ($rr[5] ? '1' : 'NULL') . ')');
}
$markOf = function ($id) use ($A) {
    $q = $A->query('SELECT catchup_dirty FROM ' . Schema::table('scan_run') . ' WHERE run_id = ' . (int) $id)->fetch_row();
    return $q === null ? null : (int) $q[0];
};
$provedOf = function ($id) use ($ca) {
    $r = $ca->query('SELECT scope_dag, fence_target, phase, terminal, catchup_dirty FROM '
        . Schema::table('scan_run') . ' WHERE run_id = ?', [(int) $id]);
    return \INSPIRE\UniversalValidator\Scan\ScanAuthorization::scopeProved(
        ['scope_dag' => $r[0][0], 'fence_target' => $r[0][1], 'phase' => $r[0][2],
         'terminal' => $r[0][3], 'catchup_dirty' => $r[0][4]]);
};
check('rvfix-N1: before the upgrade, a group run stopped after the summary began is withheld',
    $provedOf(13) === false && $provedOf(14) === false);
$rN1 = Schema::migrate($ca);
check('rvfix-N1: the upgrade completes', $rN1['ok'] === true && Schema::currentVersion($ca) === Schema::VERSION);
foreach ($n1runs as $name => $rr) {
    check('rvfix-N1: a run ' . $name . ' ends with catchup_dirty ' . $rr[6], $markOf($rr[0]) === $rr[6]);
}
check('rvfix-N1: so the stopped and the expired run show their counts again',
    $provedOf(13) === true && $provedOf(14) === true && $provedOf(15) === false);
$A->query('DELETE FROM ' . Schema::table('schema_version') . ' WHERE version = 8');
$before = [];
foreach ($n1runs as $rr) $before[] = $markOf($rr[0]);
$rN1b = Schema::migrate($ca);
$after = [];
foreach ($n1runs as $rr) $after[] = $markOf($rr[0]);
check('rvfix-N1: run again, the step changes nothing', $rN1b['ok'] === true && $after === $before);

// -- VERSION 11: the @UVUNIQUE "max" cap -------------------------------------
//
// uv_unique_candidate.cap (version 11) is how many records may share a
// candidate's value. DEFAULT 1, so a candidate written before it still means
// a duplicate at two records. The ALTER is skipped when the column is there,
// and version 11 is not recorded without it. Versions 9 (uv_lookup_def) and
// 10 (the @UVCOUNTER ledger) are recorded on their own, so an installation
// whose ALTER did not take stays at 10 and gets the column from version 11.
$capCol = function () use ($ca) {
    $r = $ca->query('SELECT data_type, column_type, is_nullable, column_default FROM information_schema.columns
        WHERE table_schema = DATABASE() AND table_name = ? AND column_name = ?', [Schema::table('unique_candidate'), 'cap']);
    return isset($r[0]) ? [strtolower((string) $r[0][0]), strtolower((string) $r[0][1]), (string) $r[0][2], (string) $r[0][3]] : null;
};
$capOk = function ($c) {
    return is_array($c) && $c[0] === 'smallint' && strpos($c[1], 'unsigned') !== false && $c[2] === 'NO' && $c[3] === '1';
};
foreach (array_reverse(Schema::tables()) as $t) $A->query('DROP TABLE IF EXISTS ' . $t);
$r9 = Schema::migrate($ca);
check('v11: a fresh install has uv_unique_candidate.cap, SMALLINT UNSIGNED NOT NULL DEFAULT 1 (got ' . json_encode($capCol()) . ')',
    $r9['ok'] === true && $r9['to'] === 11 && $capOk($capCol()));

foreach (array_reverse(Schema::tables()) as $t) $A->query('DROP TABLE IF EXISTS ' . $t);
for ($v8 = 1; $v8 <= 8; $v8++) {
    foreach (Schema::statements($v8) as $item) $A->query(is_array($item) ? $item['sql'] : $item);
}
$A->query('INSERT INTO ' . Schema::table('schema_version') . ' (version, applied_at) VALUES (8, NOW())');
$A->query('INSERT INTO ' . Schema::table('unique_candidate') . "
    (project_id, generation_id, rule_source_id, rule_revision, group_hmac, scope_key,
     record_hash, record_id_bin, event_id, instance, host_form, field, version_scanned)
    VALUES (" . $PID . ", 1, 'r1', REPEAT('c', 64), UNHEX(REPEAT('ab', 32)), 'project', UNHEX(REPEAT('cd', 32)),
            'R1', 1, 1, 'f', 'code', NULL)");
check('v11 upgrade: the fixture is at version 8, with a candidate and no cap column',
    Schema::currentVersion($ca) === 8 && $capCol() === null);
// A server that answered the ALTER without adding the column.
$noCap = new class($ca) {
    private $inner;
    public function __construct($c) { $this->inner = $c; }
    public function query($sql, $params = []) {
        if (stripos($sql, 'ADD COLUMN cap') !== false) return [];
        return $this->inner->query($sql, $params);
    }
};
$r9n = Schema::migrate($noCap);
check('v11 upgrade: an ALTER that left no cap column records versions 9 and 10 and not 11, and says so (got ' . json_encode($r9n) . ')',
    $r9n['ok'] === false && strpos((string) $r9n['why'], 'version 11 did not verify') !== false
    && strpos((string) $r9n['why'], 'no cap column') !== false
    && Schema::currentVersion($ca) === 10 && $capCol() === null);
$r9u = Schema::migrate($ca);
$capOld = $ca->query('SELECT cap FROM ' . Schema::table('unique_candidate') . ' WHERE project_id = ? AND record_id_bin = ?', [$PID, 'R1']);
// The ALTER that adds cap, and version 11's CREATE TABLE IF NOT EXISTS, which runs every time;
// ix_unit was added by the run whose cap ALTER did not take, so it is skipped now.
$v11Creates = count(array_filter(Schema::statements(11), function ($i) { return $i['skipIf'] === null; }));
check('v11 upgrade: then an installation at version 10 without the column moves to version 11, and the candidate already there has cap 1 (got '
    . json_encode(array($r9u, $capCol(), $capOld)) . ')',
    $r9u['ok'] === true && $r9u['from'] === 10 && $r9u['applied'] === 1 + $v11Creates && Schema::currentVersion($ca) === 11 && $capOk($capCol())
    && isset($capOld[0][0]) && (int) $capOld[0][0] === 1);
$ixUnit = $ca->query('SELECT GROUP_CONCAT(column_name ORDER BY seq_in_index) FROM information_schema.statistics
    WHERE table_schema = DATABASE() AND table_name = ? AND index_name = ?', [Schema::table('counter_entry'), 'ix_unit']);
check('v11 upgrade: uv_counter_entry has ix_unit on (project_id, counter_id, unit_key) (got ' . json_encode($ixUnit) . ')',
    isset($ixUnit[0][0]) && strtolower((string) $ixUnit[0][0]) === 'project_id,counter_id,unit_key');
$grp = $ca->query('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ?', [Schema::table('counter_group')]);
check('v11 upgrade: and uv_counter_group is there', isset($grp[0][0]) && (int) $grp[0][0] === 1);
$r9b = Schema::migrate($ca);
check('v11 upgrade: migrating again applies nothing', $r9b['ok'] === true && $r9b['applied'] === 0);
