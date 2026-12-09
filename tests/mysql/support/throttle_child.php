<?php
/**
 * tests/mysql/support/throttle_child.php - one of the processes
 * tests/mysql/cases/lookup_live.php starts at once, to spend a survey
 * throttle's counter from several connections at the same time.
 *
 *   php throttle_child.php <schema> <project id> <calls> <tier> [address]
 *
 * tier: "project" (LiveLookups::surveyRateLimited, sessionless) or "full"
 * (surveyFullReadAllowed). It waits for the start time in the environment
 * variable UV_CHILD_START (Unix seconds, with a fraction), so the processes
 * begin together, makes its calls on its own connection (UV_DB_HOST,
 * UV_DB_PORT, UV_DB_USER, UV_DB_PASS) and prints one line of JSON: how many
 * calls the throttle let through and how many it refused.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/module_stub.php';

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
list(, $schema, $pid, $calls, $tier) = $argv;
if (isset($argv[5])) $_SERVER['REMOTE_ADDR'] = $argv[5];
$c = new mysqli(getenv('UV_DB_HOST') ?: '127.0.0.1', getenv('UV_DB_USER') ?: 'root', (string) getenv('UV_DB_PASS'), $schema,
    (int) (getenv('UV_DB_PORT') ?: 3306));
$c->set_charset('utf8mb4');

$m = new INSPIRE\UniversalValidator\UniversalValidator();
$m->db = new class($c) {
    private $c;
    public function __construct($c) { $this->c = $c; }
    public function query($sql, $params = array()) {
        if (!$params) return $this->c->query($sql);
        $st = $this->c->prepare($sql);
        $vals = array_map('strval', array_values($params));
        $st->bind_param(str_repeat('s', count($vals)), ...$vals);
        $st->execute();
        $r = $st->get_result();
        return $r === false ? true : $r;
    }
};

$start = (float) getenv('UV_CHILD_START');
while (microtime(true) < $start) usleep(2000);
$passed = 0;
$refused = 0;
for ($i = 0; $i < (int) $calls; $i++) {
    if ($tier === 'full') {
        $ok = uv_module_call($m, 'surveyFullReadAllowed', array((int) $pid));
    } else {
        $ok = !uv_module_call($m, 'surveyRateLimited', array((int) $pid));
    }
    if ($ok) $passed++; else $refused++;
}
echo json_encode(array('passed' => $passed, 'refused' => $refused, 'logged' => count($m->logCalls))) . "\n";
