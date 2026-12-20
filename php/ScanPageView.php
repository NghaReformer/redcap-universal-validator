<?php
/**
 * ScanPageView — the validation scan page's output helpers.
 *
 * These lived as namespace-level functions inside pages/scan.php. That made the
 * page impossible to test with more than one scenario in a process: PHP has no
 * function_exists guard on a bare declaration, so a second include is a fatal
 * redeclare, and pages/scan.php has never had a single test. Hosting them on a
 * class in php/ — require_once'd from UniversalValidator.php alongside the other
 * four helpers — makes the page includable as many times as a test needs, and
 * makes the escaping and the CSV quoting directly testable on their own.
 *
 * Presentation only. Nothing here reads data, settings, or rights.
 */

namespace INSPIRE\UniversalValidator;

require_once __DIR__ . '/Faults.php';

class ScanPageView
{
    /**
     * Most violation rows the page will RENDER. The count beside it is never
     * capped, so a truncated table can never read as a smaller problem than the
     * scan actually found; the CSV always carries every row.
     */
    const TABLE_MAX = 1000;

    /** HTML-escape for interpolation into the page. */
    public static function h($s)
    {
        return htmlspecialchars(self::scrub($s), ENT_QUOTES, 'UTF-8');
    }

    /**
     * Control bytes out, in ONE place, because the screen and the file are two
     * views of the same stored value and a byte dangerous in one is dangerous in
     * the other.
     *
     * 1.8.5 added this to csv() only. The same value was therefore sanitised on
     * its way into the download and passed through RAW into the HTML table - and
     * ESC into a terminal, which is the case that motivated the CSV fix, is
     * reached just as easily by viewing the page source or copying a cell out of
     * it. Splitting the rule across two functions meant one of them was always
     * going to be forgotten; there is now nothing to forget.
     *
     * A NUL truncates the cell in several readers, SUB is end-of-file to some
     * importers, and ESC begins a terminal escape sequence. TAB, CR and LF are
     * KEPT: they are legitimate inside a quoted CSV field and inside HTML, and
     * the quoting and escaping around them contain them.
     *
     * NUL is removed by str_replace and not by the pattern: a literal \x00 in a
     * PCRE pattern is a fatal "Null byte in regex" on PHP 7.4, which is the
     * matrix leg that caught it.
     */
    public static function scrub($s)
    {
        $s = str_replace([chr(0), chr(26)], '', (string) $s);
        return preg_replace('/[\x01-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $s);
    }

    /**
     * One CSV cell: always quoted, and defused against spreadsheet formula
     * injection. Quoting is UNCONDITIONAL — README.md advertises that property,
     * so it is part of the file format, not an implementation detail. A leading
     * =, +, - or @ is what Excel and Sheets treat as a formula; prefixing an
     * apostrophe keeps the value visible and inert.
     */
    public static function csv($s)
    {
        // SCRUB FIRST, THEN LOOK. This order is the fix, and the order it
        // replaces was defended by a comment that had the causality backwards:
        // "scrubbing first could delete a control byte and expose a '=' that
        // the pre-scrub scan had already accounted for". The pre-scrub scan did
        // not account for it. It walked the leading bytes, stopped at the first
        // one not in $skip, and if that byte was a control byte it concluded
        // the cell was not a formula and added no apostrophe - and then scrub()
        // deleted exactly that byte, leaving '=' as the emitted cell's first
        // content byte. So "\x01=1+1" left here as a live =1+1, as did a
        // leading \x1B, \x1A or \x7F, and " \x01 =cmd|'/c calc'" survived the
        // leading-space handling the same way. One byte, chosen from the set
        // this module's own sanitiser is guaranteed to remove, walked through
        // the defence.
        //
        // Scrubbing first cannot hide a formula start, only reveal one: scrub()
        // removes control bytes and nothing else, so it never removes =, +, -
        // or @, and every byte it does remove is one the scan below would have
        // had to decide about anyway.
        $s = self::scrub((string) $s);
        // Excel and Sheets strip leading whitespace, tabs, carriage returns and a
        // BOM BEFORE deciding whether a cell is a formula, so inspecting byte zero
        // alone is not enough: " =cmd|'/c calc'", a tab- or CR-prefixed payload,
        // and a BOM-prefixed one all reach the formula parser. Find the first byte
        // the spreadsheet would actually look at.
        $skip = [' ', "\t", "\r", "\n", "\0", "\x0B", "\x0C"];
        $i = 0;
        $len = strlen($s);
        while ($i < $len) {
            if (in_array($s[$i], $skip, true)) { $i++; continue; }
            if (substr($s, $i, 3) === "\xEF\xBB\xBF") { $i += 3; continue; }   // UTF-8 BOM
            break;
        }
        if ($i < $len && strpos('=+-@', $s[$i]) !== false) $s = "'" . $s;
        // Control bytes were removed above, not quoted around - see scrub(),
        // which the page shares, so one stored value cannot be sanitised in the
        // download and passed through raw into the HTML table.
        return '"' . str_replace('"', '""', $s) . '"';
    }

    /**
     * The page's single refusal wording. Every early return goes through here so
     * a test can pin the exact string and the page cannot drift into two
     * different ways of saying "no".
     */
    public static function refuse($why)
    {
        echo '<div class="red" style="margin:20px;padding:10px">' . self::h($why) . '</div>';
    }

    /**
     * Why no scan runs, stated once and shared by the page and the exporter.
     *
     * The synchronous whole-project scan is WITHDRAWN, not merely discouraged.
     * It read every record id, every finding and every unique candidate into one
     * request's memory, and both entry points started that work from a GET - so
     * a refresh, a second tab or a download each launched another full pass over
     * the project with nothing serialising them. That is an availability problem
     * before it is a performance one, and no amount of guarding inside the loop
     * changes the shape.
     *
     * The rebuild plan's Task 1 required exactly this: disable the production
     * synchronous scan and the export-by-rerun control, and say plainly that the
     * durable scan is unavailable until the worker exists. A notice is the
     * honest interface for a feature that cannot keep its promise; a scan that
     * sometimes finishes is worse, because the times it does teach people to
     * trust the times it does not.
     *
     * THE WORKER EXISTS NOW (wave 12 review). The notice still said the scan
     * was being rebuilt and would come "when that lands", which was no longer
     * true of any build that shows it. It is shown whenever
     * Scan\ScanService::available() refuses, and both of its switches are off
     * by default, so it says what turns the scan on; the page prints the
     * refusal itself below it.
     */
    const UNAVAILABLE = 'The project-wide validation scan cannot be started here. It stays switched off '
        . 'until it is turned on for the server and for this project, and the reason below says what '
        . 'stops it now. Live form validation and the post-save audit are unaffected and continue to run.';

    // WHETHER A RESULT MAY BE CALLED CLEAN IS NOT DECIDED HERE ANY MORE. This
    // class held verdict(), a second implementation of that question written
    // for the withdrawn synchronous page. It had no caller in the shipped tree,
    // and it did not agree with the one that has: it knew nothing of an empty
    // scope, of a truncated report, of a cancelled or expired run. Two
    // predicates for one claim is how the claim drifts, and the one with no
    // caller is the one nobody notices drifting. Scan\ScanOutcome::derive() and
    // mayClaimClean() are the answer, for every surface.

    /**
     * How a phase reads to somebody who did not design this.
     *
     * Deliberately not the stored value. "unique-finalize" is a correct name for
     * a state machine and an alarming one for a data manager watching a progress
     * bar.
     *
     * THIS TABLE LIVES HERE AND NOWHERE ELSE. It was a literal inside
     * js/scan.js, which meant PHP and JavaScript each held half of the same
     * vocabulary and neither knew when the other changed. The page now renders
     * from this table and hands the same table to the client, so a new phase is
     * one entry rather than two edits a reviewer has to notice are a pair. The
     * recorded lesson is the v1.6.0 rounds, where the reviews kept failing on
     * callers of a shared helper that had not been converted with it.
     */
    public static function phaseLabels()
    {
        return [
            Scan\ScanPhase::PLANNING   => 'Listing the records to check',
            Scan\ScanPhase::SCANNING   => 'Checking records',
            Scan\ScanPhase::CATCH_UP   => 'Checking what changed while it ran',
            Scan\ScanPhase::UNIQUE     => 'Looking for duplicate values',
            Scan\ScanPhase::ROLLUP     => 'Building the summary',
            Scan\ScanPhase::CANCELLING => 'Stopping',
            Scan\ScanPhase::TERMINAL   => 'Finished',
        ];
    }

    /**
     * One phase, in words. An unrecognised phase falls back to its stored name:
     * a state-machine value on screen is ugly, and an empty label where the
     * phase should be is a page that looks broken.
     */
    public static function phaseLabel($phase)
    {
        $m = self::phaseLabels();
        $k = (string) $phase;
        return isset($m[$k]) ? $m[$k] : $k;
    }

    /**
     * What a finished run may be said to have achieved.
     *
     * Every one of these is a different sentence on purpose. The whole rebuild
     * exists because one word - "complete" - was used for a run that examined
     * everything and a run that examined nothing.
     */
    public static function coverageSentences()
    {
        return [
            Scan\ScanOutcome::FENCED      => 'Every record was checked, including changes made while it ran.',
            Scan\ScanOutcome::MANIFEST    => 'Every record on the opening list was checked. This server '
                                           . 'cannot prove the project did not change during the scan.',
            // NO APOSTROPHE, AND THAT IS A CONSTRAINT RATHER THAN A STYLE.
            // pages/scan.php prints this table through json_encode with
            // JSON_HEX_APOS, so an apostrophe leaves here as an escape sequence -
            // and tests/scan_page_php.php checks that the first 40 characters of
            // each sentence appear literally in the HTML. Every existing
            // sentence happens to avoid one; this one avoids it on purpose.
            //
            // EVERY WAY IN, ONE SENTENCE. It said only that no records were in
            // scope, which is false of a run whose records were all deleted.
            // It then opened "Nothing was checked", which is false of the
            // commonest of those (review R2O-1): records checked and THEN
            // deleted, whose findings stayed counted - so the panel said nothing
            // was checked above "2 findings so far". No record being left is
            // true of all three, and the findings line is accounted for in the
            // sentence that sits beside it. Since W5F-N4 a deleted record's
            // findings are closed with it, and the sentence still has to read
            // true over a run stored before that.
            Scan\ScanOutcome::EMPTY_SCOPE => 'This scan has no record left to report on: none was in '
                                           . 'scope, or every one was deleted while it ran, whether '
                                           . 'or not it had been checked. Any findings it counted '
                                           . 'are on deleted records. This result says nothing '
                                           . 'about the project.',
            Scan\ScanOutcome::COV_PARTIAL => 'Some records could not be checked. This is not a complete '
                                           . 'picture of the project.',
            Scan\ScanOutcome::COV_FAILED  => 'The scan failed, so it describes nothing.',
        ];
    }

    /**
     * The sentence for a coverage value this build does not know.
     *
     * Saying nothing would be a blank certificate over a finished run, and that
     * is the one outcome this module refuses. Naming the unrecognised value
     * gives whoever has to fix it a thread to pull. {value} is substituted by
     * both halves of the page - PHP here, JavaScript in js/scan.js - so the two
     * cannot word it differently.
     */
    const COVERAGE_UNKNOWN = 'This scan finished, but this page does not recognise the result it '
        . 'recorded ({value}). Treat it as incomplete and run it again.';

    /**
     * Stated even on a run whose coverage was complete: the report the reader
     * holds is not the report the run produced.
     */
    const DETAIL_TRUNCATED = 'Some findings were not kept, because the scan reached the limit this '
        . 'project allows.';

    /**
     * The completion sentence for one finished run, built as ONE string.
     *
     * Built rather than appended to whatever is already on screen. The client
     * used to write the coverage sentence into the node and then concatenate the
     * truncation note onto its text, so an unmapped coverage produced a sentence
     * that began with a space and had no subject.
     */
    public static function coverageSentence($coverage, $detail = null)
    {
        $m = self::coverageSentences();
        $k = (string) $coverage;
        $s = isset($m[$k]) ? $m[$k] : str_replace('{value}', $k, self::COVERAGE_UNKNOWN);
        if ((string) $detail === Scan\ScanOutcome::DETAIL_TRUNCATED) {
            $s .= ' ' . self::DETAIL_TRUNCATED;
        }
        return $s;
    }

    /**
     * Said after the coverage sentence of any finished run that is NOT
     * certified clean - every terminal run whose stored `clean` is not 1.
     *
     * The coverage sentence is about what was CHECKED and says nothing about
     * what was decided, so a run refused `clean` because a rule could not be
     * evaluated, with nothing found, read exactly as a certified run reads:
     * "Every record was checked, including changes made while it ran." beside
     * "Nothing found yet". The rule wording is used whenever the run counted
     * rule problems, because that is the reason a reader cannot see anywhere
     * else on the panel; the plain wording covers every other reason, and a
     * status that carries no decision at all gets it too.
     *
     * No apostrophes, for the reason given at STALLED.
     */
    const NOT_CERTIFIED = 'This result does not certify the project.';

    /**
     * The coverage sentence of a group-scoped run that was stopped (or
     * expired) before it proved its scope (review rv5b-2). Its coverage is
     * `partial`, whose sentence says records could not be checked - false of
     * a run stopped after checking every one, and a reader shown no counts
     * cannot tell which it was. This says what is known. No apostrophes.
     */
    const STOPPED_WITHHELD = 'This scan was stopped before it confirmed which records belong to '
                           . 'this Data Access Group, so it is not a complete picture of the group.';

    /**
     * The coverage sentence of a group-scoped run that was stopped (or
     * expired) AFTER it proved its scope (review rvfix-N2). It shows its
     * counts (rvf1-1), and the `partial` sentence under them spoke of the
     * project and said records could not be checked, which is false of a
     * run stopped while it looked for duplicates after checking every one.
     * This says the counts are the group's, as confirmed, and why the
     * result is not the whole picture. No apostrophes.
     */
    const STOPPED_PROVED = 'This scan was stopped after it confirmed which records belong to this '
                         . 'Data Access Group, so its counts are for the group. It ended before every '
                         . 'check had run, so it is not a complete picture of the group.';

    /**
     * The ending of a run an upgrade of this module ended (review W12-N4).
     * Its stored reason (Scan\ScanPromotion::ENGINE_UPGRADED) was never shown:
     * the request that ended it said so, and every status and panel after it
     * said only that the scan failed and describes nothing, which reads as a
     * broken installation. The work answer is this sentence too
     * (Scan\ScanService::ENGINE_CHANGED). No apostrophes.
     */
    const UPGRADED = 'This module was upgraded while this scan was running, and the new version judges '
                   . 'some values differently, so the scan was ended rather than finished half under each '
                   . 'version. Start a new scan.';

    /**
     * The empty-scope sentence of a group-scoped run whose records left the
     * group while it ran (review rvf1-2). EMPTY_SCOPE says none was in scope
     * or every one was deleted, and of a run whose whole group moved to
     * another group neither is true. The second is for a run where some moved
     * and the rest were deleted. No apostrophes.
     */
    const EMPTY_SCOPE_LEFT = 'This scan has no record left to report on: every record it listed moved '
                           . 'to another Data Access Group while it ran. Any findings it counted are '
                           . 'on records no longer in the group. This result says nothing about the group.';
    const EMPTY_SCOPE_LEFT_DELETED = 'This scan has no record left to report on: every record it listed '
                           . 'moved to another Data Access Group or was deleted while it ran. Any findings '
                           . 'it counted are on records no longer in the group. This result says nothing '
                           . 'about the group.';

    /**
     * The coverage half of a finished run's sentence: UPGRADED for a run an
     * upgrade of the module ended, STOPPED_WITHHELD for a withheld run that
     * was stopped or expired, STOPPED_PROVED for a group-scoped one that was
     * stopped or expired with its counts shown, EMPTY_SCOPE_LEFT or
     * EMPTY_SCOPE_LEFT_DELETED for an empty scope that records left,
     * coverageSentence() for every other. js/scan.js decides the same way.
     */
    public static function endedSentence($status)
    {
        $t = (is_array($status) && isset($status['terminal'])) ? (string) $status['terminal'] : '';
        if (!empty($status['upgraded']) && $t === Scan\ScanOutcome::FAILED) {
            return isset($status['detail']) && (string) $status['detail'] === Scan\ScanOutcome::DETAIL_TRUNCATED
                ? self::UPGRADED . ' ' . self::DETAIL_TRUNCATED : self::UPGRADED;
        }
        $stopped = ($t === Scan\ScanOutcome::CANCELLED || $t === Scan\ScanOutcome::EXPIRED);
        if (!empty($status['withheld']) && $stopped) {
            return self::STOPPED_WITHHELD;
        }
        $coverage = isset($status['coverage']) ? $status['coverage'] : '';
        $detail = isset($status['detail']) ? $status['detail'] : null;
        if ($stopped && isset($status['scope']) && $status['scope'] === 'group'
                && $coverage === Scan\ScanOutcome::COV_PARTIAL) {
            return (string) $detail === Scan\ScanOutcome::DETAIL_TRUNCATED
                ? self::STOPPED_PROVED . ' ' . self::DETAIL_TRUNCATED : self::STOPPED_PROVED;
        }
        if ($coverage === Scan\ScanOutcome::EMPTY_SCOPE && !empty($status['leftGroup'])) {
            $s = (isset($status['removed']) && (int) $status['removed'] > 0)
                ? self::EMPTY_SCOPE_LEFT_DELETED : self::EMPTY_SCOPE_LEFT;
            return (string) $detail === Scan\ScanOutcome::DETAIL_TRUNCATED ? $s . ' ' . self::DETAIL_TRUNCATED : $s;
        }
        return self::coverageSentence($coverage, $detail);
    }
    /**
     * The day a run's date rules were judged as of (W10BF-3). A durable run
     * freezes it when it is planned, so a record read after midnight is
     * judged as of the same day as the rest; a run whose rules read no clock
     * has none, and says nothing.
     */
    const JUDGED_AS_OF = 'Dates were judged as of {date}.';

    /** JUDGED_AS_OF for this status, or null. js/scan.js decides the same way. */
    public static function asOfText($status)
    {
        $d = (is_array($status) && isset($status['asOf']) && is_string($status['asOf'])) ? $status['asOf'] : '';
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/D', $d)) return null;
        return str_replace('{date}', $d, self::JUDGED_AS_OF);
    }

    const RULE_PROBLEM  = '1 rule could not be evaluated, so this result does not certify the '
                        . 'project.';
    const RULE_PROBLEMS = '{n} rules could not be evaluated, so this result does not certify the '
                        . 'project.';

    /**
     * The not-certified sentence for this status, or null when none is owed.
     *
     * Null only for a run that is still going, and for a finished one whose
     * stored decision is exactly 1. js/scan.js decides the same way.
     *
     * NO DECISION IS "NOT CERTIFIED", AND ITS COUNTS ARE NOT COUNTS (W7-N10).
     * A run the reaper expired, and every run finished before the decision
     * was stored, has `clean` NULL and a rule-problem count of 0 that nobody
     * measured. The count is read only beside a stored 0; a run with no
     * decision gets the plain sentence whatever its counters hold.
     */
    public static function verdictText($status)
    {
        if (!is_array($status) || empty($status['terminal'])) return null;
        $c = array_key_exists('clean', $status) ? $status['clean'] : null;
        if ($c === 1 || $c === '1' || $c === true) return null;
        if (!($c === 0 || $c === '0' || $c === false)) return self::NOT_CERTIFIED;
        $n = isset($status['ruleProblems']) ? (int) $status['ruleProblems'] : 0;
        if ($n === 1) return self::RULE_PROBLEM;
        if ($n > 1) return str_replace('{n}', (string) $n, self::RULE_PROBLEMS);
        return self::NOT_CERTIFIED;
    }

    /**
     * Shown to somebody WATCHING a run that has stopped getting anywhere.
     *
     * No apostrophe anywhere in it: labels() is printed into a script block
     * with JSON_HEX_APOS, and a sentence that survives that as \u0027 is a
     * sentence somebody will one day paste into a place that does not decode it.
     */
    const STALLED = 'No progress has been recorded on this scan for {minutes} minutes. If it does '
                  . 'not move soon, stop it and start a new one, or ask your REDCap administrator '
                  . 'to check the External Modules log.';

    /**
     * Shown to somebody watching a run that NOBODY is working on (review CL-2).
     *
     * Only an open page drives a scan, and this page says closing it is safe -
     * so a quiet run with no worker is paused, not broken. It used to get
     * STALLED, which told the reader to stop it and start a new one, beside
     * the Continue button that was the right answer.
     */
    const PAUSED = 'This scan is paused: nothing has worked on it for {minutes} minutes, which is '
                 . 'what happens when the page that was running it is closed. Nothing has been '
                 . 'lost. Press Continue to carry on from where it stopped.';

    /**
     * Shown while a run sits in `cancelling`. Stop finishes a run nobody holds
     * at once (review R2O-5); one a worker held is finished by that worker's
     * next request, or by Continue - and it is never stalled, whatever its
     * clock says.
     */
    const STOPPING = 'This scan was asked to stop and has not finished stopping. Press Continue to '
                   . 'finish stopping it.';

    /**
     * The progress line, in the three parts it can have. The first stands alone
     * whenever nothing was excluded or removed, which is nearly always - and the
     * line is then exactly what it was before these existed.
     */
    const COUNT_PLAIN    = '{done} of {total} records';
    /**
     * The progress line of a FINISHED run with no record left in its total
     * (review rvf1-2): a group whose every record moved away. It read
     * "Preparing", the line of a run that has not listed its records yet.
     */
    const COUNT_NONE     = '0 records';
    const COUNT_CHECKED  = '{done} of {total} records checked';
    const COUNT_EXCLUDED = '{n} could not be checked';
    const COUNT_REMOVED  = '{n} deleted during the scan';

    /**
     * Shown in place of a findings count that does not exist.
     *
     * A run cancelled, failed or expired before its summary was built cannot
     * say how many findings it has: the uniqueness finalizer writes duplicates
     * straight into the findings table, so the stored-row counter can read
     * zero over active findings. ScanPromotion::findingsOf() answers NULL
     * there, and NULL must never be printed as "Nothing found".
     */
    const FOUND_UNKNOWN = 'Findings not counted, because the scan ended before it could total them';

    /**
     * What a run has written to the installation's tables (P10).
     *
     * One scan of a large project writes hundreds of megabytes into tables
     * every project shares, and nothing on the page said so. These read the run
     * row's own counters - finding rows stored and the bytes of the values kept
     * with them - which are NOT the findings count above: the finalizer's
     * duplicates are not in them and rows a later pass superseded still are, so
     * the line says rows, not findings. {rows} is "1 finding row" or
     * "12,345 finding rows"; {size} is "400 bytes" or "3.4 MB".
     */
    const STORED        = 'Stored: {rows}';
    const STORED_VALUES = 'Stored: {rows}, with {size} of values';

    /**
     * THE FINDINGS PANEL (B5): a finished run's report, a keyset page at a
     * time. The rows' own words are the report's (ScanReport through
     * scan-findings); these are the panel's. No apostrophes, for the reason
     * given at STALLED.
     *
     * {page} counts the pages this reader has turned, not a position in the
     * report: a keyset page has no number of its own.
     */
    const REPORT_CAPTION   = 'Findings of this scan, page {page}';
    const REPORT_LOADING   = 'Loading the findings.';
    /** {findings} is "1 finding" or "1,234 findings": the reader's whole report, unfiltered. */
    const REPORT_COUNT     = 'This report holds {findings}.';
    /** The same, when a reason (@UVJUSTIFY) stands for some of them (J3B-2). */
    const REPORT_COUNT_JUSTIFIED = 'This report holds {findings}, {justified} of them saved with a reason.';
    const REPORT_NONE      = 'This scan stored no findings.';
    const REPORT_EMPTY     = 'No findings match these filters.';
    const REPORT_NO_MORE   = 'No further findings match these filters.';
    /**
     * A page can come back empty while later pages hold matches (review
     * rv11a2-6): with two filters the server reads the first filter's key a
     * window at a time. The panel reads on a few pages, saying REPORT_LOOKING,
     * and then says REPORT_SEARCHING and leaves the next press to the reader.
     * Neither is ever "no findings".
     */
    const REPORT_LOOKING   = 'Looking further for findings that match these filters.';
    const REPORT_SEARCHING = 'Still looking: the pages read so far held no finding that matches these '
                           . 'filters, and there are more to read. Press Next page to keep looking.';
    const REPORT_RETRY     = 'Trying again shortly.';
    const REPORT_FAILED    = 'The findings of this scan could not be read just now.';
    const FILTER_ALL       = 'All';
    /**
     * The third of README's three marks of an incomplete report, said beside
     * the download (item 10): the banner and the terminal row are on the page
     * and in the file, and the suffix is in the file's name. {suffix} is the
     * run's (ScanService::incompleteMarks()), e.g. _INCOMPLETE_CANCELLED.
     */
    const REPORT_SUFFIX    = 'Its file name ends in {suffix}, so the file says it is incomplete wherever it is saved.';

    /**
     * WHICH REPORT THE PANEL OPENS ON (reviews rv11b1-1, rv11b2-1, rv11b2-5;
     * ScanService::finishedRun()). A group whose last report a whole-project
     * scan replaced has nothing left to open, and is told so rather than shown
     * an empty report. A newer run that did not complete is named beside the
     * current report, with a control that opens it ({run} and {current} are
     * run ids). A report that counts findings none of whose rows can be read
     * is never "stored no findings".
     */
    const REPORT_REPLACED      = 'A scan of the whole project has replaced the last report of this Data Access '
                               . 'Group. Start a scan of the group to see its current findings.';
    const REPORT_NEWER         = 'Scan {run} started after this one and did not complete, so this report is '
                               . 'still the current one.';
    const REPORT_SHOW_NEWER    = 'Show what scan {run} found';
    const REPORT_VIEWING_NEWER = 'This is scan {run}, which did not complete. The current report is scan {current}.';
    const REPORT_SHOW_CURRENT  = 'Show the current report';
    const REPORT_MISSING       = 'This report counts findings that could not be read now. It may have been '
                               . 'replaced since this page was opened; reload the page to open the current report.';

    /**
     * Said in the report summary of a run over one group (review rv11b1-2),
     * as the file says it after its coverage line (ScanService::GROUP_ONLY,
     * the same sentence with %s): {group} is the run's scope label, e.g.
     * "Data Access Group site_b". An unrestricted reader who watched a group
     * run to its end read "Every record was checked" above a count of the
     * group's findings, with nothing saying the other groups were not read.
     */
    const REPORT_GROUP_ONLY    = 'This scan covered {group} only, not the whole project.';

    /**
     * The download button (review rv11b1-5). It sat beside a filtered table
     * as "Download these findings as a CSV file" and gave the whole report:
     * three rows shown, 1,203 in the file. The file is the whole report, and
     * the button says so with the report's count ({findings} as the count
     * line words it); the plain form is the markup's, for a report whose
     * count is not known. The filters stay a way to read the table: a file
     * of one filter would need its own expected count and its own end check
     * (ScanService::streamFindings()), which the report's summary does not
     * give for two filters at once.
     */
    const REPORT_DOWNLOAD       = 'Download the whole report as a CSV file ({findings})';
    const REPORT_DOWNLOAD_PLAIN = 'Download the whole report as a CSV file';

    /**
     * The framework's CSRF token for the download's POST (W11F-N5), or '' when
     * the framework gives none or fails: the page then offers no download,
     * since pages/export.php answers only a POST the framework has checked.
     */
    public static function csrfToken($module)
    {
        if (!is_object($module) || !is_callable([$module, 'getCSRFToken'])) return '';
        try {
            $t = $module->getCSRFToken();
        } catch (\Throwable $e) {
            return '';
        }
        return is_string($t) ? $t : '';
    }

    /** The vocabulary the browser half renders from, so it holds no copy of its own. */
    public static function labels()
    {
        return [
            'phase'           => self::phaseLabels(),
            'coverage'        => self::coverageSentences(),
            'coverageUnknown' => self::COVERAGE_UNKNOWN,
            'truncated'       => self::DETAIL_TRUNCATED,
            'stalled'         => self::STALLED,
            'paused'          => self::PAUSED,
            'stopping'        => self::STOPPING,
            'plain'           => self::COUNT_PLAIN,
            'checked'         => self::COUNT_CHECKED,
            'excluded'        => self::COUNT_EXCLUDED,
            'removed'         => self::COUNT_REMOVED,
            'foundUnknown'    => self::FOUND_UNKNOWN,
            'stored'          => self::STORED,
            'storedValues'    => self::STORED_VALUES,
            'notCertified'    => self::NOT_CERTIFIED,
            'ruleProblem'     => self::RULE_PROBLEM,
            'ruleProblems'    => self::RULE_PROBLEMS,
            'withheld'        => Scan\ScanAuthorization::WITHHELD,
            'withheldEnded'   => Scan\ScanAuthorization::WITHHELD_ENDED,
            'stoppedWithheld' => self::STOPPED_WITHHELD,
            'stoppedProved'   => self::STOPPED_PROVED,
            'upgraded'        => self::UPGRADED,
            'emptyLeft'       => self::EMPTY_SCOPE_LEFT,
            'emptyLeftDeleted' => self::EMPTY_SCOPE_LEFT_DELETED,
            'none'            => self::COUNT_NONE,
            'asOf'            => self::JUDGED_AS_OF,
            'reportCaption'   => self::REPORT_CAPTION,
            'reportLoading'   => self::REPORT_LOADING,
            'reportCount'     => self::REPORT_COUNT,
            'reportCountJustified' => self::REPORT_COUNT_JUSTIFIED,
            'reportNone'      => self::REPORT_NONE,
            'reportEmpty'     => self::REPORT_EMPTY,
            'reportNoMore'    => self::REPORT_NO_MORE,
            'reportLooking'   => self::REPORT_LOOKING,
            'reportSearching' => self::REPORT_SEARCHING,
            'reportRetry'     => self::REPORT_RETRY,
            'reportFailed'    => self::REPORT_FAILED,
            'filterAll'       => self::FILTER_ALL,
            'reportSuffix'    => self::REPORT_SUFFIX,
            'reportReplaced'  => self::REPORT_REPLACED,
            'reportNewer'     => self::REPORT_NEWER,
            'reportShowNewer' => self::REPORT_SHOW_NEWER,
            'reportViewingNewer' => self::REPORT_VIEWING_NEWER,
            'reportShowCurrent'  => self::REPORT_SHOW_CURRENT,
            'reportMissing'   => self::REPORT_MISSING,
            'reportGroupOnly' => self::REPORT_GROUP_ONLY,
            'reportDownload'  => self::REPORT_DOWNLOAD,
            'reportDownloadPlain' => self::REPORT_DOWNLOAD_PLAIN,
        ];
    }

    /**
     * "Nothing found yet", "3 findings so far", or that they were not counted.
     *
     * A findings value that is not a number is NOT zero. It used to be cast,
     * so a status that could not count - null, or absent - read "Nothing found
     * yet", which is the most reassuring thing the line can say.
     * js/scan.js builds the same string.
     */
    public static function foundText($status)
    {
        // WITHHELD IS NOT UNCOUNTED (H10 part 1). A group-scoped run that has
        // not proved its scope carries no findings count by design, and the
        // counts line already says why; "not counted, because the scan ended"
        // would be false of a run still going.
        if (is_array($status) && !empty($status['withheld'])) return '';
        $f = (is_array($status) && array_key_exists('findings', $status)) ? $status['findings'] : null;
        if (!is_int($f) && !(is_string($f) && ctype_digit($f))) return self::FOUND_UNKNOWN;
        $f = (int) $f;
        $text = $f === 0 ? 'Nothing found yet' : ($f . ' finding' . ($f === 1 ? '' : 's') . ' so far');
        // findings saved with a reason (@UVJUSTIFY), said apart from the open ones
        $j = (is_array($status) && array_key_exists('justified', $status)) ? $status['justified'] : null;
        if (is_string($j) && ctype_digit($j)) $j = (int) $j;
        if (is_int($j) && $j > 0) $text .= ', and ' . $j . ' saved with a reason';
        return $text;
    }

    /**
     * "Stored: 12,345 finding rows, with 3.4 MB of values", or null when the
     * run has stored no row.
     *
     * A counter that is absent, not a whole number, or not above zero says
     * nothing - the line is about what IS stored, and a run that wrote nothing
     * has nothing to report. js/scan.js builds the same string.
     */
    public static function storedText($status)
    {
        $n = function ($k) use ($status) {
            if (!is_array($status) || !isset($status[$k])) return 0;
            $v = $status[$k];
            return (is_int($v) || (is_string($v) && ctype_digit($v))) ? (int) $v : 0;
        };
        $rows = $n('detailRows');
        if ($rows <= 0) return null;
        $phrase = number_format($rows) . ' finding row' . ($rows === 1 ? '' : 's');
        $bytes = $n('detailBytes');
        return $bytes > 0
            ? str_replace(['{rows}', '{size}'], [$phrase, self::sizeText($bytes)], self::STORED_VALUES)
            : str_replace('{rows}', $phrase, self::STORED);
    }

    /**
     * A byte count as a person reads it: "400 bytes", "3.4 MB".
     *
     * Binary units, one decimal, rounded half up - in WHOLE NUMBERS, so that
     * js/scan.js, which cannot share PHP's round(), lands on the same digit.
     * A value that rounds up to 1024 of a unit is said in the next one.
     */
    public static function sizeText($bytes)
    {
        $bytes = max(0, (int) $bytes);
        if ($bytes < 1024) return $bytes . ' byte' . ($bytes === 1 ? '' : 's');
        $units = ['KB', 'MB', 'GB', 'TB'];
        $i = 0;
        $div = 1024;
        $tenths = intdiv($bytes * 10 + intdiv($div, 2), $div);
        while ($tenths >= 10240 && $i < count($units) - 1) {
            $i++;
            $div *= 1024;
            $tenths = intdiv($bytes * 10 + intdiv($div, 2), $div);
        }
        return number_format(intdiv($tenths, 10)) . '.' . ($tenths % 10) . ' ' . $units[$i];
    }

    /**
     * "8 of 10 records checked; 2 could not be checked  (100%)".
     *
     * THE NUMBER BEFORE "of" IS RECORDS EXAMINED. It was every record that had
     * reached a terminal state, so a run in which no result could be stored
     * read "12 of 12 records (100%)" - true of the manifest, and read by every
     * person who saw it as true of the checking. The percentage is still the
     * share of the manifest that is SETTLED, because that is what a progress
     * bar measures and a bar that stopped short of the end would say the run
     * had not finished.
     *
     * js/scan.js builds the same string from the same templates (labels()).
     */
    public static function countsText($status)
    {
        $i = function ($k, $d = 0) use ($status) {
            return (is_array($status) && isset($status[$k])) ? (int) $status[$k] : $d;
        };
        // A group-scoped run that has not proved its scope says so in place of
        // its counts (H10 part 1), in the server's words.
        if (is_array($status) && !empty($status['withheld'])) {
            if (isset($status['withheldWhy']) && is_string($status['withheldWhy'])
                    && $status['withheldWhy'] !== '') {
                return $status['withheldWhy'];
            }
            return empty($status['terminal'])
                ? Scan\ScanAuthorization::WITHHELD : Scan\ScanAuthorization::WITHHELD_ENDED;
        }
        $total = $i('total');
        if ($total <= 0) return empty($status['terminal']) ? 'Preparing' : self::COUNT_NONE;
        $done = $i('done');
        $excluded = $i('excluded');
        $removed = $i('removed');
        $pct = self::pct($i('settled', $done), $total);

        $fill = function ($tpl, array $with) {
            foreach ($with as $k => $v) $tpl = str_replace('{' . $k . '}', (string) $v, $tpl);
            return $tpl;
        };
        if ($excluded <= 0 && $removed <= 0) {
            $line = $fill(self::COUNT_PLAIN, ['done' => $done, 'total' => $total]);
        } else {
            $parts = [$fill(self::COUNT_CHECKED, ['done' => $done, 'total' => $total])];
            if ($excluded > 0) $parts[] = $fill(self::COUNT_EXCLUDED, ['n' => $excluded]);
            if ($removed > 0)  $parts[] = $fill(self::COUNT_REMOVED, ['n' => $removed]);
            $line = implode('; ', $parts);
        }
        return $line . ($pct === null ? '' : '  (' . $pct . '%)');
    }

    /**
     * The sentence for somebody watching a run that is not moving, or null.
     *
     * Named for the node it fills (uv-scan-stalled). STOPPING, STALLED or
     * PAUSED, in that order, each only when the server said so: the
     * decision is ScanService::progressOf()'s, and this only words it.
     */
    public static function stalledText($status)
    {
        if (!is_array($status) || empty($status['ok'])
                || empty($status['active']) || !empty($status['terminal'])) {
            return null;
        }
        if (!empty($status['stopping'])) return self::STOPPING;
        if (!empty($status['stalled'])) {
            $tpl = self::STALLED;
        } elseif (!empty($status['paused'])) {
            $tpl = self::PAUSED;
        } else {
            return null;
        }
        $idle = isset($status['idleSeconds']) ? (int) $status['idleSeconds'] : 0;
        return str_replace('{minutes}', (string) max(1, (int) floor($idle / 60)), $tpl);
    }

    /**
     * Percentage, or null when the total is not knowable yet.
     *
     * Null is not zero, and the distinction is the whole point: a bar sitting at
     * 0% for the length of a planning phase reads as a scan that has stalled,
     * and people stop scans that look stalled.
     */
    public static function pct($done, $total)
    {
        $total = (int) $total;
        if ($total <= 0) return null;
        $p = (int) floor(((int) $done / $total) * 100);
        if ($p < 0) return 0;
        return $p > 100 ? 100 : $p;
    }

    /**
     * The panel's text BEFORE any script runs.
     *
     * pages/scan.php has claimed since it was written that it "renders the state
     * before any script runs, so somebody with scripting disabled still sees
     * whether their scan is going rather than an empty box". It did not: every
     * value span was emitted empty and the bar was hardcoded to zero, so a
     * reader without JavaScript got exactly the empty box the comment promised
     * they would not, under a progress bar that read as a stalled run. This
     * produces the same four strings js/scan.js produces, from the same status
     * array, so the first paint and the first poll agree.
     *
     * @param  ?array $status a ScanService::status() array, or null when there is
     *                no run or its status could not be read
     * @return array{phase:string, counts:string, found:string, pct:?int, done:?string,
     *               active:bool, stalled:?string, stored:?string}
     */
    public static function panelPrefill($status)
    {
        if (!is_array($status) || empty($status['ok'])) {
            return ['phase' => '', 'counts' => '', 'found' => '', 'pct' => null,
                    'done' => null, 'active' => false, 'stalled' => null, 'stored' => null];
        }

        $total = isset($status['total']) ? (int) $status['total'] : 0;
        $done  = isset($status['done']) ? (int) $status['done'] : 0;
        // The BAR follows what is settled, so it reaches the end when the run
        // does; the TEXT says how much of that was actually examined.
        $pct   = self::pct(isset($status['settled']) ? (int) $status['settled'] : $done, $total);

        return [
            'phase'  => self::phaseLabel(isset($status['phase']) ? $status['phase'] : ''),
            'counts' => self::countsText($status),
            // Whoever loads this page is WATCHING, by definition: nothing on it
            // is driving a scan until a button is pressed.
            'stalled' => self::stalledText($status),
            'found'  => self::foundText($status),
            'stored' => self::storedText($status),
            'pct'    => $pct,
            // ONE STRING, coverage then decision - see verdictText() - then
            // the day dates were judged as of (asOfText()).
            'done'   => empty($status['terminal']) ? null
                : self::endedSentence($status)
                  . (self::verdictText($status) === null ? '' : ' ' . self::verdictText($status))
                  . (self::asOfText($status) === null ? '' : ' ' . self::asOfText($status)),
            'active' => !empty($status['active']),
        ];
    }

    /**
     * Is this a name the page may print inside a <script> block?
     *
     * The framework's JavaScript module object name is not project data and not
     * user input - External Modules derives it from the module's installed
     * directory - so this is not an escaping problem, and escaping cannot solve
     * it: htmlspecialchars on an expression leaves an expression that no longer
     * evaluates. It is a missing input contract. A name that is not a dotted
     * identifier becomes a syntax error inside the block that prints it, and a
     * panel that fails with a syntax error explains nothing to the person who
     * has to fix it - which is how the first pilot's Start button failed, by a
     * different route.
     *
     * The length cap is there so a pathological value cannot bloat the page.
     */
    public static function isJsIdentifierPath($name)
    {
        if (!is_string($name) || $name === '' || strlen($name) > 200) return false;
        // \A and \z, not ^ and $: $ also matches before a final line break,
        // so "a.b\n" passed and was printed into the script (FRM-14).
        return (bool) preg_match('/\A[A-Za-z_$][A-Za-z0-9_$]*(?:\.[A-Za-z_$][A-Za-z0-9_$]*)*\z/', $name);
    }

    /** The notice, rendered wherever a scan would otherwise have been started. */
    public static function unavailable($extra = '')
    {
        echo '<div style="margin:12px 0;padding:10px 14px;border:1px solid #d9a441;background:#fdf6e3;'
           . 'color:#7a5c00;border-radius:4px;max-width:760px">'
           . '<b>&#9888; Scan unavailable</b><p style="margin:6px 0 0">' . self::h(self::UNAVAILABLE) . '</p>'
           . ($extra !== '' ? '<p style="margin:6px 0 0">' . self::h($extra) . '</p>' : '')
           . '</div>';
    }

    /**
     * Who this user may scan, decided ONCE and shared by every page that scans.
     *
     * Extracted so pages/export.php cannot drift from pages/scan.php. An export
     * route is reached by URL and is not a configured project link, so it never
     * passes through redcap_module_link_check_display — it has to re-derive
     * rights itself, and "re-derive" must not mean "a second copy that ages
     * differently from the first".
     *
     * 'dag' is the NUMERIC group id, because that is the identity every
     * comparison downstream actually speaks: ScanPlanner::stream() matches it
     * against redcap_record_list.dag_id, RecordManifestSource::scopeOf() against
     * the same column or the data table's __GROUPID__ rows, and
     * ScanAuthorization::scopeMatches() against $rights['group_id'] from the
     * framework. It used to be the unique NAME, so all three compared "site_a"
     * against "7" and none of them could ever match: a group-scoped scan froze a
     * manifest of zero records and reported the project clean, and its own
     * creator was then refused every scan-work, scan-status and scan-cancel call
     * on the run they had just started (C-1). The id is also stable under a
     * rename, which a persisted run's authorised scope has to be.
     *
     * @return array{ok: bool, dag: ?string, dagName: ?string, why: ?string}
     *         ok=false means REFUSE and say why. dag=null means unconfined.
     *         dag is the numeric Data Access Group ID as a string - the axis
     *         every consumer compares on. dagName is the friendly name and is
     *         for display only; comparing it is the defect this shape exists to
     *         prevent. The legacy one-request scan the suites run
     *         (tests/support/scan_facade.php) takes the id too and
     *         re-derives the name itself through dagNameOf(). dagName is null on
     *         the ok=false and unconfined returns.
     */
    public static function scanScope($module, $pid)
    {
        $no = function ($why) {
            return ['ok' => false, 'dag' => null, 'dagName' => null, 'why' => $why,
                    'valueCeiling' => 'locations', 'mayExport' => false, 'rights' => null];
        };
        try {
            $user = $module->getUser();
            // is_callable, NEVER method_exists. The framework serves some methods
            // through __call(), for which method_exists() answers false — and
            // gating a SECURITY decision on it makes that decision fail OPEN.
            if (!self::designs($user, $pid)) {
                return $no('You need project design rights to run the validation scan.');
            }
            // Whether this user is confined to a Data Access Group decides what
            // may be read, so an answer we cannot read must never be taken to
            // mean "not confined" — that is the fail-open direction.
            if (!is_callable([$user, 'getRights'])) {
                return $no('Your Data Access Group could not be established, so the validation scan was not run.');
            }
            $rights = self::ofInstruments(self::withFormLevels(self::rightsRow($user, $pid)), self::instrumentsOf($module, $pid));
            $admin = self::isAdministrator($user);
            if (self::rightsExpired($rights) && !$admin) {
                return $no('Your access to this project has expired, so the validation scan was not run.');
            }
            // An administrator need not be listed in the project. Anybody else
            // needs a row that says which group they are in: one that does
            // not say is not the row of a person in none.
            if ($rights === null && $admin) $rights = [];
            if (!$admin && (!is_array($rights) || !array_key_exists('group_id', $rights))) {
                return $no('Your Data Access Group could not be established, so the validation scan was not run.');
            }
            // Resolve an administrator's entitlement before any gate reads it.
            // A super-user has no rights row to read, and every gate downstream
            // treated that absence as "no rights" - see normalizeRights().
            $rights = self::normalizeRights($rights, $user);
            if (!is_array($rights)) {
                return $no('Your Data Access Group could not be established, so the validation scan was not run.');
            }
            $ceiling = self::valueCeilingFor($rights);
            $mayExport = self::mayExportFor($rights);
            // "No group" is a group id that is absent, blank or null, and
            // nothing else: ScanAuthorization::readable() reads it the same
            // way. empty() also took "0", 0 and false for it, so such a user
            // got the whole project as their scope (SEC-2). They now go to
            // the group lookup below, which refuses a group it cannot name.
            if (!isset($rights['group_id']) || $rights['group_id'] === '' || $rights['group_id'] === null) {
                // The rights array travels with the answer, because the durable
                // scan re-checks the SAME array against its entitlement form set
                // and a second read of getRights() could legitimately differ
                // from this one - which would mean the scope and the entitlement
                // were decided from two different readings of the same user.
                return ['ok' => true, 'dag' => null, 'dagName' => null, 'why' => null,
                        'valueCeiling' => $ceiling, 'mayExport' => $mayExport, 'rights' => $rights];
            }

            // STILL THE RESOLVABILITY CHECK, and that is the only reason the
            // lookup survives the move to the id axis. The scope this method
            // returns is now the numeric group id, which needs no lookup - but a
            // group whose name this installation cannot read is a group whose
            // membership it cannot establish either, and 1.6.2 already learned
            // what happens when that case scans on: an '__unresolvable__'
            // sentinel matched no record, the scan read nothing, reported
            // 'complete', and rendered a green tick over zero records. Asking
            // the question and refusing on a blank answer is what keeps that
            // refusal live; pinned by tests/scan_page_php.php S-03.
            $gd = self::dagNameOf($rights['group_id']);
            if ($gd === null) {
                // This used to set an '__unresolvable__' sentinel and scan on.
                // The sentinel matched no record, so the scan read nothing,
                // reported 'complete', and rendered a green tick over zero
                // records. Refusing is the only honest answer: no scope, nothing
                // to certify.
                return $no('Your Data Access Group could not be resolved, so there is no scope to scan. '
                         . 'The validation scan was not run.');
            }
            // THE ID, NOT THE NAME, AND THIS IS THE WHOLE FIX.
            //
            // 'dag' is stored verbatim as uv_scan_run.scope_dag and is then
            // compared, unchanged, against three id-shaped values:
            // redcap_record_list.dag_id (ScanPlanner::stream and
            // RecordManifestSource::scopeOf) and $rights['group_id']
            // (ScanAuthorization::readable). Returning the friendly name here
            // meant a group-scoped run listed every record, appended none,
            // called an empty manifest complete and promoted to
            // coverage=complete-through-fence clean=true - and refused the
            // designer who started it scan-work, scan-status and scan-cancel on
            // their own run, which then held the project's only slot with no
            // reaper. Reproduced end to end, both sides of the comparison
            // printed.
            //
            // 'dagName' is for PROSE ONLY, and nothing reads it yet. That is
            // deliberate rather than an oversight: the one place that needs the
            // name is the legacy one-request scan (tests/support/scan_facade.php),
            // whose record groups come
            // from \REDCap::getData() and are therefore unique NAMES, and it
            // re-derives the name from the id through dagNameOf() instead of
            // being handed this. So the id is the only value that crosses a
            // module boundary, and a page that later wants to print the group
            // has the name here without anyone being tempted to compare it.
            return ['ok' => true, 'dag' => (string) $rights['group_id'], 'dagName' => $gd,
                    'why' => null, 'valueCeiling' => $ceiling,
                    'mayExport' => $mayExport, 'rights' => $rights];
        } catch (\Throwable $e) {
            // TRANSIENT, and the only refusal here that is (review R2O-4). Every
            // other one is a decision about what the rights say; this one is a
            // read that failed, and a watching page asks again rather than
            // treating it as the last word.
            $r = $no('Could not verify your rights — scan not run.');
            $r['transient'] = true;
            return $r;
        }
    }

    /**
     * A group id resolved to its unique DAG name, or null when it cannot be.
     *
     * ONE RESOLUTION, BECAUSE THERE WERE ALREADY TWO. This exact six-line body
     * existed inline in scanScope() and again as a private dagNameOf() on
     * UniversalValidator, which the live unique-check endpoint calls to decide
     * whether a colliding record id may be shown. Two copies of a name lookup is
     * two chances for one of them to be reading a different thing from the other,
     * and the axis defect this method exists because of is exactly that shape.
     *
     * NULL IS AN ANSWER AND IT MEANS REFUSE. A group whose name cannot be read is
     * a group whose membership cannot be established, and the callers turn that
     * into a refusal rather than into an unconfined read. A throw is caught here
     * and reported as null for the same reason: "the question failed" and "there
     * is no such group" both have to fail closed.
     */
    public static function dagNameOf($groupId)
    {
        if ($groupId === null || $groupId === '') return null;
        try {
            if (is_callable(['\REDCap', 'getGroupNames'])) {
                $g = \REDCap::getGroupNames(true, $groupId);
                if (is_string($g) && $g !== '') return $g;
            }
        } catch (\Throwable $e) {
            Faults::swallow($e, 'ScanPageView::dagNameOf');
        }
        return null;
    }

    /** One CSV line from a list of values, each quoted and formula-defused. */
    public static function csvRow(array $vals)
    {
        $out = [];
        foreach ($vals as $v) $out[] = self::csv($v);
        return implode(',', $out);
    }

    /**
     * The most a reader may be shown, from their own REDCap export rights.
     *
     * Design rights are INDEPENDENT of form-level access and of export rights.
     * Before the report carried values that did not matter; it does now. A user
     * with design rights, No Access on an instrument and De-Identified export
     * rights would otherwise download every field's raw value for every record
     * from one URL, because the scan reads through \REDCap::getData() with a
     * project id and no user, which bypasses per-user rights entirely.
     *
     * REDCap's data_export_tool: 0 no access, 1 full data set, 2 de-identified,
     * 3 remove identifiers. Only a full-data-set user may see a raw value; an
     * unreadable or absent right is treated as no export right at all, because
     * the direction that fails safe is the restrictive one.
     */
    public static function valueCeilingFor($rights)
    {
        $dx = self::exportLevel($rights);
        if ($dx === null) return 'locations';
        $dx = (string) $dx;
        if ($dx === '1') return 'raw';
        if ($dx === '2' || $dx === '3') return 'identifier-redacted';
        return 'locations';                      // '0', '', or anything unrecognised
    }

    /**
     * What each of REDCap's per-instrument levels gives up to 15.5: 0 no
     * access, 1 view and edit, 2 read only, 3 edit survey responses.
     *
     * FROM 15.6 THE LEVEL IS WRITTEN ANOTHER WAY: 128 no access, 129 read
     * only, 130 view and edit, and 8 (edit survey responses) and 16 (delete)
     * added to 130 (REDCap's API page, "Export Users"). A level is then 128
     * plus FORM_READ_ONLY or FORM_VIEW_EDIT plus what is added to it. This
     * module read 1, 2 and 3 only, so on those versions every person who is
     * not an administrator was barred from every form: no uniqueness or
     * existence answer, no value of another form in a condition, no scan
     * (REDCap 17.0.6, 2026-12-12).
     *
     * A VALUE THAT IS NEITHER GRANTS NOTHING (SEC-1): a blank, "4", "01",
     * " 1", true, or 131, which is neither read only nor view and edit. An
     * addition this module does not know (32, 64) leaves the level under it
     * as it is, as REDCap describes additions: they grant more.
     */
    const FORM_LEVELS = ['0' => 'none', '1' => 'edit', '2' => 'read', '3' => 'edit'];
    /** On every level written by REDCap 15.6 and later; the levels end at 255. */
    const FORM_LEVEL_BITS = 128;
    const FORM_READ_ONLY = 1;
    const FORM_VIEW_EDIT = 2;
    /** Added to "view and edit": the person may edit survey responses (3 up to 15.5). */
    const FORM_EDIT_RESPONSES = 8;

    /** The export levels that allow a download: 1 full data set, 2 de-identified, 3 remove identifiers. */
    const EXPORT_LEVELS = ['1', '2', '3'];

    /** Whether one per-instrument rights value lets a person read the form. */
    public static function formLevelReads($level)
    {
        $a = self::formAccess($level);
        return $a === 'read' || $a === 'edit';
    }

    /** Whether one per-instrument rights value lets a person change the form. */
    public static function formLevelEdits($level)
    {
        return self::formAccess($level) === 'edit';
    }

    /** Whether one per-instrument rights value lets a person edit the responses of a survey. */
    public static function formLevelEditsResponses($level)
    {
        if (self::formAccess($level) !== 'edit') return false;
        $n = (int) $level;
        return $n === 3 || ($n >= self::FORM_LEVEL_BITS && ($n & self::FORM_EDIT_RESPONSES) !== 0);
    }

    /**
     * Whether a per-instrument rights value is one REDCap writes, "no access"
     * included. False means this module cannot tell what the person may do,
     * which is not the same as a person who may not open the form.
     */
    public static function formLevelKnown($level)
    {
        return self::formAccess($level) !== null;
    }

    /**
     * 'none', 'read' or 'edit' for one per-instrument rights value, or null
     * for a value REDCap writes in neither format (FORM_LEVELS).
     */
    private static function formAccess($level)
    {
        if (is_int($level)) $level = (string) $level;
        if (!is_string($level)) return null;
        if (isset(self::FORM_LEVELS[$level])) return self::FORM_LEVELS[$level];
        if (!preg_match('/^[12][0-9][0-9]\z/', $level)) return null;
        $n = (int) $level;
        if ($n < self::FORM_LEVEL_BITS || $n > 255) return null;
        switch ($n & (self::FORM_READ_ONLY | self::FORM_VIEW_EDIT)) {
            case 0: return 'none';
            case self::FORM_READ_ONLY: return 'read';
            case self::FORM_VIEW_EDIT: return 'edit';
        }
        return null;
    }

    /** A rights value REDCap writes as text (or a whole number) found in $levels, exactly. */
    private static function levelIn($level, array $levels)
    {
        return (is_string($level) || is_int($level)) && in_array((string) $level, $levels, true);
    }

    /**
     * The framework's row of rights for $user in $pid, as it hands it over.
     *
     * Some framework builds key rights by project id. Read THROUGH that
     * shape, not past it: $row['group_id'] on a pid-keyed array is simply
     * unset, which reads as "no DAG" and confines nothing.
     *
     * The framework looks the row up by the name as it was typed and REDCap
     * files it in lower case, so a name with a capital in it gets no row. It
     * is then asked of REDCap under the name in lower case.
     */
    public static function rightsRow($user, $pid)
    {
        if (!$user || !is_callable([$user, 'getRights'])) return null;
        $r = $user->getRights($pid);
        if ($r === null) $r = self::rowFiledInLowerCase($user, $pid);
        return (is_array($r) && isset($r[$pid]) && is_array($r[$pid])) ? $r[$pid] : $r;
    }

    /** $user's row of rights in $pid as REDCap files it, under the name in lower case, or null. */
    private static function rowFiledInLowerCase($user, $pid)
    {
        if (!is_callable([$user, 'getUsername']) || !is_callable(['\UserRights', 'getPrivileges'])) return null;
        $name = strtolower((string) $user->getUsername());
        $all = $name === '' ? null : \UserRights::getPrivileges($pid, $name);
        return isset($all[$pid][$name]) && is_array($all[$pid][$name]) ? $all[$pid][$name] : null;
    }

    /**
     * Whether $user has design rights in $pid. The framework is asked first.
     * It looks the rights up by the name as typed (see rightsRow), so its
     * "no" about a name it finds no row for is not an answer.
     */
    public static function designs($user, $pid)
    {
        if (!$user || !is_callable([$user, 'hasDesignRights'])) return false;
        if ($user->hasDesignRights()) return true;
        if (!is_callable([$user, 'getRights']) || $user->getRights($pid) !== null) return false;
        $r = self::rowFiledInLowerCase($user, $pid);
        return isset($r['design']) && (string) $r['design'] === '1';
    }

    /** The instruments of $pid when it is the project of this request, or [] when they cannot be told. */
    private static function instrumentsOf($module, $pid)
    {
        try {
            $here = is_callable([$module, 'getProjectId']) ? $module->getProjectId() : null;
            if ($here !== null && $here !== '' && (int) $here !== (int) $pid) return [];
            $all = is_callable(['\REDCap', 'getInstrumentNames']) ? \REDCap::getInstrumentNames() : null;
            return is_array($all) ? array_map('strval', array_keys($all)) : [];
        } catch (\Throwable $e) {
            Faults::swallow($e, 'ScanPageView::instrumentsOf');
            return [];
        }
    }

    /**
     * $rights with their levels for $instruments only, as the text REDCap
     * stores may still name an instrument that is gone, and not yet name a
     * new one. A level for the first is no level of the project; the second
     * is on the list with none, which grants nothing.
     */
    private static function ofInstruments($rights, array $instruments)
    {
        if (!is_array($rights) || !$instruments) return $rights;
        foreach (['forms', 'forms_export'] as $list) {
            if (!isset($rights[$list]) || !is_array($rights[$list])) continue;
            $of = [];
            foreach ($instruments as $form) $of[$form] = isset($rights[$list][$form]) ? $rights[$list][$form] : '';
            $rights[$list] = $of;
        }
        return $rights;
    }

    /**
     * A row of rights with its levels per instrument as lists, "forms" to
     * read and "forms_export" to export, whichever of REDCap's two shapes it
     * came in.
     *
     * \REDCap::getUserRights gives the lists. The framework's
     * User::getRights() gives the columns of redcap_user_rights, where they
     * are text: "[demographics,130][visit,128]" in "data_entry" and
     * "data_export_instruments". Read as if it had lists, the framework's row
     * named no instrument and no export level, so on a real REDCap no
     * designer but an administrator could start a validation scan, and a
     * lookup in another project refused everybody but an administrator.
     *
     * A column that is there and empty grants nothing. One that is not there
     * leaves the list out: REDCap up to 12.1 has no export level per
     * instrument, and the one of the project counts (exportLevel).
     */
    public static function withFormLevels($rights)
    {
        if (!is_array($rights)) return $rights;
        foreach (['forms' => 'data_entry', 'forms_export' => 'data_export_instruments'] as $list => $column) {
            if ((isset($rights[$list]) && is_array($rights[$list])) || !array_key_exists($column, $rights)) continue;
            $rights[$list] = [];
            if (!is_string($rights[$column])) continue;
            preg_match_all('/\[([^\[\],]+),([^\[\],]*)\]/', $rights[$column], $m, PREG_SET_ORDER);
            foreach ($m as $one) $rights[$list][$one[1]] = $one[2];
        }
        return $rights;
    }

    /** Whether a row of rights has run out. REDCap ends access ON the expiration date. */
    public static function rightsExpired($rights)
    {
        $until = (is_array($rights) && isset($rights['expiration']) && is_scalar($rights['expiration'])) ? trim((string) $rights['expiration']) : '';
        return $until !== '' && $until <= date('Y-m-d');
    }

    /**
     * The reader's export level, under whichever key this build supplies it.
     *
     * ONE READER, THREE CALLERS, and that is the point. The export level decides
     * the value ceiling, whether the file may be downloaded, and whether a run
     * may start at all; three copies of `$rights['data_export_tool']` is three
     * chances for one of them to be looking at the wrong key. The recorded
     * lesson from the v1.6.0 rounds is that a shared helper has to arrive with
     * every caller already converted.
     *
     * `data_export_tool` is the column in `redcap_user_rights`, for the whole
     * project up to REDCap 12.1. `data_export` is the name the same
     * value carries in REDCap's own API payloads. A build that hands back the
     * API shape would otherwise read as no export rights at all - a denial
     * indistinguishable from a correctly refused user, which is exactly how the
     * first live pilot got refused by an account REDCap's own User Rights page
     * showed as Full Data Set.
     *
     * REDCap 12.2 and later keep the level per instrument ("forms_export",
     * the same four values, see withFormLevels), so a designer with Full Data Set everywhere was
     * refused where the one for the project is empty. The level is then the
     * lowest one over the instruments (lowestFormExport). Where REDCap gives
     * levels per instrument they decide, whatever an older key beside them
     * still says.
     *
     * Null when no key is present, and every caller treats null as the
     * restrictive answer: guessing a level from an absent one fails open.
     */
    public static function exportLevel($rights)
    {
        if (!is_array($rights)) return null;
        $low = self::lowestFormExport($rights);
        return $low !== null ? $low['level'] : self::projectExportLevel($rights);
    }

    /**
     * The lowest export level per instrument in these rights, and the first
     * instrument that has it: no access, then de-identified, then no
     * identifiers, then full. Null where they hold no such levels (REDCap up
     * to 12.1). A scan and its report cover every instrument, so the lowest
     * one counts.
     *
     * The instruments are those of "forms", which scanScope() has brought
     * down to the ones the project has (ofInstruments): a level left for one
     * that is gone counts for nothing, and one with no level, or a level
     * REDCap does not define, counts as no access.
     * Such gaps exist (a production project, 2026-12-12); not exporting
     * is the safe reading of one, and of a list with no level at all.
     *
     * @return array|null ['level' => string, 'form' => string]
     */
    public static function lowestFormExport($rights)
    {
        if (!is_array($rights) || !isset($rights['forms_export']) || !is_array($rights['forms_export'])) return null;
        $levels = $rights['forms_export'];
        $forms = (!empty($rights['forms']) && is_array($rights['forms'])) ? $rights['forms'] : $levels;
        $order = ['0' => 0, '2' => 1, '3' => 2, '1' => 3];
        $low = null;
        foreach ($forms as $form => $_) {
            $level = (isset($levels[$form]) && self::levelIn($levels[$form], self::EXPORT_LEVELS)) ? (string) $levels[$form] : '0';
            if ($low === null || $order[$level] < $order[$low['level']]) $low = ['level' => $level, 'form' => (string) $form];
        }
        return $low;
    }

    /** The one export level of the project, as REDCap gave it up to 12.1, or null. */
    private static function projectExportLevel(array $rights)
    {
        foreach (['data_export_tool', 'data_export'] as $k) {
            if (array_key_exists($k, $rights) && $rights[$k] !== null && $rights[$k] !== '') {
                return $rights[$k];
            }
        }
        return null;
    }

    /**
     * Is this the account of a REDCap administrator?
     *
     * ASKED, NEVER INFERRED FROM ABSENCE. This is the distinction that keeps the
     * fix from being a hole: an account with no export level in its rights is
     * still refused, exactly as before. What changes is that we now ASK whether
     * the framework considers this user an administrator, and only an
     * affirmative answer counts.
     *
     * is_callable, never method_exists - the framework serves methods through
     * __call() and method_exists answers false for those, which is how v1.4.0
     * shipped a production-inert @UVUNIQUE.
     *
     * The REDCap global is a fallback and is consulted ONLY when a user object
     * exists, so it cannot be read in a cron or survey context where it might
     * describe somebody else. Nor while the project is viewed as another
     * person (viewedAs), when it may describe the administrator looking.
     */
    public static function isAdministrator($user)
    {
        if (!$user) return false;
        try {
            if (is_callable([$user, 'isSuperUser'])) return (bool) $user->isSuperUser();
        } catch (\Throwable $e) {
            Faults::swallow($e, 'ScanPageView::isAdministrator');
        }
        if (self::viewedAs() !== null) return false;
        if (isset($GLOBALS['super_user'])) return ((string) $GLOBALS['super_user'] === '1');
        if (defined('SUPER_USER')) return ((string) constant('SUPER_USER') === '1');
        return false;
    }

    /**
     * The name an administrator is viewing the project as (REDCap's "View
     * project as user"), null when nobody is viewed as, or '' when REDCap
     * says that somebody is and not who, which grants nothing.
     */
    public static function viewedAs()
    {
        try {
            if (!is_callable(['\UserRights', 'isImpersonatingUser']) || !\UserRights::isImpersonatingUser()) return null;
            $name = is_callable(['\UserRights', 'getUsernameImpersonating']) ? \UserRights::getUsernameImpersonating() : '';
            return is_string($name) ? $name : '';
        } catch (\Throwable $e) {
            Faults::swallow($e, 'ScanPageView::viewedAs');
            return '';
        }
    }

    /**
     * The framework's rights array, resolved into the entitlement this module
     * reasons about.
     *
     * WHY THIS EXISTS. REDCap administrators have no row in `redcap_user_rights`
     * for a project they were never added to - they do not need one, because a
     * super-user bypasses project rights entirely. The framework therefore hands
     * back an array with design rights and NO export level, and every gate here
     * read that as "no export rights", refusing a scan to the one category of
     * user who can already export the whole project from REDCap's own exporter.
     * The first live pilot was refused exactly this way.
     *
     * Resolution, not invention. An administrator's export level is filled in
     * only when the framework supplied none: an administrator who DOES have an
     * explicit rights row keeps whatever that row says, because a deliberate
     * restriction someone typed is worth more than an inference we made.
     *
     * The returned array is the MODULE's shape, which is why `superUser` is a
     * first-class key in it rather than something smuggled in - the gates read
     * it by name, and it is greppable.
     */
    public static function normalizeRights($rights, $user = null)
    {
        $admin = self::isAdministrator($user);
        if (!is_array($rights)) {
            // An unreadable rights shape stays unreadable. Manufacturing an
            // entitlement out of one is the fail-open direction, administrator
            // or not.
            return null;
        }
        $rights['superUser'] = $admin;
        if ($admin) {
            $rights['design'] = true;
            // Where REDCap keeps the level per instrument, the one for the
            // project is a leftover and no restriction someone typed, and an
            // administrator exports every instrument whatever their row holds.
            if (self::lowestFormExport($rights) !== null) {
                unset($rights['forms_export'], $rights['data_export']);
                $rights['data_export_tool'] = '1';
            }
            if (self::exportLevel($rights) === null) $rights['data_export_tool'] = '1';
        }
        return $rights;
    }

    /**
     * Whether this reader may DOWNLOAD the report at all.
     *
     * data_export_tool = 0 is REDCap for "No Access to the data export tool".
     * The value ceiling downgraded what such a file contained and nothing
     * withheld the file, so a user REDCap bars from its own exporter could still
     * pull a project-wide findings file from this module - every record id, every
     * instrument, every field, in one request.
     *
     * The SCREEN stays available to them, at whatever the ceiling allows. The
     * distinction is deliberate: reading a report inside REDCap is not the same
     * act as walking out with the file, which is the distinction the export
     * right exists to draw in the first place.
     *
     * Unreadable or absent rights are no rights, because the safe direction is
     * the restrictive one.
     */
    public static function mayExportFor($rights)
    {
        return self::levelIn(self::exportLevel($rights), self::EXPORT_LEVELS);
    }
}
