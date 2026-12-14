<?php
/**
 * rights_required_config_php.php - every way to write @UVREQUIRED, right and
 * wrong (tag test 2026-12-12): what the rule becomes, or the message the
 * designer reads. Reuses the stubs of rights_required_php.php.
 *
 * Run:  php tests/rights_required_config_php.php [--show] [--matrix=<file>]
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$SHOW = in_array('--show', $argv, true);
$src = file_get_contents(__DIR__ . '/rights_required_php.php');
$cut = strpos($src, '    // ---- the people ---');
$src = substr($src, 0, $cut) . "\n    require __DIR__ . '/rights_required_config_cases.inc';\n}\n";
$src = str_replace('__DIR__', var_export(__DIR__, true), $src);
$tmp = sys_get_temp_dir() . '/uvrq-' . getmypid() . '.php';
file_put_contents($tmp, $src);
register_shutdown_function(function () use ($tmp) { @unlink($tmp); });
require $tmp;
