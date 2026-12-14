<?php
/**
 * lookup_edge_php.php - hostile, edge and random tests of @UVUNIQUE and
 * @UVEXISTS as they were made fast: the value index, "max", "where",
 * "return" and the trim the lookup key starts from.
 *
 *   1. Grammar corners: keys named twice through \u escapes, a byte order
 *      mark before the JSON, every bad "max", "with" and "also" limits, and
 *      settings written as null (LKE-4).
 *   2. Hostile values: 40,000 random values of space, no-break space, NUL,
 *      invisible characters, half characters and digits, checked against
 *      the trim's contract written out again here; letter case folds A to Z
 *      only; numbers in every spelling; Missing Data Codes; index keys; and
 *      timing ratios (a key of 400,000 characters costs no more than 40
 *      times 1,000 short keys), never wall-clock limits.
 *   3. The browser's twin: tests/lookup_edge_fixture.json holds 600 and more
 *      hostile values with the key each fold and mark gives on the server;
 *      tests/lookup_edge_js.cjs holds the page's keys to the same file.
 *      --write-fixture writes it again.
 *   4. A seeded random walk: records saved, deleted, renamed and moved
 *      between Data Access Groups, with case twins, padded values, numbers
 *      and codes. After every step a few unique-check and exists-check
 *      lookups are asked through the data table, the value index (a fake one
 *      built with the real index's own code, tests/support/
 *      fake_lookup_index.php), an index that also names stale and padded
 *      records, one that answers nothing, one that pages strangers, and
 *      without the data table. Every answer must be the one an oracle gives
 *      that reads the records one by one.
 *   5. The endpoints' limits (65,535 bytes a value, 8 values), "max" at its edges,
 *      a "with" naming the record ID field (LKE-5), and what a count reads
 *      among 3,000 holders.
 *
 * The real index against MySQL, step by step, is
 * tests/mysql/cases/lookup_walk.php.
 *
 * Run:  php tests/lookup_edge_php.php [--seeds=N] [--steps=N] [--write-fixture]
 */

namespace ExternalModules {
    if (PHP_SAPI !== 'cli') {
        // A test or a tool, never a page: answer a web request with 404 and stop.
        http_response_code(404);
        exit;
    }
    class AbstractExternalModule {
        /** The legacy one-request scan (tests/support/scan_facade.php, QUA-3). */
        public function scanProject(...$a) { return \INSPIRE\UniversalValidator\scan_project($this, ...$a); }
        public $logCalls = [];
        public $projectSettings = [];
        public $systemSettings = [];
        public $subSettings = [];
        public $projectIdReturn = null;
        public function getSubSettings($k, $pid = null) { return isset($this->subSettings[$k]) ? $this->subSettings[$k] : []; }
        public function getProjectSetting($k, $pid = null) {
            $e = ($pid !== null && $pid !== '') ? $pid : $this->projectIdReturn;
            if (!$e) return null;
            return isset($this->projectSettings[$k]) ? $this->projectSettings[$k] : null;
        }
        public function getSystemSetting($k) { return isset($this->systemSettings[$k]) ? $this->systemSettings[$k] : null; }
        public function setSystemSetting($k, $v) { $this->systemSettings[$k] = $v; }
        public function getProjectId() { return $this->projectIdReturn; }
        public function getUrl($p) { return '/x/' . $p; }
        public function log($m, $p = []) { $this->logCalls[] = [$m, $p]; return count($this->logCalls); }
        public function initializeJavascriptModuleObject() { return '<script></script>'; }
        public function getJavascriptModuleObjectName() { return 'ExternalModules.TEST.UniversalValidator'; }
        public static $rateBuckets = [];
        public $lastInsertId = 0;
        public function query($sql, $params = []) {
            // The data table (Scan\FieldValues), unless this run leaves it out.
            if (strpos($sql, 'SELECT data_table FROM redcap_projects') !== false) {
                return empty($GLOBALS['__NO_TABLE']) ? [['redcap_data']] : [];
            }
            // The rows of records REDCap did not hand back (FieldValues::rowsOf),
            // which UniversalValidator::beyondReachNodes builds into records.
            // __FAIL_AMONG fails these reads as it fails the ones below.
            if (strpos($sql, 'SELECT record, event_id, field_name, `value`, instance FROM redcap_data') !== false) {
                if (!empty($GLOBALS['__NO_TABLE'])) return false;
                if (!empty($GLOBALS['__FAIL_AMONG']) && in_array($GLOBALS['__FAIL_AMONG'], $params, true)
                        && (!isset($GLOBALS['__FAIL_LEFT']) || $GLOBALS['__FAIL_LEFT']-- > 0)) return false;
                $GLOBALS['__RAW_READS'][] = $sql;
                return \REDCap::rawRows($sql, $params);
            }
            // The named records' rows (FieldValues::recordsAmong, after the
            // lookup index named them in the --index run).
            if (strpos($sql, 'FROM redcap_data WHERE project_id = ? AND record IN (') !== false) {
                if (!empty($GLOBALS['__NO_TABLE'])) return false;
                // A read of the named records' rows of this field fails.
                // __FAIL_LEFT, when set, is how many such reads fail before
                // they work again.
                if (!empty($GLOBALS['__FAIL_AMONG']) && in_array($GLOBALS['__FAIL_AMONG'], $params, true)
                        && (!isset($GLOBALS['__FAIL_LEFT']) || $GLOBALS['__FAIL_LEFT']-- > 0)) return false;
                $GLOBALS['__AMONG_READS'][] = $sql;
                return \uv_among_rows($sql, $params);
            }
            // How many rows a field has, counted as far as a limit
            // (FieldValues::moreRowsThan): __FIELD_ROWS, or none.
            if (strpos($sql, 'SELECT COUNT(*) FROM (SELECT 1 FROM redcap_data WHERE project_id = ? AND field_name = ?') !== false) {
                $GLOBALS['__COUNT_READS'][] = $sql;
                if (!empty($GLOBALS['__NO_TABLE'])) return false;
                return [[isset($GLOBALS['__FIELD_ROWS']) ? (int) $GLOBALS['__FIELD_ROWS'] : 0]];
            }
            if (strpos($sql, 'FROM redcap_data WHERE project_id = ? AND field_name = ?') !== false) {
                $GLOBALS['__TABLE_READS'][] = $sql;
                return \REDCap::tableRows($sql, $params);
            }
            if (strpos($sql, 'SELECT LAST_INSERT_ID()') !== false) return [[$this->lastInsertId]];
            if (strpos($sql, 'SELECT ROW_COUNT()') !== false) return [[1]];
            if (strpos($sql, 'uv_rate_bucket') !== false && strpos(ltrim($sql), 'INSERT') === 0) {
                $k = (int) $params[0] . '|' . (int) $params[1];
                self::$rateBuckets[$k] = isset(self::$rateBuckets[$k]) ? self::$rateBuckets[$k] + 1 : 1;
                $this->lastInsertId = self::$rateBuckets[$k];
            }
            return [];
        }
        public function getUser() {
            $u = isset($GLOBALS['__TEST_USER']) ? $GLOBALS['__TEST_USER'] : null;
            return $u === null ? null : new TestUser($u);
        }
    }
    class TestUser {
        private $n;
        public function __construct($n) { $this->n = $n; }
        public function getUsername() { return $this->n; }
        public function hasDesignRights() { return true; }
        public function getRights($pid = null) {
            $all = \REDCap::$rights;
            return \raw_rights(isset($all[$this->n]) ? $all[$this->n] : null);
        }
    }
}

namespace {
    require_once __DIR__ . '/support/raw_rights.php';
    ini_set('session.use_cookies', '0');
    ini_set('session.use_only_cookies', '0');
    ini_set('session.cache_limiter', '');
    ini_set('session.save_path', sys_get_temp_dir());

