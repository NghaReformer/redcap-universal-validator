<?php
/**
 * scan_wiring_php.php — a safeguard nothing calls is not a safeguard.
 *
 * WHY THIS FILE EXISTS. The durable scan carries roughly twelve thousand green
 * assertions and shipped with retention that never ran, a revocation that never
 * fired, an abandoned-run reaper with no caller, a detail budget that never
 * stopped storage, and no way at all to read a finding. Six of the review's
 * blocking findings are the same sentence: written, tested, never called. The
 * tests were not wrong about the behaviour; they were the ONLY thing exercising
 * it, and nothing anywhere asked whether the module itself ever did.
 *
 * docs/TESTING.md:249 already records this failure mode by name — v1.4.0
 * shipped a production-inert @UVUNIQUE with every mocked test green — and the
 * repository responded by writing a paragraph about it. This is that paragraph
 * as a test.
 *
 * WHAT IT ASSERTS. Every public method declared under php/Scan/ and in the scan
 * report layer is either called somewhere in the SHIPPED tree, or is named on
 * the allow-list below with a reason. Three failures, and the second is the one
 * that keeps the list honest:
 *
 *   INERT     a method with no production caller and no allow-list line. Wire
 *             it, delete it, or write down why it is inert.
 *   ROTTED    an allow-list line for a method that now HAS a caller. Delete the
 *             line. Without this the list would silently become a graveyard,
 *             and the next reader would trust it.
 *   GHOST     an allow-list line for a method that no longer exists. Same fix,
 *             same reason.
 *
 * THE ALLOW-LIST IS THE POINT, not the detection. Forty-nine methods are inert
 * today. None of that is news to the remediation plan — it scheduled all of it.
 * What was missing is that "this safeguard is not wired" was a property nobody
 * could see. It is now a line in a file a reviewer reads, with a wave number on
 * it, that somebody has to delete.
 *
 * DELIBERATELY CONSERVATIVE, in three ways, all of them toward the false
 * NEGATIVE — because a wiring test that cries wolf is one that gets deleted:
 *
 *   Name collisions are not resolved. `findings(` anywhere in the shipped tree
 *   counts for ScanStore::findings and SqlScanStore::findings alike. An interface and its implementations
 *   therefore stand or fall together, which is the right granularity anyway:
 *   what matters is whether the CAPABILITY is reachable.
 *
 *   A method reached only through a variable callable — call_user_func,
 *   $cb(), [$obj, 'name'] — is not detected as wired and would be reported
 *   INERT. There is no such call in the scan today; if one is added, the
 *   allow-list is where it gets written down.
 *
 *   Only public methods are examined. A private method with no caller is dead
 *   code, but it cannot be a safeguard somebody believes in.
 *
 * Run:  php tests/scan_wiring_php.php
 */

namespace {
    if (PHP_SAPI !== 'cli') {
        // A test or a tool, never a page: answer a web request with 404 and stop.
        http_response_code(404);
        exit;
    }


    $n = 0; $fail = 0;
    function check($label, $cond) {
        global $n, $fail; $n++;
        if (!$cond) { $fail++; fwrite(STDERR, "FAIL: $label\n"); }
    }

