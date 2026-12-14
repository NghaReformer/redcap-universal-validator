<?php
/**
 * hook_php.php — server-side audit (redcap_save_record) regression tests.
 *
 * The check-character engine and parsers have parity tests; the REDCap glue that
 * actually drives the audit did NOT, which is how a live gap (an import that
 * produced no audit log) went unnoticed. This test mocks the External Modules
 * framework and the REDCap class so the whole redcap_save_record path — rule
 * loading from both channels, value reading, validation, and logging — can be
 * exercised without a REDCap runtime.
 *
 * The mocks are deliberately strict about project context: getSubSettings and
 * getProjectSetting return NOTHING unless a resolvable project id reaches them
 * (explicit argument, or getProjectId()). That models production import/API
 * contexts, where getProjectId() is null — the module MUST thread the hook's
 * project_id explicitly or these tests fail (SEC-002).
 *
 * Run:  php tests/hook_php.php
 */

namespace ExternalModules {
    if (PHP_SAPI !== 'cli') {
        // A test or a tool, never a page: answer a web request with 404 and stop.
        http_response_code(404);
        exit;
    }

    // Minimal stand-in for the framework base class. Test scripts set the public
    // fixtures; the module calls these methods exactly as in production.
    /** A signed-in user whose design rights decide which configuration errors a page lists (LIVE-4). */
    class TestDesigner {
        private $design;
        public function __construct($design = true) { $this->design = $design; }
        public function hasDesignRights() { return $this->design; }
    }

    class AbstractExternalModule {
        /** The legacy one-request scan (tests/support/scan_facade.php, QUA-3). */
        public function scanProject(...$a) { return \INSPIRE\UniversalValidator\scan_project($this, ...$a); }
        public $logCalls = [];
        public $subSettings = [];
        public $projectSettings = [];
        public $systemSettings = [];
        public $projectIdReturn = null;      // what getProjectId() returns (null models import/API)
        public $settingReads = [];           // records [method, key, pid] for threading assertions
        /** Project setting keys whose read throws, as a settings table that cannot be read does. */
        public $settingThrows = [];
        public function getSubSettings($key, $pid = null) {
            $this->settingReads[] = ['getSubSettings', $key, $pid];
            $effective = ($pid !== null && $pid !== '') ? $pid : $this->projectIdReturn;
            return $effective ? $this->subSettings : [];
        }
        public function getProjectSetting($key, $pid = null) {
            $this->settingReads[] = ['getProjectSetting', $key, $pid];
            if (!empty($this->settingThrows[$key])) throw new \RuntimeException('the settings could not be read');
            $effective = ($pid !== null && $pid !== '') ? $pid : $this->projectIdReturn;
            if (!$effective) return null;
            return isset($this->projectSettings[$key]) ? $this->projectSettings[$key] : null;
        }
        /** key => values the next reads return, one each, before the stored one (another request writing meanwhile). */
        public $systemSettingReads = [];
        public function getSystemSetting($key) {
            if (!empty($this->systemSettingReads[$key])) return array_shift($this->systemSettingReads[$key]);
            return isset($this->systemSettings[$key]) ? $this->systemSettings[$key] : null;
        }
        /** key => value another request writes just after this one, so its own write is lost. */
        public $systemSettingRace = [];
        public function setSystemSetting($key, $value) {
            $this->systemSettings[$key] = array_key_exists($key, $this->systemSettingRace) ? $this->systemSettingRace[$key] : $value;
        }
        public function getProjectId() { return $this->projectIdReturn; }
        public function getUrl($p) { return '/x/' . $p; }
        public function log($message, $parameters = []) { $this->logCalls[] = [$message, $parameters]; return count($this->logCalls); }
        /** The signed-in user; null (no user) unless a test sets one (LIVE-4). */
        public $userReturn = null;
        public function getUser() { return $this->userReturn; }

        /**
         * The rate-limit bucket table, and only that.
         *
         * WHY THE STUB GAINED A DATABASE. The sessionless survey throttle used
         * to be a read-modify-write over a system setting, which this stub
         * already modelled as an array - and that is exactly why concurrency
         * defeated it in production while every test here stayed green: a
         * single-process test cannot lose a lost update. It is now one atomic
         * statement against uv_rate_bucket, so the stub has to answer that
         * statement or the throttle silently fails open and the F5 checks below
         * pass over a throttle that never ran.
         *
         * LAST_INSERT_ID(expr) is modelled faithfully - set by the write,
         * returned by the read - because the counter's whole correctness rests
         * on the insert path and the update path both reporting the value they
         * wrote.
         */
        public $rateBuckets = [];            // "pid|bucket" => hits
        public $lastInsertId = 0;
        public $rateStatements = [];         // every statement, for assertions
        /**
         * The two ways the counter can be unreachable, both of which used to
         * pass silently.
         *
         * $queryThrows models the DEFAULT INSTALLATION. uv_rate_bucket shipped
         * inside statementsV2(), which runs only when the durable scan's flag
         * is on, and that flag is off by default and documented to stay off
         * until a pilot - so on the recommended configuration the table did not
         * exist and every increment threw. This stub answering every statement
         * is the reason the suite could not see it: there is no table here to
         * be missing.
         *
         * $lastInsertIdUnreadable models the subtler one - the table present,
         * nothing thrown, and a result shape ModuleDb::rows() cannot walk, so
         * the read-back produced no value. The old code read that as 0 hits,
         * which is the most permissive answer there is.
         */
        public $queryThrows = false;
        public $lastInsertIdUnreadable = false;
        /** Whether GET_LOCK grants the lock; off, it answers nothing, as the stub always did. */
        public $grantLocks = false;
        /** The per-address slots only: the write fails, the project's counter works. */
        public $addressTierThrows = false;
        public function query($sql, $params = []) {
            $this->rateStatements[] = $sql;
            if (strpos($sql, 'SELECT GET_LOCK(') === 0) return $this->grantLocks ? [['1']] : [];
            if ($this->addressTierThrows && strpos($sql, 'uv_rate_bucket') !== false && strpos($sql, 'INSERT') === 0
                    && (int) $params[1] >= \INSPIRE\UniversalValidator\UniversalValidator::ADDRESS_BUCKETS) {
                throw new \RuntimeException('Out of range value for column \'bucket\' at row 1');
            }
            if ($this->queryThrows && strpos($sql, 'uv_rate_bucket') !== false) {
                throw new \RuntimeException("Table 'redcap.uv_rate_bucket' doesn't exist");
            }
            if (strpos($sql, 'SELECT LAST_INSERT_ID()') !== false) {
                return $this->lastInsertIdUnreadable ? [] : [[$this->lastInsertId]];
            }
            if (strpos($sql, 'SELECT ROW_COUNT()') !== false) return [[1]];
            if (strpos($sql, 'uv_rate_bucket') !== false && strpos($sql, 'INSERT') === 0) {
                $k = (int) $params[0] . '|' . (int) $params[1];
                $this->rateBuckets[$k] = isset($this->rateBuckets[$k]) ? $this->rateBuckets[$k] + 1 : 1;
                $this->lastInsertId = $this->rateBuckets[$k];
                return [];
            }
            if (strpos($sql, 'uv_rate_bucket') !== false && strpos($sql, 'DELETE') === 0) {
                foreach (array_keys($this->rateBuckets) as $k) {
                    list($p, $b) = explode('|', $k);
                    if ((int) $p === (int) $params[0] && (int) $b < (int) $params[1]) {
                        unset($this->rateBuckets[$k]);
                    }
                }
                return [];
            }
            return [];
        }

        // JSMO plumbing (framework AJAX transport for @UVUNIQUE)
        public function initializeJavascriptModuleObject() { return '<script>/* jsmo bootstrap */</script>'; }
        public function getJavascriptModuleObjectName() { return 'ExternalModules.TEST.UniversalValidator'; }
    }
}

namespace {
    // Mock REDCap. $dataThrows lets a test simulate a getData failure.
    class REDCap {
        public static $data = [];
        public static $dictionary = [];
        public static $dataThrows = false;
        /** When set, a read of the whole project (no 'records') returns false, as a failed export does. */
        public static $wholeReadFails = false;
        public static $lastGetDataParams = null;
        /** Every getData call, so a test can prove WHICH records each chunk asked for. */
        public static $getDataCalls = [];
        public static function getData($params) {
            self::$lastGetDataParams = $params;
            self::$getDataCalls[] = $params;
            if (self::$dataThrows) throw new \RuntimeException('simulated getData failure: value=SECRET123');
            if (self::$wholeReadFails && empty($params['records'])) return false;
            // A chunk read names the records it wants and gets ONLY those. Until
            // 1.6.3 this returned the whole project regardless, so scanProject's
            // chunking was unfalsifiable: a caller that requested the wrong slice
            // still saw every record and produced identical findings. The record
            // list is read WITHOUT 'records', so the pre-read is unaffected.
            if (self::$exactFilter && isset($params['filterLogic'])) return self::onlyEvents(self::filtered($params['filterLogic']), $params);
            if (empty($params['records'])) return self::onlyEvents(self::$data, $params);
            $out = [];
            foreach ($params['records'] as $r) {
                if (array_key_exists($r, self::$data)) $out[$r] = self::$data[$r];
            }
            return self::onlyEvents($out, $params);
        }
        /**
         * A read that names events gets only those events' rows, as REDCap's
         * does; a record with none is left out. Without this an
         * "event"-scoped @UVUNIQUE read saw every event and could not be pinned.
         */
        private static function onlyEvents($data, $params) {
            if (empty($params['events']) || !is_array($data)) return $data;
            $keep = array_flip(array_map('strval', $params['events']));
            $out = [];
            foreach ($data as $rec => $node) {
                if (!is_array($node)) { $out[$rec] = $node; continue; }
                $kept = [];
                foreach ($node as $k => $v) {
                    if ($k === 'repeat_instances') {
                        $ri = [];
                        foreach ((array) $v as $ev => $b) if (isset($keep[(string) $ev])) $ri[$ev] = $b;
                        if ($ri) $kept['repeat_instances'] = $ri;
                    } elseif (isset($keep[(string) $k])) {
                        $kept[$k] = $v;
                    }
                }
                if ($kept) $out[$rec] = $kept;
            }
            return $out;
        }
        /**
         * When set, a filterLogic of clauses joined by " and " keeps only
         * records with an event row holding every value, as REDCap reads the
         * three forms the module writes: [f] = 'v' exactly (a case-sensitive
         * REDCap), lower([f]) = 'v' with the stored value lowered, and
         * [f] = 7 by value. A parenthesised group of clauses joined by " or "
         * (@UVUNIQUE "also") holds when one of them does. Off, the filter is
         * ignored (a build that returns everything).
         */
        public static $exactFilter = false;
        /** Every filterLogic a read was narrowed by. */
        public static $filterLogics = [];
        private static function filtered($logic) {
            self::$filterLogics[] = $logic;
            $clause = "/(lower\\()?\\[([a-z0-9_]+)\\]\\)? = (?:'([^']*)'|(-?[0-9.]+))/";
            $ok = (function ($row, $c) {
                    if (!isset($row[$c[2]]) || is_array($row[$c[2]])) return false;
                    $s = (string) $row[$c[2]];
                    if (isset($c[4]) && $c[4] !== '') return is_numeric(trim($s)) && (float) trim($s) == (float) $c[4];
                    return $c[1] !== '' ? strtolower($s) === $c[3] : $s === $c[3];
                });
            $out = [];
            foreach (self::$data as $rec => $node) {
                foreach ($node as $ev => $row) {
                    if (!is_array($row) || $ev === 'repeat_instances') continue;
                    // Each clause becomes T or F; what is left is groups of
                    // T/F joined by " or " inside parentheses, joined by " and ".
                    $tf = preg_replace_callback($clause, function ($c) use ($row, $ok) { return $ok($row, $c) ? 'T' : 'F'; }, $logic);
                    $all = true;
                    foreach (explode(' and ', $tf) as $part) {
                        if (strpos(trim($part, '() '), 'T') === false) { $all = false; break; }
                    }
                    if ($all) { $out[$rec] = $node; break; }
                }
            }
            return $out;
        }
        public static function getDataDictionary($pid, $format = 'array') {
            if (!$pid) throw new \RuntimeException('getDataDictionary requires a pid');
            return self::$dictionary;
        }
        public static $groupNames = [];   // group_id => unique DAG name
        public static function getGroupNames($unique = false, $group_id = null) {
            if ($group_id === null) return self::$groupNames;
            return isset(self::$groupNames[$group_id]) ? self::$groupNames[$group_id] : '';
        }
        public static function getRecordIdField() { return 'record_id'; }
        /** Forms each username may NOT open; everyone else opens every dictionary form. */
        public static $formsWithheld = [];
        public static $groupOf = null;       // the group of the person asking, in their own row as in REDCap
        /** REDCap's static rights read, keyed by username. Only a named user has a row. */
        public static function getUserRights($username = null) {
            if ($username === null || $username === '') return [];
            $forms = [];
            foreach (self::$dictionary as $meta) {
                if (!isset($meta['form_name'])) continue;
                $f = (string) $meta['form_name'];
                $forms[$f] = in_array($f, self::$formsWithheld[$username] ?? [], true) ? '0' : '1';
            }
            return [$username => ['forms' => $forms, 'group_id' => self::$groupOf]];
        }
    }

    require_once __DIR__ . '/../UniversalValidator.php';
    require_once __DIR__ . '/support/scan_facade.php';

    // A module shaped like the REAL External Modules framework, which exposes
    // initializeJavascriptModuleObject()/getJavascriptModuleObjectName()
    // through __call() rather than declaring them. method_exists() returns
    // FALSE for such a method — which is how @UVUNIQUE shipped inert to a live
    // REDCap while every mock (whose stub DECLARES the methods) passed. This
    // class exists so that mistake cannot come back.
    class ProxyJsmoModule extends \INSPIRE\UniversalValidator\UniversalValidator {
        public $jsmoCalls = [];
        // Hide the stub's real declarations so only __call can serve them.
        public function initializeJavascriptModuleObject() { return $this->__call('initializeJavascriptModuleObject', []); }
        public function getJavascriptModuleObjectName() { return $this->__call('getJavascriptModuleObjectName', []); }
        public function __call($name, $args) {
            $this->jsmoCalls[] = $name;
            if ($name === 'initializeJavascriptModuleObject') { echo '<script>/* proxied jsmo */</script>'; return null; }
            if ($name === 'getJavascriptModuleObjectName') return 'ExternalModules.PROXY.UniversalValidator';
            throw new \BadMethodCallException($name);
        }
    }

    // A module whose framework offers NO JSMO at all (older/other build): the
    // absence must be LOGGED, never swallowed.
    class NoJsmoModule extends \INSPIRE\UniversalValidator\UniversalValidator {
        public function initializeJavascriptModuleObject() { throw new \BadMethodCallException('unavailable'); }
        public function getJavascriptModuleObjectName() { return null; }
    }

    // A module whose log backend throws on the first detection write — used by
    // the per-rule isolation test (a framework hiccup on one rule must not
    // silently kill the audit of every later rule).
    class FlakyLogModule extends \INSPIRE\UniversalValidator\UniversalValidator {
        public $failFirstDetectionLog = false;
        private $detections = 0;
        public function log($message, $parameters = []) {
            if ($this->failFirstDetectionLog && $message === 'invalid-id-saved' && $this->detections++ === 0) {
                throw new \RuntimeException('simulated log backend failure');
            }
            return parent::log($message, $parameters);
        }
    }

    $n = 0; $fail = 0;
    function check($label, $cond) {
        global $n, $fail;
        $n++;
        if (!$cond) { $fail++; fwrite(STDERR, "FAIL: $label\n"); }
    }

    // Rules: one dialog single rule (with a pattern) + reused across tests.
    $dialogRules = [[
        'rule-type' => 'single', 'fields' => ['main_id_1', 'main_id_2'], 'fields-csv' => '',
        'algorithm' => 'iso7064_mod37_36', 'source' => '', 'pattern' => '[1-8][A-Z]{3}-[0-9A-Z]{6}',
        'strip' => '', 'keep-chars' => '', 'id-lengths' => '', 'id-min-len' => '', 'id-max-len' => '',
        'expected-count' => '', 'block-save' => 'off',
    ]];
    $dictionary = [
        'record_id'   => ['field_type' => 'text', 'field_annotation' => '', 'form_name' => 'id_validation_test'],
        'main_id_1'   => ['field_type' => 'text', 'field_annotation' => '', 'form_name' => 'id_validation_test'],
        'main_id_2'   => ['field_type' => 'text', 'field_annotation' => '', 'form_name' => 'id_validation_test'],
        'main_id_tag' => ['field_type' => 'text', 'field_annotation' => '@UVALIDATE', 'form_name' => 'id_validation_test'], // bare -> default check
        'other_field' => ['field_type' => 'text', 'field_annotation' => '', 'form_name' => 'other_form'],
    ];
    // Classic project getData shape: [record][event][field]
    $classicData = [2 => [351 => [
        'record_id'   => '2',
        'main_id_1'   => '1ABC-00002E', // invalid check (dialog rule)
        'main_id_2'   => '2XYZ-K93B7I', // valid
        'main_id_tag' => '8QRS-55556E', // invalid check (annotation rule)
    ]]];

    function newModule($subs, $dict, $data, $pidReturn, $throws = false, $projectSettings = null) {
        $m = new \INSPIRE\UniversalValidator\UniversalValidator();
        $m->subSettings = $subs;
        $m->projectSettings = $projectSettings === null ? ['log-values' => ''] : $projectSettings;
        $m->projectIdReturn = $pidReturn;
        \REDCap::$dictionary = $dict;
        \REDCap::$data = $data;
        \REDCap::$dataThrows = $throws;
        \REDCap::$lastGetDataParams = null;
        return $m;
    }
    function logsOf($m, $kind) {
        return array_values(array_filter($m->logCalls, function ($c) use ($kind) { return $c[0] === $kind; }));
    }
    function invalidLogs($m) { return logsOf($m, 'invalid-id-saved'); }
    /** An entry whose record column the module filled itself, with the record's hash or the withheld word (FRM-2). */
    function recordKept(array $e) {
        if (!isset($e['record']) || $e['record'] === '') return false;
        if ($e['record'] === \INSPIRE\UniversalValidator\UniversalValidator::LOG_RECORD_WITHHELD) return true;
        return isset($e['record_hmac']) && $e['record'] === $e['record_hmac'];
    }
    function loggedFields($m) {
        return array_map(function ($c) { return $c[1]['field']; }, invalidLogs($m));
    }

    // ---- 0) VAL-15: a rule refused when read is logged for the saved form -----
    // A survey tells the respondent "a configuration issue has been logged for
    // the study team"; the save wrote nothing before.
    {
        $badDict = $dictionary;
        $badDict['main_id_tag']['field_annotation'] = '@UVALIDATE=bogus';
        $badDict['other_field']['field_annotation'] = '@UVALIDATE=alsobogus';
        $m = newModule([], $badDict, $classicData, 149);
        $m->redcap_save_record(149, '2', 'id_validation_test', 351, null, null, null, 1);
        $un = logsOf($m, 'uvalidate-unconfigurable');
        check('VAL-15: the refused rule on the saved form is logged once (got ' . json_encode($un) . ')',
            count($un) === 1 && $un[0][1]['fields'] === 'main_id_tag'
            && strpos($un[0][1]['why'], 'configuration error: ') === 0 && strpos($un[0][1]['why'], 'bogus') !== false
            && $un[0][1]['instrument'] === 'id_validation_test');
        $m = newModule([], $badDict, $classicData, 149);
        $m->redcap_save_record(149, '2', 'other_form', 351, null, null, null, 1);
        $un = logsOf($m, 'uvalidate-unconfigurable');
        check('VAL-15: a save of another form logs only the refused rule of that form',
            count($un) === 1 && $un[0][1]['fields'] === 'other_field');
    }

    // ---- 1) baseline: a form save with getProjectId() working logs both invalids ----
    $m = newModule($dialogRules, $dictionary, $classicData, 149);
    $m->redcap_save_record(149, '2', 'id_validation_test', 351, null, null, null, 1);
    $fields = loggedFields($m);
    check('dialog-rule invalid is audited', in_array('main_id_1', $fields, true));
    check('annotation-rule invalid is audited', in_array('main_id_tag', $fields, true));
    check('valid field is NOT audited', !in_array('main_id_2', $fields, true));

    // ---- COMPAT-1: a server without mbstring ----
    // The audit used to die part way and log uvalidate-audit-error on every
    // save. It now stops before reading the record, with one entry per request
    // that names the extension.
    {
        $noMb = function () use ($dialogRules, $dictionary, $classicData) {
            $m = new class extends \INSPIRE\UniversalValidator\UniversalValidator {
                public function missingPhpExtensions() { return ['mbstring']; }
            };
            $m->subSettings = $dialogRules;
            $m->projectSettings = ['log-values' => ''];
            $m->projectIdReturn = 149;
            \REDCap::$dictionary = $dictionary;
            \REDCap::$data = $classicData;
            \REDCap::$dataThrows = false;
            return $m;
        };
        $m = $noMb();
        $m->redcap_save_record(149, '2', 'id_validation_test', 351, null, null, null, 1);
        $m->redcap_save_record(149, '3', 'id_validation_test', 351, null, null, null, 1);
        $miss = logsOf($m, 'uvalidate-missing-extension');
        check('COMPAT-1: a save without mbstring logs one entry naming it, for two saves (got ' . json_encode($miss) . ')',
            count($miss) === 1 && $miss[0][1]['extensions'] === 'mbstring' && $miss[0][1]['where'] === 'save');
        check('COMPAT-1: ...and audits nothing, without an audit error',
            invalidLogs($m) === [] && logsOf($m, 'uvalidate-audit-error') === []);
        $m = $noMb();
        $m->rateStatements = [];
        $m->systemSettings['scan-system-enable-durable'] = '0';
        $m->redcap_module_system_enable('2.3.0');
        $miss = logsOf($m, 'uvalidate-missing-extension');
        check('COMPAT-1: enabling the module on such a server logs it',
            count($miss) === 1 && $miss[0][1]['where'] === 'enable');
        $m = newModule($dialogRules, $dictionary, $classicData, 149);
        $m->redcap_save_record(149, '2', 'id_validation_test', 351, null, null, null, 1);
        check('COMPAT-1: a standard server logs no missing extension',
            logsOf($m, 'uvalidate-missing-extension') === [] && $m->missingPhpExtensions() === []);
    }

    // ---- PRF-9: a standing violation is logged once, not on every save ----
    // Each module below is one request. queryLogs() answers from the entries
    // of earlier requests ($stored), the way the framework's log table would.
    {
        $KEY = str_repeat('ab', 32);
        $req = function ($stored, $data, $mode = '', $subs = null, $dict = null, $throws = false, $noInList = false)
            use ($dialogRules, $dictionary, $KEY) {
            $m = new class extends \INSPIRE\UniversalValidator\UniversalValidator {
                public $stored = [];
                public $logQueries = [];
                public $queryThrows = false;
                /** true: a framework that does not take "message in (?, ?)" (JUS-7) */
                public $noInList = false;
                public function queryLogs($sql, $params)
                {
                    $this->logQueries[] = [$sql, $params];
                    if ($this->queryThrows) throw new \Exception('log table unreadable');
                    // one kind of entry, or the two kinds of a finding in one query (JUS-7)
                    $several = !$this->noInList
                        && preg_match('/^select log_id, message, fingerprint, finding where message in \(\?, \?\) and (record|record_hmac|instrument) = \?$/', $sql, $mm);
                    if (!$several && !preg_match('/^select log_id, fingerprint, finding where message = \? and (record|record_hmac|instrument) = \?$/', $sql, $mm)) {
                        throw new \Exception('unexpected log query: ' . $sql);
                    }
                    $scope = array_pop($params);
                    $rows = [];
                    foreach ($this->stored as $i => $c) {
                        if (in_array($c[0], $params, true) && isset($c[1][$mm[1]]) && (string) $c[1][$mm[1]] === $scope
                            && isset($c[1]['fingerprint'])) {
                            $rows[] = ['log_id' => $i + 1, 'fingerprint' => $c[1]['fingerprint'], 'finding' => $c[1]['finding'] ?? null]
                                + ($several ? ['message' => $c[0]] : []);
                        }
                    }
                    return new class($rows) {
                        private $r;
                        public function __construct($r) { $this->r = $r; }
                        public function fetch_assoc() { return array_shift($this->r); }
                    };
                }
            };
            $m->stored = $stored;
            $m->queryThrows = $throws;
            $m->noInList = $noInList;
            $m->subSettings = $subs === null ? $dialogRules : $subs;
            $m->projectSettings = ['log-values' => $mode];
            $m->projectIdReturn = 149;
            $m->systemSettings['log-hmac-key'] = $KEY;
            \REDCap::$dictionary = $dict === null ? $dictionary : $dict;
            \REDCap::$data = $data;
            \REDCap::$dataThrows = false;
            $m->redcap_save_record(149, '2', 'id_validation_test', 351, null, null, null, 1);
            return $m;
        };
        $fieldsOf = function ($m) { return array_map(function ($c) { return $c[1]['field']; }, invalidLogs($m)); };

        $r1 = $req([], $classicData);
        $first = invalidLogs($r1);
        check('PRF-9: the first save logs both invalid values, each with a fingerprint',
            count($first) === 2 && strlen($first[0][1]['fingerprint'] ?? '') === 64
            && $first[0][1]['fingerprint'] !== $first[1][1]['fingerprint']
            && $first[0][1]['fingerprint'] !== ($first[0][1]['value_hmac'] ?? null));
        $r2 = $req($r1->logCalls, $classicData);
        check('PRF-9: a second save of the same values logs nothing (got ' . json_encode($fieldsOf($r2)) . ')',
            invalidLogs($r2) === []);
        // one query for both kinds of entry of a finding, open or saved with a reason (JUS-7)
        check('PRF-9: ...after one read of the log for the record (got ' . json_encode($r2->logQueries) . ')',
            count($r2->logQueries) === 1 && $r2->logQueries[0][1] === ['invalid-id-saved', 'uvalidate-justified', '2']
            && strpos($r2->logQueries[0][0], 'message in (?, ?)') !== false);
        // a framework that refuses that query is asked once per kind, and nothing is logged twice
        $r2b = $req($r1->logCalls, $classicData, '', null, null, false, true);
        check('JUS-7: without "message in" the log is read once per kind, and the second save still logs nothing (got ' . json_encode($r2b->logQueries) . ')',
            invalidLogs($r2b) === [] && array_map(function ($q) { return $q[1]; }, $r2b->logQueries)
                === [['invalid-id-saved', 'uvalidate-justified', '2'], ['invalid-id-saved', '2'], ['uvalidate-justified', '2']]);
        $changed = $classicData;
        $changed[2][351]['main_id_1'] = '1ABC-00003E';
        $r3 = $req(array_merge($r1->logCalls, $r2->logCalls), $changed);
        check('PRF-9: a new invalid value is logged, and only that one (got ' . json_encode($fieldsOf($r3)) . ')',
            $fieldsOf($r3) === ['main_id_1']);
        $r4 = $req($r1->logCalls, $classicData, '', null, null, true);
        check('PRF-9: a log that cannot be read loses nothing: every value is logged',
            count(invalidLogs($r4)) === 2);

        // The none mode stores no value, but its fingerprint is worked out
        // from the value (JUS-1): the same values are logged once, and a
        // different invalid value at a logged place is a new problem.
        $n1 = $req([], $classicData, 'none');
        $n1b = $req($n1->logCalls, $classicData, 'none');
        $n2 = $req(array_merge($n1->logCalls, $n1b->logCalls), $changed, 'none');
        $nReads = array_values(array_filter($n2->logQueries, function ($q) { return $q[1][0] === 'invalid-id-saved'; }));
        check('PRF-9: none mode logs each problem once, read by record_hmac',
            count(invalidLogs($n1)) === 2 && invalidLogs($n1b) === []
            && count($nReads) === 1 && strpos($nReads[0][0], 'record_hmac = ?') !== false
            && $nReads[0][1][2] === invalidLogs($n1)[0][1]['record_hmac']);
        $nNew = invalidLogs($n2);
        check('JUS-1: none mode logs another invalid value at a logged place, and only that one (got ' . json_encode($fieldsOf($n2)) . ')',
            $fieldsOf($n2) === ['main_id_1']);
        check('JUS-1: ... still with no value and no hash of it in the entry',
            count($nNew) === 1 && !isset($nNew[0][1]['value']) && !isset($nNew[0][1]['value_hmac'])
            && strlen($nNew[0][1]['fingerprint'] ?? '') === 64 && !in_array($nNew[0][1]['fingerprint'], array_map(function ($c) { return $c[1]['fingerprint']; }, invalidLogs($n1)), true));

        // A rule problem names no record: once for each place of the instrument.
        $badDict = $dictionary;
        $badDict['main_id_tag']['field_annotation'] = '@UVALIDATE=bogus';
        $u1 = $req([], $classicData, '', [], $badDict);
        $u2 = $req($u1->logCalls, $classicData, '', [], $badDict);
        $uReads = array_values(array_filter($u2->logQueries, function ($q) { return $q[1][0] === 'uvalidate-unconfigurable'; }));
        check('PRF-9: a refused rule is logged on the first save of its form only',
            count(logsOf($u1, 'uvalidate-unconfigurable')) === 1 && logsOf($u2, 'uvalidate-unconfigurable') === []
            && count($uReads) === 1 && $uReads[0][1] === ['uvalidate-unconfigurable', 'id_validation_test']);
    }

    // ---- 2) import/API context (getProjectId()==null): the strict mocks return
    //         NO settings without an explicit pid, so this passing proves the
    //         module threads the hook's project_id into getSubSettings AND
    //         getProjectSetting (SEC-002). Instrument is null, as on imports.
    $m = newModule($dialogRules, $dictionary, $classicData, null); // getProjectId() null
    $m->redcap_save_record(149, '2', null, 351, null, null, null, 1);
    $fields = loggedFields($m);
    check('dialog rule audited when getProjectId() is null', in_array('main_id_1', $fields, true));
    check('annotation rule audited when getProjectId() is null', in_array('main_id_tag', $fields, true));
    $subReads = array_values(array_filter($m->settingReads, function ($r) { return $r[0] === 'getSubSettings'; }));
    $modeReads = array_values(array_filter($m->settingReads, function ($r) { return $r[0] === 'getProjectSetting' && $r[1] === 'log-values'; }));
    check('getSubSettings received the explicit hook pid', $subReads && $subReads[0][2] == 149);
    check('log-values read received the explicit hook pid', $modeReads && $modeReads[0][2] == 149);

    // ---- 3) a getData failure surfaces as a visible audit-error log ----
    $m = newModule($dialogRules, $dictionary, $classicData, 149, true); // getData throws
    $m->redcap_save_record(149, '2', 'id_validation_test', 351, null, null, null, 1);
    $errs = logsOf($m, 'uvalidate-audit-error');
    check('getData failure is logged, not swallowed', count($errs) === 1);
    check('audit-error names the exception class + place', isset($errs[0][1]['error'], $errs[0][1]['where']) && $errs[0][1]['error'] === 'RuntimeException');
    check('exception MESSAGE is not logged without debug mode', !isset($errs[0][1]['detail']));
    check('audit-error carries the raw record in hashed (default) mode', isset($errs[0][1]['record']) && $errs[0][1]['record'] === '2');

    // debug-log opt-in adds the (truncated) message
    $m = newModule($dialogRules, $dictionary, $classicData, 149, true, ['log-values' => '', 'debug-log' => true]);
    $m->redcap_save_record(149, '2', 'id_validation_test', 351, null, null, null, 1);
    $errs = logsOf($m, 'uvalidate-audit-error');
    check('debug mode logs the exception detail', isset($errs[0][1]['detail']) && strpos($errs[0][1]['detail'], 'simulated getData failure') === 0);

    // ---- 4) privacy modes ------------------------------------------------------
    // hashed (default): keyed HMAC of the value, raw record, never the raw value
    $m = newModule($dialogRules, $dictionary, $classicData, 149);
    $m->redcap_save_record(149, '2', 'id_validation_test', 351, null, null, null, 1);
    $one = invalidLogs($m)[0][1];
    check('reason recorded', in_array($one['reason'], ['check-character', 'format'], true));
    check('raw value NOT stored by default', !isset($one['value']));
    check('value keyed-HMAC stored by default', isset($one['value_hmac']));
    check('record stays raw in hashed mode', isset($one['record']) && $one['record'] === '2');
    $key = $m->systemSettings['log-hmac-key'];
    check('an HMAC key was generated and persisted', is_string($key) && strlen($key) === 64 && ctype_xdigit($key));
    check('value_hmac is the project-scoped keyed hash',
        $one['value_hmac'] === hash_hmac('sha256', '1ABC-00002E', $key . '|149'));
    // same module, same key on a second save (no rotation per request)
    $before = $m->systemSettings['log-hmac-key'];
    $m->redcap_save_record(149, '2', 'id_validation_test', 351, null, null, null, 1);
    check('HMAC key is stable across saves', $m->systemSettings['log-hmac-key'] === $before);
    // Two first saves make a key at once and only the last write stays: the
    // request whose write was lost hashes with the stored key, not its own.
    $m = newModule($dialogRules, $dictionary, $classicData, 149);
    $m->systemSettingRace['log-hmac-key'] = str_repeat('c7', 32);
    $m->redcap_save_record(149, '2', 'id_validation_test', 351, null, null, null, 1);
    $one = invalidLogs($m)[0][1];
    check('a key another request stored first is the one used (hmacKey reads back)',
        $one['value_hmac'] === hash_hmac('sha256', '1ABC-00002E', str_repeat('c7', 32) . '|149'));
    // With the lock: the key is read again under it, and one another request
    // made while this one waited is used as it is, not replaced.
    $m = newModule($dialogRules, $dictionary, $classicData, 149);
    $m->grantLocks = true;
    // The first read is the parse cache's (loadParseCache, FRM-10), which never makes a key.
    $m->systemSettingReads['log-hmac-key'] = [null, null, str_repeat('d4', 32)];
    $m->redcap_save_record(149, '2', 'id_validation_test', 351, null, null, null, 1);
    $one = invalidLogs($m)[0][1];
    $sent = implode("\n", $m->rateStatements);
    check('the key is made under a lock and read again inside it, so a key made meanwhile is kept',
        $one['value_hmac'] === hash_hmac('sha256', '1ABC-00002E', str_repeat('d4', 32) . '|149')
        && !isset($m->systemSettings['log-hmac-key'])
        && strpos($sent, "GET_LOCK(CONCAT('uvhk'") !== false && strpos($sent, "RELEASE_LOCK(CONCAT('uvhk'") !== false);

    // strict ("none"): record as keyed HMAC, no value at all
    $m = newModule($dialogRules, $dictionary, $classicData, 149, false, ['log-values' => 'none']);
    $m->redcap_save_record(149, '2', 'id_validation_test', 351, null, null, null, 1);
    $one = invalidLogs($m)[0][1];
    check('strict mode omits the value entirely', !isset($one['value']) && !isset($one['value_hmac']));
    check('strict mode hashes the record id', isset($one['record_hmac']) && recordKept($one));

    // strict mode ON THE EXCEPTION PATH: the audit-error entry must honor it too (SEC-003)
    $m = newModule($dialogRules, $dictionary, $classicData, 149, true, ['log-values' => 'none']);
    $m->redcap_save_record(149, '2', 'id_validation_test', 351, null, null, null, 1);
    $errs = logsOf($m, 'uvalidate-audit-error');
    check('strict mode: audit-error has NO raw record', count($errs) === 1 && recordKept($errs[0][1]));
    check('strict mode: audit-error record is keyed-hashed', isset($errs[0][1]['record_hmac']));

    // raw: explicit opt-in stores both raw
    $m = newModule($dialogRules, $dictionary, $classicData, 149, false, ['log-values' => 'raw']);
    $m->redcap_save_record(149, '2', 'id_validation_test', 351, null, null, null, 1);
    $one = invalidLogs($m)[0][1];
    check('raw mode stores the raw value', isset($one['value']) && $one['value'] === '1ABC-00002E');

    // off: no detection logs; an audit ERROR is still visible but identifier-free
    $m = newModule($dialogRules, $dictionary, $classicData, 149, false, ['log-values' => 'off']);
    $m->redcap_save_record(149, '2', 'id_validation_test', 351, null, null, null, 1);
    check('off mode logs no detections', count(invalidLogs($m)) === 0);
    $m = newModule($dialogRules, $dictionary, $classicData, 149, true, ['log-values' => 'off']);
    $m->redcap_save_record(149, '2', 'id_validation_test', 351, null, null, null, 1);
    $errs = logsOf($m, 'uvalidate-audit-error');
    check('off mode: audit-error is logged without ANY record identifier',
        count($errs) === 1 && recordKept($errs[0][1]) && !isset($errs[0][1]['record_hmac']));

    // CFXB-N3. A "log-values" that cannot be read, or holds a value this
    // build does not know, is strict mode: it was read as "hashed", which
    // writes the record id raw, so a "none" project whose settings read
    // failed for one request logged its participants' ids raw.
    $m = newModule($dialogRules, $dictionary, $classicData, 149, false, ['log-values' => 'none']);
    $m->settingThrows = ['log-values' => true];
    $m->redcap_save_record(149, '2', 'id_validation_test', 351, null, null, null, 1);
    $inv = invalidLogs($m);
    check('CFXB-N3: a log-values read that throws still logs the detection',
        count($inv) >= 1 && $inv[0][1]['field'] !== '');
    check('CFXB-N3: and logs it as strict mode does: the record as its keyed hash, no value',
        isset($inv[0][1]['record_hmac']) && recordKept($inv[0][1])
        && !isset($inv[0][1]['value']) && !isset($inv[0][1]['value_hmac'])
        && $inv[0][1]['record_hmac'] === hash_hmac('sha256', '2', $m->systemSettings['log-hmac-key'] . '|149'));
    foreach (['strict', 'Hashed', 'RAW', ' none', '1', 0, ['raw']] as $odd) {
        $m = newModule($dialogRules, $dictionary, $classicData, 149, false, ['log-values' => $odd]);
        $m->redcap_save_record(149, '2', 'id_validation_test', 351, null, null, null, 1);
        $inv = invalidLogs($m);
        check('CFXB-N3: a log-values of ' . json_encode($odd) . ' this build does not know is strict mode',
            count($inv) >= 1 && isset($inv[0][1]['record_hmac']) && recordKept($inv[0][1])
            && !isset($inv[0][1]['value']) && !isset($inv[0][1]['value_hmac']));
    }
    $m = newModule($dialogRules, $dictionary, $classicData, 149, true, ['log-values' => 'none']);
    $m->settingThrows = ['log-values' => true];
    $m->redcap_save_record(149, '2', 'id_validation_test', 351, null, null, null, 1);
    $errs = logsOf($m, 'uvalidate-audit-error');
    check('CFXB-N3: and on the audit-error path a read that throws gives the record as its keyed hash, never raw',
        count($errs) === 1 && recordKept($errs[0][1]) && isset($errs[0][1]['record_hmac']));
    $m = newModule($dialogRules, $dictionary, $classicData, 149, false, ['log-values' => '']);
    $m->redcap_save_record(149, '2', 'id_validation_test', 351, null, null, null, 1);
    check('CFXB-N3 (control): an unset log-values is still the default, with the record raw',
        isset(invalidLogs($m)[0][1]['record']) && invalidLogs($m)[0][1]['record'] === '2');

    // ---- 5) no rules -> no logs (and no crash) ----
    $m = newModule([], [], [2 => [351 => ['main_id_1' => '1ABC-00002E']]], 149);
    $m->redcap_save_record(149, '2', 'id_validation_test', 351, null, null, null, 1);
    check('no rules -> no audit logs', count($m->logCalls) === 0);