    class REDCap {
        public static $data = [];
        public static $dictionary = [];
        public static $rights = [];
        public static $groups = [];          // group_id => unique name
        public static $calls = ['full' => 0, 'filtered' => 0, 'record' => 0];
        public static $events = [351 => 'enrolment_arm_1'];
        public static $mappings = null;
        public static $longitudinal = false;
        public static $repeating = null;     // getRepeatingFormsEvents answer, or null (not offered)
        public static $recordReads = [];     // the records list of each getData that named records
        public static $failRecordReads = false;  // true: a getData that names records answers false
        /** The data table's rows of $data: (record, field, value), non-blank values only, as REDCap stores them. */
        public static function tableRows($sql, array $params) {
            $event = strpos($sql, 'AND event_id = ?') !== false ? (int) array_pop($params) : null;
            array_shift($params);
            $fields = array_flip($params);
            $out = [];
            $put = function ($rec, $row) use (&$out, $fields) {
                foreach ((array) $row as $f => $v) {
                    if (isset($fields[$f]) && !is_array($v) && (string) $v !== '') $out[] = [(string) $rec, $f, (string) $v];
                }
            };
            // A record's group is its __GROUPID__ row: the group's id.
            $idOf = array_flip(array_map('strval', self::$groups));
            foreach (self::$data as $rec => $node) {
                $group = '';
                foreach ($node as $ek => $row) {
                    if ($ek !== 'repeat_instances') {
                        if ($event === null || (int) $ek === $event) $put($rec, $row);
                        if (is_array($row) && !empty($row['redcap_data_access_group'])) $group = (string) $row['redcap_data_access_group'];
                        continue;
                    }
                    foreach ((array) $row as $evt => $byInstr) {
                        if ($event !== null && (int) $evt !== $event) continue;
                        foreach ((array) $byInstr as $byInst) foreach ((array) $byInst as $irow) $put($rec, $irow);
                    }
                }
                if (isset($fields['__GROUPID__']) && $group !== '' && isset($idOf[$group])) {
                    $out[] = [(string) $rec, '__GROUPID__', (string) $idOf[$group]];
                }
            }
            return $out;
        }
        /**
         * The data table's rows of the named records and fields, as
         * FieldValues::rowsOf reads them: [record, event_id, field_name,
         * value, instance], instance NULL for the first. Records are matched
         * as the table's collation matches them (letter case ignored). A
         * record's group is its __GROUPID__ row: the group's id.
         */
        public static function rawRows($sql, array $params) {
            preg_match('/record IN \(([?, ]*)\) AND field_name IN \(([?, ]*)\)/', $sql, $m);
            $nr = substr_count($m[1], '?');
            $nf = substr_count($m[2], '?');
            $want = array_flip(array_map('strtolower', array_map('strval', array_slice($params, 1, $nr))));
            $fields = array_flip(array_slice($params, 1 + $nr, $nf));
            $event = strpos($sql, 'AND event_id = ?') !== false ? (int) $params[count($params) - 1] : null;
            $idOf = array_flip(array_map('strval', self::$groups));
            $out = [];
            $put = function ($rec, $evt, $row, $inst) use (&$out, $fields, $event) {
                if ($event !== null && (int) $evt !== $event) return;
                foreach ((array) $row as $f => $v) {
                    if (isset($fields[$f]) && !is_array($v) && (string) $v !== '') $out[] = [(string) $rec, (string) $evt, $f, (string) $v, $inst];
                }
            };
            foreach (self::$data as $rec => $node) {
                if (!isset($want[strtolower((string) $rec)])) continue;
                // A record getData leaves out whoever asks went between the
                // reads: deleted, its rows are gone too.
                if (in_array((string) $rec, self::$hide, true)) continue;
                $group = '';
                foreach ($node as $ek => $row) {
                    if ($ek !== 'repeat_instances') {
                        $put($rec, $ek, $row, null);
                        if (is_array($row) && !empty($row['redcap_data_access_group'])) $group = (string) $row['redcap_data_access_group'];
                        continue;
                    }
                    foreach ((array) $row as $evt => $byInstr) {
                        foreach ((array) $byInstr as $byInst) {
                            foreach ((array) $byInst as $inst => $irow) $put($rec, $evt, $irow, (int) $inst === 1 ? null : (int) $inst);
                        }
                    }
                }
                if (isset($fields['__GROUPID__']) && $event === null && $group !== '' && isset($idOf[$group])) {
                    $out[] = [(string) $rec, '351', '__GROUPID__', (string) $idOf[$group], null];
                }
            }
            return $out;
        }
        /** Confine getData to group $id's records, as REDCap does for a user in that group; null: every record. */
        public static $confineTo = null;
        /** True: no record getData hands over has the group column. */
        public static $noColumn = false;
        /** Records getData leaves out whoever asks, as if they went between the table read and getData. */
        public static $hide = [];
        /** Records getData leaves out while their rows stay: another group's that joined the caller's group after getData read, or records REDCap does not hand back for another reason. */
        public static $lateJoin = [];
        public static function getData($p) {
            $filtered = isset($p['filterLogic']) && $p['filterLogic'] !== '';
            if ($filtered) self::$calls['filtered']++;
            elseif (!empty($p['records'])) self::$calls['record']++;
            else self::$calls['full']++;
            if (!empty($p['records'])) self::$recordReads[] = array_map('strval', $p['records']);
            if ($filtered) throw new \RuntimeException('this mock reads no filterLogic');
            if (self::$failRecordReads && !empty($p['records'])) return false;
            $out = [];
            $only = self::$confineTo === null ? null : (isset(self::$groups[self::$confineTo]) ? self::$groups[self::$confineTo] : '?');
            foreach (self::$data as $rec => $node) {
                if (!empty($p['records']) && !in_array((string) $rec, array_map('strval', $p['records']), true)) continue;
                if (in_array((string) $rec, self::$hide, true)) continue;
                if (in_array((string) $rec, self::$lateJoin, true)) continue;
                if ($only !== null) {
                    $g = '';
                    foreach ($node as $ek => $row) {
                        if ($ek !== 'repeat_instances' && is_array($row) && !empty($row['redcap_data_access_group'])) $g = (string) $row['redcap_data_access_group'];
                    }
                    if ($g !== $only) continue;
                }
                if (!empty($p['events'])) {
                    // The events asked for, their repeat instances included.
                    $evs = array_flip(array_map('intval', $p['events']));
                    $node = array_intersect_key($node, $evs + ['repeat_instances' => 1]);
                    if (isset($node['repeat_instances'])) {
                        $node['repeat_instances'] = array_intersect_key((array) $node['repeat_instances'], $evs);
                        if (!$node['repeat_instances']) unset($node['repeat_instances']);
                    }
                }
                if (self::$noColumn) {
                    foreach ($node as $ek => $row) if ($ek !== 'repeat_instances') unset($node[$ek]['redcap_data_access_group']);
                }
                $out[$rec] = $node;
            }
            return $out;
        }
        public static function getDataDictionary($pid, $f = 'array') {
            if (!$pid) throw new \RuntimeException('needs pid');
            return self::$dictionary;
        }
        public static function getEventNames($unique = false, $assoc = false, $id = null) {
            if ($id !== null) return isset(self::$events[$id]) ? self::$events[$id] : false;
            return self::$events;
        }
        public static function getInstrumentEventMappings($pid = null) { return self::$mappings; }
        public static function isLongitudinal() { return self::$longitudinal; }
        public static function getRepeatingFormsEvents($pid = null) { return self::$repeating; }
        public static function getUserRights($u = null) { return self::$rights; }
        public static function getGroupNames($unique = false, $g = null) {
            if ($g === null) return self::$groups;
            return isset(self::$groups[(int) $g]) ? self::$groups[(int) $g] : '';
        }
        public static function getRecordIdField() { return 'record_id'; }
    }
    class Project {
        /** The project's Missing Data Codes, as Project Setup stores them. */
        public static $codes = '';
        public $project = ['missing_data_codes' => ''];
        public $forms = [];
        public $surveys = [];
        public function __construct($pid) {
            $this->project['missing_data_codes'] = self::$codes;
            // __BY_SECTION: reg is a survey shown one section per page.
            if (!empty($GLOBALS['__BY_SECTION'])) {
                $this->forms['reg'] = ['survey_id' => 7];
                $this->surveys[7] = ['form_name' => 'reg', 'question_by_section' => 1];
            }
        }
    }

    require_once __DIR__ . '/../UniversalValidator.php';
    require_once __DIR__ . '/support/scan_facade.php';
    require_once __DIR__ . '/support/fake_lookup_index.php';
    require_once __DIR__ . '/support/ArrayScanStore.php';

    use INSPIRE\UniversalValidator\AnnotationRules;
    use INSPIRE\UniversalValidator\UniversalValidator;
    use INSPIRE\UniversalValidator\Logic;
    use INSPIRE\UniversalValidator\Scan\LookupIndex;

    $n = 0; $fail = 0;
    $GLOBALS['__NO_TABLE'] = false;
    $TABLE = true;
    $INDEX = false;
    function check($label, $cond) {
        global $n, $fail; $n++;
        if (!$cond) { $fail++; fwrite(STDERR, "FAIL: $label\n"); }
    }
    $ARGS = isset($argv) ? $argv : [];
    $WRITE = in_array('--write-fixture', $ARGS, true);
    $SEEDS = 6;
    $STEPS = 100;
    foreach ($ARGS as $a) {
        if (preg_match('/^--seeds=(\d+)$/', $a, $m)) $SEEDS = max(1, (int) $m[1]);
        if (preg_match('/^--steps=(\d+)$/', $a, $m)) $STEPS = max(1, (int) $m[1]);
    }
    $T0 = microtime(true);

