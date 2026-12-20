<?php
// Used by tools/build_skill.py: lists the PHP files a run loads, on stderr.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
register_shutdown_function(function () { foreach (get_included_files() as $f) fwrite(STDERR, "INC $f\n"); });