    // ---- 6) value present but valid on every rule -> no logs ----
    $goodData = [2 => [351 => ['main_id_1' => '1ABC-00001E', 'main_id_2' => '2XYZ-K93B7I', 'main_id_tag' => '8QRS-55555E']]];
    $m = newModule($dialogRules, $dictionary, $goodData, 149);
    $m->redcap_save_record(149, '2', 'id_validation_test', 351, null, null, null, 1);
    check('all-valid save -> no invalid-id logs', count(invalidLogs($m)) === 0);

    // ---- 7) fast-entry rule with ONLY unknown field names is NOT silently
    //         dropped — it surfaces a config-error rule in the injected config. ----
    $csvRule = [[
        'rule-type' => 'single', 'fields' => [], 'fields-csv' => 'studyid specimenid',
        'algorithm' => 'iso7064_mod37_36', 'source' => '', 'pattern' => '', 'strip' => '',
        'keep-chars' => '', 'id-lengths' => '', 'id-min-len' => '', 'id-max-len' => '',
        'expected-count' => '', 'block-save' => 'off',
    ]];
    $dd = ['study_id' => ['field_type' => 'text', 'field_annotation' => '', 'form_name' => 'f1'],
           'specimen_id' => ['field_type' => 'text', 'field_annotation' => '', 'form_name' => 'f1']];
    $m = newModule($csvRule, $dd, [], 149);
    $m->userReturn = new \ExternalModules\TestDesigner(true);
    ob_start();
    $m->redcap_data_entry_form_top(149, '1', 'id_validation_test', 351, null, 1);
    $html = ob_get_clean();
    $cfg = null;
    if (preg_match('#application/json" id="inspire-validator-config">(.*?)</script>#s', $html, $mm)) {
        $cfg = json_decode($mm[1], true);
    }
    $errRule = null;
    if ($cfg && isset($cfg['rules'])) {
        foreach ($cfg['rules'] as $r) { if (!empty($r['configError'])) { $errRule = $r; break; } }
    }
    check('all-invalid fast-entry emits a config-error rule (not silently dropped)', $errRule !== null);
    check('config-error rule keeps the typed field names', $errRule && $errRule['fields'] === ['studyid', 'specimenid']);
    check('config error names the unknown fields', $errRule && strpos($errRule['configError'], 'not in this project') !== false);
    check('form hook injects context=form', $cfg && isset($cfg['context']) && $cfg['context'] === 'form');
    // QUA-7: the config states its shape, the engine reads the same one, and
    // the script URL changes when the file does.
    $UVC = \INSPIRE\UniversalValidator\UniversalValidator::CONFIG_SHAPE;
    check('QUA-7: the page config states its shape', $cfg && ($cfg['configShape'] ?? null) === $UVC);
    check('QUA-7: the engine URL carries the shape, the file time and size',
        preg_match('#<script src="/x/js/engine\.min\.js\?v=' . $UVC . '\.[1-9][0-9]*\.[1-9][0-9]*"></script>#', $html) === 1);
    // PRF-7: the minified engine while it names the source's CRC-32, else the
    // source; the source too with the project's debug setting on.
    $served = new \ReflectionMethod(\INSPIRE\UniversalValidator\UniversalValidator::class, 'servedEngine');
    $served->setAccessible(true);
    check('PRF-7: the module serves js/engine.min.js, which names the current js/engine.js',
        $served->invoke(null, dirname(__DIR__)) === 'js/engine.min.js');
    $tmpEngine = sys_get_temp_dir() . '/uv_served_engine_' . getmypid();
    @mkdir($tmpEngine . '/js', 0777, true);
    file_put_contents($tmpEngine . '/js/engine.js', "var a = 1;\n");
    $crcOf = hash('crc32b', "var a = 1;\n");
    $servedWith = function ($minText) use ($served, $tmpEngine) {
        if ($minText === null) @unlink($tmpEngine . '/js/engine.min.js');
        else file_put_contents($tmpEngine . '/js/engine.min.js', $minText);
        return $served->invoke(null, $tmpEngine);
    };
    check('PRF-7: a minified copy built from this source is served',
        $servedWith('/*! engine.min.js: source sha256 x crc32b ' . $crcOf . '. */' . "\nvar a=1;\n") === 'js/engine.min.js');
    check('PRF-7: one built from another source is not: the source is served',
        $servedWith('/*! engine.min.js: source sha256 x crc32b 00000000. */' . "\nvar a=1;\n") === 'js/engine.js');
    check('PRF-7: nor one whose first line names no source, nor a missing one',
        $servedWith("var a=1;\n") === 'js/engine.js' && $servedWith(null) === 'js/engine.js');
    @unlink($tmpEngine . '/js/engine.js');
    @rmdir($tmpEngine . '/js');
    @rmdir($tmpEngine);
    $dbg = newModule($csvRule, $dd, [], 149, false, ['log-values' => '', 'debug-log' => true]);
    $dbg->userReturn = new \ExternalModules\TestDesigner(true);
    ob_start();
    $dbg->redcap_data_entry_form_top(149, '1', 'id_validation_test', 351, null, 1);
    $dbgHtml = ob_get_clean();
    check('PRF-7: with the project\'s debug setting on, the page loads the readable source',
        preg_match('#<script src="/x/js/engine\.js\?v=' . $UVC . '\.[1-9][0-9]*\.[1-9][0-9]*"></script>#', $dbgHtml) === 1);
    $engineSrc = file_get_contents(__DIR__ . '/../js/engine.js');
    check('QUA-7: js/engine.js reads the shape the server states (UniversalValidator::CONFIG_SHAPE)',
        preg_match('/var QRID_CONFIG_SHAPE = ([0-9]+);/', $engineSrc, $shapeM) === 1 && (int) $shapeM[1] === $UVC);
    // LIVE-4: a user without design rights sees only the configuration errors
    // of the fields on their page; these name fields of no form.
    $errsFor = function ($user, $rules, $dict, $instrument) {
        $m = newModule($rules, $dict, [], 149);
        $m->userReturn = $user;
        ob_start();
        $m->redcap_data_entry_form_top(149, '1', $instrument, 351, null, 1);
        $html = ob_get_clean();
        $cfg = preg_match('#application/json" id="inspire-validator-config">(.*?)</script>#s', $html, $mm) ? json_decode($mm[1], true) : null;
        $out = [];
        foreach (($cfg['rules'] ?? []) as $r) if (!empty($r['configError'])) $out[] = $r['fields'];
        return $out;
    };
    check('LIVE-4: a user without design rights is not shown errors of fields off the page',
        $errsFor(new \ExternalModules\TestDesigner(false), $csvRule, $dd, 'id_validation_test') === []
        && $errsFor(null, $csvRule, $dd, 'id_validation_test') === []);
    $offRule = [array_merge($csvRule[0], ['fields' => ['study_id'], 'fields-csv' => '', 'algorithm' => 'nope'])];
    $dd2 = $dd + ['site' => ['field_type' => 'text', 'field_annotation' => '', 'form_name' => 'f2']];
    check('LIVE-4: ...nor errors of another form\'s fields',
        $errsFor(new \ExternalModules\TestDesigner(false), $offRule, $dd2, 'f2') === []
        && $errsFor(new \ExternalModules\TestDesigner(true), $offRule, $dd2, 'f2') === [['study_id']]);
    check('LIVE-4: an error of a field on the page is shown to everyone',
        $errsFor(new \ExternalModules\TestDesigner(false), $offRule, $dd2, 'f1') === [['study_id']]);

    // A survey page carries no configuration error of fields it does not
    // show: the notice is muted there, and the rule names other forms (LIVE-2).
    $m = newModule($csvRule, $dd, [], 149);
    ob_start();
    $m->redcap_survey_page_top(149, '1', 'id_validation_test', 351, null, 'hash', null, 1);
    $html = ob_get_clean();
    check('survey: a configuration error of fields not on the page is not sent (LIVE-2)',
        strpos($html, 'studyid') === false && strpos($html, 'not in this project') === false);
    // survey hook injects context=survey (client uses it to mute technical notices)
    $m = newModule($dialogRules, $dictionary, [], 149);
    ob_start();
    $m->redcap_survey_page_top(149, '1', 'id_validation_test', 351, null, 'hash', null, 1);
    $html = ob_get_clean();
    $cfg = null;
    if (preg_match('#application/json" id="inspire-validator-config">(.*?)</script>#s', $html, $mm)) {
        $cfg = json_decode($mm[1], true);
    }
    check('survey hook injects context=survey', $cfg && isset($cfg['context']) && $cfg['context'] === 'survey');
    check('no config GLOBAL is written by the injector (engine parses the JSON node)',
        strpos($html, 'INSPIRE_VALIDATOR_CONFIG') === false);

    // ---- 8) instrument scoping (PER-001): saving an unrelated instrument must
    //          not re-validate (and re-log) another form's old invalid value. ----
    $m = newModule($dialogRules, $dictionary, $classicData, 149);
    $m->redcap_save_record(149, '2', 'other_form', 351, null, null, null, 1);
    check('unrelated-instrument save audits nothing', count(invalidLogs($m)) === 0);
    check('unrelated-instrument save reads no data at all', \REDCap::$lastGetDataParams === null);
    // unknown instrument name (hook quirk) -> conservative: validate everything
    $m = newModule($dialogRules, $dictionary, $classicData, 149);
    $m->redcap_save_record(149, '2', 'not_a_real_form', 351, null, null, null, 1);
    check('unknown instrument falls back to auditing all fields', in_array('main_id_1', loggedFields($m), true));

    // ---- 9) event scoping (COR-001): with an event id supplied, a value that
    //          exists only under ANOTHER event must never be validated/logged. ----
    $m = newModule($dialogRules, $dictionary, $classicData, 149); // data only under event 351
    $m->redcap_save_record(149, '2', 'id_validation_test', 352, null, null, null, 1);
    check('cross-event value is NOT audited under the saved event', count(invalidLogs($m)) === 0);
    // same save with the right event still logs, tagged with that event
    $m = newModule($dialogRules, $dictionary, $classicData, 149);
    $m->redcap_save_record(149, '2', 'id_validation_test', 351, null, null, null, 1);
    $one = invalidLogs($m)[0][1];
    check('right-event save logs with the event id', $one['event_id'] === '351');
    // no event id at all (import context): the whole-record fallback still finds it
    $m = newModule($dialogRules, $dictionary, $classicData, 149);
    $m->redcap_save_record(149, '2', null, null, null, null, null, 1);
    check('no-event context still audits via the record scan', in_array('main_id_1', loggedFields($m), true));

    // ---- 10) repeating instruments: exact instance only ----
    $repeatData = [2 => ['repeat_instances' => [351 => ['id_validation_test' => [
        1 => ['main_id_1' => '1ABC-00001E'],   // valid
        2 => ['main_id_1' => '1ABC-00002E'],   // invalid
    ]]]]];
    $m = newModule($dialogRules, $dictionary, $repeatData, 149);
    $m->redcap_save_record(149, '2', 'id_validation_test', 351, null, null, null, 2);
    $logs = invalidLogs($m);
    check('repeat instance 2 invalid -> exactly one log', count($logs) === 1);
    check('log carries instance=2', $logs[0][1]['instance'] === '2');
    $m = newModule($dialogRules, $dictionary, $repeatData, 149);
    $m->redcap_save_record(149, '2', 'id_validation_test', 351, null, null, null, 1);
    check('repeat instance 1 valid -> no log', count(invalidLogs($m)) === 0);

    // ---- 11) duplicate-claimed fields are skipped, mirroring the client ----
    $dupRules = [
        $dialogRules[0],
        [
            'rule-type' => 'single', 'fields' => ['main_id_1'], 'fields-csv' => '',
            'algorithm' => 'damm', 'source' => '', 'pattern' => '', 'strip' => '',
            'keep-chars' => '', 'id-lengths' => '', 'id-min-len' => '', 'id-max-len' => '',
            'expected-count' => '', 'block-save' => 'off',
        ],
    ];
    $m = newModule($dupRules, $dictionary, $classicData, 149);
    $m->redcap_save_record(149, '2', 'id_validation_test', 351, null, null, null, 1);
    check('field claimed by two rules is not audited by either', !in_array('main_id_1', loggedFields($m), true));
    check('other fields of the shared rule still audited', in_array('main_id_tag', loggedFields($m), true));
    // since 0.9.0 sharing without "when" is a named config error (two rules
    // with conditions would instead become a branch rule — see test 23)
    $m = newModule($dupRules, $dictionary, $classicData, 149);
    $r = injectedRuleFor($m, 'main_id_1');
    check('unconditional sharing surfaces the two-unconditional config error',
        $r && !empty($r['configError'])
        && strpos($r['configError'], 'at most ONE unconditional rule') !== false);

    // ---- 12) an unevaluable rule logs "unconfigurable" instead of passing silently ----
    // A{1,40}A{1,40}A{1,40}9 passes the ReDoS gate (bounded work, capped by the
    // pattern rather than the input length, so not an input-scaling ReDoS) but
    // three overlapping bounded quantifiers trip the PCRE backtrack limit at
    // match time -> pooled parse bails -> logged.
    $pcreRule = [[
        'rule-type' => 'pooled', 'fields' => ['main_id_1'], 'fields-csv' => '',
        'algorithm' => 'none', 'source' => '', 'pattern' => 'A{1,40}A{1,40}A{1,40}9', 'strip' => '',
        'keep-chars' => '', 'id-lengths' => '30', 'id-min-len' => '', 'id-max-len' => '',
        'expected-count' => '', 'block-save' => 'off',
    ]];
    $pcreData = [2 => [351 => ['main_id_1' => str_repeat('A', 28) . '9A']]];
    $m = newModule($pcreRule, $dictionary, $pcreData, 149);
    $oldLimit = ini_get('pcre.backtrack_limit');
    ini_set('pcre.backtrack_limit', '100');
    $m->redcap_save_record(149, '2', 'id_validation_test', 351, null, null, null, 1);
    ini_set('pcre.backtrack_limit', $oldLimit === false ? '1000000' : $oldLimit);
    check('PCRE engine failure logs an unconfigurable entry, not a silent pass',
        count(logsOf($m, 'uvalidate-unconfigurable')) === 1);
    check('PCRE engine failure logs no false invalid', count(invalidLogs($m)) === 0);

    // ---- 12b) multi-format rules audit the mixed pool the browser validates ----
    // The sample-transportation case: GHIT carries no check character, the other
    // three carry ISO 7064 Mod 37,36, and all four arrive in one box. The audit
    // has to reach the same verdict the browser does, or the server logs
    // findings a data collector never saw.
    $mintDash = function ($base) {
        return $base . \INSPIRE\UniversalValidator\CheckCharacter::compute(
            'iso7064_mod37_36',
            \INSPIRE\UniversalValidator\CheckCharacter::applySource(\INSPIRE\UniversalValidator\CheckCharacter::normalize($base, '-', true, true, null), 'normalized_id')
        );
    };
    $FC = 'FC1-0589';
    $SK = $mintDash('SK1-0123');
    $DT = $mintDash('DT1-12345');
    $ST = $mintDash('ST3-77012');
    $altJson = json_encode([
        ['label' => 'GHIT',       'pattern' => 'FC[1-9]-[0-9]{4}',         'algorithm' => 'none',             'lengths' => [8]],
        ['label' => 'START4KIDS', 'pattern' => 'SK[1-5]-[0-9]{4}[0-9A-Z]', 'algorithm' => 'iso7064_mod37_36', 'lengths' => [9]],
        ['label' => 'DARETB',     'pattern' => 'DT[1-2]-[0-9]{5}[0-9A-Z]', 'algorithm' => 'iso7064_mod37_36', 'lengths' => [10]],
        ['label' => 'SCREENTB',   'pattern' => 'ST[1-5]-[0-9]{5}[0-9A-Z]', 'algorithm' => 'iso7064_mod37_36', 'lengths' => [10]],
    ]);
    $altRule = function ($type) use ($altJson) {
        return [[
            'rule-type' => $type, 'fields' => ['main_id_1'], 'fields-csv' => '',
            'algorithm' => '', 'source' => '', 'pattern' => '', 'alternates-json' => $altJson,
            'strip' => '-', 'keep-chars' => '', 'id-lengths' => '', 'id-min-len' => '', 'id-max-len' => '',
            'expected-count' => '', 'block-save' => 'off',
        ]];
    };

    // a clean mixed pool: nothing logged at all
    $m = newModule($altRule('pooled'), $dictionary,
        [2 => [351 => ['main_id_1' => $FC . ' ' . $SK . ' ' . $DT . ' ' . $ST]]], 149);
    $m->redcap_save_record(149, '2', 'id_validation_test', 351, null, null, null, 1);
    check('alternates: a clean mixed pool logs nothing',
        count(invalidLogs($m)) === 0 && count(logsOf($m, 'uvalidate-unconfigurable')) === 0);

    // one mis-scanned START4KIDS member: exactly ONE finding, not four
    $badSK = substr($SK, 0, 5) . ($SK[5] === '9' ? '8' : '9') . substr($SK, 6);
    $m = newModule($altRule('pooled'), $dictionary,
        [2 => [351 => ['main_id_1' => $FC . ' ' . $badSK . ' ' . $DT]]], 149);
    $m->redcap_save_record(149, '2', 'id_validation_test', 351, null, null, null, 1);
    check('alternates: one broken check character logs exactly one finding',
        count(invalidLogs($m)) === 1);

    // the same four formats on a SINGLE field
    $m = newModule($altRule('single'), $dictionary, [2 => [351 => ['main_id_1' => $DT]]], 149);
    $m->redcap_save_record(149, '2', 'id_validation_test', 351, null, null, null, 1);
    check('alternates: a single field accepts a value matching the third format',
        count(invalidLogs($m)) === 0);

    $m = newModule($altRule('single'), $dictionary, [2 => [351 => ['main_id_1' => 'ZZ9-9999']]], 149);
    $m->redcap_save_record(149, '2', 'id_validation_test', 351, null, null, null, 1);
    check('alternates: a single field logs a value matching no format',
        count(invalidLogs($m)) === 1);

    // VAL-11 (review 2026-11-13): a pooled value over the scan cap is not read.
    // The log says that, and does not blame the rule's configuration.
    $m = newModule($altRule('pooled'), $dictionary,
        [2 => [351 => ['main_id_1' => str_repeat($FC . ' ', 20000)]]], 149);
    $m->redcap_save_record(149, '2', 'id_validation_test', 351, null, null, null, 1);
    $un = logsOf($m, 'uvalidate-unconfigurable');
    check('VAL-11: a pooled value over the scan cap is logged as too long, not as a broken rule',
        count($un) === 1 && count(invalidLogs($m)) === 0
        && strpos($un[0][1]['why'], 'longer than the') !== false && strpos($un[0][1]['why'], 'was not checked') !== false
        && strpos($un[0][1]['why'], 'uncompilable') === false);

    // reason precedence: a SHAPE that matched but whose check failed is a
    // check-character finding, not a format one - that is what keeps the scan
    // catalogue and the browser wording saying the same thing.
    $vcfg = [
        'algorithm' => 'iso7064_mod37_36', 'source' => 'normalized_id', 'strip' => '-',
        'alternates' => json_decode($altJson, true),
    ];
    check('alternates: shape matched + check failed -> reason "check-character"',
        \INSPIRE\UniversalValidator\CheckCharacter::validateSingleField($vcfg, $badSK) === ['ok' => false, 'reason' => 'check-character']);
    check('alternates: nothing matched -> reason "format"',
        \INSPIRE\UniversalValidator\CheckCharacter::validateSingleField($vcfg, 'ZZ9-9999') === ['ok' => false, 'reason' => 'format']);
    check('alternates: the format-only family is accepted with no check run',
        \INSPIRE\UniversalValidator\CheckCharacter::validateSingleField($vcfg, $FC) === ['ok' => true, 'reason' => 'valid']);
    // VAL-1 (review 2026-10-21): outside printable ASCII the server used to
    // fail OPEN, returning "valid" before any pattern or check ran. The
    // browser blocks this value (no alternate's shape matches), so the
    // server now files the same format finding.
    check('alternates: a non-ASCII value that matches no shape is a format finding',
        \INSPIRE\UniversalValidator\CheckCharacter::validateSingleField($vcfg, "FC1-05\xC3\xA989") === ['ok' => false, 'reason' => 'format']);

    // M-02 (review 2026-08-27): an algorithm this engine does not implement is a
    // CONFIGURATION problem. Unguarded, compute() throws inside validateId and
    // reads back as a failed check - a false finding against a good ID. The
    // pooled twin has refused it since the rewrite (COR-002).
    $unkCfg = ['algorithm' => 'iso7064_mod37_36', 'source' => 'normalized_id', 'strip' => '-',
               'alternates' => [['pattern' => 'SK[1-5]-[0-9]{4}[0-9A-Z]', 'algorithm' => 'sha256_thing']]];
    check('M-02: an unknown alternate algorithm is unconfigurable, not a check failure',
        \INSPIRE\UniversalValidator\CheckCharacter::validateSingleField($unkCfg, 'SK1-0123D')
        === ['ok' => true, 'reason' => 'unconfigurable']);
    check('M-02: the pooled twin agrees',
        \INSPIRE\UniversalValidator\CheckCharacter::validatePooledField(
            array_merge($unkCfg, ['alternates' => [['pattern' => 'SK[1-5]-[0-9]{4}[0-9A-Z]',
                'algorithm' => 'sha256_thing', 'lengths' => [9]]]]), 'SK1-0123D')['reason'] === 'unconfigurable');

    // VAL-1 / VAL-3 through the real save hook: the audit judges the value the
    // browser judged (trimmed the same way) and never passes a value it could
    // not check. tests/value_parity_* hold the full row set.
    $parDict = [
        'record_id' => ['field_type' => 'text', 'field_annotation' => '', 'form_name' => 'f'],
        'sid'       => ['field_type' => 'text', 'field_annotation' => '@UVALIDATE', 'form_name' => 'f'],
        'fdot'      => ['field_type' => 'text', 'form_name' => 'f',
                        'field_annotation' => '@UVALIDATE={"algorithm":"none","pattern":"FC.[0-9]{4}","strip":""}'],
    ];
    $parSave = function (array $values) use ($parDict) {
        $m = newModule([], $parDict, [7 => [351 => array_merge(['record_id' => '7'], $values)]], 149);
        $m->redcap_save_record(149, '7', 'f', 351, null, null, null, 1);
        return $m;
    };
    $m = $parSave(['sid' => "FC1-0589C\r\n"]);
    check('VAL-3: a good ID with a trailing newline logs nothing', count($m->logCalls) === 0);
    $m = $parSave(['sid' => " \n\t"]);
    check('VAL-3: a whitespace-only value is blank, as the browser treats it', count($m->logCalls) === 0);
    $m = $parSave(['sid' => "FC1-0589\u{0421}"]);
    $logs = invalidLogs($m);
    check('VAL-1: a Cyrillic look-alike is logged as a failed check, not passed',
        count($logs) === 1 && $logs[0][1]['field'] === 'sid' && $logs[0][1]['reason'] === 'check-character');
    $m = $parSave(['sid' => "\u{FEFF}FC1-0589D"]);
    check('VAL-1: a bad ID behind a byte-order mark is logged', count(invalidLogs($m)) === 1);
    $m = $parSave(['fdot' => "FC\r1234"]);
    $unc = logsOf($m, 'uvalidate-unconfigurable');
    check('VAL-1: a value the two regex engines read differently is reported for a manual check',
        count(invalidLogs($m)) === 0 && count($unc) === 1
        && strpos($unc[0][1]['why'], 'check the value by hand') !== false);
    $m = $parSave(['fdot' => "FC\u{00E9}1234"]);
    check('VAL-1: "." against a BMP letter is judged, not reported', count($m->logCalls) === 0);

    // ---- 13) per-rule isolation: a failure while auditing one rule must not
    //           stop later rules. Simulated by a log backend that throws on the
    //           FIRST detection write (rule 1's invalid field); the annotation
    //           rule after it must still be audited and logged. ----
    $m = new FlakyLogModule();
    $m->subSettings = $dialogRules;
    $m->projectSettings = ['log-values' => ''];
    $m->projectIdReturn = 149;
    $m->failFirstDetectionLog = true;
    \REDCap::$dictionary = $dictionary;
    \REDCap::$data = $classicData;
    \REDCap::$dataThrows = false;
    $m->redcap_save_record(149, '2', 'id_validation_test', 351, null, null, null, 1);
    check('later rules still audited after one rule fails', in_array('main_id_tag', loggedFields($m), true));
    $stageErrs = logsOf($m, 'uvalidate-audit-error');
    check('the failed rule leaves a per-rule audit-error entry',
        count($stageErrs) === 1 && strpos($stageErrs[0][1]['stage'], 'rule 1') === 0);

    // non-scalar stored settings values are discarded, never warnings/poison
    $weirdRules = [[
        'rule-type' => 'single', 'fields' => ['main_id_1'], 'fields-csv' => '',
        'algorithm' => 'iso7064_mod37_36', 'source' => '', 'pattern' => '', 'strip' => ['not', 'a', 'string'],
        'keep-chars' => '', 'id-lengths' => '', 'id-min-len' => '', 'id-max-len' => '',
        'expected-count' => '', 'block-save' => 'off',
    ]];
    $m = newModule($weirdRules, $dictionary, $classicData, 149);
    $m->redcap_save_record(149, '2', 'id_validation_test', 351, null, null, null, 1);
    check('non-scalar stored setting is ignored, rule still audits (default strip)',
        in_array('main_id_1', loggedFields($m), true));

    // ---- 14) a non-ASCII value on a format rule is format-audited (VAL-1) ----
    // This used to pin COR-004's fail-open. The browser blocks the value
    // ("expected digit"), so passing it here was the audit/browser split.
    $regexRule = [[
        'rule-type' => 'single', 'fields' => ['main_id_1'], 'fields-csv' => '',
        'algorithm' => 'none', 'source' => '', 'pattern' => 'FC[0-9]{4}', 'strip' => '',
        'keep-chars' => '', 'id-lengths' => '', 'id-min-len' => '', 'id-max-len' => '',
        'expected-count' => '', 'block-save' => 'off',
    ]];
    $uniData = [2 => [351 => ['main_id_1' => "FC12\u{0663}4"]]]; // Arabic-Indic digit
    $m = newModule($regexRule, $dictionary, $uniData, 149);
    $m->redcap_save_record(149, '2', 'id_validation_test', 351, null, null, null, 1);
    $logs = invalidLogs($m);
    check('an Arabic-Indic digit is a format finding, as the browser says',
        count($logs) === 1 && $logs[0][1]['reason'] === 'format');

    // ---- 15) COR-003: a dialog rule on a non-text field becomes a config error ----
    $ddRadio = $dictionary;
    $ddRadio['gender'] = ['field_type' => 'radio', 'field_annotation' => '', 'form_name' => 'id_validation_test'];
    $radioRule = [[
        'rule-type' => 'single', 'fields' => ['gender'], 'fields-csv' => '',
        'algorithm' => 'iso7064_mod37_36', 'source' => '', 'pattern' => '', 'strip' => '',
        'keep-chars' => '', 'id-lengths' => '', 'id-min-len' => '', 'id-max-len' => '',
        'expected-count' => '', 'block-save' => 'off',
    ]];
    $m = newModule($radioRule, $ddRadio, $classicData, 149);
    ob_start();
    $m->redcap_data_entry_form_top(149, '1', 'id_validation_test', 351, null, 1);
    $html = ob_get_clean();
    check('non-text picker field surfaces a config error',
        strpos($html, 'only Text and Notes fields') !== false);

    // A stored dialog row naming a mode the dialog has no boxes for
    // (php/modes.json "dialog": false) is refused, naming the action tag.
    $choicesRow = [[
        'rule-type' => 'choices', 'fields' => ['gender'], 'fields-csv' => '',
        'when' => "[main_id_1]='x'", 'block-save' => 'off',
    ]];
    $m = newModule($choicesRow, $ddRadio, $classicData, 149);
    ob_start();
    $m->redcap_data_entry_form_top(149, '1', 'id_validation_test', 351, null, 1);
    $html = ob_get_clean();
    check('a dialog row of a tag-only mode surfaces a config error naming the tag',
        strpos($html, 'cannot be set up in this dialog') !== false && strpos($html, '@UVCHOICES') !== false);

    // ---- 16) validateSettings: the save-time gate ----
    $m = newModule([], $dictionary, [], 149);
    $m->projectIdReturn = 149;
    $flat = [
        'rules'      => [true, true],
        'rule-type'  => ['single', 'pooled'],
        'fields'     => [['main_id_1'], ['main_id_2']],
        'fields-csv' => ['', ''],
        'algorithm'  => ['iso7064_mod37_36', 'none'],
        'source'     => ['', ''],
        'pattern'    => ['', '(a|aa)+'],
        'strip'      => ['', ''],
        'keep-chars' => ['', ''],
        'id-lengths' => ['', ''],
        'id-min-len' => ['', ''],
        'id-max-len' => ['', ''],
        'expected-count' => ['', ''],
        'block-save' => ['off', 'off'],
    ];
    $msg = $m->validateSettings($flat);
    check('validateSettings rejects a catastrophic pattern at save time',
        is_string($msg) && strpos($msg, 'Rule 2') !== false && strpos($msg, 'backtracking') !== false);
    $flat['pattern'][1] = 'FC[0-9]{4}';
    check('validateSettings passes a sound rule set', $m->validateSettings($flat) === null);
    $flat['id-max-len'] = ['', '200'];
    $msg = $m->validateSettings($flat);
    check('validateSettings rejects lengths beyond the work cap', is_string($msg) && strpos($msg, '64') !== false);
    check('validateSettings ignores non-rule settings shapes', $m->validateSettings(['enabled' => true]) === null);

    // ---- 16b) a settings-DIALOG rule may use an algorithm SHORTHAND ----
    // settingRowToRule canonicalizes the algorithm (UniversalValidator.php) before
    // the whitelist check, exactly as the annotation channel does — so "9710"
    // resolves to iso7064_mod97_10 and the save-time gate accepts it. Without that
    // canonicalization the gate would reject the shorthand as an unknown algorithm.
    // (The dialog dropdown stores canonical names, so this guards the hand-edited
    // setting / future free-text field the code comment promises to support, and
    // locks the dialog-channel line the shorthand tests otherwise never drive.)
    $synFlat = [
        'rules'      => [true],
        'rule-type'  => ['single'],
        'fields'     => [['main_id_1']],
        'fields-csv' => [''],
        'algorithm'  => ['9710'],            // shorthand for iso7064_mod97_10
        'source'     => [''],
        'pattern'    => [''],
        'strip'      => [''],
        'keep-chars' => [''],
        'id-lengths' => [''],
        'id-min-len' => [''],
        'id-max-len' => [''],
        'expected-count' => [''],
        'block-save' => ['off'],
    ];
    check('validateSettings accepts an algorithm shorthand (dialog channel canonicalizes)',
        $m->validateSettings($synFlat) === null);
    $synFlat['algorithm'] = ['bogus99'];     // genuinely unknown -> still rejected
    check('validateSettings still rejects a truly unknown algorithm',
        is_string($m->validateSettings($synFlat)));

    // ---- 17) an @UVALIDATE algorithm shorthand is resolved and audited server-side ----
    // @UVALIDATE=3736 must behave exactly like the canonical iso7064_mod37_36 on
    // the audit path, and the log must record the canonical name (not "3736").
    $synDd = [
        'record_id' => ['field_type' => 'text', 'field_annotation' => '', 'form_name' => 'f'],
        'syn_id'    => ['field_type' => 'text', 'field_annotation' => '@UVALIDATE=3736', 'form_name' => 'f'],
    ];
    $synData = [2 => [351 => ['syn_id' => '1ABC-00002E']]]; // invalid check under mod37,36
    $m = newModule([], $synDd, $synData, 149);
    $m->redcap_save_record(149, '2', 'f', 351, null, null, null, 1);
    check('algorithm shorthand @UVALIDATE=3736 is audited', in_array('syn_id', loggedFields($m), true));
    $synLog = invalidLogs($m);
    check('shorthand audit logs the CANONICAL algorithm name',
        $synLog && $synLog[0][1]['algorithm'] === 'iso7064_mod37_36');

    // ---- 18) "when" conditions gate the server audit ----
    $whenDict = [
        'record_id' => ['field_type' => 'text', 'field_annotation' => '', 'form_name' => 'f'],
        'sid'       => ['field_type' => 'text', 'field_annotation' => '', 'form_name' => 'f'],
        'stype'     => ['field_type' => 'radio', 'field_annotation' => '', 'form_name' => 'f',
                        'select_choices_or_calculations' => '1, Sputum | 2, Blood'],
        'consent'   => ['field_type' => 'checkbox', 'field_annotation' => '', 'form_name' => 'f',
                        'select_choices_or_calculations' => '0, Verbal | 1, Written'],
        'elig'      => ['field_type' => 'text', 'field_annotation' => '', 'form_name' => 'other_form'],
    ];
    function whenRule($when) {
        return [[
            'rule-type' => 'single', 'fields' => ['sid'], 'fields-csv' => '', 'when' => $when,
            'algorithm' => 'iso7064_mod37_36', 'source' => '', 'pattern' => '', 'strip' => '',
            'keep-chars' => '', 'id-lengths' => '', 'id-min-len' => '', 'id-max-len' => '',
            'expected-count' => '', 'block-save' => 'off',
        ]];
    }
    $badSid = '1ABC-00002E'; // invalid mod37,36 check

    // condition FALSE -> the invalid value is NOT logged (and not "unconfigurable" either)
    $m = newModule(whenRule("[stype]='2'"), $whenDict, [2 => [351 => ['sid' => $badSid, 'stype' => '1']]], 149);
    $m->redcap_save_record(149, '2', 'f', 351, null, null, null, 1);
    check('when false: invalid value is NOT audited', count(invalidLogs($m)) === 0);
    check('when false: no unconfigurable entry', count(logsOf($m, 'uvalidate-unconfigurable')) === 0);

    // condition TRUE -> logged as usual, and the ref rode the ONE getData call
    $m = newModule(whenRule("[stype]='2'"), $whenDict, [2 => [351 => ['sid' => $badSid, 'stype' => '2']]], 149);
    $m->redcap_save_record(149, '2', 'f', 351, null, null, null, 1);
    check('when true: invalid value IS audited', in_array('sid', loggedFields($m), true));
    check('condition ref is part of the single getData read',
        \REDCap::$lastGetDataParams && in_array('stype', \REDCap::$lastGetDataParams['fields'], true));

    // checkbox refs arrive as code=>0/1 arrays from getData and resolve '1'/'0'
    $m = newModule(whenRule("[consent(1)]='1'"), $whenDict,
        [2 => [351 => ['sid' => $badSid, 'consent' => ['0' => '0', '1' => '1']]]], 149);
    $m->redcap_save_record(149, '2', 'f', 351, null, null, null, 1);
    check('checkbox ref checked: rule audited', in_array('sid', loggedFields($m), true));
    $m = newModule(whenRule("[consent(1)]='1'"), $whenDict,
        [2 => [351 => ['sid' => $badSid, 'consent' => ['0' => '1', '1' => '0']]]], 149);
    $m->redcap_save_record(149, '2', 'f', 351, null, null, null, 1);
    check('checkbox ref unchecked: rule skipped', count(invalidLogs($m)) === 0);

    // a ref on ANOTHER instrument is still read and honored (refs are not form-filtered)
    $m = newModule(whenRule("[elig]='yes'"), $whenDict,
        [2 => [351 => ['sid' => $badSid, 'elig' => 'yes']]], 149);
    $m->redcap_save_record(149, '2', 'f', 351, null, null, null, 1);
    check('off-instrument ref gates the rule (true case)', in_array('sid', loggedFields($m), true));
    // a missing ref value evaluates as '' -> condition false here -> skipped
    $m = newModule(whenRule("[elig]='yes'"), $whenDict, [2 => [351 => ['sid' => $badSid]]], 149);
    $m->redcap_save_record(149, '2', 'f', 351, null, null, null, 1);
    check('missing ref value evaluates as empty (rule skipped)', count(invalidLogs($m)) === 0);

    // a when-less rule behaves exactly as before (regression guard for the new plumbing)
    $m = newModule(whenRule(''), $whenDict, [2 => [351 => ['sid' => $badSid]]], 149);
    $m->redcap_save_record(149, '2', 'f', 351, null, null, null, 1);
    check('blank when box: rule audits unconditionally', in_array('sid', loggedFields($m), true));

    // an unparseable when never reaches the audit: every channel turns it into a
    // config-error rule, which the audit skips wholesale (client shows the error)
    $m = newModule(whenRule("datediff([a],[b],'d')>3"), $whenDict, [2 => [351 => ['sid' => $badSid]]], 149);
    $m->redcap_save_record(149, '2', 'f', 351, null, null, null, 1);
    check('unparseable when -> config-error rule -> no invalid log', count(invalidLogs($m)) === 0);

    // ---- 19) "when" carriage + save-time gate on the dialog channel ----
    // the condition travels into the injected client config verbatim
    $m = newModule(whenRule("[stype]='2'"), $whenDict, [], 149);
    ob_start();
    $m->redcap_data_entry_form_top(149, '1', 'f', 351, null, 1);
    $html = ob_get_clean();
    $cfg = null;
    if (preg_match('#application/json" id="inspire-validator-config">(.*?)</script>#s', $html, $mm)) {
        $cfg = json_decode($mm[1], true);
    }
    $sidRule = null;
    if ($cfg && isset($cfg['rules'])) {
        foreach ($cfg['rules'] as $r) { if (isset($r['fields']) && $r['fields'] === ['sid']) { $sidRule = $r; break; } }
    }
    check('when reaches the injected client config', $sidRule && isset($sidRule['when']) && $sidRule['when'] === "[stype]='2'");

    // validateSettings (save-time gate) rejects bad conditions before storage
    $m = newModule([], $whenDict, [], 149);
    $wFlat = [
        'rules'      => [true],
        'rule-type'  => ['single'],
        'fields'     => [['sid']],
        'fields-csv' => [''],
        'when'       => ["[stype]="],
        'algorithm'  => ['iso7064_mod37_36'],
        'source'     => [''],
        'pattern'    => [''],
        'strip'      => [''],
        'keep-chars' => [''],
        'id-lengths' => [''],
        'id-min-len' => [''],
        'id-max-len' => [''],
        'expected-count' => [''],
        'block-save' => ['off'],
    ];
    $msg = $m->validateSettings($wFlat);
    check('validateSettings rejects a malformed when', is_string($msg) && strpos($msg, '"when"') !== false);
    $wFlat['when'] = ["[nosuch]='1'"];
    $msg = $m->validateSettings($wFlat);
    check('validateSettings rejects a when referencing an unknown field',
        is_string($msg) && strpos($msg, 'not a field') !== false);
    $wFlat['when'] = ["[consent]='1'"];
    $msg = $m->validateSettings($wFlat);
    check('validateSettings demands a checkbox (code)', is_string($msg) && strpos($msg, 'is a checkbox') !== false);
    $wFlat['when'] = ["[consent(9)]='1'"];
    $msg = $m->validateSettings($wFlat);
    check('validateSettings rejects an unknown checkbox code',
        is_string($msg) && strpos($msg, 'no choice code') !== false);
    $wFlat['when'] = ["[stype(1)]='1'"];
    $msg = $m->validateSettings($wFlat);
    check('validateSettings rejects a (code) on a non-checkbox',
        is_string($msg) && strpos($msg, 'only checkbox fields') !== false);
    $wFlat['when'] = ["[stype]='2' and [consent(1)]='1'"];
    check('validateSettings passes a sound conditional rule', $m->validateSettings($wFlat) === null);