    // ============================================================================
    // 1. Grammar corners
    // ============================================================================
    $parse = function ($ann) { $all = AnnotationRules::parseAllTags($ann); return $all ? $all[0] : null; };
    $err = function ($ann) use ($parse) { $r = $parse($ann); return isset($r['error']) ? (string) $r['error'] : ''; };
    $refused = function ($ann) use ($err) { return $err($ann) !== ''; };

    check('a key named twice through a \\u escape is named twice (@UVUNIQUE "max")',
        strpos($err('@UVUNIQUE={"max":2,"\\u006dax":3}'), 'twice') !== false);
    check('a key named twice through a \\u escape is named twice (@UVEXISTS "in")',
        strpos($err('@UVEXISTS={"in":"[other]","\\u0069n":"[x]"}'), 'twice') !== false);
    check('a byte order mark before the JSON of @UVUNIQUE is refused, not read as a scope', $refused("@UVUNIQUE=\xEF\xBB\xBF{\"max\":5}"));
    check('a byte order mark before the JSON of @UVEXISTS is refused', $refused("@UVEXISTS=\xEF\xBB\xBF{\"in\":\"[other]\"}"));
    foreach (['-0', '1e2', '10000.0', '99999999999999999999', '0', '10001', '"5"', 'true', 'null', '[2]', '2.5'] as $bad) {
        check('"max":' . $bad . ' is refused', strpos($err('@UVUNIQUE={"max":' . $bad . '}'), '"max" must be a whole number') !== false);
    }
    check('"max":10000 and "max":2 are kept', ($parse('@UVUNIQUE={"max":10000}')['uniqueMax'] ?? null) === 10000
        && ($parse('@UVUNIQUE={"max":2}')['uniqueMax'] ?? null) === 2);
    check('"max":1 is the rule without it', $parse('@UVUNIQUE={"max":1}') === ['type' => 'unique']);
    check('"with" naming one field in two spellings is refused', strpos($err('@UVUNIQUE={"with":["site","SITE"]}'), 'twice') !== false);
    check('"with" field names are trimmed and lower-cased', ($parse('@UVUNIQUE={"with":["Site "]}')['uniqueWith'] ?? null) === ['site']);
    check('"with":[] is refused', $refused('@UVUNIQUE={"with":[]}'));
    check('"with" of six fields is refused (five at most)', $refused('@UVUNIQUE={"with":["a","b","c","d","e","f"]}'));
    check('"with" of five fields is kept', !$refused('@UVUNIQUE={"with":["a","b","c","d","e"]}'));
    check('"with" as a string, a number or a name with a space is refused',
        $refused('@UVUNIQUE={"with":"site"}') && $refused('@UVUNIQUE={"with":[1]}') && $refused('@UVUNIQUE={"with":["si te"]}'));
    check('"with" naming REDCap\'s __GROUPID__ is refused', $refused('@UVUNIQUE={"with":["__groupid__"]}'));
    check('a field in both "with" and "also" is refused', $refused('@UVUNIQUE={"also":["site"],"with":["site"]}'));
    check('"also" naming one field twice is refused', strpos($err('@UVUNIQUE={"also":["typed","TYPED"]}'), 'twice') !== false);
    check('"scope" with space around it is refused', $refused('@UVUNIQUE={"scope":" dag "}'));
    check('"scope":"DAG", @UVUNIQUE=DAG and @UVUNIQUE= dag read as dag',
        ($parse('@UVUNIQUE={"scope":"DAG"}')['uniqueScope'] ?? null) === 'dag' && ($parse('@UVUNIQUE=DAG')['uniqueScope'] ?? null) === 'dag'
        && ($parse('@UVUNIQUE= dag')['uniqueScope'] ?? null) === 'dag');
    foreach (['"true"', '1', 'null'] as $bad) check('"caseSensitive":' . $bad . ' is refused', $refused('@UVUNIQUE={"caseSensitive":' . $bad . '}'));
    check('a message that is not UTF-8 is refused', $refused("@UVUNIQUE={\"message\":\"\xff\"}"));
    check('only "{max}" itself is filled in a message', ($parse('@UVUNIQUE={"max":4,"message":"x {max} {MAX} {max"}')['message'] ?? null) === 'x 4 {MAX} {max');
    // LKE-4: a setting written as null was read as left out, so "when":null
    // made the rule apply always and "scope":null checked the whole project.
    foreach (['with', 'also', 'scope', 'when', 'message', 'blockSave', 'surveys', 'references', 'caseSensitive', 'max'] as $k) {
        check('LKE-4: @UVUNIQUE "' . $k . '":null is refused, not read as left out (got ' . json_encode($parse('@UVUNIQUE={"' . $k . '":null}')) . ')',
            $refused('@UVUNIQUE={"' . $k . '":null}'));
    }
    foreach (['project', 'event', 'scope', 'match', 'when', 'message', 'blockSave', 'surveys', 'whereMessage', 'in', 'where', 'return', 'caseSensitive', 'references'] as $k) {
        $ann = $k === 'in' ? '@UVEXISTS={"in":null}' : '@UVEXISTS={"in":"[other]","' . $k . '":null}';
        check('LKE-4: @UVEXISTS "' . $k . '":null is refused, not read as left out (got ' . json_encode($parse($ann)) . ')', $refused($ann));
    }
    check('@UVEXISTS "in":"[OTHER]" reads other; "[ other ]" is refused',
        ($parse('@UVEXISTS={"in":"[OTHER]"}')['existsIn'] ?? null) === 'other' && $refused('@UVEXISTS={"in":"[ other ]"}'));
    check('@UVEXISTS "project" 0, -3 and 12.0 are refused, "12" is kept',
        $refused('@UVEXISTS={"in":"[other]","project":0}') && $refused('@UVEXISTS={"in":"[other]","project":-3}')
        && $refused('@UVEXISTS={"in":"[other]","project":12.0}') && ($parse('@UVEXISTS={"in":"[other]","project":"12"}')['existsProject'] ?? null) === '12');
    check('@UVEXISTS "where" blank, of spaces, or holding NUL is refused',
        $refused('@UVEXISTS={"in":"[other]","where":""}') && $refused('@UVEXISTS={"in":"[other]","where":"   "}')
        && $refused('@UVEXISTS={"in":"[other]","where":"[x]=\'\\u0000\'"}'));
    check('@UVEXISTS=RECORD reads record', ($parse('@UVEXISTS=RECORD')['existsIn'] ?? null) === 'record');
    check('@UVEXISTS "match" naming a target twice in two spellings is refused',
        $refused('@UVEXISTS={"in":"[other]","match":{"site":"[a]","SITE":"[b]"}}'));

