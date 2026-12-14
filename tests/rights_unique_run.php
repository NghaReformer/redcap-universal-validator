<?php
/** Copies the module into the container's own disk, then runs a test file there (the mounted folder is slow to read). */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$from = dirname(__DIR__);
$to = '/tmp/uq';
if (is_dir($to)) passthru('rm -rf ' . escapeshellarg($to));   // "cp -r" would put a second copy inside the first
mkdir($to);
foreach (['UniversalValidator.php', 'config.json', 'php', 'js', 'tests/support', 'tests/mysql', 'tests/rights_unique_world.php', 'tests/rights_unique_db.php', 'tests/rights_unique_perf.php', 'tests/rights_unique_probe.php'] as $p) {
    if (!file_exists("$from/$p")) continue;
    @mkdir(dirname("$to/$p"), 0777, true);
    passthru('cp -r ' . escapeshellarg("$from/$p") . ' ' . escapeshellarg("$to/$p"));
}
$args = array_slice($argv, 1);
while ($args && preg_match('/^UV_[A-Z_]+=/', $args[0])) putenv(array_shift($args));      // UV_KEEP_SCHEMA=... before the file
$file = array_shift($args);
passthru('php ' . escapeshellarg("$to/$file") . ' ' . implode(' ', array_map('escapeshellarg', $args)), $code);
if (is_dir("$to/tests/out_unique")) { @mkdir("$from/tests/out_unique"); passthru('cp ' . escapeshellarg("$to/tests/out_unique") . '/* ' . escapeshellarg("$from/tests/out_unique") . '/'); }
exit($code);