    // ---- 20) annotation channel: dictionary ref checks surface on the field ----
    $annDict = $whenDict;
    $annDict['tagged'] = ['field_type' => 'text', 'form_name' => 'f',
        'field_annotation' => '@UVALIDATE={"when":"[ghost]=\'1\'"}'];
    $m = newModule([], $annDict, [], 149);
    ob_start();
    $m->redcap_data_entry_form_top(149, '1', 'f', 351, null, 1);
    $html = ob_get_clean();
    check('annotation when with an unknown ref -> visible config error',
        strpos($html, 'not a field in this project') !== false);
    // an @UVASSERT test with an unknown ref names "assert", not "when"
    $annDict['tagged']['field_annotation'] = "@UVASSERT=[ghost]='1' and [stype]='2'";
    $m = newModule([], $annDict, [], 149);
    ob_start();
    $m->redcap_data_entry_form_top(149, '1', 'f', 351, null, 1);
    $html = ob_get_clean();
    // the page carries the message as JSON with quotes written "
    check('annotation assert with an unknown ref names the "assert" condition, read whole',
        strpos($html, substr(json_encode('the "assert" condition references "[ghost]"', JSON_HEX_QUOT), 1, -1)) !== false);
    // and a sound annotation condition still gates the audit end-to-end
    $annDict['tagged']['field_annotation'] = '@UVALIDATE={"when":"[stype]=\'2\'"}';
    $m = newModule([], $annDict, [2 => [351 => ['tagged' => $badSid, 'stype' => '1']]], 149);
    $m->redcap_save_record(149, '2', 'f', 351, null, null, null, 1);
    check('annotation when false: tagged field not audited', count(invalidLogs($m)) === 0);
    $m = newModule([], $annDict, [2 => [351 => ['tagged' => $badSid, 'stype' => '2']]], 149);
    $m->redcap_save_record(149, '2', 'f', 351, null, null, null, 1);
    check('annotation when true: tagged field audited', in_array('tagged', loggedFields($m), true));

    // ---- 21) SEC-005: conditions are folded, record values never reach the page ----
    // In $whenDict, stype/consent live on the rendered form "f"; elig lives on
    // "other_form". A condition over elig cannot be resolved in the browser —
    // and elig's VALUE must never be shipped there (a survey respondent, or a
    // user without rights to other_form, can read anything the page carries).
    function pageCfg($m, $ctx, $record, $instrument) {
        ob_start();
        if ($ctx === 'survey') $m->redcap_survey_page_top(149, $record, $instrument, 351, null, 'h', null, 1);
        else $m->redcap_data_entry_form_top(149, $record, $instrument, 351, null, 1);
        $html = ob_get_clean();
        if (!preg_match('#application/json" id="inspire-validator-config">(.*?)</script>#s', $html, $mm)) return null;
        return ['html' => $html, 'raw' => $mm[1], 'cfg' => json_decode($mm[1], true)];
    }
    function ruleFor($p, $field) {
        if (!$p || empty($p['cfg']['rules'])) return null;
        foreach ($p['cfg']['rules'] as $r) {
            if (isset($r['fields']) && in_array($field, $r['fields'], true)) return $r;
        }
        return null;
    }
    $SECRET = 'ELIGIBLE_PATIENT_042';
    $foldRule = whenRule("[stype]='2' or [consent(1)]='1' or [elig]='" . $SECRET . "'");
    $foldData = [2 => [351 => [
        'sid'     => '2XYZ-K93B7I',
        'stype'   => '1',
        'consent' => ['0' => '1', '1' => '0'], // sequential numeric codes
        'elig'    => $SECRET,
    ]]];
    $p = pageCfg(newModule($foldRule, $whenDict, $foldData, 149), 'form', '2', 'f');
    check('no whenValues snapshot is emitted at all', $p && !isset($p['cfg']['whenValues']));
    $r = ruleFor($p, 'sid');
    check('the rule ships a folded whenAst', $r && isset($r['whenAst']) && is_array($r['whenAst']));
    // Nobody is signed in here, so no one may be told what [elig] holds: the
    // rule is left to the check after the save (ASSERT-2).
    $enc = json_encode($r['whenAst'] ?? null);
    check('a condition on a field nobody here may read: the rule is left to the save', !empty($r['deferred']) && $enc === '["const",true]');
    check('off-form ref is GONE from the shipped AST', strpos($enc, '"elig"') === false);
    // With the field shared by the project a survey page is told its answer.
    // [stype] and [consent(1)] are on this form -> stay live refs (the browser
    // reads them); [elig] is not -> folded to the boolean it evaluates to.
    $p = pageCfg(newModule($foldRule, $whenDict, $foldData, 149, false, ['log-values' => '', 'shared-reference-fields' => 'elig']), 'survey', '2', 'f');
    $enc = json_encode(ruleFor($p, 'sid')['whenAst'] ?? null);
    check('on-form refs stay live in the folded AST',
        strpos($enc, '["ref","stype",null]') !== false && strpos($enc, '["ref","consent","1"]') !== false);
    check('off-form comparison is folded to a constant', strpos($enc, '["const",true]') !== false);
    check('the shared field\'s name and value are not in the page', strpos($enc, '"elig"') === false && $p && strpos($p['html'], $SECRET) === false);

    // survey pages carry the same folded shape and no values either
    $p = pageCfg(newModule($foldRule, $whenDict, $foldData, 149), 'survey', '2', 'f');
    $r = ruleFor($p, 'sid');
    check('survey page: no whenValues', $p && !isset($p['cfg']['whenValues']));
    check('survey page: folded AST shipped', $r && isset($r['whenAst']));

    // the record's actual values appear NOWHERE in the emitted page (the
    // condition's own literals are designer config and may of course appear)
    foreach (['form', 'survey'] as $ctx) {
        $p = pageCfg(newModule(whenRule("[elig]<>''"), $whenDict, $foldData, 149), $ctx, '2', 'f');
        check($ctx . ' page: the off-form record value is not in the page',
            $p && strpos($p['html'], $SECRET) === false);
    }

    // a brand-new record: nothing to read, off-form comparisons fold against ''
    $p = pageCfg(newModule($foldRule, $whenDict, $foldData, 149, false, ['log-values' => '', 'shared-reference-fields' => 'elig']), 'survey', null, 'f');
    $r = ruleFor($p, 'sid');
    check('null record: still no whenValues', $p && !isset($p['cfg']['whenValues']));
    check('null record: off-form comparison folds to false (empty value)',
        $r && strpos(json_encode($r['whenAst']), '["const",false]') !== false);

    // rules without when: no folding work and no extra getData at render time
    $m = newModule($dialogRules, $dictionary, $classicData, 149);
    $p = pageCfg($m, 'form', '2', 'id_validation_test');
    check('when-less rules: no whenAst', $p && !isset(ruleFor($p, 'main_id_1')['whenAst']));
    check('when-less rules: no render-time getData', \REDCap::$lastGetDataParams === null);

    // a condition over ONLY on-form fields needs no values read either
    $m = newModule(whenRule("[stype]='2'"), $whenDict, $foldData, 149);
    $p = pageCfg($m, 'form', '2', 'f');
    $r = ruleFor($p, 'sid');
    check('on-form-only condition keeps its ref live',
        $r && strpos(json_encode($r['whenAst']), '["ref","stype",null]') !== false);
    check('on-form-only condition ships no constant',
        $r && strpos(json_encode($r['whenAst']), '"const"') === false);

    // ---- 22) suggestFix: dialog checkbox carriage into the injected config ----
    function sfRule($sf) {
        $row = [
            'rule-type' => 'single', 'fields' => ['sid'], 'fields-csv' => '',
            'algorithm' => 'iso7064_mod37_36', 'source' => '', 'pattern' => '', 'strip' => '',
            'keep-chars' => '', 'id-lengths' => '', 'id-min-len' => '', 'id-max-len' => '',
            'expected-count' => '', 'block-save' => 'off',
        ];
        if ($sf !== null) $row['suggest-fix'] = $sf;
        return [$row];
    }
    function injectedRuleFor($m, $field) {
        // A designer's page: it lists every configuration error (LIVE-4).
        if ($m->userReturn === null) $m->userReturn = new \ExternalModules\TestDesigner(true);
        ob_start();
        $m->redcap_data_entry_form_top(149, '2', 'f', 351, null, 1);
        $html = ob_get_clean();
        if (!preg_match('#application/json" id="inspire-validator-config">(.*?)</script>#s', $html, $mm)) return null;
        $cfg = json_decode($mm[1], true);
        if (!$cfg || !isset($cfg['rules'])) return null;
        foreach ($cfg['rules'] as $r) {
            if (isset($r['fields']) && in_array($field, $r['fields'], true)) return $r;
        }
        return null;
    }
    $m = newModule(sfRule(true), $whenDict, [], 149);
    $r = injectedRuleFor($m, 'sid');
    check('suggest-fix checkbox (bool true) carries suggestFix:true', $r && isset($r['suggestFix']) && $r['suggestFix'] === true);
    $m = newModule(sfRule('true'), $whenDict, [], 149);
    $r = injectedRuleFor($m, 'sid');
    check('suggest-fix checkbox (string "true") carries suggestFix:true', $r && isset($r['suggestFix']) && $r['suggestFix'] === true);
    $m = newModule(sfRule(null), $whenDict, [], 149);
    $r = injectedRuleFor($m, 'sid');
    check('no checkbox -> rule carries NO suggestFix key (engine default off)', $r && !isset($r['suggestFix']));
    // the engine-level default (hint absent without opt-in) is locked client-side by a11y_dom_js

    // ---- 23) branched validation: the audit picks the active branch ----
    function branchRow($algo, $when) {
        return [
            'rule-type' => 'single', 'fields' => ['sid'], 'fields-csv' => '', 'when' => $when,
            'algorithm' => $algo, 'source' => '', 'pattern' => '', 'strip' => '',
            'keep-chars' => '', 'id-lengths' => '', 'id-min-len' => '', 'id-max-len' => '',
            'expected-count' => '', 'block-save' => 'off',
        ];
    }
    $branchRules = [branchRow('verhoeff', "[stype]='1'"), branchRow('iso7064_mod37_36', "[stype]='2'")];
    $badVerhoeff = '2364'; // verhoeff check digit for 236 is 3

    // stype=2 -> the mod37,36 branch audits (and its ref rode the one getData)
    $m = newModule($branchRules, $whenDict, [2 => [351 => ['sid' => $badSid, 'stype' => '2']]], 149);
    $m->redcap_save_record(149, '2', 'f', 351, null, null, null, 1);
    $logs = invalidLogs($m);
    check('branch 2 active: audited under its algorithm',
        count($logs) === 1 && $logs[0][1]['algorithm'] === 'iso7064_mod37_36' && $logs[0][1]['field'] === 'sid');
    check('branch refs ride the single getData',
        \REDCap::$lastGetDataParams && in_array('stype', \REDCap::$lastGetDataParams['fields'], true));

    // stype=1 -> the verhoeff branch audits the same field
    $m = newModule($branchRules, $whenDict, [2 => [351 => ['sid' => $badVerhoeff, 'stype' => '1']]], 149);
    $m->redcap_save_record(149, '2', 'f', 351, null, null, null, 1);
    $logs = invalidLogs($m);
    check('branch 1 active: audited under verhoeff',
        count($logs) === 1 && $logs[0][1]['algorithm'] === 'verhoeff');

    // neither condition true, no else -> the field is inert (no logs of any kind)
    $m = newModule($branchRules, $whenDict, [2 => [351 => ['sid' => $badSid, 'stype' => '9']]], 149);
    $m->redcap_save_record(149, '2', 'f', 351, null, null, null, 1);
    check('no branch active, no else: inert',
        count(invalidLogs($m)) === 0 && count(logsOf($m, 'uvalidate-unconfigurable')) === 0);

    // an unconditional sibling becomes the ELSE branch
    $elseRules = [branchRow('verhoeff', "[stype]='1'"), branchRow('iso7064_mod37_36', '')];
    $m = newModule($elseRules, $whenDict, [2 => [351 => ['sid' => $badSid, 'stype' => '9']]], 149);
    $m->redcap_save_record(149, '2', 'f', 351, null, null, null, 1);
    $logs = invalidLogs($m);
    check('else branch fires when no condition is true',
        count($logs) === 1 && $logs[0][1]['algorithm'] === 'iso7064_mod37_36');
    $m = newModule($elseRules, $whenDict, [2 => [351 => ['sid' => $badVerhoeff, 'stype' => '1']]], 149);
    $m->redcap_save_record(149, '2', 'f', 351, null, null, null, 1);
    $logs = invalidLogs($m);
    check('a true condition beats the else', count($logs) === 1 && $logs[0][1]['algorithm'] === 'verhoeff');

    // overlapping conditions both true -> conflict logged, nothing validated
    $overlapRules = [branchRow('verhoeff', "[stype]<>'9'"), branchRow('iso7064_mod37_36', "[elig]='yes'")];
    $m = newModule($overlapRules, $whenDict, [2 => [351 => ['sid' => $badSid, 'stype' => '1', 'elig' => 'yes']]], 149);
    $m->redcap_save_record(149, '2', 'f', 351, null, null, null, 1);
    $unc = logsOf($m, 'uvalidate-unconfigurable');
    check('branch conflict -> one unconfigurable entry naming both conditions',
        count($unc) === 1 && strpos($unc[0][1]['why'], 'branch conflict') !== false
        && strpos($unc[0][1]['why'], "[stype]<>'9'") !== false);
    check('branch conflict -> no invalid log (never a guessed algorithm)', count(invalidLogs($m)) === 0);

    // the branch rule reaches the client with branches, each carrying its own
    // folded condition (SEC-005) — never a value
    $m = newModule($branchRules, $whenDict, [2 => [351 => ['sid' => '2XYZ-K93B7I', 'stype' => '2']]], 149);
    $r = injectedRuleFor($m, 'sid');
    check('client receives the branch rule', $r && isset($r['branches']) && count($r['branches']) === 2
        && !isset($r['when']) && !isset($r['algorithm']));
    check('every branch ships a folded whenAst',
        $r && isset($r['branches'][0]['whenAst'], $r['branches'][1]['whenAst']));
    check('branch conditions over an on-form field stay live refs',
        $r && strpos(json_encode($r['branches'][0]['whenAst']), '["ref","stype",null]') !== false);
    // an off-form branch condition folds; its value never ships. The literal
    // ("ELIGIBLE") is the designer's own text and may appear in the page — the
    // RECORD's value ("SEEKRET") must not, so the two are kept distinct here.
    $offRules = [branchRow('verhoeff', "[elig]='ELIGIBLE'"), branchRow('iso7064_mod37_36', "[stype]='2'")];
    $offData = [2 => [351 => ['sid' => '2XYZ-K93B7I', 'elig' => 'SEEKRET']]];
    $m = newModule($offRules, $whenDict, $offData, 149);
    $r = injectedRuleFor($m, 'sid');
    check('off-form branch condition nobody here may read: no branch is chosen, whatever it holds (got ' . json_encode($r) . ')',
        $r && !empty($r['deferred']) && json_encode($r['branches'][0]['whenAst']) === '["const",true]');
    ob_start();
    $m2 = newModule($offRules, $whenDict, $offData, 149);
    $m2->redcap_data_entry_form_top(149, '2', 'f', 351, null, 1);
    $html = ob_get_clean();
    check('off-form branch value is not in the page', strpos($html, 'SEEKRET') === false);

    // annotation channel: TWO tags on one field become a working branch rule
    $annDict2 = $whenDict;
    $annDict2['tag2'] = ['field_type' => 'text', 'form_name' => 'f',
        'field_annotation' => '@UVALIDATE={"algorithm":"verhoeff","when":"[stype]=\'1\'"} '
            . '@UVALIDATE={"algorithm":"iso7064_mod37_36","when":"[stype]=\'2\'"}'];
    $m = newModule([], $annDict2, [2 => [351 => ['tag2' => $badSid, 'stype' => '2']]], 149);
    $m->redcap_save_record(149, '2', 'f', 351, null, null, null, 1);
    $logs = invalidLogs($m);
    check('two-tag annotation: active branch audits the field',
        count($logs) === 1 && $logs[0][1]['field'] === 'tag2' && $logs[0][1]['algorithm'] === 'iso7064_mod37_36');

    // cross-channel sharing (dialog + annotation) is a legal branch rule
    $xDict = $whenDict;
    $xDict['sid']['field_annotation'] = '@UVALIDATE={"algorithm":"iso7064_mod37_36","when":"[stype]=\'2\'"}';
    $m = newModule([branchRow('verhoeff', "[stype]='1'")], $xDict, [2 => [351 => ['sid' => $badSid, 'stype' => '2']]], 149);
    $m->redcap_save_record(149, '2', 'f', 351, null, null, null, 1);
    $logs = invalidLogs($m);
    check('dialog + annotation sharing one field works as branches',
        count($logs) === 1 && $logs[0][1]['algorithm'] === 'iso7064_mod37_36');

    // ---- 24) validateSettings: cross-rule sharing legality at save time ----
    function twoRuleFlat($when1, $when2, $type2 = 'single') {
        return [
            'rules'      => [true, true],
            'rule-type'  => ['single', $type2],
            'fields'     => [['sid'], ['sid']],
            'fields-csv' => ['', ''],
            'when'       => [$when1, $when2],
            'algorithm'  => ['verhoeff', 'iso7064_mod37_36'],
            'source'     => ['', ''],
            'suggest-fix' => ['', ''],
            'pattern'    => ['', ''],
            'strip'      => ['', ''],
            'keep-chars' => ['', ''],
            'id-lengths' => ['', ''],
            'id-min-len' => ['', ''],
            'id-max-len' => ['', ''],
            'expected-count' => ['', ''],
            'block-save' => ['off', 'off'],
        ];
    }
    $m = newModule([], $whenDict, [], 149);
    $msg = $m->validateSettings(twoRuleFlat('', ''));
    check('save gate: two unconditional rules on one field rejected, rows named',
        is_string($msg) && strpos($msg, 'Rule 1 and Rule 2') !== false
        && strpos($msg, 'at most ONE unconditional rule') !== false);
    $msg = $m->validateSettings(twoRuleFlat("[stype]='2'", "[stype]='2'"));
    check('save gate: identical conditions rejected',
        is_string($msg) && strpos($msg, 'identical condition') !== false);
    $msg = $m->validateSettings(twoRuleFlat("[stype]='1'", "[stype]='2'", 'pooled'));
    check('save gate: single/pooled mix rejected',
        is_string($msg) && strpos($msg, 'same field type') !== false);
    check('save gate: a legal 2-branch set passes',
        $m->validateSettings(twoRuleFlat("[stype]='1'", "[stype]='2'")) === null);
    check('save gate: conditional + else passes',
        $m->validateSettings(twoRuleFlat("[stype]='1'", '')) === null);

    // ---- @UVASSERT constraint mode: server audit ------------------------------
    // Constraints come through the annotation channel; the audit evaluates the
    // "assert" against the saved values and logs a failure as type "constraint".
    $cDict = [
        'record_id' => ['field_type' => 'text', 'field_annotation' => '', 'form_name' => 'cf'],
        'start'     => ['field_type' => 'text', 'field_annotation' => '', 'form_name' => 'cf'],
        'end'       => ['field_type' => 'text', 'form_name' => 'cf',
                        'field_annotation' => '@UVASSERT={"assert":"[end]>=[start]","message":"end before start"}'],
        'grade'     => ['field_type' => 'dropdown', 'form_name' => 'cf',
                        'field_annotation' => "@UVASSERT=\"[grade]<>'9'\""],
    ];
    // violated: end (Jan 5) < start (Jan 10); grade = 9 (disallowed)
    $cData = [2 => [351 => ['record_id' => '2', 'start' => '2024-01-10', 'end' => '2024-01-05', 'grade' => '9']]];
    $m = newModule([], $cDict, $cData, 149);
    $m->redcap_save_record(149, '2', 'cf', 351, null, null, null, 1);
    $cf = loggedFields($m);
    check('constraint end<start audited', in_array('end', $cf, true));
    check('constraint on dropdown audited', in_array('grade', $cf, true));
    $endLog = null;
    foreach (invalidLogs($m) as $L) if ($L[1]['field'] === 'end') $endLog = $L[1];
    check('constraint log typed "constraint"', $endLog && $endLog['type'] === 'constraint');
    check('constraint reason names the assert', $endLog && strpos($endLog['reason'], 'assert:') === 0);

    // satisfied: end >= start and grade != 9 -> nothing logged
    $cData2 = [2 => [351 => ['record_id' => '2', 'start' => '2024-01-01', 'end' => '2024-02-01', 'grade' => '2']]];
    $m = newModule([], $cDict, $cData2, 149);
    $m->redcap_save_record(149, '2', 'cf', 351, null, null, null, 1);
    check('constraint satisfied -> no audit', count(invalidLogs($m)) === 0);

    // empty validated field -> inert (emptiness is @UVREQUIRED's job)
    $cData3 = [2 => [351 => ['record_id' => '2', 'start' => '2024-01-01', 'end' => '', 'grade' => '']]];
    $m = newModule([], $cDict, $cData3, 149);
    $m->redcap_save_record(149, '2', 'cf', 351, null, null, null, 1);
    check('empty constrained field -> inert (no audit)', count(invalidLogs($m)) === 0);

    // Text case: an assert matches case-insensitively by default, and
    // "caseSensitive": true restores the exact comparison. The same saved value
    // is audited under both, so the flag is the only difference.
    $caseDict = [
        'record_id' => ['field_type' => 'text', 'field_annotation' => '', 'form_name' => 'cf'],
        'answer'    => ['field_type' => 'text', 'form_name' => 'cf',
                        'field_annotation' => "@UVASSERT=\"[answer]='yes' or [answer]='no'\""],
        'answer_cs' => ['field_type' => 'text', 'form_name' => 'cf',
                        'field_annotation' => '@UVASSERT={"assert":"[answer_cs]=\'yes\' or [answer_cs]=\'no\'","caseSensitive":true}'],
    ];
    $m = newModule([], $caseDict, [2 => [351 => ['record_id' => '2', 'answer' => 'YES', 'answer_cs' => 'YES']]], 149);
    $m->redcap_save_record(149, '2', 'cf', 351, null, null, null, 1);
    $cf = loggedFields($m);
    check('assert default: "YES" satisfies [answer]=yes (no audit)', !in_array('answer', $cf, true));
    check('assert caseSensitive:true: "YES" violates [answer_cs]=yes (audited)', in_array('answer_cs', $cf, true));
    $m = newModule([], $caseDict, [2 => [351 => ['record_id' => '2', 'answer' => 'maybe', 'answer_cs' => 'yes']]], 149);
    $m->redcap_save_record(149, '2', 'cf', 351, null, null, null, 1);
    $cf = loggedFields($m);
    check('assert default still enforces a different word', in_array('answer', $cf, true));
    check('assert caseSensitive:true passes the exact spelling', !in_array('answer_cs', $cf, true));

    // The "when" gate follows the same flag, on a plain rule and on a branch
    // selector. Every rule fails its test whenever it applies, so "audited"
    // means exactly "the when matched".
    $whenDict = [
        'record_id' => ['field_type' => 'text', 'field_annotation' => '', 'form_name' => 'cf'],
        'status'    => ['field_type' => 'text', 'field_annotation' => '', 'form_name' => 'cf'],
        'w_ci'      => ['field_type' => 'text', 'form_name' => 'cf',
                        'field_annotation' => '@UVASSERT={"assert":"[w_ci]=\'never\'","when":"[status]=\'active\'"}'],
        'w_cs'      => ['field_type' => 'text', 'form_name' => 'cf',
                        'field_annotation' => '@UVASSERT={"assert":"[w_cs]=\'never\'","when":"[status]=\'active\'","caseSensitive":true}'],
        'w_br'      => ['field_type' => 'text', 'form_name' => 'cf',
                        'field_annotation' => '@UVREQUIRED={"when":"[status]=\'active\'","caseSensitive":true} '
                                            . '@UVREQUIRED={"when":"[status]=\'closed\'"}'],
        'w_chk'     => ['field_type' => 'text', 'form_name' => 'cf',
                        'field_annotation' => '@UVALIDATE={"algorithm":"luhn","when":"[status]=\'active\'"}'],
    ];
    $m = newModule([], $whenDict, [2 => [351 => ['record_id' => '2', 'status' => 'ACTIVE',
        'w_ci' => 'x', 'w_cs' => 'x', 'w_br' => '', 'w_chk' => '1234']]], 149);
    $m->redcap_save_record(149, '2', 'cf', 351, null, null, null, 1);
    $cf = loggedFields($m);
    check('when default: "ACTIVE" matches [status]=active (rule applies, audited)', in_array('w_ci', $cf, true));
    check('when caseSensitive:true: "ACTIVE" does not match (rule inert)', !in_array('w_cs', $cf, true));
    check('branch selector caseSensitive:true: "ACTIVE" selects no branch (not required)', !in_array('w_br', $cf, true));
    check('@UVALIDATE when default: "ACTIVE" matches (check runs, audited)', in_array('w_chk', $cf, true));
    $m = newModule([], $whenDict, [2 => [351 => ['record_id' => '2', 'status' => 'CLOSED',
        'w_ci' => 'x', 'w_cs' => 'x', 'w_br' => '', 'w_chk' => '1234']]], 149);
    $m->redcap_save_record(149, '2', 'cf', 351, null, null, null, 1);
    check('branch selector default: "CLOSED" selects the case-insensitive branch (required, audited)',
        in_array('w_br', loggedFields($m), true));

    // CRIT-01: a blank REFERENCED field must not be audited as a violation.
    // The browser and the audit have to agree here or the module contradicts
    // itself: the field saves cleanly and then the module logs a violation
    // against it. Before the fix, [end]>=[start] with a blank [start] passed by
    // luck of the operand order while the <= spelling of the same question
    // logged one, so both spellings are pinned, plus the negated one.
    // The spellings below are the ones that ACTUALLY BROKE. With [start] blank,
    // [end]>=[start] passed by luck (the blank sorts lowest, so >= held), which
    // is why the shipped fixture never noticed. The failing directions are the
    // blank on the losing side of the operator: <= with the blank on the right,
    // >= with the blank on the left, and the negation of the first.
    foreach ([
        ['[end]<=[start]',     'blank on the right, <='],
        ['[start]>=[end]',     'blank on the left, >='],
        ['not([end]>[start])', 'the same question, negated'],
    ] as $spelling) {
        list($assertExpr, $why) = $spelling;
        $cDictB = $cDict;
        $cDictB['end']['field_annotation'] =
            '@UVASSERT={"assert":"' . $assertExpr . '","message":"end after start"}';
        // [end] is filled in (so the rule is not inert on its own field);
        // [start] — the field it compares against — has not been entered yet.
        $cDataB = [2 => [351 => ['record_id' => '2', 'start' => '', 'end' => '2024-01-05', 'grade' => '2']]];
        $m = newModule([], $cDictB, $cDataB, 149);
        $m->redcap_save_record(149, '2', 'cf', 351, null, null, null, 1);
        check("CRIT-01 audit ($why): blank reference is not a violation",
            !in_array('end', loggedFields($m), true));

        // ...and the same rule STILL BITES once the referenced field exists and
        // the constraint is genuinely broken (end AFTER start, for a <= rule).
        $cDataB2 = [2 => [351 => ['record_id' => '2', 'start' => '2024-01-01', 'end' => '2024-01-05', 'grade' => '2']]];
        $m = newModule([], $cDictB, $cDataB2, 149);
        $m->redcap_save_record(149, '2', 'cf', 351, null, null, null, 1);
        check("CRIT-01 audit ($why): still audited once start is entered",
            in_array('end', loggedFields($m), true));
    }

    // CRIT-01, the gate half: a "when" condition the module cannot answer must
    // leave the rule INERT, never switch it on. An ordered gate against a blank
    // field used to fire for <= and <, so a rule meant for one group of records
    // was enforced on every record where the gating field was simply not filled.
    $cDictG = $cDict;
    $cDictG['end']['field_annotation'] =
        '@UVASSERT={"assert":"[end]>=[start]","when":"[grade]<=\'5\'"}';
    $cDataG = [2 => [351 => ['record_id' => '2', 'start' => '2024-01-10', 'end' => '2024-01-05', 'grade' => '']]];
    $m = newModule([], $cDictG, $cDataG, 149);
    $m->redcap_save_record(149, '2', 'cf', 351, null, null, null, 1);
    check('CRIT-01 audit (gate): unanswerable ordered gate leaves the rule inert',
        !in_array('end', loggedFields($m), true));
    // ...and fires normally once the gating field is answered.
    $cDataG2 = [2 => [351 => ['record_id' => '2', 'start' => '2024-01-10', 'end' => '2024-01-05', 'grade' => '2']]];
    $m = newModule([], $cDictG, $cDataG2, 149);
    $m->redcap_save_record(149, '2', 'cf', 351, null, null, null, 1);
    check('CRIT-01 audit (gate): fires once the gating field is answered',
        in_array('end', loggedFields($m), true));

    // when-gate false -> constraint not enforced
    $cDictW = $cDict;
    $cDictW['end']['field_annotation'] = '@UVASSERT={"assert":"[end]>=[start]","when":"[grade]=\'1\'"}';
    $cDataW = [2 => [351 => ['record_id' => '2', 'start' => '2024-01-10', 'end' => '2024-01-05', 'grade' => '2']]];
    $m = newModule([], $cDictW, $cDataW, 149);
    $m->redcap_save_record(149, '2', 'cf', 351, null, null, null, 1);
    $endLogged = in_array('end', loggedFields($m), true);
    check('constraint when-gate false -> not audited', !$endLogged);

    // composition: @UVALIDATE (bad check) + @UVASSERT (bad assert) on ONE field
    // both audit independently (no false-duplicate skip)
    $cDictX = [
        'record_id' => ['field_type' => 'text', 'field_annotation' => '', 'form_name' => 'cf'],
        'other'     => ['field_type' => 'text', 'field_annotation' => '', 'form_name' => 'cf'],
        'pid'       => ['field_type' => 'text', 'form_name' => 'cf',
                        'field_annotation' => '@UVALIDATE=verhoeff @UVASSERT="[pid]=[other]"'],
    ];
    $cDataX = [2 => [351 => ['record_id' => '2', 'pid' => '12345', 'other' => '99999']]]; // bad verhoeff AND pid!=other
    $m = newModule([], $cDictX, $cDataX, 149);
    $m->redcap_save_record(149, '2', 'cf', 351, null, null, null, 1);
    $pidLogs = array_filter(invalidLogs($m), function ($L) { return $L[1]['field'] === 'pid'; });
    $types = array_map(function ($L) { return $L[1]['type']; }, $pidLogs);
    check('compose: check rule audited pid', in_array('single', $types, true) || in_array('verhoeff', $types, true) || count($pidLogs) >= 1);
    check('compose: constraint rule audited pid independently', in_array('constraint', $types, true));

    // ---- @UVREQUIRED required mode: server audit ------------------------------
    // Required is the INVERSE emptiness rule: a blank field logs (type
    // "required", reason "required-blank") while the requirement is in force.
    $rDict = [
        'record_id' => ['field_type' => 'text', 'field_annotation' => '', 'form_name' => 'rf'],
        'consent'   => ['field_type' => 'radio', 'field_annotation' => '', 'form_name' => 'rf',
                        'select_choices_or_calculations' => '1, Yes | 0, No'],
        'phone'     => ['field_type' => 'text', 'form_name' => 'rf',
                        'field_annotation' => "@UVREQUIRED=\"[consent]='1'\""],
        'site'      => ['field_type' => 'dropdown', 'form_name' => 'rf',
                        'field_annotation' => '@UVREQUIRED'],
    ];
    // consent given, phone blank (missing from data = blank), site blank
    $rData = [2 => [351 => ['record_id' => '2', 'consent' => '1']]];
    $m = newModule([], $rDict, $rData, 149);
    $m->redcap_save_record(149, '2', 'rf', 351, null, null, null, 1);
    $rf = loggedFields($m);
    check('required-when true + blank -> audited', in_array('phone', $rf, true));
    check('unconditional required + blank -> audited', in_array('site', $rf, true));
    $phoneLog = null;
    foreach (invalidLogs($m) as $L) if ($L[1]['field'] === 'phone') $phoneLog = $L[1];
    check('required log typed "required"', $phoneLog && $phoneLog['type'] === 'required');
    check('required reason is required-blank', $phoneLog && $phoneLog['reason'] === 'required-blank');
    // The hash of "" is one per project and tells nothing (REQ-15).
    check('hashed mode stores no value_hmac for a blank (got ' . json_encode($phoneLog) . ')',
        $phoneLog && !isset($phoneLog['value_hmac']) && !isset($phoneLog['value']) && !isset($phoneLog['hmac_unavailable']));

    // consent NOT given -> phone requirement off; site still required
    $rData2 = [2 => [351 => ['record_id' => '2', 'consent' => '0']]];
    $m = newModule([], $rDict, $rData2, 149);
    $m->redcap_save_record(149, '2', 'rf', 351, null, null, null, 1);
    $rf = loggedFields($m);
    check('required-when false + blank -> NOT audited', !in_array('phone', $rf, true));
    check('unconditional required still audited', in_array('site', $rf, true));

    // both filled -> nothing logged
    $rData3 = [2 => [351 => ['record_id' => '2', 'consent' => '1', 'phone' => '677001122', 'site' => '3']]];
    $m = newModule([], $rDict, $rData3, 149);
    $m->redcap_save_record(149, '2', 'rf', 351, null, null, null, 1);
    check('required satisfied -> no audit', count(invalidLogs($m)) === 0);

    // whitespace-only value counts as blank
    $rData4 = [2 => [351 => ['record_id' => '2', 'consent' => '1', 'phone' => '   ', 'site' => '3']]];
    $m = newModule([], $rDict, $rData4, 149);
    $m->redcap_save_record(149, '2', 'rf', 351, null, null, null, 1);
    check('whitespace-only counts as blank', in_array('phone', loggedFields($m), true));

    // @UVREQUIRED on a calc field -> config error, not a rule
    $rDictC = $rDict;
    $rDictC['score'] = ['field_type' => 'calc', 'form_name' => 'rf', 'field_annotation' => '@UVREQUIRED'];
    $m = newModule([], $rDictC, $rData3, 149);
    $m->redcap_save_record(149, '2', 'rf', 351, null, null, null, 1);
    check('required-on-calc rejected: no false detection on the calc field',
        !in_array('score', loggedFields($m), true));

    // composition: @UVREQUIRED + @UVALIDATE on one field — blank triggers only
    // required (check is inert on blank); a bad filled value triggers only check
    $rDictX = [
        'record_id' => ['field_type' => 'text', 'field_annotation' => '', 'form_name' => 'rf'],
        'pid'       => ['field_type' => 'text', 'form_name' => 'rf',
                        'field_annotation' => '@UVALIDATE=verhoeff @UVREQUIRED'],
    ];
    $m = newModule([], $rDictX, [2 => [351 => ['record_id' => '2']]], 149); // pid blank
    $m->redcap_save_record(149, '2', 'rf', 351, null, null, null, 1);
    $types = array_map(function ($L) { return $L[1]['type']; }, invalidLogs($m));
    check('compose blank: required fires, check stays inert',
        $types === ['required']);
    $m = newModule([], $rDictX, [2 => [351 => ['record_id' => '2', 'pid' => '12345']]], 149); // bad verhoeff, filled
    $m->redcap_save_record(149, '2', 'rf', 351, null, null, null, 1);
    $types = array_map(function ($L) { return $L[1]['type']; }, invalidLogs($m));
    check('compose filled-bad: check fires, required satisfied',
        count($types) === 1 && $types[0] !== 'required');