    // ============================================================================
    // 2. Hostile values: the trim and the key
    // ============================================================================
    // The trim, written out again from its contract (space, tab, CR, LF, NUL,
    // vertical tab and U+00A0 off each end, a no-break space only whole; a
    // line break inside, CR LF or CR, is one LF).
    $refTrim = function ($s) {
        $s = implode("\n", preg_split("/\r\n|\r/", $s));
        $sp = [' ' => 1, "\t" => 1, "\r" => 1, "\n" => 1, "\0" => 1, "\x0B" => 1];
        $i = 0;
        $len = strlen($s);
        while ($i < $len) {
            if (isset($sp[$s[$i]])) $i++;
            elseif ($i + 1 < $len && $s[$i] === "\xC2" && $s[$i + 1] === "\xA0") $i += 2;
            else break;
        }
        $j = $len;
        while ($j > $i) {
            if (isset($sp[$s[$j - 1]])) $j--;
            elseif ($j - 2 >= $i && $s[$j - 2] === "\xC2" && $s[$j - 1] === "\xA0") $j -= 2;
            else break;
        }
        return (string) substr($s, $i, $j - $i);
    };
    mt_srand(20261209);
    $atoms = ['', ' ', "\t", "\n", "\r", "\0", "\x0B", "\xC2\xA0", "\xC2", "\xA0", "\xE2\x80\x8B", "\xEF\xBB\xBF", "\xE2\x80\xA8",
        "\xE2\x80\xA9", "\xC2\x85", "\xE3\x80\x80", "\xE2\x80\x83", "\xC2\xAD", "\xE2\x81\xA0", 'a', 'A', 'Z', 'z', "\xC3\xA9", "\xC3\x89",
        "\xC3\x9F", "\xC5\xBF", "\xE2\x84\xAA", "\xC4\xB0", "\xC4\xB1", '0', '7', '.', ',', '-', '+', 'e', 'E', "\xF0\x9F\x98\x80",
        "\xE6\x97\xA5", "\xCC\x81", "\xEF\xAC\x80", "\xD9\xA1", "\xEF\xBC\x97", "\xFF", "\xE2\x82", '1e3', '007', '-0'];
    $randomValue = function ($maxAtoms = 7) use ($atoms) {
        $s = '';
        $k = mt_rand(0, $maxAtoms);
        for ($i = 0; $i < $k; $i++) $s .= $atoms[mt_rand(0, count($atoms) - 1)];
        return $s;
    };
    $bad = [];
    for ($i = 0; $i < 40000 && count($bad) < 3; $i++) {
        $s = $randomValue(9);
        $t = Logic::lookupTrim($s);
        if ($t !== $refTrim($s)) { $bad[] = bin2hex($s); continue; }
        if (Logic::lookupTrim($t) !== $t) $bad[] = 'not idempotent: ' . bin2hex($s);
        foreach ([true, false] as $fold) {
            foreach ([null, 'point', 'comma'] as $mark) {
                if (Logic::lookupKey($s, $fold, $mark) !== Logic::lookupKey($t, $fold, $mark)) $bad[] = 'key of the trimmed value differs: ' . bin2hex($s);
            }
        }
        if (preg_match('//u', $s) && !preg_match('//u', $t)) $bad[] = 'trimmed UTF-8 is no longer UTF-8: ' . bin2hex($s);
    }
    check('40,000 hostile values: the trim is its contract, idempotent, keeps UTF-8 whole, and the key reads only the trimmed value ('
        . json_encode($bad) . ')', !$bad);
    // Invisible and wide characters are part of a value (the contract: no
    // Unicode normalisation, so both runtimes agree on every server).
    foreach (['U+200B zero width space' => "\xE2\x80\x8B", 'U+FEFF byte order mark' => "\xEF\xBB\xBF", 'U+2028 line separator' => "\xE2\x80\xA8",
              'U+0085 next line' => "\xC2\x85", 'U+3000 ideographic space' => "\xE3\x80\x80", 'U+00AD soft hyphen' => "\xC2\xAD"] as $what => $ch) {
        check('a value ending in ' . $what . ' keeps it: another value than the plain one',
            Logic::lookupKey('A1' . $ch, true, null) !== Logic::lookupKey('A1', true, null) && Logic::lookupTrim($ch . 'A1' . $ch) === $ch . 'A1' . $ch);
    }
    check('letter case folds A to Z only: É and é, K and the Kelvin sign, I and dotted I stay apart',
        Logic::lookupKey("\xC3\x89", true, null) !== Logic::lookupKey("\xC3\xA9", true, null)
        && Logic::lookupKey("\xE2\x84\xAA", true, null) !== Logic::lookupKey('k', true, null)
        && Logic::lookupKey("\xC4\xB0", true, null) !== Logic::lookupKey('i', true, null)
        && Logic::lookupKey('ABC', true, null) === Logic::lookupKey('abc', true, null)
        && Logic::lookupKey('ABC', false, null) !== Logic::lookupKey('abc', false, null));
    $same = function (array $vs, $mark) {
        $k = Logic::lookupKey($vs[0], true, $mark);
        foreach ($vs as $v) if (Logic::lookupKey($v, true, $mark) !== $k) return false;
        return true;
    };
    check('numbers: 7, 7.0, 007, +7, 7e0, 0.7e1, " 7 " and 7 with a no-break space are one number',
        $same(['7', '7.0', '007', '+7', '7e0', '0.7e1', ' 7 ', "7\xC2\xA0"], 'point'));
    check('numbers: -0, 0, 0.0, 0e5 and +0 are one number', $same(['-0', '0', '0.0', '0e5', '+0', '-0.000'], 'point'));
    check('numbers: under a comma mark 1,5 is 1.5; under a point mark it is text',
        Logic::lookupKey('1,5', true, 'comma') === Logic::lookupKey('1.5', true, 'point')
        && Logic::lookupKey('1,5', true, 'point') === '=1,5');
    check('numbers: a full-width 7 and an Arabic-Indic 1 are text, not numbers',
        Logic::lookupKey("\xEF\xBC\x97", true, 'point') === "=\xEF\xBC\x97" && Logic::lookupKey("\xD9\xA1", true, 'point') === "=\xD9\xA1");
    check('numbers: an exponent past nine digits is text, not a billion zeros',
        strlen(Logic::lookupKey('1e9999999999', true, 'point')) < 40);
    check('a number never has the key of a text', Logic::lookupKey('7', true, 'point') !== Logic::lookupKey('7', true, null));
    $codes = UniversalValidator::parseMissingDataCodes("NA, Not applicable\nUNK, Unknown\n-999, Missing");
    check('Missing Data Codes are read trimmed and kept in their letter case',
        $codes === ['NA' => true, 'UNK' => true, '-999' => true] && Logic::isMissingCode(' NA ', $codes) && !Logic::isMissingCode('na', $codes));
    // The keys the index stores: one value, one key, in its project only.
    $sec = str_repeat('ab', 32);
    check('index keys: a value and its trimmed, folded twin share a key; another project does not',
        LookupIndex::keyOf($sec, 7, " A1\xC2\xA0", null) === LookupIndex::keyOf($sec, 7, 'a1', null)
        && LookupIndex::keyOf($sec, 7, 'a1', null) !== LookupIndex::keyOf($sec, 8, 'a1', null)
        && LookupIndex::keyOf($sec, 7, '007', 'point') === LookupIndex::keyOf($sec, 7, '7', 'point')
        && LookupIndex::keyOf($sec, 7, '007', null) !== LookupIndex::keyOf($sec, 7, '7', null));
    check('index keys: a value of 65,535 bytes keys in 32 hex characters', strlen(LookupIndex::keyOf($sec, 7, str_repeat('x', 65535), null)) === 32);

    // Timing ratios, not wall-clock limits: a value of 400,000 characters of
    // space around a word costs about what 1,000 short values cost.
    $best = function (callable $f) { $b = INF; for ($r = 0; $r < 3; $r++) { $t = microtime(true); $f(); $b = min($b, microtime(true) - $t); } return $b; };
    $long = str_repeat(" \t\xC2\xA0", 100000) . 'A1' . str_repeat("\xC2\xA0 ", 100000);
    $tl = $best(function () use ($long) { Logic::lookupKey($long, true, 'point'); });
    $ts = $best(function () { for ($i = 0; $i < 1000; $i++) Logic::lookupKey('  A1  ', true, 'point'); });
    check('a key of 400,000 characters of space around a word costs no more than 40 times 1,000 short keys (' . round($tl * 1000, 2) . ' ms against ' . round($ts * 1000, 2) . ' ms)',
        $tl <= 40 * $ts + 0.002);
    $digits = '0.' . str_repeat('0', 100000) . '1';
    $td = $best(function () use ($digits) { Logic::lookupKey($digits, true, 'point'); });
    check('a number of 100,000 digits keys in linear time (' . round($td * 1000, 2) . ' ms against ' . round($ts * 1000, 2) . ' ms)', $td <= 40 * $ts + 0.01);