    /* =====================================================================
     * THE ALLOW-LIST
     *
     * Class::method => why it is not wired, and WHEN it will be. Every entry
     * names a wave of reports/scan-remediation-plan-2026-08-25.md, or states
     * plainly that nothing is scheduled — which is itself the finding.
     *
     * Deleting a line is how a safeguard graduates. Adding one should feel
     * expensive.
     * ===================================================================== */
    $allowed = [

        // -- scheduled for DELETION, not for wiring.
        // The six leaseSlot/releaseSlot entries that stood here are GONE, not
        // moved: wave 2 deleted the methods. This check is what noticed - an
        // allow-list that outlives its subject is how a list of known-inert
        // code turns back into a list nobody reads.

        // -- @UVCOUNTER phase 3: the catch-up job numbers an imported record
        //    whose field is blank, which is what number() does; the save hook
        //    calls settle() with the field's text.
        'CounterAssigner::number' => 'counter plan phase 3 (catch-up job); the suites call it today',

        // -- wave 7, the honest outcome.

        // -- wave 10, the safeguards. Each is dangerous before its dependency
        //    lands, which is why they are last and not first.
        //    expireAbandoned and expireValues graduated when this line of work
        //    was merged with 1.11.0, whose uvScanReapCron and
        //    uvScanExpireValuesCron call them. Wave 10 (B6) graduated
        //    purgeRuns, revokePreviews and supersedePrevious: the two crons run
        //    them through ScanMaintenance, a bounded page at a time.
        'ScanRetention::expireValues'    => 'no production caller since wave 10: the retention cron pages expireValuesPage() from a stored window; its callers are tests that want the whole sweep in one call, which can move to the page and let this go (wave 12)',
        'ScanRetention::preview'         => 'wave 10 (B6) wires it with the rest of retention',
        // ScanAuthorization::preFenceStatus stood here until ScanService::
        // statusOf() called it (H10 part 1, with review R5-1).

        // ScanAuthorization::projectionStillValid stood here until ScopeDrift::
        // check() called it for ScanService::reportOf() (H10 part 2, review
        // rv11a1-2).

        // -- WorkerSlots::renew was deleted from this list the same way. It
        //    stood under "nothing is scheduled", saying that a long batch's
        //    slot lease simply expires under the worker still using it;
        //    ScanWorker::loop now renews it once per turn and stops when the
        //    renewal is refused, because a worker that lost its slot is the
        //    excess the semaphore exists to prevent.

        // -- ScanPageView::labels, panelPrefill and isJsIdentifierPath sat here
        //    for one afternoon and were removed the same day, when the
        //    browser-client item taught pages/scan.php to call them. That is
        //    the whole mechanism: the ROTTED check insisted, and the fix was to
        //    delete three lines. Nothing else about the list is different.

        // -- ArrayScanStore moved to tests/support (QUA-3): no production code
        //    constructs it, so its seven lines (four test accessors and three
        //    "with the contract") left this list with it.

        // -- NOTHING IS SCHEDULED. These are the entries that should be
        //    uncomfortable to read. Each states what is lost by its absence.
        'ScanStore::writeManifest'      => 'no scheduled caller: production streams appendManifest() then freezeManifest(), so this is a test convenience living on the production contract',
        'SqlScanStore::writeManifest'   => 'no scheduled caller, with the contract',
        'ScanPhase::consistent'         => 'no scheduled caller: the phase/state agreement it checks is never checked',
        'UniqueFinalizer::sweep'        => 'no scheduled caller: the duplicate-group sweep runs only when a test runs it',
        'Hmac::hex'                     => 'no scheduled caller: a hex rendering nothing renders',

        // -- SCHEDULED for 2.5.0 phase 1 (reports/count-near-arith-plan-2026-10-30.md).
        'LookupIndex::compositeCandidates' => 'phase 1: the @UVUNIQUE "max" count reads a stratum through it',
    ];

    /* =====================================================================
     * Discovery
     * ===================================================================== */

    /** The classes this test governs: the durable scan and its report layer. */
    function uv_declaration_files() {
        $root = dirname(__DIR__);
        $out = glob($root . '/php/Scan/*.php');
        foreach (['ScanCapabilities', 'ScanColumns', 'ScanDimensions', 'ScanPageView',
                  'FindingSink'] as $f) {
            $p = $root . '/php/' . $f . '.php';
            if (is_file($p)) $out[] = $p;
        }
        sort($out);
        return $out;
    }