    // ---- @UVCHOICES choices mode: server audit --------------------------------
    // A saved value that is a currently-hidden choice logs (type "choices",
    // reason "hidden-choice"); values are NEVER cleared, only reported.
    $cDict = [
        'record_id' => ['field_type' => 'text', 'field_annotation' => '', 'form_name' => 'cf'],
        'country'   => ['field_type' => 'radio', 'field_annotation' => '', 'form_name' => 'cf',
                        'select_choices_or_calculations' => '1, Cameroon | 2, Nigeria'],
        'site'      => ['field_type' => 'radio', 'form_name' => 'cf',
                        'select_choices_or_calculations' => '101, Douala | 102, Yaounde | 201, Lagos',
                        'field_annotation' => '@UVCHOICES={"when":"[country]=\'1\'","show":["101","102"]} '
                            . '@UVCHOICES={"when":"[country]=\'2\'","show":["201"]}'],
        'reach'     => ['field_type' => 'checkbox', 'form_name' => 'cf',
                        'select_choices_or_calculations' => '1, Radio | 2, TV | 9, Legacy',
                        'field_annotation' => '@UVCHOICES={"hide":["9"]}'],
    ];
    function choicesLog($m, $field) {
        foreach (invalidLogs($m) as $L) if ($L[1]['field'] === $field) return $L[1];
        return null;
    }
    // country=1 makes site a Cameroon-only list: a saved Lagos site is hidden
    $m = newModule([], $cDict, [2 => [351 => ['record_id' => '2', 'country' => '1', 'site' => '201']]], 149);
    $m->redcap_save_record(149, '2', 'cf', 351, null, null, null, 1);
    $L = choicesLog($m, 'site');
    check('hidden radio value -> audited', $L !== null);
    check('choices log typed "choices"', $L && $L['type'] === 'choices');
    check('choices reason is hidden-choice', $L && $L['reason'] === 'hidden-choice');
    // a shown value passes
    $m = newModule([], $cDict, [2 => [351 => ['record_id' => '2', 'country' => '1', 'site' => '101']]], 149);
    $m->redcap_save_record(149, '2', 'cf', 351, null, null, null, 1);
    check('shown radio value -> no audit', choicesLog($m, 'site') === null);
    // the OTHER branch hides the first branch's sites
    $m = newModule([], $cDict, [2 => [351 => ['record_id' => '2', 'country' => '2', 'site' => '101']]], 149);
    $m->redcap_save_record(149, '2', 'cf', 351, null, null, null, 1);
    check('other branch active: its hidden set applies', choicesLog($m, 'site') !== null);
    // no branch active (no else) -> the field is inert, nothing hidden
    $m = newModule([], $cDict, [2 => [351 => ['record_id' => '2', 'site' => '201']]], 149);
    $m->redcap_save_record(149, '2', 'cf', 351, null, null, null, 1);
    check('no active branch -> filter off, nothing audited', choicesLog($m, 'site') === null);
    // checkbox: a checked hidden code is the violation; unchecked is fine
    $m = newModule([], $cDict, [2 => [351 => ['record_id' => '2',
        'reach' => ['1' => '1', '2' => '0', '9' => '1']]]], 149);
    $m->redcap_save_record(149, '2', 'cf', 351, null, null, null, 1);
    $L = choicesLog($m, 'reach');
    check('checked hidden checkbox code -> audited', $L !== null && $L['reason'] === 'hidden-choice');
    $m = newModule([], $cDict, [2 => [351 => ['record_id' => '2',
        'reach' => ['1' => '1', '2' => '1', '9' => '0']]]], 149);
    $m->redcap_save_record(149, '2', 'cf', 351, null, null, null, 1);
    check('unchecked hidden checkbox code -> no audit', choicesLog($m, 'reach') === null);
    // a value outside the field's own choice list (missing-data code) is out of scope
    $m = newModule([], $cDict, [2 => [351 => ['record_id' => '2', 'country' => '1', 'site' => '-99']]], 149);
    $m->redcap_save_record(149, '2', 'cf', 351, null, null, null, 1);
    check('out-of-dictionary value (MDC) -> never flagged', choicesLog($m, 'site') === null);
    // @UVCHOICES on a text field / unknown code / matrix membership -> config
    // errors (visible in the injected config), never audit detections
    $cDictBad = $cDict;
    $cDictBad['freetext'] = ['field_type' => 'text', 'form_name' => 'cf',
        'field_annotation' => '@UVCHOICES={"hide":["1"]}'];
    $cDictBad['site2'] = ['field_type' => 'radio', 'form_name' => 'cf',
        'select_choices_or_calculations' => '1, A | 2, B',
        'field_annotation' => '@UVCHOICES={"show":["999"]}'];
    $cDictBad['mx'] = ['field_type' => 'radio', 'form_name' => 'cf', 'matrix_group_name' => 'grid1',
        'select_choices_or_calculations' => '1, A | 2, B',
        'field_annotation' => '@UVCHOICES={"hide":["1"]}'];
    // a "when" naming a field the project does not have: the error must be
    // attributed to @UVCHOICES, not to @UVALIDATE
    $cDictBad['badref'] = ['field_type' => 'radio', 'form_name' => 'cf',
        'select_choices_or_calculations' => '1, A | 2, B',
        'field_annotation' => '@UVCHOICES={"when":"[no_such_field]=\'1\'","hide":["1"]}'];
    // a "hide" of every code leaves nothing to pick (CHO-14); a "when" that
    // reads the field itself is allowed, since a checkbox may make one code
    // exclusive that way
    $cDictBad['hideall'] = ['field_type' => 'radio', 'form_name' => 'cf',
        'select_choices_or_calculations' => '1, A | 2, B',
        'field_annotation' => '@UVCHOICES={"when":"[freetext]=\'1\'","hide":["2","1"]}'];
    $cDictBad['selfref'] = ['field_type' => 'checkbox', 'form_name' => 'cf',
        'select_choices_or_calculations' => '0, None | 1, A | 2, B',
        'field_annotation' => '@UVCHOICES={"when":"[selfref(0)]=\'1\'","hide":["1","2"]}'];
    // REDCap's @HIDECHOICE takes codes away for good: a rule that hides the
    // rest, or shows only those, leaves nothing to pick either (CHO-10 of the
    // 2026-11-13 review)
    $cDictBad['hidemix'] = ['field_type' => 'radio', 'form_name' => 'cf',
        'select_choices_or_calculations' => '1, A | 2, B | 3, C',
        'field_annotation' => '@HIDECHOICE=\'3\' @UVCHOICES={"when":"[freetext]=\'1\'","hide":["1","2"]}'];
    $cDictBad['showgone'] = ['field_type' => 'dropdown', 'form_name' => 'cf',
        'select_choices_or_calculations' => '1, A | 2, B | 3, C',
        'field_annotation' => '@UVCHOICES={"when":"[freetext]=\'1\'","show":["2","3"]} @HIDECHOICE="2, 3"'];
    $cDictBad['hideleft'] = ['field_type' => 'radio', 'form_name' => 'cf',
        'select_choices_or_calculations' => '1, A | 2, B | 3, C',
        'field_annotation' => '@HIDECHOICE=\'3\' @UVCHOICES={"when":"[freetext]=\'1\'","hide":["1"]}'];
    // a field of many codes: the message names the first of them, not all
    // (CHO-7 of the 2026-11-13 review)
    $manyCodes = [];
    for ($ci = 1; $ci <= 3000; $ci++) $manyCodes[] = 'k' . $ci . ', L' . $ci;
    $cDictBad['manycodes'] = ['field_type' => 'dropdown', 'form_name' => 'cf',
        'select_choices_or_calculations' => implode(' | ', $manyCodes),
        'field_annotation' => '@UVCHOICES={"show":["nope"]}'];
    $m = newModule([], $cDictBad, [2 => [351 => ['record_id' => '2',
        'freetext' => '1', 'site2' => '999', 'mx' => '1']]], 149);
    ob_start();
    $m->redcap_data_entry_form_top(149, '2', 'cf', 351, null, 1);
    $html = ob_get_clean();
    $cfg = null;
    if (preg_match('#application/json" id="inspire-validator-config">(.*?)</script>#s', $html, $mm)) {
        $cfg = json_decode($mm[1], true);
    }
    $cfgErrs = [];
    foreach (($cfg ? $cfg['rules'] : []) as $r) {
        if (!empty($r['configError'])) $cfgErrs[$r['fields'][0]] = $r['configError'];
    }
    check('choices on a text field -> configError', isset($cfgErrs['freetext'])
        && strpos($cfgErrs['freetext'], 'radio, dropdown or checkbox') !== false);
    check('unknown code -> configError naming the real codes', isset($cfgErrs['site2'])
        && strpos($cfgErrs['site2'], '"999"') !== false && strpos($cfgErrs['site2'], '1, 2') !== false);
    check('matrix field -> configError', isset($cfgErrs['mx'])
        && strpos($cfgErrs['mx'], 'matrix') !== false);
    check('bad "when" reference on @UVCHOICES -> error names @UVCHOICES',
        isset($cfgErrs['badref']) && strpos($cfgErrs['badref'], '@UVCHOICES on "badref"') === 0);
    check('a "hide" of every code -> configError (got ' . json_encode($cfgErrs['hideall'] ?? null) . ')', isset($cfgErrs['hideall'])
        && strpos($cfgErrs['hideall'], '"hide" lists every choice of this field (1, 2)') !== false);
    check('...a "when" on the field itself is taken (got ' . json_encode($cfgErrs['selfref'] ?? null) . ')', !isset($cfgErrs['selfref']));
    check('a "hide" of every code @HIDECHOICE leaves -> configError (got ' . json_encode($cfgErrs['hidemix'] ?? null) . ')', isset($cfgErrs['hidemix'])
        && strpos($cfgErrs['hidemix'], '"hide" lists every choice of this field that @HIDECHOICE leaves (@HIDECHOICE hides 3)') !== false);
    check('a "show" of codes @HIDECHOICE takes away -> configError (got ' . json_encode($cfgErrs['showgone'] ?? null) . ')', isset($cfgErrs['showgone'])
        && strpos($cfgErrs['showgone'], '"show" lists only choices that @HIDECHOICE takes away (@HIDECHOICE hides 2, 3)') !== false);
    check('...a choice left beside @HIDECHOICE is taken (got ' . json_encode($cfgErrs['hideleft'] ?? null) . ')', !isset($cfgErrs['hideleft']));
    check('unknown code on a field of 3,000 codes: the error names 20 and counts the rest (got '
        . strlen((string) ($cfgErrs['manycodes'] ?? '')) . ' bytes)', isset($cfgErrs['manycodes'])
        && strpos($cfgErrs['manycodes'], 'k20 and 2980 more.') !== false
        && strpos($cfgErrs['manycodes'], 'k21,') === false && strlen($cfgErrs['manycodes']) < 400);
    $m->logCalls = [];
    $m->redcap_save_record(149, '2', 'cf', 351, null, null, null, 1);
    check('config-error choices rules produce no detections',
        choicesLog($m, 'freetext') === null && choicesLog($m, 'site2') === null && choicesLog($m, 'mx') === null);
    // the injected site rule is a branch rule carrying choicesAll (the full list)
    $siteRule = null;
    foreach (($cfg ? $cfg['rules'] : []) as $r) {
        if ($r['fields'] === ['site'] && $r['type'] === 'choices') $siteRule = $r;
    }
    check('site rule ships as a choices branch rule', $siteRule && isset($siteRule['branches'])
        && count($siteRule['branches']) === 2);
    // The field's code list is the same on every branch, so the PAGE carries it
    // once, on the rule (it was repeated per branch: 767 KB for a 2,000-option
    // field under 50 tags). The engine hands it to each branch.
    check('the rule carries choicesAll from the dictionary, once',
        $siteRule && ($siteRule['choicesAll'] ?? null) === ['101', '102', '201']);
    check('no branch repeats the code list',
        $siteRule && !isset($siteRule['branches'][0]['choicesAll']) && !isset($siteRule['branches'][1]['choicesAll']));

    // fixture: the hidden-set contract shared with tests/choices_dom_js.cjs —
    // for every case, a saved value is flagged IFF the fixture says it hides
    $fx = json_decode(file_get_contents(__DIR__ . '/choices_fixture.json'), true);
    check('choices fixture loads', is_array($fx) && !empty($fx['cases']));
    foreach ($fx['cases'] as $case) {
        $enumParts = [];
        foreach ($case['all'] as $c) $enumParts[] = $c . ', Label ' . $c;
        $tagCfg = isset($case['show'])
            ? '{"show":' . json_encode($case['show']) . '}'
            : '{"hide":' . json_encode($case['hide']) . '}';
        $fxDict = [
            'record_id' => ['field_type' => 'text', 'field_annotation' => '', 'form_name' => 'xf'],
            'pick'      => ['field_type' => 'radio', 'form_name' => 'xf',
                            'select_choices_or_calculations' => implode(' | ', $enumParts),
                            'field_annotation' => '@UVCHOICES=' . $tagCfg],
        ];
        foreach ($case['all'] as $code) {
            $m = newModule([], $fxDict, [2 => [351 => ['record_id' => '2', 'pick' => $code]]], 149);
            $m->redcap_save_record(149, '2', 'xf', 351, null, null, null, 1);
            $flagged = choicesLog($m, 'pick') !== null;
            check('fixture "' . $case['name'] . '": code ' . $code,
                $flagged === in_array($code, $case['hidden'], true));
        }
    }

    // CHO-8: the code sets of a choices rule are built once per request, not
    // once per record context, and the lookups keep codes such as "01" apart
    // from "1".
    $m = newModule([], $cDict, [], 149);
    $fc = new \ReflectionMethod($m, 'findingsChoices');
    $fc->setAccessible(true);
    $memo = new \ReflectionProperty($m, 'choicesMemo');
    $memo->setAccessible(true);
    $codes = array_map('strval', range(1, 2000));
    $show = ['rule' => ['type' => 'choices', 'fields' => ['big'], 'choicesAll' => $codes, 'choicesShow' => array_slice($codes, 0, 200)]];
    $hide = ['rule' => ['type' => 'choices', 'fields' => ['big'], 'choicesAll' => $codes, 'choicesHide' => array_slice($codes, 0, 200)]];
    $flaggedAt = function ($rule, $value) use ($fc, $m) {
        $r = $fc->invoke($m, $rule, 'choices', ['big' => $value], [], null, 149, '1', 351, [], []);
        return count($r['invalid']);
    };
    $ok = true;
    for ($i = 1; $i <= 1000; $i++) {
        $branch = ($i % 2) ? $show['rule'] : $hide['rule'];
        $hidden = ($i % 2) ? ($i > 200) : ($i <= 200);
        if (($flaggedAt($branch, (string) $i) === 1) !== $hidden) $ok = false;
    }
    check('CHO-8: 1,000 contexts over two alternating branches give the right verdicts', $ok);
    $entries = 0;
    foreach ($memo->getValue($m) as $list) $entries += count($list);
    check('CHO-8: the two branches built their code sets once each (got ' . $entries . ')', $entries === 2);
    $rebuilt = ['type' => 'choices', 'fields' => ['big'], 'choicesAll' => array_map('strval', range(1, 2000)),
                'choicesHide' => array_map('strval', range(1, 200))];
    check('CHO-8: a list built again matches by content', $flaggedAt($rebuilt, '5') === 1 && $flaggedAt($rebuilt, '500') === 0);
    $entries = 0;
    foreach ($memo->getValue($m) as $list) $entries += count($list);
    check('CHO-8: ...and adds no entry', $entries === 2);
    $lead = ['type' => 'choices', 'fields' => ['big'], 'choicesAll' => ['1', '01', '1.50'], 'choicesHide' => ['01']];
    check('CHO-8: "01" and "1" stay different codes',
        $flaggedAt($lead, '01') === 1 && $flaggedAt($lead, '1') === 0 && $flaggedAt($lead, '1.5') === 0
        && $flaggedAt($lead, ['01' => '1', '1' => '0']) === 1 && $flaggedAt($lead, ['1' => '1']) === 0);

    // ---- Configure-dialog channel for the new modes (Phase 3) -----------------
    // Constraint and Required rules built from dialog rows (settingRowToRule),
    // not annotations — same audit semantics, same shared validator.
    $dlgDict = [
        'record_id' => ['field_type' => 'text', 'field_annotation' => '', 'form_name' => 'df'],
        'start'     => ['field_type' => 'text', 'field_annotation' => '', 'form_name' => 'df'],
        'end'       => ['field_type' => 'text', 'field_annotation' => '', 'form_name' => 'df'],
        'grade'     => ['field_type' => 'dropdown', 'field_annotation' => '', 'form_name' => 'df',
                        'select_choices_or_calculations' => '1, A | 2, B | 9, Unknown'],
        'score'     => ['field_type' => 'calc', 'field_annotation' => '', 'form_name' => 'df',
                        'select_choices_or_calculations' => '[start]*2'],
    ];
    function dlgRow($over) {
        return array_merge([
            'rule-type' => 'single', 'fields' => [], 'fields-csv' => '', 'when' => '',
            'assert' => '', 'message' => '', 'algorithm' => 'iso7064_mod37_36', 'source' => '',
            'suggest-fix' => '', 'pattern' => '', 'strip' => '', 'keep-chars' => '',
            'id-lengths' => '', 'id-min-len' => '', 'id-max-len' => '',
            'expected-count' => '', 'block-save' => 'off',
        ], $over);
    }
    // dialog constraint on a DROPDOWN (extended field type), violated
    $dlgRules = [dlgRow(['rule-type' => 'constraint', 'fields' => ['grade'],
                         'assert' => "[grade]<>'9'", 'message' => 'Pick a real grade'])];
    $m = newModule($dlgRules, $dlgDict, [2 => [351 => ['record_id' => '2', 'grade' => '9']]], 149);
    $m->redcap_save_record(149, '2', 'df', 351, null, null, null, 1);
    $one = invalidLogs($m);
    check('dialog constraint on dropdown audited', count($one) === 1
        && $one[0][1]['field'] === 'grade' && $one[0][1]['type'] === 'constraint');
    // satisfied -> silent
    $m = newModule($dlgRules, $dlgDict, [2 => [351 => ['record_id' => '2', 'grade' => '2']]], 149);
    $m->redcap_save_record(149, '2', 'df', 351, null, null, null, 1);
    check('dialog constraint satisfied -> no audit', count(invalidLogs($m)) === 0);
    // dialog constraint: the case-sensitive checkbox, unticked and ticked
    $caseRow = ['rule-type' => 'constraint', 'fields' => ['end'], 'assert' => "[end]='done'"];
    $m = newModule([dlgRow($caseRow)], $dlgDict, [2 => [351 => ['record_id' => '2', 'end' => 'DONE']]], 149);
    $m->redcap_save_record(149, '2', 'df', 351, null, null, null, 1);
    check('dialog constraint unticked: "DONE" matches done (no audit)', count(invalidLogs($m)) === 0);
    // the same checkbox governs the "when" of a check rule
    $whenRow = ['rule-type' => 'single', 'fields' => ['start'], 'algorithm' => 'luhn', 'when' => "[end]='done'"];
    $m = newModule([dlgRow($whenRow)], $dlgDict, [2 => [351 => ['record_id' => '2', 'start' => '1234', 'end' => 'DONE']]], 149);
    $m->redcap_save_record(149, '2', 'df', 351, null, null, null, 1);
    check('dialog check rule unticked: "DONE" matches when [end]=done (audited)', count(invalidLogs($m)) === 1);
    $m = newModule([dlgRow($whenRow + ['case-sensitive' => '1'])], $dlgDict,
        [2 => [351 => ['record_id' => '2', 'start' => '1234', 'end' => 'DONE']]], 149);
    $m->redcap_save_record(149, '2', 'df', 351, null, null, null, 1);
    check('dialog check rule ticked: "DONE" does not match (inert)', count(invalidLogs($m)) === 0
        && count(logsOf($m, 'uvalidate-unconfigurable')) === 0);
    foreach ([true, 'true', '1'] as $tick) {
        $m = newModule([dlgRow($caseRow + ['case-sensitive' => $tick])], $dlgDict,
            [2 => [351 => ['record_id' => '2', 'end' => 'DONE']]], 149);
        $m->redcap_save_record(149, '2', 'df', 351, null, null, null, 1);
        check('dialog constraint ticked (' . var_export($tick, true) . '): "DONE" violates done',
            count(invalidLogs($m)) === 1 && count(logsOf($m, 'uvalidate-unconfigurable')) === 0);
    }
    // dialog constraint: irrelevant algorithm/pattern boxes are IGNORED, not leaked
    $dlgRules2 = [dlgRow(['rule-type' => 'constraint', 'fields' => ['end'],
                          'assert' => '[end]>=[start]', 'algorithm' => 'verhoeff',
                          'pattern' => '(a+)+'])]; // risky pattern would be rejected if read
    $m = newModule($dlgRules2, $dlgDict, [2 => [351 => ['record_id' => '2', 'start' => '5', 'end' => '3']]], 149);
    $m->redcap_save_record(149, '2', 'df', 351, null, null, null, 1);
    check('dialog constraint ignores algorithm/pattern boxes (no configError, audits)',
        count(invalidLogs($m)) === 1 && count(logsOf($m, 'uvalidate-unconfigurable')) === 0);

    // dialog required with a when-gate
    $dlgRules3 = [dlgRow(['rule-type' => 'required', 'fields' => ['end'],
                          'when' => "[grade]='1'", 'message' => 'End date needed for grade A'])];
    $m = newModule($dlgRules3, $dlgDict, [2 => [351 => ['record_id' => '2', 'grade' => '1']]], 149);
    $m->redcap_save_record(149, '2', 'df', 351, null, null, null, 1);
    $one = invalidLogs($m);
    check('dialog required-when true + blank -> audited', count($one) === 1
        && $one[0][1]['field'] === 'end' && $one[0][1]['type'] === 'required');
    $m = newModule($dlgRules3, $dlgDict, [2 => [351 => ['record_id' => '2', 'grade' => '2']]], 149);
    $m->redcap_save_record(149, '2', 'df', 351, null, null, null, 1);
    check('dialog required-when false -> no audit', count(invalidLogs($m)) === 0);

    // dialog compose: check rule + constraint rule on ONE field, both audit
    $dlgRules4 = [
        dlgRow(['fields' => ['end'], 'algorithm' => 'verhoeff']),
        dlgRow(['rule-type' => 'constraint', 'fields' => ['end'], 'assert' => '[end]>=[start]']),
    ];
    $m = newModule($dlgRules4, $dlgDict, [2 => [351 => ['record_id' => '2', 'start' => '99999', 'end' => '12345']]], 149);
    $m->redcap_save_record(149, '2', 'df', 351, null, null, null, 1);
    $types = array_map(function ($L) { return $L[1]['type']; }, invalidLogs($m));
    sort($types);
    check('dialog compose: check + constraint both audit one field',
        $types === ['constraint', 'single']);

    // ---- validateSettings gate for the new modes ----
    function modeFlat($rows) {
        $keys = ['rule-type', 'fields', 'fields-csv', 'when', 'assert', 'message',
                 'unique-with', 'unique-also', 'unique-scope', 'unique-surveys', 'algorithm',
                 'source', 'suggest-fix', 'pattern', 'strip', 'keep-chars', 'id-lengths',
                 'id-min-len', 'id-max-len', 'expected-count', 'block-save'];
        $flat = ['rules' => array_fill(0, count($rows), true)];
        foreach ($keys as $k) {
            $flat[$k] = [];
            foreach ($rows as $r) $flat[$k][] = isset($r[$k]) ? $r[$k] : '';
        }
        return $flat;
    }
    $m = newModule([], $dlgDict, [], 149);
    $msg = $m->validateSettings(modeFlat([
        ['rule-type' => 'constraint', 'fields' => ['end'], 'algorithm' => 'iso7064_mod37_36', 'block-save' => 'off'],
    ]));
    check('save gate: constraint without an assert rejected',
        is_string($msg) && strpos($msg, 'assert') !== false);
    $msg = $m->validateSettings(modeFlat([
        ['rule-type' => 'constraint', 'fields' => ['end'], 'assert' => "datediff([a],[b],'d')>3",
         'algorithm' => 'iso7064_mod37_36', 'block-save' => 'off'],
    ]));
    check('save gate: assert with a function rejected (dialect subset)',
        is_string($msg) && strpos($msg, 'assert') !== false);
    $msg = $m->validateSettings(modeFlat([
        ['rule-type' => 'required', 'fields' => ['score'], 'algorithm' => 'iso7064_mod37_36', 'block-save' => 'off'],
    ]));
    check('save gate: required-on-calc rejected',
        is_string($msg) && strpos($msg, 'not calc') !== false);
    $msg = $m->validateSettings(modeFlat([
        ['rule-type' => 'single', 'fields' => ['end'], 'algorithm' => 'verhoeff', 'block-save' => 'off'],
        ['rule-type' => 'constraint', 'fields' => ['end'], 'assert' => '[end]>=[start]', 'block-save' => 'off'],
    ]));
    check('save gate: check + constraint on one field COMPOSE (no false conflict)', $msg === null);
    $msg = $m->validateSettings(modeFlat([
        ['rule-type' => 'constraint', 'fields' => ['grade'], 'assert' => "[grade]<>'9'",
         'message' => 'Pick a real grade', 'block-save' => 'hard'],
    ]));
    check('save gate: sound dropdown constraint passes', $msg === null);
    $msg = $m->validateSettings(modeFlat([
        ['rule-type' => 'constraint', 'fields' => ['end'], 'assert' => '[nosuch]>3', 'block-save' => 'off'],
    ]));
    check('save gate: assert referencing an unknown field rejected',
        is_string($msg) && strpos($msg, 'nosuch') !== false);

    // ---- @UVUNIQUE unique mode: AJAX endpoint + audit backstop (Phase 4) -----
    $uqDict = [
        'record_id' => ['field_type' => 'text', 'field_annotation' => '', 'form_name' => 'uf'],
        'pid'       => ['field_type' => 'text', 'form_name' => 'uf', 'field_annotation' => '@UVUNIQUE'],
        'spec'      => ['field_type' => 'text', 'form_name' => 'uf',
                        'field_annotation' => '@UVUNIQUE={"with":["site"],"message":"Specimen already registered"}'],
        'site'      => ['field_type' => 'dropdown', 'field_annotation' => '', 'form_name' => 'uf',
                        'select_choices_or_calculations' => '1, North | 2, South'],
        'plain'     => ['field_type' => 'text', 'field_annotation' => '', 'form_name' => 'uf'],
        'surv'      => ['field_type' => 'text', 'form_name' => 'uf',
                        'field_annotation' => '@UVUNIQUE={"surveys":true}'],
    ];
    $uqData = [
        '1' => [351 => ['record_id' => '1', 'pid' => 'AB100', 'spec' => 'S-77', 'site' => '1',
                        'surv' => 'X9', 'redcap_data_access_group' => 'north']],
        '2' => [351 => ['record_id' => '2', 'pid' => 'AB200', 'spec' => 'S-77', 'site' => '2',
                        'redcap_data_access_group' => 'south']],
    ];
    function ajaxCall($m, $payload, $record = '3', $survey = null, $user = 'staff1', $gid = null) {
        \REDCap::$groupOf = $gid;
        return $m->redcap_module_ajax('unique-check', $payload, 149, $record, 'uf', 351, 1,
            $survey, null, null, 'DataEntry/index.php', '', $user, $gid);
    }
    // collision found, own record excluded, staff sees the record id
    $m = newModule([], $uqDict, $uqData, 149);
    $r = ajaxCall($m, ['field' => 'pid', 'values' => ['pid' => 'AB100']]);
    check('ajax: duplicate detected with record id for staff', $r['used'] === true && $r['record'] === '1');
    $r = ajaxCall($m, ['field' => 'pid', 'values' => ['pid' => 'AB100']], '1');
    check('ajax: own record never collides with itself', $r['used'] === false);
    $r = ajaxCall($m, ['field' => 'pid', 'values' => ['pid' => 'FRESH1']]);
    check('ajax: unused value is free', $r['used'] === false && $r['record'] === null);
    check('ajax: trimming applies', ajaxCall($m, ['field' => 'pid', 'values' => ['pid' => '  AB100  ']])['used'] === true);
    // anti-oracle: a field with no unique rule is refused
    $r = ajaxCall($m, ['field' => 'plain', 'values' => ['plain' => 'AB100']]);
    check('ajax: non-unique field refused (no oracle)', isset($r['error']));
    $r = ajaxCall($m, ['field' => 'no_such', 'values' => []]);
    check('ajax: unknown field refused', isset($r['error']));
    // composite key: same spec at a DIFFERENT site is free; same site collides
    $r = ajaxCall($m, ['field' => 'spec', 'values' => ['spec' => 'S-77', 'site' => '1']]);
    check('ajax: composite collision (same spec + same site)', $r['used'] === true && $r['record'] === '1');
    $r = ajaxCall($m, ['field' => 'spec', 'values' => ['spec' => 'S-77', 'site' => '9']]);
    check('ajax: composite free (same spec, other site)', $r['used'] === false);
    // surveys: opt-in enforced; opted-in answers boolean-only
    $r = ajaxCall($m, ['field' => 'pid', 'values' => ['pid' => 'AB100']], '3', 'shash', null);
    check('ajax: survey refused without opt-in', isset($r['error']));
    $r = ajaxCall($m, ['field' => 'surv', 'values' => ['surv' => 'X9']], '3', 'shash', null);
    check('ajax: opted-in survey answers used=true, no record id', $r['used'] === true && $r['record'] === null);
    // DAG masking: staff in DAG 'south' colliding with a 'north' record
    \REDCap::$groupNames = [7 => 'south'];
    $r = ajaxCall($m, ['field' => 'pid', 'values' => ['pid' => 'AB100']], '3', null, 'staff1', 7);
    check('ajax: record id masked outside the user\'s DAG', $r['used'] === true && $r['record'] === null);
    $r = ajaxCall($m, ['field' => 'pid', 'values' => ['pid' => 'AB200']], '3', null, 'staff1', 7);
    check('ajax: record id shown inside the user\'s DAG', $r['used'] === true && $r['record'] === '2');
    \REDCap::$groupNames = [];
    // payload hygiene
    check('ajax: overlong value refused', isset(ajaxCall($m, ['field' => 'pid', 'values' => ['pid' => str_repeat('x', 65536)]])['error']));
    check('ajax: bad field name refused', isset(ajaxCall($m, ['field' => 'pid; DROP', 'values' => []])['error']));
    check('ajax: unknown action refused', isset($m->redcap_module_ajax('other', [], 149, '3', 'uf', 351, 1, null, null, null, '', '', 'u', null)['error']));

    // Date fields: the browser sends the value as the field shows it (31-12-2024
    // on a D-M-Y field), REDCap stores Y-M-D. The endpoint compares stored
    // values, so it must rewrite the typed value first or it never finds a
    // duplicate on a D-M-Y or M-D-Y field.
    $dtDict = $uqDict + [
        'vdate' => ['field_type' => 'text', 'form_name' => 'uf', 'field_annotation' => '@UVUNIQUE',
                    'text_validation_type_or_show_slider_number' => 'date_dmy'],
        'vtime' => ['field_type' => 'text', 'form_name' => 'uf', 'field_annotation' => '@UVUNIQUE',
                    'text_validation_type_or_show_slider_number' => 'datetime_mdy'],
        'vsec'  => ['field_type' => 'text', 'form_name' => 'uf', 'field_annotation' => '@UVUNIQUE',
                    'text_validation_type_or_show_slider_number' => 'datetime_seconds_dmy'],
        'kit'   => ['field_type' => 'text', 'form_name' => 'uf',
                    'field_annotation' => '@UVUNIQUE={"with":["kdate"]}'],
        'kdate' => ['field_type' => 'text', 'form_name' => 'uf', 'field_annotation' => '',
                    'text_validation_type_or_show_slider_number' => 'date_mdy'],
    ];
    $dtData = $uqData;
    $dtData['1'][351] += ['vdate' => '2024-12-31', 'vtime' => '2024-12-31 14:30',
                          'vsec' => '2024-12-31 14:30:05', 'kit' => 'K-1', 'kdate' => '2024-01-05'];
    $m = newModule([], $dtDict, $dtData, 149);
    \REDCap::$lastGetDataParams = null;
    $r = ajaxCall($m, ['field' => 'vdate', 'values' => ['vdate' => '31-12-2024']]);
    check('ajax: a D-M-Y date typed as shown finds the stored Y-M-D duplicate',
        isset($r['used']) && $r['used'] === true && $r['record'] === '1');
    check('ajax: the narrowed query asks for the stored form of the date',
        isset(\REDCap::$lastGetDataParams['filterLogic'])
        && strpos(\REDCap::$lastGetDataParams['filterLogic'], "'2024-12-31'") !== false);
    $r = ajaxCall($m, ['field' => 'vdate', 'values' => ['vdate' => '30-12-2024']]);
    check('ajax: another D-M-Y date is free', isset($r['used']) && $r['used'] === false);
    $r = ajaxCall($m, ['field' => 'vtime', 'values' => ['vtime' => '12-31-2024 14:30']]);
    check('ajax: an M-D-Y datetime finds the stored duplicate', isset($r['used']) && $r['used'] === true);
    $r = ajaxCall($m, ['field' => 'vsec', 'values' => ['vsec' => '31-12-2024 14:30:05']]);
    check('ajax: a datetime with seconds finds the stored duplicate', isset($r['used']) && $r['used'] === true);
    $r = ajaxCall($m, ['field' => 'kit', 'values' => ['kit' => 'K-1', 'kdate' => '01-05-2024']]);
    check('ajax: a composite "with" date is rewritten too', isset($r['used']) && $r['used'] === true);
    $r = ajaxCall($m, ['field' => 'vdate', 'values' => ['vdate' => '31-12-20']]);
    check('ajax: a half-typed date is compared as typed (free, no error)',
        isset($r['used']) && $r['used'] === false);

    // Branch selectors on the live endpoint and in the scan's unique collector
    // follow each branch's own "caseSensitive". The saved record says "NORTH".
    foreach ([false => 'default', true => 'caseSensitive:true'] as $cs => $label) {
        $flag = $cs ? ',"caseSensitive":true' : '';
        $bd = $uqDict;
        $bd['bpid'] = ['field_type' => 'text', 'form_name' => 'uf',
            'field_annotation' => '@UVUNIQUE={"when":"[region]=\'north\'"' . $flag . '} @UVUNIQUE={"when":"[region]=\'south\'"}'];
        $bd['region'] = ['field_type' => 'text', 'field_annotation' => '', 'form_name' => 'uf'];
        $bdata = $uqData;
        $bdata['1'][351]['bpid'] = 'BP-1';
        $bdata['3'] = [351 => ['record_id' => '3', 'region' => 'NORTH']];
        $m = newModule([], $bd, $bdata, 149);
        $r = ajaxCall($m, ['field' => 'bpid', 'values' => ['bpid' => 'BP-1']], '3');
        if ($cs) {
            check('ajax branch selector ' . $label . ': "NORTH" selects no branch (refused)', isset($r['error']));
        } else {
            check('ajax branch selector ' . $label . ': "NORTH" selects the north branch (checked)',
                !isset($r['error']) && $r['used'] === true);
        }
        $collect = new \ReflectionMethod($m, 'collectUniqueCandidates');
        $collect->setAccessible(true);
        $ctx = ['values' => ['bpid' => 'BP-9', 'region' => 'NORTH'], 'event_id' => 351, 'instance' => 1];
        foreach ([
            'branch' => ['type' => 'unique', 'fields' => ['bpid'], 'branches' => [
                ['when' => "[region]='north'"] + ($cs ? ['caseSensitive' => true] : [])]],
            'plain'  => ['type' => 'unique', 'fields' => ['bpid'], 'when' => "[region]='north'"]
                        + ($cs ? ['caseSensitive' => true] : []),
        ] as $shape => $rule) {
            $seen = []; $unconf = [];
            $args = [&$seen, &$unconf, $rule, 0, $ctx, '3', null, []];
            $collect->invokeArgs(null, $args);
            check('scan unique ' . $shape . ' when ' . $label . ': candidate '
                . ($cs ? 'NOT collected' : 'collected') . ' for "NORTH"', ($cs ? 0 : 1) === count($seen));
        }
    }

    // scope=event: same value on ANOTHER event is free
    $uqDictE = $uqDict;
    $uqDictE['pid']['field_annotation'] = '@UVUNIQUE=event';
    $uqDataE = ['1' => [352 => ['record_id' => '1', 'pid' => 'EV100']]]; // other event only
    $m = newModule([], $uqDictE, $uqDataE, 149);
    // the mock getData ignores the events param — emulate the filter by checking
    // what the module ASKED for instead
    ajaxCall($m, ['field' => 'pid', 'values' => ['pid' => 'EV100']]);
    $p = \REDCap::$lastGetDataParams;
    check('ajax: event scope restricts the getData read to the saved event',
        is_array($p) && isset($p['events']) && $p['events'] === [351]);

    // audit backstop: a collision in SAVED data logs type "unique"
    $m = newModule([], $uqDict, [
        '1' => [351 => ['record_id' => '1', 'pid' => 'DUP-1']],
        '2' => [351 => ['record_id' => '2', 'pid' => 'DUP-1']],
    ], 149);
    $m->redcap_save_record(149, '2', 'uf', 351, null, null, null, 1);
    $uLogs = array_values(array_filter(invalidLogs($m), function ($L) { return $L[1]['type'] === 'unique'; }));
    check('audit: saved duplicate logged as type unique', count($uLogs) === 1
        && $uLogs[0][1]['field'] === 'pid' && $uLogs[0][1]['reason'] === 'duplicate-value');
    $m = newModule([], $uqDict, [
        '1' => [351 => ['record_id' => '1', 'pid' => 'ONLY-1']],
    ], 149);
    $m->redcap_save_record(149, '1', 'uf', 351, null, null, null, 1);
    check('audit: unique value -> no unique log', count(array_filter(invalidLogs($m), function ($L) { return $L[1]['type'] === 'unique'; })) === 0);

    // jsmoName + bootstrap injected only when a unique rule is live
    $m = newModule([], $uqDict, [], 149);
    ob_start();
    $m->redcap_data_entry_form_top(149, '1', 'uf', 351, null, 1);
    $html = ob_get_clean();
    $cfg = null;
    if (preg_match('#application/json" id="inspire-validator-config">(.*?)</script>#s', $html, $mm)) {
        $cfg = json_decode($mm[1], true);
    }
    check('unique page: jsmoName in the injected config',
        $cfg && isset($cfg['jsmoName']) && $cfg['jsmoName'] === 'ExternalModules.TEST.UniversalValidator');
    check('unique page: JSMO bootstrap script emitted', strpos($html, '/* jsmo bootstrap */') !== false);
    $m = newModule($dialogRules, $dictionary, [], 149); // no unique rules
    ob_start();
    $m->redcap_data_entry_form_top(149, '1', 'id_validation_test', 351, null, 1);
    $html = ob_get_clean();
    check('non-unique page: no JSMO, no jsmoName',
        strpos($html, 'jsmoName') === false && strpos($html, '/* jsmo bootstrap */') === false);

    // dialog channel: unique rule with bad "with" rejected at save time
    $m = newModule([], $uqDict, [], 149);
    $msg = $m->validateSettings(modeFlat([
        ['rule-type' => 'unique', 'fields' => ['pid'], 'unique-with' => 'no_such_field', 'block-save' => 'off'],
    ]));
    check('save gate: unique with unknown composite field rejected',
        is_string($msg) && strpos($msg, 'no_such_field') !== false);
    $msg = $m->validateSettings(modeFlat([
        ['rule-type' => 'unique', 'fields' => ['pid'], 'unique-with' => 'pid', 'block-save' => 'off'],
    ]));
    check('save gate: self-composite rejected', is_string($msg) && strpos($msg, 'must not name') !== false);
    // LKE-5: no two records share an ID, so a rule over it never finds a duplicate.
    $pkName = (string) array_keys($uqDict)[0];
    $msg = $m->validateSettings(modeFlat([
        ['rule-type' => 'unique', 'fields' => ['pid'], 'unique-with' => $pkName, 'block-save' => 'off'],
    ]));
    check('save gate: a "with" naming the record ID field ' . $pkName . ' is rejected (LKE-5, got ' . json_encode($msg) . ')',
        is_string($msg) && strpos($msg, 'record ID field') !== false);
    $msg = $m->validateSettings(modeFlat([
        ['rule-type' => 'unique', 'fields' => ['spec'], 'unique-with' => 'site', 'unique-scope' => 'event', 'block-save' => 'hard'],
    ]));
    check('save gate: sound unique rule passes', $msg === null);

    // ---- scanProject: the retrospective sweep (Phase 5) -----------------------
    // A project with all four rule kinds and seeded violations across records;
    // the scan must find each one via the SAME dispatch as the audit.
    $scDict = [
        'record_id' => ['field_type' => 'text', 'field_annotation' => '', 'form_name' => 'sf'],
        'pid'       => ['field_type' => 'text', 'form_name' => 'sf', 'field_annotation' => '@UVALIDATE=verhoeff'],
        'start'     => ['field_type' => 'text', 'field_annotation' => '', 'form_name' => 'sf'],
        'end'       => ['field_type' => 'text', 'form_name' => 'sf',
                        'field_annotation' => '@UVASSERT={"assert":"[end]>=[start]","message":"m"}'],
        'phone'     => ['field_type' => 'text', 'form_name' => 'sf', 'field_annotation' => '@UVREQUIRED'],
        'sid'       => ['field_type' => 'text', 'form_name' => 'sf', 'field_annotation' => '@UVUNIQUE'],
    ];
    // 75 = valid verhoeff check digit for payload 7; 12345 is invalid.
    $scData = [
        '1' => [351 => ['record_id' => '1', 'pid' => '12345', 'start' => '2024-05-01',
                        'end' => '2024-04-01', 'phone' => '', 'sid' => 'DUP-9',
                        'redcap_data_access_group' => 'north']],
        '2' => [351 => ['record_id' => '2', 'pid' => '70', 'start' => '2024-01-01',
                        'end' => '2024-02-01', 'phone' => '677', 'sid' => 'DUP-9',
                        'redcap_data_access_group' => 'south']],
        '3' => [351 => ['record_id' => '3', 'pid' => '70', 'start' => '2024-01-01',
                        'end' => '2024-02-01', 'phone' => '678', 'sid' => 'FREE-1',
                        'redcap_data_access_group' => 'north']],
    ];
    $m = newModule([], $scDict, $scData, 149);
    // Showing a value is now an explicit project decision: the setting defaults
    // to locations-only, because an External Modules dropdown stores nothing
    // until the dialog is saved and landing on 'raw' would switch every
    // un-reconfigured project to full disclosure on upgrade.
    $m->projectSettings['scan-value-storage'] = 'raw';
    // The CEILING is passed explicitly. scanPlan's fallback is 'locations', so a
    // caller that wants raw asks for it - the pages always do. A test that
    // relied on the fallback was relying on the most disclosing default in the
    // one expression whose job is to cap disclosure (round 4, A6).
    $res = $m->scanProject(149, null, 200, null, ['valueCeiling' => 'raw']);
    check('scan: stats count records and rules', $res['stats']['records'] === 3 && $res['stats']['rules'] === 4);
    function scanHits($res, $type) {
        return array_values(array_filter($res['violations'], function ($v) use ($type) { return $v['type'] === $type; }));
    }
    $chk = scanHits($res, 'single');
    check('scan: bad check character found (record 1 only)',
        count($chk) === 1 && $chk[0]['record'] === '1' && $chk[0]['field'] === 'pid');
    $con = scanHits($res, 'constraint');
    check('scan: violated constraint found (record 1 only)',
        count($con) === 1 && $con[0]['record'] === '1' && $con[0]['field'] === 'end');
    $req = scanHits($res, 'required');
    check('scan: blank required found (record 1 only)',
        count($req) === 1 && $req[0]['record'] === '1' && $req[0]['field'] === 'phone'
        && $req[0]['reason'] === 'required-blank');
    $unq = scanHits($res, 'unique');
    $unqRecs = array_map(function ($v) { return $v['record']; }, $unq);
    sort($unqRecs);
    check('scan: duplicate pair flagged on BOTH records',
        count($unq) === 2 && $unqRecs === ['1', '2'] && $unq[0]['field'] === 'sid');
    // 1.8.0 REVERSED this. The report withheld the value entirely, which made it
    // honest but not actionable: a data manager could not tell a typo from a
    // systematic import bug without opening every record. The value is now shown
    // under an explicit project setting, defaulting to 'raw' — see the
    // scan-value-storage section below for the redaction and fail-closed cases.
    check('scan: the report now carries the offending value',
        (bool) array_filter($res['violations'], function ($v) { return isset($v['value']); }));
    check('scan: and a required-blank still shows no value, because there is none',
        (bool) array_filter($res['violations'], function ($v) {
            return $v['reason'] === 'required-blank' && $v['value'] === null;
        }));
    $mDef = newModule([], $scDict, $scData, 149);
    // The ceiling is RAW here on purpose: the only thing withholding must be the
    // PROJECT setting, or the check passes for two reasons and would keep
    // passing if that default were ever flipped.
    $resDef = $mDef->scanProject(149, null, 200, null, ['valueCeiling' => 'raw']);
    check('scan: a project nobody has configured discloses no value at all',
        !array_filter($resDef['violations'], function ($v) {
            return isset($v['value']) && $v['value'] !== null;
        }));
    check('scan: while the duplicate shows the value that duplicated',
        (bool) array_filter($res['violations'], function ($v) {
            return $v['type'] === 'unique' && $v['value'] !== null && $v['value'] !== '';
        }));