    // ============================================================================
    // 3. The browser's twin: tests/lookup_edge_fixture.json
    // ============================================================================
    // Hostile values the page can send (valid UTF-8 only: the browser sends
    // nothing else), with the key each fold and mark gives on the server.
    // tests/lookup_edge_js.cjs holds QRID_lookupKey and QRID_lookupTrim to
    // the same file; --write-fixture writes it again from this generator.
    $FX = __DIR__ . '/lookup_edge_fixture.json';
    mt_srand(4207);
    $corpus = [];
    $utf8 = array_values(array_filter($atoms, function ($a) { return preg_match('//u', $a) === 1; }));
    while (count($corpus) < 600) {
        $s = '';
        $k = mt_rand(1, 8);
        for ($i = 0; $i < $k; $i++) $s .= $utf8[mt_rand(0, count($utf8) - 1)];
        $corpus[$s] = true;
    }
    foreach (['0.' . str_repeat('0', 300) . '1', '1e' . str_repeat('9', 12), str_repeat("\xC2\xA0 ", 300) . 'x', '1' . str_repeat('0', 400) . '.000',
              '.5', '5.', '+.5', '-.', '1e', 'e5', '1e+5', '1E-5', '1.2.3', '1,2,3', '1,5e3', ' 1,50 ', '0x10', 'Infinity', 'NaN', '1_000'] as $s) $corpus[$s] = true;
    $rows = [];
    foreach (array_keys($corpus) as $s) {
        $s = (string) $s;
        $rows[] = ['in' => $s, 'trim' => Logic::lookupTrim($s), 'keys' => [Logic::lookupKey($s, true, null), Logic::lookupKey($s, false, null),
            Logic::lookupKey($s, true, 'point'), Logic::lookupKey($s, false, 'comma')]];
    }
    if ($WRITE) {
        $doc = ['spec' => 'Hostile values for the lookup key twins (Logic::lookupKey and QRID_lookupKey), written by '
            . 'php tests/lookup_edge_php.php --write-fixture. keys: [fold, text], [exact, text], [fold, point], [exact, comma].', 'values' => $rows];
        file_put_contents($FX, json_encode($doc, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
        echo "wrote $FX (" . count($rows) . " values)\n";
    }
    $fx = is_file($FX) ? json_decode(file_get_contents($FX), true) : null;
    $mis = [];
    foreach ((is_array($fx) && isset($fx['values'])) ? $fx['values'] : [] as $row) {
        $s = $row['in'];
        $got = ['trim' => Logic::lookupTrim($s), 'keys' => [Logic::lookupKey($s, true, null), Logic::lookupKey($s, false, null),
            Logic::lookupKey($s, true, 'point'), Logic::lookupKey($s, false, 'comma')]];
        if ($got['trim'] !== $row['trim'] || $got['keys'] !== $row['keys']) $mis[] = json_encode($s);
    }
    check('the fixture of ' . (is_array($fx) ? count($fx['values']) : 0) . ' hostile values gives the server\'s keys (' . implode(', ', array_slice($mis, 0, 3)) . ')',
        is_array($fx) && count($fx['values']) >= 600 && !$mis);

    // ============================================================================
    // 4. The live lookups against an oracle: seeded random walks
    // ============================================================================
    // A project of records in two Data Access Groups and in none, with hostile
    // values (letter case, space and no-break space around a value, numbers
    // written several ways, Missing Data Codes, invisible characters, long
    // values). After every step of a walk (saves, new records, deletes,
    // renames, moves between groups) a few lookups are asked of the live
    // endpoints in every way the module can answer them: through the data
    // table, through the value index, through an index that also names stale
    // and padded records, through an index that cannot answer, and without
    // the data table. Each answer must be the oracle's. The oracle below is
    // written from the README contract and reads the records one by one; it
    // shares only Logic::lookupKey with the module, which sections 2 and 3
    // test on their own.
    function uvf($form, $ann = '', $validation = '') {
        return ['field_type' => 'text', 'form_name' => $form, 'field_annotation' => $ann,
                'text_validation_type_or_show_slider_number' => $validation, 'identifier' => '',
                'select_choices_or_calculations' => ''];
    }
    \REDCap::$groups = [11 => 'site_a', 12 => 'site_b'];
    \REDCap::$events = [351 => 'enrolment_arm_1'];
    \REDCap::$rights = ['nurse' => ['forms' => ['reg' => '1', 'look' => '1']],
                        'alice' => ['forms' => ['reg' => '1', 'look' => '1'], 'group_id' => 11]];
    \Project::$codes = "NA, Not applicable\nUNK, Unknown\n-999, Missing";
    $CODES = ['NA' => true, 'UNK' => true, '-999' => true];
    \REDCap::$dictionary = [
        'record_id' => uvf('reg'),
        'site' => uvf('reg'),
        'ua' => uvf('reg', '@UVUNIQUE'),
        'ub' => uvf('reg', '@UVUNIQUE={"with":["site"],"scope":"dag"}'),
        'uc' => uvf('reg', '@UVUNIQUE={"max":3}'),
        'ud' => uvf('reg', '@UVUNIQUE={"max":2,"with":["site"]}'),
        'ue' => uvf('reg', '@UVUNIQUE={"caseSensitive":true}'),
        'uf' => uvf('reg', '@UVUNIQUE={"also":["ua"]}'),
        'un' => uvf('reg', '@UVUNIQUE', 'integer'),
        'um' => uvf('reg', '@UVUNIQUE={"max":2,"scope":"dag"}'),
        'xa' => uvf('look', '@UVEXISTS=[ua]'),
        'xr' => uvf('look', '@UVEXISTS=RECORD'),
        'xd' => uvf('look', '@UVEXISTS={"in":"[ua]","scope":"dag"}'),
        'xn' => uvf('look', '@UVEXISTS=[un]'),
    ];
    $URULE = [
        'ua' => ['with' => [], 'scope' => 'project', 'max' => 1, 'cs' => false, 'also' => []],
        'ub' => ['with' => ['site'], 'scope' => 'dag', 'max' => 1, 'cs' => false, 'also' => []],
        'uc' => ['with' => [], 'scope' => 'project', 'max' => 3, 'cs' => false, 'also' => []],
        'ud' => ['with' => ['site'], 'scope' => 'project', 'max' => 2, 'cs' => false, 'also' => []],
        'ue' => ['with' => [], 'scope' => 'project', 'max' => 1, 'cs' => true, 'also' => []],
        'uf' => ['with' => [], 'scope' => 'project', 'max' => 1, 'cs' => false, 'also' => ['ua']],
        'un' => ['with' => [], 'scope' => 'project', 'max' => 1, 'cs' => false, 'also' => []],
        'um' => ['with' => [], 'scope' => 'dag', 'max' => 2, 'cs' => false, 'also' => []],
    ];
    $XRULE = ['xa' => ['in' => 'ua', 'scope' => 'project'], 'xr' => ['in' => 'record', 'scope' => 'project'],
              'xd' => ['in' => 'ua', 'scope' => 'dag'], 'xn' => ['in' => 'un', 'scope' => 'project']];
    $MARK = ['un' => 'point'];
    $DB = [];   // record => ['group' => 11|12|0, 'vals' => [field => value]]

    $toData = function () use (&$DB) {
        $data = [];
        foreach ($DB as $rec => $r) {
            $data[(string) $rec] = [351 => ['record_id' => (string) $rec] + $r['vals']
                + ['redcap_data_access_group' => $r['group'] ? \REDCap::$groups[$r['group']] : '']];
        }
        \REDCap::$data = $data;
    };
    $mod = function ($mode, array $stale) {
        $GLOBALS['__NO_TABLE'] = ($mode === 'no table');
        $m = new UniversalValidator();
        $m->projectSettings = ['log-values' => 'raw'];
        $m->projectIdReturn = 149;
        if ($mode !== 'table' && $mode !== 'no table') {
            $f = uv_use_fake_index($m);
            if ($mode === 'stale index') { $f->pad = 3; $f->extra = $stale; }
            if ($mode === 'null index') $f->mode = 'null';
            if ($mode === 'strangers') $f->mode = 'strangers';
        }
        return $m;
    };
    // $export: what REDCap::getData hands a person who is in a group. It is
    // not documented, so every answer must be right whichever it is: their
    // group's records or all of them, with the group column or without.
    $EXPORTS = ['own' => [true, false], 'own, no column' => [true, true], 'all' => [false, false], 'all, no column' => [false, true]];
    $askOf = function ($m, $kind, $field, array $values, $record, $user, $new, $export = 'own') use ($EXPORTS) {
        $GLOBALS['__TEST_USER'] = $user;
        $group = $user === 'alice' ? 11 : null;
        \REDCap::$confineTo = $EXPORTS[$export][0] ? $group : null;
        \REDCap::$noColumn = $group !== null && $EXPORTS[$export][1];
        $payload = ['field' => $field, 'values' => $values] + ($new ? ['newRecord' => true] : []);
        $r = $m->redcap_module_ajax($kind === 'u' ? 'unique-check' : 'exists-check', $payload, 149, $record,
            $kind === 'u' ? 'reg' : 'look', 351, 1, null, null, null, '', '', $user, $group);
        \REDCap::$confineTo = null;
        \REDCap::$noColumn = false;
        return $r;
    };
    $keyOf = function ($v, $fold, $f) use ($MARK) { return Logic::lookupKey($v, $fold, isset($MARK[$f]) ? $MARK[$f] : null); };
    $groupOf = function ($rec) use (&$DB) { return isset($DB[$rec]) ? $DB[$rec]['group'] : null; };

    // The oracle of unique-check: the other records that hold the value.
    $truthU = function ($field, array $values, $record, $new, $userGroup) use (&$DB, $URULE, $CODES, $keyOf) {
        $r = $URULE[$field];
        $typed = isset($values[$field]) ? $values[$field] : '';
        if (Logic::isMissingCode($typed, $CODES)) return ['used' => false, 'holders' => []];
        $t = Logic::lookupTrim($typed);
        if ($t === '') return ['used' => false, 'holders' => []];
        $fold = !$r['cs'];
        $exclude = $new ? null : (string) $record;
        $cur = null;
        if ($r['scope'] === 'dag') $cur = ($exclude !== null && isset($DB[$exclude])) ? $DB[$exclude]['group'] : (int) $userGroup;
        $holders = [];
        foreach ($DB as $rec => $row) {
            $rec = (string) $rec;
            if ($rec === $exclude) continue;
            if ($cur !== null && $row['group'] !== $cur) continue;
            foreach ($r['with'] as $w) {
                $tv = Logic::lookupTrim(isset($values[$w]) ? $values[$w] : '');
                $rv = Logic::lookupTrim(isset($row['vals'][$w]) ? $row['vals'][$w] : '');
                if ($tv === $rv) continue;
                if ($tv === '' || $rv === '' || $keyOf($rv, $fold, $w) !== $keyOf($tv, $fold, $w)) continue 2;
            }
            foreach (array_merge([$field], $r['also']) as $s) {
                $rv = Logic::lookupTrim(isset($row['vals'][$s]) ? $row['vals'][$s] : '');
                if ($rv === '' || isset($CODES[$rv])) continue;
                if ($keyOf($rv, $fold, $s) === $keyOf($t, $fold, $s)) { $holders[] = $rec; break; }
            }
        }
        return ['used' => count($holders) >= $r['max'], 'holders' => $holders];
    };
    // The oracle of exists-check: the records where the rule looks that hold it.
    $truthX = function ($field, $typed, $record, $new, $userGroup) use (&$DB, $XRULE, $CODES, $keyOf) {
        $r = $XRULE[$field];
        $t = Logic::lookupTrim($typed);
        if ($t === '' || isset($CODES[$t])) return null;
        $dag = null;
        // A page drawn for a new record is about no saved one, also when somebody took its id since.
        if ($r['scope'] === 'dag') $dag = (!$new && (string) $record !== '' && isset($DB[(string) $record])) ? $DB[(string) $record]['group'] : (int) $userGroup;
        $holders = [];
        foreach ($DB as $rec => $row) {
            $rec = (string) $rec;
            if ($dag !== null && $row['group'] !== $dag) continue;
            if ($r['in'] === 'record') {
                if (!$new && $rec === (string) $record) continue;
                if ($keyOf($rec, true, 'record_id') === $keyOf($t, true, 'record_id')) $holders[] = $rec;
                continue;
            }
            $rv = Logic::lookupTrim(isset($row['vals'][$r['in']]) ? $row['vals'][$r['in']] : '');
            if ($rv === '' || isset($CODES[$rv])) continue;
            if ($keyOf($rv, true, $r['in']) === $keyOf($t, true, $r['in'])) $holders[] = $rec;
        }
        return $holders;
    };

    // Hostile values: letter case, space and no-break space around a value,
    // numbers written several ways, codes, invisible characters, long text.
    $POOL = ['A1', 'a1', 'B-2', 'b-2', '007', '7', '7.0', '+7', '0.7e1', '-0', '0', 'x y', "\xC3\x9Cn\xC3\xAF", "\xC3\xBCN\xC3\x8F",
             "\xE6\x97\xA5\xE6\x9C\xAC", "\xF0\x9F\x98\x80x", 'NA', 'na', 'UNK', '-999', "A1\xC2\xA0", " a1 ", "\tA1\n", "A1\xE2\x80\x8B",
             "\xEF\xBB\xBFA1", '1e3', '1000', 'S1', 's1', 'S2', "S1\x00", "\x0BS1", str_repeat('L', 1024), str_repeat('l', 1023) . 'L',
             str_repeat("\xC3\xA9", 512), str_repeat("\xF0\x9F\x98\x80", 256)];
    $SITES = ['1', '2', '01', ' 1', 'one', 'ONE', '', 'NA'];
    $IDS = ['1', '2', '3', '10', '11', '007', 'A-1', 'B-7', 'q9', "r\xC3\xA9", 'Z-12', 'k3', 'm4', 'n5', 'p6', 'x8', 'y9', '20', '21', '22'];
    $vary = function ($v) {
        switch (mt_rand(0, 7)) {
            case 0: return strtoupper($v);
            case 1: return strtolower($v);
            case 2: return ' ' . $v . "\t";
            case 3: return "\xC2\xA0" . $v;
            case 4: return preg_match('/^\d+$/', $v) ? '0' . $v : $v;
            default: return $v;
        }
    };
    $pick = function (array $a) { return $a[mt_rand(0, count($a) - 1)]; };
    $UF = array_keys($URULE);
    $XF = array_keys($XRULE);

    $problems = [];
    $tally = [];
    $walk = function ($seed, $steps) use ($EXPORTS, &$refusals, &$DB, &$problems, &$tally, $toData, $mod, $askOf, $truthU, $truthX, $POOL, $SITES, $IDS,
                                          $vary, $pick, $UF, $XF, $URULE, $groupOf) {
        mt_srand($seed);
        $DB = [];
        foreach (array_slice($IDS, 0, 6) as $id) $DB[$id] = ['group' => [0, 11, 12][mt_rand(0, 2)], 'vals' => []];
        $note = function ($what) use (&$problems, $seed, &$step) {
            if (count($problems) < 25) $problems[] = 'seed ' . $seed . ' step ' . $step . ': ' . $what;
        };
        for ($step = 1; $step <= $steps; $step++) {
            // One change to the records.
            $recs = array_map('strval', array_keys($DB));
            $op = mt_rand(0, 99);
            if (!$recs || $op < 12) {
                $free = array_values(array_diff($IDS, $recs));
                if ($free) {
                    $id = $pick($free);
                    $DB[$id] = ['group' => [0, 11, 12][mt_rand(0, 2)], 'vals' => []];
                    for ($i = mt_rand(0, 3); $i > 0; $i--) $DB[$id]['vals'][$pick($UF)] = $pick($POOL);
                }
            } elseif ($op < 20) {
                unset($DB[$pick($recs)]);
            } elseif ($op < 26) {
                $free = array_values(array_diff($IDS, $recs));
                if ($free) {
                    $old = $pick($recs);
                    $DB[$pick($free)] = $DB[$old];
                    unset($DB[$old]);
                }
            } elseif ($op < 34) {
                $DB[$pick($recs)]['group'] = [0, 11, 12][mt_rand(0, 2)];
            } elseif ($op < 42) {
                unset($DB[$pick($recs)]['vals'][$pick(array_merge($UF, ['site']))]);
            } elseif ($op < 70) {
                // A value another record holds, written another way.
                $from = $DB[$pick($recs)]['vals'];
                $f = $pick($UF);
                $v = isset($from[$f]) ? $from[$f] : $pick($POOL);
                $DB[$pick($recs)]['vals'][mt_rand(0, 3) ? $f : $pick($UF)] = $vary($v);
            } else {
                $rec = $pick($recs);
                if (mt_rand(0, 2) === 0) $DB[$rec]['vals']['site'] = $pick($SITES);
                else $DB[$rec]['vals'][$pick($UF)] = $vary($pick($POOL));
            }
            foreach ($DB as $id => $r) $DB[$id]['vals'] = array_filter($r['vals'], function ($v) { return $v !== ''; });
            $toData();
            $recs = array_map('strval', array_keys($DB));

            // A few lookups, each asked in every way the module can answer it.
            for ($p = 0; $p < 3; $p++) {
                $kind = mt_rand(0, 9) < 7 ? 'u' : 'x';
                $user = mt_rand(0, 9) < 7 ? 'nurse' : 'alice';
                $mine = array_values(array_filter($recs, function ($r) use (&$DB, $user) { return $user === 'nurse' || $DB[$r]['group'] === 11; }));
                $new = !$mine || mt_rand(0, 9) < 3;
                $record = $new ? ($recs && mt_rand(0, 4) === 0 ? $pick($recs) : 'new-' . mt_rand(1, 99)) : $pick($mine);
                if ($user === 'alice' && !$new && $groupOf($record) !== 11) continue;
                // A page drawn as new whose id a person of another group took:
                // for alice it is a new record, whatever is saved under the id.
                $asked = $record;
                if ($user === 'alice' && $new && isset($DB[$record]) && $DB[$record]['group'] !== 11) $record = 'new-' . mt_rand(100, 199);
                $field = $kind === 'u' ? $pick($UF) : $pick($XF);
                $src = $kind === 'u' ? $field : ['xa' => 'ua', 'xd' => 'ua', 'xn' => 'un', 'xr' => null][$field];
                $holderVals = [];
                foreach ($DB as $id => $r) {
                    if ($src === null) $holderVals[] = (string) $id;
                    elseif (isset($r['vals'][$src])) $holderVals[] = $r['vals'][$src];
                }
                $typed = ($holderVals && mt_rand(0, 9) < 7) ? $vary($pick($holderVals)) : $pick($POOL);
                if (strlen($typed) > 1024) $typed = substr($typed, 0, 1024);
                $values = [$field => $typed];
                if ($kind === 'u' && $URULE[$field]['with']) {
                    $own = (!$new && isset($DB[$record]['vals']['site'])) ? $DB[$record]['vals']['site'] : '';
                    $values['site'] = mt_rand(0, 2) ? $own : $pick($SITES);
                }
                $ug = $user === 'alice' ? 11 : 0;
                $truth = $kind === 'u' ? $truthU($field, $values, $record, $new, $ug) : $truthX($field, $typed, $record, $new, $ug);
                $stale = [];
                foreach ($recs as $r) if (mt_rand(0, 4) === 0) $stale[] = $r;
                $stale[] = 'ghost-' . mt_rand(1, 9);
                $modes = ['table', 'index', 'stale index', 'null index', 'no table'];
                if ($kind === 'u' && $URULE[$field]['max'] > 1) $modes[] = 'strangers';
                $runs = [];
                foreach ($modes as $mode) {
                    foreach ($user === 'alice' ? array_keys($EXPORTS) : ['own'] as $export) $runs[] = [$mode, $export];
                }
                foreach ($runs as list($mode, $export)) {
                    $got = $askOf($mod($mode, $stale), $kind, $field, $values, $asked, $user, $new, $export);
                    $GLOBALS['__NO_TABLE'] = false;
                    $say = $kind . ' ' . $field . ' ' . json_encode($values) . ' record ' . json_encode($asked) . ($new ? ' (new)' : '')
                        . ' by ' . $user . ' [' . $mode . ($user === 'alice' ? '; export ' . $export : '') . ']: got ' . json_encode($got);
                    // Neither the table nor the export says which group the
                    // saved record is in: alice is refused, and told that.
                    if ($user === 'alice' && !$new && $mode === 'no table' && $EXPORTS[$export][1] && $truth !== null) {
                        $refusals++;
                        if (strpos((string) ($got['why'] ?? ''), 'the Data Access Group of this record could not be read') !== 0
                                || isset($got['used']) || ($got['state'] ?? 'unknown') !== 'unknown') {
                            $note($say . ', want a refusal that says the group could not be read');
                        }
                        continue;
                    }
                    if ($kind === 'u') {
                        $word = !is_array($got) ? 'none' : (isset($got['error']) ? 'error' : (!empty($got['unknown']) ? 'unknown'
                            : (array_key_exists('used', $got) ? ($got['used'] ? 'used' : 'free') : 'none')));
                        $want = $truth['used'] ? 'used' : 'free';
                        $tally[$mode][$word] = (isset($tally[$mode][$word]) ? $tally[$mode][$word] : 0) + 1;
                        // Without the data table no count can be made, but a
                        // blank or a Missing Data Code is free before any
                        // read. And a person in a group cannot be told about
                        // the records of other groups that REDCap keeps from
                        // their reads (UNQ-2): could not check.
                        if ($mode === 'no table') {
                            $t = Logic::lookupTrim(isset($values[$field]) ? $values[$field] : '');
                            $quiet = $t === '' || Logic::isMissingCode($values[$field], $GLOBALS['CODES']);
                            if ($URULE[$field]['max'] > 1 && !$quiet) { if ($word !== 'unknown') $note($say . ', want unknown'); continue; }
                            if ($user === 'alice' && $word === 'unknown') continue;
                        }
                        if ($word !== $want) { $note($say . ', want ' . $want . ' (holders ' . json_encode($truth['holders']) . ')'); continue; }
                        $named = isset($got['record']) ? (string) $got['record'] : null;
                        if ($word === 'free' && $named !== null) $note($say . ', a free answer names a record');
                        if ($URULE[$field]['max'] > 1 && $named !== null) $note($say . ', a count names a record');
                        if ($named !== null && !in_array($named, $truth['holders'], true)) $note($say . ', names a record that does not hold it');
                        if ($named !== null && $user === 'alice' && $groupOf($named) !== 11) $note($say . ', names a record of another group to alice');
                        if ($word === 'used' && $URULE[$field]['max'] === 1 && $user === 'nurse' && $named === null) $note($say . ', no record named to staff');
                    } else {
                        $state = is_array($got) ? (isset($got['error']) ? 'error' : (isset($got['state']) ? $got['state'] : 'none')) : 'none';
                        $tally[$mode][$state] = (isset($tally[$mode][$state]) ? $tally[$mode][$state] : 0) + 1;
                        $want = $truth === null ? 'error' : ($truth ? 'found' : 'not-found');
                        // A person in a group is told "not found" only when the
                        // read shows records of other groups (existsMiss); REDCap
                        // confines alice's reads, so her misses are unknown.
                        // Without the data table, a value saved only in
                        // another group is not visible to her either.
                        $ok = $state === $want || ($user === 'alice' && $want === 'not-found' && $state === 'unknown')
                            || ($user === 'alice' && $mode === 'no table' && $state === 'unknown');
                        if (!$ok) { $note($say . ', want ' . $want . ' (holders ' . json_encode($truth) . ')'); continue; }
                        $named = isset($got['record']) ? (string) $got['record'] : null;
                        if ($named !== null && !in_array($named, (array) $truth, true)) $note($say . ', names a record that does not hold it');
                        if ($named !== null && $user === 'alice' && $groupOf($named) !== 11) $note($say . ', names a record of another group to alice');
                        if ($named !== null && $field === 'xr') $note($say . ', a record-ID lookup names the record');
                    }
                }
            }
        }
    };
    $W0 = microtime(true);
    $refusals = 0;
    for ($s = 0; $s < $SEEDS; $s++) $walk(9100 + $s, $STEPS);
    check('the walk: ' . $SEEDS . ' seeds of ' . $STEPS . ' steps, every live answer in every mode is the oracle\'s ('
        . count($problems) . ' problems; ' . json_encode($tally) . ")\n  " . implode("\n  ", $problems), !$problems);
    $answered = 0;
    foreach (['table', 'index', 'stale index', 'null index'] as $mode) {
        foreach (['used', 'free', 'found', 'not-found'] as $w) $answered += isset($tally[$mode][$w]) ? $tally[$mode][$w] : 0;
    }
    check('the walk asked enough: at least 300 settled answers a seed in the four modes with the data table (' . $answered . ')',
        $answered >= 300 * $SEEDS * min(1, $STEPS / 120));
    check('the walk met records whose group nothing tells (' . $refusals . ')', $refusals > 0);
    foreach (['used', 'free', 'found', 'not-found'] as $w) {
        check('the walk reached "' . $w . '" answers through the index', !empty($tally['index'][$w]));
    }
    fwrite(STDOUT, '  walk: ' . round(microtime(true) - $W0, 1) . " s\n");

    // ============================================================================
    // 5. The endpoints' limits, "max" at its edges, and what a count reads
    // ============================================================================
    \REDCap::$dictionary['ul'] = uvf('reg', '@UVUNIQUE={"max":501}');
    \REDCap::$dictionary['uk'] = uvf('reg', '@UVUNIQUE={"max":500}');
    $u = function ($field, array $values, $record = '9', $new = false, $mode = 'table') use ($mod, $askOf) {
        return $askOf($mod($mode, []), 'u', $field, $values, $record, 'nurse', $new);
    };
    $x = function ($field, array $values, $record = '9', $mode = 'table') use ($mod, $askOf) {
        return $askOf($mod($mode, []), 'x', $field, $values, $record, 'nurse', false);
    };
    foreach (['table', 'index'] as $mode) {
        $DB = [];
        foreach (['1', '2', '3'] as $id) $DB[$id] = ['group' => 0, 'vals' => ['ua' => 'S', 'uc' => 'S', 'uk' => 'S', 'ul' => 'S']];
        $toData();
        // 65,535 bytes is the longest value, what REDCap saves in a field,
        // counted in bytes, not characters. It was 1,024 (UNIQUE-6).
        $top = UniversalValidator::LOOKUP_VALUE_MAX;
        foreach ([str_repeat('a', 1025), str_repeat('a', $top), str_repeat("\xC3\xA9", 32767) . 'a', str_repeat("\xE6\x97\xA5", 21845),
                  str_repeat("\xF0\x9F\x98\x80", 16383) . 'abc', str_repeat(' ', $top)] as $v) {
            $r1 = $u('ua', ['ua' => $v], '9', false, $mode);
            $r2 = $x('xa', ['xa' => $v], '9', $mode);
            $blank = trim($v) === '';
            check("[$mode] a value of " . strlen($v) . ' bytes (' . mb_strlen($v, 'UTF-8') . ' characters) is looked up (got ' . json_encode([$r1, $r2]) . ')',
                ($r1['used'] ?? null) === false && ($blank ? $r2 === ['error' => 'nothing to look up'] : ($r2['state'] ?? null) === 'not-found'));
        }
        $why = UniversalValidator::TOO_LONG_WHY;
        foreach ([str_repeat('a', $top + 1), str_repeat("\xC3\xA9", 32768), str_repeat("\xF0\x9F\x98\x80", 16384), str_repeat(' ', $top + 1)] as $v) {
            $r1 = $u('ua', ['ua' => $v], '9', false, $mode);
            $r2 = $x('xa', ['xa' => $v], '9', $mode);
            check("[$mode] a value of " . strlen($v) . ' bytes is refused as too long, whatever its characters, and the person is told why (got ' . json_encode([$r1, $r2]) . ')',
                $r1 === ['error' => 'value too long', 'why' => $why] && ($r2['state'] ?? null) === 'unknown' && ($r2['why'] ?? null) === $why);
        }
        $r = $u('ud', ['ud' => 'S', 'site' => str_repeat('s', $top + 1)], '9', false, $mode);
        check("[$mode] a \"with\" value over that is refused as well (got " . json_encode($r) . ')', $r === ['error' => 'value too long', 'why' => $why]);
        $much = ['ua' => 'S'];
        for ($i = 1; $i <= 7; $i++) $much['f' . $i] = str_repeat('x', $top);
        $r = [$u('ua', $much, '9', false, $mode), $u('ua', $much + ['f8' => 'x'], '9', false, $mode)];
        check("[$mode] a lookup with seven of them is answered, and one with nine values is not (got " . json_encode($r) . ')',
            ($r[0]['used'] ?? null) === true && $r[1] === ['error' => 'too many values']);
        $eight = ['ua' => 'S'];
        for ($i = 1; $i <= 7; $i++) $eight['f' . $i] = 'x';
        $r = $u('ua', $eight, '9', false, $mode);
        check("[$mode] eight values are answered (got " . json_encode($r) . ')', ($r['used'] ?? null) === true);
        $r = $u('ua', $eight + ['f8' => 'x'], '9', false, $mode);
        $r2 = $x('xa', ['xa' => 'S'] + array_slice($eight, 1) + ['f8' => 'x'], '9', $mode);
        check("[$mode] nine are refused (got " . json_encode([$r, $r2]) . ')', $r === ['error' => 'too many values'] && $r2 === ['error' => 'too many values']);
        $r = [$u('ua', ['ua' => ['S']], '9', false, $mode), $u('ua', [0 => 'S'], '9', false, $mode), $u('ua', ['ua' => true], '9', false, $mode)];
        check("[$mode] a value that is an array, a value under a number, and true are no value: free (got " . json_encode($r) . ')',
            ($r[0]['used'] ?? null) === false && ($r[1]['used'] ?? null) === false && ($r[2]['used'] ?? null) === false);
        $DB['5'] = ['group' => 0, 'vals' => ['un' => '7']];
        $toData();
        $r = [$u('un', ['un' => 7], '9', false, $mode), $u('un', ['un' => 7.0], '9', false, $mode), $u('un', ['un' => '0007.000'], '9', false, $mode)];
        check("[$mode] a number sent as a JSON number, as 7.0, or as 0007.000 finds a saved 7 in a number field (got " . json_encode($r) . ')',
            ($r[0]['used'] ?? null) === true && ($r[1]['used'] ?? null) === true && ($r[2]['used'] ?? null) === true);
        // A saved value of 1024 bytes and more is found by its key.
        $long = str_repeat('Q', 1024);
        $DB['4'] = ['group' => 0, 'vals' => ['ua' => '  ' . $long . "\xC2\xA0"]];
        $DB['6'] = ['group' => 0, 'vals' => ['ue' => str_repeat('W', 4000)]];
        $toData();
        $r = $u('ua', ['ua' => strtolower($long)], '9', false, $mode);
        check("[$mode] a saved value of 1024 bytes with space around it is found by the same 1024 bytes in another letter case (got " . json_encode($r) . ')',
            ($r['used'] ?? null) === true && ($r['record'] ?? null) === '4');
        $r = $u('ue', ['ue' => str_repeat('W', 1024)], '9', false, $mode);
        check("[$mode] a saved value of 4000 bytes is not the lookup of its first 1024 (got " . json_encode($r) . ')', ($r['used'] ?? null) === false);

        // "max" at its edges: three records hold S, the limit of uc is 3.
        $r = [$u('uc', ['uc' => 'S'], '9', false, $mode), $u('uc', ['uc' => 's '], '1', false, $mode), $u('uc', ['uc' => 'S'], '1', true, $mode)];
        check("[$mode] max 3: three others fill it; a holder sees two others; a holder's id on a new record counts it again (got " . json_encode($r) . ')',
            ($r[0]['used'] ?? null) === true && ($r[1]['used'] ?? null) === false && ($r[2]['used'] ?? null) === true);
        $DB['3']['vals']['uc'] = 'NA';
        $DB['2']['vals']['uc'] = "s\xC2\xA0";
        $toData();
        $r = $u('uc', ['uc' => 'S'], '9', false, $mode);
        check("[$mode] max 3: a Missing Data Code saved in its place leaves room (got " . json_encode($r) . ')', ($r['used'] ?? null) === false);
        $r = $u('uc', ['uc' => 'NA'], '9', false, $mode);
        check("[$mode] max 3: a Missing Data Code looked up is free (got " . json_encode($r) . ')', ($r['used'] ?? null) === false);
        // "na" is no code (codes keep their letter case), but its key is the
        // key of the code NA. Records whose only match is a saved code are
        // turned down before getData reads them (candidateAccept).
        foreach (['c1', 'c2', 'c3', 'c4'] as $id) $DB[$id] = ['group' => 0, 'vals' => ['uc' => 'NA']];
        $DB['c5'] = ['group' => 0, 'vals' => ['uc' => 'na']];
        $toData();
        \REDCap::$recordReads = [];
        $r = $u('uc', ['uc' => 'na'], '9', false, $mode);
        $read = array_values(array_unique(array_merge([], ...array_map('array_values', \REDCap::$recordReads ?: [[]]))));
        check("[$mode] max 3: \"na\" beside four saved codes NA and one \"na\" is free, and no record holding only the code is read (got "
            . json_encode($r) . ', read ' . json_encode($read) . ')',
            ($r['used'] ?? null) === false && !array_intersect(['c1', 'c2', 'c3', 'c4'], $read));
        foreach (['c1', 'c2', 'c3', 'c4', 'c5'] as $id) unset($DB[$id]);
        $toData();
        $r = [$u('uk', ['uk' => 'S'], '9', false, $mode), $u('ul', ['ul' => 'S'], '9', false, $mode)];
        check("[$mode] max 500 is counted live, max 501 is left to the scan with the reason (got " . json_encode($r) . ')',
            ($r[0]['used'] ?? null) === false && ($r[1]['unknown'] ?? null) === true
            && ($r[1]['why'] ?? null) === 'this limit is higher than the module counts while you type; the Validation scan checks it');
    }

    // LKE-5: "with" naming the record ID field could never find a duplicate,
    // since no two records share an ID, and the rule said nothing of it.
    \REDCap::$dictionary['uw'] = uvf('reg', '@UVUNIQUE={"with":["record_id"]}');
    $rw = null;
    foreach ((function () { return $this->getRules(149); })->call($mod('table', [])) as $rr) {
        if (in_array('uw', isset($rr['fields']) ? $rr['fields'] : [], true)) $rw = $rr;
    }
    check('LKE-5: a "with" naming the record ID field is a configuration error under the field (got ' . json_encode($rw) . ')',
        is_array($rw) && strpos(isset($rw['configError']) ? $rw['configError'] : '', '"with" must not name the record ID field') !== false);
    unset(\REDCap::$dictionary['uw']);

    // What a count reads: about max records however many hold the value.
    $DB = [];
    for ($i = 1; $i <= 3000; $i++) $DB['h' . $i] = ['group' => 0, 'vals' => ['uc' => ($i % 2 ? 'S' : ' s'), 'ua' => 'S']];
    $toData();
    $reads = [];
    foreach (['index', 'table'] as $mode) {
        \REDCap::$recordReads = [];
        $r = $u('uc', ['uc' => 'S'], '9', false, $mode);
        $reads[$mode] = array_sum(array_map('count', \REDCap::$recordReads));
        check("[$mode] a count of max 3 among 3,000 holders is used (got " . json_encode($r) . ')', ($r['used'] ?? null) === true);
    }
    check('through the index, a count of max 3 among 3,000 holders reads at most max + ' . 16 . ' records (' . json_encode($reads) . ')',
        $reads['index'] <= 3 + 16 + 1);
    \REDCap::$recordReads = [];
    $r = $x('xa', ['xa' => 's'], '9', 'index');
    $xr = array_map('count', \REDCap::$recordReads);
    check('through the index, a lookup among 3,000 holders makes one read of one chunk of 200 records (EXI-9) (' . json_encode($xr)
        . ', got ' . json_encode($r) . ')', ($r['state'] ?? null) === 'found' && $xr === [200]);

    $toc = round(microtime(true) - $T0, 1);
    echo "lookup_edge_php: $n checks, $fail failure(s) in {$toc} s\n";
    exit($fail ? 1 : 0);
}