    /**
     * The SHIPPED tree, which is the only place a call counts.
     *
     * tests/ is excluded because "its only callers are tests" is the exact
     * condition being detected. tools/ is excluded because it holds untracked
     * scratch scripts: including it hid six dead methods behind files that are
     * not in `git ls-files` and never run anywhere.
     */
    function uv_call_site_files() {
        $root = dirname(__DIR__);
        $out = [$root . '/UniversalValidator.php'];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(
                $root . '/php', \FilesystemIterator::SKIP_DOTS)) as $f) {
            if (substr($f->getFilename(), -4) === '.php') $out[] = $f->getPathname();
        }
        foreach (glob($root . '/pages/*.php') as $f) $out[] = $f;
        foreach (glob($root . '/js/*.js') as $f) $out[] = $f;
        sort($out);
        return $out;
    }

    /**
     * Public methods declared in one file, by the tokenizer.
     *
     * NOT preg_match('/public function (\w+)/'). Interface stubs carry no
     * visibility keyword at all — public is the default — and six of the dead
     * methods live on ScanStore, which is an interface. A regex for the word
     * "public" would have missed exactly the ones that matter, and this whole
     * file would have been a comfortable green.
     *
     * @return array<int,array{class:string, method:string, line:int}>
     */
    function uv_public_methods($file) {
        $t = [];
        foreach (token_get_all(file_get_contents($file)) as $tok) {
            if (is_array($tok)) {
                if ($tok[0] === T_WHITESPACE) continue;
                $t[] = [$tok[0], $tok[1], $tok[2]];
            } else {
                $t[] = [$tok, $tok, 0];
            }
        }
        $out = [];
        $class = '';
        for ($i = 0, $c = count($t); $i < $c; $i++) {
            $id = $t[$i][0];
            if (($id === T_CLASS || $id === T_INTERFACE || $id === T_TRAIT)
                    && isset($t[$i + 1]) && $t[$i + 1][0] === T_STRING
                    && !($i > 0 && $t[$i - 1][0] === T_NEW)) {
                $class = $t[$i + 1][1];
                continue;
            }
            if ($id !== T_FUNCTION) continue;
            $j = $i + 1;
            if (isset($t[$j]) && $t[$j][0] === '&') $j++;               // function &foo()
            if (!isset($t[$j]) || $t[$j][0] !== T_STRING) continue;      // a closure names nothing
            $name = $t[$j][1];
            // Backwards past the modifiers and the docblock for a visibility
            // keyword. Finding none means public, which is the case that
            // matters: that is how an interface declares every one of its
            // methods.
            $vis = 'public';
            for ($k = $i - 1; $k >= 0; $k--) {
                $m = $t[$k][0];
                if ($m === T_STATIC || $m === T_FINAL || $m === T_ABSTRACT
                        || $m === T_COMMENT || $m === T_DOC_COMMENT) continue;
                if ($m === T_PUBLIC)    { $vis = 'public';    break; }
                if ($m === T_PRIVATE)   { $vis = 'private';   break; }
                if ($m === T_PROTECTED) { $vis = 'protected'; break; }
                break;
            }
            if ($vis !== 'public') continue;
            if (strpos($name, '__') === 0) continue;   // constructors and magic
            if ($class === '') continue;               // a plain function is not a method
            $out[] = ['class' => $class, 'method' => $name, 'line' => $t[$j][2]];
        }
        return $out;
    }

    /**
     * The shipped tree with its PROSE removed.
     *
     * A comment that names a method is not a call to it, and this codebase's
     * comments name methods constantly - they are how it records why a thing
     * exists and what it replaced. Searching raw file text made the sentence
     * "ScanRetention::purgeRuns() removed those AND the findings" read as a
     * call site, so a method could be marked wired by the very comment
     * explaining that nothing calls it. Strings go too: a method name inside a
     * message is not a call either.
     */
    function uv_code_only($file) {
        $out = '';
        foreach (token_get_all(file_get_contents($file)) as $tok) {
            if (is_array($tok)) {
                if ($tok[0] === T_COMMENT || $tok[0] === T_DOC_COMMENT) continue;
                if ($tok[0] === T_CONSTANT_ENCAPSED_STRING) continue;
                if ($tok[0] === T_ENCAPSED_AND_WHITESPACE) continue;
                $out .= $tok[1];
            } else {
                $out .= $tok;
            }
        }
        return $out;
    }

    /** Is this method name invoked anywhere in the shipped tree? */
    function uv_is_called($name, $corpus) {
        return (bool) preg_match('/(->|::)\s*' . preg_quote($name, '/') . '\s*\(/', $corpus);
    }

    /**
     * The three failure lists, computed rather than asserted, so the checks
     * below can drive it over synthetic inputs and prove it can go red.
     *
     * @param array $declared  ['Class::method' => line-label]
     * @param array $wired     ['Class::method' => bool]
     * @param array $allowed   ['Class::method' => reason]
     */
    function uv_wiring_report(array $declared, array $wired, array $allowed) {
        $inert = []; $rotted = []; $ghosts = [];
        foreach ($declared as $key => $label) {
            if (!empty($wired[$key])) {
                if (isset($allowed[$key])) $rotted[] = $label;
                continue;
            }
            if (!isset($allowed[$key])) $inert[] = $label;
        }
        foreach (array_keys($allowed) as $key) {
            if (!isset($declared[$key])) $ghosts[] = $key;
        }
        sort($inert); sort($rotted); sort($ghosts);
        return ['inert' => $inert, 'rotted' => $rotted, 'ghosts' => $ghosts];
    }

    $declFiles = uv_declaration_files();
    $siteFiles = uv_call_site_files();
    $corpus = '';
    foreach ($siteFiles as $f) $corpus .= uv_code_only($f) . "\n";

    $declared = []; $wired = []; $where = [];
    foreach ($declFiles as $f) {
        foreach (uv_public_methods($f) as $m) {
            $key = $m['class'] . '::' . $m['method'];
            $declared[$key] = $key . '   (' . basename($f) . ':' . $m['line'] . ')';
            $where[$key] = $f;
            if (!isset($wired[$key])) $wired[$key] = uv_is_called($m['method'], $corpus);
        }
    }

    /* =====================================================================
     * W-01  the analysis is looking at something
     *
     * Both directions of a broken corpus are loud — an empty call-site corpus
     * makes every method inert, and a corpus that wrongly included tests/ makes
     * every allow-list entry rotted — but a test whose evidence is implicit is
     * how this repository got here, so it is stated.
     * ===================================================================== */
    {
        check('W-01: the durable scan is under examination', count($declFiles) >= 20);
        check('W-01: and so is the report layer',
            (bool) preg_grep('~ScanPageView\.php$~', array_map(function ($p) {
                return str_replace('\\', '/', $p); }, $declFiles)));
        check('W-01: public methods were found in numbers', count($declared) >= 150);
        check('W-01: the call-site corpus is the shipped tree', count($siteFiles) >= 25);
        check('W-01: it does NOT include the tests', !preg_grep('~/tests/~',
            array_map(function ($p) { return str_replace('\\', '/', $p); }, $siteFiles)));
        check('W-01: nor the scratch tools', !preg_grep('~/tools/~',
            array_map(function ($p) { return str_replace('\\', '/', $p); }, $siteFiles)));

        // Positive controls: methods the module unquestionably calls. If these
        // read as unwired the matcher is broken, and every other answer here is
        // noise.
        check('W-01: a method the service calls reads as wired',
            uv_is_called('claim', $corpus) && uv_is_called('commitBatch', $corpus));
        check('W-01: and one the page calls', uv_is_called('scanScope', $corpus));
        // Negative control: a name nothing anywhere calls must read as unwired,
        // or the matcher answers true for everything.
        check('W-01: an invented name reads as unwired',
            !uv_is_called('thisMethodDoesNotExistAnywhere', $corpus));
    }

    /* =====================================================================
     * W-02  the report itself can go red, in all three directions
     *
     * Driven over synthetic inputs, because the tree is green by construction:
     * the allow-list was populated from it. Without this, W-03 would pass on a
     * report function that returned three empty arrays.
     * ===================================================================== */
    {
        $decl = ['A::wired' => 'A::wired', 'A::inert' => 'A::inert', 'A::known' => 'A::known'];
        $wire = ['A::wired' => true, 'A::inert' => false, 'A::known' => false];

        $r = uv_wiring_report($decl, $wire, ['A::known' => 'documented']);
        check('W-02: an undocumented method with no caller is INERT', $r['inert'] === ['A::inert']);
        check('W-02: a documented one is not', $r['rotted'] === [] && $r['ghosts'] === []);

        $r2 = uv_wiring_report($decl, $wire, ['A::known' => 'documented', 'A::wired' => 'stale']);
        check('W-02: an allow-list line for a method that acquired a caller is ROTTED',
            $r2['rotted'] === ['A::wired']);

        $r3 = uv_wiring_report($decl, $wire, ['A::known' => 'documented', 'A::gone' => 'stale']);
        check('W-02: an allow-list line for a method that no longer exists is a GHOST',
            $r3['ghosts'] === ['A::gone']);

        $r4 = uv_wiring_report($decl, $wire, []);
        check('W-02: an empty allow-list reports every inert method, so the list is load-bearing',
            $r4['inert'] === ['A::inert', 'A::known']);
    }

    /* =====================================================================
     * W-03  the shipped tree agrees with the allow-list
     * ===================================================================== */
    {
        $r = uv_wiring_report($declared, $wired, $allowed);

        if ($r['inert']) {
            fwrite(STDERR, "  public methods with no caller in the shipped tree, and no allow-list line:\n    "
                . implode("\n    ", $r['inert'])
                . "\n  Wire it, delete it, or add a line to \$allowed saying which wave will.\n");
        }
        check('W-03: every inert scan method is either wired or written down', $r['inert'] === []);

        if ($r['rotted']) {
            fwrite(STDERR, "  allow-list lines for methods that NOW HAVE a caller - delete these lines:\n    "
                . implode("\n    ", $r['rotted']) . "\n");
        }
        check('W-03: no allow-list line outlived the reason it was written', $r['rotted'] === []);

        if ($r['ghosts']) {
            fwrite(STDERR, "  allow-list lines for methods that no longer exist - delete these lines:\n    "
                . implode("\n    ", $r['ghosts']) . "\n");
        }
        check('W-03: no allow-list line names a method that is gone', $r['ghosts'] === []);

        // Every line carries a reason somebody wrote, not a placeholder. A list
        // of bare names would be a suppression file, which is the failure mode
        // this replaces.
        $unexplained = [];
        foreach ($allowed as $key => $why) {
            if (!is_string($why) || strlen($why) < 20) $unexplained[] = $key;
        }
        check('W-03: every allow-list line explains itself', $unexplained === []);
    }

    /* =====================================================================
     * W-05  every scan verb the framework will route is one the module answers
     *
     * Three lists name the scan's AJAX verbs: config.json's auth-ajax-actions
     * (the framework's gate), the in_array() behind redcap_module_ajax() (the
     * module's second gate) and the `$action === '...'` branches of
     * scanAction(). A verb added to two of them reads as "unknown action" or
     * is refused by the framework before the module sees it. The module's
     * source is the class and the traits that hold those two (QUA-2).
     * ===================================================================== */
    {
        $cfg = json_decode((string) file_get_contents(dirname(__DIR__) . '/config.json'), true);
        $src = '';
        foreach (['UniversalValidator.php', 'php/LiveLookups.php', 'php/ScanRuns.php'] as $f) {
            $src .= (string) file_get_contents(dirname(__DIR__) . '/' . $f);
        }
        $auth = is_array($cfg) && isset($cfg['auth-ajax-actions']) ? $cfg['auth-ajax-actions'] : [];
        $open = is_array($cfg) && isset($cfg['no-auth-ajax-actions']) ? $cfg['no-auth-ajax-actions'] : [];
        $declared = array_values(array_filter($auth, function ($a) { return strpos($a, 'scan-') === 0; }));
        $gate = [];
        if (preg_match("~if \\(in_array\\(\\\$action, \\[([^\\]]*'scan-[^\\]]*)\\], true\\)\\)~", $src, $m)) {
            preg_match_all("~'([a-z-]+)'~", $m[1], $g);
            $gate = $g[1];
        }
        preg_match_all("~\\\$action === '(scan-[a-z-]+)'~", $src, $b);
        $branches = array_values(array_unique($b[1]));
        sort($declared); sort($gate); sort($branches);
        check('W-05: the scan verbs config.json routes are the ones redcap_module_ajax() lets through',
            $declared !== [] && $declared === $gate);
        check('W-05: and scanAction() answers each of them', $branches === $declared);
        check('W-05: the report read is one of them', in_array('scan-findings', $declared, true));
        check('W-05: no scan verb is open to a caller REDCap has not signed in',
            !preg_grep('~^scan-~', $open));
    }

    /* =====================================================================
     * W-06  every suite in tests/ is one CI runs
     *
     * .github/workflows/parity.yml names each suite on its own line, so a
     * new suite is not run until somebody adds it there. Wave 11 shipped
     * three that nothing ran (the findings panel, the export and the reason
     * bits): green on the machine that wrote them and checked nowhere else.
     * A suite no workflow names is a safeguard nothing calls.
     *
     * Review rv11b1-6: the check matched any text in the workflow files, so a
     * suite named only in a YAML comment, a step name or a shell comment
     * counted as run. It now reads only the commands of `run:` keys, inline
     * or as a block, with comments taken off, and it covers the mutation
     * runners (tests/*_mutations.py) as well as the suites.
     * ===================================================================== */
    {
        /**
         * The commands a workflow runs: the value of every `run:` key, inline
         * or a `|` / `>` block (the lines indented deeper than the key), each
         * line with its comment removed. A `#` starts a comment at the start
         * of a line or after a space, in YAML and in the shell alike.
         */
        function uv_workflow_commands($yaml) {
            $lines = preg_split('/\r\n|\n|\r/', (string) $yaml);
            $out = [];
            $block = null;   // the key's indent while inside a block run
            foreach ($lines as $line) {
                if ($block !== null) {
                    if (trim($line) === '') continue;
                    if (strlen($line) - strlen(ltrim($line, ' ')) > $block) {
                        $out[] = $line;
                        continue;
                    }
                    $block = null;
                }
                if (!preg_match('/^( *)(?:- +)?run: *(.*)$/', $line, $m)) continue;
                $value = $m[2];
                if (preg_match('/^[|>][+-]?[0-9]?\s*(?:#.*)?$/', $value)) {
                    $block = strlen($m[1]) + (strpos(ltrim($line, ' '), '-') === 0 ? 2 : 0);
                    continue;
                }
                $out[] = $value;
            }
            foreach ($out as $i => $c) $out[$i] = preg_replace('/(^|\s)#.*$/', '', $c);
            return implode("\n", $out) . "\n";
        }
        /** The suites whose file names no workflow command runs as tests/<name>. */
        function uv_unrun_suites(array $names, $workflows) {
            $commands = uv_workflow_commands($workflows);
            $out = [];
            foreach ($names as $b) {
                if (!preg_match('~tests/' . preg_quote($b, '~') . '(?![\w.])~', $commands)) $out[] = $b;
            }
            sort($out);
            return $out;
        }
        $root = dirname(__DIR__);
        $wf = '';
        foreach (glob($root . '/.github/workflows/*.yml') as $f) $wf .= file_get_contents($f) . "\n";
        $suites = array_map('basename', array_merge(glob($root . '/tests/*_php.php'), glob($root . '/tests/*_js.cjs'),
            glob($root . '/tests/*_mutations.py')));
        check('W-06: the suites and the workflows were found', count($suites) >= 50 && $wf !== '');
        check('W-06: the mutation runners are among them',
            in_array('exists_where_mutations.py', $suites, true) && in_array('temporal_mutations.py', $suites, true));
        $unrun = uv_unrun_suites($suites, $wf);
        if ($unrun) {
            fwrite(STDERR, "  suites in tests/ that no workflow runs - add them to .github/workflows/parity.yml:\n    "
                . implode("\n    ", $unrun) . "\n");
        }
        check('W-06: every suite in tests/ is run by a workflow', $unrun === []);
        check('W-06 (control): a suite the workflow text does not name is reported',
            uv_unrun_suites(['a_js.cjs', 'b_php.php'], "run: node tests/a_js.cjs\n") === ['b_php.php']);
        check('W-06 (control): and a longer name does not count for a shorter one',
            uv_unrun_suites(['a_php.php'], "run: php tests/a_php.php.bak\n") === ['a_php.php']);
        // rv11b1-6: the reviewer's case, a suite named only in a comment.
        $yaml = "jobs:\n  j:\n    steps:\n"
              . "      # php tests/c_php.php is left out for now\n"
              . "      - name: runs tests/d_php.php in its name only\n"
              . "        run: php tests/a_php.php  # and tests/e_php.php in a trailing comment\n"
              . "      - run: |\n"
              . "          php tests/b_php.php\n"
              . "          # php tests/f_php.php\n"
              . "\n"
              . "          python3 tests/g_mutations.py\n"
              . "        env:\n"
              . "          NOTE: tests/h_php.php\n"
              . "      - name: x\n"
              . "        run: >-\n"
              . "          node tests/i_js.cjs\n";
        check('W-06 (control): only run commands count, never a YAML comment, a step name, a shell comment or another key',
            uv_unrun_suites(['a_php.php', 'b_php.php', 'c_php.php', 'd_php.php', 'e_php.php', 'f_php.php',
                             'g_mutations.py', 'h_php.php', 'i_js.cjs'], $yaml)
            === ['c_php.php', 'd_php.php', 'e_php.php', 'f_php.php', 'h_php.php']);
        check('W-06 (control): a comment character inside a word is not a comment',
            uv_unrun_suites(['a_php.php'], "run: php tests/a_php.php --tag=x#1\n") === []);
    }

    /* =====================================================================
     * W-04  the scale of it, stated once
     *
     * Not a pass/fail on the number - it will fall as the waves land, and a
     * test that has to be edited every time is a test that gets edited without
     * being read. It is printed so the count is in the CI log rather than in a
     * report nobody opens.
     * ===================================================================== */
    {
        $inert = count($allowed);
        check('W-04: the inert surface is documented rather than discovered', $inert > 0);
        echo "  " . $inert . " public scan methods are inert today, each with a written reason\n";
    }

    echo "scan_wiring_php: $n checks, $fail failure(s)\n";
    exit($fail ? 1 : 0);
}