    // DAG filter: scanning as a 'north' user sees only north records — and the
    // duplicate pair (split across DAGs, project scope) is NOT reported because
    // the south record is outside the visible set.
    // THE GROUP ID, NOT THE NAME. Wave 6 put every scope value on the id axis;
    // scanProject() resolves it back to the exported name once, at the top, so
    // the fixture has to be able to answer that resolution. Seeded and cleared
    // here rather than globally, because \REDCap::$groupNames is shared and an
    // unresolvable group is now a refusal rather than a silent empty scan.
    \REDCap::$groupNames = [7 => 'north'];
    $res = $m->scanProject(149, '7');
    \REDCap::$groupNames = [];
    check('scan: DAG filter scopes the record set', $res['stats']['records'] === 2);
    $recs = array_unique(array_map(function ($v) { return $v['record']; }, $res['violations']));
    check('scan: DAG filter never names another group\'s record', !in_array('2', $recs, true));

    // unique scope=dag in the scan: same value in two DAGs is NOT a duplicate
    $scDictD = $scDict;
    $scDictD['sid']['field_annotation'] = '@UVUNIQUE=dag';
    $m = newModule([], $scDictD, $scData, 149);
    $res = $m->scanProject(149);
    check('scan: dag-scoped unique ignores cross-DAG repeats', count(scanHits($res, 'unique')) === 0);

    /* M1, revised by UNQ-1: records in NO group form one group of their own.
     *
     * The bucket key appends (string) $recDag, '' for a record REDCap returned
     * with no redcap_data_access_group, so the ungrouped records share one
     * bucket and are compared with each other only. M1 had the scan refuse
     * them instead, while the live check compared them with every group and
     * README described this meaning: three paths, three answers. The live
     * check and the audit now give the same answer (tests/unique_scope_php.php).
     */
    $scDataNoDag = [
        '1' => [351 => ['record_id' => '1', 'pid' => '70', 'start' => '2024-01-01',
                        'end' => '2024-02-01', 'phone' => '677', 'sid' => 'LOOSE']],
        '2' => [351 => ['record_id' => '2', 'pid' => '70', 'start' => '2024-01-01',
                        'end' => '2024-02-01', 'phone' => '678', 'sid' => 'LOOSE']],
        '3' => [351 => ['record_id' => '3', 'pid' => '70', 'start' => '2024-01-01',
                        'end' => '2024-02-01', 'phone' => '679', 'sid' => 'LOOSE',
                        'redcap_data_access_group' => 'north']],
    ];
    $resND = newModule([], $scDictD, $scDataNoDag, 149)->scanProject(149);
    $ndRecs = [];
    foreach (scanHits($resND, 'unique') as $v) $ndRecs[(string) $v['record']] = true;
    check('UNQ-1: two records in no group ARE duplicates of each other',
        count(scanHits($resND, 'unique')) === 2 && isset($ndRecs['1']) && isset($ndRecs['2']));
    check('UNQ-1: and the record of group north is not among them', !isset($ndRecs['3']));
    check('UNQ-1: and the ungrouped records are no rule problem',
        !array_filter($resND['unconfigurable'], function ($u) { return stripos($u['why'], 'not in one') !== false; }));
    // A duplicate inside a group is found in the same run, and the two kinds
    // of group never meet.
    $scDataMixed = $scDataNoDag;
    $scDataMixed['4'] = [351 => ['record_id' => '4', 'pid' => '70', 'start' => '2024-01-01',
                                 'end' => '2024-02-01', 'phone' => '680', 'sid' => 'LOOSE',
                                 'redcap_data_access_group' => 'north']];
    $resMix = newModule([], $scDictD, $scDataMixed, 149)->scanProject(149);
    $mixRecs = [];
    foreach (scanHits($resMix, 'unique') as $v) $mixRecs[(string) $v['record']] = true;
    check('M1: a real duplicate INSIDE a group is still found in the same run',
        isset($mixRecs['3']) && isset($mixRecs['4']));
    check('UNQ-1: the ungrouped pair is a duplicate group of its own in the same run',
        isset($mixRecs['1']) && isset($mixRecs['2']) && count(scanHits($resMix, 'unique')) === 4);
    // THE CONTROL FOR THE SCOPE ITSELF. Under project scope the very same three
    // records ARE all duplicates of one another.

    $scDictP = $scDictD;
    $scDictP['sid']['field_annotation'] = '@UVUNIQUE';
    $resProj = newModule([], $scDictP, $scDataNoDag, 149)->scanProject(149);
    check('M1 control: under project scope the same ungrouped records ARE duplicates',
        count(scanHits($resProj, 'unique')) === 3);

    // repeating instruments: a violation on instance 2 carries its instance
    $scDataR = [
        '1' => [
            351 => ['record_id' => '1', 'start' => '2024-05-01', 'phone' => 'x', 'pid' => '70', 'sid' => 'A1'],
            'repeat_instances' => [351 => ['sf' => [
                1 => ['end' => '2024-06-01'],
                2 => ['end' => '2024-01-01'],   // violates end>=start
            ]]],
        ],
    ];
    $m = newModule([], $scDict, $scDataR, 149);
    $res = $m->scanProject(149);
    $con = scanHits($res, 'constraint');
    check('scan: repeat instance violation carries its instance number',
        count($con) === 1 && $con[0]['instance'] === 2 && $con[0]['record'] === '1');

    // ---- chunking (1.6.3) ----------------------------------------------------
    // Until 1.6.3 the getData mock ignored $params['records'] and returned the
    // whole project on every call, so this section proved only that the loop
    // ITERATED. A scan that requested the wrong slice each time — or the same
    // slice three times — still saw every record and produced identical output.
    // The mock now honours 'records', and these checks read what was asked for.
    \REDCap::$getDataCalls = [];
    $m = newModule([], $scDict, $scData, 149);
    $res = $m->scanProject(149, null, 1);
    check('scan: chunked read covers all records',
        $res['stats']['records'] === 3 && count(scanHits($res, 'unique')) === 2);

    $chunked = [];
    foreach (\REDCap::$getDataCalls as $c) if (!empty($c['records'])) $chunked[] = $c['records'];
    check('scan: chunkSize=1 issues exactly one chunk read per record',
        count($chunked) === 3);
    check('scan: and each chunk asks for exactly one record',
        count(array_filter($chunked, function ($r) { return count($r) === 1; })) === 3);
    $asked = [];
    foreach ($chunked as $r) foreach ($r as $x) $asked[(string) $x] = true;
    check('scan: and the chunks together ask for every record, none twice',
        count($asked) === 3 && isset($asked['1']) && isset($asked['2']) && isset($asked['3']));
    $preReads = 0;
    foreach (\REDCap::$getDataCalls as $c) if (empty($c['records'])) $preReads++;
    check('scan: the record list is read once, without a records filter',
        $preReads === 1);

    // The differential property: chunk size must not change the answer. This is
    // what a batched implementation will have to keep true, so pin it now.
    \REDCap::$getDataCalls = [];
    $m = newModule([], $scDict, $scData, 149);
    $whole = $m->scanProject(149, null, 500);
    $norm = function ($r) {
        $v = $r['violations'];
        usort($v, function ($a, $b) { return strcmp(json_encode($a), json_encode($b)); });
        return [json_encode($v), $r['status'], $r['stats']['records'], $r['stats']['contexts']];
    };
    check('scan: chunk size 1 and 500 produce identical findings and status',
        $norm($whole) === $norm($res));

    // unconfigurable rules are reported once, not per record
    $scDictU = $scDict;
    $scDictU['end']['field_annotation'] = '@UVASSERT={"assert":"[end]>=[start]","when":"[ghost]=\'1\'"}';
    // (unknown ref caught at config time -> configError rule -> excluded from live rules)
    $m = newModule([], $scDictU, $scData, 149);
    $res = $m->scanProject(149);
    check('scan: config-error rules are excluded, not evaluated',
        count(scanHits($res, 'constraint')) === 0);

    // ---- @UVUNIQUE survey opt-in is REFUSED on Identifier fields --------------
    // Security-scan advisory (15 Jul 2026): the survey path is unauthenticated,
    // so an "already used" answer on an IDENTIFIER would let anyone with the
    // survey link test whether a named person is enrolled. REDCap already knows
    // which fields those are, so the module refuses rather than warns.
    $idDict = [
        'record_id' => ['field_type' => 'text', 'field_annotation' => '', 'form_name' => 'if'],
        'nat_id'    => ['field_type' => 'text', 'form_name' => 'if', 'identifier' => 'y',
                        'field_annotation' => '@UVUNIQUE={"surveys":true}'],
        'token'     => ['field_type' => 'text', 'form_name' => 'if', 'identifier' => '',
                        'field_annotation' => '@UVUNIQUE={"surveys":true}'],
        'nat_id2'   => ['field_type' => 'text', 'form_name' => 'if', 'identifier' => 'y',
                        'field_annotation' => '@UVUNIQUE'],
    ];
    $idData = ['1' => [351 => ['record_id' => '1', 'nat_id' => 'ID-1', 'token' => 'TK-1', 'nat_id2' => 'ID-2']]];
    $m = newModule([], $idDict, $idData, 149);
    ob_start();
    $m->redcap_data_entry_form_top(149, '2', 'if', 351, null, 1);
    $html = ob_get_clean();
    check('annotation: survey opt-in on an Identifier is a visible config error',
        strpos($html, 'cannot be enabled on a field REDCap marks as an Identifier') !== false);
    $cfg = null;
    if (preg_match('#application/json" id="inspire-validator-config">(.*?)</script>#s', $html, $mm)) {
        $cfg = json_decode($mm[1], true);
    }
    $liveFieldsOf = function ($cfg) {
        $out = [];
        foreach (($cfg['rules'] ?? []) as $r) {
            if (!empty($r['configError'])) continue;
            foreach (($r['fields'] ?? []) as $f) $out[] = $f;
        }
        return $out;
    };
    $liveF = $liveFieldsOf($cfg);
    check('  the refused rule is NOT live', !in_array('nat_id', $liveF, true));
    check('  a NON-identifier survey opt-in still works', in_array('token', $liveF, true));
    check('  unique on an Identifier is fine WITHOUT the survey opt-in', in_array('nat_id2', $liveF, true));

    // endpoint defence in depth: even if such a rule existed, surveys get nothing
    $m = newModule([], $idDict, $idData, 149);
    $r = $m->redcap_module_ajax('unique-check', ['field' => 'nat_id', 'values' => ['nat_id' => 'ID-1']],
        149, '2', 'if', 351, 1, 'shash', null, null, '', '', null, null);
    check('endpoint: survey check on an Identifier field refused', isset($r['error']));

    // THE UNAUTHENTICATED, NON-SURVEY CALLER (no session, no survey hash).
    // "unique-check" is in no-auth-ajax-actions, so this request is reachable by
    // anyone. v1.4.1 keyed its guards on $survey_hash, so omitting the hash
    // skipped the opt-in check, the Identifier refusal AND the rate limit, and
    // still answered used/free — the exact oracle the guard exists to prevent.
    // Guards must key on AUTHENTICATION, not on survey-ness.
    $anon = function ($m, $field, $val) {
        return $m->redcap_module_ajax('unique-check', ['field' => $field, 'values' => [$field => $val]],
            149, '2', 'if', 351, 1, null, null, null, '', '', null, null);  // no hash, no user
    };
    $m = newModule([], $idDict, $idData, 149);
    $r = $anon($m, 'nat_id2', 'ID-2');   // Identifier, unique rule, surveys NOT opted in
    check('anon caller (no hash, no user): Identifier field refused, no oracle',
        isset($r['error']) && !isset($r['used']));
    $r = $anon($m, 'nat_id', 'ID-1');    // Identifier + surveys:true -> refused config, but be sure
    check('anon caller: Identifier + survey opt-in still refused', isset($r['error']) && !isset($r['used']));
    $r = $anon($m, 'token', 'TK-1');     // non-identifier WITH surveys opt-in -> allowed, boolean only
    check('anon caller: opted-in non-identifier answers boolean only',
        isset($r['used']) && $r['used'] === true && $r['record'] === null);
    // a unique rule WITHOUT the survey opt-in must never answer an anon caller
    $noOptIn = $idDict;
    $noOptIn['plain2'] = ['field_type' => 'text', 'form_name' => 'if', 'identifier' => '',
                          'field_annotation' => '@UVUNIQUE'];
    $m = newModule([], $noOptIn, ['1' => [351 => ['record_id' => '1', 'plain2' => 'P-1']]], 149);
    $r = $anon($m, 'plain2', 'P-1');
    check('anon caller: unique rule without the survey opt-in refused',
        isset($r['error']) && !isset($r['used']));
    // ...while the SAME field answers a logged-in staff user in full
    $r = $m->redcap_module_ajax('unique-check', ['field' => 'plain2', 'values' => ['plain2' => 'P-1']],
        149, '2', 'if', 351, 1, null, null, null, '', '', 'staff1', null);
    check('staff caller: same field answers with the record id',
        isset($r['used']) && $r['used'] === true && $r['record'] === '1');
    // ... while staff (authenticated) still get the full answer on that field.
    // (newModule() rebinds the shared \REDCap::$data static, so restore the
    // identifier dataset first — the anon block above pointed it elsewhere.)
    $m = newModule([], $idDict, $idData, 149);
    $r = $m->redcap_module_ajax('unique-check', ['field' => 'nat_id2', 'values' => ['nat_id2' => 'ID-2']],
        149, '2', 'if', 351, 1, null, null, null, '', '', 'staff1', null);
    check('endpoint: staff check on an Identifier field still answers',
        isset($r['used']) && $r['used'] === true && $r['record'] === '1');

    // F3: the identifier oracle must FAIL CLOSED when the data dictionary is
    // unreadable. A settings-channel unique rule with the survey opt-in survives a
    // null dictionary (settingRowToRule skips field/type/identifier gating when the
    // dd is unavailable), and projectIdentifierFields() then returns null — under
    // which isIdentifier(null, …) is false. findCollision() needs no dictionary, so
    // it could still resolve the value; the endpoint must refuse the unauthenticated
    // answer rather than reopen the existence oracle. Empty dict [] => dataDictionary()
    // is null; the value SECRET-ID exists in another record so a leak WOULD occur.
    $survSettingRule = [[
        'rule-type' => 'unique', 'fields' => ['nat_id'], 'unique-surveys' => '1',
    ]];
    $m = newModule($survSettingRule, [],
        ['1' => [351 => ['record_id' => '1', 'nat_id' => 'SECRET-ID']]], 149);
    $r = $m->redcap_module_ajax('unique-check', ['field' => 'nat_id', 'values' => ['nat_id' => 'SECRET-ID']],
        149, '2', 'if', 351, 1, null, null, null, '', '', null, null);  // anon: no hash, no user
    check('F3: anon oracle fails CLOSED when the dictionary is unreadable (no used/free leaked)',
        isset($r['error']) && !isset($r['used']));

    // H-01: the Identifier refusal must cover COMPOSITE "with" fields, not only the
    // primary field. A survey uniqueness answer whose key includes an identifying
    // value (surveys:true with ["dob"]) is the same unauthenticated existence-oracle
    // risk the single-field refusal closes — on the primary field OR any with-field.
    $compDict = [
        'record_id' => ['field_type' => 'text', 'field_annotation' => '', 'form_name' => 'if'],
        'tok' => ['field_type' => 'text', 'form_name' => 'if', 'identifier' => '',
                  'field_annotation' => '@UVUNIQUE={"surveys":true,"with":["dob"]}'],
        'dob' => ['field_type' => 'text', 'form_name' => 'if', 'identifier' => 'y', 'field_annotation' => ''],
    ];
    $compData = ['1' => [351 => ['record_id' => '1', 'tok' => 'TK-9', 'dob' => '1980-01-01']]];
    $m = newModule([], $compDict, $compData, 149);
    ob_start();
    $m->redcap_data_entry_form_top(149, '2', 'if', 351, null, 1);
    $html = ob_get_clean();
    check('H-01: annotation survey opt-in with an Identifier "with" field is a config error',
        strpos($html, 'Identifier') !== false && strpos($html, 'dob') !== false);
    $cfgC = null;
    if (preg_match('#application/json" id="inspire-validator-config">(.*?)</script>#s', $html, $mm)) {
        $cfgC = json_decode($mm[1], true);
    }
    check('H-01: the composite-Identifier rule is NOT live', !in_array('tok', $liveFieldsOf($cfgC), true));
    // endpoint defence in depth: an anon caller gets no used/free for that rule
    $m = newModule([], $compDict, $compData, 149);
    $r = $m->redcap_module_ajax('unique-check', ['field' => 'tok', 'values' => ['tok' => 'TK-9', 'dob' => '1980-01-01']],
        149, '2', 'if', 351, 1, null, null, null, '', '', null, null);
    check('H-01: anon composite check involving an Identifier with-field gets no oracle',
        isset($r['error']) && !isset($r['used']));
    // settings save-gate refuses the same combination, naming the identifier field
    $m = newModule([], $compDict, [], 149);
    $msg = $m->validateSettings(modeFlat([
        ['rule-type' => 'unique', 'fields' => ['tok'], 'unique-with' => 'dob',
         'unique-surveys' => '1', 'block-save' => 'off'],
    ]));
    check('H-01: save gate refuses survey opt-in with an Identifier composite field',
        is_string($msg) && strpos($msg, 'Identifier') !== false && strpos($msg, 'dob') !== false);
    // control: a NON-identifier composite field is still allowed
    $okDict = $compDict;
    $okDict['tok'] = ['field_type' => 'text', 'form_name' => 'if', 'identifier' => '',
                      'field_annotation' => '@UVUNIQUE={"surveys":true,"with":["site"]}'];
    $okDict['site'] = ['field_type' => 'text', 'form_name' => 'if', 'identifier' => '', 'field_annotation' => ''];
    $m = newModule([], $okDict, ['1' => [351 => ['record_id' => '1', 'tok' => 'TK-9', 'site' => 'N']]], 149);
    ob_start();
    $m->redcap_data_entry_form_top(149, '2', 'if', 351, null, 1);
    $html = ob_get_clean();
    $cfgOK = null;
    if (preg_match('#application/json" id="inspire-validator-config">(.*?)</script>#s', $html, $mm)) {
        $cfgOK = json_decode($mm[1], true);
    }
    check('H-01 control: survey opt-in with a NON-identifier composite field still works',
        in_array('tok', $liveFieldsOf($cfgOK), true));

    // H-03: a cross-instrument / repeating composite @UVUNIQUE must agree across the
    // live endpoint, the post-save audit, and the scan. Rule on a REPEATING lab
    // field (specimen_id) composited with an EVENT-level field (site) on another
    // instrument. Records 1 and 2 both hold (specimen_id=S77, site=1), the two
    // components split across the event node (site) and a repeat instance (specimen).
    $xiDict = [
        'record_id'   => ['field_type' => 'text', 'field_annotation' => '', 'form_name' => 'enroll'],
        'site'        => ['field_type' => 'text', 'form_name' => 'enroll', 'identifier' => '', 'field_annotation' => ''],
        'specimen_id' => ['field_type' => 'text', 'form_name' => 'lab', 'identifier' => '',
                          'field_annotation' => '@UVUNIQUE={"with":["site"]}'],
    ];
    $xiData = [
        '1' => [351 => ['record_id' => '1', 'site' => '1'],
                'repeat_instances' => [351 => ['lab' => [1 => ['specimen_id' => 'S77']]]]],
        '2' => [351 => ['record_id' => '2', 'site' => '1'],
                'repeat_instances' => [351 => ['lab' => [1 => ['specimen_id' => 'S77']]]]],
    ];
    // (a) post-save AUDIT of record 2 now detects it (leg B: findCollision compares
    //     merged contexts, not single raw rows). Missed before the fix.
    $m = newModule([], $xiDict, $xiData, 149);
    $m->redcap_save_record(149, '2', 'lab', 351, null, null, null, 1);
    $uniqAudit = array_values(array_filter(invalidLogs($m), function ($c) {
        return isset($c[1]['type']) && $c[1]['type'] === 'unique';
    }));
    check('H-03 audit: cross-instrument composite duplicate is detected (was missed)',
        count($uniqAudit) >= 1);
    // (b) the LIVE endpoint resolves the off-instrument "site" server-side (leg A):
    //     the client sends site="" because site is off the lab page, but the server
    //     reads the saved value and finds the collision. False "available" before.
    $m = newModule([], $xiDict, $xiData, 149);
    $r = $m->redcap_module_ajax('unique-check',
        ['field' => 'specimen_id', 'values' => ['specimen_id' => 'S77', 'site' => '']],
        149, '2', 'lab', 351, 1, null, null, null, '', '', 'staff1', null);
    check('H-03 endpoint: off-page composite value resolved server-side -> collision found',
        isset($r['used']) && $r['used'] === true);
    // control: a genuinely new specimen still reads free (no false positive)
    $r = $m->redcap_module_ajax('unique-check',
        ['field' => 'specimen_id', 'values' => ['specimen_id' => 'S99', 'site' => '']],
        149, '2', 'lab', 351, 1, null, null, null, '', '', 'staff1', null);
    check('H-03 endpoint: a new specimen still reads free', isset($r['used']) && $r['used'] === false);
    // (c) the SCAN detects the same duplicate — audit and scan now AGREE.
    $m = newModule([], $xiDict, $xiData, 149);
    $res = $m->scanProject(149);
    $uniqScan = array_values(array_filter($res['violations'], function ($v) { return $v['type'] === 'unique'; }));
    check('H-03 scan: same cross-instrument duplicate detected (audit == scan)', count($uniqScan) >= 2);

    // M-05: a config-broken rule enforces nothing; the scan must DISCLOSE it rather
    // than imply a clean project. Mixed set: one live @UVREQUIRED (scan runs fully)
    // and one config-error @UVALIDATE (unknown algorithm).
    $m5Dict = [
        'record_id' => ['field_type' => 'text', 'field_annotation' => '', 'form_name' => 'f'],
        'code' => ['field_type' => 'text', 'form_name' => 'f', 'identifier' => '',
                   'field_annotation' => '@UVALIDATE={"algorithm":"bogus"}'],
        'good' => ['field_type' => 'text', 'form_name' => 'f', 'identifier' => '',
                   'field_annotation' => '@UVREQUIRED'],
    ];
    // Form f was saved (status '0'): the scan checks started forms only (R2O-2),
    // and 'code' is not read because its rule is not live.
    $m = newModule([], $m5Dict, ['1' => [351 => ['record_id' => '1', 'code' => 'ABC', 'good' => '', 'f_complete' => '0']]], 149);
    $res = $m->scanProject(149);
    check('M-05: a config-error rule is surfaced in the scan, not silently skipped',
        count(array_filter($res['unconfigurable'], function ($u) {
            return strpos($u['why'], 'configuration error') !== false;
        })) >= 1);
    check('M-05: the config-error rule produced no phantom violations',
        count(array_filter($res['violations'], function ($v) { return $v['field'] === 'code'; })) === 0);
    check('M-05: the live rule still ran (blank required detected)',
        count(array_filter($res['violations'], function ($v) { return $v['field'] === 'good' && $v['type'] === 'required'; })) === 1);

    // L-01: distinct composite tuples must not collide when a value contains the raw
    // separator byte. (X<US>Y, Z) and (X, Y<US>Z) are DISTINCT but joined with 0x1F
    // they share a key -> a false duplicate. json_encode keys keep them apart.
    $us = "\x1f";
    $l1Dict = [
        'record_id' => ['field_type' => 'text', 'field_annotation' => '', 'form_name' => 'f'],
        'a' => ['field_type' => 'text', 'form_name' => 'f', 'identifier' => '', 'field_annotation' => '@UVUNIQUE={"with":["b"]}'],
        'b' => ['field_type' => 'text', 'form_name' => 'f', 'identifier' => '', 'field_annotation' => ''],
    ];
    $m = newModule([], $l1Dict, [
        '1' => [351 => ['record_id' => '1', 'a' => 'X' . $us . 'Y', 'b' => 'Z']],
        '2' => [351 => ['record_id' => '2', 'a' => 'X', 'b' => 'Y' . $us . 'Z']],
    ], 149);
    $res = $m->scanProject(149);
    check('L-01: distinct composite tuples with a raw separator are not a false duplicate',
        count(array_filter($res['violations'], function ($v) { return $v['type'] === 'unique'; })) === 0);
    // sanity: a genuine composite duplicate is still detected
    $m = newModule([], $l1Dict, [
        '1' => [351 => ['record_id' => '1', 'a' => 'X', 'b' => 'Z']],
        '2' => [351 => ['record_id' => '2', 'a' => 'X', 'b' => 'Z']],
    ], 149);
    $res = $m->scanProject(149);
    check('L-01 sanity: a genuine composite duplicate is still detected',
        count(array_filter($res['violations'], function ($v) { return $v['type'] === 'unique'; })) >= 2);

    // L01-UTF8-COLLAPSE: distinct values differing only in invalid-UTF8 bytes must
    // not collapse to one scan key (json_encode's substitute flag mapped both to
    // U+FFFD, causing a false duplicate the enforcement engine never saw).
    $luDict = [
        'record_id' => ['field_type' => 'text', 'field_annotation' => '', 'form_name' => 'f'],
        'v' => ['field_type' => 'text', 'form_name' => 'f', 'identifier' => '', 'field_annotation' => '@UVUNIQUE'],
    ];
    $m = newModule([], $luDict, [
        '1' => [351 => ['record_id' => '1', 'v' => "\x80"]],
        '2' => [351 => ['record_id' => '2', 'v' => "\x81"]],
    ], 149);
    $res = $m->scanProject(149);
    check('L01-UTF8-COLLAPSE: distinct invalid-UTF8 values are not a false duplicate',
        count(array_filter($res['violations'], function ($x) { return $x['type'] === 'unique'; })) === 0);
    $m = newModule([], $luDict, [
        '1' => [351 => ['record_id' => '1', 'v' => "\x80"]],
        '2' => [351 => ['record_id' => '2', 'v' => "\x80"]],
    ], 149);
    $res = $m->scanProject(149);
    check('L01-UTF8-COLLAPSE control: identical invalid-UTF8 values ARE a duplicate',
        count(array_filter($res['violations'], function ($x) { return $x['type'] === 'unique'; })) >= 2);

    // UV-1553-01: the scan must surface config-error rules even when there are no
    // scannable records — the empty-records early return dropped them before.
    $emptyScanDict = [
        'record_id' => ['field_type' => 'text', 'field_annotation' => '', 'form_name' => 'f'],
        'good' => ['field_type' => 'text', 'form_name' => 'f', 'identifier' => '', 'field_annotation' => '@UVREQUIRED'],
        'bad' => ['field_type' => 'text', 'form_name' => 'f', 'identifier' => '', 'field_annotation' => '@UVALIDATE={"algorithm":"bogus"}'],
    ];
    $m = newModule([], $emptyScanDict, [], 149);   // NO records
    $res = $m->scanProject(149);
    check('UV-1553-01: config-error rule surfaced even with zero scannable records',
        count(array_filter($res['unconfigurable'], function ($u) { return strpos($u['why'], 'configuration error') !== false; })) >= 1);

    // F9: inject only rules whose fields are on the RENDERED instrument, so a
    // rule-heavy project does not stack one document.body MutationObserver per
    // project rule on every form (the 1.5.1 perf issue). Off-form rules stay
    // covered by the post-save audit and the Validation scan.
    $f9Dict = [
        'record_id' => ['field_type' => 'text', 'field_annotation' => '', 'form_name' => 'fa'],
        'a_code' => ['field_type' => 'text', 'form_name' => 'fa', 'identifier' => '', 'field_annotation' => '@UVALIDATE'],
        'b_code' => ['field_type' => 'text', 'form_name' => 'fb', 'identifier' => '', 'field_annotation' => '@UVALIDATE'],
    ];
    $renderForm = function ($m, $instrument) {
        ob_start();
        $m->redcap_data_entry_form_top(149, '1', $instrument, 351, null, 1);
        $html = ob_get_clean();
        $cfg = null;
        if (preg_match('#application/json" id="inspire-validator-config">(.*?)</script>#s', $html, $mm)) {
            $cfg = json_decode($mm[1], true);
        }
        return $cfg;
    };
    $liveA = $liveFieldsOf($renderForm(newModule([], $f9Dict, [], 149), 'fa'));
    check('F9: rendering form fa injects its own rule', in_array('a_code', $liveA, true));
    check('F9: rendering form fa does NOT inject the other form\'s rule', !in_array('b_code', $liveA, true));
    $liveB = $liveFieldsOf($renderForm(newModule([], $f9Dict, [], 149), 'fb'));
    check('F9: rendering form fb injects only its own rule',
        in_array('b_code', $liveB, true) && !in_array('a_code', $liveB, true));
    // a rule that covers fields on BOTH forms is injected on each with only that
    // form's fields (so the browser binds only the on-page ones).
    $f9Dict2 = [
        'record_id' => ['field_type' => 'text', 'field_annotation' => '', 'form_name' => 'fa'],
        'x1' => ['field_type' => 'text', 'form_name' => 'fa', 'identifier' => '', 'field_annotation' => '@UVREQUIRED'],
        'x2' => ['field_type' => 'text', 'form_name' => 'fb', 'identifier' => '', 'field_annotation' => '@UVREQUIRED'],
    ];
    // x1 and x2 carry byte-identical tags -> one rule covering both fields; on form
    // fa only x1 must remain in that rule's field list.
    $cfgA2 = $renderForm(newModule([], $f9Dict2, [], 149), 'fa');
    $reqRuleFields = [];
    foreach (($cfgA2['rules'] ?? []) as $rr) {
        if (empty($rr['configError']) && ($rr['type'] ?? '') === 'required') $reqRuleFields = $rr['fields'] ?? [];
    }
    check('F9: a cross-form rule injects only the rendered form\'s field',
        in_array('x1', $reqRuleFields, true) && !in_array('x2', $reqRuleFields, true));

    // F4: the live endpoint narrows the collision query with a filterLogic so the
    // whole project is not exported on every no-auth call. The exact comparison and
    // the post-save audit stay authoritative, so correctness is unchanged.
    $f4Dict = [
        'record_id' => ['field_type' => 'text', 'field_annotation' => '', 'form_name' => 'if'],
        'pid_f' => ['field_type' => 'text', 'form_name' => 'if', 'identifier' => '', 'field_annotation' => '@UVUNIQUE'],
    ];
    $m = newModule([], $f4Dict, ['1' => [351 => ['record_id' => '1', 'pid_f' => 'UNIQ-1']]], 149);
    \REDCap::$lastGetDataParams = null;
    $r = $m->redcap_module_ajax('unique-check', ['field' => 'pid_f', 'values' => ['pid_f' => 'UNIQ-1']],
        149, '2', 'if', 351, 1, null, null, null, '', '', 'staff1', null);
    check('F4: live endpoint still finds the collision', isset($r['used']) && $r['used'] === true);
    check('F4: live endpoint narrows the query with a filterLogic on the candidate value',
        isset(\REDCap::$lastGetDataParams['filterLogic'])
        && \REDCap::$lastGetDataParams['filterLogic'] === "lower([pid_f]) = 'uniq-1'");
    // a value that cannot be safely inlined (contains a quote) falls back to the full scan
    $m = newModule([], $f4Dict, ['1' => [351 => ['record_id' => '1', 'pid_f' => "A'B"]]], 149);
    \REDCap::$lastGetDataParams = null;
    $r = $m->redcap_module_ajax('unique-check', ['field' => 'pid_f', 'values' => ['pid_f' => "A'B"]],
        149, '2', 'if', 351, 1, null, null, null, '', '', 'staff1', null);
    check('F4: an unsafe value falls back to the full scan (no filterLogic)',
        !isset(\REDCap::$lastGetDataParams['filterLogic']));
    check('F4: the fallback full scan still finds the collision', isset($r['used']) && $r['used'] === true);
    // the post-save AUDIT never narrows — it keeps the authoritative full scan
    $m = newModule([], $f4Dict, [
        '1' => [351 => ['record_id' => '1', 'pid_f' => 'UNIQ-1']],
        '2' => [351 => ['record_id' => '2', 'pid_f' => 'UNIQ-1']],
    ], 149);
    \REDCap::$lastGetDataParams = null;
    $m->redcap_save_record(149, '2', 'if', 351, null, null, null, 1);
    check('F4: the post-save audit does NOT narrow (full-scan authoritative)',
        !isset(\REDCap::$lastGetDataParams['filterLogic']));
    // F4-DAG-01: a dag-scoped live check must NOT narrow — narrowing drops the
    // current record from the result and breaks DAG resolution, so a no-DAG user
    // would get a false cross-DAG "already used". dag scope keeps the full scan.
    $f4dagDict = [
        'record_id' => ['field_type' => 'text', 'field_annotation' => '', 'form_name' => 'if'],
        'pid_d' => ['field_type' => 'text', 'form_name' => 'if', 'identifier' => '', 'field_annotation' => '@UVUNIQUE=dag'],
    ];
    $m = newModule([], $f4dagDict, ['1' => [351 => ['record_id' => '1', 'pid_d' => 'D-1']]], 149);
    \REDCap::$lastGetDataParams = null;
    $r = $m->redcap_module_ajax('unique-check', ['field' => 'pid_d', 'values' => ['pid_d' => 'D-2']],
        149, '2', 'if', 351, 1, null, null, null, '', '', 'staff1', null);
    check('F4-DAG-01: a dag-scoped live check does NOT narrow (full scan resolves the current DAG)',
        !isset(\REDCap::$lastGetDataParams['filterLogic']));
    // control: a project-scoped check still narrows (the amplification guard applies)
    $m = newModule([], $f4Dict, ['1' => [351 => ['record_id' => '1', 'pid_f' => 'P-1']]], 149);
    \REDCap::$getDataCalls = [];
    $m->redcap_module_ajax('unique-check', ['field' => 'pid_f', 'values' => ['pid_f' => 'P-2']],
        149, '2', 'if', 351, 1, null, null, null, '', '', 'staff1', null);
    check('F4-DAG-01 control: a project-scoped check still narrows',
        isset(\REDCap::$getDataCalls[0]['filterLogic']));
    // The filter compares letters through lower(), as the rule does; its miss
    // is still confirmed by a full read (a saved value may have spaces around it)...
    check('lookup case: a narrowed miss on a value with letters is confirmed by a full read',
        count(\REDCap::$getDataCalls) === 2 && \REDCap::$getDataCalls[0]['filterLogic'] === "lower([pid_f]) = 'p-2'"
        && !isset(\REDCap::$getDataCalls[1]['filterLogic']));
    // ...and the filter finds the duplicate typed in another case.
    $r = $m->redcap_module_ajax('unique-check', ['field' => 'pid_f', 'values' => ['pid_f' => 'p-1']],
        149, '2', 'if', 351, 1, null, null, null, '', '', 'staff1', null);
    check('lookup case: "p-1" is used when "P-1" is saved', ($r['used'] ?? null) === true && ($r['record'] ?? null) === '1');
    // A value with no letters: its narrowed miss is confirmed by a full read as well.
    $m = newModule([], $f4Dict, ['1' => [351 => ['record_id' => '1', 'pid_f' => '11-1']]], 149);
    \REDCap::$getDataCalls = [];
    $m->redcap_module_ajax('unique-check', ['field' => 'pid_f', 'values' => ['pid_f' => '11-2']],
        149, '2', 'if', 351, 1, null, null, null, '', '', 'staff1', null);
    check('lookup case: a narrowed miss on a value with no letters is confirmed too', count(\REDCap::$getDataCalls) === 2);
    // A saved value with spaces around it: the filter cannot see it, the full read does.
    \REDCap::$exactFilter = true;
    foreach (["P-1 ", "P-1\xC2\xA0", " p-1"] as $padded) {
        $m = newModule([], $f4Dict, ['1' => [351 => ['record_id' => '1', 'pid_f' => $padded]]], 149);
        \REDCap::$getDataCalls = [];
        $r = $m->redcap_module_ajax('unique-check', ['field' => 'pid_f', 'values' => ['pid_f' => 'P-1']],
            149, '2', 'if', 351, 1, null, null, null, '', '', 'staff1', null);
        check('lookup padding: "P-1" is used when ' . json_encode($padded) . ' is saved',
            ($r['used'] ?? null) === true && count(\REDCap::$getDataCalls) === 2);
    }
    $padNum = $f4Dict;
    $padNum['pid_f']['text_validation_type_or_show_slider_number'] = 'integer';
    $m = newModule([], $padNum, ['1' => [351 => ['record_id' => '1', 'pid_f' => "7\xC2\xA0"]]], 149);
    $r = $m->redcap_module_ajax('unique-check', ['field' => 'pid_f', 'values' => ['pid_f' => '007']],
        149, '2', 'if', 351, 1, null, null, null, '', '', 'staff1', null);
    check('lookup padding: "007" is used when "7" with a no-break space is saved', ($r['used'] ?? null) === true);
    \REDCap::$exactFilter = false;
    // An exact rule compares the letters as typed.
    $csDict = $f4Dict;
    $csDict['pid_f']['field_annotation'] = '@UVUNIQUE={"caseSensitive":true}';
    $m = newModule([], $csDict, ['1' => [351 => ['record_id' => '1', 'pid_f' => 'P-1']]], 149);
    \REDCap::$getDataCalls = [];
    $r = $m->redcap_module_ajax('unique-check', ['field' => 'pid_f', 'values' => ['pid_f' => 'p-1']],
        149, '2', 'if', 351, 1, null, null, null, '', '', 'staff1', null);
    check('lookup case: "caseSensitive": true keeps "p-1" free next to "P-1"', ($r['used'] ?? null) === false);
    check('lookup case: ...and its filter compares exactly', \REDCap::$getDataCalls[0]['filterLogic'] === "[pid_f] = 'p-1'");
    // A field that holds numbers is filtered by value, unquoted, so "007" finds 7.
    $numDict = $f4Dict;
    $numDict['pid_f']['text_validation_type_or_show_slider_number'] = 'integer';
    $m = newModule([], $numDict, ['1' => [351 => ['record_id' => '1', 'pid_f' => '7']]], 149);
    \REDCap::$exactFilter = true;
    \REDCap::$getDataCalls = [];
    $r = $m->redcap_module_ajax('unique-check', ['field' => 'pid_f', 'values' => ['pid_f' => '007']],
        149, '2', 'if', 351, 1, null, null, null, '', '', 'staff1', null);
    check('lookup numbers: the filter compares a number by value', \REDCap::$getDataCalls[0]['filterLogic'] === '[pid_f] = 7');
    check('lookup numbers: "007" is used when 7 is saved, from the filter alone',
        ($r['used'] ?? null) === true && count(\REDCap::$getDataCalls) === 1);
    // A comma-decimal number is filtered as typed, so its miss is confirmed.
    $comDict = $f4Dict;
    $comDict['pid_f']['text_validation_type_or_show_slider_number'] = 'number_comma_decimal';
    $m = newModule([], $comDict, ['1' => [351 => ['record_id' => '1', 'pid_f' => '15,0']]], 149);
    \REDCap::$getDataCalls = [];
    $r = $m->redcap_module_ajax('unique-check', ['field' => 'pid_f', 'values' => ['pid_f' => '15']],
        149, '2', 'if', 351, 1, null, null, null, '', '', 'staff1', null);
    check('lookup numbers: a comma-decimal miss is confirmed by a full read, which finds "15,0" for 15',
        ($r['used'] ?? null) === true && count(\REDCap::$getDataCalls) === 2 && !isset(\REDCap::$getDataCalls[1]['filterLogic']));
    \REDCap::$exactFilter = false;

