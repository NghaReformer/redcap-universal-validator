<?php
/**
 * tests/mysql/support/counter_worker.php — one of the requests that save at
 * the same moment in tests/mysql/cases/counter.php.
 *
 * Each worker opens its own connection, waits at the start line (a file the
 * case writes once every worker is up), then numbers its records one after
 * another through CounterAssigner, as a save does. It prints one line,
 * RESULT {json}, with what each call answered; every other line is ignored.
 *
 * Arguments: schema, worker number, records, mode (plain | key | strata | adopt | retire),
 *            start-line file, ready file.
 * Connection: the UV_DB_* variables run.php reads.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../../../php/Autoload.php';
\INSPIRE\UniversalValidator\Autoload::register();
require_once __DIR__ . '/bootstrap.php';

use INSPIRE\UniversalValidator\Scan\CounterAssigner;
use INSPIRE\UniversalValidator\Scan\CounterStore;

list(, $schema, $worker, $count, $mode, $startFile, $readyFile) = $argv;
$worker = (int) $worker;
$count = (int) $count;

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$pass = getenv('UV_DB_PASS');
$conn = uv_connect(getenv('UV_DB_HOST') ?: '127.0.0.1', getenv('UV_DB_USER') ?: 'root', $pass === false ? '' : $pass,
    $schema, (int) (getenv('UV_DB_PORT') ?: 3306));
$iso = getenv('UV_DB_ISOLATION');
if ($iso !== false && in_array(strtoupper(trim($iso)), ['READ COMMITTED', 'REPEATABLE READ', 'SERIALIZABLE'], true)) {
    $conn->query('SET SESSION TRANSACTION ISOLATION LEVEL ' . strtoupper(trim($iso)));
}

$assigner = new CounterAssigner(new CounterStore(new MysqliDb($conn)), str_repeat('k', 40));
file_put_contents($readyFile . '.' . $worker, '1');
$deadline = microtime(true) + 30;
while (!is_file($startFile) && microtime(true) < $deadline) usleep(2000);

$out = [];
for ($i = 1; $i <= $count; $i++) {
    $at = ['pid' => 990, 'record' => 'w' . $worker . '-' . $i, 'event' => 0, 'instance' => 0,
           'stratum' => [], 'key' => null, 'marks' => [], 'username' => 'u' . $worker, 'source' => CounterStore::SOURCE_SAVE];
    if ($mode === 'key') $at['key'] = ['P-' . $i];                       // every worker screens the same people
    if ($mode === 'strata') $at['stratum'] = ['dag' => ($i % 2) ? 'site_a' : 'site_b'];
    $spec = ['counter' => 'screen_seq', 'from' => 1, 'distinct' => null, 'caseSensitive' => false];
    if ($mode === 'adopt') {
        // Every worker's record i shows the number i the field held before the counter.
        $spec = ['counter' => 'adopt_seq', 'adoptBelow' => function () { return 100; },
            'parse' => function ($t) { return ctype_digit($t) ? (int) $t : null; }] + $spec;
        $at['value'] = (string) $i;
    }
    if ($mode === 'retire') {
        // Every worker saves the same records, whose first numbers (1 to 20) were given before they were deleted.
        $at['record'] = 'shared-' . $i;
        $at['ended'] = function (array $entry) { return $entry['seq'] !== null && $entry['seq'] <= 20 ? 'yes' : 'no'; };
    }
    // A save that finds the entry busy is saved again, as a person would.
    for ($try = 0; $try < 50; $try++) {
        try {
            $r = $assigner->settle($spec, $at + ['counted' => true, 'value' => '']);
        } catch (\Throwable $e) {
            $r = ['outcome' => 'error', 'seq' => null, 'repeatOf' => null, 'label' => null, 'why' => get_class($e) . ': ' . $e->getMessage()];
        }
        if ($r['outcome'] !== 'busy' && $r['outcome'] !== 'error') break;
        usleep(1000 + mt_rand(0, 3000));
    }
    $out[] = ['record' => $at['record'], 'outcome' => $r['outcome'], 'seq' => $r['seq'], 'repeatOf' => $r['repeatOf'],
              'tries' => $try + 1, 'why' => isset($r['why']) ? $r['why'] : null];
}
echo 'RESULT ' . json_encode($out) . "\n";
