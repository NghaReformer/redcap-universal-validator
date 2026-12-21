<?php
/**
 * rights_delta_in_docker.php <suite.php> [args]...: runs the named suites from a copy of the
 * worktree inside the container. A suite that loads the module many times is 50 times slower
 * on the folder Docker shares with Windows. Suites are split by "--".
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$to = '/tmp/app'; @mkdir($to);
foreach (['php', 'js', 'data', 'pages', 'tests', 'config.json', 'README.md', 'UniversalValidator.php', 'site', 'docs'] as $p) if (file_exists("/app/$p")) passthru('cp -r ' . escapeshellarg("/app/$p") . ' ' . $to);
chdir($to); $bad = 0; $run = [];
foreach (array_merge(array_slice($argv, 1), ['--']) as $a) {
    if ($a !== '--') { $run[] = $a; continue; }
    if (!$run) continue;
    $t = microtime(true); $out = []; $code = 0;
    exec('php -d memory_limit=2G ' . implode(' ', array_map('escapeshellarg', $run)) . ' 2>&1', $out, $code);
    printf("PHP %s %s: exit %d, %.0f s\n  %s\n", PHP_VERSION, implode(' ', $run), $code, microtime(true) - $t, implode("\n  ", array_slice($out, -4)));
    $bad += $code ? 1 : 0; $run = [];
}
exit($bad ? 1 : 0);