    // F5: a SESSIONLESS flood is bounded per project (the session-only throttle
    // could not count a cookieless caller). CLI has no active session, so the
    // endpoint takes the per-project tier. Pre-seed the budget to the cap -> the
    // next anon check is throttled.
    // An exact rule. This suite has no data table and no lookup index, so a
    // survey lookup asks its read budget (a counter of its own, tier 2) and
    // then reads through REDCap (UNQ-5 of 2026-11-13: the budget comes first).
    $f5Dict = [
        'record_id' => ['field_type' => 'text', 'field_annotation' => '', 'form_name' => 'if'],
        'tok' => ['field_type' => 'text', 'form_name' => 'if', 'identifier' => '',
                  'field_annotation' => '@UVUNIQUE={"surveys":true,"caseSensitive":true}'],
    ];
    $f5Data = ['1' => [351 => ['record_id' => '1', 'tok' => 'TK-1']]];
    $m = newModule([], $f5Dict, $f5Data, 149);
    // The budget spent, in the counter the database owns. 600 is the cap, so the
    // next check makes 601 and is refused.
    //
    // THE BUCKET NUMBER IS DOUBLED and carries the tier in its low bit, because
    // sessioned and sessionless traffic are counted separately - see
    // surveyRateLimited(). CLI has no session, so this is tier 0 (RATE_TIERS).
    $anonSlot = ((int) floor(time() / 60)) * \INSPIRE\UniversalValidator\UniversalValidator::RATE_TIERS;
    $m->rateBuckets['149|' . $anonSlot] = \INSPIRE\UniversalValidator\UniversalValidator::THROTTLE_PROJECT_ANON;
    $r = $m->redcap_module_ajax('unique-check', ['field' => 'tok', 'values' => ['tok' => 'TK-2']],
        149, '2', 'if', 351, 1, null, null, null, '', '', null, null);       // anon: no user
    check('F5: a sessionless caller is throttled once the per-project budget is spent',
        isset($r['error']) && strpos($r['error'], 'too many') !== false);
    // a fresh project: the anon caller is answered, and the check is recorded in the budget
    $m = newModule([], $f5Dict, $f5Data, 149);
    // "TK-1" is saved, so the narrowed read settles it.
    $r = $m->redcap_module_ajax('unique-check', ['field' => 'tok', 'values' => ['tok' => 'TK-1']],
        149, '2', 'if', 351, 1, null, null, null, '', '', null, null);
    check('F5: a fresh sessionless caller is answered (not throttled)', isset($r['used']));
    check('F5: the sessionless check is recorded in the per-project budget',
        ($m->rateBuckets['149|' . $anonSlot] ?? 0) === 1);
    // M16: ONE STATEMENT, NO READ BEFORE IT. The lost-update window was the read
    // - N concurrent requests read the same array, each appended one entry, and
    // the last write won, so the tier could not count the flood it was written
    // for. There is nothing here to read.
    $inserts = 0; $reads = 0;
    foreach ($m->rateStatements as $sql) {
        if (strpos($sql, 'uv_rate_bucket') === false) continue;
        if (strpos($sql, 'INSERT') === 0) $inserts++;
        if (strpos($sql, 'SELECT') === 0) $reads++;
    }
    // Two counters here, one statement each: the throttle and the read budget.
    check('M16: the throttle increments with one statement', $inserts === 2);
    check('M16: and reads nothing from the bucket before writing it', $reads === 0);
    // P2: the increment answers through LAST_INSERT_ID() and the prune answers
    // to nobody, so neither row count is ever read - and ModuleDb::exec() bought
    // one with a second round trip, on every keystroke-debounced survey check.
    // This request creates the bucket, so it runs BOTH writes.
    $counts = 0; $prunes = 0; $answers = 0;
    foreach ($m->rateStatements as $sql) {
        if (strpos($sql, 'ROW_COUNT()') !== false) $counts++;
        if (strpos($sql, 'DELETE') === 0 && strpos($sql, 'uv_rate_bucket') !== false) $prunes++;
        if (strpos($sql, 'SELECT LAST_INSERT_ID()') !== false) $answers++;
    }
    check('P2 (control): the request did prune, and did read its answers', $prunes === 1 && $answers === 2);
    check('P2: the throttle fetches no row count for either write', $counts === 0);
    // The old array is not consulted any more, so a stale system setting from
    // before the upgrade cannot throttle anybody.
    $m = newModule([], $f5Dict, $f5Data, 149);
    $m->systemSettings['uv_noauth_hits_149'] = array_fill(0, 600, time());
    $r = $m->redcap_module_ajax('unique-check', ['field' => 'tok', 'values' => ['tok' => 'TK-8']],
        149, '2', 'if', 351, 1, null, null, null, '', '', null, null);
    check('M16: the retired timestamp array no longer throttles anyone', isset($r['used']));

    // A survey's narrowed read finds "TK-1" for "tk-1" through lower(): one
    // filtered read, made after the read budget was asked (UNQ-5).
    $foldDict = $f5Dict;
    $foldDict['tok']['field_annotation'] = '@UVUNIQUE={"surveys":true}';
    $m = newModule([], $foldDict, $f5Data, 149);
    \REDCap::$exactFilter = true;
    \REDCap::$getDataCalls = [];
    $r = $m->redcap_module_ajax('unique-check', ['field' => 'tok', 'values' => ['tok' => 'tk-1']],
        149, '2', 'if', 351, 1, null, null, null, '', '', null, null);
    $fullSlot = ((int) floor(time() / 60)) * \INSPIRE\UniversalValidator\UniversalValidator::RATE_TIERS + 2;
    check('lookup case: a survey finds "tk-1" used when "TK-1" is saved', $r === ['used' => true, 'record' => null]);
    check('lookup case: ...from the narrowed read alone, counted in the read budget',
        count(\REDCap::$getDataCalls) === 1 && ($m->rateBuckets['149|' . $fullSlot] ?? 0) === 1);
    // A value the filter cannot carry (a quote) is read in full, and every such
    // read spends the budget: an unauthenticated caller cannot export the
    // project on every request by typing a quote.
    $quoted = ['1' => [351 => ['record_id' => '1', 'tok' => "TK'1"]]];
    $m = newModule([], $foldDict, $quoted, 149);
    $r = $m->redcap_module_ajax('unique-check', ['field' => 'tok', 'values' => ['tok' => "tk'1"]],
        149, '2', 'if', 351, 1, null, null, null, '', '', null, null);
    check('survey budget: a value the filter cannot carry is read in full ("tk\'1" is used)', $r === ['used' => true, 'record' => null]);
    check('survey budget: ...and that full read was counted', ($m->rateBuckets['149|' . $fullSlot] ?? 0) === 1);
    $m = newModule([], $foldDict, $quoted, 149);
    $m->rateBuckets['149|' . $fullSlot] = \INSPIRE\UniversalValidator\UniversalValidator::THROTTLE_SURVEY_FULL_READS;
    \REDCap::$getDataCalls = [];
    $r = $m->redcap_module_ajax('unique-check', ['field' => 'tok', 'values' => ['tok' => "tk'1"]],
        149, '2', 'if', 351, 1, null, null, null, '', '', null, null);
    check('survey budget: spent, the answer is "not known", never "free"', $r === ['unknown' => true, 'record' => null]);
    check('survey budget: ...and nothing was read', \REDCap::$getDataCalls === []);
    // A survey asks the budget before any read: free budget, the lookup is
    // counted once for both its reads; spent, the answer is "not known" and
    // not even the narrowed read is made (it was, 600 times a minute, UNQ-5).
    $m = newModule([], $foldDict, $f5Data, 149);
    \REDCap::$getDataCalls = [];
    $r = $m->redcap_module_ajax('unique-check', ['field' => 'tok', 'values' => ['tok' => 'TK-2']],
        149, '2', 'if', 351, 1, null, null, null, '', '', null, null);
    check('survey budget: a narrowed miss is confirmed by a counted full read',
        $r === ['used' => false, 'record' => null] && count(\REDCap::$getDataCalls) === 2
        && ($m->rateBuckets['149|' . $fullSlot] ?? 0) === 1);
    $m = newModule([], $foldDict, $f5Data, 149);
    $m->rateBuckets['149|' . $fullSlot] = \INSPIRE\UniversalValidator\UniversalValidator::THROTTLE_SURVEY_FULL_READS;
    \REDCap::$getDataCalls = [];
    $r = $m->redcap_module_ajax('unique-check', ['field' => 'tok', 'values' => ['tok' => 'TK-2']],
        149, '2', 'if', 351, 1, null, null, null, '', '', null, null);
    check('survey budget: spent, a narrowed miss is "not known", never "free"', $r === ['unknown' => true, 'record' => null]);
    check('survey budget: ...with no read at all, the narrowed one included',
        \REDCap::$getDataCalls === []);
    $m = newModule([], $foldDict, $f5Data, 149);
    $m->rateBuckets['149|' . $fullSlot] = \INSPIRE\UniversalValidator\UniversalValidator::THROTTLE_SURVEY_FULL_READS;
    \REDCap::$getDataCalls = [];
    $r = $m->redcap_module_ajax('unique-check', ['field' => 'tok', 'values' => ['tok' => 'TK-1']],
        149, '2', 'if', 351, 1, null, null, null, '', '', null, null);
    check('survey budget: spent, a saved value is "not known" too, with no filtered read',
        $r === ['unknown' => true, 'record' => null] && \REDCap::$getDataCalls === []);
    // A Data Access Group rule narrows too since its group is read on its own
    // (UNQ-1): a narrowed hit needs no full read, and with the budget spent
    // hit and miss alike are "not known".
    $dagDict = $foldDict;
    $dagDict['tok']['field_annotation'] = '@UVUNIQUE={"surveys":true,"scope":"dag"}';
    $m = newModule([], $dagDict, $f5Data, 149);
    $r = $m->redcap_module_ajax('unique-check', ['field' => 'tok', 'values' => ['tok' => 'TK-1']],
        149, '2', 'if', 351, 1, null, null, null, '', '', null, null);
    check('survey budget: a group rule\'s narrowed hit is answered', $r === ['used' => true, 'record' => null]);
    $m = newModule([], $dagDict, $f5Data, 149);
    $m->rateBuckets['149|' . $fullSlot] = \INSPIRE\UniversalValidator\UniversalValidator::THROTTLE_SURVEY_FULL_READS;
    $r = $m->redcap_module_ajax('unique-check', ['field' => 'tok', 'values' => ['tok' => 'TK-404']],
        149, '2', 'if', 351, 1, null, null, null, '', '', null, null);
    check('survey budget: a group rule\'s miss is budgeted as well', $r === ['unknown' => true, 'record' => null]);
    \REDCap::$exactFilter = false;
    // A read that returns no data set settles nothing: live it is "not known",
    // never "free", and after saving it is a rule problem, never a finding.
    $m = newModule([], $f4Dict, ['1' => [351 => ['record_id' => '1', 'pid_f' => "A'B"]]], 149);
    \REDCap::$wholeReadFails = true;
    $r = $m->redcap_module_ajax('unique-check', ['field' => 'pid_f', 'values' => ['pid_f' => "A'B"]],
        149, '2', 'if', 351, 1, null, null, null, '', '', 'staff1', null);
    \REDCap::$wholeReadFails = false;
    check('unique: a failed read answers "not known", not "free"',
        ($r['unknown'] ?? null) === true && !isset($r['used']) && is_string($r['why'] ?? null));

    $m = newModule([], $f4Dict, [
        '1' => [351 => ['record_id' => '1', 'pid_f' => 'UNIQ-1']],
        '2' => [351 => ['record_id' => '2', 'pid_f' => 'UNIQ-1']],
    ], 149);
    \REDCap::$wholeReadFails = true;
    $m->redcap_save_record(149, '2', 'if', 351, null, null, null, 1);
    \REDCap::$wholeReadFails = false;
    $dupLogged = false; $notRead = false;
    foreach ($m->logCalls as $c) {
        if ($c[0] === 'invalid-id-saved' && ($c[1]['field'] ?? null) === 'pid_f') $dupLogged = true;
        if ($c[0] === 'uvalidate-unconfigurable' && strpos((string) ($c[1]['why'] ?? ''), 'could not be read') !== false) $notRead = true;
    }
    check('unique audit: a failed read is no duplicate finding', !$dupLogged);
    check('unique audit: ...it is logged as not checked', $notRead);

    // F6: THE COUNTER'S STORAGE IS NOT REACHABLE. Two shapes, both of which
    // shipped as a silent pass. The first is the one that mattered: with the
    // table behind the durable scan's opt-in flag, this was not an edge case,
    // it was every default installation.
    //
    // The tier fails CLOSED (FRM-5): it failed open, so where the table could
    // not be created an unauthenticated caller had no project limit at all.
    // A refusal here is of the live lookup, never of a survey response. And
    // the failure is RECORDED: an operator cannot notice an absence, and an
    // absence was the only evidence the module produced for a whole release.
    $bucketNow = (int) floor(time() / 60);

    $m = newModule([], $f5Dict, $f5Data, 149);
    $m->queryThrows = true;
    // The throttle lets the caller through. The read budget is kept in the
    // same table and fails closed, so the answer is "not known": no read is
    // made for an unauthenticated caller that nothing counts.
    $r = $m->redcap_module_ajax('unique-check', ['field' => 'tok', 'values' => ['tok' => 'TK-1']],
        149, '2', 'if', 351, 1, null, null, null, '', '', null, null);
    check('FRM-5: a missing counter table refuses the unauthenticated caller (got ' . json_encode($r) . ')',
        !isset($r['used']) && isset($r['error']) && $r['error'] === 'too many checks — slow down');
    // ...and only that caller: a signed-in one has a session to be counted by
    $rs = $m->redcap_module_ajax('unique-check', ['field' => 'tok', 'values' => ['tok' => 'TK-1']],
        149, '2', 'if', 351, 1, null, null, null, '', '', 'alice', null);
    check('FRM-5: a signed-in caller is still answered without the table (got ' . json_encode($rs) . ')',
        isset($rs['used']));
    $warn = array_values(array_filter($m->logCalls, function ($l) {
        return $l[0] === 'uv-throttle-storage-unavailable';
    }));
    check('F6: but it is recorded, so the control cannot be inert in silence',
        count($warn) === 1);
    check('F6: and the record names the project',
        isset($warn[0][1]['project_id']) && (int) $warn[0][1]['project_id'] === 149);
    check('F6: and the exception class, which a message cannot be trusted to carry safely',
        isset($warn[0][1]['class']) && $warn[0][1]['class'] === 'RuntimeException');
    // DbError rebuilds a recognised shape from structural captures only, so the
    // table is named and the statement and its parameters are not.
    check('F6: and a redacted detail that still names the table',
        isset($warn[0][1]['detail']) && strpos($warn[0][1]['detail'], 'uv_rate_bucket') !== false);

    // ONCE PER PROJECT PER WINDOW, not once per request. The endpoint is
    // unauthenticated, so a log row per request would trade a throttle for a
    // flood of the log an operator would use to notice the flood.
    for ($i = 0; $i < 20; $i++) {
        $m->redcap_module_ajax('unique-check', ['field' => 'tok', 'values' => ['tok' => 'TK-' . $i]],
            149, '2', 'if', 351, 1, null, null, null, '', '', null, null);
    }
    check('F6: 21 failing checks in one window produce one log row, not 21',
        count(array_filter($m->logCalls, function ($l) {
            return $l[0] === 'uv-throttle-storage-unavailable';
        })) === 1);
    check('F6: and the window marker is stored so the next window speaks again',
        (string) $m->systemSettings['uv_throttle_down_149'] === (string) $bucketNow);
    $m->systemSettings['uv_throttle_down_149'] = (string) ($bucketNow - 1);   // pretend a window passed
    $m->redcap_module_ajax('unique-check', ['field' => 'tok', 'values' => ['tok' => 'TK-X']],
        149, '2', 'if', 351, 1, null, null, null, '', '', null, null);
    check('F6: a new window says so again',
        count(array_filter($m->logCalls, function ($l) {
            return $l[0] === 'uv-throttle-storage-unavailable';
        })) === 2);

    // THE SECOND SHAPE: the table is there, nothing throws, and the count comes
    // back unreadable. "I do not know" used to be read as 0, which is silently
    // the most permissive answer available - no throttle, and no pruning. It is
    // now treated as the storage failure it is.
    $m = newModule([], $f5Dict, $f5Data, 149);
    $m->lastInsertIdUnreadable = true;
    $r = $m->redcap_module_ajax('unique-check', ['field' => 'tok', 'values' => ['tok' => 'TK-1']],
        149, '2', 'if', 351, 1, null, null, null, '', '', null, null);
    check('F6: an unreadable count is not read as "under the cap"',
        count(array_filter($m->logCalls, function ($l) {
            return $l[0] === 'uv-throttle-storage-unavailable';
        })) === 1);
    check('FRM-5: and the unauthenticated caller is refused, not answered', !isset($r['used']) && isset($r['error']));
    // the control: the same request with a counter that works is answered
    $m = newModule([], $f5Dict, $f5Data, 149);
    $r = $m->redcap_module_ajax('unique-check', ['field' => 'tok', 'values' => ['tok' => 'TK-1']],
        149, '2', 'if', 351, 1, null, null, null, '', '', null, null);
    check('FRM-5 (control): with the counter kept, the unauthenticated caller is answered', isset($r['used']));

    // THE PER-ADDRESS TIER FAILS THE SAME WAY (FRM-5). It failed open on its
    // own: where only its write failed, one machine was free to spend the
    // budget every respondent of the project shares.
    $_SERVER['REMOTE_ADDR'] = '203.0.113.9';
    $m = newModule([], $f5Dict, $f5Data, 149);
    $m->addressTierThrows = true;
    $r = $m->redcap_module_ajax('unique-check', ['field' => 'tok', 'values' => ['tok' => 'TK-1']],
        149, '2', 'if', 351, 1, null, null, null, '', '', null, null);
    check('FRM-5: an address count that cannot be kept refuses the unauthenticated caller (got ' . json_encode($r) . ')',
        !isset($r['used']) && ($r['error'] ?? null) === 'too many checks — slow down');
    check('FRM-5: ...without charging the project\'s counter', $m->rateBuckets === []);
    $warn = array_values(array_filter($m->logCalls, function ($l) { return $l[0] === 'uv-throttle-storage-unavailable'; }));
    check('FRM-5: ...and it is recorded, once, with no address in the row',
        count($warn) === 1 && (int) $warn[0][1]['project_id'] === 149 && strpos(json_encode($m->logCalls), '203.0.113') === false);
    $rs = $m->redcap_module_ajax('unique-check', ['field' => 'tok', 'values' => ['tok' => 'TK-1']],
        149, '2', 'if', 351, 1, null, null, null, '', '', 'alice', null);
    check('FRM-5: a signed-in caller is answered all the same (got ' . json_encode($rs) . ')', isset($rs['used']));
    // the control: with the address count kept, the same caller is answered
    $m = newModule([], $f5Dict, $f5Data, 149);
    $r = $m->redcap_module_ajax('unique-check', ['field' => 'tok', 'values' => ['tok' => 'TK-1']],
        149, '2', 'if', 351, 1, null, null, null, '', '', null, null);
    check('FRM-5 (control): with the address count kept, the unauthenticated caller is answered', isset($r['used']));
    unset($_SERVER['REMOTE_ADDR']);

    // THE INSTALLER IS WHAT MAKES THE TIER REACHABLE AT ALL. Its own assertions
    // live in hosting_php.php; this one only fixes the seam, so that moving the
    // DDL back behind the scan's flag fails a test in the file that owns the
    // throttle.
    $inst = newModule([], $f5Dict, $f5Data, 149);
    $inst->rateStatements = [];
    $inst->systemSettings['scan-system-enable-durable'] = '0';       // the default, and the point
    $inst->redcap_module_system_enable('1.9.10');
    $made = array_values(array_filter($inst->rateStatements, function ($q) {
        return stripos($q, 'CREATE TABLE') !== false && strpos($q, 'uv_rate_bucket') !== false;
    }));
    check('F6: enabling the module creates the throttle counter with the scan flag OFF',
        count($made) === 1);
    // The lookup index's five tables are not the scan's either: the live
    // lookups they serve run on every installation (Scan\LookupIndex).
    check('F6: and creates no scan table, so the scan stays opt-in',
        count(array_filter($inst->rateStatements, function ($q) {
            return stripos($q, 'CREATE TABLE') !== false && strpos($q, 'uv_rate_bucket') === false
                && !preg_match('/uv_lookup_(key|field|sync|record|def) |uv_counter(_def|_entry|_unit|_group)? /', $q);
        })) === 0);
    check('F6: and it is IF NOT EXISTS, so every save and enable is a no-op after the first',
        stripos($made[0], 'IF NOT EXISTS') !== false);
    // The keyed-hash secret is made at enable and upgrade, outside any
    // request's transaction (hmacKey()).
    $madeKey = function ($m) {
        $k = isset($m->systemSettings['log-hmac-key']) ? $m->systemSettings['log-hmac-key'] : null;
        return is_string($k) && strlen($k) === 64 && ctype_xdigit($k);
    };
    check('hmacKey: enabling the module makes the keyed-hash secret', $madeKey($inst));
    $up = newModule([], $f5Dict, $f5Data, 149);
    $up->rateStatements = [];
    $up->systemSettings['scan-system-enable-durable'] = '0';
    $hadKey = isset($up->systemSettings['log-hmac-key']);
    $up->redcap_module_system_change_version('2.5.0', '2.4.0');
    check('hmacKey: upgrading the module makes it too', !$hadKey && $madeKey($up));
    $kept = $up->systemSettings['log-hmac-key'];
    $up->redcap_module_system_change_version('2.5.1', '2.5.0');
    check('hmacKey: and a later upgrade keeps the one made', $up->systemSettings['log-hmac-key'] === $kept);

    // F7: A ROTATED SESSION IS NOT A FRESH BUDGET.
    //
    // The two tiers used to be alternatives - tier 1 returned as soon as it
    // passed, so tier 2 ran only for a caller carrying no session at all. That
    // made the throttle keyed on something the caller chooses: drop the cookie
    // between requests and every request starts a new 30-request budget, while
    // the per-project cap is never consulted. These checks need a REAL session,
    // because the defect lives in the branch CLI never took, which is exactly
    // why 289 green checks could not see it.
    @session_start();
    if (session_status() === PHP_SESSION_ACTIVE) {
        $slotOf = function ($sessioned) {
            return ((int) floor(time() / 60)) * \INSPIRE\UniversalValidator\UniversalValidator::RATE_TIERS + ($sessioned ? 1 : 0);
        };
        $call = function ($m, $tok) {
            return $m->redcap_module_ajax('unique-check', ['field' => 'tok', 'values' => ['tok' => $tok]],
                149, '2', 'if', 351, 1, null, null, null, '', '', null, null);
        };

        $m = newModule([], $f5Dict, $f5Data, 149);
        $_SESSION = [];
        $r = $call($m, 'TK-1');   // saved: no confirming read in the counts
        check('F7: a caller WITH a session is still answered', isset($r['used']));
        check('F7: and tier 1 counted it', count($_SESSION['uvalidate_unique_hits']) === 1);
        check('F7: and tier 2 counted it too, which it never used to',
            ($m->rateBuckets['149|' . $slotOf(false)] ?? 0) === 1);
        // UNQ-8: a session made for this request has no history, and making
        // one costs nothing, so its checks count in the sessionless bucket.
        check('F7: a fresh session is charged to the SESSIONLESS bucket',
            isset($m->rateBuckets['149|' . $slotOf(false)])
            && !isset($m->rateBuckets['149|' . $slotOf(true)]));
        check('F7: and the session remembers when it started checking',
            isset($_SESSION['uvalidate_unique_since']) && $_SESSION['uvalidate_unique_since'] <= time());
        // A session whose first check is a minute old or more is a respondent
        // who stayed: the sessioned bucket.
        $m = newModule([], $f5Dict, $f5Data, 149);
        $_SESSION = ['uvalidate_unique_since' => time()
            - \INSPIRE\UniversalValidator\UniversalValidator::SESSION_HISTORY];
        $call($m, 'TK-1');
        check('F7: a session with a minute of history is charged to the SESSIONED bucket',
            isset($m->rateBuckets['149|' . $slotOf(true)])
            && !isset($m->rateBuckets['149|' . $slotOf(false)]));
        $m = newModule([], $f5Dict, $f5Data, 149);
        $_SESSION = ['uvalidate_unique_since' => time()
            - \INSPIRE\UniversalValidator\UniversalValidator::SESSION_HISTORY + 5];
        $call($m, 'TK-1');
        check('F7: ...and one with less history is not',
            isset($m->rateBuckets['149|' . $slotOf(false)])
            && !isset($m->rateBuckets['149|' . $slotOf(true)]));
        $m = newModule([], $f5Dict, $f5Data, 149);
        $_SESSION = ['uvalidate_unique_since' => time() + 3600];
        $call($m, 'TK-1');
        check('F7: a start time in the future is no history',
            isset($m->rateBuckets['149|' . $slotOf(false)]) && $_SESSION['uvalidate_unique_since'] <= time());

        // THE EVASION. Discarding the session is free and resets tier 1
        // completely; the project counter is the thing that must not move back,
        // and it is the sessionless one (UNQ-8: 6,000 a minute before).
        $m = newModule([], $f5Dict, $f5Data, 149);
        for ($i = 0; $i < 6; $i++) { $_SESSION = []; $call($m, 'S-r' . $i); }
        check('F7: rotating the session resets tier 1',
            count($_SESSION['uvalidate_unique_hits']) === 1);
        check('F7: but the sessionless budget keeps counting through the rotation',
            (int) $m->rateBuckets['149|' . $slotOf(false)] === 6
            && !isset($m->rateBuckets['149|' . $slotOf(true)]));

        // And the cap is real: spend it, then present a brand-new session.
        $m = newModule([], $f5Dict, $f5Data, 149);
        $m->rateBuckets['149|' . $slotOf(false)] =
            \INSPIRE\UniversalValidator\UniversalValidator::THROTTLE_PROJECT_ANON;
        $_SESSION = [];
        $r = $call($m, 'S-over');
        check('F7: a fresh session does not buy a spent 600 budget',
            isset($r['error']) && strpos($r['error'], 'too many') !== false);
        $m = newModule([], $f5Dict, $f5Data, 149);
        $m->rateBuckets['149|' . $slotOf(true)] =
            \INSPIRE\UniversalValidator\UniversalValidator::THROTTLE_PROJECT_SESSIONED;
        $_SESSION = ['uvalidate_unique_since' => time() - 120];
        $r = $call($m, 'S-over');
        check('F7: nor does a session with history buy a spent sessioned budget',
            isset($r['error']) && strpos($r['error'], 'too many') !== false);

        // THE TWO POPULATIONS DO NOT CHARGE EACH OTHER. A sessionless flood
        // must not be able to throttle respondents who stayed, and a busy
        // survey must not spend the sessionless budget.
        $m = newModule([], $f5Dict, $f5Data, 149);
        $m->rateBuckets['149|' . $slotOf(false)] =
            \INSPIRE\UniversalValidator\UniversalValidator::THROTTLE_PROJECT_ANON;
        $_SESSION = ['uvalidate_unique_since' => time() - 120];
        $r = $call($m, 'S-sep');
        check('F7: a spent SESSIONLESS budget does not throttle a respondent with history',
            isset($r['used']));
        check('F7: and the sessioned cap is the higher of the two, deliberately',
            \INSPIRE\UniversalValidator\UniversalValidator::THROTTLE_PROJECT_SESSIONED
            > \INSPIRE\UniversalValidator\UniversalValidator::THROTTLE_PROJECT_ANON);

        // Tier 1 still refuses on its own, and refuses BEFORE spending a
        // statement on the project counter.
        $m = newModule([], $f5Dict, $f5Data, 149);
        $_SESSION['uvalidate_unique_hits'] = array_fill(0, 30, time());
        $m->rateStatements = [];
        $r = $call($m, 'S-t1');
        check('F7: tier 1 still refuses a single session that floods',
            isset($r['error']) && strpos($r['error'], 'too many') !== false);
        check('F7: and does it without touching shared storage',
            count(array_filter($m->rateStatements, function ($q) {
                return strpos($q, 'uv_rate_bucket') !== false;
            })) === 0);

        // Leave no session behind: every check after this one assumes CLI has
        // none, and a leaked session would silently move them onto tier 1.
        $_SESSION = [];
        session_write_close();
        check('F7: the test leaves no session behind for the checks after it',
            session_status() !== PHP_SESSION_ACTIVE);
    } else {
        check('F7: SKIPPED - this build cannot start a session in CLI', true);
    }

    // UNQ-5: a survey respondent is answered only about a field of the survey
    // being taken. The public screening link must not test enrolment tokens.
    $u5Dict = [
        'record_id' => ['field_type' => 'text', 'field_annotation' => '', 'form_name' => 'screen'],
        'screen_code' => ['field_type' => 'text', 'form_name' => 'screen', 'identifier' => '',
                          'field_annotation' => '@UVUNIQUE={"surveys":true}'],
        'enrol_token' => ['field_type' => 'text', 'form_name' => 'enrol', 'identifier' => '',
                          'field_annotation' => '@UVUNIQUE={"surveys":true}'],
    ];
    $u5Data = ['1' => [351 => ['record_id' => '1', 'screen_code' => 'SC-1', 'enrol_token' => 'EN-1']]];
    $u5 = function ($field, $value, $instrument) use ($u5Dict, $u5Data) {
        $m = newModule([], $u5Dict, $u5Data, 149);
        return $m->redcap_module_ajax('unique-check', ['field' => $field, 'values' => [$field => $value]],
            149, '2', $instrument, 351, 1, 'HASH', null, null, '', '', null, null);
    };
    $r = $u5('enrol_token', 'EN-1', 'screen');
    check('UNQ-5: a screening respondent is not answered about the enrolment token',
        isset($r['error']) && $r['error'] === 'not enabled on surveys' && !isset($r['used']));
    $r = $u5('screen_code', 'SC-1', 'screen');
    check('UNQ-5: the same respondent is answered about a field of their own survey',
        isset($r['used']) && $r['used'] === true && $r['record'] === null);
    $r = $u5('enrol_token', 'EN-1', 'enrol');
    check('UNQ-5: an enrolment respondent is answered about the token', isset($r['used']) && $r['used'] === true);
    // UNQ-9: a field with no rule, a field that does not exist and a field with
    // a rule a respondent may not ask about get one wording, so the survey link
    // does not list the project's unique rules.
    $words = [];
    foreach (['record_id', 'no_such_field', 'Bad-Name', 'enrol_token'] as $f) $words[$f] = $u5($f, 'X-1', 'screen');
    check('UNQ-9: every refusal of a respondent reads the same (got ' . json_encode($words) . ')',
        count(array_unique(array_map('json_encode', $words))) === 1 && $words['record_id'] === ['error' => 'not enabled on surveys']);
    // UNQ-10: the read filter inlines only values of a safe charset; "$" without
    // D let a value ending in a line break through.
    $cf = new \ReflectionMethod(get_class(newModule([], $u5Dict, $u5Data, 149)), 'collisionFilterLogic');
    $cf->setAccessible(true);
    check('UNQ-10: a value ending in a line break is never inlined into the read filter',
        $cf->invoke(null, ['screen_code'], ['screen_code' => "SC-1\n"]) === null
        && $cf->invoke(null, ['screen_code'], ['screen_code' => 'SC-1']) === "[screen_code] = 'SC-1'");
    $r = $u5('enrol_token', 'EN-1', null);
    check('UNQ-5: a caller with no instrument is answered about nothing',
        isset($r['error']) && !isset($r['used']));

    // dialog channel refuses the same combination at save time
    $m = newModule([], $idDict, [], 149);
    $msg = $m->validateSettings(modeFlat([
        ['rule-type' => 'unique', 'fields' => ['nat_id'], 'unique-surveys' => '1', 'block-save' => 'off'],
    ]));
    check('save gate: survey opt-in on an Identifier rejected',
        is_string($msg) && strpos($msg, 'Identifier') !== false);
    $msg = $m->validateSettings(modeFlat([
        ['rule-type' => 'unique', 'fields' => ['token'], 'unique-surveys' => '1', 'block-save' => 'off'],
    ]));
    check('save gate: survey opt-in on a non-Identifier passes', $msg === null);
    $msg = $m->validateSettings(modeFlat([
        ['rule-type' => 'unique', 'fields' => ['nat_id'], 'block-save' => 'hard'],
    ]));
    check('save gate: Identifier unique WITHOUT surveys passes', $msg === null);

    // The identifier map must reach settingRowToRule from the CALLER's explicit
    // pid. Resolving it inside the method would fall back to getProjectId(),
    // which is null on import/API contexts (SEC-002) — the dictionary would come
    // back empty and the guard would silently pass. Model that context here:
    // getProjectId() returns null, so a guard that relied on it fails open.
    $m = newModule([], $idDict, $idData, null); // getProjectId() === null
    $m->subSettings = [[
        'rule-type' => 'unique', 'fields' => ['nat_id'], 'fields-csv' => '', 'when' => '',
        'assert' => '', 'message' => '', 'unique-with' => '', 'unique-scope' => '',
        'unique-surveys' => '1', 'algorithm' => 'iso7064_mod37_36', 'source' => '',
        'suggest-fix' => '', 'pattern' => '', 'strip' => '', 'keep-chars' => '',
        'id-lengths' => '', 'id-min-len' => '', 'id-max-len' => '',
        'expected-count' => '', 'block-save' => 'off',
    ]];
    ob_start();
    $m->redcap_data_entry_form_top(149, '2', 'if', 351, null, 1); // hook pid IS known
    $html = ob_get_clean();
    check('dialog rule: Identifier guard holds when getProjectId() is null (SEC-002)',
        strpos($html, 'cannot be enabled on a field REDCap marks as an Identifier') !== false);

    // ---- JSMO transport is found through __call() (live-found regression) -----
    // The framework proxies these methods via __call(); method_exists() is FALSE
    // for them, which silently skipped the whole JSMO block on a real REDCap and
    // left @UVUNIQUE inert (found on pid 149, v1.4.0). is_callable() honours
    // __call(), so the transport must be found in BOTH shapes.
    $jm = new \ProxyJsmoModule();
    $jm->subSettings = [];
    $jm->projectSettings = ['log-values' => ''];
    $jm->projectIdReturn = 149;
    \REDCap::$dictionary = $uqDict;
    \REDCap::$data = $uqData;
    \REDCap::$dataThrows = false;
    ob_start();
    $jm->redcap_data_entry_form_top(149, '3', 'uf', 351, null, 1);
    $html = ob_get_clean();
    $cfg = null;
    if (preg_match('#application/json" id="inspire-validator-config">(.*?)</script>#s', $html, $mm)) {
        $cfg = json_decode($mm[1], true);
    }
    check('JSMO found via __call(): jsmoName reaches the client',
        $cfg && isset($cfg['jsmoName']) && $cfg['jsmoName'] === 'ExternalModules.PROXY.UniversalValidator');
    check('JSMO found via __call(): the bootstrap is emitted',
        strpos($html, '/* proxied jsmo */') !== false);
    check('JSMO found via __call(): both framework methods were actually called',
        in_array('initializeJavascriptModuleObject', $jm->jsmoCalls, true)
        && in_array('getJavascriptModuleObjectName', $jm->jsmoCalls, true));
    check('JSMO found via __call(): no "no transport" log written',
        count(logsOf($jm, 'uvalidate-no-unique-transport')) === 0);

    // No transport at all -> LOGGED, never silent; the page still renders and
    // the other modes keep working.
    $nj = new \NoJsmoModule();
    $nj->subSettings = [];
    $nj->projectSettings = ['log-values' => ''];
    $nj->projectIdReturn = 149;
    ob_start();
    $nj->redcap_data_entry_form_top(149, '3', 'uf', 351, null, 1);
    $html = ob_get_clean();
    $cfg = null;
    if (preg_match('#application/json" id="inspire-validator-config">(.*?)</script>#s', $html, $mm)) {
        $cfg = json_decode($mm[1], true);
    }
    $ntLogs = logsOf($nj, 'uvalidate-no-unique-transport');
    check('no JSMO: the absence is logged, not swallowed', count($ntLogs) === 1);
    check('no JSMO: the log says why and what it means',
        $ntLogs && strpos($ntLogs[0][1]['why'], 'threw') !== false
        && strpos($ntLogs[0][1]['effect'], 'inert') !== false);
    check('no JSMO: jsmoName absent, so the client fails open', $cfg && !isset($cfg['jsmoName']));
    check('no JSMO: the rest of the config still ships', $cfg && !empty($cfg['rules']));

    // ---- @UVUNIQUE "also": the value is looked for in other fields too ----
    // A registration form with a scanned and a typed participant ID, a legacy
    // ID on another form, a composite pair, and a pair of number fields.
    $alDict = [
        'record_id' => ['field_type' => 'text', 'field_annotation' => '', 'form_name' => 'reg'],
        'scan_id'   => ['field_type' => 'text', 'form_name' => 'reg', 'field_annotation' => '@UVUNIQUE={"also":["typed_id"]}'],
        'typed_id'  => ['field_type' => 'text', 'form_name' => 'reg', 'field_annotation' => '@UVUNIQUE={"also":["scan_id","legacy_id"]}'],
        'legacy_id' => ['field_type' => 'text', 'form_name' => 'legacy', 'field_annotation' => ''],
        'site'      => ['field_type' => 'dropdown', 'field_annotation' => '', 'form_name' => 'reg',
                        'select_choices_or_calculations' => '1, North | 2, South'],
        'spec'      => ['field_type' => 'text', 'form_name' => 'reg', 'field_annotation' => '@UVUNIQUE={"with":["site"],"also":["spec_b"]}'],
        'spec_b'    => ['field_type' => 'text', 'form_name' => 'reg', 'field_annotation' => ''],
        'num_a'     => ['field_type' => 'text', 'form_name' => 'reg', 'field_annotation' => '@UVUNIQUE={"also":["num_b"]}',
                        'text_validation_type_or_show_slider_number' => 'integer'],
        'num_b'     => ['field_type' => 'text', 'form_name' => 'reg', 'field_annotation' => '',
                        'text_validation_type_or_show_slider_number' => 'integer'],
        'cs_a'      => ['field_type' => 'text', 'form_name' => 'reg', 'field_annotation' => '@UVUNIQUE={"also":["cs_b"],"caseSensitive":true}'],
        'cs_b'      => ['field_type' => 'text', 'form_name' => 'reg', 'field_annotation' => ''],
        'surv_a'    => ['field_type' => 'text', 'form_name' => 'reg', 'field_annotation' => '@UVUNIQUE={"also":["surv_b"],"surveys":true}'],
        'surv_b'    => ['field_type' => 'text', 'form_name' => 'reg', 'field_annotation' => ''],
        // refused configurations
        'bad_self'  => ['field_type' => 'text', 'form_name' => 'reg', 'field_annotation' => '@UVUNIQUE={"also":["bad_self"]}'],
        'bad_none'  => ['field_type' => 'text', 'form_name' => 'reg', 'field_annotation' => '@UVUNIQUE={"also":["no_such"]}'],
        'bad_cb'    => ['field_type' => 'text', 'form_name' => 'reg', 'field_annotation' => '@UVUNIQUE={"also":["cbx"]}'],
        'cbx'       => ['field_type' => 'checkbox', 'form_name' => 'reg', 'field_annotation' => '',
                        'select_choices_or_calculations' => '1, A | 2, B'],
        'bad_num'   => ['field_type' => 'text', 'form_name' => 'reg', 'field_annotation' => '@UVUNIQUE={"also":["num_b"]}'],
        'bad_date'  => ['field_type' => 'text', 'form_name' => 'reg', 'field_annotation' => '@UVUNIQUE={"also":["cs_b"]}',
                        'text_validation_type_or_show_slider_number' => 'date_dmy'],
        'bad_ident' => ['field_type' => 'text', 'form_name' => 'reg', 'field_annotation' => '@UVUNIQUE={"also":["nat_b"],"surveys":true}'],
        'nat_b'     => ['field_type' => 'text', 'form_name' => 'reg', 'field_annotation' => '', 'identifier' => 'y'],
        'plain_t'   => ['field_type' => 'text', 'form_name' => 'reg', 'field_annotation' => ''],
    ];
    $alData = [
        '1' => [351 => ['record_id' => '1', 'scan_id' => 'P-001', 'typed_id' => '', 'legacy_id' => 'L-9', 'site' => '1',
                        'spec' => '', 'spec_b' => 'S-1', 'num_b' => '007', 'cs_b' => 'Ab-1', 'surv_b' => 'T-5',
                        'redcap_data_access_group' => 'north']],
        '2' => [351 => ['record_id' => '2', 'scan_id' => '', 'typed_id' => 'P-002', 'legacy_id' => '', 'site' => '2',
                        'spec' => '', 'spec_b' => 'S-2', 'redcap_data_access_group' => 'south']],
        // one record holding the same ID in both fields: never its own duplicate
        '3' => [351 => ['record_id' => '3', 'scan_id' => 'P-010', 'typed_id' => 'P-010', 'legacy_id' => '',
                        'redcap_data_access_group' => 'north']],
    ];
    function alCall($m, $field, $value, $record = '9', $survey = null, $user = 'staff1', $gid = null, array $more = []) {
        \REDCap::$groupOf = $gid;
        return $m->redcap_module_ajax('unique-check', ['field' => $field, 'values' => [$field => $value] + $more], 149, $record,
            'reg', 351, 1, $survey, null, null, 'DataEntry/index.php', '', $user, $gid);
    }
    $m = newModule([], $alDict, $alData, 149);
    $r = alCall($m, 'typed_id', 'P-001');
    check('also: a typed ID that was scanned in another record is used, and staff see where',
        $r === ['used' => true, 'record' => '1', 'field' => 'scan_id']);
    $r = alCall($m, 'typed_id', ' p-001 ');
    check('also: trimmed and letter case ignored, as in the field itself', $r['used'] === true && $r['field'] === 'scan_id');
    $r = alCall($m, 'typed_id', 'L-9');
    check('also: a second "also" field on another form is searched', $r === ['used' => true, 'record' => '1', 'field' => 'legacy_id']);
    $r = alCall($m, 'typed_id', 'P-002');
    check('also: a hit in the field itself names no field', $r === ['used' => true, 'record' => '2']);
    $r = alCall($m, 'scan_id', 'P-002');
    check('also: the other direction needs, and has, its own tag', $r === ['used' => true, 'record' => '2', 'field' => 'typed_id']);
    $r = alCall($m, 'scan_id', 'L-9');
    check('also: a field that is not in "also" is not searched', $r['used'] === false);
    $r = alCall($m, 'typed_id', 'P-010', '3');
    check('also: the record being checked is left out, its other field included', $r['used'] === false);
    $r = alCall($m, 'typed_id', 'P-001', '1');
    check('also: a value is never a duplicate of its own record', $r['used'] === false);
    $r = alCall($m, 'typed_id', 'P-010', '9');
    check('also: another record holding the value in both fields is one hit', $r['used'] === true && $r['record'] === '3');
    $r = alCall($m, 'typed_id', 'FRESH');
    check('also: a value in no searched field is free', $r === ['used' => false, 'record' => null]);
    $r = alCall($m, 'spec', 'S-1', '9', null, 'staff1', null, ['site' => '1']);
    check('also: the composite must match in the entry the value was found in', $r['used'] === true && $r['field'] === 'spec_b');
    $r = alCall($m, 'spec', 'S-1', '9', null, 'staff1', null, ['site' => '2']);
    check('also: same value, other composite -> free', $r['used'] === false);
    $r = alCall($m, 'num_a', '7');
    check('also: numbers compare by value in both fields', $r['used'] === true && $r['field'] === 'num_b');
    $r = alCall($m, 'cs_a', 'ab-1');
    check('also: caseSensitive keeps letter case in the "also" field too', $r['used'] === false);
    check('also: caseSensitive exact spelling is used', alCall($m, 'cs_a', 'Ab-1')['used'] === true);
    // surveys: the answer is a bare yes/no, never a record or a field name
    $r = alCall($m, 'surv_a', 'T-5', '9', 'shash', null);
    check('also: a survey answer names neither the record nor the field', $r === ['used' => true, 'record' => null]);
    // DAG: a record outside the user's group stays unnamed, and so does the
    // field it holds the value in
    \REDCap::$groupNames = [7 => 'south'];
    $r = alCall($m, 'typed_id', 'P-001', '9', null, 'staff1', 7);
    check('also: DAG masking hides the record id and the field', $r === ['used' => true, 'record' => null]);
    \REDCap::$groupNames = [7 => 'north'];
    $r = alCall($m, 'typed_id', 'P-001', '9', null, 'staff1', 7);
    check('also: a record inside the user\'s group is named with its field', $r === ['used' => true, 'record' => '1', 'field' => 'scan_id']);
    \REDCap::$groupNames = [];
    // rights: a user who may not open the "also" field's form gets no answer
    \REDCap::$formsWithheld = ['staff1' => ['legacy']];
    $r = alCall($m, 'typed_id', 'L-9');
    check('also: no answer about a field on a form the user cannot open', isset($r['error']) && !isset($r['used']));
    check('also: a rule whose "also" forms the user may open still answers', alCall($m, 'scan_id', 'P-002')['used'] === true);
    \REDCap::$formsWithheld = [];
    // the narrowed read ORs the searched fields; a hit settles it without a full read
    \REDCap::$exactFilter = true;
    \REDCap::$filterLogics = [];
    \REDCap::$getDataCalls = [];
    $r = alCall($m, 'typed_id', 'P-001');
    check('also: narrowed read finds the hit', $r['used'] === true && $r['field'] === 'scan_id');
    check('also: the narrowed filter ORs the field and its "also" fields',
        count(\REDCap::$filterLogics) === 1
        && \REDCap::$filterLogics[0] === "(lower([typed_id]) = 'p-001' or lower([scan_id]) = 'p-001' or lower([legacy_id]) = 'p-001')");
    check('also: no full read after a narrowed hit', count(\REDCap::$getDataCalls) === 1);
    $r = alCall($m, 'spec', 'S-1', '9', null, 'staff1', null, ['site' => '1']);
    check('also: the composite clause is ANDed with the OR group',
        $r['used'] === true && end(\REDCap::$filterLogics) === "(lower([spec]) = 's-1' or lower([spec_b]) = 's-1') and [site] = '1'");
    $r = alCall($m, 'num_a', '7');
    check('also: a number field narrows by value in each field',
        $r['used'] === true && end(\REDCap::$filterLogics) === '([num_a] = 7 or [num_b] = 7)');
    \REDCap::$getDataCalls = [];
    $r = alCall($m, 'typed_id', 'FRESH');
    check('also: a narrowed miss is confirmed by a full read', $r['used'] === false && count(\REDCap::$getDataCalls) === 2
        && !isset(\REDCap::$getDataCalls[1]['filterLogic']));
    check('also: the full read asks for the field and its "also" fields',
        \REDCap::$getDataCalls[1]['fields'] === ['typed_id', 'scan_id', 'legacy_id']);
    \REDCap::$exactFilter = false;

    // the page never learns which fields are searched
    $p = pageCfg($m, 'entry', '9', 'reg');
    $tr = ruleFor($p, 'typed_id');
    check('also: the page config carries the rule without its "also" list', $tr !== null && !isset($tr['uniqueAlso'])
        && strpos($p['raw'], 'legacy_id') === false);
    // refused configurations surface as configuration errors
    $why = function ($field) use ($p) { $r = ruleFor($p, $field); return ($r && isset($r['configError'])) ? $r['configError'] : ''; };
    check('also: naming the field itself is refused', strpos($why('bad_self'), 'must not name the unique field itself') !== false);
    check('also: a field not in the project is refused', strpos($why('bad_none'), '"also" field "no_such" is not in this project') !== false);
    check('also: a checkbox is refused', strpos($why('bad_cb'), 'is a checkbox field') !== false);
    check('also: text searched in a number field is refused',
        strpos($why('bad_num'), '"bad_num" holds text and "also" field "num_b" holds numbers with a decimal point') !== false);
    check('also: a date searched in a text field is refused',
        strpos($why('bad_date'), '"bad_date" holds dates and "also" field "cs_b" holds no date or time') !== false);
    check('also: the survey opt-in is refused when an "also" field is an Identifier',
        strpos($why('bad_ident'), '"also" field "nat_b": the survey uniqueness check') !== false);
    // On a survey a broken unique rule's error names no field: it may name the searched ones.
    $ps = pageCfg($m, 'survey', '9', 'reg');
    $sr = ruleFor($ps, 'bad_none');
    check('also: a survey page gets a generic configuration error, never the field names',
        $sr && isset($sr['configError']) && strpos($sr['configError'], 'no_such') === false
        && strpos($ps['raw'], 'no_such') === false && strpos($ps['raw'], 'legacy_id') === false);
    check('also: the sound rules carry no configuration error',
        $why('scan_id') === '' && $why('typed_id') === '' && $why('spec') === '' && $why('num_a') === '' && $why('surv_a') === '');

    // the post-save audit finds a typed ID scanned elsewhere, and never a record's own pair
    $alSaved = $alData;
    $alSaved['9'] = [351 => ['record_id' => '9', 'scan_id' => '', 'typed_id' => 'P-001', 'legacy_id' => '']];
    $m = newModule([], $alDict, $alSaved, 149);
    $m->redcap_save_record(149, '9', 'reg', 351, null, null, null, 1);
    $uq = array_values(array_filter(invalidLogs($m), function ($L) { return $L[1]['type'] === 'unique'; }));
    check('also: audit logs the typed ID found in another record\'s scanned field',
        count($uq) === 1 && $uq[0][1]['field'] === 'typed_id' && $uq[0][1]['reason'] === 'duplicate-value');
    $m = newModule([], $alDict, $alSaved, 149);
    $m->redcap_save_record(149, '3', 'reg', 351, null, null, null, 1);
    check('also: audit leaves a record\'s own scanned + typed pair alone',
        count(array_filter(invalidLogs($m), function ($L) { return $L[1]['type'] === 'unique'; })) === 0);

    // the Validation scan: "also" values are evidence, not findings
    $m = newModule([], $alDict, $alSaved, 149);
    $res = $m->scanProject(149, null, 200, null, ['valueCeiling' => 'raw']);
    $alHits = array_values(array_filter($res['violations'], function ($v) { return $v['type'] === 'unique'; }));
    $alAt = array_map(function ($v) { return $v['record'] . ':' . $v['field']; }, $alHits);
    sort($alAt);
    check('also: scan reports both sides, each by its own rule (scan_id searches typed_id, typed_id searches scan_id)',
        $alAt === ['1:scan_id', '9:typed_id']);
    // legacy_id carries no rule: the typed ID that repeats it is reported, the legacy value is not
    $alSavedL = $alData;
    $alSavedL['9'] = [351 => ['record_id' => '9', 'scan_id' => '', 'typed_id' => 'L-9', 'legacy_id' => '']];
    $m = newModule([], $alDict, $alSavedL, 149);
    $res = $m->scanProject(149, null, 200, null, ['valueCeiling' => 'raw']);
    $alAt = array_map(function ($v) { return $v['record'] . ':' . $v['field']; },
        array_values(array_filter($res['violations'], function ($v) { return $v['type'] === 'unique'; })));
    check('also: scan never reports the "also" field itself, only the field whose rule searched it', $alAt === ['9:typed_id']);
    // the scanned ID repeated as a typed ID in another record: reported on the scan field's rule
    $alSaved2 = $alData;
    $alSaved2['9'] = [351 => ['record_id' => '9', 'scan_id' => 'P-002', 'typed_id' => '']];
    $m = newModule([], $alDict, $alSaved2, 149);
    $res = $m->scanProject(149, null, 200, null, ['valueCeiling' => 'raw']);
    $alAt = array_map(function ($v) { return $v['record'] . ':' . $v['field']; },
        array_values(array_filter($res['violations'], function ($v) { return $v['type'] === 'unique'; })));
    sort($alAt);
    check('also: scan, other direction: the scanned field and the typed one are each reported by their own rule',
        $alAt === ['2:typed_id', '9:scan_id']);
    // composite and numbers in the scan agree with the endpoint
    $alSaved3 = $alData;
    $alSaved3['9'] = [351 => ['record_id' => '9', 'spec' => 'S-1', 'site' => '1', 'num_a' => '7']];
    $alSaved3['8'] = [351 => ['record_id' => '8', 'spec' => 'S-2', 'site' => '1']];
    $m = newModule([], $alDict, $alSaved3, 149);
    $res = $m->scanProject(149, null, 200, null, ['valueCeiling' => 'raw']);
    $alAt = array_map(function ($v) { return $v['record'] . ':' . $v['field']; },
        array_values(array_filter($res['violations'], function ($v) { return $v['type'] === 'unique'; })));
    sort($alAt);
    check('also: scan honours the composite and number comparison', $alAt === ['9:num_a', '9:spec']);

    // the durable scan re-reads a group's values the way it was keyed: a
    // field joined by "also" to one that ignores case ignores it too
    $m = newModule([], $alDict, $alData, 149);
    $plan = $m->durableScanContext(149, ['generation' => null])['plan'];
    check('also plan: a caseSensitive rule keeps case on its field and its "also" field',
        isset($plan['uniqueExact']['cs_a'], $plan['uniqueExact']['cs_b']));
    check('also plan: fields joined to a case-ignoring rule are folded',
        !isset($plan['uniqueExact']['scan_id']) && !isset($plan['uniqueExact']['typed_id']) && !isset($plan['uniqueExact']['legacy_id']));
    $tl = null;
    foreach ($plan['uniqueLookups'] as $spec) if ($spec['hosts'] === ['typed_id']) $tl = $spec;
    check('also plan: what a rule looks in, and the instrument of each field',
        $tl !== null && $tl['also'] === ['scan_id', 'legacy_id']
        && $tl['formOf'] === ['scan_id' => 'reg', 'legacy_id' => 'legacy', 'typed_id' => 'reg']
        && $tl['hostSlots'] === false && count($tl['shapes']) === 1);
    check('also plan: a rule with no "also", no "when" and no branch looks in nothing extra',
        count($plan['uniqueLookups']) === count(array_filter($plan['live'], function ($r) {
            return ($r['type'] ?? '') === 'unique' && !empty($r['uniqueAlso']);
        })));
    $csDict = $alDict;
    $csDict['cs_b']['field_annotation'] = '@UVUNIQUE';   // cs_b now has a rule of its own that ignores case
    $m = newModule([], $csDict, $alData, 149);
    $plan = $m->durableScanContext(149, ['generation' => null])['plan'];
    check('also plan: a case-ignoring rule on the "also" field folds the field that searches it',
        !isset($plan['uniqueExact']['cs_a']) && !isset($plan['uniqueExact']['cs_b']));

    // the Configure dialog: unique-also, with the same checks
    $m = newModule([], $alDict, [], 149);
    $msg = $m->validateSettings(modeFlat([
        ['rule-type' => 'unique', 'fields' => ['plainx'], 'unique-also' => 'scan_id', 'block-save' => 'off'],
    ]));
    check('dialog also: an unknown covered field is still refused', is_string($msg));
    $msg = $m->validateSettings(modeFlat([
        ['rule-type' => 'unique', 'fields' => ['typed_id'], 'unique-also' => 'scan_id, legacy_id', 'block-save' => 'hard'],
    ]));
    check('dialog also: a sound rule passes', $msg === null);
    $msg = $m->validateSettings(modeFlat([
        ['rule-type' => 'unique', 'fields' => ['typed_id'], 'unique-also' => 'typed_id', 'block-save' => 'off'],
    ]));
    check('dialog also: naming a covered field is refused', is_string($msg) && strpos($msg, 'must not name a field this rule validates') !== false);
    $msg = $m->validateSettings(modeFlat([
        ['rule-type' => 'unique', 'fields' => ['bad_num'], 'unique-also' => 'num_b', 'block-save' => 'off'],
    ]));
    check('dialog also: a number field searched from a text field is refused', is_string($msg) && strpos($msg, 'holds numbers with a decimal point') !== false);
    $msg = $m->validateSettings(modeFlat([
        ['rule-type' => 'unique', 'fields' => ['typed_id'], 'unique-also' => 'nope_field', 'block-save' => 'off'],
    ]));
    check('dialog also: an unknown "also" field is refused', is_string($msg) && strpos($msg, '"also" field "nope_field" is not in this project') !== false);
    $msg = $m->validateSettings(modeFlat([
        ['rule-type' => 'unique', 'fields' => ['typed_id'], 'unique-also' => 'nat_b', 'unique-surveys' => '1', 'block-save' => 'off'],
    ]));
    check('dialog also: the survey opt-in is refused when an "also" field is an Identifier', is_string($msg) && strpos($msg, 'field "nat_b"') !== false);
    $msg = $m->validateSettings(modeFlat([
        ['rule-type' => 'unique', 'fields' => ['plain_t'], 'when' => "[site]='1'", 'unique-also' => 'scan_id', 'block-save' => 'off'],
        ['rule-type' => 'unique', 'fields' => ['plain_t'], 'when' => "[site]='2'", 'unique-also' => 'legacy_id', 'block-save' => 'off'],
    ]));
    check('dialog also: rules on one field that search different fields are refused', is_string($msg)
        && strpos($msg, 'give "also" different values') !== false);

    // ---- @UVUNIQUE: the scan agrees with the endpoint on branches, "when", scope ----
    // The scan groups values by key; the endpoint asks "is this value saved
    // anywhere the rule looks". These cases are where the two used to part.
    $sxDict = [
        'record_id' => ['field_type' => 'text', 'field_annotation' => '', 'form_name' => 'reg'],
        'site'  => ['field_type' => 'dropdown', 'field_annotation' => '', 'form_name' => 'reg',
                    'select_choices_or_calculations' => '1, North | 2, South'],
        // branches that differ in letter case, both searching idb
        'ida'   => ['field_type' => 'text', 'form_name' => 'reg', 'field_annotation' =>
                    '@UVUNIQUE={"when":"[site]=\'1\'","caseSensitive":true,"also":["idb"]} '
                  . '@UVUNIQUE={"when":"[site]=\'2\'","also":["idb"]}'],
        'idb'   => ['field_type' => 'text', 'form_name' => 'reg', 'field_annotation' => ''],
        // branches that differ in "with"
        'idw'   => ['field_type' => 'text', 'form_name' => 'reg', 'field_annotation' =>
                    '@UVUNIQUE={"when":"[site]=\'1\'","with":["w1"],"also":["idwb"]} '
                  . '@UVUNIQUE={"when":"[site]=\'2\'","with":["w2"],"also":["idwb"]}'],
        'idwb'  => ['field_type' => 'text', 'form_name' => 'reg', 'field_annotation' => ''],
        'w1'    => ['field_type' => 'text', 'form_name' => 'reg', 'field_annotation' => ''],
        'w2'    => ['field_type' => 'text', 'form_name' => 'reg', 'field_annotation' => ''],
        // a rule that checks only where "when" holds
        'wid'   => ['field_type' => 'text', 'form_name' => 'reg', 'field_annotation' => '@UVUNIQUE={"when":"[site]=\'1\'"}'],
        // "also" with dag and event scope
        'dg_a'  => ['field_type' => 'text', 'form_name' => 'reg', 'field_annotation' => '@UVUNIQUE={"scope":"dag","also":["dg_b"]}'],
        'dg_b'  => ['field_type' => 'text', 'form_name' => 'reg', 'field_annotation' => ''],
        'ev_a'  => ['field_type' => 'text', 'form_name' => 'reg', 'field_annotation' => '@UVUNIQUE={"scope":"event","also":["ev_b"]}'],
        'ev_b'  => ['field_type' => 'text', 'form_name' => 'reg', 'field_annotation' => ''],
        // numbers with different decimal marks
        'dm_a'  => ['field_type' => 'text', 'form_name' => 'reg', 'field_annotation' => '@UVUNIQUE={"also":["dm_b"]}',
                    'text_validation_type_or_show_slider_number' => 'number'],
        'dm_b'  => ['field_type' => 'text', 'form_name' => 'reg', 'field_annotation' => '',
                    'text_validation_type_or_show_slider_number' => 'number_comma_decimal'],
        // the survey opt-in with an "also" field on another instrument
        'sv_a'  => ['field_type' => 'text', 'form_name' => 'reg', 'field_annotation' => '@UVUNIQUE={"surveys":true,"also":["sv_far"]}'],
        'sv_far'=> ['field_type' => 'text', 'form_name' => 'staff_only', 'field_annotation' => ''],
        'sv_ok' => ['field_type' => 'text', 'form_name' => 'reg', 'field_annotation' => '@UVUNIQUE={"surveys":true,"also":["sv_near"]}'],
        'sv_near'=> ['field_type' => 'text', 'form_name' => 'reg', 'field_annotation' => ''],
    ];
    $sxCall = function ($m, $field, array $values, $record = '1', $event = 351, $user = 'staff1', $gid = null, $survey = null) {
        \REDCap::$groupOf = $gid;
        return $m->redcap_module_ajax('unique-check', ['field' => $field, 'values' => $values], 149, $record,
            'reg', $event, 1, $survey, null, null, 'DataEntry/index.php', '', $user, $gid);
    };
    $sxScan = function (array $data) use ($sxDict) {
        $m = newModule([], $sxDict, $data, 149);
        $res = $m->scanProject(149, null, 200, null, ['valueCeiling' => 'raw']);
        $at = [];
        foreach ($res['violations'] as $v) if ($v['type'] === 'unique') $at[] = $v['record'] . ':' . $v['field'];
        sort($at);
        return $at;
    };
    $sxUniqueLogs = function ($m) {
        return array_values(array_filter(invalidLogs($m), function ($L) { return $L[1]['type'] === 'unique'; }));
    };

    // C1: an exact "abc" on the case-keeping branch is not a duplicate of "ABC"
    $d = ['1' => [351 => ['record_id' => '1', 'site' => '1', 'ida' => 'abc']],
          '2' => [351 => ['record_id' => '2', 'idb' => 'ABC']]];
    $m = newModule([], $sxDict, $d, 149);
    check('branches: the case-keeping branch finds no "ABC" for "abc"',
        $sxCall($m, 'ida', ['ida' => 'abc', 'site' => '1'])['used'] === false);
    $m->redcap_save_record(149, '1', 'reg', 351, null, null, null, 1);
    check('branches: and the audit logs nothing', count($sxUniqueLogs($m)) === 0);
    check('branches: and the scan agrees (a case-folded "also" value is not filed under the exact branch)',
        !in_array('1:ida', $sxScan($d), true));
    $d['2'][351]['idb'] = 'abc';
    check('branches: the exact spelling is found in the "also" field',
        $sxCall(newModule([], $sxDict, $d, 149), 'ida', ['ida' => 'abc', 'site' => '1']) === ['used' => true, 'record' => '2', 'field' => 'idb']);
    check('branches: and the scan reports it', $sxScan($d) === ['1:ida']);
    // the checked values of two branches: each record by the branch it is on
    $d = ['1' => [351 => ['record_id' => '1', 'site' => '1', 'ida' => 'abc']],
          '2' => [351 => ['record_id' => '2', 'site' => '2', 'ida' => 'ABC']]];
    $m = newModule([], $sxDict, $d, 149);
    check('branches: the exact branch does not find "ABC"', $sxCall($m, 'ida', ['ida' => 'abc', 'site' => '1'], '1')['used'] === false);
    check('branches: the case-ignoring branch finds "abc"', $sxCall($m, 'ida', ['ida' => 'ABC', 'site' => '2'], '2')['used'] === true);
    check('branches: the scan reports only the record whose branch finds the other', $sxScan($d) === ['2:ida']);

    // C2: branches that key by different "with" fields
    $d = ['1' => [351 => ['record_id' => '1', 'site' => '1', 'idw' => 'X', 'w1' => 'Q']],
          '2' => [351 => ['record_id' => '2', 'idwb' => 'X', 'w1' => 'R', 'w2' => 'Q']]];
    $m = newModule([], $sxDict, $d, 149);
    check('branches: "with" is matched as the record\'s own branch says',
        $sxCall($m, 'idw', ['idw' => 'X', 'site' => '1', 'w1' => 'Q'])['used'] === false);
    $m->redcap_save_record(149, '1', 'reg', 351, null, null, null, 1);
    check('branches: the audit agrees', count($sxUniqueLogs($m)) === 0);
    check('branches: and the scan agrees', !in_array('1:idw', $sxScan($d), true));
    $d['2'][351]['w1'] = 'Q';
    check('branches: same "with" value -> found', $sxCall(newModule([], $sxDict, $d, 149), 'idw',
        ['idw' => 'X', 'site' => '1', 'w1' => 'Q'])['used'] === true);
    check('branches: and the scan reports it', $sxScan($d) === ['1:idw']);

    // "when": another record is searched whatever its own "when" says
    $d = ['1' => [351 => ['record_id' => '1', 'site' => '1', 'wid' => 'W-1']],
          '2' => [351 => ['record_id' => '2', 'site' => '2', 'wid' => 'W-1']]];
    $m = newModule([], $sxDict, $d, 149);
    check('when: the endpoint finds the value in a record its "when" skips',
        $sxCall($m, 'wid', ['wid' => 'W-1', 'site' => '1']) === ['used' => true, 'record' => '2']);
    check('when: the scan reports the checked record, not the skipped one', $sxScan($d) === ['1:wid']);
    $d['2'][351]['site'] = '1';
    check('when: both checked -> both reported', $sxScan($d) === ['1:wid', '2:wid']);

    // caseSensitive with "also" in the scan
    $d = ['1' => [351 => ['record_id' => '1', 'cs_b' => 'Ab-1']], '9' => [351 => ['record_id' => '9', 'cs_a' => 'ab-1']]];
    $csScan = function ($d) use ($alDict) {
        $m = newModule([], $alDict, $d, 149);
        $res = $m->scanProject(149, null, 200, null, ['valueCeiling' => 'raw']);
        $at = [];
        foreach ($res['violations'] as $v) if ($v['type'] === 'unique') $at[] = $v['record'] . ':' . $v['field'];
        return $at;
    };
    check('caseSensitive: the scan keeps letter case in the "also" field', $csScan($d) === []);
    $d['9'][351]['cs_a'] = 'Ab-1';
    check('caseSensitive: the exact spelling is reported', $csScan($d) === ['9:cs_a']);

    // dag scope: only the record's own group is searched
    $d = ['1' => [351 => ['record_id' => '1', 'dg_b' => 'D-1', 'redcap_data_access_group' => 'north']],
          '2' => [351 => ['record_id' => '2', 'dg_b' => 'D-2', 'redcap_data_access_group' => 'south']],
          '9' => [351 => ['record_id' => '9', 'dg_a' => 'D-2', 'redcap_data_access_group' => 'north']]];
    $m = newModule([], $sxDict, $d, 149);
    check('dag scope: a value saved in another group is free', $sxCall($m, 'dg_a', ['dg_a' => 'D-2'], '9')['used'] === false);
    check('dag scope: and the scan agrees', $sxScan($d) === []);
    $d['9'][351]['dg_a'] = 'D-1';
    check('dag scope: a value saved in the same group is used',
        $sxCall(newModule([], $sxDict, $d, 149), 'dg_a', ['dg_a' => 'D-1'], '9')['used'] === true);
    check('dag scope: and the scan reports it', $sxScan($d) === ['9:dg_a']);

    // event scope: only the event the value is saved in is searched
    $d = ['1' => [352 => ['record_id' => '1', 'ev_b' => 'E-1']],
          '9' => [351 => ['record_id' => '9', 'ev_a' => 'E-1']]];
    $m = newModule([], $sxDict, $d, 149);
    check('event scope: a value saved in another event is free', $sxCall($m, 'ev_a', ['ev_a' => 'E-1'], '9', 351)['used'] === false);
    check('event scope: and the scan agrees', $sxScan($d) === []);
    check('event scope: the same event finds it', $sxCall($m, 'ev_a', ['ev_a' => 'E-1'], '9', 352)['used'] === true);
    $d['9'][352] = ['record_id' => '9', 'ev_a' => 'E-1'];
    check('event scope: and the scan reports that event only', $sxScan($d) === ['9:ev_a']);

    // configuration: decimal marks, and the survey opt-in off the survey's instrument
    $m = newModule([], $sxDict, [], 149);
    $p = pageCfg($m, 'entry', '9', 'reg');
    $why = function ($field) use ($p) { $r = ruleFor($p, $field); return ($r && isset($r['configError'])) ? $r['configError'] : ''; };
    check('also: a decimal point searched in a decimal-comma field is refused',
        strpos($why('dm_a'), '"dm_a" holds numbers with a decimal point and "also" field "dm_b" holds numbers with a decimal comma') !== false);
    check('also: the survey opt-in is refused for an "also" field on another instrument',
        strpos($why('sv_a'), '"also" field "sv_far" is not on the instrument of "sv_a" ("reg")') !== false);
    check('also: the survey opt-in with an "also" field on the same instrument stands', $why('sv_ok') === '');
    $msg = $m->validateSettings(modeFlat([
        ['rule-type' => 'unique', 'fields' => ['idb'], 'unique-also' => 'sv_far', 'unique-surveys' => '1', 'block-save' => 'off'],
    ]));
    check('dialog also: the survey opt-in is refused for an "also" field on another instrument',
        is_string($msg) && strpos($msg, '"also" field "sv_far" is not on the instrument of "idb"') !== false);

    // The endpoint holds both survey refusals itself, for a dictionary that
    // changed after the rules were read: the rule is read first, then the
    // dictionary the request sees is edited under it.
    $flip = function ($m, $field, $key, $value) {
        $rp = new \ReflectionProperty($m, 'ddCache');
        $rp->setAccessible(true);
        $c = $rp->getValue($m);
        foreach ($c as $pidKey => $dd) if (isset($dd[$field])) $c[$pidKey][$field][$key] = $value;
        $rp->setValue($m, $c);
    };
    $d = ['1' => [351 => ['record_id' => '1', 'sv_near' => 'N-1']]];
    $m = newModule([], $sxDict, $d, 149);
    check('survey: a sound opt-in answers yes or no', $sxCall($m, 'sv_ok', ['sv_ok' => 'N-1'], '9', 351, null, null, 'shash')
        === ['used' => true, 'record' => null]);
    $flip($m, 'sv_near', 'identifier', 'y');
    check('survey: an "also" field that became an Identifier is refused at the request',
        $sxCall($m, 'sv_ok', ['sv_ok' => 'N-1'], '9', 351, null, null, 'shash') === ['error' => 'not enabled on surveys']);
    $m = newModule([], $sxDict, $d, 149);
    $sxCall($m, 'sv_ok', ['sv_ok' => 'N-1'], '9', 351, null, null, 'shash');
    $flip($m, 'sv_near', 'form_name', 'staff_only');
    check('survey: an "also" field moved to another instrument is refused at the request',
        $sxCall($m, 'sv_ok', ['sv_ok' => 'N-1'], '9', 351, null, null, 'shash') === ['error' => 'not enabled on surveys']);

    // The durable scan stores lookups beside checked values, marked, once per group.
    $m = newModule([], $alDict, $alSaved, 149);
    $ctx = $m->durableScanContext(149, ['generation' => null]);
    $dur = $m->durableEvaluateRecord($ctx['plan'], 149, '9', $alSaved['9'], 1, str_repeat('k', 32), $ctx['plan']['ruleIds']);
    $byKind = [];
    foreach ($dur['candidates'] as $c) $byKind[$c['field'] . ':' . $c['lookup']] = true;
    check('durable: the checked typed ID is a candidate, lookup 0', isset($byKind['typed_id:0']));
    check('durable: the same value is a lookup of the scanned field\'s rule, lookup 1', isset($byKind['typed_id:1']));
    check('durable: nothing collapsed', $dur['collapsed'] === 0);
    $m = newModule([], $sxDict, ['2' => [351 => ['record_id' => '2', 'idb' => '123']]], 149);
    $ctx = $m->durableScanContext(149, ['generation' => null]);
    $dur = $m->durableEvaluateRecord($ctx['plan'], 149, '2', [351 => ['record_id' => '2', 'idb' => '123']], 1,
        str_repeat('k', 32), $ctx['plan']['ruleIds']);
    $ida = array_values(array_filter($dur['candidates'], function ($c) { return $c['field'] === 'idb'; }));
    check('durable: a value with no letters, under two branches that differ only in letter case, is two lookups and no collapse',
        count($ida) === 2 && $ida[0]['lookup'] === 1 && $ida[0]['group_hmac'] !== $ida[1]['group_hmac'] && $dur['collapsed'] === 0);

    // ---- AST-1 / AST-2 / AST-3 (review 2026-10-21) ----
    // A field that holds numbers is read as its number in the audit, on the
    // page and in the fold; "exact" makes a double-entry assert tell 00123
    // from 123. The rows behind these are in tests/when_fixture.json.
    $comma = ['field_type' => 'text', 'text_validation_type_or_show_slider_number' => 'number_1dp_comma_decimal'];
    $nDict = [
        'record_id' => ['field_type' => 'text', 'field_annotation' => '', 'form_name' => 'lab'],
        'hb'     => $comma + ['form_name' => 'lab', 'field_annotation' => '@UVASSERT={"assert":"[hb]>=5","blockSave":"hard"}'],
        'hb_max' => $comma + ['form_name' => 'other', 'field_annotation' => ''],
        'hb2'    => $comma + ['form_name' => 'lab', 'field_annotation' => '@UVASSERT="[hb2]<=[hb_max]"'],
        'x'      => ['field_type' => 'text', 'form_name' => 'lab', 'text_validation_type_or_show_slider_number' => 'number',
                     'field_annotation' => '@UVASSERT="[x]<=100"'],
        'tx'     => ['field_type' => 'text', 'form_name' => 'lab', 'field_annotation' => '@UVASSERT="[tx]<=100"'],
        'pid'    => ['field_type' => 'text', 'form_name' => 'lab', 'field_annotation' => ''],
        'pid_c'  => ['field_type' => 'text', 'form_name' => 'lab',
                     'field_annotation' => '@UVASSERT={"assert":"[pid]=[pid_c]","exact":true}'],
        'pid_l'  => ['field_type' => 'text', 'form_name' => 'lab', 'field_annotation' => '@UVASSERT="[pid]=[pid_l]"'],
    ];
    $nSave = function (array $values) use ($nDict) {
        $m = newModule([], $nDict, [7 => [351 => array_merge(['record_id' => '7'], $values)]], 149);
        $m->redcap_save_record(149, '7', 'lab', 351, null, null, null, 1);
        return array_map(function ($c) { return $c[1]['field']; }, invalidLogs($m));
    };
    check('AST-1: a saved 12,5 passes [hb]>=5', $nSave(['hb' => '12,5']) === []);
    check('AST-1: a saved 4,5 fails [hb]>=5', $nSave(['hb' => '4,5']) === ['hb']);
    check('AST-1: two comma fields order by value (9,5 <= 15,0)', $nSave(['hb2' => '9,5', 'hb_max' => '15,0']) === []);
    check('AST-1: 16,0 <= 15,0 is still a violation', $nSave(['hb2' => '16,0', 'hb_max' => '15,0']) === ['hb2']);
    check('AST-3: 2.5E1 in a number field is 25', $nSave(['x' => '2.5E1']) === []);
    check('AST-3: 2.5E1 in a text field stays text (mixed, false)', $nSave(['tx' => '2.5E1']) === ['tx']);
    check('AST-2: "exact" logs 00123 confirmed as 123', $nSave(['pid' => '00123', 'pid_c' => '123']) === ['pid_c']);
    check('AST-2: "exact" passes the same ID typed twice', $nSave(['pid' => '00123', 'pid_c' => '00123']) === []);
    check('AST-2: without "exact", = still compares numbers by value', $nSave(['pid' => '00123', 'pid_l' => '123']) === []);

    // the dialog's "compare exactly" box
    $exRow = ['rule-type' => 'constraint', 'fields' => ['pid_l'], 'assert' => '[pid]=[pid_l]'];
    $nd2 = $nDict;
    $nd2['pid_l']['field_annotation'] = '';
    $m = newModule([dlgRow($exRow + ['assert-exact' => '1'])], $nd2, [7 => [351 => ['record_id' => '7', 'pid' => '0677', 'pid_l' => '677']]], 149);
    $m->redcap_save_record(149, '7', 'lab', 351, null, null, null, 1);
    check('AST-2: the dialog box "compare exactly" logs 0677 confirmed as 677', count(invalidLogs($m)) === 1);
    $m = newModule([dlgRow($exRow)], $nd2, [7 => [351 => ['record_id' => '7', 'pid' => '0677', 'pid_l' => '677']]], 149);
    $m->redcap_save_record(149, '7', 'lab', 351, null, null, null, 1);
    check('AST-2: unticked, the dialog constraint compares by value', count(invalidLogs($m)) === 0);

    // the page: the marks of this form's number fields, and "exact" shipped
    // (the bake of an off-page comma value is in tests/crossform_php.php)
    $m = newModule([], $nDict, [7 => [351 => ['record_id' => '7', 'hb_max' => '15,0']]], 149);
    $p = pageCfg($m, 'form', '7', 'lab');
    check('page: numberMarks names the number fields of this form only',
        isset($p['cfg']['numberMarks']) && $p['cfg']['numberMarks'] === ['hb' => 'comma', 'hb2' => 'comma', 'x' => 'point']);
    $rc = ruleFor($p, 'pid_c');
    check('page: an "exact" rule ships the flag', $rc !== null && ($rc['exact'] ?? null) === true);

    // ---- QUA-4: the sidebar link and the scan's four verbs, at the hook ----
    {
        $link = ['name' => 'Validation scan', 'url' => 'pages/scan.php'];
        $m = newModule([], $dictionary, $classicData, 149);
        $m->userReturn = new \ExternalModules\TestDesigner(true);
        check('QUA-4: the scan link is shown to a user with design rights',
            $m->redcap_module_link_check_display(149, $link) === $link);
        $m->userReturn = new \ExternalModules\TestDesigner(false);
        check('QUA-4: ...not to one without', $m->redcap_module_link_check_display(149, $link) === null);
        $m->userReturn = null;
        check('QUA-4: ...nor when no user is signed in', $m->redcap_module_link_check_display(149, $link) === null);
        $m->userReturn = new class { public function hasDesignRights() { throw new \RuntimeException('no rights row'); } };
        check('QUA-4: ...nor when the rights cannot be read', $m->redcap_module_link_check_display(149, $link) === null);

        $ajax = function ($m, $action, $payload, $pid, $user) {
            return $m->redcap_module_ajax($action, $payload, $pid, null, null, null, null, null, null, null, '', '', $user, null);
        };
        $m = newModule([], $dictionary, $classicData, 149);
        $m->userReturn = new \ExternalModules\TestDesigner(true);
        foreach (['scan-start', 'scan-work', 'scan-status', 'scan-cancel'] as $verb) {
            $r = $ajax($m, $verb, ['run_id' => 5], 149, null);
            check('QUA-4: ' . $verb . ' refuses a caller who is not signed in',
                $r === ['ok' => false, 'why' => 'you are not signed in']);
            $r = $ajax($m, $verb, ['run_id' => 5], null, 'alice');
            check('QUA-4: ' . $verb . ' refuses outside a project',
                $r === ['ok' => false, 'why' => 'this action only works inside a project']);
        }
        $NO_RUN = \INSPIRE\UniversalValidator\Scan\ScanService::NO_RUN;
        foreach (['scan-work', 'scan-status', 'scan-cancel'] as $verb) {
            foreach ([[], ['run_id' => 0], ['run_id' => 'abc'], ['run_id' => ['5']]] as $p) {
                check('QUA-4: ' . $verb . ' with no usable run id ' . json_encode($p) . ' names no run',
                    $ajax($m, $verb, $p, 149, 'alice') === ['ok' => false, 'why' => $NO_RUN]);
            }
        }
        $r = $ajax($m, 'scan-start', [], 149, 'alice');
        check('QUA-4: scan-start reaches the service, which says the scan is off (got ' . json_encode($r) . ')',
            is_array($r) && ($r['ok'] ?? null) === false && is_string($r['why'] ?? null) && $r['why'] !== ''
            && strpos($r['why'], 'not enabled') !== false);
    }

    // ---- QUA-5: what a request caught is logged once, in debug mode only ----
    {
        $F = '\INSPIRE\UniversalValidator\Faults';
        $probe = function () use ($F) {
            $F::take();
            $F::swallow(new \RuntimeException('value 1ABC-00002E'), 'Probe::place');
        };
        $faultsOf = function ($m) {
            return array_map(function ($c) { return json_decode($c[1]['places'], true); }, logsOf($m, 'uvalidate-faults'));
        };
        $debug = ['log-values' => '', 'debug-log' => true];
        $m = newModule($dialogRules, $dictionary, $classicData, 149, false, $debug);
        $probe();
        $m->redcap_save_record(149, '2', 'id_validation_test', 351, null, null, null, 1);
        $fl = $faultsOf($m);
        check('QUA-5: a save in debug mode logs what the request caught, in one entry (got ' . json_encode($fl) . ')',
            count($fl) === 1 && ($fl[0]['Probe::place|RuntimeException'] ?? null) === 1);
        check('QUA-5: ...without the message', strpos(json_encode(logsOf($m, 'uvalidate-faults')), '1ABC') === false);
        check('QUA-5: ...and starts the count again', $F::peek()['places'] === []);
        $m = newModule($dialogRules, $dictionary, $classicData, 149);
        $probe();
        $m->redcap_save_record(149, '2', 'id_validation_test', 351, null, null, null, 1);
        check('QUA-5: without the debug setting nothing is logged, and the count still starts again',
            logsOf($m, 'uvalidate-faults') === [] && $F::peek()['places'] === []);
        $m = newModule($dialogRules, $dictionary, $classicData, 149, false, $debug);
        $m->userReturn = new \ExternalModules\TestDesigner(true);
        $probe();
        ob_start();
        $m->redcap_data_entry_form_top(149, '2', 'id_validation_test', 351, null, 1);
        ob_end_clean();
        check('QUA-5: a form page reports too', count($faultsOf($m)) === 1);
        $m = newModule([], $dictionary, $classicData, 149, false, $debug);
        $probe();
        $m->redcap_module_ajax('scan-status', ['run_id' => 0], 149, null, null, null, null, null, null, null, '', '', 'alice', null);
        check('QUA-5: ...and an AJAX answer', count($faultsOf($m)) === 1);
    }

    // ---- FRM-8: a survey page gets the module object only for a rule that answers surveys ----
    // The object carries the framework's log(), which config.json must leave
    // open to respondents (a survey save could not log its findings otherwise).
    {
        $page = function ($dict, $hook) {
            $m = newModule([], $dict, [], 149);
            ob_start();
            if ($hook === 'survey') $m->redcap_survey_page_top(149, '1', 'uf', 351, null, 'hash', null, 1);
            else $m->redcap_data_entry_form_top(149, '1', 'uf', 351, null, 1);
            $html = ob_get_clean();
            return [strpos($html, '/* jsmo bootstrap */') !== false, strpos($html, 'jsmoName') !== false,
                    count(logsOf($m, 'uvalidate-no-unique-transport')), strpos($html, 'inspire-validator-config') !== false];
        };
        $plainDict = ['record_id' => $uqDict['record_id'], 'pid' => $uqDict['pid']];
        $optIn = $plainDict;
        $optIn['pid']['field_annotation'] = '@UVUNIQUE={"surveys":true}';
        check('FRM-8 (fixture): the plain rule has no survey opt-in', strpos($plainDict['pid']['field_annotation'], 'surveys') === false);
        check('FRM-8: a survey page with a lookup rule that does not answer surveys gets no module object (got ' . json_encode($page($plainDict, 'survey')) . ')',
            $page($plainDict, 'survey') === [false, false, 0, true]);
        check('FRM-8: ...the data-entry form of the same rule still gets it', array_slice($page($plainDict, 'form'), 0, 2) === [true, true]);
        check('FRM-8: a survey page with a rule that answers surveys gets it', array_slice($page($optIn, 'survey'), 0, 2) === [true, true]);
        $R = '\INSPIRE\UniversalValidator\ModeRegistry';
        check('FRM-8: surveyOptIn reads the mode\'s own key, on the rule or a branch',
            $R::surveyOptIn(['type' => 'unique', 'uniqueSurveys' => true]) === true
            && $R::surveyOptIn(['type' => 'unique']) === false
            && $R::surveyOptIn(['type' => 'unique', 'existsSurveys' => true]) === false
            && $R::surveyOptIn(['type' => 'exists', 'existsSurveys' => true]) === true
            && $R::surveyOptIn(['type' => 'unique', 'branches' => [['when' => 'x'], ['uniqueSurveys' => true]]]) === true
            && $R::surveyOptIn(['type' => 'single', 'uniqueSurveys' => true]) === false
            && $R::rulesNeedOnSurvey([['type' => 'single', 'singleSurveys' => true]], 'transport') === false
            && $R::rulesNeedOnSurvey([['type' => 'unique', 'uniqueSurveys' => true, 'configError' => 'x']], 'transport') === false);
        // A forged log row cannot change what the module logs: the one reader
        // of the log matches keyed fingerprints, which a respondent cannot make.
        $m = newModule($dialogRules, $dictionary, $classicData, 149);
        $m->log('invalid-id-saved', ['record' => '2', 'field' => 'sample_id', 'fingerprint' => str_repeat('0', 64), 'finding' => str_repeat('1', 64)]);
        $m->redcap_save_record(149, '2', 'id_validation_test', 351, null, null, null, 1);
        check('FRM-8: a forged entry with a made-up fingerprint does not stop the real finding being logged',
            count(invalidLogs($m)) >= 2 && preg_match('/^[0-9a-f]{64}$/', (string) invalidLogs($m)[1][1]['fingerprint']) === 1
            && invalidLogs($m)[1][1]['fingerprint'] !== str_repeat('0', 64));
    }

    // ---- FRM-9: a scan verb is marked answered only after its service call ----
    // scanAction()'s shutdown handler turns a fatal into a JSON answer unless
    // $answered is set. scan-status and scan-cancel set it BEFORE calling the
    // service, so a fatal there was the empty 200 the handler exists to prevent.
    {
        $src = file_get_contents(__DIR__ . '/../php/ScanRuns.php');
        $at = strpos($src, 'private function scanAction(');
        $body = substr($src, $at, strpos($src, "\n    }\n", $at) - $at);
        check('FRM-9: scanAction() is found, with its shutdown handler', $at !== false && strpos($body, 'register_shutdown_function') !== false);
        check('FRM-9: no verb sets $answered and then calls the service',
            preg_match('/\$answered\s*=\s*true;\s*return\s+\$svc->/', $body) === 0);
        preg_match_all('/\$svc->(\w+)\(/', $body, $calls);
        check('FRM-9: all five verbs call the service (got ' . json_encode($calls[1]) . ')',
            $calls[1] === ['start', 'work', 'status', 'cancel', 'findings']);
        check('FRM-9: and each call is assigned, then marked answered, then returned',
            preg_match_all('/\$r = \$svc->\w+\([^;]*\);\s*\$answered = true;\s*return \$r;/', $body) === 5);
        // the verbs still answer
        $m = newModule([], $dictionary, $classicData, 149);
        $r = $m->redcap_module_ajax('scan-status', ['run_id' => 0], 149, null, null, null, null, null, null, null, '', '', 'alice', null);
        check('FRM-9: scan-status still answers', is_array($r) && array_key_exists('ok', $r));
        $r = $m->redcap_module_ajax('scan-cancel', ['run_id' => 5], 149, null, null, null, null, null, null, null, '', '', 'alice', null);
        check('FRM-9: scan-cancel still answers', is_array($r) && array_key_exists('ok', $r));
    }

    // ---- FRM-2: the log's record column follows the log mode ------------------
    // The framework fills the record column from the page or hook it runs in
    // when log() is handed no "record". In the none and off modes the module
    // handed it none, so the raw record id could sit beside the hash meant to
    // replace it. Every entry of such a project now names its record itself:
    // the hash, or a fixed word, never an empty value the framework might fill.
    {
        $W = \INSPIRE\UniversalValidator\UniversalValidator::LOG_RECORD_WITHHELD;
        $raws = function ($m) {
            return array_values(array_filter($m->logCalls, function ($c) { return isset($c[1]['record']) && (string) $c[1]['record'] === '2'; }));
        };
        $m = newModule($dialogRules, $dictionary, $classicData, 149, false, ['log-values' => 'none']);
        $m->redcap_save_record(149, '2', 'id_validation_test', 351, null, null, null, 1);
        $one = invalidLogs($m)[0][1];
        check('FRM-2: none mode names the record column itself, as the hash (got ' . json_encode($one['record'] ?? null) . ')',
            isset($one['record'], $one['record_hmac']) && $one['record'] === $one['record_hmac'] && strlen($one['record']) === 64);
        check('FRM-2: none mode: no entry of the save leaves the record column to the framework',
            count($m->logCalls) > 0 && count(array_filter($m->logCalls, function ($c) { return !isset($c[1]['record']) || $c[1]['record'] === ''; })) === 0);
        check('FRM-2: none mode: no entry holds the raw record id', $raws($m) === []);

        $m = newModule($dialogRules, $dictionary, $classicData, 149, true, ['log-values' => 'none']);
        $m->redcap_save_record(149, '2', 'id_validation_test', 351, null, null, null, 1);
        $errs = logsOf($m, 'uvalidate-audit-error');
        check('FRM-2: none mode: the audit-error entry names its hash as the record',
            count($errs) === 1 && isset($errs[0][1]['record']) && $errs[0][1]['record'] === $errs[0][1]['record_hmac']);

        $m = newModule($dialogRules, $dictionary, $classicData, 149, true, ['log-values' => 'off']);
        $m->redcap_save_record(149, '2', 'id_validation_test', 351, null, null, null, 1);
        $errs = logsOf($m, 'uvalidate-audit-error');
        check('FRM-2: off mode: the audit-error entry says the record is withheld, and holds no id or hash',
            count($errs) === 1 && $errs[0][1]['record'] === $W && !isset($errs[0][1]['record_hmac']) && $raws($m) === []);

        // no key to hash with: still never the raw id, and never empty
        $m = newModule($dialogRules, $dictionary, $classicData, 149, false, ['log-values' => 'none']);
        $m->systemSettings['log-hmac-key'] = 'not a key';
        $m->redcap_save_record(149, '2', 'id_validation_test', 351, null, null, null, 1);
        foreach (invalidLogs($m) as $c) {
            check('FRM-2: none mode with or without a key: the record column is a hash or the withheld word',
                isset($c[1]['record']) && ($c[1]['record'] === $W || (isset($c[1]['record_hmac']) && $c[1]['record'] === $c[1]['record_hmac'])));
        }

        // the modes that store record ids on purpose are passed on as they came
        $m = newModule($dialogRules, $dictionary, $classicData, 149, true, ['log-values' => '']);
        $m->redcap_save_record(149, '2', 'id_validation_test', 351, null, null, null, 1);
        $errs = logsOf($m, 'uvalidate-audit-error');
        check('FRM-2 (control): hashed mode still names the record raw', count($errs) === 1 && $errs[0][1]['record'] === '2');
        $m = newModule($dialogRules, $dictionary, $classicData, 149, false, ['log-values' => '']);
        $m->log('some-entry', ['a' => '1']);
        check('FRM-2 (control): hashed mode: an entry that names no record is passed on as it came',
            $m->logCalls[0][1] === ['a' => '1']);
        $m->log('some-entry', ['a' => '1', 'record' => '']);
        check('FRM-2 (control): ...and an empty record is dropped, not passed on', $m->logCalls[1][1] === ['a' => '1']);

        // an entry written outside the save hook, by a page or an endpoint
        $m = newModule($dialogRules, $dictionary, $classicData, 149, false, ['log-values' => 'none']);
        $m->log('some-entry', ['a' => '1']);
        check('FRM-2: none mode: an entry that names no record says it is withheld', $m->logCalls[0][1] === ['a' => '1', 'record' => $W]);
        $m->log('some-entry', ['a' => '1', 'record' => '']);
        check('FRM-2: none mode: an empty record is replaced, never passed on', $m->logCalls[1][1]['record'] === $W);
        $m->log('some-entry', ['record' => '7']);
        check('FRM-2: a caller that names a record is left alone', $m->logCalls[2][1]['record'] === '7');
        // the project named by the entry, when the page names none
        $m = newModule($dialogRules, $dictionary, $classicData, null, false, ['log-values' => 'off']);
        $m->log('some-entry', ['project_id' => 149]);
        check('FRM-2: off mode, project named by the entry: withheld', $m->logCalls[0][1]['record'] === $W);
        // no project at all (a system cron): nothing to protect, nothing added
        $m = newModule($dialogRules, $dictionary, $classicData, null, false, ['log-values' => 'none']);
        $m->log('scan-cron', ['what' => 'x']);
        check('FRM-2: with no project the entry is passed on as it came', $m->logCalls[0][1] === ['what' => 'x']);
        // a log mode that cannot be read is the none mode (CFXB-N3), here too
        $m = newModule($dialogRules, $dictionary, $classicData, 149, false, ['log-values' => 'raw']);
        $m->settingThrows = ['log-values' => true];
        $m->log('some-entry', []);
        check('FRM-2: a log mode that cannot be read withholds the record', $m->logCalls[0][1]['record'] === $W);
    }

    // ---- FRM-3: a page hook never throws to the framework --------------------
    // A settings read that threw inside redcap_data_entry_form_top or
    // redcap_survey_page_top went up to the framework: the form rendered with
    // no rule, no hard block and no word to the person entering data.
    {
        $hooks = ['redcap_data_entry_form_top' => [149, '1', 'id_validation_test', 351, null, 1],
                  'redcap_survey_page_top'     => [149, '1', 'id_validation_test', 351, null, 'hash', null, 1]];
        foreach ($hooks as $hook => $args) {
            $m = newModule($dialogRules, $dictionary, $classicData, 149);
            ob_start();
            $m->$hook(...$args);
            $ok = ob_get_clean();
            $keys = array_values(array_unique(array_map(function ($r) { return $r[1]; },
                array_filter($m->settingReads, function ($r) { return $r[0] === 'getProjectSetting'; }))));
            check("FRM-3 (control): $hook puts the rules on the page", strpos($ok, 'uv-page-error-notice') === false && strlen($ok) > 100);

            $m = newModule($dialogRules, $dictionary, $classicData, 149);
            $m->settingThrows = array_fill_keys($keys, true);
            $F::take();
            $level = ob_get_level();
            ob_start();
            $threw = null;
            try { $m->$hook(...$args); } catch (\Throwable $e) { $threw = get_class($e); }
            $out = ob_get_clean();
            check("FRM-3: $hook does not throw when the settings cannot be read (got " . json_encode($threw) . ')', $threw === null);
            check("FRM-3: $hook leaves the output buffers as it found them", ob_get_level() === $level);
            $errs = logsOf($m, 'uvalidate-page-error');
            check("FRM-3: $hook logs one uvalidate-page-error entry (got " . count($errs) . ')', count($errs) === 1);
            if ($errs) {
                $e1 = $errs[0][1];
                check("FRM-3: $hook: the entry names the class, the place and the instrument, and no message",
                    $e1['error'] === 'RuntimeException' && preg_match('/^[A-Za-z_]+\.php:\d+$/', $e1['where']) === 1
                    && $e1['instrument'] === 'id_validation_test' && !isset($e1['detail'])
                    && $e1['context'] === ($hook === 'redcap_survey_page_top' ? 'survey' : 'form'));
            }
            if ($hook === 'redcap_data_entry_form_top') {
                check('FRM-3: a data-entry form tells staff once that the checks did not load',
                    substr_count($out, 'id="uv-page-error-notice"') === 1 && strpos($out, 'not checked as you type') !== false);
                check('FRM-3: ...and prints nothing else: no half-written script or config',
                    strpos($out, '<script') === false && strpos($out, 'application/json') === false);
                ob_start();
                $m->$hook(...$args);
                $again = ob_get_clean();
                check('FRM-3: a second failing hook of the same request neither logs nor shows the notice again',
                    $again === '' && count(logsOf($m, 'uvalidate-page-error')) === 1);
            } else {
                check('FRM-3: a survey page shows the respondent nothing', $out === '');
            }
        }
        // the throw is counted (Faults), and in debug mode the entry carries the message
        $m = newModule($dialogRules, $dictionary, $classicData, 149, false, ['log-values' => '', 'debug-log' => true]);
        $m->settingThrows = array_fill_keys(array_diff($keys, ['debug-log']), true);
        $F::take();
        ob_start();
        $m->redcap_data_entry_form_top(149, '1', 'id_validation_test', 351, null, 1);
        ob_end_clean();
        $errs = logsOf($m, 'uvalidate-page-error');
        check('FRM-3: with the debug setting on, the entry carries the message',
            count($errs) === 1 && isset($errs[0][1]['detail']) && $errs[0][1]['detail'] === 'the settings could not be read');
        $fl = $faultsOf($m);
        check('FRM-3: the throw is counted at UniversalValidator::runPageHook (got ' . json_encode($fl) . ')',
            count($fl) === 1 && ($fl[0]['UniversalValidator::runPageHook|RuntimeException'] ?? 0) === 1);
    }

    // ---- camera scan buttons: the page config (php/CodeScanner.php) ----
    // The rules' "scan" votes stay on the server; the page gets scanFields
    // (field => mode, separator) and scanner (asset URLs) only where a field
    // has a button, and nothing new where none has.
    {
        $camDict = [
            'record_id' => ['field_type' => 'text', 'field_annotation' => '', 'form_name' => 'f'],
            'sid'       => ['field_type' => 'text', 'field_annotation' => '@UVALIDATE', 'form_name' => 'f'],
            'rack'      => ['field_type' => 'notes', 'field_annotation' => '@UVALIDATE={"type":"pooled","idLengths":[9]}', 'form_name' => 'f'],
            'tubes'     => ['field_type' => 'text', 'field_annotation' => '@UVALIDATE={"type":"pooled","idLengths":[9],"keepChars":","}', 'form_name' => 'f'],
            'off'       => ['field_type' => 'text', 'field_annotation' => '@UVALIDATE={"scan":false}', 'form_name' => 'f'],
            'ask'       => ['field_type' => 'text', 'field_annotation' => '@UVALIDATE={"scan":true}', 'form_name' => 'f'],
            'plain'     => ['field_type' => 'text', 'field_annotation' => '', 'form_name' => 'f'],
            'elsewhere' => ['field_type' => 'text', 'field_annotation' => '@UVALIDATE', 'form_name' => 'other_form'],
        ];
        $pageCfg = function ($m, $survey = false) {
            ob_start();
            if ($survey) $m->redcap_survey_page_top(149, '2', 'f', 351, null, 'h', null, 1);
            else $m->redcap_data_entry_form_top(149, '2', 'f', 351, null, 1);
            $html = ob_get_clean();
            if (!preg_match('#application/json" id="inspire-validator-config">(.*?)</script>#s', $html, $mm)) return null;
            return json_decode($mm[1], true);
        };
        $m = newModule([], $camDict, [], 149);
        $cfg = $pageCfg($m);
        $sf = $cfg['scanFields'] ?? null;
        check('camera: a bare @UVALIDATE Text field reads one code', is_array($sf) && ($sf['sid'] ?? null) === ['mode' => 'single']);
        check('camera: a pooled Notes field reads several, a line break between them', ($sf['rack'] ?? null) === ['mode' => 'multiple', 'separator' => "\n"]);
        check('camera: a pooled Text field that keeps commas gets a space between codes', ($sf['tubes'] ?? null) === ['mode' => 'multiple', 'separator' => ' ']);
        check('camera: "scan":false has no button, "scan":true has one', !isset($sf['off']) && isset($sf['ask']));
        check('camera: a field with no rule, and one on another form, have none', !isset($sf['plain']) && !isset($sf['elsewhere']));
        $sc = $cfg['scanner'] ?? null;
        check('camera: the page names the decoder and its .wasm, each with a ?v= stamp',
            is_array($sc) && isset($sc['decoder'], $sc['wasm'])
            && strpos($sc['decoder'], '/x/js/vendor/zxing-wasm/zxing-reader.js?v=') === 0
            && strpos($sc['wasm'], '/x/js/vendor/zxing-wasm/zxing_reader.wasm?v=') === 0);
        $carries = false;
        foreach ($cfg['rules'] as $r) {
            if (array_key_exists('scan', $r)) $carries = true;
            foreach ($r['branches'] ?? [] as $b) if (array_key_exists('scan', $b)) $carries = true;
        }
        check('camera: no rule on the page carries its own "scan" (a server key)', !$carries);
        $cfg = $pageCfg($m, true);
        check('camera: a survey page gets the same buttons (D3)', isset($cfg['scanFields']['sid'], $cfg['scanFields']['rack'], $cfg['scanner']['decoder']));

        // the project setting hides the buttons except where a rule asks
        $m = newModule([], $camDict, [], 149, false, ['log-values' => '', 'camera-scan-hide-all' => true]);
        $cfg = $pageCfg($m);
        check('camera: hide-all leaves only the field whose rule asks', array_keys($cfg['scanFields'] ?? []) === ['ask']);
        $m = newModule([], $camDict, [], 149, false, ['log-values' => '', 'camera-scan-hide-all' => '1']);
        check('camera: hide-all read as "1" too', array_keys($pageCfg($m)['scanFields'] ?? []) === ['ask']);
        // every form a ticked box arrives in (review 2026-12-04, mutants P15 and P15b)
        foreach ([[1, 'integer 1'], ['true', 'string "true"']] as $c) {
            $m = newModule([], $camDict, [], 149, false, ['log-values' => '', 'camera-scan-hide-all' => $c[0]]);
            check('camera: hide-all read as ' . $c[1] . ' too', array_keys($pageCfg($m)['scanFields'] ?? []) === ['ask']);
        }
        foreach ([[false, 'false'], ['', 'blank'], ['0', 'string "0"'], [0, 'integer 0'], ['false', 'string "false"']] as $c) {
            $m = newModule([], $camDict, [], 149, false, ['log-values' => '', 'camera-scan-hide-all' => $c[0]]);
            check('camera: hide-all ' . $c[1] . ' leaves the buttons', isset($pageCfg($m)['scanFields']['sid']));
        }
        foreach ([[true, 'true'], ['1', 'string "1"'], [1, 'integer 1'], ['true', 'string "true"']] as $c) {
            $m = newModule([], $camDict, [], 149);
            $m->systemSettings['camera-scan-disabled'] = $c[0];
            check('camera: the system setting read as ' . $c[1] . ' removes the buttons', !isset($pageCfg($m)['scanFields']));
        }
        foreach ([[false, 'false'], ['0', 'string "0"'], ['', 'blank']] as $c) {
            $m = newModule([], $camDict, [], 149);
            $m->systemSettings['camera-scan-disabled'] = $c[0];
            check('camera: the system setting ' . $c[1] . ' leaves the buttons', isset($pageCfg($m)['scanFields']['sid']));
        }

        // a deploy that lost one of the scanner's files: no button, no scanner (mutant P25)
        $m = newModule([], $camDict, [], 149);
        $dirProp = new \ReflectionProperty($m, 'scanAssetDir');
        $dirProp->setAccessible(true);
        $dirProp->setValue($m, sys_get_temp_dir() . '/uv-no-scanner-' . getmypid());
        $cfg = $pageCfg($m);
        check('camera: a missing scanner file leaves no scanFields and no scanner', is_array($cfg) && !isset($cfg['scanFields']) && !isset($cfg['scanner']) && !empty($cfg['rules']));
        // no project: no button (mutant P27)
        $sb = new \ReflectionMethod($m, 'scanButtons');
        $sb->setAccessible(true);
        $someRules = [['type' => 'single', 'fields' => ['sid']]];
        check('camera: scanButtons with no project id gives nothing', $sb->invoke(newModule([], $camDict, [], 149), $someRules, null, 'f') === []);
        check('camera: scanButtons with a project id gives the button (the same rules)', isset($sb->invoke(newModule([], $camDict, [], 149), $someRules, 149, 'f')['scanFields']['sid']));

        // the system setting turns every button off and loads nothing
        $m = newModule([], $camDict, [], 149);
        $m->systemSettings['camera-scan-disabled'] = true;
        $cfg = $pageCfg($m);
        check('camera: the system setting removes every button, "scan":true too, and names no file',
            is_array($cfg) && !isset($cfg['scanFields']) && !isset($cfg['scanner']) && !empty($cfg['rules']));

        // no button anywhere: the page carries nothing new
        $noneDict = $camDict;
        foreach ($noneDict as $k => $v) if (strpos($v['field_annotation'], '@UVALIDATE') === 0) $noneDict[$k]['field_annotation'] = '@UVALIDATE={"scan":false}';
        $cfg = $pageCfg(newModule([], $noneDict, [], 149));
        check('camera: a page with no button has no scanFields and no scanner', is_array($cfg) && !isset($cfg['scanFields']) && !isset($cfg['scanner']));

        // the dialog: the box writes "scan":false, and beats a tag on the same field
        $camRow = function ($fields, $extra = []) {
            return array_merge([
                'rule-type' => 'single', 'fields' => $fields, 'fields-csv' => '',
                'algorithm' => 'iso7064_mod37_36', 'source' => '', 'pattern' => '', 'strip' => '',
                'keep-chars' => '', 'id-lengths' => '', 'id-min-len' => '', 'id-max-len' => '',
                'expected-count' => '', 'block-save' => 'off',
            ], $extra);
        };
        $dlgDict = $camDict;
        $dlgDict['d1'] = ['field_type' => 'text', 'field_annotation' => '', 'form_name' => 'f'];
        $dlgDict['d2'] = ['field_type' => 'text', 'field_annotation' => '', 'form_name' => 'f'];
        foreach ([[true, 'bool true'], ['true', 'string "true"'], ['1', 'string "1"']] as $c) {
            $m = newModule([$camRow(['d1'], ['camera-scan-hide' => $c[0]])], $dlgDict, [], 149);
            check('camera: the dialog box (' . $c[1] . ') hides the button', !isset($pageCfg($m)['scanFields']['d1']));
        }
        $m = newModule([$camRow(['d1', 'd2'])], $dlgDict, [], 149);
        $sf = $pageCfg($m)['scanFields'] ?? [];
        check('camera: a dialog rule without the box ticked gives each of its fields a button', isset($sf['d1'], $sf['d2']));
        $m = newModule([$camRow(['d1'], ['camera-scan-hide' => ''])], $dlgDict, [], 149);
        check('camera: an unticked box leaves the button', isset($pageCfg($m)['scanFields']['d1']));
        $both = $dlgDict;
        $both['d1']['field_annotation'] = '@UVALIDATE={"when":"[record_id]=\'1\'","algorithm":"luhn"}';
        $m = newModule([$camRow(['d1'], ['camera-scan-hide' => true])], $both, [], 149);
        $cfg = $pageCfg($m);
        $branched = false;
        foreach ($cfg['rules'] as $r) if (($r['fields'] ?? null) === ['d1'] && !empty($r['branches'])) $branched = true;
        check('camera: a ticked dialog rule beside a tag on one field: branches, and no button (false wins)',
            $branched && !isset($cfg['scanFields']['d1']));
        $m = newModule([$camRow(['d1'], ['rule-type' => 'pooled', 'camera-scan-hide' => true, 'id-lengths' => '9'])], $dlgDict, [], 149);
        $flat = modeFlat([['rule-type' => 'pooled', 'fields' => ['d1'], 'algorithm' => 'iso7064_mod37_36', 'block-save' => 'off', 'id-lengths' => '9']]);
        $flat['camera-scan-hide'] = [true];   // modeFlat predates the box
        check('camera: validateSettings accepts the box on a pooled rule', $m->validateSettings($flat) === null);

        // Enter in a pooled text box (review P3-5): enterFields, with or without a button
        $enterDict = $camDict;
        $enterDict['rack_off']  = ['field_type' => 'text', 'field_annotation' => '@UVALIDATE={"type":"pooled","idLengths":[9],"scan":false}', 'form_name' => 'f'];
        $enterDict['rack_save'] = ['field_type' => 'text', 'field_annotation' => '@UVALIDATE={"type":"pooled","idLengths":[9],"enter":"save"}', 'form_name' => 'f'];
        $cfg = $pageCfg(newModule([], $enterDict, [], 149));
        $ef = $cfg['enterFields'] ?? null;
        check('camera: every pooled field gets its separator on Enter, "scan":false too; "enter":"save" and single fields do not',
            $ef === ['rack' => "\n", 'tubes' => ' ', 'rack_off' => ', '], $ef);
        check('camera: "enter":"save" keeps the button', isset($cfg['scanFields']['rack_save']) && !isset($cfg['scanFields']['rack_off']));
        $carries = false;
        foreach ($cfg['rules'] as $r) if (array_key_exists('enter', $r)) $carries = true;
        check('camera: no rule on the page carries its own "enter" (a server key)', !$carries);
        $m = newModule([], $enterDict, [], 149);
        $m->systemSettings['camera-scan-disabled'] = true;
        $cfg = $pageCfg($m);
        check('camera: the system setting removes the buttons but not Enter', !isset($cfg['scanFields']) && ($cfg['enterFields'] ?? null) === $ef);
        $cfg = $pageCfg(newModule([], $enterDict, [], 149, false, ['log-values' => '', 'camera-scan-hide-all' => true]));
        check('camera: hide-all leaves Enter as it is', ($cfg['enterFields'] ?? null) === $ef);
        $m = newModule([$camRow(['d1'], ['rule-type' => 'pooled', 'id-lengths' => '9', 'enter-saves' => true]),
                        $camRow(['d2'], ['rule-type' => 'pooled', 'id-lengths' => '9'])], $dlgDict, [], 149);
        $cfg = $pageCfg($m);
        check('camera: the dialog box "Enter saves the form" leaves Enter to REDCap on its fields only',
            !isset($cfg['enterFields']['d1']) && ($cfg['enterFields']['d2'] ?? null) === ', ' && isset($cfg['scanFields']['d1']), $cfg['enterFields'] ?? null);
        $m = newModule([$camRow(['d1'], ['enter-saves' => true])], $dlgDict, [], 149);
        $cfg = $pageCfg($m);
        check('camera: the box ticked on a single-value rule is ignored, with no warning',
            !isset($cfg['enterFields']['d1']) && !isset($cfg['scanWarnings']['d1']) && isset($cfg['scanFields']['d1']));

        // @CHARLIMIT for the page (live test 2026-12-08, check 13): REDCap 17 sets no maxlength
        $limDict = $enterDict;
        $limDict['short']    = ['field_type' => 'text', 'field_annotation' => '@UVALIDATE @CHARLIMIT=6', 'form_name' => 'f'];
        $limDict['rack_off']['field_annotation'] .= " @CHARLIMIT='40'";
        $limDict['plain']    = ['field_type' => 'text', 'field_annotation' => '@CHARLIMIT=3', 'form_name' => 'f'];
        $limDict['hidden']   = ['field_type' => 'text', 'field_annotation' => '@UVALIDATE={"scan":false} @CHARLIMIT=5', 'form_name' => 'f'];
        $cfg = $pageCfg(newModule([], $limDict, [], 149));
        $got = $cfg['charLimits'] ?? [];
        ksort($got);
        check('camera: charLimits names the limit of a button field and of an Enter-only field, nothing else',
            $got === ['rack_off' => 40, 'short' => 6]);
        $m = newModule([], $limDict, [], 149);
        $m->systemSettings['camera-scan-disabled'] = true;
        $cfg = $pageCfg($m);
        check('camera: with the buttons off for the system, the Enter field keeps its limit',
            ($cfg['charLimits'] ?? null) === ['rack_off' => 40], $cfg['charLimits'] ?? null);
        check('camera: a page with no @CHARLIMIT has no charLimits', !array_key_exists('charLimits', $pageCfg(newModule([], $enterDict, [], 149))));

        // review SR-32: a wrong "scan" is a warning on staff pages, and the rule keeps checking
        $warnDict = $camDict;
        $warnDict['typo'] = ['field_type' => 'text', 'field_annotation' => '@UVALIDATE={"scan":"yes"}', 'form_name' => 'f'];
        $warnDict['mixed'] = ['field_type' => 'text', 'field_annotation' => '@UVALIDATE={"type":"pooled","idLengths":[9],"scan":"single","enter":"Save"}', 'form_name' => 'f'];
        $cfg = $pageCfg(newModule([], $warnDict, [], 149));
        $typoRule = null;
        foreach ($cfg['rules'] as $r) if (($r['fields'] ?? null) === ['typo']) $typoRule = $r;
        check('camera: a wrong "scan" leaves the rule checking: no configuration error', is_array($typoRule) && empty($typoRule['configError']), $typoRule);
        check('camera: ...no button, and a warning for the field', !isset($cfg['scanFields']['typo'])
            && strpos($cfg['scanWarnings']['typo'][0] ?? '', '"scan" must be') !== false, $cfg['scanWarnings'] ?? null);
        check('camera: a wrong word and a wrong "enter" on one field: two warnings, no button, Enter is REDCap\'s',
            count($cfg['scanWarnings']['mixed'] ?? []) === 2 && !isset($cfg['scanFields']['mixed']) && !isset($cfg['enterFields']['mixed']), $cfg['scanWarnings'] ?? null);
        $cfg = $pageCfg(newModule([], $warnDict, [], 149), true);
        check('camera: a survey page gets no warning', is_array($cfg) && !isset($cfg['scanWarnings']) && isset($cfg['scanFields']['sid']));
        $m = newModule([], $warnDict, [], 149);
        $m->systemSettings['camera-scan-disabled'] = true;
        check('camera: the warnings show with the buttons off for the system too', isset($pageCfg($m)['scanWarnings']['typo']));

        // review SR-9: the project's wording (camera-scan-text)
        $words = '{"FR":{"engine.button":"Scanner"},"default":{"camera.close":"Shut"}}';
        $cfg = $pageCfg(newModule([], $camDict, [], 149, false, ['log-values' => '', 'camera-scan-text' => $words]));
        check('camera: the project wording goes to the page, language ids lower-cased',
            ($cfg['scannerText'] ?? null) === ['fr' => ['engine.button' => 'Scanner'], 'default' => ['camera.close' => 'Shut']] && !isset($cfg['scannerTextProblems']),
            $cfg['scannerText'] ?? null);
        $cfg = $pageCfg(newModule([], $camDict, [], 149, false, ['log-values' => '', 'camera-scan-text' => '{"fr":{"engine.button":"Scanner","engine.nope":"X"}}']));
        check('camera: a key it refuses is named in scannerTextProblems, the rest still sent',
            ($cfg['scannerText'] ?? null) === ['fr' => ['engine.button' => 'Scanner']] && count($cfg['scannerTextProblems'] ?? []) === 1);
        $cfg = $pageCfg(newModule([], $camDict, [], 149, false, ['log-values' => '', 'camera-scan-text' => '{"fr":{"engine.button":"Scanner","engine.nope":"X"}}']), true);
        check('camera: a survey page gets the wording but not its problems, which are for the project\'s designers (review P3W-20)',
            ($cfg['scannerText'] ?? null) === ['fr' => ['engine.button' => 'Scanner']] && !isset($cfg['scannerTextProblems']), $cfg['scannerTextProblems'] ?? null);
        $cfg = $pageCfg(newModule([], $camDict, [], 149));
        check('camera: no wording set: no scannerText', is_array($cfg) && !isset($cfg['scannerText']) && !isset($cfg['scannerTextProblems']));
        $cfg = $pageCfg(newModule([], $noneDict, [], 149, false, ['log-values' => '', 'camera-scan-text' => $words]));
        check('camera: a page with no button gets no wording', is_array($cfg) && !isset($cfg['scannerText']));
        $flat = modeFlat([['rule-type' => 'single', 'fields' => ['d1'], 'algorithm' => 'iso7064_mod37_36', 'block-save' => 'off']]);
        $m = newModule([], $dlgDict, [], 149);
        $flat['camera-scan-text'] = $words;
        check('camera: validateSettings accepts sound wording', $m->validateSettings($flat) === null);
        $flat['camera-scan-text'] = '{"fr":{"scanner.titleOne":"Scanner un code"}}';
        $msg = $m->validateSettings($flat);
        check('camera: validateSettings refuses a text that drops a placeholder, naming it',
            is_string($msg) && strpos($msg, 'camera-scan-text') !== false && strpos($msg, '{field}') !== false, $msg);
        $flat['camera-scan-text'] = '{not json';
        check('camera: validateSettings refuses wording that is not JSON', is_string($m->validateSettings($flat)));
        $flat['camera-scan-text'] = '';
        check('camera: validateSettings accepts blank wording', $m->validateSettings($flat) === null);
    }

    echo sprintf("hook_php: %d checks, %d failure(s)\n", $n, $fail);
    exit($fail === 0 ? 0 : 1);
}
