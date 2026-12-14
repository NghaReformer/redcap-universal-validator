<?php
/**
 * Universal REDCap Validation Toolkit — REDCap external module.
 *
 * Injects the verified check-character engine on data-entry forms and surveys,
 * configured entirely through the module's project settings (no code pasting,
 * no JavaScript Injector). The browser is the enforcement point; a
 * redcap_save_record hook additionally re-checks saved values on the server as
 * a best-effort, after-the-write AUDIT wherever REDCap invokes that hook.
 * Whether the hook fires for API and Data Import Tool writes depends on the
 * REDCap version and import path — see README "Server-side safety net" and
 * docs/TESTING.md before treating those paths as covered.
 *
 * The client engine (js/engine.js) and the server engine (php/CheckCharacter.php)
 * are both checked against the same Python-generated fixture (tests/), so the two
 * runtimes always agree with each other and with the ID generator.
 */

namespace INSPIRE\UniversalValidator;

use ExternalModules\AbstractExternalModule;

// The module's classes are read when they are first used, not all 63 files on
// every project page (php/Autoload.php says why and what it answers for). A
// class that decides an authorisation is loaded by naming it, so it cannot be
// absent at the moment it is asked.
require_once __DIR__ . '/php/Autoload.php';
Autoload::register();

class UniversalValidator extends AbstractExternalModule
{
    use TemporalIntegration;
    use ReturnedValues;
    use ScanRuns;
    use LiveLookups;
    /**
     * Per-request data dictionary cache, keyed BY PROJECT ID.
     *
     * Keyed, because one process legitimately touches more than one project;
     * and holding successes only, because a failed read is not an answer to
     * cache. See dataDictionary().
     */
    private $ddCache = [];

    /** pid => conditionNumbers() map, built once per request from the dictionary. */
    private $conditionNumbersCache = [];

    /** pid => field => branchingOf() answer, from a dictionary that was read. */
    private $branchingCache = [];
    /** pid => field => hideTagsOf() answer, from a dictionary that was read. */
    private $hideTagsCache = [];

    /** Per-request HMAC key cache: false = unresolved, null = unavailable. */
    private $hmacKey = false;

    /** How many findings of the running legacy scan a reason stands for (scanRecord, scanProject). */
    private $scanJustified = 0;

    /** The engine's default settings; each rule may override any of them. */
    private function defaults()
    {
        return [
            'algorithm'   => 'iso7064_mod37_36',
            'idPattern'   => null,
            'alternates'  => null,
            'source'      => 'normalized_id',
            'strip'       => "-/ _|\\",
            // OFF by default: a visible "should end in X" hint can entice
            // staff to force-fit a mistyped ID instead of re-scanning it.
            // Opt in per rule (dialog checkbox / "suggestFix" JSON key).
            'suggestFix'  => false,
            'keepChars'   => '',
            'idLengths'   => null,
            'idMinLen'    => 8,
            'idMaxLen'    => 14,
            'expectedIds' => null,
            'blockSave'   => 'off',
        ];
    }

    // -- hooks --------------------------------------------------------------

    public function redcap_data_entry_form_top($project_id, $record, $instrument, $event_id, $group_id, $repeat_instance = 1)
    {
        // Record context is threaded through so "when" conditions can snapshot
        // saved values of fields that are not on the rendered page.
        $this->runPageHook($project_id, 'form', $record, $instrument, $event_id, $repeat_instance);
    }

    public function redcap_survey_page_top($project_id, $record, $instrument, $event_id, $group_id, $survey_hash, $response_id, $repeat_instance = 1)
    {
        // The context flag makes the client suppress technical configuration
        // detail in front of survey respondents (who cannot act on it); the
        // same problems stay fully visible on staff data-entry forms and in
        // the module log.
        $this->runPageHook($project_id, 'survey', $record, $instrument, $event_id, $repeat_instance);
    }

    /** Whether this request has already written its uvalidate-page-error entry and shown its notice. */
    private $pageHookFailed = false;

    /**
     * The body of both page hooks. NO EXCEPTION LEAVES IT (FRM-3).
     *
     * injectClient() reads settings, the data dictionary and saved values. A
     * read that threw (a lock wait timeout on the settings table is enough)
     * went up to the framework, which mails the administrator and renders the
     * form with no rule on it, no hard block and no word to the person
     * entering data. The throw is caught now: it is counted (Faults), written
     * once to the module log as uvalidate-page-error, and a data-entry form
     * says, once, that the checks did not load. A survey page says nothing:
     * the respondent can do nothing about it. The check after the save does
     * not depend on this hook and still runs.
     *
     * What injectClient() printed before it threw is dropped, so the page
     * never gets half a script element.
     */
    private function runPageHook($project_id, $context, $record, $instrument, $event_id, $repeat_instance)
    {
        $level = ob_get_level();
        $buffered = ob_start();
        try {
            $this->injectClient($project_id, $context, $record, $instrument, $event_id, $repeat_instance);
            if ($buffered) ob_end_flush();
        } catch (\Throwable $e) {
            while ($buffered && ob_get_level() > $level) ob_end_clean();
            Faults::swallow($e, 'UniversalValidator::runPageHook');
            $this->pageHookFailure($project_id, $context, $instrument, $e);
        } finally {
            $this->reportFaults($project_id);
        }
    }

    /**
     * Log a page hook that threw, and tell staff, once in a request. The entry
     * names the exception's class and place; its message can hold data, so it
     * is included only when the project's debug setting is on (as
     * logAuditError()). It names no record.
     */
    private function pageHookFailure($pid, $context, $instrument, \Throwable $e)
    {
        if ($this->pageHookFailed) return;
        $this->pageHookFailed = true;
        try {
            $entry = [
                'context'    => (string) $context,
                'instrument' => (string) $instrument,
                'error'      => get_class($e),
                'where'      => basename($e->getFile()) . ':' . $e->getLine(),
                'effect'     => 'no rule was put on this page; the check after the save still runs',
            ];
            try {
                if ($pid && $this->debugEnabled($pid)) $entry['detail'] = substr((string) $e->getMessage(), 0, 500);
            } catch (\Throwable $ignored) {
                Faults::swallow($ignored, 'UniversalValidator::pageHookFailure');
            }
            $this->log('uvalidate-page-error', $entry);
        } catch (\Throwable $ignored) {
            Faults::swallow($ignored, 'UniversalValidator::pageHookFailure');
        }
        if ($context !== 'form') return;
        echo '<div id="uv-page-error-notice" role="alert" style="margin:8px 0;padding:8px 12px;border:1px solid #d9a0a0;'
            . 'border-radius:4px;background:#fdf0f0;color:#7a1f1f;font-size:13px;max-width:900px">'
            . '<b>Universal REDCap Validation Toolkit could not load its checks on this page.</b> Values are not checked as you type, '
            . 'and nothing here will stop a save. The check after the save still runs. Reload the page; if this notice '
            . 'stays, tell the project administrator (the module log has a <code>uvalidate-page-error</code> entry).</div>';
    }

    // -- what the audit found, told to the person who saved ------------------

    /**
     * The findings the next page tells the person who saved about, as
     * rule type => reason => what the page says after the field's name. A
     * live lookup never keeps a save back (it fails open when it has no
     * answer), and a page locks a write-once field with what was saved when
     * it was built, so for these the audit after the save can be the first to
     * know, and the module log alone would leave the person entering the
     * data unaware. A type or reason not listed here is logged as before and
     * shown nowhere.

     */
    const AFTER_SAVE_TEXT = [
        'unique' => [
            'duplicate-value' => 'this value is already recorded in another record.',
            // "max": two saves can fill the last place together, and a check
            // that could not count lets the save through (no count is said).
            'over-limit' => 'this value, or the combination it is part of, is held more often than this field allows.',
        ],
        'exists' => [
            'not-found' => 'this value was not found where this field looks it up.',
            'filtered'  => 'this value was found, but not in an entry this field accepts.',
        ],
        // A page opened before the value was locked still shows the field
        // open, and its save goes over the locked value (WON-1).
        'writeonce' => [
            'changed' => 'this field is locked, and the value now saved is not the one it was locked with. Ask someone who may change it to put the locked value back.',
            'cleared' => 'this field is locked, and its value has been cleared. Ask someone who may change it to put the locked value back.',
        ],
    ];
    /**
     * What the next page tells the person who saved about a number a
     * counter gave (@UVCOUNTER), as rule type => reason => text after the
     * field's name; {value} is the text written into the field. These are
     * no findings: the notice lists them apart.
     */
    const AFTER_SAVE_INFO = [
        'counter' => [
            'numbered' => 'was given the number {value}.',
            'repeat' => 'this person was counted before, so the field holds their number, {value}.',
            'repeat-blank' => 'this person was counted before, so the field was given no number.',
        ],
    ];
    /** The longest value an AFTER_SAVE_INFO note keeps. */
    const AFTER_SAVE_VALUE_MAX = 400;
    /** Most findings kept for the next page, seconds they are kept, and the longest label shown. */
    const AFTER_SAVE_MAX = 10;
    const AFTER_SAVE_SECONDS = 600;
    const AFTER_SAVE_LABEL_MAX = 80;

    /** Session key of the findings kept for the next page of project $pid. */
    private static function afterSaveKey($pid)
    {
        return 'uvalidate_after_save_' . (int) $pid;
    }

    /**
     * Keep one audit finding for the next page this person opens
     * (redcap_every_page_top). Only for a form save by a signed-in person:
     * never a survey respondent's save, never a save with no instrument (an
     * import, the API), never without a session to keep it in. The project
     * setting after-save-notice-off turns it off. The value itself is not
     * kept: the notice names the record the person saved and the field.
     */
    private function noteAfterSave($pid, $record, $instrument, array $finding)
    {
        try {
            $type = isset($finding['type']) ? (string) $finding['type'] : '';
            $reason = isset($finding['reason']) ? (string) $finding['reason'] : '';
            $info = isset(self::AFTER_SAVE_INFO[$type][$reason]);
            if (!$info && !isset(self::AFTER_SAVE_TEXT[$type][$reason])) return;
            if ($this->surveySave || !is_string($instrument) || $instrument === '') return;
            if ($this->currentUsername() === null) return;
            if (!function_exists('session_status') || session_status() !== PHP_SESSION_ACTIVE) return;
            if ($this->getProjectSetting('after-save-notice-off', $pid)) return;
            $key = self::afterSaveKey($pid);
            $notes = (isset($_SESSION[$key]) && is_array($_SESSION[$key])) ? $_SESSION[$key] : [];
            if (count($notes) >= self::AFTER_SAVE_MAX) return;
            $note = ['record' => (string) $record, 'field' => (string) $finding['field'], 'type' => $type, 'reason' => $reason, 't' => time()];
            // Only a note that is no finding keeps a value: the number a counter gave.
            if ($info && isset($finding['value']) && is_scalar($finding['value'])) $note['value'] = substr((string) $finding['value'], 0, self::AFTER_SAVE_VALUE_MAX);
            $notes[] = $note;
            $_SESSION[$key] = $notes;
        } catch (\Throwable $e) {
            Faults::swallow($e, 'UniversalValidator::noteAfterSave');
        }
    }

    /**
     * The findings kept for this person's next page, taken out of the session
     * (they are shown once). Those older than AFTER_SAVE_SECONDS, and any
     * that is not of the shape noteAfterSave() writes, are dropped.
     */
    private function takeAfterSaveNotes($pid)
    {
        if (!function_exists('session_status') || session_status() !== PHP_SESSION_ACTIVE) return [];
        $key = self::afterSaveKey($pid);
        if (!isset($_SESSION[$key])) return [];
        $notes = is_array($_SESSION[$key]) ? $_SESSION[$key] : [];
        unset($_SESSION[$key]);
        $out = [];
        $now = time();
        foreach ($notes as $n) {
            if (!is_array($n) || !isset($n['record'], $n['field'], $n['type'], $n['reason'], $n['t'])) continue;
            if (!is_int($n['t']) || ($now - $n['t']) >= self::AFTER_SAVE_SECONDS) continue;
            if (!isset(self::AFTER_SAVE_TEXT[(string) $n['type']][(string) $n['reason']])
                && !isset(self::AFTER_SAVE_INFO[(string) $n['type']][(string) $n['reason']])) continue;
            $out[] = $n;
            if (count($out) >= self::AFTER_SAVE_MAX) break;
        }
        return $out;
    }

    /**
     * The notice for the findings kept by noteAfterSave(), as HTML, or '' when
     * there are none. Every piece of text in it is escaped. A field is named
     * by its label (tags removed, cut at AFTER_SAVE_LABEL_MAX), or by its
     * variable name when it has none.
     */
    private function afterSaveNoticeHtml($pid, array $notes)
    {
        if (!$notes) return '';
        $dd = [];
        try { $dd = $this->dataDictionary($pid) ?: []; } catch (\Throwable $e) { Faults::swallow($e, 'UniversalValidator::afterSaveNoticeHtml'); }
        $esc = function ($s) { return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8'); };
        $items = '';
        $infos = '';
        foreach ($notes as $n) {
            $field = (string) $n['field'];
            $label = isset($dd[$field]['field_label']) ? trim(preg_replace('/\s+/', ' ', strip_tags((string) $dd[$field]['field_label']))) : '';
            if ($label === '') $label = $field;
            elseif (strlen($label) > self::AFTER_SAVE_LABEL_MAX) {
                $label = (function_exists('mb_substr') ? mb_substr($label, 0, self::AFTER_SAVE_LABEL_MAX, 'UTF-8') : substr($label, 0, self::AFTER_SAVE_LABEL_MAX)) . '...';
            }
            $head = '<li>Record <b>' . $esc($n['record']) . '</b>, ' . $esc($label) . ' (<code>' . $esc($field) . '</code>): ';
            if (isset(self::AFTER_SAVE_INFO[(string) $n['type']][(string) $n['reason']])) {
                $text = strtr(self::AFTER_SAVE_INFO[(string) $n['type']][(string) $n['reason']],
                    ['{value}' => isset($n['value']) && is_string($n['value']) ? $n['value'] : '']);
                $infos .= $head . $esc($text) . '</li>';
                continue;
            }
            $items .= $head . $esc(self::AFTER_SAVE_TEXT[(string) $n['type']][(string) $n['reason']]) . '</li>';
        }
        if ($items === '' && $infos === '') return '';
        return '<div id="uv-after-save-notice" role="status" aria-live="polite" style="margin:8px 0;padding:8px 12px;border:1px solid #d9c48a;'
            . 'border-radius:4px;background:#fdf8e6;color:#5c4500;font-size:13px;max-width:900px">'
            . '<button type="button" aria-label="Close" onclick="this.parentNode.style.display=\'none\'" style="float:right;border:0;'
            . 'background:none;font-size:16px;line-height:1;cursor:pointer;color:inherit">&times;</button>'
            . '<b>Saved.</b>'
            . ($infos !== '' ? ' The module wrote:<ul style="margin:4px 0 0 18px;padding:0">' . $infos . '</ul>' : '')
            . ($items !== '' ? ($infos !== '' ? '' : ' ') . 'The check after the save found ' . (substr_count($items, '<li>') === 1 ? 'a value' : 'values') . ' to look at again:'
                . '<ul style="margin:4px 0 0 18px;padding:0">' . $items . '</ul>' : '')
            . '</div>';
    }

    /**
     * Shows, once, what the audit of this person's last form save found
     * (noteAfterSave). Runs on every project page, so it does nothing but
     * look for the session key unless there is something to show. Never on a
     * survey page, and only for a signed-in person.
     */
    public function redcap_every_page_top($project_id = null)
    {
        try {
            if (!$project_id) return;
            if (!function_exists('session_status') || session_status() !== PHP_SESSION_ACTIVE) return;
            if (!isset($_SESSION[self::afterSaveKey($project_id)])) return;
            if (defined('PAGE') && strpos((string) constant('PAGE'), 'surveys/') === 0) return;
            if ($this->currentUsername() === null) return;
            echo $this->afterSaveNoticeHtml($project_id, $this->takeAfterSaveNotes($project_id));
        } catch (\Throwable $e) {
            Faults::swallow($e, 'UniversalValidator::redcap_every_page_top');
        }
    }

    /**
     * Write what this request caught and carried on from (Faults) to the
     * module log as one uvalidate-faults entry, when the project's debug
     * setting is on (QUA-5): each place and exception class with its count,
     * never a message. Called as each hook returns; the counts start again
     * from nothing either way.
     */
    private function reportFaults($pid)
    {
        $f = Faults::take();
        if (!$f['places'] && !$f['dropped']) return;
        if (!$pid || !$this->debugEnabled($pid)) return;
        try {
            $this->log('uvalidate-faults', [
                'places'  => (string) json_encode($f['places']),
                'dropped' => (string) $f['dropped'],
            ]);
        } catch (\Throwable $e) {
            Faults::swallow($e, 'UniversalValidator::reportFaults');
        }
    }

    /**
     * Server-side safety net. redcap_save_record fires AFTER the write, so this
     * is a detection/audit hook, not a hard reject: the client "block save"
     * mode stops human form saves, and this hook logs invalid values for review
     * wherever REDCap invokes it. It mirrors the FULL client rule semantics —
     * single and pooled fields, check character, format pattern, and regex-only
     * (algorithm "none" + pattern) — so the audit has no rule-shape blind spots
     * (UV-003). Audit scope: fields on the SAVED instrument only, when the
     * instrument and data dictionary are known — an unrelated instrument's save
     * must not re-log an old invalid value (PER-001); when either is unknown
     * (some import/API contexts) every configured field is checked instead.
     */
    public function redcap_save_record($project_id, $record, $instrument, $event_id, $group_id, $survey_hash = null, $response_id = null, $repeat_instance = 1)
    {
        try {
            $this->auditSave($project_id, $record, $instrument, $event_id, $group_id, $survey_hash, $response_id, $repeat_instance);
        } finally {
            $this->reportFaults($project_id);
        }
    }

    /** The "reason" of the uvalidate-audit-error entry for a saved record REDCap returns nothing for (savedRecordUnseen). */
    const RECORD_UNSEEN = 'record-unseen';
    /** The project and record the save audit is checking ("pid\x1Frecord"), while it runs; null otherwise. */
    private $savingRecord = null;
    /** Whether REDCap returns nothing for that record (savedRecordUnseen), once asked; null until then. */
    private $savedUnseen = null;

    /**
     * Whether $record, which this save just wrote, is one REDCap's getData
     * returns nothing for, not even its record ID (wargame 2026-12-03, D3):
     * a save cut off part way can leave a record so. readValues reads an empty
     * answer as a record with every field blank, which holds for a record not
     * made yet but never for one being saved: every rule and counter then
     * passed in silence. Asked only during the save audit of this record,
     * after a read came back empty, with one read of the record ID at every
     * event, kept for the rest of the save. False when that cannot be told.
     */
    private function savedRecordUnseen($pid, $record)
    {
        if ($this->savingRecord !== (string) $pid . "\x1F" . (string) $record) return false;
        if ($this->savedUnseen !== null) return $this->savedUnseen;
        $this->savedUnseen = false;
        $pk = $this->recordIdFieldOf($pid);
        if ($pk === '') return false;
        try {
            $d = \REDCap::getData(['project_id' => $pid, 'return_format' => 'array', 'records' => [(string) $record], 'fields' => [$pk]]);
        } catch (\Throwable $e) {
            Faults::swallow($e, 'UniversalValidator::savedRecordUnseen');
            return false;
        }
        return $this->savedUnseen = is_array($d) && !isset($d[(string) $record]);
    }

    /** Why nothing was checked for a record REDCap returns nothing for (savedRecordUnseen), ending in $what. */
    private static function savedUnseenWhy($what)
    {
        return 'REDCap returns no data for this record, not even its record ID, though this save wrote to it'
            . ' (a save that REDCap stopped part way can leave a record so), so ' . $what;
    }

    /** The body of redcap_save_record(); see there. */
    private function auditSave($project_id, $record, $instrument, $event_id, $group_id, $survey_hash, $response_id, $repeat_instance)
    {
        // The module's own write of a counter number or a returned value runs
        // this hook again inside the audit: the outer audit's state comes back.
        $was = [$this->savingRecord, $this->savedUnseen];
        $this->savingRecord = (string) $project_id . "\x1F" . (string) $record;
        $this->savedUnseen = null;
        try {
            $this->auditSaveBody($project_id, $record, $instrument, $event_id, $group_id, $survey_hash, $response_id, $repeat_instance);
            // One entry for the whole save: the rules and the counters stopped at their first read.
            if ($this->savedUnseen === true) {
                $this->logAuditError($this->logMode($project_id), $project_id, $record, $instrument,
                    new \RuntimeException(self::savedUnseenWhy('no rule was checked and no counter gave a number for this save')),
                    'audit', self::RECORD_UNSEEN);
            }
        } finally {
            list($this->savingRecord, $this->savedUnseen) = $was;
        }
    }

    /** auditSave() without the record it marks as being saved. */
    private function auditSaveBody($project_id, $record, $instrument, $event_id, $group_id, $survey_hash, $response_id, $repeat_instance)
    {
        // Resolve the log-privacy mode FIRST, outside the try, so the error
        // path below can honor it too — an exception must never leak a record
        // ID that the project's mode says to hash or omit (SEC-003).
        $logMode = $this->logMode($project_id);
        $this->auditPid = $project_id;
        // The module's own write of the values a rule returns is a save of this
        // record too (ReturnedValues::applyReturns). It changes nothing a person
        // entered, so it is not audited a second time.
        if (self::$returnWriting) return;
        $this->returnQueue = [];
        $this->returnBarred = [];
        // A survey respondent's save: a mode whose returned values come from
        // other records writes nothing then (returnsWrittenOnSave).
        $this->surveySave = $survey_hash !== null && $survey_hash !== '';
        // One import saves many records in one request: a lookup answered for
        // an earlier one may no longer be true, and a read kept for the lookups
        // of this request shows this record as it was before this save.
        $this->existsLookupMemo = [];
        $this->refreshExistsReads($project_id, $record);
        // One evaluation budget per record: findingsDelta starts one when the
        // event/instance audit did not, and the next record of an import must
        // not inherit what this one spent.
        $this->temporalBudget = null;
        $this->arithBudget = null;
        try {
            // $project_id comes straight from the hook and is reliable in every
            // save context (form, survey, API, import, cron); $this->getProjectId()
            // is NOT (it can be null on import/API), so thread it explicitly into
            // EVERY settings/dictionary read (SEC-002).
            $rules = $this->getRules($project_id);
            if (!$rules) return;
            // Without mbstring or ctype the audit died part way and logged
            // only uvalidate-audit-error. It now stops here and says what is
            // missing, once per request (COMPAT-1).
            $missing = $this->missingPhpExtensions();
            if ($missing) {
                $this->logMissingExtensions($missing, 'save');
                return;
            }
            // Two phases when a rule returns values to fields (@UVRANGE
            // "return"): those rules are judged first, on both paths (the
            // event/instance audit too), and what they return is written before
            // the other rules read the record, so a rule that reads a returned
            // field judges the value this save wrote. Each phase reads the
            // record for itself and fails alone: an error in one is logged and
            // the other still runs.
            // @UVCOUNTER numbers come between the two (plan 5.9): after the
            // returned values are written, so a counter's "when" reads them,
            // and before the other rules, so each reads the number this save
            // gave. A rule that returns values never reads a counter's field
            // (markCounterChains). A failure there is logged and the audit
            // goes on.
            $returning = [];
            foreach ($rules as $i => $r) {
                if (empty($r['configError']) && ModeRegistry::returnFields($r)) $returning[$i] = true;
            }
            $phases = $returning ? [array_keys($returning), array_keys(array_diff_key($rules, $returning))] : [array_keys($rules)];
            $last = count($phases) - 1;
            foreach ($phases as $p => $only) {
                if ($p > 0) $this->applyReturns($logMode, $project_id, $record, $instrument, $event_id, $repeat_instance);
                if ($p === $last) {
                    try {
                        $this->assignCounters($rules, $logMode, $project_id, $record, $instrument, $event_id, $repeat_instance);
                    } catch (\Throwable $e) {
                        $this->logAuditError($logMode, $project_id, $record, $instrument, $e, 'counter');
                    }
                }
                if (!$only) continue;
                try {
                    $this->auditPhase($rules, $only, $project_id, $record, $instrument, $event_id, $group_id, $repeat_instance, $logMode);
                } catch (\Throwable $e) {
                    $this->logAuditError($logMode, $project_id, $record, $instrument, $e, 'audit');
                }
            }
        } catch (\Throwable $e) {
            // Never let an audit failure abort the save or vanish without a trace.
            $this->logAuditError($logMode, $project_id, $record, $instrument, $e, 'audit');
        } finally {
            // Whatever a phase returned and did not write yet (the last phase,
            // an early end): written here, once.
            $this->applyReturns($logMode, $project_id, $record, $instrument, $event_id, $repeat_instance);
        }
    }

    /**
     * One phase of the save audit: the rules whose indexes $only lists, out of
     * the project's $rules (all of them decide which fields are claimed
     * twice). The event/instance rules go first, then the others.
     */
    private function auditPhase(array $rules, array $only, $project_id, $record, $instrument, $event_id, $group_id, $repeat_instance, $logMode)
    {
        $only = array_fill_keys($only, true);
        try {
            $this->auditTemporalRules($rules, $project_id, $record, $instrument, $event_id, $repeat_instance, $logMode, array_keys($only));
        } catch (\Throwable $e) {
            foreach ($rules as $i => $rule) if (isset($only[$i]) && empty($rule['configError']) && TemporalRules::extended($rule)) {
                $this->logUnconfigurable($i, $rule['fields'], 'Extended audit incomplete: evaluation unavailable; run the validation scan.', $instrument, $event_id, $repeat_instance);
            }
        }
        $plain = array_filter($rules, function ($rule) { return !TemporalRules::extended($rule); });
        $rules = array_intersect_key($plain, $only);
        if (!$rules) return;

        // A field claimed by more than one live rule has no well-defined
        // verdict — the client refuses to attach a validator there, and the
        // server must not pick one arbitrarily. Mirror the client: skip.
        $dupes = [];
        foreach (self::duplicateFields($plain) as $f) $dupes[$f] = true;

        // Scope to the saved instrument when it is known (null = no filter).
        $onForm = $this->fieldsOnInstrument($project_id, $instrument);

        // A misconfigured rule checks nothing: the form shows its error, and a
        // survey tells the respondent "a configuration issue has been logged
        // for the study team". Log it, once per save, for each such rule on the
        // saved instrument (VAL-15); nothing wrote that entry before.
        foreach ($rules as $ruleIndex => $r) {
            if (empty($r['configError']) || $onForm === null) continue;
            $own = [];
            foreach ((isset($r['fields']) && is_array($r['fields'])) ? $r['fields'] : [] as $f) {
                if (is_string($f) && isset($onForm[$f])) $own[] = $f;
            }
            if ($own) {
                $this->logUnconfigurable($ruleIndex, $own, 'configuration error: ' . (string) $r['configError'],
                    $instrument, $event_id, $repeat_instance);
            }
        }

        // A survey save of an instrument shown one section per page: a rule
        // that reads another page's field does not block there. Said once for
        // each such rule, where the study team reads rule problems (AST-2).
        if ($this->surveySave && $onForm !== null) {
            foreach ($this->surveyCrossPageRules($rules, $project_id, $instrument) as $ruleIndex => $note) {
                $this->logUnconfigurable($ruleIndex, $note['fields'], $note['why'], $instrument, $event_id, $repeat_instance);
            }
        }

        // With no saved instrument every rule is in scope, and a required rule
        // would report a missing value on every form nobody has opened yet.
        // The scan asks a required rule only where its form was started
        // (R2O-2), so these rules are left to it (REQ-10).
        if ($onForm === null) {
            $rules = array_filter($rules, function ($r) {
                return ModeRegistry::modeOfType(isset($r['type']) ? (string) $r['type'] : '') !== 'required';
            });
            if (!$rules) return;
        }

        $fields = [];
        foreach ($rules as $r) {
            if (!empty($r['configError'])) continue;
            foreach ($r['fields'] as $f) {
                if (isset($dupes[$f])) continue;
                if ($onForm !== null && !isset($onForm[$f])) continue;
                $fields[$f] = true;
            }
        }

        // REVERSE DEPENDENCIES (H-02). A cross-form constraint lives on the
        // instrument carrying the tag, so editing only the REFERENCED side
        // used to change the relationship with nothing checking it: the
        // referenced form installs no client validator, and the audit's
        // instrument scope excluded the dependent rule. Silent corruption of
        // a previously valid pair, findable only by re-saving the host form
        // or running the manual scan.
        //
        // A rule is a dependant of this save when a field of its own is NOT on
        // the saved instrument but its assert/when REFERENCES a field that is.
        // Fields with identical tags are one rule, so a rule can have fields on
        // the saved form and on others: the first are audited with this save,
        // the others as a dependant. Such a rule used to be passed over whole,
        // and the change was not re-checked on the other form (CHOICES-4).
        // Those rules — and only those — are added back, so PER-001 still
        // holds: an unrelated instrument with no dependants reads no data and
        // audits nothing, exactly as before.
        $dependents = [];
        if ($onForm !== null) {
            foreach ($rules as $ruleIndex => $r) {
                if (!empty($r['configError'])) continue;
                $elsewhere = [];
                foreach ((isset($r['fields']) && is_array($r['fields'])) ? $r['fields'] : [] as $f) {
                    if (!isset($onForm[$f])) $elsewhere[] = $f;
                }
                if (!$elsewhere) continue;      // already audited by the normal scope
                // Conditions, operands and field lists: saving the form that
                // holds a @UVWINDOW "from" date moves every window counted
                // from it, and saving a @UVEXISTS "match" field or a
                // @UVUNIQUE "with" field moves the lookup that reads it.
                $touches = false;
                // A @UVEXISTS "in" field is read in OTHER records, so saving
                // it here moves nothing in this record ('lookup' role).
                foreach (ModeRegistry::refFields($r, ['cond', 'operand', 'fieldList'], ['lookup']) as $rf) {
                    if (isset($onForm[$rf])) { $touches = true; break; }
                }
                if (!$touches) continue;
                $dependents[$ruleIndex] = count($elsewhere) === count($r['fields']) ? 'only' : 'also';
                foreach ($elsewhere as $f) {
                    if (isset($dupes[$f])) continue;
                    $fields[$f] = true;
                }
            }
        }
        if (!$fields) return;

        // Parse each live rule's "when" condition ONCE (false sentinel for a
        // string that does not parse — auditRule surfaces it) and widen the
        // read set with every referenced field. Refs are deliberately NOT
        // instrument-filtered: a condition may look at any field on the
        // saved event, wherever it lives.
        $whenAst = [];
        $readSet = $fields;
        foreach ($rules as $ruleIndex => $r) {
            if (!empty($r['configError'])) continue;
            // Branch rules: pre-parse EVERY branch's condition (null = the
            // else branch, false = does not parse) — auditRule picks the
            // active branch per save.
            if (isset($r['branches']) && is_array($r['branches'])) {
                $asts = [];
                foreach ($r['branches'] as $bi => $b) {
                    if (!isset($b['when']) || !is_string($b['when']) || $b['when'] === '') {
                        $asts[$bi] = null;
                        continue;
                    }
                    $p = Logic::parse($b['when'], ModeRegistry::condOptions('when', ['arith' => true]));
                    if (empty($p['ok'])) { $asts[$bi] = false; continue; }
                    $asts[$bi] = $p['ast'];
                    foreach (Logic::referencedFields($p['ast']) as $ref) $readSet[$ref[0]] = true;
                }
                $whenAst[$ruleIndex] = ['branches' => $asts];
                continue;
            }
            if (!isset($r['when']) || !is_string($r['when']) || $r['when'] === '') continue;
            $p = Logic::parse($r['when'], ModeRegistry::condOptions('when', ['arith' => true]));
            if (empty($p['ok'])) { $whenAst[$ruleIndex] = false; continue; }
            $whenAst[$ruleIndex] = $p['ast'];
            foreach (Logic::referencedFields($p['ast']) as $ref) $readSet[$ref[0]] = true;
        }

        // Every other field a rule's configuration reads — the operands of
        // an "assert", the composite "with" fields of a unique rule, and
        // whatever a mode declares in php/modes.json — widens the read set
        // the same way, so the audit can evaluate the rule (mirrors the
        // "when" widening above).
        foreach ($rules as $r) {
            if (!empty($r['configError'])) continue;
            foreach (ModeRegistry::refFields($r) as $f) $readSet[$f] = true;
            // The fields a rule fills, on its own form: what they hold decides
            // whether a lookup that copies nothing leaves them (EXI-4,
            // returnsExists). The scan reads them too (scanPlan).
            foreach (ModeRegistry::returnFields($r) as $f) $readSet[$f] = true;
            // and what a required field's branching logic reads (REQ-1)
            foreach ($this->requiredBranchingRefs($project_id, $r) as $f) $readSet[$f] = true;
            // and what a reason field's branching logic reads (JUS-3)
            foreach ($this->justifyBranchingRefs($project_id, $r) as $f) $readSet[$f] = true;
        }

        // A survey response that is still open (REQ-5). REDCap saves each page
        // a respondent leaves (Next, Previous Page, Save & Return Later), so a
        // blank on a page not reached yet, or left for later, is no finding.
        // The rules of a mode with "surveySave": "complete" (@UVREQUIRED) are
        // judged once the instrument's status is Complete (2), which REDCap
        // sets when the respondent finishes. A status it could not read
        // leaves them judged, as before; the scan still covers open responses.
        // A dependant of such a mode waits the same way (REQ-3): a page turn
        // of an open response saved the form its "when" reads, and the blank
        // on the other form was logged before the respondent had finished.
        $statusField = null;
        if ($this->surveySave && is_string($instrument) && $instrument !== '') {
            foreach ($rules as $i => $r) {
                if (empty($r['configError']) && ModeRegistry::waitsForCompleteSurvey($r['type'] ?? '')) {
                    $statusField = $instrument . '_complete';
                    $readSet[$statusField] = true;
                    break;
                }
            }
        }

        // Read every audited + condition-referenced field for this exact
        // record/event/instance in ONE getData call instead of one call per
        // field (UV-007). keepArrays: checkbox refs arrive as code=>0/1 maps.
        $auditResolution = [];
        $values = $this->readValues($project_id, $record, array_keys($readSet), $event_id, $instrument, $repeat_instance, true, $auditResolution);

        // A FAILED read yields an empty value map, and an empty value map is
        // indistinguishable from "every field is blank" to every rule kind —
        // not just constraints. @UVREQUIRED would report a populated field as
        // blank, and a check rule would silently pass an invalid ID. There is
        // nothing to audit, so say so loudly and stop, rather than auditing
        // data we do not have (H-04).
        foreach ($auditResolution as $rstate) {
            if ($rstate === 'unreadable') {
                // a record REDCap returns nothing for: auditSave says so once for the save
                if ($this->savedUnseen === true) return;
                $this->logAuditError($logMode, $project_id, $record, $instrument,
                    new \RuntimeException('the saved values could not be read, so no rule was checked for this save'),
                    'audit');
                return;
            }
        }
        $surveyOpen = $statusField !== null && isset($values[$statusField]) && is_scalar($values[$statusField])
            && trim((string) $values[$statusField]) !== '' && trim((string) $values[$statusField]) !== '2';

        // HOST CONTEXTS for reverse dependencies (H-03). A dependant's field
        // lives on a DIFFERENT instrument, which may repeat while the form
        // being saved does not. Evaluating it in the trigger's single
        // context checked at most one instance — with a repeating host, the
        // real violations sat in instances nobody looked at, and the one
        // context that WAS examined reported the host field as belonging to
        // another repeating instrument.
        // The whole record is read ONCE, and only when a dependant exists, so
        // an unrelated instrument still reads nothing at all (PER-001).
        $hostContexts = null;
        $depResolution = [];    // host context key => resolution states, computed once
        if ($dependents) {
            $hostContexts = $this->saveHostContexts($project_id, $record, array_keys($readSet), $event_id, $instrument, $logMode);
        }

        // The unique rules of this save share their reads of the whole
        // project, one per event filter (PRF-1). Every rule below is caught on
        // its own, so nothing leaves the loop before endUniqueAudit().
        $this->beginUniqueAudit($rules, $project_id, $event_id);
        foreach ($rules as $ruleIndex => $rule) {
            if (!empty($rule['configError'])) continue; // logged above (VAL-15)
            if ($surveyOpen && ModeRegistry::waitsForCompleteSurvey($rule['type'] ?? '')) continue;
            // Each rule is isolated: one rule blowing up must not silently
            // abort the audit of every later rule (COR-002).
            try {
                // contexts that could not be enumerated are logged already
                if (isset($dependents[$ruleIndex]) && $hostContexts !== null) {
                    // The dependant is evaluated where it LIVES, once per host
                    // row. Running it over every same-event context instead
                    // turned one base-form violation into one log per unrelated
                    // repeat row of an unrelated instrument, each attributed to
                    // a form the rule has nothing to do with, and added a
                    // spurious "unconfigurable" for the trigger form's base row
                    // whenever the host repeated (H-03).
                    $h = $this->ruleHostForms($rule, $project_id);
                    if ($h['unknown']) {
                        $this->logUnconfigurable($ruleIndex, $h['unknown'],
                            'the instrument that owns this rule\'s field(s) could not be determined, so the '
                            . 'change on "' . (string) $instrument . '" could not be re-checked against it',
                            $instrument, $event_id, $repeat_instance);
                    }
                    foreach ($h['forms'] as $hostForm => $ownList) {
                        if ((string) $hostForm === (string) $instrument) continue;   // judged below, as part of this save
                        // Scope to the dependant's OWN fields, never the whole
                        // project, and report the HOST's instrument/instance so
                        // the log points at the field that is actually wrong
                        // rather than at whichever form happened to be saved
                        // (M-03).
                        $ownFields = array_fill_keys($ownList, true);
                        foreach ($this->hostContextsFor($hostContexts, $hostForm, $project_id) as $hk => $hctx) {
                            if (!isset($depResolution[$hk])) {
                                $depResolution[$hk] = $this->contextResolution($hctx, array_keys($readSet), $project_id);
                            }
                            $this->auditRule($rule, $ruleIndex, $hctx['values'], $dupes, $ownFields, $logMode,
                                $project_id, $record, $hostForm, $hctx['event_id'], $hctx['instance'],
                                isset($whenAst[$ruleIndex]) ? $whenAst[$ruleIndex] : null,
                                $depResolution[$hk], ['callerGroup' => $group_id, 'returnsHeld' => true]);
                        }
                    }
                }
                if (isset($dependents[$ruleIndex]) && $dependents[$ruleIndex] === 'only') continue;
                // 'page': where the saved values were entered, for the tags
                // that hide a field on one kind of page only (hiddenByTag).
                $this->auditRule($rule, $ruleIndex, $values, $dupes, $onForm, $logMode, $project_id, $record, $instrument, $event_id, $repeat_instance,
                    isset($whenAst[$ruleIndex]) ? $whenAst[$ruleIndex] : null, $auditResolution,
                    ['callerGroup' => $group_id, 'returnsHeld' => true, 'page' => $this->surveySave ? 'survey' : 'form']);
            } catch (\Throwable $e) {
                $this->logAuditError($logMode, $project_id, $record, $instrument, $e, 'rule ' . ($ruleIndex + 1));
            }
        }
        $this->endUniqueAudit();
    }

    /**
     * The contexts of one record the reverse-dependency pass evaluates a rule
     * in: every row of the record's event (the plain row and each repeat
     * instance), read once. Null when they could not be read (logged).
     */
    private function saveHostContexts($project_id, $record, array $fields, $event_id, $instrument, $logMode)
    {
        try {
            $whole = \REDCap::getData([
                'project_id' => $project_id, 'return_format' => 'array',
                'records' => [$record], 'fields' => $fields,
            ]);
            if (is_array($whole) && isset($whole[$record]) && is_array($whole[$record])) {
                $out = [];
                foreach (self::recordContexts($whole[$record]) as $hctx) {
                    // Same event only: a save cannot speak for another event.
                    if ($event_id && (string) $hctx['event_id'] !== (string) $event_id) continue;
                    $out[] = $hctx;
                }
                return $out;
            }
        } catch (\Throwable $e) {
            $this->logAuditError($logMode, $project_id, $record, $instrument, $e, 'dependent contexts');
        }
        return null;
    }

    /**
     * Validate one rule's fields against the values read for this save, and
     * log the findings. Thin wrapper: the verdicts come from ruleFindings(),
     * the ONE dispatch shared with the project scan page — the hook and the
     * scan can never disagree about what a violation is.
     */
    private function auditRule(array $rule, $ruleIndex, array $values, array $dupes, $onForm, $logMode, $project_id, $record, $instrument, $event_id, $repeat_instance, $whenAst = null, array $resolution = [], array $meta = [])
    {
        $meta['instance'] = $repeat_instance;
        // How this save's log names records and people: an evaluator that
        // keeps an entry of its own for the save (findingsWriteonce) asks.
        $meta['logMode'] = $logMode;
        // The save audit also works out the values a rule returns to fields
        // (the scan, which calls ruleFindings itself, does not): they are
        // queued and written once the audit is done (applyReturns), unless
        // this save writes nothing for the rule's mode (returnsWrittenOnSave).
        // Then they are not worked out at all: no lookup asks for them.
        $meta['returns'] = $this->returnsWrittenOnSave($rule, $project_id);
        $f = $this->ruleFindings($rule, $ruleIndex, $values, $dupes, $onForm, $project_id, $record, $event_id, $whenAst, $resolution, $meta);
        if (isset($f['returns']) && is_array($f['returns'])) {
            // The write goes in under the name of the person who saved, so it
            // goes only into forms that person may change (EXS-3). A save of
            // another form (a "match" field's, an input's) judges the rule
            // too, and its saver may only read the form the rule fills.
            $barred = $this->returnsBarred($project_id, $f['returns']);
            if ($barred) {
                $this->returnBarred[] = ['rule' => $ruleIndex, 'fields' => (isset($rule['fields']) && is_array($rule['fields'])) ? $rule['fields'] : [],
                                         'values' => $barred, 'event' => $event_id, 'instance' => $repeat_instance, 'instrument' => $instrument,
                                         'started' => array_flip(self::startedReturns($rule, $barred))];
                $f['returns'] = array_diff_key($f['returns'], $barred);
            }
            $this->queueReturns($f['returns'], (isset($rule['fields']) && is_array($rule['fields'])) ? $rule['fields'] : [], $event_id, $repeat_instance,
                self::looseReturns($rule, $f['returns']), self::startedReturns($rule, $f['returns']));
        }
        foreach ($f['unconfigurable'] as $u) {
            $this->logUnconfigurable($ruleIndex, $u['fields'], $u['why'], $instrument, $event_id, $repeat_instance);
        }
        foreach ($f['invalid'] as $v) {
            $extra = [];
            if (isset($v['asOf'])) $extra['as_of'] = (string) $v['asOf'];
            // A growth finding: its reference, and its z-score only where the
            // log keeps the value itself. The z-score, the reference, the sex
            // and the age give the measurement back to within a rounding, so a
            // log that keeps no value (none) or only its keyed hash (hashed)
            // must not keep the z-score either.
            if (isset($v['z']) && $logMode === 'raw') $extra['z'] = (string) $v['z'];
            if (isset($v['reference'])) $extra['reference'] = (string) $v['reference'];
            // A @UVDELTA finding: the reference it compared with (rule text, never a value).
            if (isset($v['vs'])) $extra['vs'] = (string) $v['vs'];
            // What a mode's findings carry for the log (php/modes.json findingKeys).
            foreach (ModeRegistry::findingKeys() as $fk => $to) {
                if (isset($to['log'], $v[$fk]) && is_scalar($v[$fk])) $extra[$to['log']] = (string) $v[$fk];
            }
            // A broken rule saved with a reason (@UVJUSTIFY): logged apart from the
            // open ones, naming the reason field. The reason itself is never logged.
            $justified = !empty($v['justified']) && isset($v['justifiedBy']);
            if ($justified) $extra['justified_by'] = (string) $v['justifiedBy'];
            // A reason written for an earlier value released nothing (JUS-1): the entry names the reason field.
            if (!$justified && isset($v['reasonStale']) && is_string($v['reasonStale'])) $extra['reason_stale'] = $v['reasonStale'];
            $this->logInvalid($logMode, $project_id, $record, $v['field'], $v['value'], $v['algo'], $v['type'], $instrument, $event_id, $repeat_instance, $v['reason'],
                $extra, $justified ? 'uvalidate-justified' : 'invalid-id-saved');
            // The person who saved is told on the next page (a reason given with @UVJUSTIFY settles it).
            if (!$justified) $this->noteAfterSave($project_id, $record, $instrument, $v);
        }
        foreach ((isset($f['unevaluated']) ? $f['unevaluated'] : []) as $u) {
            $this->logNotEvaluated($logMode, $project_id, $record, $ruleIndex, $u, $instrument, $event_id, $repeat_instance);
        }
    }

    /**
     * One rule's verdicts against ONE set of values (one record/event/instance
     * context). Pure evaluation — no logging, no instrument scoping beyond the
     * caller's $onForm filter — so the redcap_save_record audit (which logs)
     * and the project scan page (which collects) share this single dispatch.
     *
     * $whenAst: pre-parsed condition AST(s) from the hook, or null — null makes
     * this method parse the rule's own "when" (and each branch's) itself, the
     * path the scan takes. $meta carries what the caller knows about the
     * record beyond its values: 'dag' (the record's Data Access Group, null for
     * none; absent = not known, read when a rule needs it). Returns:
     *   ['invalid'         => [ ['field','value','algo','type','reason'], ... ],
     *    'unconfigurable'  => [ ['fields' => [...], 'why' => string], ... ],
     *    'unevaluated'     => [ ['field', 'why', ...], ... ] (optional: values a
     *                         growth rule could not work out a z-score for),
     *    'returns'         => [field => text, ...]]   (only when $meta['returns'] asks, and
     *                          only for a rule that returns values: "" empties the field, a
     *                          field not named keeps its value; see ReturnedValues)
     */
    private function ruleFindings(array $rule, $ruleIndex, array $values, array $dupes, $onForm, $project_id, $record, $event_id, $whenAst = null, array $resolution = [], array $meta = [])
    {
        $out = ['invalid' => [], 'unconfigurable' => []];

        // Branched rule (several conditional rules share this field): pick the
        // branch whose condition is true for THIS context and evaluate under
        // its configuration. Semantics mirror the client and are specified in
        // php/Branching.php: one active -> validate; none -> the else branch
        // if present, otherwise inert; more than one -> a branch conflict is
        // a reportable configuration problem, never a silent pass and never a
        // guessed algorithm. A mode with branch groups (@UVRANGE: one group
        // per reference) makes that choice once per group and evaluates every
        // group's pick (Branching).
        if (isset($rule['branches']) && is_array($rule['branches'])) {
            if ($whenAst === null) {
                // Scan path: parse each branch condition here (false = no parse).
                $asts = [];
                foreach ($rule['branches'] as $bi => $b) {
                    if (!isset($b['when']) || !is_string($b['when']) || $b['when'] === '') continue;
                    $p = Logic::parse($b['when'], ModeRegistry::condOptions('when', ['arith' => true]));
                    $asts[$bi] = empty($p['ok']) ? false : $p['ast'];
                }
            } else {
                $asts = (is_array($whenAst) && isset($whenAst['branches'])) ? $whenAst['branches'] : [];
            }
            $groupMode = ModeRegistry::modeOfType(isset($rule['type']) ? $rule['type'] : '');
            $groupKey = ModeRegistry::branchGroup($groupMode);
            $active = [];   // group => [branch index, ...]
            $else = [];     // group => branch index
            $groups = [];   // group => true, in branch order
            // A group whose branch cannot be chosen (an unparseable or
            // unresolvable "when") => why. It sets aside that group only: the
            // other groups of the field are still judged, as on the page
            // (QRID_activeVariants). With one group that is the whole field.
            $broken = [];
            foreach ($rule['branches'] as $bi => $b) {
                $g = Branching::groupOf($b, $groupKey);
                $groups[$g] = true;
                if (!isset($b['when']) || !is_string($b['when']) || $b['when'] === '') {
                    $else[$g] = $bi;
                    continue;
                }
                if (isset($broken[$g])) continue;
                $ast = isset($asts[$bi]) ? $asts[$bi] : false;
                if (!is_array($ast)) {
                    $broken[$g] = ['cannot be evaluated', null];
                    continue;
                }
                // A SELECTOR we could not resolve makes the whole branch decision
                // undecidable, and the failure is asymmetric: an unresolved
                // selector merely leaves a plain rule inert, but here it silently
                // hands control to the FALLBACK branch, which then enforces —
                // flagging the field, blocking the save and logging a violation
                // of a rule the designer never meant to apply to this context.
                // Refuse the whole decision rather than pick a branch from a
                // value we never read (H-01).
                foreach (Logic::referencedFields($ast) as $ref) {
                    $state = isset($resolution[$ref[0]]) ? $resolution[$ref[0]] : 'ok';
                    if ($state !== 'ok') {
                        $broken[$g] = [$state, $ref[0]];
                        continue 2;
                    }
                }
                $limited = false;
                $on = Logic::evaluate($ast, $values, Logic::BLANK_INERT, !empty($b['caseSensitive']), $this->conditionNumbers($project_id), $this->missingDataCodes($project_id),
                    false, $this->evaluationCharge($project_id), $limited);
                // arithmetic not worked out: no branch can be chosen from it, and the
                // problem says so, not the words of a condition that does not parse
                if ($limited) { $broken[$g] = ['limit', null]; continue; }
                if ($on) $active[$g][] = $bi;
            }
            if ($broken && count($groups) === 1) {
                // One group: the field as a whole is not checked.
                list($state, $refField) = reset($broken);
                $out['unconfigurable'][] = ['fields' => $rule['fields'], 'why' => $refField === null
                    ? ($state === 'limit' ? self::arithLimitWhy('when', 'a branch "when" condition') : 'a branch "when" condition cannot be evaluated') . ' — field skipped'
                    : 'a branch "when" condition ' . self::resolutionProblem($state, $refField)
                      . ' No branch can be chosen, so the field is not checked here.'];
                return $out;
            }
            // A branch conflict leaves the whole field unchecked, so it is
            // reported alone, before any group set aside says the rest of
            // the field is checked.
            foreach ($active as $g => $list) {
                if (isset($broken[$g])) continue;
                if (count($list) > 1) {
                    $out['unconfigurable'][] = ['fields' => $rule['fields'],
                        'why' => 'more than one "when" condition is true for this field (branch conflict) — field skipped: "'
                        . $rule['branches'][$list[0]]['when'] . '" | "' . $rule['branches'][$list[1]]['when'] . '"'];
                    return $out;
                }
            }
            $groupName = ModeRegistry::branchGroupName($groupMode) ?: 'group';
            // Every group set aside: no part of the field is checked, and each
            // message says so. Otherwise each names the part it leaves out.
            $none = count($broken) === count($groups);
            foreach ($broken as $g => $bk) {
                $which = $g === '' ? 'the limits without a ' . $groupName : 'the ' . $groupName . ' "' . $g . '"';
                $part = $g === '' ? 'those limits are' : 'that ' . $groupName . ' is';
                $out['unconfigurable'][] = ['fields' => $rule['fields'], 'why' => $bk[1] === null
                    ? ($bk[0] === 'limit' ? self::arithLimitWhy('when', 'a branch "when" condition for ' . $which) : 'a branch "when" condition for ' . $which . ' cannot be evaluated')
                      . ' — ' . ($none ? 'field skipped' : $part . ' skipped')
                    : 'a branch "when" condition for ' . $which . ' ' . self::resolutionProblem($bk[0], $bk[1])
                      . ($none ? ' No branch can be chosen, so the field is not checked here.'
                               : ' No branch of it can be chosen, so ' . $part . ' not checked here; the rest of the field is.')];
            }
            // A rule with several groups names the group on each finding (its
            // "locus"), so the findings of two references on one field keep
            // identities of their own (Scan\Hmac::findingIdentity).
            $several = (isset($rule['_groups']) ? (int) $rule['_groups'] : count($groups)) > 1;
            // What the rule returns to fields (only when the audit asks): each
            // group owns the fields of all its branches. The picked branch
            // fills its own and the group's other fields are emptied; so are
            // a group's fields when no branch of it applies. A group set
            // aside, or whose pick could not be judged (no 'returns': an input
            // that could not be resolved), keeps what its fields hold.
            $returns = [];
            $held = array_keys($broken);
            $sub = $meta;
            unset($sub['returnOwner'], $sub['returnKeep']);
            foreach (array_keys($groups) as $g) {
                if (isset($broken[$g])) continue;
                if (isset($active[$g])) $pick = $active[$g][0];
                elseif (isset($else[$g])) $pick = $else[$g];
                else continue;   // no branch of this group applies to this context
                $branch = $rule['branches'][$pick];
                unset($branch['when']);
                $flat = array_merge([
                    'type'   => isset($rule['type']) ? $rule['type'] : 'single',
                    'fields' => $rule['fields'],
                ], $branch);
                $r = $this->ruleFindings($flat, $ruleIndex, $values, $dupes, $onForm, $project_id, $record, $event_id, null, $resolution, $sub);
                // Each finding names the branch that judged it, so a report can show
                // that branch's message and limits (ScanDimensions keeps one
                // snapshot per branch), not the first branch's or none.
                foreach ($r['invalid'] as $v) {
                    $v['branch'] = $pick;
                    if ($several && !isset($v['locus'])) $v['locus'] = (string) $g;
                    $out['invalid'][] = $v;
                }
                foreach ($r['unconfigurable'] as $u) $out['unconfigurable'][] = $u;
                foreach ((isset($r['unevaluated']) ? $r['unevaluated'] : []) as $u) $out['unevaluated'][] = $u + ['branch' => $pick];
                if (isset($r['returns']) && is_array($r['returns'])) $returns = array_merge($returns, $r['returns']);
                else $held[] = $g;
            }
            if (!empty($meta['returns'])) {
                $returns = array_merge(self::ownedReturns($rule, $meta, $held), $returns);
                if ($returns) $out['returns'] = $returns;
            }
            // judged by the branch it picked, justified by the field's reason (justifyBy is the rule's, never a branch's)
            return $this->markJustified($out, $rule, $values, $project_id, $resolution, $record, $event_id,
                isset($meta['instance']) ? $meta['instance'] : 1);
        }

        $type    = isset($rule['type']) && $rule['type'] !== '' ? $rule['type'] : 'single';
        $mode    = ModeRegistry::modeOfType($type);

        // An algorithm outside the whitelist would make CheckCharacter::compute
        // throw inside validateId, which reads as "invalid ID" — a config
        // problem must never be reported as a data problem. Only modes that
        // carry an algorithm (php/modes.json "hasAlgorithm") take this gate.
        if (ModeRegistry::hasAlgorithm($mode)) {
            $algo = isset($rule['algorithm']) && $rule['algorithm'] !== '' ? $rule['algorithm'] : 'iso7064_mod37_36';
            if (!in_array($algo, AnnotationRules::ALGORITHMS, true)) {
                $out['unconfigurable'][] = ['fields' => $rule['fields'], 'why' => 'unknown algorithm "' . $algo . '"'];
                return $out;
            }
        }

        // Conditional rule: evaluate the "when" against this context's values
        // (missing/empty ref => ''). False => the rule is inert here, mirroring
        // the client gate. The hook pre-parses conditions ($whenAst array, or
        // false when a stored condition no longer parses — surfaced, never a
        // silent pass); the scan passes null and the condition is parsed here.
        if (isset($rule['when']) && $rule['when'] !== '') {
            if ($whenAst === null) {
                $p = Logic::parse($rule['when'], ModeRegistry::condOptions('when', ['arith' => true]));
                $whenAst = empty($p['ok']) ? false : $p['ast'];
            }
            if (!is_array($whenAst)) {
                $out['unconfigurable'][] = ['fields' => $rule['fields'], 'why' => 'the "when" condition cannot be evaluated — rule skipped'];
                return $out;
            }
            // The gate gets the SAME resolution guard as the assert below. A
            // "when" over a reference this context could not resolve (off-event,
            // a different repeating instrument, a failed read) would otherwise be
            // evaluated against a '' that was never read, silently turning the
            // rule off — or on — for the wrong reason. Surface it instead.
            foreach (Logic::referencedFields($whenAst) as $ref) {
                $state = isset($resolution[$ref[0]]) ? $resolution[$ref[0]] : 'ok';
                if ($state !== 'ok') {
                    $out['unconfigurable'][] = ['fields' => $rule['fields'],
                        'why' => 'the "when" condition ' . self::resolutionProblem($state, $ref[0])];
                    return $out;
                }
            }
            $limited = false;
            $on = Logic::evaluate($whenAst, $values, Logic::BLANK_INERT, !empty($rule['caseSensitive']), $this->conditionNumbers($project_id), $this->missingDataCodes($project_id),
                false, $this->evaluationCharge($project_id), $limited);
            if ($limited) {
                // never a silent pass: the rule could not be checked
                $out['unconfigurable'][] = ['fields' => $rule['fields'], 'why' => self::arithLimitWhy('when') . ' — field skipped'];
                return $out;
            }
            if (!$on) {
                // inert here: nothing to report, and the fields it returns to are emptied
                if (!empty($meta['returns']) && ($blank = self::ownedReturns($rule, $meta))) $out['returns'] = $blank;
                return $out;
            }
        }

        // A field marked with a Missing Data Code holds the code, not an
        // answer, and REDCap does not validate it either: a mode that judges
        // the value (php/modes.json "missingCodes":"skip") leaves it alone.
        // @UVREQUIRED ("answer") counts the code as an answer.
        $codes = $this->missingDataCodes($project_id);
        $meta['missingCodes'] = $codes;

        // What the rule returns to fields (php/modes.json "returns"), worked out
        // before the skip below: a measurement marked with a Missing Data Code
        // has no z-score, but the bounds of its range do not need one.
        $ret = null;
        if (!empty($meta['returns'])) {
            $rt = ModeRegistry::returns($mode);
            // The record and event go last: a lookup ("returnsExists") needs
            // them, a growth rule ("returnsRange") does not take them.
            if ($rt !== null) $ret = $this->{$rt['method']}($rule, $values, $dupes, $onForm, $project_id, $resolution, $meta, $record, $event_id);
        }

        if ($codes && ModeRegistry::missingCodes($mode) === 'skip') {
            $kept = [];
            foreach ($rule['fields'] as $f) {
                if (!self::isMissingCode(isset($values[$f]) ? $values[$f] : null, $codes)) $kept[] = $f;
            }
            if (!$kept) return $this->withReturned($out, $ret, $rule, $meta);
            $rule['fields'] = $kept;
        }

        // The mode's own verdict (php/modes.json "evaluator"). Every evaluator
        // takes the same ten arguments; $meta carries the Missing Data Codes
        // and what the rule returns, which only some of them read (REQ-13).
        $evaluator = ModeRegistry::evaluator($mode);
        return $this->withReturned($this->markJustified(
            $this->$evaluator($rule, $type, $values, $dupes, $onForm, $project_id, $record, $event_id, $resolution, $meta),
            $rule, $values, $project_id, $resolution, $record, $event_id, isset($meta['instance']) ? $meta['instance'] : 1), $ret, $rule, $meta);
    }

    /**
     * Marks each finding in $out justified, with justifiedBy, whose field
     * has its reason given in the same record, event and instance ($values):
     * the reason field named in the rule's justifyBy (applyJustify) holds a
     * reason (Logic::reasonGiven). A reason field that was not read leaves
     * the finding open, and so do Missing Data Codes that could not be read:
     * a code is no reason, and without the list no value can be told apart
     * from one.
     *
     * The reason field's resolution needs no test of its own. readValues
     * returns a value only for a field it resolved. A scan or host context
     * judges only the fields of its own form ($onForm), and the reason field
     * sits on that same form (annotateJustifyDictionary; @UVJUSTIFY is an
     * annotation tag only), so resolveOne finds it wherever it finds the
     * field. Drop the same-form refusal and this needs the test again.
     *
     * A REASON THE PERSON CANNOT SEE GIVES NONE (JUS-3). The page takes no
     * reason from a field REDCap's branching logic hides, so a value still
     * stored in one releases nothing here either. Logic that cannot be read
     * leaves the reason standing: the page shows such a field.
     *
     * A REASON STANDS FOR THE VALUE IT WAS SAVED WITH (JUS-1). A reason last
     * saved before the field's value was last saved was written for an
     * earlier value (reasonOlderThanValue): the finding stays open and
     * carries the reason field as 'reasonStale', which the audit logs as
     * reason_stale. The page asks the same (QRIDJustifyInit, pageJustify).
     */
    private function markJustified(array $out, array $rule, array $values, $project_id, array $resolution, $record, $event_id, $instance)
    {
        if (empty($out['invalid']) || !isset($rule['justifyBy']) || !is_array($rule['justifyBy'])) return $out;
        $codes = null;
        foreach ($out['invalid'] as $k => $v) {
            $f = isset($v['field']) ? (string) $v['field'] : '';
            $reason = isset($rule['justifyBy'][$f]) && is_string($rule['justifyBy'][$f]) ? $rule['justifyBy'][$f] : '';
            if ($reason === '' || !array_key_exists($reason, $values)) continue;
            if ($codes === null) {
                $codes = $this->missingDataCodes($project_id);
                // the codes come from the project object: either read failing leaves them unknown
                $unread = isset($this->configUnread[(int) $project_id]) ? $this->configUnread[(int) $project_id] : [];
                if (isset($unread['the missing data codes']) || isset($unread['the project\'s design'])) return $out;
            }
            if (!Logic::reasonGiven($values[$reason], $codes)) continue;
            if ($this->branchingShows($project_id, $reason, $values, $resolution) === false) continue;
            if ($this->reasonOlderThanValue($project_id, $record, $event_id, $instance, $f, $reason)) {
                $out['invalid'][$k]['reasonStale'] = $reason;
                continue;
            }
            $out['invalid'][$k]['justified'] = true;
            $out['invalid'][$k]['justifiedBy'] = $reason;
        }
        return $out;
    }

    /**
     * Whether the reason in $reason was last saved before the value of
     * $field, on this record, event and instance (JUS-1): REDCap's log holds
     * a save of the field that is newer than the newest save of the reason
     * field. REDCap logs a field only in a save that changes it, so a value
     * and a reason written in one save carry one time and the reason stands;
     * a value changed alone afterwards makes the reason older. Times are the
     * log's, to the second.
     *
     * When the log cannot say (it cannot be read, runs past the reader's
     * cap, does not hold the record's start, or shows no save of either
     * field, as for a checkbox, whose options it logs one by one) the answer
     * is no and the reason stands as given: what cannot be told is only its
     * age, and the reason itself is on record.
     */
    private function reasonOlderThanValue($pid, $record, $event_id, $instance, $field, $reason)
    {
        if ($record === null || (string) $record === '' || $pid === null) return false;
        try {
            $history = $this->valueHistory($pid);
            if (!is_object($history)) return false;
            $newest = function ($f) use ($history, $record, $event_id, $instance) {
                $h = $history->saves($record, $event_id, max(1, (int) $instance), $f);
                if ($h['state'] !== 'read' || !$h['saves']) return null;
                $ts = (string) $h['saves'][count($h['saves']) - 1]['ts'];
                return preg_match('/^\d{14}$/D', $ts) ? $ts : null;
            };
            $valueAt = $newest($field);
            if ($valueAt === null) return false;
            $reasonAt = $newest($reason);
            return $reasonAt !== null && strcmp($reasonAt, $valueAt) < 0;
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * Unique mode (@UVUNIQUE): the race backstop. The browser prevents the
     * common case live via the AJAX check; two near-simultaneous submits
     * can both pass it, so the audit re-checks the SAVED value against
     * every other record. (The scan page does NOT take this path — it
     * detects duplicates in one aggregate pass over the scanned data
     * instead of one whole-project read per record.)
     */
    private function findingsUnique(array $rule, $type, array $values, array $dupes, $onForm, $project_id, $record, $event_id, array $resolution, array $meta = [])
    {
        $out = ['invalid' => [], 'unconfigurable' => []];
        $with  = (isset($rule['uniqueWith']) && is_array($rule['uniqueWith'])) ? $rule['uniqueWith'] : [];
        $also  = (isset($rule['uniqueAlso']) && is_array($rule['uniqueAlso'])) ? $rule['uniqueAlso'] : [];
        $scope = isset($rule['uniqueScope']) ? $rule['uniqueScope'] : 'project';
        $max = isset($rule['uniqueMax']) ? (int) $rule['uniqueMax'] : 1;
        foreach ($rule['fields'] as $field) {
            if (isset($dupes[$field])) continue;
            if ($onForm !== null && !isset($onForm[$field])) continue;
            $value = isset($values[$field]) ? $values[$field] : null;
            if ($value === null || is_array($value) || Logic::lookupTrim($value) === '') continue;
            if (isset($rule['uniqueRecordResults'])) {
                if (!array_key_exists($field,$rule['uniqueRecordResults']) || $rule['uniqueRecordResults'][$field] === null) {
                    $out['unconfigurable'][]=['fields'=>[$field],'why'=>'Record uniqueness could not be resolved.'];
                } elseif ($rule['uniqueRecordResults'][$field] === false) {
                    $out['invalid'][]=['field'=>$field,'value'=>$value,'algo'=>'unique','type'=>'unique']
                        + ($max > 1 ? ['reason'=>'over-limit','max'=>$max] : ['reason'=>'duplicate-value']);
                }
                continue;
            }
            // A composite part this context could not read is not a blank
            // (UNQ-2): compared as one, every reuse at another site was a
            // duplicate. The scan refuses it in the same words.
            foreach ($with as $w) {
                $state = isset($resolution[$w]) ? $resolution[$w] : 'ok';
                if ($state !== 'ok') {
                    $out['unconfigurable'][] = ['fields' => [$field],
                        'why' => 'the unique rule\'s composite key ' . self::resolutionProblem($state, $w)];
                    continue 2;
                }
            }
            $cand = [$field => (string) $value];
            foreach ($with as $w) {
                $cand[$w] = (isset($values[$w]) && !is_array($values[$w])) ? (string) $values[$w] : '';
            }
            // "max": the other holders are counted, up to max, and never named.
            if ($max > 1) {
                $held = $this->countHolders($project_id, $field, $with, $scope, $cand, $record, $event_id, null, $max,
                                            empty($rule['caseSensitive']), null, $also);
                if (!is_int($held)) {
                    // Said once for each place of the instrument (logUnconfigurable, PRF-9).
                    $out['unconfigurable'][] = ['fields' => [$field], 'why' => $held === 'skipped' ? $this->auditReadSkippedWhy()
                        : 'the records sharing the value were not counted: ' . self::holderProblem($held, true)];
                } elseif ($held >= $max) {
                    $out['invalid'][] = ['field' => $field, 'value' => $value, 'algo' => 'unique', 'type' => 'unique',
                                         'reason' => 'over-limit', 'max' => $max];
                }
                continue;
            }
            $col = $this->findCollision($project_id, $field, $with, $scope, $cand, $record, $event_id, null, false,
                                        empty($rule['caseSensitive']), null, $also);
            if ($col === false) {
                $out['unconfigurable'][] = ['fields' => [$field],
                    'why' => $this->liveReadSkipped ? $this->auditReadSkippedWhy() : 'the saved values could not be read to compare with'];
            } elseif ($col !== null) {
                $out['invalid'][] = ['field' => $field, 'value' => $value, 'algo' => 'unique', 'type' => 'unique', 'reason' => 'duplicate-value'];
            }
        }
        return $out;
    }

    /**
     * Exists mode (@UVEXISTS): the saved value must already be saved somewhere
     * else — a record ID of this project, or a value of the "in" field in some
     * entry, narrowed by "event", "scope" and "match". A blank value checks
     * nothing, and so does a blank "match" field of this record (the entry it
     * would narrow to is not known yet). A lookup that cannot be completed is a
     * rule problem ("lookup-unavailable"), never a pass and never a finding.
     *
     * The audit asks findExisting() per value; a scan request builds one index
     * of the searched field per rule and answers every record from it
     * ($meta['existsIndex'], set by scanRecord).
     */
    private function findingsExists(array $rule, $type, array $values, array $dupes, $onForm, $project_id, $record, $event_id, array $resolution, array $meta = [])
    {
        $out = ['invalid' => [], 'unconfigurable' => []];
        // A branch the scan's plan found another project will not answer for
        // this person (scanPlan): reported for every value it would have checked.
        $refused = (isset($rule['existsScanRefused']) && is_string($rule['existsScanRefused'])) ? $rule['existsScanRefused'] : null;
        $locals = (isset($rule['existsLocal']) && is_array($rule['existsLocal'])) ? $rule['existsLocal'] : [];
        foreach ($rule['fields'] as $field) {
            if (isset($dupes[$field])) continue;
            if ($onForm !== null && !isset($onForm[$field])) continue;
            $value = isset($values[$field]) ? $values[$field] : null;
            if ($value === null || is_array($value) || Logic::lookupTrim($value) === '') continue;
            if ($refused !== null) {
                $out['unconfigurable'][] = ['fields' => [$field], 'why' => $refused];
                continue;
            }
            $lv = [];
            foreach ($locals as $lf) {
                $state = isset($resolution[$lf]) ? $resolution[$lf] : 'ok';
                if ($state !== 'ok') {
                    $out['unconfigurable'][] = ['fields' => [$field],
                        'why' => 'the "match" field ' . self::resolutionProblem($state, $lf) . ' — field not checked'];
                    continue 2;
                }
                $v = isset($values[$lf]) ? $values[$lf] : '';
                // nothing to narrow by yet (blank, or a Missing Data Code)
                if (is_array($v) || Logic::lookupTrim($v) === '' || self::isMissingCode($v, isset($meta['missingCodes']) ? $meta['missingCodes'] : [])) continue 2;
                $lv[$lf] = Logic::lookupTrim($v);
            }
            $r = $this->existsLookup($project_id, $this->existsAskedOnSave($project_id, $rule, $field, $meta),
                Logic::lookupTrim($value), $lv, $event_id, $record, $meta);
            if ($r['state'] === 'not-found') {
                // "filtered": the value is saved, but no entry holding it meets "where".
                $out['invalid'][] = ['field' => $field, 'value' => $value, 'algo' => 'exists', 'type' => 'exists',
                                     'reason' => !empty($r['filtered']) ? 'filtered' : 'not-found'];
            } elseif ($r['state'] !== 'found') {
                $out['unconfigurable'][] = ['fields' => [$field],
                    'why' => 'the lookup in ' . self::existsSourceName($rule) . ' could not be completed (lookup-unavailable'
                           . (isset($r['why']) && $r['why'] !== null ? ': ' . $r['why'] : '') . ')'
                           . ' — field not checked; check it again later'];
            }
        }
        return $out;
    }

    /**
     * What an exists rule with "return" copies into this record's fields in
     * one context, for the save (ReturnedValues): 'values' is field here =>
     * the value REDCap stores, "" emptying the field; null keeps what every
     * field holds, with the reason in 'problem' when it is one to log. Null
     * when the tagged field is not on the form audited. The browser twin is
     * QRIDExistsInit, fed by existsCheck.
     *
     * The rule owns its fields: a blank value (or a Missing Data Code) and a
     * value that is not found empty them. Values of another record go only to
     * a person who may read them, so nothing is copied when the save has no
     * signed-in user (a job, an API call REDCap runs without one; a survey
     * save never gets here, returnsWrittenOnSave), nor when the person who
     * saved may not open the form of every field the lookup reads
     * (existsReadFields; in another project, crossLookup asks the same). Nothing is
     * copied when the entries found disagree on the values, or are all in
     * other Data Access Groups than the saver's, or when the lookup could not
     * be made (findingsExists logs that one).
     */
    private function returnsExists(array $rule, array $values, array $dupes, $onForm, $project_id, array $resolution, array $meta, $record = null, $event_id = null)
    {
        $ret = (isset($rule['existsReturn']) && is_array($rule['existsReturn'])) ? $rule['existsReturn'] : [];
        if (!$ret) return ['values' => [], 'problem' => null, 'field' => null];
        $field = null;
        foreach ((isset($rule['fields']) && is_array($rule['fields'])) ? $rule['fields'] : [] as $f) {
            if (isset($dupes[$f])) continue;
            if ($onForm !== null && !isset($onForm[$f])) continue;
            $field = $f;
            break;
        }
        if ($field === null) return null;
        $keep = function ($why = null) use ($field) { return ['values' => null, 'problem' => $why, 'field' => $field]; };
        $targets = '"[' . implode(']", "[', array_values($ret)) . ']"';
        $codes = (isset($meta['missingCodes']) && is_array($meta['missingCodes'])) ? $meta['missingCodes'] : [];
        $raw = (isset($values[$field]) && !is_array($values[$field])) ? (string) $values[$field] : '';
        if (Logic::lookupTrim($raw) === '' || ($codes && self::isMissingCode($raw, $codes))) {
            return ['values' => array_fill_keys(array_values($ret), ''), 'problem' => null, 'field' => $field];
        }
        $user = $this->currentUsername();
        if ($user === null) return $keep();
        // The same fields the page asks rights for (existsCheck): the field
        // searched and the "match" fields tell which entry holds the value as
        // much as the fields copied do. For a rule that searches another
        // project these are the fields here it reads; crossLookup checks
        // the rest there.
        if ($this->firstUnreadableField($project_id, $user, self::existsReadFields($rule, $field)) !== null) {
            return $keep('the person who saved may not open every form this lookup reads, so ' . $targets
                . ' keep their values — the next save by someone who may fills them');
        }
        $lv = [];
        foreach ((isset($rule['existsLocal']) && is_array($rule['existsLocal'])) ? $rule['existsLocal'] : [] as $lf) {
            $state = isset($resolution[$lf]) ? $resolution[$lf] : 'ok';
            $v = isset($values[$lf]) ? $values[$lf] : '';
            // unresolved: findingsExists reports it; blank: nothing to narrow by yet
            if ($state !== 'ok' || is_array($v) || Logic::lookupTrim($v) === '' || ($codes && self::isMissingCode($v, $codes))) return $keep();
            $lv[$lf] = Logic::lookupTrim($v);
        }
        $r = $this->existsLookup($project_id, $this->existsAskedOnSave($project_id, $rule, $field, $meta),
            Logic::lookupTrim($raw), $lv, $event_id, $record, $meta);
        if ($r['state'] === 'not-found') return ['values' => array_fill_keys(array_values($ret), ''), 'problem' => null, 'field' => $field];
        if ($r['state'] !== 'found') return $keep();
        if (isset($r['returned']) && is_array($r['returned'])) {
            $out = [];
            foreach ($ret as $s => $t) $out[$t] = isset($r['returned'][$s]) ? (string) $r['returned'][$s] : '';
            return ['values' => $out, 'problem' => null, 'field' => $field];
        }
        if (isset($r['returnConflict'])) {
            // The fields keep what they hold only while that is what one of
            // the entries holds (EXI-4). Values copied for the value looked
            // up before belong to none of them, and are emptied. Judged only
            // where the audit read those fields ($meta['returnsHeld'], set
            // by auditPhase): a blank that was not read is not a blank.
            $options = (!empty($meta['returnsHeld']) && isset($r['returnOptions']) && is_array($r['returnOptions'])) ? $r['returnOptions'] : null;
            if (self::returnedIsAnOption($ret, $options, $values, $this->dataDictionary($project_id))) {
                return $keep((int) $r['returnConflict'] . ' saved entries hold this value with different values to copy, so ' . $targets
                    . ' keep their values — narrow the lookup with "match"');
            }
            return ['values' => array_fill_keys(array_values($ret), ''), 'field' => $field,
                    'problem' => (int) $r['returnConflict'] . ' saved entries hold this value with different values to copy, and '
                        . $targets . ' held the values of none of them, so they are left empty — narrow the lookup with "match"'];
        }
        if (!empty($r['returnWithheld'])) {
            return $keep('the value is saved only outside the Data Access Group of the person who saved, so ' . $targets
                . ' keep their values');
        }
        return $keep();
    }

    /**
     * Whether the fields a rule fills ($ret: field there => field here) hold,
     * in $values, the values of one of $options (existsReturnOutcome
     * 'returnOptions': field there => value). A field that holds numbers
     * compares by value, as the save compares before it writes
     * (ReturnedValues::returnedDiffers). True when the options are not known:
     * what cannot be compared is kept.
     */
    private static function returnedIsAnOption(array $ret, $options, array $values, $dd)
    {
        if (!is_array($options)) return true;
        foreach ($options as $opt) {
            if (!is_array($opt)) continue;
            foreach ($ret as $s => $t) {
                $cur = (isset($values[$t]) && !is_array($values[$t])) ? (string) $values[$t] : '';
                $loose = is_array($dd) && isset($dd[$t]) && self::numberMarkOf($dd[$t]) !== null;
                if (self::returnedDiffers($cur, isset($opt[$s]) ? (string) $opt[$s] : '', $loose)) continue 2;
            }
            return true;
        }
        return false;
    }

    /**
     * Whether an exists rule looks only inside the record's own DAG, or in
     * another project, where this project's groups mean nothing: either way a
     * scan confined to one group of this project can check it. A branched rule
     * qualifies only when every branch does (each branch carries its own keys).
     */
    private static function existsConfinedToDag(array $rule)
    {
        foreach (self::existsParts($rule) as $p) {
            if (!empty($p['existsPid'])) continue;
            if ((isset($p['existsScope']) ? $p['existsScope'] : 'project') !== 'dag') return false;
        }
        return true;
    }

    /** The rule itself, or each of its branches: the parts that carry lookup keys. */
    private static function existsParts(array $rule)
    {
        $parts = (isset($rule['branches']) && is_array($rule['branches']) && $rule['branches'])
            ? $rule['branches'] : [$rule];
        return array_values(array_filter($parts, 'is_array'));
    }

    /**
     * Why the person running a scan cannot have a rule's lookups in another
     * project answered, or null when they can (or the rule searches no other
     * project). The scan answers every record from one read of that project,
     * so a read confined to a group there is refused too: it would make values
     * of the other groups read as not found.
     *
     * $unread is set true when the refusal rests on a read that FAILED rather
     * than on what was read (review R3U-1): refused all the same - failing
     * closed - but said as what it is, and marked so that a stored run's
     * status tells the reader to wait rather than that the answer is final.
     */
    private function crossScanProblem($pid, array $rule, &$unread = null)
    {
        $unread = false;
        foreach (self::existsParts($rule) as $p) {
            if (empty($p['existsPid'])) continue;
            $b = (int) $p['existsPid'];
            $c = $this->crossGate($pid, $p);
            $why = null;
            if ($c === null) {
                $why = 'project ' . $b . ' does not answer this lookup from this project';
            } else {
                $why = $this->crossCaller($b, $p, $c, $this->currentUsername() === null, $confine, $callerDag);
                if ($why !== null) {
                    $why .= ' (project ' . $b . ')';
                } elseif ($confine !== null || $callerDag !== null) {
                    $why = 'your account is in a Data Access Group of project ' . $b . ', so the one read the scan '
                        . 'makes there could miss values saved in the other groups';
                }
            }
            if ($why === null) continue;
            if ($this->crossUnread($b)) {
                $unread = true;
                return 'whether project ' . $b . ' answers your lookups could not be read just now';
            }
            return $why;
        }
        return null;
    }

    /**
     * A lookup into another project as a stored run keeps it: the project and
     * the fields searched there ('record' for its record IDs), sorted. These
     * are all crossGate() and crossCaller() read of a rule part, so the
     * refusal can be asked again later without the rule (crossLookupRefusals()).
     */
    private static function crossLookupOf(array $part)
    {
        $fields = self::crossFields($part);
        sort($fields, SORT_STRING);
        return ['pid' => (int) $part['existsPid'], 'fields' => $fields];
    }

    /**
     * For a stored run: which of the lookups it made (crossLookupOf(), kept
     * from the plan that started it) would the other project refuse the
     * signed-in reader, asked as the scan asks (crossScanProblem()). One entry
     * per refused lookup: ['pid', 'why', 'unread'], `unread` when the refusal
     * rests on a read that failed (review R3U-1). [] when every lookup would
     * be answered. null when a lookup is not in the stored shape: a list that
     * cannot be read is not a list that names nothing.
     *
     * Asked of the lookups the run made, not of the rules as they stand
     * (review R4-2): a rule edited to search a form the reader may open does
     * not open the answers the run took from one they may not.
     */
    public function crossLookupRefusals($pid, array $lookups)
    {
        $out = [];
        foreach ($lookups as $l) {
            if (!is_array($l) || !isset($l['pid'], $l['fields']) || !is_int($l['pid']) || $l['pid'] <= 0
                    || !is_array($l['fields']) || !$l['fields']) {
                return null;
            }
            $remote = [];
            $record = false;
            foreach ($l['fields'] as $f) {
                if (!is_string($f) || $f === '') return null;
                if ($f === 'record') { $record = true; continue; }
                $remote[] = $f;
            }
            $part = ['existsPid' => $l['pid'], 'existsIn' => $record ? 'record' : '', 'existsRemoteTargets' => $remote];
            $why = $this->crossScanProblem((int) $pid, $part, $unread);
            if ($why !== null) $out[] = ['pid' => $l['pid'], 'why' => $why, 'unread' => (bool) $unread];
        }
        return $out;
    }

    /** How REDCap stores a field's value, in words, from its validation. */
    private static function storedKindOf($validation)
    {
        $v = strtolower(trim((string) $validation));
        if (strpos($v, 'datetime_seconds_') === 0) return 'dates with a time to the second';
        if (strpos($v, 'datetime_') === 0) return 'dates with a time to the minute';
        if (strpos($v, 'date_') === 0) return 'dates';
        if ($v === 'time_hh_mm_ss') return 'times to the second';
        if ($v === 'time_mm_ss') return 'minutes and seconds';
        if ($v === 'time') return 'times to the minute';
        return 'no date or time';
    }

    /**
     * What each kind of date or time (storedKindOf) holds, for a condition:
     * its family and the finest unit of it. Two of one family compare at the
     * part both hold (Logic::sharedWhenLength). Minutes and seconds (MM:SS)
     * are not here: they are written as a time to the minute is, and are none.
     */
    const WHEN_KINDS = [
        'dates' => ['date', 'day'],
        'dates with a time to the minute' => ['date', 'minute'],
        'dates with a time to the second' => ['date', 'second'],
        'times to the minute' => ['time', 'minute'],
        'times to the second' => ['time', 'second'],
    ];

    /**
     * Whether a condition compares two fields REDCap stores as kinds $a and
     * $b (storedKindOf) as meant: the same kind, or two dates, with or
     * without a time, or two times, since a condition compares such a pair at
     * the part both hold (Logic::sharedWhenLength). A lookup or a copied value
     * matches the value as stored, so it still needs the same kind.
     */
    private static function conditionKindsMeet($a, $b)
    {
        $k = self::WHEN_KINDS;
        return $a === $b || (isset($k[$a], $k[$b]) && $k[$a][0] === $k[$b][0]);
    }

    /**
     * Why a comparison cannot be made by the unit it names ("by day"), or
     * null. $sides holds the name and the kind (storedKindOf) of each of its
     * two operands. Both must be dates or both times, and both must hold the
     * unit: a date has no hour, a time no day. A unit finer than a side holds
     * would be read as the part both hold, so it is refused, not ignored.
     */
    private static function conditionUnitProblem($unit, array $sides, $label)
    {
        $units = array_keys(Logic::WHEN_UNITS);   // coarsest first
        $both = $units;
        $lacks = null;
        foreach ($sides as $side) {
            list($name, $kind) = $side;
            if (!isset(self::WHEN_KINDS[$kind])) {
                return $label . ' compares ' . $name . ' "by ' . $unit . '", but ' . $name . ' holds ' . $kind
                    . ' — "by" names the part of two dates or two times to compare. Leave it out here.';
            }
            list($family, $finest) = self::WHEN_KINDS[$kind];
            $has = array_filter(array_slice($units, 0, array_search($finest, $units, true) + 1),
                function ($u) use ($family) { return isset(Logic::WHEN_UNITS[$u][$family]); });
            $both = array_intersect($both, $has);
            if ($lacks === null && !in_array($unit, $has, true)) $lacks = $name . ' holds ' . $kind . ', which have no ' . $unit;
        }
        if ($lacks === null) return null;
        return $label . ' compares ' . $sides[0][0] . ' with ' . $sides[1][0] . ' "by ' . $unit . '", but ' . $lacks . '. '
            . ($both ? 'Write by ' . implode(' or by ', array_reverse($both)) . ', or leave "by" out to compare the part both hold.'
                     : 'A date and a time have no part in common.');
    }

    /** The kind (storedKindOf) of a date or time written in a condition, from its form. */
    private static function literalKindOf($text)
    {
        $t = Logic::comparable($text);
        if (Logic::whenFamily($t) === null) return 'no date or time';
        $kinds = [10 => 'dates', 16 => 'dates with a time to the minute', 19 => 'dates with a time to the second',
                  5 => 'times to the minute', 8 => 'times to the second'];
        return $kinds[strlen($t)];
    }

    /**
     * How @UVEXISTS and @UVUNIQUE compare the values of one field
     * (Logic::lookupKey): 'point' or 'comma' (the decimal mark) when the field
     * holds numbers - a calc, a slider, or a Text field validated as an integer
     * or a number - so "007" equals "7"; null when it holds text.
     */
    private static function numberMarkOf($meta)
    {
        if (!is_array($meta)) return null;
        return Logic::numberMark(isset($meta['field_type']) ? $meta['field_type'] : '', self::validationOf($meta));
    }

    /**
     * Every field of project $pid that holds numbers, with its decimal mark:
     * the $numbers map a rule condition is evaluated with (Logic::evaluate),
     * so [hb]>=5 reads a saved 12,5 as 12.5 (AST-1). Cached per project for
     * the request; an unreadable dictionary gives an empty map, which reads
     * every value as typed, as before.
     */
    private function conditionNumbers($pid)
    {
        $key = (string) $pid;
        if (isset($this->conditionNumbersCache[$key])) return $this->conditionNumbersCache[$key];
        $dd = $this->dataDictionary($pid);
        if (!is_array($dd) || !$dd) return [];
        $out = [];
        foreach ($dd as $f => $meta) {
            $mark = self::numberMarkOf($meta);
            if ($mark !== null) $out[(string) $f] = $mark;
        }
        return $this->conditionNumbersCache[$key] = $out;
    }

    /**
     * The text mode a rule's TEST condition ("assert") is evaluated with:
     * Logic::EXACT for "exact": true, else its "caseSensitive" flag. A "when"
     * gate always uses the flag alone.
     */
    private static function testTextMode(array $rule)
    {
        if (!empty($rule['exact'])) return Logic::EXACT;
        return !empty($rule['caseSensitive']);
    }

    /** testTextMode as the index of foldRuleConditions' folded tests: 0, 1 or 2 (exact). */
    private static function testModeIndex(array $rule)
    {
        $mode = self::testTextMode($rule);
        return $mode === Logic::EXACT ? 2 : ($mode ? 1 : 0);
    }

    /** numberMarkOf for each of $fields of project $pid; null for a field the dictionary does not hold. */
    private function lookupMarks($pid, array $fields)
    {
        $dd = $this->dataDictionary($pid);
        $out = [];
        foreach ($fields as $f) $out[$f] = (is_array($dd) && isset($dd[$f])) ? self::numberMarkOf($dd[$f]) : null;
        return $out;
    }

    /** "holds numbers with a decimal point" and so on, for a refusal; null for text. */
    private static function numberMarkWords($mark)
    {
        if ($mark === 'point') return 'numbers with a decimal point';
        if ($mark === 'comma') return 'numbers with a decimal comma';
        return null;
    }

    /** "the record IDs" or "[field]", for messages. */
    private static function existsSourceName(array $rule)
    {
        $in = isset($rule['existsIn']) ? (string) $rule['existsIn'] : '';
        $name = $in === 'record' ? 'the record IDs' : '[' . $in . ']';
        return !empty($rule['existsPid']) ? $name . ' of project ' . (int) $rule['existsPid'] : $name;
    }

    /**
     * Scan requests answer @UVEXISTS from one index per rule (see findingsExists),
     * asked for through $meta['existsIndex'] so no other caller in the same
     * request ever reads an index built before its own save.
     * @var array lookup key (project included) => index, or false for one that could not be built
     */
    private $existsIndexes = [];
    /** @var array pid => the Data Access Groups this request's reads of the project showed (noteGroupsSeen) */
    private $groupVisibility = [];
    /** @var array pid => true once this request has read (or tried to read) every record ID of the project */
    private $groupVisibilityRead = [];

    /**
     * One @UVEXISTS lookup: ['state' => found|not-found|unknown, 'record' => ?, 'dag' => ?, 'why' => ?].
     * A rule that searches another project goes through crossLookup().
     * $meta['dag'] is the DAG of the record being checked when the caller knows
     * it (a scan does); otherwise it is read here, and only for "scope":"dag".
     * $meta['callerGroup'] is the group id of the user whose request this is
     * (the saving user, for the audit); see findExisting for why it matters.
     * $meta['existsIndex'] asks for the scan's one-read index.
     */
    private function existsLookup($pid, array $rule, $value, array $locals, $eventId, $record, array $meta = [])
    {
        // A save asks once per rule and value: the verdict (findingsExists) and
        // the values copied (returnsExists) share the answer, so another
        // project is read, counted and logged once. The scan answers from its
        // own index and would only fill the memo record by record. Both
        // callers pass the rule existsAskedOnSave gives, without "return"
        // when the save copies nothing.
        if (!empty($meta['existsIndex'])) return $this->existsLookupOnce($pid, $rule, $value, $locals, $eventId, $record, $meta);
        // serialize, not json_encode: a value that is not valid UTF-8 would
        // make json_encode fail, and every such lookup share one answer.
        $mk = serialize([(int) $pid, self::existsRuleKey($rule), (string) $value, $locals, (string) $eventId, (string) $record,
            array_key_exists('dag', $meta) ? $meta['dag'] : '~', isset($meta['callerGroup']) ? $meta['callerGroup'] : null]);
        if (!isset($this->existsLookupMemo[$mk])) {
            $this->existsLookupMemo[$mk] = $this->existsLookupOnce($pid, $rule, $value, $locals, $eventId, $record, $meta);
        }
        return $this->existsLookupMemo[$mk];
    }

    /** @var array existsLookup answers, per save (redcap_save_record clears it) */
    private $existsLookupMemo = [];

    /**
     * @var array serialize([getData parameters, user]) => ['params' => them, 'data' => the read, 'told' => dataWithGroups]:
     * the full reads of rules that copy values ("return"), kept for the request
     * (existsFullRead)
     */
    private $existsReads = [];

    /**
     * The full read findExisting makes for a rule that copies values: every
     * entry, never narrowed, so one import of many records would read the
     * whole project once per record and rule. It is made once per request,
     * parameters and signed-in user (REDCap may confine a user's reads to
     * their group) instead, and each save of a record of that project
     * re-reads that record into it (refreshExistsReads), so a later lookup
     * sees what was saved since. A read that fails is not kept. $must and
     * $told are dataWithGroups's, also for a read another rule asked for.
     */
    private function existsFullRead(array $params, $must = false, &$told = null)
    {
        $k = serialize([$params, $this->currentUsername()]);
        if (!isset($this->existsReads[$k])) {
            $data = $this->dataWithGroups($params, false, $told);
            if (!is_array($data)) return $data;
            $this->existsReads[$k] = ['params' => $params, 'data' => $data, 'told' => $told];
        }
        $told = $this->existsReads[$k]['told'];
        return ($must && !$told) ? false : $this->existsReads[$k]['data'];
    }

    /**
     * Record $record of project $pid was just saved: every read existsFullRead
     * keeps of that project takes the record's rows as they are now, in its
     * place (gone when it no longer has any). A read that cannot be refreshed
     * is dropped, so the next lookup reads afresh. The read is changed where
     * it is kept: a copy of it per save would cost a pass over the project.
     */
    private function refreshExistsReads($pid, $record)
    {
        if ($record === null || $record === '') return;
        // A record-ID lookup's read of every record's "where" values
        // (recordRowsOf) is read afresh: it is small beside a full read.
        foreach (array_keys($this->recordRows) as $k) {
            if (strpos($k, (int) $pid . "\0") === 0) unset($this->recordRows[$k]);
        }
        foreach (array_keys($this->existsReads) as $k) {
            $params = $this->existsReads[$k]['params'];
            if ((int) $params['project_id'] !== (int) $pid) continue;
            try {
                $fresh = $this->dataWithGroups(['records' => [(string) $record]] + $params, $this->existsReads[$k]['told']);
            } catch (\Throwable $e) {
                $fresh = null;
            }
            if (!is_array($fresh)) {
                unset($this->existsReads[$k]);
                continue;
            }
            if (isset($fresh[$record])) $this->existsReads[$k]['data'][$record] = $fresh[$record];
            else unset($this->existsReads[$k]['data'][$record]);
        }
    }

    /** What makes two exists rules ask the same question. */
    private static function existsRuleKey(array $rule)
    {
        $k = [];
        foreach (['existsIn', 'existsPid', 'existsEvent', 'existsScope', 'existsMatch', 'existsReturn', 'caseSensitive'] as $f) {
            $k[$f] = isset($rule[$f]) ? $rule[$f] : null;
        }
        // Two branches whose "where" differ ask different questions; two that
        // write one condition two ways ask the same one.
        $k['existsWhere'] = isset($rule['existsWhere'])
            ? Logic::canonicalKey((string) $rule['existsWhere'], empty($rule['caseSensitive'])) : null;
        return $k;
    }

    private function existsLookupOnce($pid, array $rule, $value, array $locals, $eventId, $record, array $meta)
    {
        if (!empty($rule['existsPid'])) {
            return $this->crossLookup($pid, $rule, $value, $locals, !empty($meta['existsIndex']) ? 'scan' : 'audit');
        }
        $scope = isset($rule['existsScope']) ? $rule['existsScope'] : 'project';
        $dag = false;
        if ($scope === 'dag') {
            if (array_key_exists('dag', $meta) && $meta['dag'] !== false) {
                $dag = $meta['dag'];
            } else {
                $rd = $this->recordDagOf($pid, $record);
                if ($rd === false || !$rd['found']) return ['state' => 'unknown', 'record' => null, 'dag' => null];
                $dag = $rd['dag'];
            }
        }
        if (!empty($meta['existsIndex'])) return $this->existsIndexLookup($pid, $rule, $value, $locals, $eventId, $dag, $record);
        $opts = ['self' => $record];
        if (isset($meta['callerGroup']) && $meta['callerGroup'] !== null && $meta['callerGroup'] !== '') {
            $opts['callerDag'] = ScanPageView::dagNameOf($meta['callerGroup']);
            if ($opts['callerDag'] === null) {
                return ['state' => 'unknown', 'record' => null, 'dag' => null,
                        'why' => 'the Data Access Group of the user could not be read'];
            }
        }
        return $this->findExisting($pid, $rule, $value, $locals, $eventId, $dag, true, $opts);
    }

    /**
     * Whether $value is saved where the rule looks. $locals holds the values of
     * the "match" fields of the record being checked; $dag the DAG to stay in
     * for "scope":"dag" (null = no DAG, false = not known, which answers
     * unknown). Values compare by Logic::lookupKey (existsSpec): trimmed, letter
     * case ignored unless the rule is caseSensitive, numbers by value when the
     * searched field holds numbers; a date is compared in the Y-M-D form REDCap
     * stores. Of several matches the one returned is in the caller's Data
     * Access Group first, then spelled exactly as the value.
     *
     * A record ID is looked up by its exact name first. When that misses, a
     * value with letters in a rule that ignores case is compared with every
     * record ID of the project (one read per request, under the same budget
     * as the confirming full read). The record being edited ($opts['self'])
     * never finds itself.
     *
     * $narrow (the live endpoint and the audit): first ask REDCap for candidate
     * entries only (filterLogic). A hit there is final. A miss is not trusted:
     * the read is repeated without the filter, over the searched fields only,
     * and a failure of that read answers unknown. The narrowing can therefore
     * save work but never turn a saved value into "not found".
     *
     * $opts:
     *   callerDag    the Data Access Group of the user this lookup runs for, when
     *                they are in one. REDCap may confine that user's reads to
     *                their own group, and then a value saved only in another
     *                group reads as missing. A "not found" from a rule that looks
     *                across groups is therefore kept only when this request is
     *                shown to see records outside the caller's group; otherwise
     *                it is unknown (existsMiss, readShows).
     *   mayFullRead  a callable asked before the confirming full read, and
     *                before any read of another project's record IDs that
     *                existsMiss needs; false answers unknown (the
     *                unauthenticated read budget).
     *   foreign      the lookup searches another project (crossLookup): an
     *                empty read proves nothing there, so a "not found" needs
     *                a read that showed records (existsMiss).
     *   self         the record being checked, left out of a record-ID lookup.
     */
    private function findExisting($pid, array $rule, $value, array $locals, $eventId, $dag, $narrow = false, array $opts = [])
    {
        $unknown = ['state' => 'unknown', 'record' => null, 'dag' => null];
        $value = Logic::lookupTrim($value);
        $spec = $this->existsSpec($pid, $rule, $value, $locals, $eventId);
        if ($spec === null || $value === '') return $unknown;
        $scope = isset($rule['existsScope']) ? $rule['existsScope'] : 'project';
        if ($scope === 'dag' && $dag === false) return $unknown;
        $prefer = isset($opts['callerDag']) ? $opts['callerDag'] : null;
        $budgeted = isset($opts['mayFullRead']) && is_callable($opts['mayFullRead']);
        // The entry being edited, when its own value of the searched field
        // came with the request (EXS-6): the saved one is not what it holds.
        // Only that entry is left out (EXI-1): another instance or event of
        // the same record holds what it holds, as the audit reads it.
        if (isset($opts['skip']) && is_array($opts['skip']) && $spec['in'] !== 'record') {
            $spec['skip'] = $this->existsSkipSlot($pid, $opts['skip']);
        }
        // A person in a Data Access Group has "match" and "where" judged on
        // the entries of their own group only (EXI-3). Judged on another
        // group's entries, found against "saved, but filtered" or "not
        // found" told them what those entries hold: a status, a guessed date
        // of birth. An entry of another group that holds the value answers
        // unknown, whether REDCap confines the read or not.
        $spec['judgeIn'] = ($prefer !== null && ($spec['where'] !== null
            || count($spec['target']) > ($spec['in'] === 'record' ? 0 : 1))) ? $prefer : null;
        $beyond = false;
        $beyondWhy = $unknown + ['why' => self::EXISTS_BEYOND_GROUP_WHY];
        // Whether the answer turns on the group of each entry (dataWithGroups).
        $byGroup = $scope === 'dag' || $spec['judgeIn'] !== null;
        try {
            if ($spec['in'] === 'record') {
                $pk = $this->recordIdFieldOf($pid);
                if ($pk === '') return $unknown;
                $self = (isset($opts['self']) && $opts['self'] !== null && $opts['self'] !== '') ? (string) $opts['self'] : null;
                // With "where" the same read brings the values it tests, so a
                // record that exists costs no read more than one that does not:
                // a survey cannot tell "saved, but filtered" from "absent" by
                // how many reads its answer took.
                $read = $spec['where'] === null ? [$pk] : array_values(array_unique(array_merge([$pk], $spec['where']['fields'])));
                $data = $this->dataWithGroups(['project_id' => $pid, 'return_format' => 'array', 'records' => [$value],
                                               'fields' => $read, 'exportDataAccessGroups' => true], $byGroup);
                if (!is_array($data)) return $unknown;
                $ids = [];
                foreach ($data as $rec => $node) {
                    if (is_array($node)) $ids[(string) $rec] = self::dagOfRecordNode($node);
                }
                $mark = $spec['recordMark'];
                $filtered = false;
                if ($spec['where'] === null) {
                    $hit = self::recordIdMatch($ids, $value, $spec['fold'], $scope, $dag, $self, $mark);
                } else {
                    $hit = self::recordWhereHit($spec, self::recordIdMatches($ids, $value, $spec['fold'], $scope, $dag, $self, $mark),
                                                $data, $filtered, $beyond);
                }
                if ($hit !== null) return $this->recordFoundWithReturns($pid, $spec, $hit, $prefer);
                // The data table names every record whose ID matches, in any
                // spelling the rule accepts, and is not confined to the
                // caller's Data Access Group (EXS-1): only those records are
                // read, and a miss there is a miss. A survey (a read budget)
                // asks the lookup index alone, which reads only the records
                // it names, and keeps the reads below when it cannot answer.
                // With "where" a survey keeps them always: the reads an answer
                // takes must not tell "saved, but filtered" from "absent".
                // Another project's table is read the same way (EXI-5).
                if (!$budgeted || $spec['where'] === null) {
                    $t = $this->existsRecordFromTable($pid, $spec, $value, $read, $ids, $scope, $dag, $self, $prefer, $opts, $filtered,
                        $budgeted ? 'index' : 'any', $beyond);
                    if ($t !== null) return $t;
                    if ($this->liveReadSkipped) return $unknown + ['why' => self::LIVE_READ_SKIPPED_WHY];
                }
                // REDCap finds a record by its exact name only, so a value that
                // differs from a record ID in letter case, or a number written
                // another way ("007" for record 7), needs every record ID.
                if (($spec['fold'] && preg_match('/[A-Za-z]/', $value))
                        || ($mark !== null && Logic::numberKey($value, $mark) !== null)) {
                    // With "where", one read of every record's ID and "where"
                    // values, whatever it finds (recordRowsOf).
                    $rows = $spec['where'] === null ? null
                        : $this->recordRowsOf($pid, $spec['where']['fields'], $this->fullReadGate($pid, $opts), $byGroup);
                    $all = $spec['where'] === null ? $this->recordIdsOf($pid, $this->fullReadGate($pid, $opts), $byGroup)
                        : ($rows === null ? null : self::recordIdsIn($rows));
                    if ($all === null) return $unknown + ['why' => 'the record IDs could not be read just now'];
                    if ($spec['where'] === null) {
                        $hit = self::recordIdMatch($all, $value, $spec['fold'], $scope, $dag, $self, $mark);
                    } else {
                        // The records the exact read already judged are not judged again.
                        $more = array_diff_key(self::recordIdMatches($all, $value, $spec['fold'], $scope, $dag, $self, $mark), $ids);
                        $hit = self::recordWhereHit($spec, $more, $rows, $filtered, $beyond);
                    }
                    if ($hit !== null) return $this->recordFoundWithReturns($pid, $spec, $hit, $prefer);
                }
                if ($beyond) return $beyondWhy;
                return self::existsFilteredMiss($this->existsMiss($pid, $scope, $opts, $dag), $filtered);
            }
            $fields = array_keys($spec['target']);
            foreach ($spec['where'] !== null ? $spec['where']['fields'] : [] as $f) $fields[] = $f;
            foreach ($spec['returns'] as $f) if ($f !== 'record') $fields[] = $f;
            $params = ['project_id' => $pid, 'return_format' => 'array', 'fields' => array_values(array_unique($fields)),
                       'exportDataAccessGroups' => true];
            if ($spec['event'] !== null) $params['events'] = [$spec['event']];
            // A rule that copies values ("return") must see every entry that
            // holds the value, to tell one answer from several: the narrowed
            // read can miss one (collisionFilterLogic), so it reads in full.
            // A caller under a read budget (a survey) with "where" reads in
            // full too, once, under that budget: the read confirming a
            // narrowed hit costs about as much and would escape the budget,
            // and how many reads an answer took would tell a value saved but
            // filtered from an absent one.
            //
            // A caller without a budget (staff, the save audit) reads the data
            // table first (existsFromTable): the records that hold the value,
            // then those records only, in place of a read of every record
            // (EXS-4). A survey asks the lookup index first, outside the
            // budget: it reads only the records it names. Every read after
            // that is on the budget: the table, then the narrowed read, then
            // the full one (EXI-7).
            //
            // A lookup in another project reads its data table the same way
            // (EXI-5): the module reads the table itself, so the read is not
            // subject to what REDCap applies to a getData of that project
            // from this one, and a miss there needs no export of every
            // record. Who may ask was settled before (crossLookup).
            $table = !($budgeted && $spec['where'] !== null);
            if ($table) {
                $t = $this->existsFromTable($pid, $spec, $params, $scope, $dag, $prefer, $value, $opts, $budgeted ? 'index' : 'any');
                if ($t !== null) return $t;
                // A signed-in person's live lookup of a field too large to
                // read whole (wholeFieldRecords): the exports below cost more.
                if ($this->liveReadSkipped) return $unknown + ['why' => self::LIVE_READ_SKIPPED_WHY];
            }
            // A caller under a read budget pays for every read past the lookup
            // index out of it, the narrowed one too (EXI-7): REDCap applies a
            // filterLogic to records it has already read, so that read costs
            // what the full one does, and 200 misses a minute from a survey
            // link were 200 of them. The budget is asked once per lookup, and
            // the data table, which settles hit and miss alike, is read first.
            if ($narrow && $budgeted && !call_user_func($opts['mayFullRead'])) {
                return $unknown + ['why' => 'too many lookups in the last minute'];
            }
            if ($table && $budgeted) {
                $t = $this->existsFromTable($pid, $spec, $params, $scope, $dag, $prefer, $value, $opts, 'table');
                if ($t !== null) return $t;
            }
            if ($narrow && !$spec['returns'] && !($budgeted && $spec['where'] !== null)) {
                $fl = self::collisionFilterLogic(array_keys($spec['target']), $spec['target'], $spec['fold'], $spec['marks']);
                if ($fl !== null) {
                    try {
                        $n = $this->dataWithGroups($params + ['filterLogic' => $fl], $byGroup);
                        if (is_array($n) && $spec['where'] !== null && $n) {
                            // A filtered read may leave out the rows "where" needs
                            // (the event row beside a matching repeat instance), so
                            // it only names the candidate records: they are read
                            // again whole, and that read decides.
                            $n = $this->dataWithGroups($params + ['records' => array_map('strval', array_keys($n))], $byGroup);
                        }
                        $hit = is_array($n) ? self::existsMatchIn($n, $spec, $scope, $dag, $prefer) : null;
                        if ($hit !== null) return ['state' => 'found'] + $hit;
                    } catch (\Throwable $e) {
                        Faults::swallow($e, 'UniversalValidator::findExisting');
                        // a filter this build cannot run: the full read below decides
                    }
                }
            }
            $data = $spec['returns'] ? $this->existsFullRead($params, $byGroup, $told) : $this->dataWithGroups($params, $byGroup, $told);
            if (!is_array($data)) return $unknown;
            $filtered = false;
            if ($spec['returns']) {
                $hits = self::existsHitsIn($data, $spec, $scope, $dag, $filtered, $beyond);
                if ($hits) {
                    $best = self::bestExistsHit($hits, $prefer);
                    return ['state' => 'found', 'record' => $best['record'], 'dag' => $best['dag']]
                        + self::existsReturnOutcome($hits, $spec['returns'], $prefer);
                }
            } else {
                $hit = self::existsMatchIn($data, $spec, $scope, $dag, $prefer, $filtered, $beyond);
                if ($hit !== null) return ['state' => 'found'] + $hit;
            }
            if ($beyond) return $beyondWhy;
            // The read just made is the evidence of what this request can see
            // there; it spares existsMiss a second read of that project.
            if (!empty($opts['foreign'])) $this->noteGroupsSeen($pid, $data, false, $told);
            return self::existsFilteredMiss($this->existsMiss($pid, $scope, $opts, $dag), $filtered);
        } catch (\Throwable $e) {
            return $unknown;
        }
    }

    /**
     * The entry a live lookup leaves out of its search (EXI-1): the one being
     * edited, whose value of the searched field the page sent. $at is
     * ['record', 'event', 'instance', 'form'] as REDCap names the page. The
     * result adds 'repeat': 'form' when that form repeats on its own in the
     * event, 'event' when the event repeats as a whole, 'none' when neither,
     * null when what repeats cannot be read. Null for no record: nothing is
     * saved to leave out.
     */
    private function existsSkipSlot($pid, array $at)
    {
        $record = isset($at['record']) ? (string) $at['record'] : '';
        if ($record === '') return null;
        $event = (isset($at['event']) && $at['event'] !== null && $at['event'] !== '') ? (string) $at['event'] : null;
        $form = isset($at['form']) ? (string) $at['form'] : '';
        $instance = (isset($at['instance']) && (int) $at['instance'] > 1) ? (int) $at['instance'] : 1;
        $repeat = null;
        $map = $this->repeatingMap($pid);
        if ($map === false) {
            $repeat = 'none';
        } elseif (is_array($map) && $event !== null) {
            $repeat = 'none';
            if (array_key_exists($event, $map)) {
                $node = $map[$event];
                if (is_array($node) && $form !== '' && array_key_exists($form, $node)) {
                    $repeat = 'form';
                } else {
                    $whole = !is_array($node);
                    foreach (is_array($node) ? $node : [] as $f => $_) {
                        if (!is_string($f) || $f === '') $whole = true;
                    }
                    if ($whole) $repeat = 'event';
                }
            }
        }
        return ['record' => $record, 'event' => $event, 'instance' => $instance, 'form' => $form, 'repeat' => $repeat];
    }

    /**
     * Whether $ctx (a recordContexts context of record $rec) is the entry
     * existsSkipSlot named, or shows only that entry's saved value:
     *   - the form repeats on its own: its instance of that number;
     *   - the event repeats as a whole: the event's instance of that number;
     *   - neither: the event's row, and with it every repeat instance of
     *     another form in that event, which carries the row's values;
     *   - not known: the row or instance of that number only. Leaving too
     *     little out can answer "found" from the value saved before the
     *     edit, which the audit corrects after the save; leaving too much out
     *     would refuse a value that is saved.
     * A page without an event leaves the whole record out, as before.
     */
    private static function existsEntrySkipped($skip, $rec, array $ctx)
    {
        if (!is_array($skip) || (string) $rec !== $skip['record']) return false;
        if ($skip['event'] === null) return true;
        if ((string) $ctx['event_id'] !== $skip['event']) return false;
        $key = $ctx['repeatKey'];
        $same = (int) $ctx['instance'] === (int) $skip['instance'];
        if ($skip['repeat'] === 'form') return $key !== null && (string) $key === $skip['form'] && $same;
        if ($skip['repeat'] === 'event') return $key === '' && $same;
        // An instance of the page's own form, or of the event, where the map
        // says nothing repeats: the data disagrees with the map, so only the
        // instance of that number is left out.
        if ($skip['repeat'] === 'none' && $key !== '' && (string) $key !== $skip['form']) return true;
        return $same && ($key === null || $key === '' || (string) $key === $skip['form']);
    }

    /**
     * A record-ID lookup that the exact read missed, answered from the data
     * table, or null when the table cannot be read (EXS-1, EXS-4). The
     * table's record-ID rows name every record whose ID the rule accepts
     * (existsCandidates; $self is left out); the ones the exact read did not
     * already judge ($ids) are read with $read and judged as recordIdsOf's
     * read would have judged them. A record the table names but getData does
     * not hand back is in another Data Access Group (or went in between): an
     * ID is all a rule without "where" or "return" tests, so it is found
     * there, without its name; with either, the answer is unknown. Under
     * "scope":"dag" such a record is outside the group the rule looks in.
     */
    private function existsRecordFromTable($pid, array $spec, $value, array $read, array $ids, $scope, $dag, $self, $prefer, array $opts, &$filtered, $via = 'any', &$beyond = false)
    {
        $pk = $this->recordIdFieldOf($pid);
        if ($pk === '') return null;
        $cands = $this->existsCandidates($pid, $pk, $value, $spec['fold'], $spec['recordMark'], [], null, $self, $via);
        if ($cands === null) return null;
        $notFound = ['state' => 'not-found', 'record' => null, 'dag' => null];
        // A record of another group that the caller's "where" is not judged on (EXI-3).
        $beyondWhy = ['state' => 'unknown', 'record' => null, 'dag' => null, 'why' => self::EXISTS_BEYOND_GROUP_WHY];
        $more = array_values(array_filter($cands, function ($r) use ($ids) { return !array_key_exists($r, $ids); }));
        if (!$more) return $beyond ? $beyondWhy : self::existsFilteredMiss($notFound, $filtered);
        $data = $this->dataWithGroups(['project_id' => $pid, 'return_format' => 'array', 'records' => $more,
                                       'fields' => $read, 'exportDataAccessGroups' => true], $scope === 'dag' || $spec['judgeIn'] !== null);
        if (!is_array($data)) return ['state' => 'unknown', 'record' => null, 'dag' => null];
        $got = self::recordIdsIn($data);
        $mark = $spec['recordMark'];
        $hit = $spec['where'] === null
            ? self::recordIdMatch($got, $value, $spec['fold'], $scope, $dag, $self, $mark)
            : self::recordWhereHit($spec, self::recordIdMatches($got, $value, $spec['fold'], $scope, $dag, $self, $mark), $data, $filtered, $beyond);
        if ($hit !== null) return $this->recordFoundWithReturns($pid, $spec, $hit, $prefer);
        if ($beyond) return $beyondWhy;
        $unseen = array_values(array_filter($more, function ($r) use ($got) { return !array_key_exists($r, $got); }));
        if ($unseen && $scope !== 'dag') return $this->existsUnseenAnswer($spec['where'] === null && !$spec['returns'], $opts);
        // Another project, under "scope":"dag": the reads below decide (existsFromTable).
        if ($unseen && !empty($opts['foreign'])) return null;
        return self::existsFilteredMiss($notFound, $filtered);
    }

    /** What a person in a Data Access Group is told when the value is saved in another group and the rule tests more than the value. */
    const EXISTS_BEYOND_GROUP_WHY = 'a value saved in another Data Access Group may not be visible from yours';
    /** Why a lookup is unknown when "where" could not be worked out for an entry that holds the value (existsFilteredMiss). */
    const EXISTS_WHERE_LIMIT_WHY = 'the "where" condition was not worked out for an entry that holds the value: a number in its '
        . 'arithmetic is too long, or the evaluation budget is spent';
    /** The different sets of values a live answer lists when the entries found disagree on what to copy (existsCheck). */
    const EXISTS_RETURN_OPTIONS_MAX = 10;

    /**
     * A miss ($miss, from existsMiss) where the value IS saved, in entries
     * that all fail the rule's "where" ($filtered): "not found", marked
     * 'filtered' so staff can be told the value is saved but not where the
     * conditions hold. It enforces as "not found" does. A miss that could not
     * be trusted stays unknown: an entry that passes may be one this request
     * cannot see.
     */
    private static function existsFilteredMiss(array $miss, $filtered)
    {
        // An entry holds the value and "where" was not worked out for it: neither
        // found nor not found, on every channel, so no save is held on it.
        if ($filtered === 'limit' && $miss['state'] === 'not-found') {
            return ['state' => 'unknown', 'record' => null, 'dag' => null, 'why' => self::EXISTS_WHERE_LIMIT_WHY];
        }
        if ($filtered && $miss['state'] === 'not-found') $miss['filtered'] = true;
        return $miss;
    }

    /**
     * For a record-ID lookup with "where": the first of $cands (record ID =>
     * DAG, in the order to prefer) whose entry in $d (a getData read that
     * holds their "where" fields) meets the condition, as ['record','dag'];
     * null when none does (with $filtered set when any was judged). A
     * record's entries are its event rows ("event" alone when the rule names
     * one, which a longitudinal project needs: existsEntryShape), never a
     * repeat instance, since "where" tests forms that do not repeat; a record
     * with no row there has no entry, so it fails. The values come from the
     * read that found the IDs, so judging costs no read of its own.
     */
    private static function recordWhereHit(array $spec, array $cands, array $d, &$filtered, &$beyond = false)
    {
        if (!$cands) return null;
        $only = isset($spec['judgeIn']) ? $spec['judgeIn'] : null;
        foreach ($cands as $rec => $rdag) {
            $rec = (string) $rec;
            // A record of another group than the caller's is not judged (EXI-3).
            if ($only !== null && $rdag !== $only) {
                $beyond = true;
                continue;
            }
            if ($filtered !== 'limit') $filtered = true;
            $node = (isset($d[$rec]) && is_array($d[$rec])) ? $d[$rec] : [];
            foreach (self::recordContexts($node) as $ctx) {
                if ($ctx['repeatKey'] !== null) continue;
                if ($spec['event'] !== null && (string) $ctx['event_id'] !== (string) $spec['event']) continue;
                $w = self::existsWherePasses($ctx, $spec);
                if ($w === true) return ['record' => $rec, 'dag' => $rdag];
                if ($w === null) $filtered = 'limit';
            }
        }
        return null;
    }

    /**
     * "Not found", or unknown when the read may not have seen everything the
     * rule searches:
     *   - the caller is in a Data Access Group, the rule looks across groups,
     *     and no record outside the caller's group was visible to this request;
     *   - a lookup in another project ($opts['foreign']) whose reads showed no
     *     record at all (or, confined to the caller's group there, none of that
     *     group): REDCap may have applied this project's restrictions to the
     *     other project's read, and an empty read proves nothing.
     */
    private function existsMiss($pid, $scope, array $opts, $dag = null)
    {
        $notFound = ['state' => 'not-found', 'record' => null, 'dag' => null];
        $callerDag = isset($opts['callerDag']) ? $opts['callerDag'] : null;
        $foreign = !empty($opts['foreign']);
        // Another project's record IDs are read only within the caller's read
        // budget, and the read is named in that project's probe log line.
        $gate = $foreign ? $this->fullReadGate($pid, $opts) : null;
        if ($scope === 'dag') {
            if (!$foreign || $this->readShows($pid, function ($g) use ($dag) { return $g === $dag; }, $gate)) return $notFound;
            return ['state' => 'unknown', 'record' => null, 'dag' => null,
                    'why' => 'the other project showed no record of your Data Access Group there to this lookup'];
        }
        if ($callerDag === null && !$foreign) return $notFound;
        $seen = $this->readShows($pid, function ($g) use ($callerDag, $foreign) {
            return ($foreign && $callerDag === null) || ($g !== false && $g !== $callerDag);
        }, $gate);
        if ($seen) return $notFound;
        return ['state' => 'unknown', 'record' => null, 'dag' => null,
                'why' => $callerDag === null ? 'the other project showed no records to this lookup'
                       : 'a value saved in another Data Access Group may not be visible from yours'];
    }

    /**
     * Whether a read made by this request shows a record whose Data Access
     * Group (null = none, false = not known) passes $want. Reads already made count
     * (noteGroupsSeen); when none of them answers, the record-ID field of the
     * project is read once per request, but only when $gate (if given)
     * allows it. A failed or refused read answers false: there is then no
     * evidence of what the lookup saw.
     */
    private function readShows($pid, callable $want, ?callable $gate = null)
    {
        foreach (isset($this->groupVisibility[$pid]) ? $this->groupVisibility[$pid] : [] as $g) {
            if ($want($g)) return true;
        }
        if (!empty($this->groupVisibilityRead[$pid])) return false;   // every record ID is already in hand
        if ($this->recordIdsOf($pid, $gate) === null) return false;
        foreach (isset($this->groupVisibility[$pid]) ? $this->groupVisibility[$pid] : [] as $g) {
            if ($want($g)) return true;
        }
        return false;
    }

    /**
     * Every record ID of project $pid => its Data Access Group (null = none),
     * read once per request (a failed read is not repeated); null when $gate
     * refuses the read or it fails, or with $must when the groups could not
     * be read. The read also counts as evidence for readShows.
     */
    private function recordIdsOf($pid, ?callable $gate = null, $must = false)
    {
        if (array_key_exists((int) $pid, $this->recordIds)) return self::keptRead($this->recordIds[(int) $pid], $must);
        if ($gate !== null && !call_user_func($gate)) return null;
        $this->recordIds[(int) $pid] = null;
        $this->groupVisibilityRead[$pid] = true;
        try {
            $pk = $this->recordIdFieldOf($pid);
            if ($pk === '') return null;
            $data = $this->dataWithGroups(['project_id' => $pid, 'return_format' => 'array', 'fields' => [$pk],
                                           'exportDataAccessGroups' => true], false, $told);
            if (!is_array($data)) return null;
            $this->noteGroupsSeen($pid, $data, true, $told);
            $ids = [];
            foreach ($data as $rec => $node) {
                if (is_array($node)) $ids[(string) $rec] = self::dagOfRecordNode($node);
            }
            return self::keptRead($this->recordIds[(int) $pid] = [$ids, $told], $must);
        } catch (\Throwable $e) {
            return null;
        }
    }

    /** A read of recordIdsOf or recordRowsOf as kept ([read, $told of dataWithGroups], null for one that failed); null with $must and groups not read. */
    private static function keptRead($kept, $must)
    {
        return ($kept === null || ($must && !$kept[1])) ? null : $kept[0];
    }

    /** @var array pid => record ID => DAG, or null for a read that failed (recordIdsOf) */
    private $recordIds = [];

    /**
     * Every record of project $pid with its ID and the fields $fields (a
     * record-ID lookup's "where" fields), in one read under $gate, as
     * recordIdsOf reads the IDs alone: it notes the groups the read shows,
     * and is kept for the request per field list. Null when the gate refuses
     * or the read fails, or with $must when the groups could not be read.
     */
    private function recordRowsOf($pid, array $fields, ?callable $gate = null, $must = false)
    {
        $k = (int) $pid . "\0" . implode(',', $fields);
        if (array_key_exists($k, $this->recordRows)) return self::keptRead($this->recordRows[$k], $must);
        if ($gate !== null && !call_user_func($gate)) return null;
        $this->recordRows[$k] = null;
        $this->groupVisibilityRead[$pid] = true;
        try {
            $pk = $this->recordIdFieldOf($pid);
            if ($pk === '') return null;
            $data = $this->dataWithGroups(['project_id' => $pid, 'return_format' => 'array',
                                           'fields' => array_values(array_unique(array_merge([$pk], $fields))),
                                           'exportDataAccessGroups' => true], false, $told);
            if (!is_array($data)) return null;
            $this->noteGroupsSeen($pid, $data, true, $told);
            return self::keptRead($this->recordRows[$k] = [$data, $told], $must);
        } catch (\Throwable $e) {
            return null;
        }
    }

    /** @var array "pid\0fields" => [a getData read, whether its groups are known], or null for one that failed (recordRowsOf) */
    private $recordRows = [];

    /** Record ID => DAG of the records in a getData read. */
    private static function recordIdsIn(array $data)
    {
        $ids = [];
        foreach ($data as $rec => $node) {
            if (is_array($node)) $ids[(string) $rec] = self::dagOfRecordNode($node);
        }
        return $ids;
    }

    /**
     * The gate for a read of a whole searched field or of every record ID
     * that a lookup makes beyond its first read: the caller's budget
     * ($opts['mayFullRead']), and for another project a note that the probe
     * log line names the extra read.
     */
    private function fullReadGate($pid, array $opts)
    {
        return function () use ($opts, $pid) {
            if (isset($opts['mayFullRead']) && is_callable($opts['mayFullRead']) && !call_user_func($opts['mayFullRead'])) return false;
            if (!empty($opts['foreign'])) $this->crossExtraRead[(int) $pid] = true;
            return true;
        };
    }

    /**
     * The entry of $ids (record ID => DAG) whose ID matches $value, as
     * ['record','dag'], or null. The exact spelling wins over a match that
     * differs in letter case ($fold), $self (the record being edited) never
     * matches, and under "scope":"dag" only records of $dag count. $mark is
     * the record-ID field's numberMarkOf: IDs that hold numbers compare by value.
     */
    private static function recordIdMatch(array $ids, $value, $fold, $scope, $dag, $self, $mark = null)
    {
        $want = Logic::lookupKey($value, $fold, $mark);
        $best = null;
        foreach ($ids as $rec => $rdag) {
            $rec = (string) $rec;
            if ($self !== null && $rec === $self) continue;
            if ($scope === 'dag' && $rdag !== $dag) continue;
            if ($rec === $value) return ['record' => $rec, 'dag' => $rdag];
            if ($best === null && ($fold || $mark !== null) && Logic::lookupKey($rec, $fold, $mark) === $want) {
                $best = ['record' => $rec, 'dag' => $rdag];
            }
        }
        return $best;
    }

    /**
     * Every entry of $ids (record ID => DAG) whose ID matches $value, as
     * record ID => DAG, the exact spelling first: what recordIdMatch chooses
     * from, for a lookup that must judge each match ("where").
     */
    private static function recordIdMatches(array $ids, $value, $fold, $scope, $dag, $self, $mark = null)
    {
        $want = Logic::lookupKey($value, $fold, $mark);
        $exact = [];
        $other = [];
        foreach ($ids as $rec => $rdag) {
            $rec = (string) $rec;
            if ($self !== null && $rec === $self) continue;
            if ($scope === 'dag' && $rdag !== $dag) continue;
            if ($rec === $value) $exact[$rec] = $rdag;
            elseif (($fold || $mark !== null) && Logic::lookupKey($rec, $fold, $mark) === $want) $other[$rec] = $rdag;
        }
        return $exact + $other;
    }

    /**
     * Remember the Data Access Groups (null = none) of the records one read of
     * project $pid returned. $all: the read was every record ID, so readShows
     * has nothing more to read. $told false (dataWithGroups): a record with no
     * group may be in any, and is no sign of a record outside the caller's
     * (false).
     */
    private function noteGroupsSeen($pid, array $data, $all, $told = true)
    {
        if (!isset($this->groupVisibility[$pid])) $this->groupVisibility[$pid] = [];
        foreach ($data as $node) {
            if (!is_array($node)) continue;
            $g = self::dagOfRecordNode($node);
            if ($g === null && !$told) $g = false;
            $this->groupVisibility[$pid][$g === false ? '?' : ($g === null ? '' : 'g' . $g)] = $g;
        }
        if ($all) $this->groupVisibilityRead[$pid] = true;
    }

    /**
     * What one lookup compares: 'in', the 'target' field => value map (the
     * searched field plus the "match" targets, trimmed), each target's
     * Logic::lookupKey ('keys'), how they were made ('fold': letter case is
     * ignored unless the rule is caseSensitive; 'marks': numberMarkOf of each
     * searched field of project $pid), the one event id to search ('event',
     * null = every event), and the fields whose values the rule copies
     * ('returns', "return": fields of project $pid, "record" for the record ID
     * found; [] when it copies nothing). Null when the event cannot be
     * resolved or a "match" value is blank.
     */
    private function existsSpec($pid, array $rule, $value, array $locals, $eventId)
    {
        $in = isset($rule['existsIn']) ? (string) $rule['existsIn'] : '';
        if ($in === '') return null;
        $target = [];
        if ($in !== 'record') $target[$in] = Logic::lookupTrim($value);
        foreach ((isset($rule['existsMatch']) && is_array($rule['existsMatch'])) ? $rule['existsMatch'] : [] as $t => $l) {
            $lv = isset($locals[$l]) ? Logic::lookupTrim($locals[$l]) : '';
            if ($lv === '') return null;
            $target[(string) $t] = $lv;
        }
        $fold = empty($rule['caseSensitive']);
        $marks = $this->lookupMarks($pid, array_keys($target));
        $keys = [];
        foreach ($target as $f => $tv) $keys[$f] = Logic::lookupKey($tv, $fold, $marks[$f]);
        $recordMark = null;
        if ($in === 'record') {
            $pk = $this->recordIdFieldOf($pid);
            if ($pk !== '') $recordMark = $this->lookupMarks($pid, [$pk])[$pk];
        }
        $event = null;
        if (!empty($rule['existsEvent'])) {
            $event = !empty($rule['existsPid']) ? $this->eventIdIn($pid, $rule['existsEvent'])
                                                : $this->eventIdOf($pid, $rule['existsEvent']);
            if ($event === null) return null;
        } elseif ((isset($rule['existsScope']) ? $rule['existsScope'] : 'project') === 'event') {
            if ($eventId === null || $eventId === '') return null;
            $event = $eventId;
        }
        // The fields "return" copies from the entry found ("record": its ID).
        $returns = [];
        foreach ((isset($rule['existsReturn']) && is_array($rule['existsReturn'])) ? $rule['existsReturn'] : [] as $s => $_) {
            $returns[] = (string) $s;
        }
        $where = null;
        if (isset($rule['existsWhere'])) {
            // Checked when the rule was saved, arithmetic against the project's
            // setting (existsWhereErrors); a stored rule that no longer parses
            // answers unknown, never "found".
            $p = Logic::parse((string) $rule['existsWhere'], AnnotationRules::whereOptions(['arith' => true]));
            if (empty($p['ok'])) return null;
            $wf = AnnotationRules::existsWhereFieldsOf((string) $rule['existsWhere']);
            // Arithmetic in it pays out of the record's evaluation budget, the one
            // current when it is paid (a scan begins one per record).
            $where = ['ast' => $p['ast'], 'fields' => $wf, 'marks' => $this->lookupMarks($pid, $wf),
                      'charge' => function ($units) use ($pid) { return call_user_func($this->evaluationCharge($pid), $units); }];
        }
        // A saved Missing Data Code is no value: "NA" saved there is not found
        // by "na" typed here, letter case ignored or not.
        return ['in' => $in, 'target' => $target, 'keys' => $keys, 'fold' => $fold, 'marks' => $marks,
                'recordMark' => $recordMark, 'codes' => $this->missingDataCodes($pid), 'event' => $event,
                'returns' => $returns, 'where' => $where];
    }

    /**
     * Whether one entry of an exported data set (a recordContexts context)
     * holds every target value (by existsSpec's keys): null when it does not,
     * else whether it holds each spelled exactly as looked up. A saved
     * Missing Data Code matches nothing. An entry that holds the values but
     * fails the rule's "where" condition is no match either, and sets
     * $filtered, so the caller can tell "saved, but not where the conditions
     * hold" from "not saved".
     */
    private static function existsRowMatch(array $ctx, array $spec, &$filtered = null)
    {
        $row = $ctx['values'];
        $exact = true;
        foreach ($spec['target'] as $f => $tv) {
            $rv = (isset($row[$f]) && !is_array($row[$f])) ? Logic::lookupTrim($row[$f]) : '';
            if ($spec['codes'] && self::isMissingCode($rv, $spec['codes'])) return null;
            if ($rv === $tv) continue;
            $exact = false;
            if (Logic::lookupKey($rv, $spec['fold'], $spec['marks'][$f]) !== $spec['keys'][$f]) return null;
        }
        $w = self::existsWherePasses($ctx, $spec);
        if ($w !== true) {
            // 'limit' outlasts any later entry that fails: no answer may say "not found"
            $filtered = $w === null || $filtered === 'limit' ? 'limit' : true;
            return null;
        }
        return $exact;
    }

    /**
     * Whether one entry holds the value looked up in the searched field, the
     * "match" fields and "where" left aside: all that is read of an entry of
     * another Data Access Group than the caller's (EXI-3, existsSpec
     * 'judgeIn'). A saved Missing Data Code holds nothing.
     */
    private static function existsRowHoldsValue(array $ctx, array $spec)
    {
        $in = $spec['in'];
        if (!isset($spec['keys'][$in])) return false;
        $row = $ctx['values'];
        $rv = (isset($row[$in]) && !is_array($row[$in])) ? Logic::lookupTrim($row[$in]) : '';
        if ($rv === '' || ($spec['codes'] && self::isMissingCode($rv, $spec['codes']))) return false;
        return Logic::lookupKey($rv, $spec['fold'], $spec['marks'][$in]) === $spec['keys'][$in];
    }

    /**
     * Whether one entry (a recordContexts context) meets the rule's "where"
     * condition; true for a rule without one. The condition reads the entry
     * as REDCap stores it, with the rule's letter case (existsSpec 'fold'),
     * and a blank side of < > <= >= gives no answer, so the comparison fails
     * (Logic::BLANK_INERT). A Missing Data Code answers = and <> as itself
     * and gives no answer to < > <= >=, as in "when" (AST-10). A field that
     * holds numbers with a decimal comma is read by
     * value ("3,5" is 3.5). A repeat instance carries its event row's values
     * (recordContexts), except a checkbox: REDCap gives every row of an
     * export the checkbox's codes, all "0" where the form is not that row's,
     * which would hide the event row's ticks. A checkbox with no box ticked
     * in the instance therefore reads the event row's boxes.
     * Null when arithmetic in the condition was not worked out (a number past
     * the digit limit, or the evaluation budget spent): the entry neither
     * meets the condition nor fails it.
     */
    private static function existsWherePasses(array $ctx, array $spec)
    {
        if (empty($spec['where'])) return true;
        $vals = $ctx['values'];
        $base = null;
        if (isset($ctx['repeatKey']) && $ctx['repeatKey'] !== null && isset($ctx['node'][$ctx['event_id']])
                && is_array($ctx['node'][$ctx['event_id']])) {
            $base = $ctx['node'][$ctx['event_id']];
        }
        $comma = [];
        foreach ($spec['where']['fields'] as $f) {
            if (isset($spec['where']['marks'][$f]) && $spec['where']['marks'][$f] === 'comma') $comma[] = $f;
            if ($base !== null && isset($vals[$f]) && is_array($vals[$f]) && isset($base[$f]) && is_array($base[$f])
                    && !in_array('1', array_map('strval', $vals[$f]), true)) {
                $vals[$f] = $base[$f];
            }
        }
        $limited = false;
        $holds = AnnotationRules::existsWhereHolds($spec['where']['ast'], $vals, !$spec['fold'], $comma,
            isset($spec['codes']) && is_array($spec['codes']) ? $spec['codes'] : [],
            isset($spec['where']['charge']) ? $spec['where']['charge'] : null, $limited);
        return $limited ? null : $holds;
    }

    /**
     * An entry of an exported data set that holds every target value (by
     * existsSpec's keys), as ['record','dag'], or null. Of several, the first
     * in Data Access Group $prefer (the caller's, so staff can be shown it),
     * then the first spelled exactly as looked up. A saved Missing Data Code
     * matches nothing. An entry that fails "where" is skipped and sets
     * $filtered (existsRowMatch).
     */
    private static function existsMatchIn(array $data, array $spec, $scope, $dag, $prefer = null, &$filtered = null, &$beyond = false)
    {
        $best = null;
        $bestScore = -1;
        $top = ($prefer !== null ? 2 : 0) + 1;
        $skip = isset($spec['skip']) ? $spec['skip'] : null;
        $only = isset($spec['judgeIn']) ? $spec['judgeIn'] : null;
        foreach ($data as $rec => $node) {
            if (!is_array($node)) continue;
            $rdag = self::dagOfRecordNode($node);
            if ($scope === 'dag' && $rdag !== $dag) continue;
            foreach (self::recordContexts($node) as $ctx) {
                if ($spec['event'] !== null && (string) $ctx['event_id'] !== (string) $spec['event']) continue;
                if ($skip !== null && self::existsEntrySkipped($skip, $rec, $ctx)) continue;
                if ($only !== null && $rdag !== $only) {
                    if (self::existsRowHoldsValue($ctx, $spec)) $beyond = true;
                    continue;
                }
                $exact = self::existsRowMatch($ctx, $spec, $filtered);
                if ($exact === null) continue;
                $score = ($prefer !== null && $rdag === $prefer ? 2 : 0) + ($exact ? 1 : 0);
                if ($score > $bestScore) {
                    $best = ['record' => (string) $rec, 'dag' => $rdag];
                    $bestScore = $score;
                    if ($score === $top) return $best;
                }
            }
        }
        return $best;
    }

    /**
     * Every entry of an exported data set that holds every target value, for a
     * rule that copies values ("return"): ['record','dag','exact','values'],
     * 'values' being field => the value saved in that entry's row ("record":
     * the record ID). A row of a repeating instance carries the values of its
     * event's row too (recordContexts), so a value copied from a form that
     * does not repeat is the same in each. A saved Missing Data Code is no
     * value to copy: it is copied as "". Only entries that meet "where" are
     * hits, so values are copied only from them; one that fails it sets
     * $filtered.
     */
    private static function existsHitsIn(array $data, array $spec, $scope, $dag, &$filtered = null, &$beyond = false)
    {
        $hits = [];
        $skip = isset($spec['skip']) ? $spec['skip'] : null;
        $only = isset($spec['judgeIn']) ? $spec['judgeIn'] : null;
        foreach ($data as $rec => $node) {
            if (!is_array($node)) continue;
            $rdag = self::dagOfRecordNode($node);
            if ($scope === 'dag' && $rdag !== $dag) continue;
            foreach (self::recordContexts($node) as $ctx) {
                if ($spec['event'] !== null && (string) $ctx['event_id'] !== (string) $spec['event']) continue;
                if ($skip !== null && self::existsEntrySkipped($skip, $rec, $ctx)) continue;
                if ($only !== null && $rdag !== $only) {
                    if (self::existsRowHoldsValue($ctx, $spec)) $beyond = true;
                    continue;
                }
                $exact = self::existsRowMatch($ctx, $spec, $filtered);
                if ($exact === null) continue;
                $hits[] = ['record' => (string) $rec, 'dag' => $rdag, 'exact' => $exact,
                           'values' => self::copiedValues($ctx['values'], (string) $rec, $spec)];
            }
        }
        return $hits;
    }

    /** The values a rule copies out of one row of record $rec (existsHitsIn). */
    private static function copiedValues(array $row, $rec, array $spec)
    {
        $out = [];
        foreach ($spec['returns'] as $f) {
            if ($f === 'record') {
                $out[$f] = (string) $rec;
                continue;
            }
            $v = (isset($row[$f]) && !is_array($row[$f])) ? (string) $row[$f] : '';
            if ($spec['codes'] && self::isMissingCode($v, $spec['codes'])) $v = '';
            $out[$f] = $v;
        }
        return $out;
    }

    /**
     * The hit staff are shown, as existsMatchIn picks it: in Data Access Group
     * $prefer first, then spelled exactly as looked up, then the first.
     */
    private static function bestExistsHit(array $hits, $prefer)
    {
        $best = null;
        $bestScore = -1;
        foreach ($hits as $h) {
            $score = ($prefer !== null && $h['dag'] === $prefer ? 2 : 0) + ($h['exact'] ? 1 : 0);
            if ($score > $bestScore) {
                $best = $h;
                $bestScore = $score;
            }
        }
        return $best;
    }

    /**
     * What a rule that copies values ("return") copies, from the entries the
     * lookup found:
     *   ['returned' => field => value]  every visible entry holds the same values;
     *   ['returnConflict' => n]          the n visible entries do not all hold
     *                                    the same ones: nothing is copied;
     *                                    'returnOptions' lists the different
     *                                    values they hold (field => value);
     *   ['returnWithheld' => true]       the value is saved only outside group
     *                                    $visible: nothing is copied.
     * $visible is the Data Access Group of the person the lookup runs for
     * (null: no group, every entry is visible). A person in a group sees the
     * values of their own group's entries only, as REDCap shows them records.
     */
    private static function existsReturnOutcome(array $hits, array $returns, $visible)
    {
        $tuples = [];
        $seen = 0;
        foreach ($hits as $h) {
            if ($visible !== null && $h['dag'] !== $visible) continue;
            $seen++;
            $vals = [];
            foreach ($returns as $f) $vals[$f] = isset($h['values'][$f]) ? (string) $h['values'][$f] : '';
            // serialize, not json_encode: a value that is not valid UTF-8 (a
            // legacy import) makes json_encode fail, and every such tuple
            // would then share one key and read as agreeing.
            $tuples[serialize($vals)] = $vals;
        }
        if (!$tuples) return ['returnWithheld' => true];
        if (count($tuples) > 1) return ['returnConflict' => $seen, 'returnOptions' => array_values($tuples)];
        return ['returned' => reset($tuples)];
    }

    /**
     * A record-ID lookup that found $hit, with what the rule copies from that
     * record: the row of "event" in a longitudinal project, else its one row
     * (existsReturnProblem keeps the copied fields off repeating forms and
     * asks for "event" in a longitudinal project). A record without a row
     * there gives "" for each field. A read that fails answers unknown.
     */
    private function recordFoundWithReturns($pid, array $spec, array $hit, $prefer)
    {
        $out = ['state' => 'found'] + $hit;
        if (!$spec['returns']) return $out;
        $row = [];
        $fields = array_values(array_diff($spec['returns'], ['record']));
        if ($fields) {
            $p = ['project_id' => $pid, 'return_format' => 'array', 'records' => [$hit['record']], 'fields' => $fields];
            if ($spec['event'] !== null) $p['events'] = [$spec['event']];
            $d = \REDCap::getData($p);
            if (!is_array($d)) return ['state' => 'unknown', 'record' => null, 'dag' => null, 'why' => 'the values to copy could not be read just now'];
            $node = isset($d[$hit['record']]) && is_array($d[$hit['record']]) ? $d[$hit['record']] : [];
            foreach (self::recordContexts($node) as $ctx) {
                if ($ctx['repeatKey'] !== null) continue;
                if ($spec['event'] !== null && (string) $ctx['event_id'] !== (string) $spec['event']) continue;
                $row = $ctx['values'];
                break;
            }
        }
        $h = $hit + ['exact' => true, 'values' => self::copiedValues($row, $hit['record'], $spec)];
        return $out + self::existsReturnOutcome([$h], $spec['returns'], $prefer);
    }

    /**
     * The scan's answer: the searched fields of the whole project are read
     * ONCE per rule and request into a hash set, and each record is answered
     * from it. An index that cannot be read, or that would not fit in memory,
     * answers unknown for every record of the request.
     */
    private function existsIndexLookup($pid, array $rule, $value, array $locals, $eventId, $dag, $self = null)
    {
        $unknown = ['state' => 'unknown', 'record' => null, 'dag' => null];
        $spec = $this->existsSpec($pid, $rule, $value, $locals, $eventId);
        if ($spec === null) return $unknown;
        $scope = isset($rule['existsScope']) ? $rule['existsScope'] : 'project';
        if ($scope === 'dag' && $dag === false) return $unknown;
        $fields = array_keys($spec['target']);
        $where = $spec['where'];
        // Rules that search the same fields but test a different "where"
        // need their own index: whether an entry passes is kept in it.
        $key = json_encode([(int) $pid, $spec['in'], $fields, isset($rule['existsEvent']) ? $rule['existsEvent'] : null,
                            $spec['fold'], $spec['marks'], $spec['recordMark'],
                            $where !== null ? [Logic::canonicalKey((string) $rule['existsWhere'], $spec['fold']), $where['marks']] : null]);
        $read = array_values(array_unique(array_merge($fields, $where !== null ? $where['fields'] : [])));
        $foreign = !empty($rule['existsPid']);
        if (!array_key_exists($key, $this->existsIndexes)) {
            // Another project's index costs one read there per request: it is
            // counted against that project's budget and leaves one line in its
            // module log.
            $over = $foreign ? $this->crossRateLimited($pid, 'scan') : null;
            if ($over !== null) {
                $this->existsIndexes[$key] = false;
                if ($over === 'log') $this->logCrossIndexRead($pid, $read, 'throttled');
            } else {
                $this->existsIndexes[$key] = $this->buildExistsIndex($pid, $spec['in'], $fields,
                    !empty($rule['existsEvent']) ? $spec['event'] : null, $foreign, $spec['fold'], $spec['marks'],
                    $spec['recordMark'], $spec['codes'], $where);
                if ($foreign) $this->logCrossIndexRead($pid, $read, $this->existsIndexes[$key] === false ? 'failed' : 'read');
            }
        }
        $idx = $this->existsIndexes[$key];
        if ($idx === false) return $unknown;
        $k = self::existsIndexKey(array_values($spec['keys']));
        if ($spec['in'] === 'record') $k = Logic::lookupKey($value, $spec['fold'], $spec['recordMark']);
        $self = ($self !== null && $self !== '') ? (string) $self : null;
        $filtered = false;
        foreach (isset($idx[$k]) ? $idx[$k] : [] as $hit) {
            if ($spec['in'] === 'record' && $hit[0] === $self) continue;
            if ($scope === 'dag' && $hit[1] !== $dag) continue;
            if ($scope === 'event' && (string) $hit[2] !== (string) $spec['event']) continue;
            if (empty($hit[3])) {
                $filtered = true;
                continue;
            }
            return ['state' => 'found', 'record' => $hit[0], 'dag' => $hit[1]];
        }
        // The index read is the evidence (buildExistsIndex noted what it
        // showed); the scan never makes a second, uncounted read there.
        if ($foreign && !$this->readShows($pid, function ($g) { return true; }, function () { return false; })) {
            return $unknown + ['why' => 'the other project showed no records to this scan'];
        }
        return self::existsFilteredMiss(['state' => 'not-found', 'record' => null, 'dag' => null], $filtered);
    }

    /**
     * key => [[record, dag, event_id, passes], ...] for one searched field set,
     * or false. The key is existsIndexKey of the values' Logic::lookupKey
     * ($fold, $marks) in rule order; a record-ID index is keyed by the record
     * ID's lookupKey ($fold, $recordMark), so IDs that differ only in letter
     * case share a key. An entry holding a Missing Data Code ($codes) holds
     * nothing to find. passes: whether the entry meets the rule's "where"
     * ($where, existsSpec's; always true without one), so a lookup can tell
     * "saved, but not where the conditions hold" from "not saved" from this
     * one index.
     * One hit is kept per (DAG, event) under a key - all a lookup ever asks -
     * so a value repeated in many records costs one entry, not a list that
     * every later record has to be compared against. An entry that passes
     * takes the place of one that does not.
     * $foreign: the project is another one; what the read showed is noted for
     * readShows, the evidence that a "not found" there is real.
     *
     * The record IDs are read first (recordIdsOf), then the searched fields in
     * chunks of records. After each chunk the memory the index has grown by is
     * projected over the records still to read, and the build stops (false)
     * as soon as that projection passes the cap: well before the read that
     * would have run the request out of memory, not after it. A record-ID
     * index with "where" reads the "where" fields the same way, and judges
     * each record's event rows as recordWhereHit does. Each field "where"
     * reads makes the chunks smaller, so a chunk's read stays about the size
     * it is without one.
     */
    private function buildExistsIndex($pid, $in, array $fields, $event, $foreign = false, $fold = true, array $marks = [],
                                      $recordMark = null, array $codes = [], ?array $where = null)
    {
        // A rule that tests only the value searched (one field, or a record
        // ID, and no "where") is indexed from the data table: one statement
        // per field, not an export of every record in chunks, which each work
        // request of a durable scan paid again (EXS-5, PRF-5).
        if (!$foreign && $where === null && ($in === 'record' || count($fields) === 1)) {
            $t = $this->existsIndexFromTable($pid, $in, $in === 'record' ? null : (string) $fields[0], $event, $fold, $marks,
                $recordMark, $codes);
            if ($t !== null) return $t;
        }
        try {
            // Every record with its group, so the chunks below need not ask again.
            $ids = $this->recordIdsOf($pid, null, true);
            if ($ids === null) return false;
            $idx = [];
            if ($in === 'record' && $where === null) {
                foreach ($ids as $rec => $rdag) $idx[Logic::lookupKey((string) $rec, $fold, $recordMark)][] = [(string) $rec, $rdag, null, true];
                return $idx;
            }
            $judge = ['where' => $where, 'fold' => $fold];
            if ($in === 'record' && $this->recordIdFieldOf($pid) === '') return false;
            $read = $in === 'record' ? array_merge([$this->recordIdFieldOf($pid)], $where['fields'])
                                     : array_merge($fields, $where !== null ? $where['fields'] : []);
            $read = array_values(array_unique($read));
            $base = $in === 'record' ? 1 : max(1, count($fields));
            $chunkSize = max(1, (int) floor(self::$existsIndexChunk * $base / max($base, count($read))));
            $cap = $this->existsIndexCap !== null ? (int) $this->existsIndexCap : (int) (self::memoryLimitBytes() * 0.6);
            $params = ['project_id' => $pid, 'return_format' => 'array', 'fields' => $read, 'exportDataAccessGroups' => true];
            if ($event !== null) $params['events'] = [$event];
            $total = count($ids);
            $done = 0;
            $start = memory_get_usage();
            foreach (array_chunk(array_map('strval', array_keys($ids)), $chunkSize) as $chunk) {
                $data = \REDCap::getData($params + ['records' => $chunk]);
                if (!is_array($data)) return false;
                if ($in === 'record') {
                    // Every record ID is in the index; a record whose rows all
                    // fail (or that has no row in "event") is kept as failing.
                    foreach ($chunk as $rec) {
                        $node = (isset($data[$rec]) && is_array($data[$rec])) ? $data[$rec] : [];
                        $pass = false;
                        foreach (self::recordContexts($node) as $ctx) {
                            if ($ctx['repeatKey'] !== null) continue;
                            if ($event !== null && (string) $ctx['event_id'] !== (string) $event) continue;
                            $w = self::existsWherePasses($ctx, $judge);
                            // not worked out: no index says it passes or fails (the lookups answer unknown)
                            if ($w === null) return false;
                            if ($w) { $pass = true; break; }
                        }
                        $idx[Logic::lookupKey($rec, $fold, $recordMark)][] = [$rec, $ids[$rec], null, $pass];
                    }
                } else {
                    foreach ($data as $rec => $node) {
                        if (!is_array($node)) continue;
                        $rdag = isset($ids[$rec]) ? $ids[$rec] : null;
                        foreach (self::recordContexts($node) as $ctx) {
                            if ($event !== null && (string) $ctx['event_id'] !== (string) $event) continue;
                            $parts = [];
                            foreach ($fields as $f) {
                                $v = (isset($ctx['values'][$f]) && !is_array($ctx['values'][$f])) ? Logic::lookupTrim($ctx['values'][$f]) : '';
                                if ($v === '') continue 2;   // an entry with a blank searched field holds nothing to find
                                if ($codes && self::isMissingCode($v, $codes)) continue 2;
                                $parts[] = Logic::lookupKey($v, $fold, isset($marks[$f]) ? $marks[$f] : null);
                            }
                            $k = self::existsIndexKey($parts);
                            $slot = ($rdag === null ? '' : 'g' . $rdag) . "\x1e" . (string) $ctx['event_id'];
                            if (isset($idx[$k][$slot]) && $idx[$k][$slot][3]) continue;
                            $pass = self::existsWherePasses($ctx, $judge);
                            if ($pass === null) return false;
                            if (!isset($idx[$k][$slot]) || $pass) $idx[$k][$slot] = [(string) $rec, $rdag, (string) $ctx['event_id'], $pass];
                        }
                    }
                }
                unset($data);
                $done += count($chunk);
                if (self::indexOverrun(memory_get_usage(), $start, $done, $total, $cap)) return false;
            }
            return $idx;
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * buildExistsIndex's index for a rule that tests only the value searched,
     * from the data table (Scan\FieldValues::eachRow): the rows of $field (of
     * $event, or every event), or the record-ID rows for a record-ID lookup
     * ($in "record"). Each record's Data Access Group comes from the table's
     * group rows (tableGroupsOf). The same entries the export gives: a blank
     * or a Missing Data Code holds nothing to find, and one hit is kept per
     * (group, event) under a key. Null when the table or a group name cannot
     * be read (the caller exports instead); false when the index would pass
     * the memory cap.
     */
    private function existsIndexFromTable($pid, $in, $field, $event, $fold, array $marks, $recordMark, array $codes)
    {
        $groups = $this->tableGroupsOf($pid);
        if ($groups === null) return null;
        $cap = $this->existsIndexCap !== null ? (int) $this->existsIndexCap : (int) (self::memoryLimitBytes() * 0.6);
        $idx = [];
        $n = 0;
        $over = false;
        $full = function () use (&$n, &$over, $cap) {
            if (!$over && $cap > 0 && (++$n & 2047) === 0 && memory_get_usage() >= $cap) $over = true;
            return $over;
        };
        if ($in === 'record') {
            $pk = $this->recordIdFieldOf($pid);
            if ($pk === '') return null;
            $seen = [];
            $ok = $this->fieldValues()->eachRow($pid, $pk, null,
                function ($rec) use (&$idx, &$seen, $groups, $fold, $recordMark, $full) {
                    if (isset($seen[$rec]) || $full()) return;
                    $seen[$rec] = true;
                    $idx[Logic::lookupKey($rec, $fold, $recordMark)][] = [$rec, isset($groups[$rec]) ? $groups[$rec] : null, null, true];
                });
        } else {
            $mark = isset($marks[$field]) ? $marks[$field] : null;
            $ok = $this->fieldValues()->eachRow($pid, $field, $event,
                function ($rec, $evt, $v) use (&$idx, $groups, $fold, $mark, $codes, $full) {
                    if ($full()) return;
                    $v = Logic::lookupTrim($v);
                    if ($v === '' || ($codes && self::isMissingCode($v, $codes))) return;
                    $k = self::existsIndexKey([Logic::lookupKey($v, $fold, $mark)]);
                    $rdag = isset($groups[$rec]) ? $groups[$rec] : null;
                    $slot = ($rdag === null ? '' : 'g' . $rdag) . "\x1e" . $evt;
                    if (!isset($idx[$k][$slot])) $idx[$k][$slot] = [$rec, $rdag, $evt, true];
                });
        }
        if (!$ok) return null;
        return $over ? false : $idx;
    }

    /**
     * Record => unique name of its Data Access Group, from the data table's
     * group rows (REDCap keeps a record's group as field "__GROUPID__"); a
     * record with no such row is in no group and is not listed. Null when the
     * table cannot be read or a group's name cannot.
     */
    private function tableGroupsOf($pid)
    {
        $groups = $this->groupNamesOf($pid);
        return ($groups === null || in_array(null, $groups, true)) ? null : $groups;
    }

    /**
     * Whether an index that used $start bytes before its first chunk and $now
     * after $done of $total records will pass $cap (0 = no cap) by the time
     * every record is read, growing as it has so far.
     */
    private static function indexOverrun($now, $start, $done, $total, $cap)
    {
        if ($cap <= 0) return false;
        return $now + max(0, $now - $start) / max(1, $done) * max(0, $total - $done) >= $cap;
    }

    /** Records per read when the scan index reads a searched field (buildExistsIndex). */
    private static $existsIndexChunk = 2000;

    /** Bytes the scan index may bring the request to; null = 60% of memory_limit. Tests set it. */
    private $existsIndexCap = null;

    /**
     * One key for a list of lookup keys: each prefixed with its length in
     * bytes, so no value can run into the next, and a key costs its values'
     * bytes plus a few (hex doubled them, and the index is capped by memory).
     */
    private static function existsIndexKey(array $parts)
    {
        $k = '';
        foreach ($parts as $p) $k .= strlen((string) $p) . ':' . $p;
        return $k;
    }

    /** The event id of a unique event name in this project, or null. */
    private function eventIdOf($pid, $name)
    {
        try {
            if (!is_callable(['\REDCap', 'getEventNames'])) return null;
            $names = \REDCap::getEventNames(true);
            if (!is_array($names)) return null;
            foreach ($names as $id => $unique) {
                if ((string) $unique === (string) $name) return $id;
            }
        } catch (\Throwable $e) {
            Faults::swallow($e, 'UniversalValidator::eventIdOf');
        }
        return null;
    }

    // -- @UVEXISTS in another project ----------------------------------------

    /** Default budgets of the cross-project lookups (system settings override them). */
    const CROSS_USER_PER_MINUTE = 30;
    const CROSS_PROJECT_PER_MINUTE = 1200;

    /**
     * The one message for every reason another project cannot be searched:
     * not a project, the module not enabled there, no consent for this
     * project, a field it did not list. One text for all of them, so a
     * designer here cannot use the error to learn anything about that project.
     */
    const CROSS_UNAVAILABLE = 'project %d cannot be searched from this project. It must have this module enabled and '
        . 'list this project, with every field this lookup searches or filters on, under "Projects that may look up '
        . 'values here" in its module settings, and an "event" must be one of its unique event names.';

    /** Why a caller is refused when what they may do could not be read (LiveLookups::signedInCaller). */
    const RIGHTS_UNREAD_WHY = 'your rights to the forms this lookup reads could not be read just now';

    /**
     * What a live lookup answers staff when a "when" of the field's rule was
     * not worked out: it reads a field that could not be read or one the
     * user may not open (the page defers the rule then), or its arithmetic
     * was not worked out. No branch is chosen, so nothing was checked
     * (activeRuleFor). The save audit names the rule.
     */
    const LIVE_BRANCH_LIMIT = 'not checked: a "when" condition was not worked out (it reads a field that could not be read here '
        . 'or that you may not open, a number in its arithmetic is too long, or the evaluation budget is spent), '
        . 'so no branch could be chosen';

    /**
     * The one refusal of a "where" whose reason would describe another
     * project's fields: their types, choice codes, forms or events
     * (existsWhereProblem). That project's team can say which applies.
     */
    const CROSS_FILTER_UNAVAILABLE = 'project %d cannot apply this "where" condition to the entry the lookup finds. '
        . 'Each field it tests must be a field there with one value (a checkbox is tested as [field(code)] with one '
        . 'of its codes), compared with a value of its kind (a date written as Y-M-D, a number with a decimal point), '
        . 'and be on the form searched or on a form that does not repeat, in every event the value can be found in; '
        . 'with "in":"record" every field must be on a form that does not repeat and, in a longitudinal project, '
        . '"event" must name an event that holds those forms and does not repeat.';

    /**
     * The one refusal of a "return" whose reason would describe how another
     * project is built (existsReturnProblem). That project's team can say which
     * of these applies.
     */
    const CROSS_RETURN_UNAVAILABLE = 'project %d cannot give the values "return" asks for in the entry the lookup finds. '
        . 'Each field copied must be on the form searched or on a form that does not repeat, and on a form of every event '
        . 'the value can be found in; with "in":"record" in a longitudinal project, "event" must name an event that does '
        . 'not repeat.';

    /** @var array "a|b" => consent row or null, per request */
    private $crossConsents = [];
    /** @var array pid => \Project or null, per request */
    private $projectObjects = [];
    /** @var array pid => userRightsIn() answer, per request */
    private $rightsIn = [];

    /**
     * @var array other project id => true for every read about that project
     * that FAILED this request, and 0 => true when the server switch could not
     * be read (review R3U-1). See crossUnread().
     */
    private $crossReadFailed = [];

    /**
     * Whether a refusal of project $b may rest on a read that failed rather
     * than on what was read (review R3U-1).
     *
     * Every read on the cross-project path fails closed - rights that cannot
     * be read are no rights, a module state that cannot be read is "not
     * enabled", an agreement that cannot be read is no agreement - and that
     * stays: the lookup is refused either way. What changes is that a refusal
     * can now say it was a moment and not a decision. ScanService marked every
     * refusal of a stored run final, so one database blip in the rights read
     * of the other project ended a watching tab's watch for good, while the
     * next ask would have shown the run.
     *
     * Any failed read about $b this request counts, read or memoized, so a
     * refusal is called a decision only when nothing about $b failed; a
     * decision taken beside an unrelated failure is merely asked again.
     */
    private function crossUnread($b)
    {
        return isset($this->crossReadFailed[0]) || isset($this->crossReadFailed[(int) $b]);
    }

    /** Whether an administrator allowed lookups in other projects on this server. */
    private function crossProjectOn()
    {
        try {
            return in_array($this->getSystemSetting('exists-system-cross-project'), [true, 1, '1', 'true'], true);
        } catch (\Throwable $e) {
            $this->crossReadFailed[0] = true;
            return false;
        }
    }

    /**
     * The action that carries several live lookups in one request, the
     * lookups it may carry, and how many (LiveLookups::lookupBatch; twins
     * QRID_LOOKUP_BATCH_ACTION and QRID_LOOKUP_BATCH_MAX in js/engine.js).
     */
    const LOOKUP_BATCH_ACTION = 'lookup-batch';
    const LOOKUP_BATCH_OF = ['unique-check', 'exists-check'];
    const LOOKUP_BATCH_MAX = 40;

    /** Longest wait the system setting lookup-save-hold-ms may ask for; the engine refuses more (QRID_SAVE_HOLD_MAX_MS). */
    const LOOKUP_SAVE_HOLD_MAX_MS = 10000;

    /**
     * The system setting lookup-save-hold-ms: milliseconds a save waits for a
     * live lookup still on its way, 0 for never. Null when blank, not a whole
     * number or above LOOKUP_SAVE_HOLD_MAX_MS, and the page keeps its own.
     */
    private function lookupSaveHoldMs()
    {
        try {
            $v = $this->getSystemSetting('lookup-save-hold-ms');
        } catch (\Throwable $e) {
            return null;
        }
        $v = is_int($v) ? (string) $v : trim((string) $v);
        if (!preg_match('/^(0|[1-9][0-9]{0,4})$/', $v) || (int) $v > self::LOOKUP_SAVE_HOLD_MAX_MS) return null;
        return (int) $v;
    }

    /** A whole-number system setting above zero, or $default when blank or not one. */
    private function systemCount($key, $default)
    {
        try {
            $v = $this->getSystemSetting($key);
        } catch (\Throwable $e) {
            return $default;
        }
        $v = is_int($v) ? (string) $v : trim((string) $v);
        return preg_match('/^[1-9][0-9]{0,6}$/', $v) ? (int) $v : $default;
    }

    /**
     * The project id an @UVEXISTS "project" names: the id itself, or the
     * project this project's "exists-project-aliases" maps the alias to. Null
     * for an alias that is not set up here.
     */
    private function existsProjectPid($pid, $ref)
    {
        $ref = strtolower(trim((string) $ref));
        if (preg_match('/^[1-9][0-9]{0,9}$/', $ref)) return (int) $ref;
        try {
            $rows = $this->getSubSettings('exists-project-aliases', $pid);
        } catch (\Throwable $e) {
            $this->noteConfigUnread($pid, 'this project\'s lookup aliases');
            return null;
        }
        foreach (is_array($rows) ? $rows : [] as $row) {
            if (!is_array($row)) continue;
            $alias = isset($row['exists-alias']) ? strtolower(trim((string) $row['exists-alias'])) : '';
            $target = isset($row['exists-alias-project']) ? trim((string) $row['exists-alias-project']) : '';
            if ($alias === $ref && preg_match('/^[1-9][0-9]{0,9}$/', $target)) return (int) $target;
        }
        return null;
    }

    /** Whether this module is enabled in project $pid. Fails closed. */
    private function moduleEnabledIn($pid)
    {
        try {
            if (!is_callable([$this, 'isModuleEnabled'])) return false;
            $prefix = isset($this->PREFIX) ? $this->PREFIX : null;
            if (!is_string($prefix) || $prefix === '') return false;
            if (!$this->isModuleEnabled($prefix, (int) $pid)) return false;
            if (is_callable([$this, 'getProjectStatus']) && $this->getProjectStatus((int) $pid) === null) return false;
            return $this->projectNotDeleted($pid);
        } catch (\Throwable $e) {
            $this->crossReadFailed[(int) $pid] = true;
            return false;
        }
    }

    /**
     * Whether project $pid exists and is not deleted. A deleted project keeps
     * its row, its settings and its data until REDCap purges it, and the
     * framework still reports a status for it, so only date_deleted tells.
     * Fails closed: no row, or a read that fails, is a deleted project.
     */
    private function projectNotDeleted($pid)
    {
        try {
            $rows = (new Scan\ModuleDb($this))->select(
                'SELECT date_deleted FROM redcap_projects WHERE project_id = ?', [(int) $pid]);
            return is_array($rows) && count($rows) === 1 && is_array($rows[0])
                && array_key_exists(0, $rows[0]) && $rows[0][0] === null;
        } catch (\Throwable $e) {
            $this->crossReadFailed[(int) $pid] = true;
            return false;
        }
    }

    /**
     * What project $b agreed to answer for project $a: ['mode' => rights|answer,
     * 'targets' => field => true ("record" = the record ID), 'surveys' => bool],
     * or null. Null covers every reason alike - the server switch off, $b the
     * same project or not one, the module not enabled there, no row naming $a,
     * two rows naming it - and callers answer them all the same way. Read once
     * per request.
     */
    private function crossConsent($a, $b)
    {
        $a = (int) $a;
        $b = (int) $b;
        $k = $a . '|' . $b;
        if (array_key_exists($k, $this->crossConsents)) return $this->crossConsents[$k];
        $this->crossConsents[$k] = null;
        if ($a <= 0 || $b <= 0 || $a === $b || !$this->crossProjectOn() || !$this->moduleEnabledIn($b)) return null;
        try {
            $rows = $this->getSubSettings('exists-consumers', $b);
        } catch (\Throwable $e) {
            $this->crossReadFailed[$b] = true;
            return null;
        }
        $found = null;
        foreach (is_array($rows) ? $rows : [] as $row) {
            $c = self::consumerRow($row);
            if ($c === null || $c['project'] !== $a) continue;
            if ($found !== null) return null;   // two rows for one project: neither is the agreement
            $found = $c;
        }
        if ($found === null) return null;
        unset($found['project']);
        return $this->crossConsents[$k] = $found;
    }

    /**
     * One "exists-consumers" row read strictly, or null when it is incomplete:
     * a project id, at least one field, a known mode (blank = rights). Survey
     * answers count only with the "answer" mode. 'returns' are the fields
     * whose values the asking project may copy (@UVEXISTS "return"): none
     * under the "answer" mode, and none when the list holds a name that is not
     * a field name (read strictly, as the searched fields are).
     */
    private static function consumerRow($row)
    {
        if (!is_array($row)) return null;
        $p = isset($row['exists-consumer-project']) ? trim((string) $row['exists-consumer-project']) : '';
        if (!preg_match('/^[1-9][0-9]{0,9}$/', $p)) return null;
        $targets = self::consumerTargets(isset($row['exists-consumer-targets']) ? $row['exists-consumer-targets'] : '');
        if (!$targets) return null;
        $mode = isset($row['exists-consumer-mode']) ? trim((string) $row['exists-consumer-mode']) : '';
        if ($mode === '') $mode = 'rights';
        if ($mode !== 'rights' && $mode !== 'answer') return null;
        $surveys = in_array(isset($row['exists-consumer-surveys']) ? $row['exists-consumer-surveys'] : false, [true, 1, '1', 'true'], true);
        $returns = $mode === 'rights'
            ? self::consumerTargets(isset($row['exists-consumer-returns']) ? $row['exists-consumer-returns'] : '') : [];
        return ['project' => (int) $p, 'mode' => $mode, 'targets' => $targets, 'surveys' => $surveys && $mode === 'answer',
                'returns' => $returns];
    }

    /** "a, b record" as [a => true, b => true, record => true]; [] when any name is not a field name. */
    private static function consumerTargets($text)
    {
        $out = [];
        foreach (preg_split('/[\s,]+/', strtolower(trim((string) $text)), -1, PREG_SPLIT_NO_EMPTY) as $t) {
            if (!preg_match('/^[a-z][a-z0-9_]*$/', $t)) return [];
            $out[$t] = true;
        }
        return $out;
    }

    /** The fields of the other project a rule searches; "record" for a record-ID lookup. */
    private static function crossFields(array $rule)
    {
        $out = (isset($rule['existsRemoteTargets']) && is_array($rule['existsRemoteTargets'])) ? $rule['existsRemoteTargets'] : [];
        if ((isset($rule['existsIn']) ? $rule['existsIn'] : null) === 'record') $out[] = 'record';
        return array_values(array_unique(array_map('strval', $out)));
    }

    /**
     * The other project's agreement when it covers every field the rule
     * searches and every field it copies ("return", listed apart: a project
     * may let others search a field it does not let them copy), or null (one
     * answer for every reason).
     */
    private function crossGate($pid, array $rule)
    {
        $c = $this->crossConsent($pid, isset($rule['existsPid']) ? (int) $rule['existsPid'] : 0);
        if ($c === null) return null;
        foreach (self::crossFields($rule) as $f) {
            if (!isset($c['targets'][$f])) return null;
        }
        foreach (self::returnSources($rule) as $f) {
            if (!isset($c['returns'][$f])) return null;
        }
        return $c;
    }

    /**
     * The fields of the project searched whose values an exists rule copies
     * ("return"; "record" for the record ID found), on the rule and on each
     * branch. [] for a rule without "return".
     */
    private static function returnSources(array $rule)
    {
        $out = [];
        $nodes = [$rule];
        if (isset($rule['branches']) && is_array($rule['branches'])) {
            foreach ($rule['branches'] as $b) if (is_array($b)) $nodes[] = $b;
        }
        foreach ($nodes as $n) {
            if (!isset($n['existsReturn']) || !is_array($n['existsReturn'])) continue;
            foreach (array_keys($n['existsReturn']) as $s) $out[(string) $s] = true;
        }
        return array_keys($out);
    }

    /** An exists rule (or branch) as one that copies nothing: the same lookup, without "return". */
    private static function withoutReturn(array $rule)
    {
        unset($rule['existsReturn'], $rule['existsReturnFields'], $rule['existsReturnNumbers']);
        return $rule;
    }

    /**
     * The fields of this project an exists rule on $field reads to answer one
     * lookup here: the field itself, its "match" fields, the fields it
     * searches and the fields it copies (not the record ID). The person a
     * lookup runs for must be able to open the form of each, on the page
     * (existsCheck) and when a save copies values (returnsExists). A rule that
     * searches another project reads only $field and its "match" fields here;
     * the rest is checked there (crossCaller).
     */
    private static function existsReadFields(array $rule, $field)
    {
        $locals = (isset($rule['existsLocal']) && is_array($rule['existsLocal'])) ? $rule['existsLocal'] : [];
        if (!empty($rule['existsPid'])) return array_values(array_unique(array_merge([(string) $field], $locals)));
        $targets = (isset($rule['existsTargets']) && is_array($rule['existsTargets'])) ? $rule['existsTargets'] : [];
        $copied = array_values(array_diff(self::returnSources($rule), ['record']));
        return array_values(array_unique(array_merge([(string) $field], $locals, $targets, $copied)));
    }

    /**
     * The rule a save's lookup for $field asks with: the rule itself when the
     * save copies its values, else the rule without "return" (withoutReturn),
     * so no copied field is read and none is logged as handed over in another
     * project (logCrossProbe). A save copies nothing the rule copies when it
     * does not write the mode's values (returnsWrittenOnSave: $meta['returns']),
     * when nobody is signed in, or when the person who saved may not open
     * every form the lookup reads here (existsReadFields). findingsExists and
     * returnsExists both ask through it, so they share one answer (existsLookup).
     */
    private function existsAskedOnSave($pid, array $rule, $field, array $meta)
    {
        if (empty($meta['returns'])) return self::withoutReturn($rule);
        $user = $this->currentUsername();
        if ($user === null || $this->firstUnreadableField($pid, $user, self::existsReadFields($rule, $field)) !== null) {
            return self::withoutReturn($rule);
        }
        return $rule;
    }

    /**
     * The signed-in user's rights in project $pid from the framework's
     * project-scoped read ONLY: ['forms' => form => level, or true for every
     * form (an administrator), 'group' => group id or null, 'groupTold' =>
     * whether the rights say which group], or null when there is no user, no
     * rights row, or the row has expired.
     *
     * Never \REDCap::getUserRights(): it answers for the project of the
     * request whatever project is meant, so a fallback to it would grant this
     * project's rights in the other one.
     */
    private function userRightsIn($pid)
    {
        $pid = (int) $pid;
        if (array_key_exists($pid, $this->rightsIn)) return $this->rightsIn[$pid];
        $out = null;
        try {
            $u = is_callable([$this, 'getUser']) ? $this->getUser() : null;
            if ($u && ScanPageView::isAdministrator($u)) {
                $out = ['forms' => true, 'group' => null, 'groupTold' => true];
            } elseif ($u && is_callable([$u, 'getRights'])) {
                $r = $u->getRights($pid);
                if (is_array($r) && isset($r[$pid]) && is_array($r[$pid])) $r = $r[$pid];
                if (is_array($r) && isset($r['forms']) && is_array($r['forms'])) {
                    $exp = isset($r['expiration']) ? trim((string) $r['expiration']) : '';
                    // REDCap ends access ON the expiration date.
                    if ($exp === '' || $exp > date('Y-m-d')) {
                        $g = (isset($r['group_id']) && $r['group_id'] !== null && $r['group_id'] !== '') ? (int) $r['group_id'] : null;
                        $out = ['forms' => $r['forms'], 'group' => $g, 'groupTold' => array_key_exists('group_id', $r)];
                    }
                }
            }
        } catch (\Throwable $e) {
            // Still no rights - fail closed - but known to be a read that
            // failed, not a row that says so (crossUnread()).
            $out = null;
            $this->crossReadFailed[$pid] = true;
        }
        return $this->rightsIn[$pid] = $out;
    }

    /**
     * The Data Access Group a person's own rights in $pid name: ['told' =>
     * whether they say, 'group' => its id or null], or null when no rights of
     * theirs can be read. $user stands in where the request has no framework
     * user. For this project \REDCap::getUserRights is asked too, as
     * userFormRights does: form rights read there and a group that is not
     * would lift every limit of the group.
     */
    private function groupOfPerson($pid, $user = null)
    {
        $r = $this->userRightsIn($pid);
        if ($r !== null) return ['told' => $r['groupTold'], 'group' => $r['group'] === null ? null : (string) $r['group']];
        $name = $this->currentUsername();
        if ($name === null) $name = $user;
        if ($name === null || $name === '' || $this->isOtherProject($pid)) return null;
        try {
            if (!is_callable(['\REDCap', 'getUserRights'])) return null;
            $row = self::rightsRowOf(\REDCap::getUserRights((string) $name), $name);
        } catch (\Throwable $e) {
            Faults::swallow($e, 'UniversalValidator::groupOfPerson');
            return null;
        }
        if ($row === null) return null;
        $g = (isset($row['group_id']) && is_scalar($row['group_id'])) ? (string) $row['group_id'] : '';
        return ['told' => array_key_exists('group_id', $row), 'group' => $g === '' ? null : $g];
    }

    /** REDCap's \Project for $pid, once per request, or null. */
    private function projectObject($pid)
    {
        $pid = (int) $pid;
        if (!array_key_exists($pid, $this->projectObjects)) {
            $this->projectObjects[$pid] = null;
            try {
                if ($pid > 0 && class_exists('\Project')) $this->projectObjects[$pid] = new \Project($pid);
            } catch (\Throwable $e) {
                $this->noteConfigUnread($pid, 'the project\'s design');
            }
        }
        return $this->projectObjects[$pid];
    }

    /**
     * @var array pid => [what => true]: reads this request that a fact of the
     * project's scan configuration rests on, and that FAILED (review R5-4).
     */
    private $configUnread = [];

    /**
     * Record that a fact of $pid's configuration was built from a read that
     * failed.
     *
     * Every one of these reads degrades instead of throwing: a design that
     * could not be read is "unreadable", Missing Data Codes that could not be
     * read are none, another project's settings that could not be read refuse
     * the lookup as a configuration error. That is right for a form save. For
     * a scan it is not, because those facts are in the fingerprint a work
     * request compares, and one blip on an unchanged project read as a change
     * and ended an hours-long run failed. durableScanContext() hands the list
     * back as `unread`, and ScanService refuses the request as one to retry.
     */
    private function noteConfigUnread($pid, $what)
    {
        $this->configUnread[(int) $pid][(string) $what] = true;
    }

    /** @var array pid => that project's Missing Data Codes, code => true */
    private $missingCodesMemo = [];

    /**
     * The project's Missing Data Codes (Project Setup > Additional
     * customizations) as code => true, read once per request; [] when the
     * project has none or they cannot be read. A field marked with REDCap's
     * "M" button holds the code itself as its value, and REDCap skips its own
     * validation for it, so the checks of php/modes.json "missingCodes":"skip"
     * modes treat such a value as not entered.
     */
    private function missingDataCodes($pid)
    {
        $pid = (int) $pid;
        if (isset($this->missingCodesMemo[$pid])) return $this->missingCodesMemo[$pid];
        $codes = [];
        try {
            $p = $this->projectObject($pid);
            if ($p && isset($p->project) && is_array($p->project) && isset($p->project['missing_data_codes'])) {
                $codes = self::parseMissingDataCodes($p->project['missing_data_codes']);
            }
        } catch (\Throwable $e) {
            $codes = [];
            $this->noteConfigUnread($pid, 'the missing data codes');
        }
        return $this->missingCodesMemo[$pid] = $codes;
    }

    /**
     * REDCap's "CODE, Label" lines as ['CODE' => true, ...]. Lines are split
     * on a newline or the two characters backslash-n, the way REDCap writes
     * choice lists.
     */
    public static function parseMissingDataCodes($raw)
    {
        $out = [];
        if (!is_string($raw) || $raw === '') return $out;
        foreach (preg_split('/\r\n|\r|\n|\\\\n/', $raw) as $line) {
            $parts = explode(',', $line, 2);
            $code = trim($parts[0]);
            if ($code !== '') $out[$code] = true;
        }
        return $out;
    }

    /** Whether $value, trimmed, is one of $codes (from missingDataCodes). */
    private static function isMissingCode($value, array $codes)
    {
        return Logic::isMissingCode($value, $codes);
    }

    /** The event id of a unique event name in ANOTHER project, or null. */
    private function eventIdIn($pid, $name)
    {
        try {
            $p = $this->projectObject($pid);
            if ($p && is_callable([$p, 'getUniqueEventNames'])) {
                $names = $p->getUniqueEventNames();
                foreach (is_array($names) ? $names : [] as $id => $unique) {
                    if ((string) $unique === (string) $name) return $id;
                }
            }
        } catch (\Throwable $e) {
            Faults::swallow($e, 'UniversalValidator::eventIdIn');
        }
        return null;
    }

    /** The unique name of a Data Access Group of ANOTHER project, or null. */
    private function groupNameIn($pid, $groupId)
    {
        try {
            $p = $this->projectObject($pid);
            if ($p && is_callable([$p, 'getUniqueGroupNames'])) {
                $names = $p->getUniqueGroupNames();
                if (is_array($names) && isset($names[$groupId]) && (string) $names[$groupId] !== '') return (string) $names[$groupId];
                // A list that was read and lacks the group is what was read.
                if (is_array($names)) return null;
            }
        } catch (\Throwable $e) {
            Faults::swallow($e, 'UniversalValidator::groupNameIn');
        }
        // No list at all: a read that failed (crossUnread()).
        $this->crossReadFailed[(int) $pid] = true;
        return null;
    }

    /**
     * The first field of the other project, among those the rule searches,
     * that is an Identifier there (the record-ID field standing for "record"),
     * or null. Flags that cannot be read count as one (fail closed).
     */
    private function crossIdentifier($b, array $rule)
    {
        $k = (int) $b . '|' . implode(',', self::crossFields($rule));
        if (!array_key_exists($k, $this->crossIds)) $this->crossIds[$k] = $this->crossIdentifierRead($b, $rule);
        return $this->crossIds[$k];
    }

    /** @var array crossIdentifier() answers, per request */
    private $crossIds = [];

    private function crossIdentifierRead($b, array $rule)
    {
        $ids = $this->projectIdentifierFields($b);
        if ($ids === null) $this->crossReadFailed[(int) $b] = true;
        $touch = [];
        foreach (self::crossFields($rule) as $f) {
            if ($f === 'record') {
                $pk = $this->recordIdFieldOf($b);
                if ($pk === '') return 'record';
                $f = $pk;
            }
            $touch[] = $f;
        }
        if ($ids === null) return $touch ? $touch[0] : 'record';
        return self::firstIdentifier($ids, $touch);
    }

    /**
     * The first field the rule searches or copies ("return") whose form, in
     * the other project, the user may not open; null when they may open them
     * all. A record ID needs no form. Fields the dictionary cannot place count
     * as closed.
     */
    private function crossUnreadable($b, array $rule, $forms)
    {
        $dd = $this->dataDictionary($b);
        if (!is_array($dd) || !$dd) $this->crossReadFailed[(int) $b] = true;
        foreach (array_unique(array_merge(self::crossFields($rule), self::returnSources($rule))) as $f) {
            if ($f === 'record') continue;
            $form = (is_array($dd) && isset($dd[$f]['form_name'])) ? (string) $dd[$f]['form_name'] : '';
            if ($form === '' || !self::mayReadForm($forms, $form)) return $f;
        }
        return null;
    }

    /**
     * Whether a lookup into project $b is over its budget: null when it may go
     * ahead, else 'log' (refused; the first refusal of its window, worth one
     * "throttled" line in that project's log) or 'quiet' (refused; already
     * said). Without the quiet answer a flood of refused lookups would become
     * a flood of log lines in the other project.
     *
     * Three counters per searched project, one per kind of caller, so no kind
     * can spend another's budget (tiers of the rate buckets, RATE_TIERS):
     *   staff   tier 3, exists-system-cross-project-per-minute, plus a window
     *           per signed-in session (exists-system-cross-user-per-minute);
     *   survey  tier 4, THROTTLE_CROSS_SURVEY. Anyone can be a survey caller
     *           and a session is shed by dropping a cookie, so the count that
     *           matters is the shared one, and it is smaller;
     *   audit and scan  tier 5, the same setting as staff. A save or a scan
     *           never spends what live data entry needs, and anonymous traffic
     *           cannot switch the post-save check off.
     * FAILS CLOSED, unlike the survey throttle: a read of another project that
     * cannot be counted is not made, and "could not check" never blocks a save.
     */
    private function crossRateLimited($b, $channel)
    {
        $b = (int) $b;
        $tier = $channel === 'survey' ? 4 : ($channel === 'staff' ? 3 : 5);
        try {
            $now = time();
            if (($channel === 'staff' || $channel === 'survey')
                    && function_exists('session_status') && session_status() === PHP_SESSION_ACTIVE) {
                $key = 'uvalidate_cross_hits_' . $b;
                $hits = (isset($_SESSION[$key]) && is_array($_SESSION[$key])) ? $_SESSION[$key] : [];
                $hits = array_values(array_filter($hits, function ($t) use ($now) {
                    return is_int($t) && ($now - $t) < 60;
                }));
                if (count($hits) >= $this->systemCount('exists-system-cross-user-per-minute', self::CROSS_USER_PER_MINUTE)) {
                    $_SESSION[$key] = $hits;
                    // One line per session and minute: the refusal that opens the run.
                    $said = isset($_SESSION[$key . '_said']) && is_int($_SESSION[$key . '_said']) && ($now - $_SESSION[$key . '_said']) < 60;
                    if (!$said) $_SESSION[$key . '_said'] = $now;
                    return $said ? 'quiet' : 'log';
                }
                $hits[] = $now;
                $_SESSION[$key] = $hits;
            }
            $db = new Scan\ModuleDb($this);
            $bucket = ((int) floor($now / 60)) * self::RATE_TIERS + $tier;
            $db->exec('INSERT INTO ' . Scan\Schema::table('rate_bucket') . '
                (project_id, bucket, hits) VALUES (?, ?, LAST_INSERT_ID(1))
                ON DUPLICATE KEY UPDATE hits = LAST_INSERT_ID(hits + 1)',
                [$b, $bucket]);
            $r = $db->select('SELECT LAST_INSERT_ID()', []);
            if (!isset($r[0][0]) || $r[0][0] === null) throw new \RuntimeException('the counter did not report a value');
            $hits = (int) $r[0][0];
            if ($hits === 1) {
                $db->exec('DELETE FROM ' . Scan\Schema::table('rate_bucket')
                    . ' WHERE project_id = ? AND bucket < ?', [$b, $bucket - 2 * self::RATE_TIERS]);
            }
            $limit = $channel === 'survey' ? self::THROTTLE_CROSS_SURVEY
                   : $this->systemCount('exists-system-cross-project-per-minute', self::CROSS_PROJECT_PER_MINUTE);
            if ($hits <= $limit) return null;
            return $hits === $limit + 1 ? 'log' : 'quiet';
        } catch (\Throwable $e) {
            // A counter that cannot be kept: refused, and said once per request.
            $k = $b . '|' . $tier;
            if (isset($this->crossBudgetFailSaid[$k])) return 'quiet';
            $this->crossBudgetFailSaid[$k] = true;
            return 'log';
        }
    }

    /** @var array "pid|tier" => true once a failed counter has been logged in this request */
    private $crossBudgetFailSaid = [];

    /**
     * One line in the searched project's module log for a lookup into it from
     * another project, answered or refused once that project's agreement
     * could be read (with the server switch off, or the module not enabled
     * there, nothing is written there): the asking project, the channel
     * (staff, survey, audit), the user ("survey" for a respondent, "(no user)"
     * for a save nobody was signed in for, such as an import or a scheduled
     * job), the field searched, the value as a keyed hash under the searched
     * project's key (left out when that project logs no values: "none" or
     * "off"), and the result. When the lookup also read that project's record
     * IDs to make sure a "not found" was real, "extra_read" says so. A
     * cross-project value is never logged raw.
     *
     * A rule that copies values ("return") adds the fields it copies
     * ("returned"), and, when values were handed over, the record of that
     * project they came from ($copiedFrom): as a keyed hash when that project
     * logs no values ("none"), not at all when its log is "off". The values
     * themselves are never logged.
     *
     * "field" lists every field the lookup reads there, the "where" fields
     * included; a "not-found" whose value is saved in entries that all fail
     * "where" ($filtered) adds "filtered".
     */
    private function logCrossProbe($b, $a, $channel, array $rule, $value, $result, $copiedFrom = null, $filtered = false)
    {
        $extra = !empty($this->crossExtraRead[(int) $b]);
        unset($this->crossExtraRead[(int) $b]);
        try {
            $mode = $this->logMode($b);
            $user = $this->currentUsername();
            $entry = [
                'project_id'     => (int) $b,
                'source_project' => (string) (int) $a,
                'channel'        => (string) $channel,
                'user'           => $user !== null ? $user : ($channel === 'survey' ? 'survey' : '(no user)'),
                'field'          => implode(',', self::crossFields($rule)),
                'result'         => (string) $result,
            ];
            if ($extra) $entry['extra_read'] = 'record ids';
            if ($filtered) $entry['filtered'] = 'true';
            $copies = self::returnSources($rule);
            if ($copies) $entry['returned'] = implode(',', $copies);
            if ($copiedFrom !== null && $copiedFrom !== '' && $mode !== 'off') {
                if ($mode === 'none') {
                    $h = $this->hashedIdentifier($b, (string) $copiedFrom);
                    if ($h !== null) $entry['copied_from_hmac'] = $h;
                } else {
                    $entry['copied_from'] = (string) $copiedFrom;
                }
            }
            // A lookup that ignores letter case logs the hash of the value in
            // lower case, so "SP-1" and "sp-1" leave the same hash there.
            $fold = empty($rule['caseSensitive']);
            if ($fold) $entry['case'] = 'ignored';
            $probed = $value !== null ? Logic::lookupTrim($value) : '';
            if ($mode !== 'none' && $mode !== 'off' && $probed !== '') {
                $h = $this->hashedIdentifier($b, $fold ? Logic::foldAscii($probed) : $probed);
                if ($h !== null) $entry['value_hash'] = $h;
            }
            $this->log('uv-exists-probe', $entry);
        } catch (\Throwable $e) {
            Faults::swallow($e, 'UniversalValidator::logCrossProbe');
        }
    }

    /** @var array pid => true while a lookup there has made a read of its record IDs not yet logged */
    private $crossExtraRead = [];

    /** One line in the searched project's module log for a scan's one read of it. */
    private function logCrossIndexRead($b, array $fields, $result)
    {
        try {
            $user = $this->currentUsername();
            $this->log('uv-exists-index-read', [
                'project_id'     => (int) $b,
                'source_project' => (string) (int) $this->crossSource,
                'user'           => $user !== null ? $user : '',
                'field'          => implode(',', $fields),
                'result'         => (string) $result,
            ]);
        } catch (\Throwable $e) {
            Faults::swallow($e, 'UniversalValidator::logCrossIndexRead');
        }
    }

    /** @var int the project whose scan is reading another one (logCrossIndexRead) */
    private $crossSource = 0;

    /**
     * Who may ask the other project, under its agreement $c, for this caller:
     * null when they may, else the reason. $asSurvey: a survey respondent, or
     * a save with no signed-in user.
     *   rights  the user has an unexpired rights row there (or is an
     *           administrator) and may open the form of every field searched.
     *   answer  any signed-in user of this project; the searched fields must not
     *           be Identifiers there.
     *   surveys only under "answer", when the other project also allows survey
     *           answers.
     * On success $confine holds the user's Data Access Group there under
     * "rights" (the lookup stays inside it), and $callerDag their group under
     * "answer" (a "not found" is then kept only when the read shows records of
     * other groups).
     */
    private function crossCaller($b, array $rule, array $c, $asSurvey, &$confine, &$callerDag)
    {
        $confine = null;
        $callerDag = null;
        if ($asSurvey) {
            // consumerRow() grants survey answers only with the answer mode.
            if (empty($c['surveys'])) return 'the other project does not answer survey respondents of this project';
            return $this->crossIdentifier($b, $rule) !== null ? 'a field searched is an Identifier in the other project' : null;
        }
        if ($this->currentUsername() === null) return 'no signed-in user';
        $rights = $this->userRightsIn($b);
        if ($c['mode'] === 'rights') {
            if ($rights === null) return 'you do not have rights in the project this lookup searches';
            if ($this->crossUnreadable($b, $rule, $rights['forms']) !== null) {
                return 'you do not have access to every form this lookup reads in the other project';
            }
            if ($rights['group'] !== null) {
                $confine = $this->groupNameIn($b, $rights['group']);
                if ($confine === null) return 'your Data Access Group in the other project could not be read';
            }
            return null;
        }
        if ($this->crossIdentifier($b, $rule) !== null) return 'a field searched is an Identifier in the other project';
        if ($rights !== null && $rights['group'] !== null) {
            $callerDag = $this->groupNameIn($b, $rights['group']);
            if ($callerDag === null) return 'your Data Access Group in the other project could not be read';
        }
        return null;
    }

    /**
     * One @UVEXISTS lookup in another project, for the live endpoint ($channel
     * staff or survey), the post-save audit (audit) and the scan (scan, from
     * its one read per request). In order: the other project's agreement (one
     * refusal for every reason), who may ask under it, the budget, then the
     * read. Every refusal or failure answers unknown; the record found there
     * is never returned. Each lookup, refused or answered, leaves one line in
     * the other project's module log; the scan logs its one read instead.
     * $opts: findExisting options from the caller (mayFullRead for surveys).
     */
    private function crossLookup($pid, array $rule, $value, array $locals, $channel, array $opts = [])
    {
        $b = isset($rule['existsPid']) ? (int) $rule['existsPid'] : 0;
        $unknown = function ($why) { return ['state' => 'unknown', 'record' => null, 'dag' => null, 'why' => $why]; };
        $scan = $channel === 'scan';
        $c = $this->crossGate($pid, $rule);
        if ($c === null) {
            if (!$scan && $b > 0 && $this->crossProjectOn() && $this->moduleEnabledIn($b)) {
                $this->logCrossProbe($b, $pid, $channel, $rule, $value, 'refused');
            }
            return $unknown('the other project does not answer this lookup');
        }
        $asSurvey = $channel === 'survey' || ($channel === 'audit' && $this->currentUsername() === null);
        $why = $this->crossCaller($b, $rule, $c, $asSurvey, $confine, $callerDag);
        if ($why !== null) {
            if (!$scan) $this->logCrossProbe($b, $pid, $channel, $rule, $value, 'refused');
            return $unknown($why);
        }
        $ruleB = $rule;
        $dag = null;
        if ($confine !== null) {
            // The post-save audit judges the record, not the person who saved
            // it: a lookup confined to the saver's group there would log a
            // value saved in another group as missing, and the same save by
            // someone else as clean. Live, the confinement is the point.
            if ($channel === 'audit') {
                $this->logCrossProbe($b, $pid, $channel, $rule, $value, 'refused');
                return $unknown('your account is in a Data Access Group of the other project, so the check after saving '
                    . 'cannot see values saved in its other groups');
            }
            $ruleB['existsScope'] = 'dag';
            $dag = $confine;
        }
        if ($scan) {
            // The scan's plan already refused a user confined there (scanPlan).
            if ($confine !== null || $callerDag !== null) return $unknown('your account is in a Data Access Group of the other project');
            $this->crossSource = (int) $pid;
            $r = $this->existsIndexLookup($b, $ruleB, $value, $locals, null, null);
        } else {
            $over = $this->crossRateLimited($b, $channel);
            if ($over !== null) {
                if ($over === 'log') $this->logCrossProbe($b, $pid, $channel, $rule, $value, 'throttled');
                return $unknown('too many lookups in the other project in the last minute');
            }
            // The record being edited is a record of this project, not of that one.
            unset($opts['self']);
            $r = $this->findExisting($b, $ruleB, $value, $locals, null, $dag, true,
                ['foreign' => true, 'callerDag' => $callerDag] + $opts);
            $this->logCrossProbe($b, $pid, $channel, $rule, $value, $r['state'],
                isset($r['returned']) ? $r['record'] : null, !empty($r['filtered']));
        }
        $r['record'] = null;
        $r['dag'] = null;
        // Under "answer" the other project agreed to found or not found and
        // nothing more: "saved there, but not where the conditions hold" is a
        // third answer it never gave (EXS-10). Its own log still records it.
        if ($c['mode'] === 'answer') unset($r['filtered']);
        return $r;
    }

    /**
     * What the data table says of one record: 'found', whether it is saved,
     * and 'groups', the ids of its Data Access Group ("__GROUPID__" rows, one
     * per event, the same id as a rule; [] for a record in no group). Null
     * when the table cannot be read. The table matches a record's name by its
     * collation, as REDCap does: "r2" is the saved record R2.
     *
     * @return array|null
     */
    private function savedRecordGroups($pid, $record)
    {
        $pk = $this->recordIdFieldOf($pid);
        if ($pk === '') return null;
        $rows = $this->fieldValues()->rowsOf($pid, ['__GROUPID__', $pk], [(string) $record]);
        if ($rows === null) return null;
        $groups = [];
        foreach ($rows as $r) {
            if ($r[2] === '__GROUPID__' && $r[3] !== '') $groups[$r[3]] = true;
        }
        return ['found' => (bool) $rows, 'groups' => array_map('strval', array_keys($groups))];
    }

    /**
     * \REDCap::getData($params), asked for with exportDataAccessGroups, with
     * the group on each record.
     *
     * Whether REDCap gives the group column to a person who is in a group
     * themselves is not documented. Where no record of the answer has it, the
     * groups are read from the records' "__GROUPID__" rows in the data table
     * (beyondReachNodes does the same). Without them every record looked to be
     * in no group: "scope":"dag" called a value the group holds unused, and
     * an entry of the person's own group was taken for another's.
     *
     * $must: the answer turns on the groups, so false where they cannot be
     * read. Otherwise the records come back without them, and a record whose
     * group is not known is named to nobody. $told is then false: for a read
     * that is kept, or that counts as evidence of which groups it showed.
     *
     * @return array|mixed what getData gave, false when $must and unread
     */
    private function dataWithGroups(array $params, $must = false, &$told = null)
    {
        $told = true;
        $data = \REDCap::getData($params);
        $pid = (int) $params['project_id'];
        if (!is_array($data) || !$data || !$this->callerInGroup($pid)) return $data;
        foreach ($data as $node) {
            if (!is_array($node)) continue;
            foreach (self::rowNodes($node) as $row) {
                if (array_key_exists('redcap_data_access_group', $row)) return $data;
            }
        }
        $groups = $this->groupNamesOf($pid, (isset($params['records']) || count($data) <= self::GROUPS_BY_RECORD) ? array_keys($data) : null);
        foreach ($groups === null ? [] : $groups as $rec => $name) {
            if (!isset($data[$rec]) || !is_array($data[$rec])) continue;
            if ($name === null) $told = false;
            else $data[$rec] = self::nodeInGroup($data[$rec], $name);
        }
        if ($groups === null) $told = false;
        return ($must && !$told) ? false : $data;
    }

    /** Records up to which the groups of a whole-project read are read by record, not in one pass over the project. */
    const GROUPS_BY_RECORD = 500;

    /**
     * Record => unique name of its Data Access Group, from the data table's
     * "__GROUPID__" rows (one per event, the group's id): null for a name
     * that cannot be read, and a record in no group is not listed. Of the
     * records named, or with null of the whole project, in one statement
     * that is read row by row. Null when the table cannot be read.
     *
     * REDCap writes one group into every row of a record. Where the rows
     * disagree (a move that stopped half way), a record of the caller's own
     * group is theirs, on both sides of every comparison: taken from
     * whichever row came last, a value the group holds was called unused.
     */
    private function groupNamesOf($pid, ?array $records = null)
    {
        $p = $this->currentUsername() === null ? null : $this->groupOfPerson($pid);
        $mine = $p === null ? null : $p['group'];
        $ids = [];
        $take = function ($rec, $gid) use (&$ids, $mine) {
            if ($gid !== '' && !($mine !== null && isset($ids[$rec]) && $ids[$rec] === $mine)) $ids[$rec] = $gid;
        };
        if ($records !== null) {
            $rows = $this->fieldValues()->rowsOf($pid, ['__GROUPID__'], $records);
            if ($rows === null) return null;
            foreach ($rows as $r) $take($r[0], $r[3]);
        } elseif (!$this->fieldValues()->eachRow($pid, '__GROUPID__', null, function ($rec, $evt, $v) use ($take) { $take($rec, $v); })) {
            return null;
        }
        // Group names are read for the project of the request; another
        // project's from its own list.
        $other = $this->isOtherProject($pid);
        $names = [];
        foreach ($ids as $rec => $gid) {
            if (!array_key_exists($gid, $names)) $names[$gid] = $other ? $this->groupNameIn($pid, $gid) : ScanPageView::dagNameOf($gid);
            $ids[$rec] = $names[$gid];
        }
        return $ids;
    }

    /** A record node of getData with $group in its first row, where dagOfRecordNode reads it. */
    private static function nodeInGroup(array $node, $group)
    {
        foreach ($node as $k => $row) {
            if ($k === 'repeat_instances' || !is_array($row)) continue;
            $node[$k]['redcap_data_access_group'] = $group;
            return $node;
        }
        foreach ((isset($node['repeat_instances']) && is_array($node['repeat_instances'])) ? $node['repeat_instances'] : [] as $evt => $byInstr) {
            foreach (is_array($byInstr) ? $byInstr : [] as $instr => $byInst) {
                foreach (is_array($byInst) ? $byInst : [] as $inst => $row) {
                    if (!is_array($row)) continue;
                    $node['repeat_instances'][$evt][$instr][$inst]['redcap_data_access_group'] = $group;
                    return $node;
                }
            }
        }
        return $node;
    }

    /** Whether $pid is known to be another project than the one this request is for. */
    private function isOtherProject($pid)
    {
        $current = null;
        try {
            $current = $this->getProjectId();
        } catch (\Throwable $e) {
            Faults::swallow($e, 'UniversalValidator::isOtherProject');
        }
        return $current !== null && $current !== '' && (int) $current !== (int) $pid;
    }

    /**
     * The saved record's DAG: ['found' => bool, 'dag' => ?string], or false
     * when it could not be read. 'found' false is a record not saved yet.
     * The group is told as that of the records it is compared with is
     * (dataWithGroups): told another way for one side only, it would match no
     * record, and a value held in the group would be called unused.
     */
    private function recordDagOf($pid, $record)
    {
        if ($record === null || $record === '') return ['found' => false, 'dag' => null];
        $pk = $this->recordIdFieldOf($pid);
        if ($pk === '') return false;
        try {
            $data = $this->dataWithGroups(['project_id' => $pid, 'return_format' => 'array', 'records' => [(string) $record],
                                           'fields' => [$pk], 'exportDataAccessGroups' => true], true);
            if (!is_array($data)) return false;
            foreach ($data as $rec => $node) {
                if ((string) $rec === (string) $record && is_array($node)) {
                    return ['found' => true, 'dag' => self::dagOfRecordNode($node)];
                }
            }
            return ['found' => false, 'dag' => null];
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * Required mode (@UVREQUIRED): the INVERSE emptiness rule — a BLANK
     * field is the violation (every other mode is inert on blank). The
     * "when" gate above already skipped the rule when the condition is
     * false, so reaching here means the requirement is in force. Nothing
     * identifying is in a blank, so the finding carries an empty value.
     *
     * A field REDCap hides is not required (REQ-1). REDCap hides a field
     * whose branching logic is false, leaves it out of its own required
     * check and erases its value on save, so a blank there is the expected
     * answer. The logic is read in the condition dialect (php/Logic.php),
     * whose references the audit and the scan read with the rule's own
     * (requiredBranchingRefs). Logic the dialect cannot read, or that
     * references a value this context could not resolve, leaves the field
     * unchecked and says so as a rule problem, never as a finding.
     *
     * A field an action tag hides is not required either, as on the page
     * (hiddenByTag, REQ-2). $meta['page'] is the page the save came from,
     * 'form' or 'survey'; the scan and a save of another form pass none.
     *
     * Markup that shows nothing is a blank in a field with the rich text
     * editor (@RICHTEXT): a space typed there is saved as "<p>&nbsp;</p>"
     * (isBlankMarkup, REQUIRED-5).
     */
    private function findingsRequired(array $rule, $type, array $values, array $dupes, $onForm, $project_id, $record, $event_id, array $resolution, array $meta = [])
    {
        $out = ['invalid' => [], 'unconfigurable' => []];
        foreach ($rule['fields'] as $field) {
            if (isset($dupes[$field])) continue;
            if ($onForm !== null && !isset($onForm[$field])) continue;
            $value = isset($values[$field]) ? $values[$field] : null;
            if (is_array($value)) continue; // non-scalar (checkbox map) — not a required target
            if ($value !== null && !Logic::isBlank((string) $value)
                && !(strpos((string) $value, '<') !== false && $this->isRichText($project_id, $field) && self::isBlankMarkup($value))) continue;
            $hidden = $this->hiddenByTag($project_id, $field, isset($meta['page']) ? $meta['page'] : null, $values, $resolution);
            if ($hidden === true) continue;
            $shown = $this->branchingShows($project_id, $field, $values, $resolution);
            if ($shown === false) continue;
            if (is_string($hidden) && !is_string($shown)) $shown = $hidden;
            if (is_string($shown)) {
                $out['unconfigurable'][] = ['fields' => [$field], 'why' => $shown];
                continue;
            }
            $out['invalid'][] = ['field' => $field, 'value' => '', 'algo' => 'required', 'type' => 'required', 'reason' => 'required-blank'];
        }
        return $out;
    }

    /**
     * Whether an action tag hides $field from the person who would fill it
     * (REQ-2). The page skips a required field whose row is hidden; the audit
     * and the scan reported its blank, on every save.
     *
     * @HIDDEN hides the field on every page. @HIDDEN-FORM hides it on a data
     * entry form and @HIDDEN-SURVEY on a survey page, so for those the page
     * the value came from decides: $page is 'form' or 'survey' for the save
     * being audited. With no page (the scan, a save of another form) the
     * field counts as hidden only when no page of its instrument shows it:
     * both tags, or @HIDDEN-FORM on an instrument that is not a survey. A
     * field one of the two pages still shows is reported, because somebody
     * can fill it there. @HIDDEN-APP and @HIDDEN-PDF hide nothing on either
     * page. A tag name inside another tag's value is text (maskValues).
     *
     * A tag inside REDCap's @IF(...) hides the field only when the condition
     * picks it, so the condition is read as branching logic is, with the saved
     * values. Both of its branches used to count, and
     * @IF([role]='2', @HIDDEN, '') took the field out of the audit and the
     * scan for every role (REQUIRED-2).
     *
     * @return bool|string a sentence when the condition cannot be read and the
     *         answer depends on it
     */
    private function hiddenByTag($pid, $field, $page = null, array $values = [], array $resolution = [])
    {
        $tree = $this->hideTagsOf($pid, $field);
        if ($tree === null) return false;
        $sure = [];      // the tags that apply
        $maybe = [];     // those, and the tags of a branch that may apply
        $why = null;
        $this->collectHideTags($pid, $field, $tree, $values, $resolution, true, $sure, $maybe, $why);
        $hidden = $this->tagsHide($pid, $field, $page, $sure);
        return $why === null || $this->tagsHide($pid, $field, $page, $maybe) === $hidden ? $hidden : $why;
    }

    /** Whether the tags in $on ('' for @HIDDEN, '-FORM', '-SURVEY' => true) hide $field on $page. See hiddenByTag(). */
    private function tagsHide($pid, $field, $page, array $on)
    {
        if (isset($on[''])) return true;
        $form = isset($on['-FORM']);
        $survey = isset($on['-SURVEY']);
        if ($page === 'form') return $form;
        if ($page === 'survey') return $survey;
        if ($form && $survey) return true;
        if (!$form) return false;
        $dd = $this->dataDictionary($pid);
        $instrument = isset($dd[$field]['form_name']) ? (string) $dd[$field]['form_name'] : '';
        return $this->instrumentIsSurvey($pid, $instrument) === false;
    }

    /**
     * The tags of $field's annotation that can hide it, or null when it has
     * none: ['tags' => ['' | '-FORM' | '-SURVEY' => true], 'ifs' => a list of
     * ['logic' => the condition as redcapLogic() gives it, 'yes' => tree,
     * 'no' => tree]]. Read once per project and field.
     */
    private function hideTagsOf($pid, $field)
    {
        $pid = (int) $pid;
        $field = (string) $field;
        if (isset($this->hideTagsCache[$pid]) && array_key_exists($field, $this->hideTagsCache[$pid])) {
            return $this->hideTagsCache[$pid][$field];
        }
        $dd = $this->dataDictionary($pid);
        $ann = ($dd && isset($dd[$field]['field_annotation'])) ? (string) $dd[$field]['field_annotation'] : '';
        $out = stripos($ann, '@HIDDEN') === false ? null : self::hideTagTree($ann);
        // Only a dictionary that was read is an answer worth keeping.
        if ($dd) $this->hideTagsCache[$pid][$field] = $out;
        return $out;
    }

    /** hideTagsOf() for one text: an annotation, or a branch of an @IF in it. */
    private static function hideTagTree($text)
    {
        $parts = AnnotationRules::ifParts($text);
        $out = ['tags' => [], 'ifs' => []];
        preg_match_all('/@HIDDEN(-FORM|-SURVEY)?(?![\w-])/i', AnnotationRules::maskValues($parts['rest']), $m);
        foreach ($m[1] as $suffix) $out['tags'][strtoupper((string) $suffix)] = true;
        foreach ($parts['ifs'] as $if) {
            if (stripos($if[1] . ' ' . $if[2], '@HIDDEN') === false) continue;
            $out['ifs'][] = ['logic' => self::redcapLogic($if[0]), 'yes' => self::hideTagTree($if[1]), 'no' => self::hideTagTree($if[2])];
        }
        return $out;
    }

    /** Add the tags of $tree to $maybe, and those that apply for certain to $sure. $why says why an @IF could not be read. */
    private function collectHideTags($pid, $field, array $tree, array $values, array $resolution, $certain, array &$sure, array &$maybe, &$why)
    {
        $maybe += $tree['tags'];
        if ($certain) $sure += $tree['tags'];
        foreach ($tree['ifs'] as $if) {
            $holds = $this->redcapLogicHolds($pid, $if['logic'], 'the @IF condition of [' . $field . ']', $values, $resolution);
            if (is_string($holds)) {
                // a tag of both branches applies whatever the condition says
                if ($why === null) $why = $holds;
                $yes = $no = [];
                $this->collectHideTags($pid, $field, $if['yes'], $values, $resolution, $certain, $yes, $maybe, $why);
                $this->collectHideTags($pid, $field, $if['no'], $values, $resolution, $certain, $no, $maybe, $why);
                $sure += array_intersect_key($yes, $no);
                continue;
            }
            $this->collectHideTags($pid, $field, $if[$holds ? 'yes' : 'no'], $values, $resolution, $certain, $sure, $maybe, $why);
        }
    }

    /** The conditions of every @IF in a hideTagsOf() tree, as redcapLogic() gives them. */
    private static function hideTagLogic(array $tree)
    {
        $out = [];
        foreach ($tree['ifs'] as $if) {
            $out[] = $if['logic'];
            foreach (array_merge(self::hideTagLogic($if['yes']), self::hideTagLogic($if['no'])) as $more) $out[] = $more;
        }
        return $out;
    }

    /** Whether $field has REDCap's rich text editor (@RICHTEXT). */
    private function isRichText($pid, $field)
    {
        $dd = $this->dataDictionary($pid);
        $ann = ($dd && isset($dd[$field]['field_annotation'])) ? (string) $dd[$field]['field_annotation'] : '';
        return stripos($ann, '@RICHTEXT') !== false && preg_match('/@RICHTEXT(?![\w-])/i', AnnotationRules::maskValues($ann)) === 1;
    }

    /**
     * Whether markup shows nothing: no text, no picture, film, sound, frame,
     * table or rule. Twin of QRID_isBlankMarkup (js/engine.js).
     */
    private static function isBlankMarkup($html)
    {
        $html = (string) $html;
        if (preg_match('/<(img|video|audio|iframe|object|embed|svg|table|hr|input)\b/i', $html)) return false;
        $text = preg_replace(['/<!--[\s\S]*?-->/', '/<\/?[a-z][^>]*>/i'], '', $html);
        if ($text === null) return false;
        return Logic::isBlank((string) preg_replace('/&(nbsp|ensp|emsp|thinsp|zwnj|zwj|shy|#160|#xa0|#8203|#x200b|#65279|#xfeff);/i', ' ', $text));
    }

    /**
     * Whether $instrument is enabled as a survey: true, false, or null when
     * the project's design could not be read.
     */
    private function instrumentIsSurvey($pid, $instrument)
    {
        $proj = $this->projectObject($pid);
        if ($proj === null || !isset($proj->forms) || !is_array($proj->forms) || !isset($proj->forms[$instrument])) return null;
        return !empty($proj->forms[$instrument]['survey_id']);
    }

    /**
     * Whether REDCap's branching logic shows $field in this context: true
     * (no logic, or the logic holds), false (the logic is false), or a
     * sentence saying why it cannot be told. See findingsRequired().
     *
     * REDCap evaluates branching logic itself, and its reading differs from
     * the condition dialect in two places (REQ-4): it compares text with the
     * letter case as typed, and it gives an ordered comparison an answer when
     * one side is blank ("[age] < 18" with no age shows the field), where the
     * dialect has none. So the logic is read each way the two can differ:
     * case-sensitive and not, a blank ordered comparison counted true and
     * counted false. When every reading agrees that is the answer. When they
     * differ the module cannot tell what REDCap shows, and says so: the
     * requirement is not checked here, never reported and never passed.
     */
    private function branchingShows($project_id, $field, array $values, array $resolution)
    {
        $b = $this->branchingOf($project_id, $field);
        return $b === null ? true : $this->redcapLogicHolds($project_id, $b, 'the branching logic of [' . $field . ']', $values, $resolution);
    }

    /**
     * branchingShows() for any condition REDCap evaluates itself: $b as
     * redcapLogic() gives it, $name what the sentence calls it. The @IF
     * condition of an action tag is read here too (hiddenByTag).
     */
    private function redcapLogicHolds($project_id, array $b, $name, array $values, array $resolution)
    {
        if (!is_array($b['ast'])) {
            return $name . ' ' . $b['error']
                 . ' The module cannot tell whether REDCap shows the field, so the requirement is not checked here.';
        }
        foreach (Logic::referencedFields($b['ast']) as $ref) {
            $state = isset($resolution[$ref[0]]) ? $resolution[$ref[0]] : 'ok';
            if ($state !== 'ok') return $name . ' ' . self::resolutionProblem($state, $ref[0]);
        }
        $numbers = $this->conditionNumbers($project_id);
        $first = null;
        foreach (self::BRANCHING_READINGS as $reading) {
            $shown = Logic::evaluate($b['ast'], $values, $reading[0], $reading[1], $numbers);
            if ($first === null) { $first = $shown; continue; }
            if ($shown !== $first) {
                return $name . ' (' . $b['text'] . ') compares a blank value by order, or text that '
                     . 'differs only by letter case, and REDCap may read that differently from the module. The module cannot '
                     . 'tell whether REDCap shows the field, so the requirement is not checked here.';
            }
        }
        return $first;
    }

    /**
     * The readings branchingShows() compares, as [blank mode, case-sensitive]:
     * every way REDCap's own evaluation of branching logic can differ from
     * the condition dialect.
     */
    const BRANCHING_READINGS = [
        [Logic::BLANK_INERT, true], [Logic::BLANK_INERT, false],
        [Logic::BLANK_PASSES, true], [Logic::BLANK_PASSES, false],
    ];

    /**
     * The branching logic of $field parsed in the condition dialect, or null
     * when the field has none: ['text' => the logic, 'ast' => the parsed
     * condition], or 'ast' false and 'error' when the dialect cannot read it.
     * Read once per project and field.
     */
    private function branchingOf($pid, $field)
    {
        $pid = (int) $pid;
        $field = (string) $field;
        if (isset($this->branchingCache[$pid]) && array_key_exists($field, $this->branchingCache[$pid])) {
            return $this->branchingCache[$pid][$field];
        }
        $dd = $this->dataDictionary($pid);
        $text = ($dd && isset($dd[$field]['branching_logic'])) ? trim((string) $dd[$field]['branching_logic']) : '';
        $out = $text === '' ? null : self::redcapLogic($text);
        // Only a dictionary that was read is an answer worth keeping.
        if ($dd) $this->branchingCache[$pid][$field] = $out;
        return $out;
    }

    /** A condition REDCap evaluates itself, parsed in the condition dialect; the shape branchingOf() gives. */
    private static function redcapLogic($text)
    {
        $p = Logic::parse($text);
        return empty($p['ok'])
            ? ['text' => $text, 'ast' => false, 'error' => isset($p['error']) ? (string) $p['error'] : 'cannot be read.']
            : ['text' => $text, 'ast' => $p['ast']];
    }

    /**
     * The fields the branching logic of a @UVREQUIRED rule's fields reads,
     * for the audit's and the scan's read sets, and of both fields of a
     * @UVCONFIRM pair, whose "missing" judges a blank second entry as
     * @UVREQUIRED judges a blank (findingsConfirm). Other modes judge a
     * value, and a hidden field has none once REDCap erased it. The @IF
     * conditions that decide whether a tag hides a required field are read
     * with them (hiddenByTag).
     *
     * @return string[]
     */
    private function requiredBranchingRefs($pid, array $r)
    {
        $mode = ModeRegistry::modeOfType(isset($r['type']) ? $r['type'] : '');
        if (!empty($r['configError']) || ($mode !== 'required' && $mode !== 'confirm')) return [];
        $fields = (isset($r['fields']) && is_array($r['fields'])) ? $r['fields'] : [];
        if ($mode === 'confirm' && ($of = self::confirmOfOf($r)) !== null) $fields[] = $of;
        $out = [];
        foreach ($fields as $f) {
            $logic = [$this->branchingOf($pid, $f)];
            $tree = $mode === 'required' ? $this->hideTagsOf($pid, $f) : null;
            if ($tree !== null) $logic = array_merge($logic, self::hideTagLogic($tree));
            foreach ($logic as $b) {
                if ($b === null || !is_array($b['ast'])) continue;
                foreach (Logic::referencedFields($b['ast']) as $ref) $out[(string) $ref[0]] = true;
            }
        }
        return array_keys($out);
    }

    /**
     * The fields the branching logic of a rule's reason fields reads
     * (justifyBy, @UVJUSTIFY), for the audit's and the scan's read sets: a
     * reason REDCap hides gives none (markJustified, JUS-3).
     *
     * @return string[]
     */
    private function justifyBranchingRefs($pid, array $r)
    {
        if (!empty($r['configError'])) return [];
        $out = [];
        foreach (ModeRegistry::justifyFields($r) as $f) {
            $b = $this->branchingOf($pid, $f);
            if ($b === null || !is_array($b['ast'])) continue;
            foreach (Logic::referencedFields($b['ast']) as $ref) $out[(string) $ref[0]] = true;
        }
        return array_keys($out);
    }

    /**
     * Choices mode (@UVCHOICES): a saved value that is a currently-hidden
     * choice is the violation. The "when" gate above already skipped the
     * rule while its condition is false, so reaching here means the filter
     * is in force. A value outside the field's own choice list (e.g. a
     * missing-data code like -99) is out of the filter's scope — never
     * flagged. Checkbox values arrive as code=>0/1 maps (keepArrays); this
     * is the one mode that must judge them.
     */
    private function findingsChoices(array $rule, $type, array $values, array $dupes, $onForm, $project_id, $record, $event_id, array $resolution, array $meta = [])
    {
        $out = ['invalid' => [], 'unconfigurable' => []];
        $sets = $this->choicesSets($rule);
        if ($sets === null) {
            $out['unconfigurable'][] = ['fields' => $rule['fields'],
                'why' => 'the choices rule carries neither a "show" nor a "hide" list — rule skipped'];
            return $out;
        }
        if ($sets['show'] && !$sets['allSet']) {
            // A "show" whitelist is only meaningful against the full
            // list — without it the complement cannot be computed.
            $out['unconfigurable'][] = ['fields' => $rule['fields'],
                'why' => 'a "show" list needs the field\'s full choice list — rule skipped'];
            return $out;
        }
        $all = $sets['allSet'];
        $hiddenSet = $sets['hiddenSet'];
        foreach ($rule['fields'] as $field) {
            if (isset($dupes[$field])) continue;
            if ($onForm !== null && !isset($onForm[$field])) continue;
            $value = isset($values[$field]) ? $values[$field] : null;
            if (is_array($value)) {
                foreach ($value as $code => $checked) {
                    if ((string) $checked !== '1') continue;
                    $c = (string) $code;
                    if ($all && !isset($all[$c])) continue; // outside the choice list — out of scope
                    // A box that is a Missing Data Code marks the field, as the
                    // code of a dropdown or radio field does, and is no answer
                    // to judge (CHOICES-8). Twin: staleCodes() in js/engine.js.
                    if (!empty($meta['missingCodes']) && self::isMissingCode($c, $meta['missingCodes'])) continue;
                    if (isset($hiddenSet[$c])) {
                        // locus: WHICH hidden code. A checkbox can have
                        // several ticked at once, and every one of them is
                        // a separate problem at the same field - so without
                        // this they were the same finding twice, the unique
                        // key refused the second, and the batch that
                        // carried them both was rolled back entire.
                        $out['invalid'][] = ['field' => $field, 'value' => $c, 'algo' => 'choices',
                                             'type' => 'choices', 'reason' => 'hidden-choice',
                                             'locus' => $c];
                    }
                }
                continue;
            }
            if ($value === null || trim((string) $value) === '') continue;
            $v = trim((string) $value);
            if ($all && !isset($all[$v])) continue; // outside the choice list — out of scope
            if (isset($hiddenSet[$v])) {
                $out['invalid'][] = ['field' => $field, 'value' => $value, 'algo' => 'choices',
                                     'type' => 'choices', 'reason' => 'hidden-choice'];
            }
        }
        return $out;
    }

    /** @var array the code sets of each choices rule or branch seen this request (CHO-8) */
    private $choicesMemo = [];

    /**
     * The full and hidden code sets of a choices rule or branch, as
     * code => true, or null when it carries neither list. The scan judged
     * every record context by building them again: 218 us each on a
     * 2,000-code field (CHO-8). They depend only on the lists, so they are
     * kept for the request. The scan hands every context the same arrays,
     * which === matches without reading them; a list built again still
     * matches by content.
     *
     * @return array|null ['show' => bool, 'allSet' => array, 'hiddenSet' => array, ...]
     */
    private function choicesSets(array $rule)
    {
        $allRaw = (isset($rule['choicesAll']) && is_array($rule['choicesAll'])) ? $rule['choicesAll'] : [];
        $show = isset($rule['choicesShow']) && is_array($rule['choicesShow']);
        if ($show) $listRaw = $rule['choicesShow'];
        elseif (isset($rule['choicesHide']) && is_array($rule['choicesHide'])) $listRaw = $rule['choicesHide'];
        else return null;
        $key = ($show ? 's' : 'h') . count($allRaw) . ':' . count($listRaw);
        if (isset($this->choicesMemo[$key])) {
            foreach ($this->choicesMemo[$key] as $m) {
                if ($m['all'] === $allRaw && $m['list'] === $listRaw) return $m;
            }
        }
        $all = array_map('strval', $allRaw);
        $hidden = $show ? array_diff($all, array_map('strval', $listRaw)) : array_map('strval', $listRaw);
        $m = ['all' => $allRaw, 'list' => $listRaw, 'show' => $show,
              'allSet' => $all ? array_fill_keys($all, true) : [],
              'hiddenSet' => array_fill_keys(array_values($hidden), true)];
        // A few entries per shape: the branches of one rule alternate.
        if (!isset($this->choicesMemo[$key]) || count($this->choicesMemo[$key]) < 16) $this->choicesMemo[$key][] = $m;
        return $m;
    }

    /**
     * Constraint mode (@UVASSERT): the field is invalid whenever its
     * "assert" condition is false against this context's values. An empty
     * field is inert (emptiness is @UVREQUIRED's concern, not a
     * constraint's). No check character / pattern — just the test. The
     * condition is re-parsed here (config-validated, cheap) and evaluated
     * against the full value map, so no fold is needed server-side.
     */
    private function findingsConstraint(array $rule, $type, array $values, array $dupes, $onForm, $project_id, $record, $event_id, array $resolution, array $meta = [])
    {
        $out = ['invalid' => [], 'unconfigurable' => []];
        $a = Logic::parse(isset($rule['assert']) ? (string) $rule['assert'] : '', ModeRegistry::condOptions('assert', ['arith' => true]));
        if (empty($a['ok'])) {
            $out['unconfigurable'][] = ['fields' => $rule['fields'], 'why' => 'the "assert" condition cannot be evaluated — field skipped'];
            return $out;
        }
        // A reference the context could not actually RESOLVE (off-event, on
        // a different repeating instrument, or a failed read) must not be
        // evaluated: Logic::operandValue would render it '' and the assert
        // would "fail" against a value we never read, logging a violation
        // for correct data on every save and every scan (H-01/H-04/M-01).
        // Surface it instead — the module's rule is that nothing fails
        // silently (M-05).
        foreach (Logic::referencedFields($a['ast']) as $ref) {
            $state = isset($resolution[$ref[0]]) ? $resolution[$ref[0]] : 'ok';
            if ($state !== 'ok') {
                $out['unconfigurable'][] = ['fields' => $rule['fields'],
                    'why' => 'the "assert" condition ' . self::resolutionProblem($state, $ref[0])];
                return $out;
            }
        }
        $numbers = $this->conditionNumbers($project_id);
        $codes = $this->missingDataCodes($project_id);
        $held = null;
        foreach ($rule['fields'] as $field) {
            if (isset($dupes[$field])) continue;
            if ($onForm !== null && !isset($onForm[$field])) continue;
            $value = isset($values[$field]) ? $values[$field] : null;
            // Inert when blank. Whitespace-only counts as blank on BOTH
            // sides now: the client already trims with this charlist before
            // deciding inertness, and the two evaluators trim with it before
            // comparing, so anything else made the browser silent while the
            // server logged a violation (M-04).
            if ($value === null || is_array($value)) continue;
            if (trim((string) $value, " \t\r\n") === '') continue;
            // The test reads the same values for every field: worked out once per rule.
            if ($held === null) {
                $limited = false;
                $held = Logic::evaluate($a['ast'], $values, Logic::BLANK_PASSES, self::testTextMode($rule), $numbers, $codes,
                    false, $this->evaluationCharge($project_id), $limited);
                if ($limited) {
                    // never a silent pass: the rule could not be checked
                    $out['unconfigurable'][] = ['fields' => $rule['fields'], 'why' => self::arithLimitWhy('assert') . ' — field skipped'];
                    return $out;
                }
            }
            if (!$held) {
                $out['invalid'][] = ['field' => $field, 'value' => $value, 'algo' => 'constraint', 'type' => 'constraint', 'reason' => 'assert:' . ($rule['_temporalAssertLabel'] ?? $rule['assert'])];
            }
        }
        return $out;
    }

    /**
     * Window mode (@UVWINDOW): each saved date must fall inside its window
     * around the "from" date, and with "notFuture" not after today. Saved
     * dates are always Y-M-D, whatever the field displays. The verdict is
     * TemporalLogic::windowVerdict, the twin of the browser's.
     *
     * A blank value, and a blank "from" date, check nothing: the visit that
     * anchors the window has not happened yet. A "from" date this context
     * could not resolve is reported, never read as blank, for the same reason
     * the assert above is (M-01). A saved value that does not read as a date
     * at all is reported too: REDCap validates dates on entry, so one that
     * fails here came in through a path that skipped that check.
     */
    private function findingsWindow(array $rule, $type, array $values, array $dupes, $onForm, $project_id, $record, $event_id, array $resolution, array $meta = [])
    {
        $out = ['invalid' => [], 'unconfigurable' => []];
        $anchor = null;
        // "today", "now" or a written date (windowAnchor) instead of a field.
        $kw = isset($rule['windowAnchor']) && is_string($rule['windowAnchor']) ? $rule['windowAnchor'] : null;
        $clockAnchor = $kw === 'today' || $kw === 'now';
        if ($kw !== null && !$clockAnchor) $anchor = $kw;
        // A "from" date that cannot be read: the window part is not checked
        // ($fromWhy says why), and notFuture and notPast, which do not need it,
        // still are.
        $fromWhy = null;
        if (isset($rule['windowFrom']) && is_string($rule['windowFrom']) && $rule['windowFrom'] !== '') {
            if (array_key_exists('windowFromValue', $rule)) {
                // Compiled on the extended (event/instance) path, which resolved it.
                $anchor = $rule['windowFromValue'];
                if (!is_string($anchor)) {
                    $fromWhy = 'the "from" date ' . $rule['windowFrom'] . ' could not be resolved';
                    if (isset($rule['windowFromValueWhy']) && is_string($rule['windowFromValueWhy'])) {
                        $fromWhy .= ' (' . rtrim($rule['windowFromValueWhy'], '.') . ')';
                    }
                }
            } else {
                $op = ModeRegistry::operandRef($rule['windowFrom']);
                $state = $op === null ? null : (isset($resolution[$op[1]]) ? $resolution[$op[1]] : 'ok');
                if ($op === null) {
                    $fromWhy = 'the "from" date cannot be evaluated';
                } elseif ($state !== 'ok') {
                    $fromWhy = 'the "from" date ' . self::resolutionProblem($state, $op[1]);
                } else {
                    $v = isset($values[$op[1]]) ? $values[$op[1]] : '';
                    $anchor = is_array($v) ? '' : (string) $v;
                }
            }
            if ($fromWhy !== null) {
                if (empty($rule['windowNotFuture']) && empty($rule['windowNotPast'])) {
                    $out['unconfigurable'][] = ['fields' => $rule['fields'], 'why' => $fromWhy . ' — field skipped'];
                    return $out;
                }
                $anchor = false;
            }
            // A "from" date marked with a Missing Data Code was not entered:
            // there is nothing to count from, as with a blank one.
            if (is_string($anchor) && self::isMissingCode($anchor, $this->missingDataCodes($project_id))) $anchor = '';
        }
        $spec = [
            'lo' => isset($rule['windowLo']) ? $rule['windowLo'] : null,
            'hi' => isset($rule['windowHi']) ? $rule['windowHi'] : null,
            'unit' => isset($rule['windowUnit']) ? $rule['windowUnit'] : 'days',
            'period' => isset($rule['windowPeriod']) ? $rule['windowPeriod'] : null,
            'offLo' => isset($rule['windowOffLo']) ? $rule['windowOffLo'] : 0,
            'offHi' => isset($rule['windowOffHi']) ? $rule['windowOffHi'] : 0,
            'weekStart' => isset($rule['windowWeekStart']) ? $rule['windowWeekStart'] : 'monday',
            'notFuture' => !empty($rule['windowNotFuture']),
            'notPast' => !empty($rule['windowNotPast']),
            'type' => isset($rule['dateType']) ? $rule['dateType'] : null,
            'fromType' => $kw !== null ? TemporalLogic::keywordAnchorType($kw) : (isset($rule['fromType']) ? $rule['fromType'] : null),
        ];
        // The parts judged against "today": a window or period counted from
        // today or now, and notPast. Each saved value is judged against the day
        // it was saved (valueSavedAt), so re-saving another field never turns an
        // old date into a finding. notFuture moves to that day too; where the
        // day is not known it is judged against a day no earlier than the one
        // the value was saved on: today, or in a durable run the day the run
        // froze, for a record that has not changed since the run was planned.
        // That can only miss a date that was in the future then, never invent
        // one. A date after the frozen day that today passes, on a record not
        // known to be unchanged, may have been saved after that day, so it is
        // not checked (review rvc2-1).
        $todayRelative = $clockAnchor || $spec['notPast'];
        $asked = $todayRelative || $spec['notFuture'];
        // The extended path marks a "from" that resolved to the field itself, in
        // this same entry ([baseline_arm_1][visit_date] saved on the baseline
        // visit): no window applies there.
        $self = isset($rule['windowFromValueSelf']) ? $rule['windowFromValueSelf'] : null;
        foreach ($rule['fields'] as $field) {
            if (isset($dupes[$field])) continue;
            if ($onForm !== null && !isset($onForm[$field])) continue;
            $value = isset($values[$field]) ? $values[$field] : null;
            if ($value === null || is_array($value)) continue;
            $vspec = $spec;
            $clock = null;
            $asOf = null;
            if ($asked && trim((string) $value, " \t\r\n") !== '') {
                $server = $this->serverClock($project_id);
                if (self::windowDayFree($spec, $clockAnchor, (string) $value, $server)) {
                    // No day it could have been saved on changes the verdict: no log read.
                    $st = ['at' => null, 'why' => null];
                    $clock = $server;
                } else {
                    $st = $this->valueSavedAt($project_id, $record, $event_id, isset($meta['instance']) ? $meta['instance'] : 1,
                        $field, (string) $value);
                }
                if ($st['at'] !== null) {
                    $asOf = $st['at'];
                    // with the fold of an hour shown twice, when the save lies in one (WIN-4)
                    $clock = ['today' => substr($asOf, 0, 10), 'now' => $asOf] + array_diff_key($st, ['at' => 1, 'why' => 1]);
                } elseif ($st['why'] !== null) {
                    // THE ONE PART JUDGED AGAINST TODAY, and in a durable run
                    // the today it froze (W10BF-3): a run that read this value
                    // either side of midnight gave two answers in one report.
                    // windowDayFree() above keeps the request's clock: its
                    // answer is the same against any day up to it, and a
                    // value saved after the run's frozen day is still one.
                    //
                    // THE FROZEN DAY ONLY WHERE THE VALUE WAS THERE BY THEN
                    // (review rvc2-1). A value saved after planning and read
                    // later by the worker or catch-up - a pause across
                    // midnight - with a log that could not show its day was
                    // judged against the frozen day, and a date of the day it
                    // was saved became "Date in the future". Judged against
                    // the frozen day it is the future where the request's
                    // clock is not: on a record not known to be unchanged
                    // since planning ($judgedSettled), that part is not
                    // checked, and says why as the parts below do.
                    $notChecked = $todayRelative;
                    if ($spec['notFuture']) {
                        $clock = $this->judgedClock !== null ? $this->judgedClock : $server;
                        if ($this->judgedClock !== null && !$this->judgedSettled
                                && self::futureAgainst($spec, (string) $value, $this->judgedClock)
                                && !self::futureAgainst($spec, (string) $value, $server)) {
                            $vspec['notFuture'] = false;
                            $notChecked = true;
                        }
                    }
                    if ($todayRelative) {
                        // Not checked: the parts that need the day it was saved.
                        $vspec['notPast'] = false;
                        if ($clockAnchor) { $vspec['lo'] = null; $vspec['hi'] = null; $vspec['period'] = null; }
                    }
                    if ($notChecked) {
                        $out['unconfigurable'][] = ['fields' => [$field],
                            'why' => 'the day this value was saved is not known (' . $st['why'] . ') — it was not checked against that day'];
                    }
                }
            }
            // A date and time gets the most margin the page could have given
            // (AFTER_SAVE_SLACK_S): its 120 seconds plus up to 600 for a computer
            // clock that is off, which only the page can measure. A time the page
            // accepted is then never flagged after saving.
            if ($clock !== null && $spec['type'] !== 'date') $clock = TemporalLogic::clockSlack($clock, TemporalLogic::AFTER_SAVE_SLACK_S);
            $vanchor = $self === $field ? '' : $anchor;
            $vanchorHi = $vanchor;
            if ($clockAnchor) {
                // "now" is a span, pastNow to futureNow, except for a period: whole
                // calendar days, so it takes the plain now, as the page does.
                $spread = $kw === 'now' && $vspec['period'] === null;
                $vanchor = $clock === null ? false : ($kw === 'today' ? $clock['today']
                    : ($spread && isset($clock['pastNow']) ? $clock['pastNow'] : $clock['now']));
                $vanchorHi = $clock === null ? false : ($kw === 'today' ? $clock['today']
                    : ($spread && isset($clock['futureNow']) ? $clock['futureNow'] : $clock['now']));
                if ($vspec['lo'] === null && $vspec['hi'] === null && $vspec['period'] === null) { $vanchor = null; $vanchorHi = null; }
            }
            $r = TemporalLogic::windowVerdictSpread($vspec, (string) $value, 'ymd', $vanchor, $vanchorHi, 'ymd', $clock);
            if ($r['verdict'] === 'unknown') {
                $readable = TemporalValue::parse(trim((string) $value, " \t\r\n"), $spec['type'], 'ymd')['state'] === 'ok';
                // The parts judged against the clock alone, which passed. $vspec:
                // a part not checked (rvc2-1) did not pass.
                $held = $clock === null ? '' : ($vspec['notFuture'] && $vspec['notPast'] ? ' (the date is neither in the future nor in the past)'
                    : ($vspec['notFuture'] ? ' (the date is not in the future)' : ($vspec['notPast'] ? ' (the date is not in the past)' : '')));
                if ($fromWhy !== null && $readable) {
                    $why = $fromWhy . ' — the window was not checked' . $held;
                } elseif ($fromWhy !== null) {
                    $why = $fromWhy . ', and the saved date is not a date this rule can read — field skipped';
                } elseif ($held !== '' && $readable) {
                    // The value was read and passed the clock parts: only the window part is unknown.
                    $why = 'the "from" date is not a date this rule can read — the window was not checked' . $held;
                } else {
                    $why = 'the saved date or its "from" date is not a date this rule can read — field skipped';
                }
                $out['unconfigurable'][] = ['fields' => [$field], 'why' => $why];
                continue;
            }
            if ($r['verdict'] === 'ok' || $r['verdict'] === 'inert') continue;
            $finding = ['field' => $field, 'value' => $value, 'algo' => 'window', 'type' => 'window', 'reason' => $r['verdict']];
            // The day the verdict was judged against, for the scan's detail line,
            // on a verdict that rests on it: not a window counted from a field.
            $dayBound = $r['verdict'] === 'future' || $r['verdict'] === 'past' || $clockAnchor;
            if ($asOf !== null && $dayBound) $finding['asOf'] = substr($asOf, 0, $spec['type'] === 'date' ? 10 : 16);
            $out['invalid'][] = $finding;
        }
        return $out;
    }

    /**
     * When $value was saved, for a @UVWINDOW part judged against that day:
     * ['at' => 'Y-m-d H:i:s' in the rule's time zone, or null, 'why' => why not].
     * REDCap's log is the only source, for the post-save audit too: REDCap
     * writes a save's log row before it calls redcap_save_record (checked live
     * by WINDOW_LIVE_ACCEPTANCE I3), so a value the save wrote is already
     * there. A value whose newest row shows another value, a field the log
     * never shows, a record with no rows, or a log read only in part, is a gap
     * in the history: the day is not known, and the value is not judged
     * against any day rather than against today. Nothing the browser sends
     * decides it.
     */
    private function valueSavedAt($pid, $record, $eventId, $instance, $field, $value)
    {
        $stamps = $this->valueStamps($pid);
        if ($stamps === null) return ['at' => null, 'why' => 'the project log could not be read'];
        $r = $stamps->savedAt($record, $eventId, $instance, $field, $value);
        if ($r['state'] === 'logged') {
            // A save in an hour a clock showed twice (ValueStamps::toClock,
            // WIN-4): the day is known only when the whole span the save
            // may lie in is on one day.
            $fold = ['foldFuture' => TemporalLogic::clockFold($r, 'foldFuture'), 'foldPast' => TemporalLogic::clockFold($r, 'foldPast')];
            if ($fold['foldFuture'] || $fold['foldPast']) {
                $at = TemporalValue::parse((string) $r['at'], 'datetime_seconds', 'ymd');
                $late = $at['state'] === 'ok' ? TemporalValue::canonical($at['seconds'] + $fold['foldFuture'], 'datetime') : null;
                $early = $at['state'] === 'ok' ? TemporalValue::canonical($at['seconds'] - $fold['foldPast'], 'datetime') : null;
                $day = substr((string) $r['at'], 0, 10);
                if ($late === null || $early === null || substr($late, 0, 10) !== $day || substr($early, 0, 10) !== $day) {
                    return ['at' => null, 'why' => 'the project log gives its time in an hour the clocks showed twice, either side of midnight'];
                }
            }
            return ['at' => $r['at'], 'why' => null] + array_filter($fold);
        }
        $why = ['changed' => 'the project log shows another value for it',
                'unlogged' => 'the project log does not show when it was saved',
                'capped' => 'the project log holds more saves of this record than are read',
                'none' => 'the project log holds nothing for this record',
                'unknown' => 'the project log could not be read'];
        return ['at' => null, 'why' => isset($why[$r['state']]) ? $why[$r['state']] : $why['unknown']];
    }

    /**
     * Whether judging $value against the server's clock gives the verdict it
     * gets against any earlier day it could have been saved on, so the log
     * need not be read: with notFuture, a value after now was in the future
     * then too; with notPast as the only part judged against a day, a value
     * from now on was never in the past. A window counted from today or now
     * always needs the day.
     */
    private static function windowDayFree(array $spec, $clockAnchor, $value, array $clock)
    {
        if (empty($spec['type']) || !isset($clock['today'], $clock['now'])) return false;
        $v = TemporalValue::parse(trim((string) $value, " \t\r\n"), $spec['type'], 'ymd');
        $now = TemporalValue::parse((string) $clock['now'], 'datetime_seconds', 'ymd');
        if ($v['state'] !== 'ok' || $now['state'] !== 'ok') return false;
        $date = $v['type'] === 'date';
        if (!empty($spec['notFuture'])
            && ($date ? strcmp($v['value'], (string) $clock['today']) > 0
                      : $v['seconds'] > $now['seconds'] + TemporalLogic::AFTER_SAVE_SLACK_S + TemporalLogic::clockFold($clock, 'foldFuture'))) {
            return true;
        }
        if (!empty($spec['notPast']) && empty($spec['notFuture']) && !$clockAnchor) {
            return $date ? strcmp($v['value'], (string) $clock['today']) >= 0 : $v['seconds'] >= $now['seconds'];
        }
        return false;
    }

    /**
     * Whether notFuture finds $value in the future against $clock: asked of
     * TemporalLogic itself, with the slack findingsWindow() gives a date and
     * time, so the answer is the one the verdict would give (review rvc2-1).
     */
    private static function futureAgainst(array $spec, $value, array $clock)
    {
        if ($spec['type'] !== 'date') $clock = TemporalLogic::clockSlack($clock, TemporalLogic::AFTER_SAVE_SLACK_S);
        $r = TemporalLogic::windowVerdict(['notFuture' => true, 'type' => $spec['type']], (string) $value, 'ymd',
                                          null, 'ymd', $clock);
        return $r['verdict'] === 'future';
    }

    /** The project's log reader (ValueStamps), once per request; null when the log cannot be resolved. */
    private function valueStamps($pid)
    {
        if ($this->valueStampsOverride !== null) return $this->valueStampsOverride;
        $key = (string) $pid;
        if (!array_key_exists($key, $this->valueStampsMemo)) {
            $server = new \DateTimeZone(date_default_timezone_get());
            $zone = $this->clockZone($pid);
            $this->valueStampsMemo[$key] = ValueStamps::forProject(new Scan\ModuleDb($this), $pid, $server, $zone === null ? $server : $zone);
        }
        return $this->valueStampsMemo[$key];
    }

    /**
     * The records a scan judges next: the log reader then reads their saves
     * in one query, not one per record (ValueStamps::expect, WIN-3). A reader
     * a test set that cannot do so is left as it is.
     */
    private function expectSavedDays($pid, array $recordIds)
    {
        try {
            $stamps = $this->valueStamps($pid);
            if ($stamps instanceof ValueStamps) $stamps->expect($recordIds);
        } catch (\Throwable $e) {
            Faults::swallow($e, 'UniversalValidator::expectSavedDays');
        }
    }

    /**
     * Range mode (@UVRANGE): each saved number must lie inside the "hard"
     * range, and is reported as unusual outside the "soft" one. The verdict is
     * Logic::rangeVerdict, the twin of the browser's. A blank value checks
     * nothing; a value that is not a number is implausible ("not-a-number").
     * Soft findings are logged and scanned like hard ones: "softBlock" only
     * decides whether the browser asks before saving.
     *
     * With a growth "reference" the limits apply to the value's z-score
     * against that reference (GrowthReference), for the sex and the age, or
     * the length or height, the rule reads from other fields. The value is
     * first multiplied by the rule's "measureScale", if any. A measurement at
     * or below 0 is implausible ("not-positive"). When there is no z-score (a
     * blank or unreadable input, a sex code that is neither "male" nor
     * "female", an age or length outside the reference) the rule's
     * "plausible" range, in the reference's unit, judges the value
     * ("plausible-low", "plausible-high"), and the value is listed under
     * 'unevaluated' with the reason. An input this context could not
     * resolve, and a reference that cannot be read, are rule problems. A
     * growth finding carries the reference id, and the z-score when there is
     * one.
     */
    private function findingsRange(array $rule, $type, array $values, array $dupes, $onForm, $project_id, $record, $event_id, array $resolution, array $meta = [])
    {
        $out = ['invalid' => [], 'unconfigurable' => []];
        $spec = ['decimalComma' => !empty($rule['decimalComma'])];
        foreach (['softLo' => 'rangeSoftLo', 'softHi' => 'rangeSoftHi', 'hardLo' => 'rangeHardLo', 'hardHi' => 'rangeHardHi'] as $k => $rk) {
            if (isset($rule[$rk])) $spec[$k] = $rule[$rk];
        }
        $isGrowth = isset($rule['rangeReference']);
        // the z-score is a plain number, whatever the field's decimal mark
        if ($isGrowth) $spec['decimalComma'] = false;
        $growth = null;
        foreach ($rule['fields'] as $field) {
            if (isset($dupes[$field])) continue;
            if ($onForm !== null && !isset($onForm[$field])) continue;
            $value = isset($values[$field]) ? $values[$field] : null;
            if ($value === null || is_array($value)) continue;
            $verdictOf = (string) $value;
            $extra = [];
            if ($isGrowth) {
                $m = GrowthReference::measure((string) $value, !empty($rule['decimalComma']),
                    isset($rule['rangeMeasureScale']) ? $rule['rangeMeasureScale'] : null);
                if ($m['state'] === 'blank') continue;
                $extra = ['reference' => (string) $rule['rangeReference']];
                if ($m['state'] !== 'ok') {
                    $out['invalid'][] = ['field' => $field, 'value' => $value, 'algo' => 'range', 'type' => 'range',
                                         'reason' => $m['state']] + $extra;
                    continue;
                }
                // The inputs are the same for every field of the rule: read once,
                // and only for a value there is to judge.
                if ($growth === null) $growth = $this->growthInputs($rule, $values, $resolution, $project_id);
                if (isset($growth['problem'])) {
                    $out['unconfigurable'][] = ['fields' => [$field], 'why' => $growth['problem']];
                    continue;
                }
                if ($growth['state'] !== 'ok') {
                    // No z-score: the "plausible" range judges, if the rule has one.
                    $p = GrowthReference::plausible($m['y'], isset($rule['rangePlausibleLo']) ? $rule['rangePlausibleLo'] : null,
                        isset($rule['rangePlausibleHi']) ? $rule['rangePlausibleHi'] : null, $m['exact']);
                    if ($p !== null) {
                        $out['invalid'][] = ['field' => $field, 'value' => $value, 'algo' => 'range', 'type' => 'range',
                                             'reason' => $p] + $extra;
                    }
                    $out['unevaluated'][] = ['field' => $field, 'why' => $growth['why']] + $extra;
                    continue;
                }
                // WHO's correction for how the child was measured (yAdd) is
                // added to the measurement before it is scored
                $z = GrowthReference::zScore($growth['entry'], $growth['table'], $growth['sex'], $growth['x'], $m['y'] + $growth['yAdd']);
                if ($z['state'] !== 'ok') {
                    // only "outside": table() refuses rows that do not cover "valid"
                    $out['unconfigurable'][] = ['fields' => [$field],
                        'why' => 'the growth reference "' . $rule['rangeReference'] . '" has no row at this '
                               . ($growth['entry']['axis'] === 'age' ? 'age' : $growth['entry']['axis']) . ' — field skipped'];
                    continue;
                }
                $verdictOf = $z['z'];
                $extra['z'] = $z['z'];
            }
            $r = Logic::rangeVerdict($spec, $verdictOf);
            if ($r['tier'] === 'ok' || $r['tier'] === 'inert') continue;
            $out['invalid'][] = ['field' => $field, 'value' => $value, 'algo' => 'range', 'type' => 'range',
                                 'reason' => $r['reason']] + $extra;
        }
        return $out;
    }

    /**
     * Delta mode (@UVDELTA): each saved number may move from the earlier value
     * its "vs" names by at most "max" (in its unit) and "maxPct" (a percent of
     * the earlier value), in the rule's direction. The verdict is
     * Logic::deltaVerdict, the twin of the browser's; a finding's reason is
     * the way the value moved, "up" or "down".
     *
     * A blank value or a blank earlier value checks nothing: on a first visit
     * or instance there is no earlier one (the extended path resolves an
     * absent row to blank). A "vs" this context could not resolve is
     * reported, never read as blank, as the assert above is (M-01); so is a
     * saved value, or an earlier one, that is not a number this rule can
     * read. A value that can never be compared is a finding with its reason:
     * "not-a-number" in a Text field with no validation (deltaUnvalidated,
     * review DLT-2), "too-long" for a number past Logic::MAX_PLAIN digits
     * (DLT-4). A "vs" that resolved to the field itself in this same entry (the
     * extended path's deltaVsValueSelf: [baseline_arm_1][weight] saved on the
     * baseline visit) has nothing to compare with there.
     *
     * A previous event or instance is the nearest earlier one that holds a
     * value (AddressResolver::resolveNearest, review DLT-1). Where that is
     * further back than the one right before, the extended path says which
     * (deltaVsFound) and the finding names it: vsFound for the log, vsFoundAt
     * for the scan, which keeps 16 characters (php/modes.json findingKeys).
     */
    private function findingsDelta(array $rule, $type, array $values, array $dupes, $onForm, $project_id, $record, $event_id, array $resolution)
    {
        $out = ['invalid' => [], 'unconfigurable' => []];
        $vs = isset($rule['deltaVs']) && is_string($rule['deltaVs']) ? $rule['deltaVs'] : '';
        if (array_key_exists('deltaVsValue', $rule)) {
            // Compiled on the extended (event/instance) path, which resolved it.
            $earlier = $rule['deltaVsValue'];
            if (!is_string($earlier)) {
                $why = 'the "vs" value ' . $vs . ' could not be resolved';
                if (isset($rule['deltaVsValueWhy']) && is_string($rule['deltaVsValueWhy'])) {
                    $why .= ' (' . rtrim($rule['deltaVsValueWhy'], '.') . ')';
                }
                $out['unconfigurable'][] = ['fields' => $rule['fields'], 'why' => $why . ' — field skipped'];
                return $out;
            }
        } else {
            $op = ModeRegistry::operandRef($vs);
            $state = $op === null ? null : (isset($resolution[$op[1]]) ? $resolution[$op[1]] : 'ok');
            if ($op === null) {
                $out['unconfigurable'][] = ['fields' => $rule['fields'], 'why' => 'the "vs" value cannot be evaluated — field skipped'];
                return $out;
            }
            if ($state !== 'ok') {
                $out['unconfigurable'][] = ['fields' => $rule['fields'], 'why' => 'the "vs" value ' . self::resolutionProblem($state, $op[1])];
                return $out;
            }
            $v = isset($values[$op[1]]) ? $values[$op[1]] : '';
            $earlier = is_array($v) ? '' : (string) $v;
        }
        // An earlier value marked with a Missing Data Code was not entered.
        if (self::isMissingCode($earlier, $this->missingDataCodes($project_id))) $earlier = '';
        $self = isset($rule['deltaVsValueSelf']) ? $rule['deltaVsValueSelf'] : null;
        $found = self::deltaFoundKeys(isset($rule['deltaVsFound']) ? $rule['deltaVsFound'] : null);
        // Long numbers pay the record's evaluation budget (Logic::deltaVerdict).
        // The extended audit and the scan start one per record; a save with no
        // event or instance rule has not, and starts it here.
        if ($this->temporalBudget === null) $this->temporalBegin($project_id);
        $budget = $this->temporalBudget;
        $charge = function ($units) use ($budget) { return $budget->take($units); };
        $spec = [
            'max' => isset($rule['deltaMax']) ? $rule['deltaMax'] : null,
            'maxPct' => isset($rule['deltaMaxPct']) ? $rule['deltaMaxPct'] : null,
            'direction' => isset($rule['deltaDirection']) ? $rule['deltaDirection'] : 'both',
            'decimalComma' => !empty($rule['decimalComma']),
            'earlierComma' => !empty($rule['deltaVsComma']),
            'strict' => !empty($rule['deltaUnvalidated']),
        ];
        foreach ($rule['fields'] as $field) {
            if (isset($dupes[$field])) continue;
            if ($onForm !== null && !isset($onForm[$field])) continue;
            $value = isset($values[$field]) ? $values[$field] : null;
            if ($value === null || is_array($value)) continue;
            if ($self === $field) continue;
            $r = Logic::deltaVerdict($spec, (string) $value, $earlier, $charge);
            if ($r['verdict'] === 'ok' || $r['verdict'] === 'inert') continue;
            if ($r['verdict'] === 'invalid') {
                // The value itself can never be compared (not a number in an unvalidated
                // field, or too long): the data's fault, so a finding, not a rule problem.
                $out['invalid'][] = ['field' => $field, 'value' => $value, 'algo' => 'delta', 'type' => 'delta', 'reason' => $r['reason'],
                    'vs' => $vs];
                continue;
            }
            if ($r['verdict'] === 'unknown') {
                $why = $r['reason'] === 'not-a-number' ? 'the saved value is not a number this rule can read'
                     : ($r['reason'] === 'earlier-not-a-number' ? 'the "vs" value ' . $vs . ' is not a number this rule can read'
                     : ($r['reason'] === 'limit' ? 'the evaluation budget for this record is spent, so the change was not worked out'
                     : 'the value and its "vs" value are too long to compare'));
                $out['unconfigurable'][] = ['fields' => [$field], 'why' => $why . ' — field skipped'];
                continue;
            }
            // vs: what the value was compared with, so two tags on one field
            // (the previous visit, baseline) log findings that can be told apart.
            $out['invalid'][] = ['field' => $field, 'value' => $value, 'algo' => 'delta', 'type' => 'delta', 'reason' => $r['verdict'],
                'vs' => $vs] + $found;
        }
        return $out;
    }

    /**
     * What a @UVDELTA finding says of a value found further back than the
     * event or instance right before ($at: TemporalRules::compile's
     * deltaVsFound, ['event' => name, 'eventId' => id] or ['instance' => n]):
     * vsFound, the event's unique name or "instance n", and vsFoundAt, "event
     * <id>" or "instance n", left out when it would not fit the scan's
     * 16-character column. [] when the value came from the one right before.
     */
    private static function deltaFoundKeys($at)
    {
        if (!is_array($at)) return [];
        if (isset($at['instance']) && is_int($at['instance'])) {
            $text = 'instance ' . $at['instance'];
            $short = $text;
        } elseif (isset($at['event']) && is_string($at['event']) && $at['event'] !== '') {
            $text = $at['event'];
            $short = isset($at['eventId']) && is_string($at['eventId']) ? 'event ' . $at['eventId'] : '';
        } else {
            return [];
        }
        return ['vsFound' => $text] + ($short !== '' && strlen($short) <= 16 ? ['vsFoundAt' => $short] : []);
    }

    /**
     * Write-once mode (@UVWRITEONCE): the saved value must be the value the
     * field is locked to (Logic::writeOnceVerdict), worked out from every save
     * of the field on this record, event and instance in REDCap's log
     * (ValueHistory). The log is the only source, so a value written by the
     * API or an import is judged like one typed on a form, once the audit or
     * the scan reads it. A log that cannot be read in full, a save it does not
     * say plainly, a value it never shows saved, or user roles that cannot be
     * read when a change needs them, is a rule problem ("not checked"), never
     * a pass.
     *
     * THE LOCK IS DECIDED AGAIN AT EVERY SAVE (WON-1). The page locks a field
     * with what was saved when the page was built, so a page opened before
     * the first save (a second tab, a second user) still shows the field open
     * and its save goes over the locked value. redcap_save_record runs after
     * REDCap wrote the data and cannot refuse it, so this audit finds the
     * change at once: the entry names who saved the locked value and who
     * saved over it (locked_by, changed_by; a keyed hash where the log keeps
     * no record id), the person is told on the next page (AFTER_SAVE_TEXT),
     * and the scan reports it from the same log. The module never writes the
     * locked value back: the lock is worked out from the text of REDCap's
     * log, where a Notes value typed to look like another field's line can
     * stand for a first save that was never made (ValueHistory::parseRow),
     * and writing such a value over what a person entered would lose data.
     *
     * A CHANGE IS JUDGED BY THE ROLES ITS MAKER HELD WHEN THE AUDIT FIRST SAW
     * IT (WON-6). The save audit keeps, for each save that departs from the
     * lock under a rule that names roles, whether its maker held one
     * (writeonceRoleNote), and every later audit and scan answers from that
     * entry (writeonceRoleKept). So a correction approved while its maker was
     * a data manager stays approved when they leave the role, and a change
     * made without a role stays a finding when its maker is given one later.
     * A save no audit has judged yet, or a project whose log keeps no
     * entries (log-values "off"), goes by the roles of today, as before.
     */
    private function findingsWriteonce(array $rule, $type, array $values, array $dupes, $onForm, $project_id, $record, $event_id, array $resolution, array $meta = [])
    {
        $out = ['invalid' => [], 'unconfigurable' => []];
        $instance = isset($meta['instance']) ? max(1, (int) $meta['instance']) : 1;
        $codes = isset($meta['missingCodes']) && is_array($meta['missingCodes']) ? $meta['missingCodes'] : $this->missingDataCodes($project_id);
        $isMissing = function ($v) use ($codes) { return self::isMissingCode($v, $codes); };
        $roles = isset($rule['writeonceRoles']) && is_array($rule['writeonceRoles']) ? $rule['writeonceRoles'] : [];
        // the save audit says how its log names records and people; the scan gives no mode and keeps nothing
        $logMode = isset($meta['logMode']) && is_string($meta['logMode']) ? $meta['logMode'] : null;
        $history = null;
        foreach ($rule['fields'] as $field) {
            if (isset($dupes[$field])) continue;
            if ($onForm !== null && !isset($onForm[$field])) continue;
            $holds = function ($user, $save = null) use ($roles, $project_id, $record, $event_id, $instance, $field, $logMode) {
                if (!$roles) return false;
                $ts = is_array($save) && isset($save['ts']) ? (string) $save['ts'] : '';
                $kept = $ts === '' ? null : $this->writeonceRoleKept($project_id, $record, $event_id, $instance, $field, $ts, $user);
                if ($kept !== null) return $kept;
                $held = $this->userHoldsRole($project_id, $user, $roles);
                // kept only where the entries can be read back: an entry no later audit finds would be written at every save
                if ($held !== null && $ts !== '' && $logMode !== null && $this->writeonceRolesKept($project_id, $record) !== false) {
                    $this->writeonceRoleNote($logMode, $project_id, $record, $event_id, $instance, $field, $ts, $user, $held);
                }
                return $held;
            };
            $state = isset($resolution[$field]) ? $resolution[$field] : 'ok';
            if ($state !== 'ok') {
                $out['unconfigurable'][] = ['fields' => [$field], 'why' => 'the saved value ' . self::resolutionProblem($state, $field)];
                continue;
            }
            $value = isset($values[$field]) ? $values[$field] : '';
            if (is_array($value)) {
                $out['unconfigurable'][] = ['fields' => [$field], 'why' => 'the saved value is not one value — field not checked'];
                continue;
            }
            if ($history === null) $history = $this->valueHistory($project_id);
            if ($history === false) {
                $out['unconfigurable'][] = ['fields' => [$field], 'why' => 'the project log could not be read — field not checked'];
                continue;
            }
            $h = $history->saves($record, $event_id, $instance, $field);
            if ($h['state'] === 'capped' || $h['state'] === 'unknown') {
                $unknown = ['delete' => 'the project log holds a deletion this check cannot place (part of the record, or one arm of it)',
                            'noevent' => 'the project log holds a save of this field that names no event',
                            'start' => 'the project log does not show the record being made (it was renamed, came with a copied project, or the record id field was renamed), so its first saves are not read',
                            'startrow' => 'the row of the project log that made the record could not be read plainly (its record id line comes after a Text or Notes value), so its first saves are not read',
                            'unnamed' => 'the log reader was not told to keep this field',
                            'read' => 'the project log could not be read'];
                $why = isset($h['why'], $unknown[$h['why']]) ? $unknown[$h['why']] : $unknown['read'];
                $out['unconfigurable'][] = ['fields' => [$field], 'why' => ($h['state'] === 'capped'
                    ? 'the project log holds more saves of this record and event than are read, so its first save of this value is not known'
                    : $why) . ' — field not checked'];
                continue;
            }
            $since = isset($rule['writeonceSince']) && is_string($rule['writeonceSince']) ? $rule['writeonceSince'] : null;
            $sinceTs = $since === null ? null : $history->logTimeOf($since);
            if ($since !== null && $sinceTs === null) {
                $out['unconfigurable'][] = ['fields' => [$field], 'why' => '"since" is not a date this rule can read — field not checked'];
                continue;
            }
            $r = Logic::writeOnceVerdict($h['saves'], (string) $value, $holds, $isMissing, $sinceTs, $since);
            if ($r['verdict'] === 'ok') continue;
            if ($r['verdict'] === 'unknown') {
                $why = ['ambiguous' => 'the project log does not say plainly what one save of it wrote',
                        'gap' => 'the project log does not show the save of the value it holds',
                        'roles' => 'the user roles could not be read to tell whether a change was made by a role that may make it'];
                $out['unconfigurable'][] = ['fields' => [$field], 'why' => (isset($why[$r['why']]) ? $why[$r['why']] : $why['gap']) . ' — field not checked'];
                continue;
            }
            $finding = ['field' => $field, 'value' => $value, 'algo' => 'writeonce', 'type' => 'writeonce', 'reason' => $r['verdict']];
            // when the value was locked (minutes are enough to find the save in REDCap's log) and when it was changed
            if (is_string($r['lockedAt'])) $finding['lockedAt'] = substr($r['lockedAt'], 0, 16);
            if (is_string($r['changedAt'])) $finding['changedAt'] = substr($r['changedAt'], 0, 16);
            // who saved the locked value and who saved over it, for the audit entry (WON-1)
            if ($logMode !== null) {
                foreach (['lockedBy', 'changedBy'] as $who) {
                    $name = isset($r[$who]) && is_string($r[$who]) && $r[$who] !== '' ? $this->writeonceWho($logMode, $project_id, $r[$who]) : null;
                    if ($name !== null) $finding[$who] = $name;
                }
            }
            $out['invalid'][] = $finding;
        }
        return $out;
    }

    /** The module log entry that keeps whether the maker of one save held a role of the rule (WON-6). */
    const WRITEONCE_ROLE_MESSAGE = 'uvalidate-writeonce-role';

    /**
     * How an audit entry names a REDCap user: the user name where the log
     * keeps record ids (raw, hashed), its keyed hash where it keeps none
     * (none), and null when no key can be read for the hash.
     */
    private function writeonceWho($logMode, $pid, $user)
    {
        $user = strtolower(trim((string) $user));
        if ($user === '') return null;
        return $logMode === 'none' ? $this->hashedIdentifier($pid, $user) : $user;
    }

    /**
     * The fingerprints of the role entries kept for one record
     * (WRITEONCE_ROLE_MESSAGE), read once per request and record: fingerprint
     * => true, or false when they cannot be read. The project is named in the
     * query, so a scan run by the cron job reads them too. Kept with the
     * other things read from the module log (loggedBefore).
     */
    private function writeonceRolesKept($pid, $record)
    {
        $mode = $this->logMode($pid);
        if ($mode === 'off') return false;
        $where = $mode === 'none' ? 'record_hmac' : 'record';
        $scope = $mode === 'none' ? $this->hashedIdentifier($pid, (string) $record) : (string) $record;
        if ($scope === null || $scope === '') return false;
        $k = self::WRITEONCE_ROLE_MESSAGE . "\0" . $where . "\0" . $scope;
        if (array_key_exists($k, $this->loggedBefore)) return $this->loggedBefore[$k] === false ? false : $this->loggedBefore[$k]['fps'];
        $this->loggedBefore[$k] = false;
        if (!is_callable([$this, 'queryLogs'])) return false;
        try {
            $res = $this->queryLogs('select fingerprint where message = ? and project_id = ? and ' . $where . ' = ?',
                [self::WRITEONCE_ROLE_MESSAGE, (int) $pid, $scope]);
            if (!is_object($res) || !is_callable([$res, 'fetch_assoc'])) return false;
            $fps = [];
            while ($row = $res->fetch_assoc()) {
                if (isset($row['fingerprint']) && is_string($row['fingerprint']) && $row['fingerprint'] !== '') $fps[$row['fingerprint']] = true;
            }
            $this->loggedBefore[$k] = ['fps' => $fps, 'newest' => []];
            return $fps;
        } catch (\Throwable $e) {
            Faults::swallow($e, 'UniversalValidator::writeonceRolesKept');
            return false;
        }
    }

    /** The fingerprint of "the maker of this save did ($held) or did not hold a role", or null without a key. */
    private function writeonceRoleFingerprint($pid, $record, $event_id, $instance, $field, $ts, $user, $held)
    {
        return $this->logFingerprint($pid, [self::WRITEONCE_ROLE_MESSAGE, (string) $record, (string) $field, (string) (int) $event_id,
            (string) max(1, (int) $instance), (string) $ts, strtolower(trim((string) $user)), $held ? '1' : '0']);
    }

    /**
     * What the save audit kept for one save that departs from the lock: true
     * (its maker held a role of the rule then), false (held none), or null
     * when nothing was kept or the entries cannot be read. An entry of each
     * kind for one save (the rule's roles were edited between two audits)
     * reads as none kept.
     */
    private function writeonceRoleKept($pid, $record, $event_id, $instance, $field, $ts, $user)
    {
        $fps = $this->writeonceRolesKept($pid, $record);
        if (!$fps) return null;
        $yes = $this->writeonceRoleFingerprint($pid, $record, $event_id, $instance, $field, $ts, $user, true);
        $no = $this->writeonceRoleFingerprint($pid, $record, $event_id, $instance, $field, $ts, $user, false);
        if ($yes === null || $no === null) return null;
        if (isset($fps[$yes]) === isset($fps[$no])) return null;
        return isset($fps[$yes]);
    }

    /**
     * Keep whether the maker of one save that departs from the lock held a
     * role of the rule (WRITEONCE_ROLE_MESSAGE): the field, event and
     * instance, the log time of the save, who made it (writeonceWho) and
     * "held" 1 or 0, under the record as the log mode names it. Nothing is
     * kept when the log is off or no key can be read; the roles of today
     * then decide, as before.
     */
    private function writeonceRoleNote($logMode, $pid, $record, $event_id, $instance, $field, $ts, $user, $held)
    {
        if ($logMode === 'off') return;
        try {
            $fp = $this->writeonceRoleFingerprint($pid, $record, $event_id, $instance, $field, $ts, $user, $held);
            if ($fp === null) return;
            $fps = $this->writeonceRolesKept($pid, $record);
            if (is_array($fps) && isset($fps[$fp])) return;
            $entry = ['field' => (string) $field, 'event_id' => (string) $event_id, 'instance' => (string) max(1, (int) $instance),
                      'saved_ts' => (string) $ts, 'held' => $held ? '1' : '0', 'fingerprint' => $fp];
            $who = $this->writeonceWho($logMode, $pid, $user);
            if ($who !== null) $entry['saved_by'] = $who;
            if ($logMode === 'none') {
                $h = $this->hashedIdentifier($pid, (string) $record);
                if ($h === null) return;
                $entry['record_hmac'] = $h;
            } else {
                $entry['record'] = (string) $record;
            }
            $this->log(self::WRITEONCE_ROLE_MESSAGE, $entry);
            list($where, $scope) = self::logScope($logMode, $entry);
            $k = self::WRITEONCE_ROLE_MESSAGE . "\0" . $where . "\0" . $scope;
            if (isset($this->loggedBefore[$k]) && $this->loggedBefore[$k] !== false) $this->loggedBefore[$k]['fps'][$fp] = true;
        } catch (\Throwable $e) {
            Faults::swallow($e, 'UniversalValidator::writeonceRoleNote');
        }
    }


    /**
     * @UVWRITEONCE "page" hook: a field is locked on the page when its saved
     * value is a value (not blank, not a Missing Data Code) and the person
     * looking holds none of the rule's roles. A survey respondent holds no
     * role. Every other field is left off the page, and so is a rule with no
     * field left, or one whose "since" is a day still to come in the
     * project's clock (the audit locks nothing before it either). The roles
     * and "since" never reach the page (serverKeys). Roles that cannot be
     * read lock the field for everyone, with writeonceRolesUnread set so the
     * note says the role could not be checked: a lock left open would let
     * anyone change the value. Saved values that cannot be read lock nothing
     * (a blank field may still be filled in), and writeonceValuesUnread makes
     * the note say the lock could not be checked here.
     *
     * On a survey shown one section per page, only the fields of the page
     * REDCap is drawing are locked here (surveyPageFields): a field of
     * another page is not on this one, and the saved code of a dropdown
     * there (writeonceSaved) is not sent to it (WON-10).
     */
    private function pageWriteonce(array $rules, $pid, $context, $record, $instrument, $event_id, $repeat_instance)
    {
        $out = [];
        $onPage = false;   // the fields of this survey page, null for every field; false until asked
        $codes = null;
        $user = null;
        $today = null;
        // every locked field's saved value in one read, not one per rule
        $all = [];
        foreach ($rules as $r) {
            if (is_array($r) && (isset($r['type']) ? $r['type'] : '') === 'writeonce' && empty($r['configError'])) {
                foreach ((isset($r['fields']) && is_array($r['fields'])) ? $r['fields'] : [] as $f) $all[(string) $f] = true;
            }
        }
        $values = null;
        $resolution = [];
        foreach ($rules as $r) {
            if (!is_array($r) || (isset($r['type']) ? $r['type'] : '') !== 'writeonce' || !empty($r['configError'])) {
                $out[] = $r;
                continue;
            }
            if ($record === null || $record === '' || $pid === null) continue;   // a new record: nothing saved to lock
            if (isset($r['writeonceSince']) && is_string($r['writeonceSince'])) {
                if ($today === null) $today = (string) $this->serverClock($pid)['today'];
                if (strcmp($today, $r['writeonceSince']) < 0) continue;   // the lock starts later
            }
            $roles = isset($r['writeonceRoles']) && is_array($r['writeonceRoles']) ? $r['writeonceRoles'] : [];
            if ($roles && $context !== 'survey') {
                if ($user === null) $user = (string) $this->currentUsername();
                $holds = $this->userHoldsRole($pid, $user, $roles);
                if ($holds === true) continue;
                // roles that cannot be read lock the field, and the note says why
                if ($holds === null) $r['writeonceRolesUnread'] = true;
            }
            $fields = isset($r['fields']) && is_array($r['fields']) ? $r['fields'] : [];
            if ($values === null) {
                try {
                    $values = $this->readValues($pid, $record, array_keys($all), $event_id, $instrument, $repeat_instance, true, $resolution);
                } catch (\Throwable $e) {
                    $values = false;
                }
            }
            if ($values === false) {
                // nothing is known to lock: the field stays open, and the note says why
                $r['writeonceValuesUnread'] = true;
                $out[] = $r;
                continue;
            }
            if ($codes === null) $codes = $this->missingDataCodes($pid);
            if ($context === 'survey' && $onPage === false) $onPage = $this->surveyPageFields($pid, $instrument);
            $locked = [];
            foreach ($fields as $f) {
                if (is_array($onPage) && !isset($onPage[$f])) continue;   // on another page of the survey
                if ((isset($resolution[$f]) ? $resolution[$f] : 'ok') !== 'ok') continue;
                $v = isset($values[$f]) ? $values[$f] : '';
                if (is_array($v) || trim((string) $v, " \t\r\n") === '' || self::isMissingCode($v, $codes)) continue;
                $locked[] = $f;
            }
            if (!$locked) continue;
            $r['fields'] = $locked;
            // A dropdown or SQL field whose saved code is no longer a choice
            // shows blank: the page gets the code to put back as an option
            // (QRIDWriteOnceInit). Only for a choice list: a text box shows the
            // value in its own format (a date as d-m-Y), not as saved.
            $dd = $this->dataDictionary($pid) ?: [];
            foreach ($locked as $f) {
                $ft = isset($dd[$f]['field_type']) ? $dd[$f]['field_type'] : '';
                if ($ft === 'dropdown' || $ft === 'sql') $r['writeonceSaved'][$f] = (string) $values[$f];
            }
            $out[] = $r;
        }
        return $out;
    }

    /**
     * @UVWRITEONCE "field" hook: a field whose value REDCap computes
     * (@CALCTEXT, @CALCDATE) changes whenever its inputs do, and one with
     * @SETVALUE (or its alias @PREFILL) is written again each time its form or
     * survey page opens, as is one with @LANGUAGE-CURRENT-FORM or
     * @LANGUAGE-CURRENT-SURVEY, and one with @DOWNLOAD-COUNT each time its file is
     * downloaded, so none of them can be locked. Nor can a field whose
     * widget keeps its own copy of the text: the rich text editor (@RICHTEXT)
     * writes its copy into the field when the form is saved, after the save
     * guard has run, and an ontology search box (BioPortal, FHIR) does the
     * same with its pick.
     */
    private function annotateWriteonceField(array $frag, $name, array $meta, $pid)
    {
        // A tag name inside another tag's value is text, as in
        // @PLACEHOLDER="see @SETVALUE note" (AnnotationRules::maskValues, WON-11).
        $ann = AnnotationRules::maskValues(isset($meta['field_annotation']) ? (string) $meta['field_annotation'] : '');
        if (preg_match('/@(CALCTEXT|CALCDATE)\b/i', $ann, $m)) {
            return ['error' => AnnotationRules::TAG_WRITEONCE . ' cannot lock a field with @' . strtoupper($m[1])
                . ' — REDCap works its value out again whenever the fields it reads change.', '_tag' => AnnotationRules::TAG_WRITEONCE];
        }
        if (preg_match('/@(SETVALUE|PREFILL)\b/i', $ann, $m)) {
            return ['error' => AnnotationRules::TAG_WRITEONCE . ' cannot lock a field with @' . strtoupper($m[1])
                . ' — REDCap writes its value again each time the form or survey page opens.', '_tag' => AnnotationRules::TAG_WRITEONCE];
        }
        if (preg_match('/@RICHTEXT\b/i', $ann)) {
            return ['error' => AnnotationRules::TAG_WRITEONCE . ' cannot lock a field with @RICHTEXT'
                . ' — the rich text editor keeps its own copy of the text and saves it over the field.', '_tag' => AnnotationRules::TAG_WRITEONCE];
        }
        if (preg_match('/@DOWNLOAD-COUNT\b/i', $ann)) {
            return ['error' => AnnotationRules::TAG_WRITEONCE . ' cannot lock a field with @DOWNLOAD-COUNT'
                . ' — REDCap adds one to it each time someone downloads the file it counts.', '_tag' => AnnotationRules::TAG_WRITEONCE];
        }
        if (preg_match('/@(LANGUAGE-CURRENT-(?:FORM|SURVEY))(?![\w-])/i', $ann, $m)) {
            return ['error' => AnnotationRules::TAG_WRITEONCE . ' cannot lock a field with @' . strtoupper($m[1])
                . ' — REDCap writes the language of the page into it each time the form or survey page opens.', '_tag' => AnnotationRules::TAG_WRITEONCE];
        }
        // A Text field's choices hold "SERVICE:CATEGORY" when it searches an
        // ontology (BIOPORTAL:, FHIR: and any other service REDCap adds).
        $enum = isset($meta['select_choices_or_calculations']) ? ltrim((string) $meta['select_choices_or_calculations']) : '';
        if (isset($meta['field_type']) && $meta['field_type'] === 'text' && preg_match('/^[A-Za-z][A-Za-z0-9_-]*:/', $enum)) {
            return ['error' => AnnotationRules::TAG_WRITEONCE . ' cannot lock a field that searches an ontology'
                . ' — its search box keeps its own text and saves it over the field.', '_tag' => AnnotationRules::TAG_WRITEONCE];
        }
        return $frag;
    }

    /**
     * @UVWRITEONCE "dictionary" hook: every role it names must be a role of
     * this project, by the name the User Rights page shows or by its unique
     * role name (compared as Logic::roleKey: any letter case, spaces folded),
     * so a misspelt role does not lock out the people it names.
     * Roles that cannot be read are not refused here (the page then locks
     * the field for everyone and the audit says when it needed them).
     */
    private function annotateWriteonceDictionary(array $frag, $name, $types, $choices, $pid = null)
    {
        $roles = isset($frag['writeonceRoles']) && is_array($frag['writeonceRoles']) ? $frag['writeonceRoles'] : [];
        if (!$roles || $pid === null) return $frag;
        $book = $this->roleBook($pid);
        if ($book === null) return $frag;
        $unknown = [];
        foreach ($roles as $role) if (!isset($book['roles'][Logic::roleKey($role)])) $unknown[] = (string) $role;
        if (!$unknown) return $frag;
        return ['error' => (count($unknown) === 1
            ? '"' . $unknown[0] . '" is not a role of this project'
            : '"' . implode('", "', $unknown) . '" are not roles of this project')
            . ' — use the role name the User Rights page shows, or its unique role name.', '_tag' => AnnotationRules::TAG_WRITEONCE];
    }

    // ---- @UVCOUNTER ----------------------------------------------------------

    /**
     * The action tags REDCap fills a counter's field with, besides those that
     * fill a reason field (JUSTIFY_FILLED_TAGS, JUSTIFY_FILLED_FAMILIES): the
     * rich text editor saves markup for an empty box. Add a tag here to
     * refuse it on a counter.
     */
    const COUNTER_FILLED_TAGS = ['RICHTEXT'];

    /**
     * @UVCOUNTER "field" hook: the field holds what the counter writes and
     * nothing else writes it. An action tag with which REDCap fills the field
     * in itself is refused (@DEFAULT included: a value there before the first
     * save means the number is never written), also one written inside
     * another tag's value, where REDCap may still read it. So are the record
     * ID field, which is never blank, a field that searches an ontology, and
     * validation the number, or its "format" text, would not pass.
     */
    private function annotateCounterField(array $frag, $name, array $meta, $pid)
    {
        $T = AnnotationRules::TAG_COUNTER;
        $raw = isset($meta['field_annotation']) ? (string) $meta['field_annotation'] : '';
        $tag = self::fillTagIn($raw, array_merge(self::JUSTIFY_FILLED_TAGS, self::COUNTER_FILLED_TAGS));
        if ($tag !== null) {
            $inValue = preg_match('/@' . preg_quote($tag, '/') . '(?![\w-])/i', AnnotationRules::maskValues($raw)) ? ''
                : ' (inside another tag\'s value, where REDCap may still read it)';
            return ['error' => $T . ' cannot number a field with @' . strtoupper($tag) . $inValue
                . ' — REDCap writes a value into that field itself, so the number would be overwritten or never written.', '_tag' => $T];
        }
        if ($pid !== null && $name === $this->recordIdFieldOf($pid)) {
            return ['error' => $T . ' cannot number the record ID field — it is never blank, so the number would never be written; number a field of its own.', '_tag' => $T];
        }
        $search = isset($meta['select_choices_or_calculations']) ? ltrim((string) $meta['select_choices_or_calculations']) : '';
        if (preg_match('/^[A-Za-z][A-Za-z0-9_-]*:/', $search)) {
            return ['error' => $T . ' cannot number a field that searches an ontology — its search box keeps its own text and saves it over the field.', '_tag' => $T];
        }
        $v = strtolower(self::validationOf($meta));
        if (isset($frag['counterFormat']) && is_string($frag['counterFormat']) && $frag['counterFormat'] !== '') {
            if ($v !== '') {
                return ['error' => $T . ' with "format" writes text such as "S0007", so the field takes no validation — remove "' . $v . '".', '_tag' => $T];
            }
        } elseif (!in_array($v, ['', 'integer', 'int', 'number'], true)) {
            return ['error' => $T . ' writes a whole number, so the field takes no validation, "integer" or "number" — not "' . $v . '".', '_tag' => $T];
        }
        return $frag;
    }

    /**
     * @UVCOUNTER "dictionary" hook: each "key" and "with" field is a field of
     * this project that holds one value, and none of them, nor the "when"
     * condition, reads the counter's own field. With the project in hand:
     * "each" "record" or "event" is refused on a form that repeats (every
     * instance would hold the one number), and a "key" on an Identifier field
     * is refused when the counter's form is a survey (whether a number is new
     * tells a respondent whether that person was counted before).
     */
    private function annotateCounterDictionary(array $frag, $name, $types, $choices, $pid = null)
    {
        $T = AnnotationRules::TAG_COUNTER;
        if (!is_array($types)) return $frag;
        foreach (['counterKey' => 'key', 'counterWith' => 'with'] as $k => $label) {
            foreach ((isset($frag[$k]) && is_array($frag[$k])) ? $frag[$k] : [] as $f) {
                $f = (string) $f;
                if ($f === $name) {
                    return ['error' => '"' . $label . '" names "' . $f . '", the field this counter numbers — '
                        . ($label === 'key' ? 'who a person is cannot come from the number they get.' : 'a counter cannot be split by its own number.'), '_tag' => $T];
                }
                if (!isset($types[$f])) {
                    return ['error' => '"' . $label . '" names "' . $f . '", which is not a field in this project — check the spelling.', '_tag' => $T];
                }
                if (in_array($types[$f], ['file', 'descriptive', 'checkbox'], true)) {
                    return ['error' => '"' . $label . '" field "' . $f . '" is a ' . $types[$f] . ' field, which holds no one value to count by.', '_tag' => $T];
                }
            }
        }
        if (isset($frag['counterWhen']) && is_string($frag['counterWhen'])) {
            $p = Logic::parse($frag['counterWhen'], ModeRegistry::condOptions('counterWhen', ['arith' => true]));
            if (!empty($p['ok'])) {
                foreach (Logic::referencedFields($p['ast']) as $ref) {
                    if ((string) $ref[0] === $name) {
                        return ['error' => 'the "when" condition reads "' . $name . '", the field this counter numbers — who is counted cannot depend on the number they get.', '_tag' => $T];
                    }
                }
            }
        }
        if ($pid === null) return $frag;
        $dd = $this->dataDictionary($pid) ?: [];
        $form = isset($dd[$name]['form_name']) ? (string) $dd[$name]['form_name'] : '';
        if ($form === '') return $frag;
        $each = isset($frag['counterEach']) ? (string) $frag['counterEach'] : 'record';
        if ($each !== 'instance' && $this->formRepeatsAnywhere($pid, $form) === true) {
            return ['error' => '"each":"' . $each . '" gives one number per ' . $each . ', and the form "' . $form . '" repeats — every instance would hold that one number. Use "each":"instance".', '_tag' => $T];
        }
        if (isset($frag['counterKey']) && is_array($frag['counterKey']) && $this->instrumentIsSurvey($pid, $form) === true) {
            $id = self::firstIdentifier($this->projectIdentifierFields($pid), array_map('strval', $frag['counterKey']));
            if ($id !== null) {
                return ['error' => '"key" field "' . $id . '" is an Identifier, and the form "' . $form . '" is a survey — whether a number is new or repeated would tell a respondent whether that person was counted before. Count on a data entry form, or name a field that is not an Identifier.', '_tag' => $T];
            }
        }
        return $frag;
    }

    /**
     * Whether $form repeats in some event of the project, on its own or with
     * a repeating event: true, false, or null when the events cannot be read.
     */
    private function formRepeatsAnywhere($pid, $form)
    {
        try {
            $shape = $this->temporalShape($pid);
        } catch (\Throwable $e) {
            Faults::swallow($e, 'UniversalValidator::formRepeatsAnywhere');
            return null;
        }
        $unknown = false;
        foreach ($shape->events() as $id => $e) {
            $b = $shape->bucket($id, $form);
            if (!isset($b['state'])) { $unknown = true; continue; }
            if ($b['state'] === 'missing') continue;
            if ($b['state'] !== 'ok') { $unknown = true; continue; }
            if ($b['bucket'] !== null) return true;
        }
        return $unknown ? null : false;
    }

    /**
     * The settings of a counter rule that decide where a number goes, with
     * their defaults filled in: "each", "scope" (sorted), "with", "key",
     * "distinct" (only with "key") and "caseSensitive". Their print
     * (CounterStore::configPrintOf) pauses a counter whose settings changed
     * after it gave a number.
     */
    private static function counterSettings(array $r)
    {
        $scope = isset($r['counterScope']) && is_array($r['counterScope']) ? array_values(array_map('strval', $r['counterScope'])) : ['project'];
        sort($scope, SORT_STRING);
        $key = isset($r['counterKey']) && is_array($r['counterKey']) ? array_values(array_map('strval', $r['counterKey'])) : null;
        return [
            'each' => isset($r['counterEach']) ? (string) $r['counterEach'] : 'record',
            'scope' => $scope,
            'with' => isset($r['counterWith']) && is_array($r['counterWith']) ? array_values(array_map('strval', $r['counterWith'])) : [],
            'key' => $key,
            'distinct' => $key === null ? null : (isset($r['counterDistinct']) ? (string) $r['counterDistinct'] : 'counter'),
            'caseSensitive' => !empty($r['counterCase']),
        ];
    }

    /**
     * Every field counter $r reads, as field => true: its "when", "key" and
     * "with" fields, and, through each calc, @CALCTEXT or @CALCDATE field
     * among them, the fields that one is worked out from (lockReadsCalc),
     * since REDCap works a calc out again when the module writes a number.
     * Used to order counters that read each other's numbers.
     */
    private static function counterReads(array $r, array $dd)
    {
        $out = [];
        $todo = array_map('strval', ModeRegistry::refFields($r));
        $any = function () { return true; };
        while ($todo) {
            $f = array_pop($todo);
            if (isset($out[$f])) continue;
            $out[$f] = true;
            if (!isset($dd[$f]) || !is_array($dd[$f])) continue;
            $from = self::lockReadsCalc($dd[$f], $any);
            if ($from === null) continue;
            foreach ($from as $pair) if (!isset($out[(string) $pair[0]])) $todo[] = (string) $pair[0];
        }
        return $out;
    }

    /**
     * The live counter rules of $rules, as index => rule, in the order the
     * save numbers them: a counter that reads another counter's field
     * (counterReads) comes after it, else they keep their order. A cycle is
     * refused before this (markCounterChains); were one left, its counters
     * come last in their own order.
     */
    private static function counterOrder(array $rules, array $dd)
    {
        $counters = [];
        $owner = [];    // counter field => rule index
        foreach ($rules as $i => $r) {
            if (!is_array($r) || !empty($r['configError']) || ModeRegistry::modeOfType(isset($r['type']) ? (string) $r['type'] : '') !== 'counter') continue;
            $counters[$i] = $r;
            foreach ((isset($r['fields']) && is_array($r['fields'])) ? $r['fields'] : [] as $f) $owner[(string) $f] = $i;
        }
        if (count($counters) < 2) return $counters;
        $after = [];    // i => [j => true]: i numbers after j
        foreach ($counters as $i => $r) {
            $after[$i] = [];
            foreach (array_keys(self::counterReads($r, $dd)) as $f) {
                if (isset($owner[$f]) && $owner[$f] !== $i) $after[$i][$owner[$f]] = true;
            }
        }
        $out = [];
        while ($after) {
            $moved = false;
            foreach ($after as $i => $deps) {
                if (array_diff_key($deps, $out)) continue;
                $out[$i] = $counters[$i];
                unset($after[$i]);
                $moved = true;
            }
            if (!$moved) {
                foreach (array_keys($after) as $i) $out[$i] = $counters[$i];
                break;
            }
        }
        return $out;
    }

    /**
     * Counters that read each other (plan 5.9). A counter whose "when",
     * "key" or "with" reads, directly or through calcs, a field that a
     * counter numbering after it, or itself, writes would wait on a number
     * that waits on it: every counter of such a cycle is refused. A rule
     * that returns values (@UVRANGE, @UVEXISTS "return") may not read a
     * counter's field either: the save works returned values out before it
     * gives numbers, so it would read the number one save late.
     */
    private static function markCounterChains(array $rules, array $dd)
    {
        $owner = [];
        $reads = [];
        foreach ($rules as $i => $r) {
            if (!is_array($r) || !empty($r['configError']) || ModeRegistry::modeOfType(isset($r['type']) ? (string) $r['type'] : '') !== 'counter') continue;
            foreach ((isset($r['fields']) && is_array($r['fields'])) ? $r['fields'] : [] as $f) $owner[(string) $f] = $i;
            $reads[$i] = self::counterReads($r, $dd);
        }
        if (!$owner) return $rules;
        $edges = [];    // i => [j => field]: counter i reads field of counter j
        foreach ($reads as $i => $fs) {
            $edges[$i] = [];
            foreach (array_keys($fs) as $f) if (isset($owner[$f])) $edges[$i][$owner[$f]] = $f;
        }
        foreach (array_keys($edges) as $start) {
            // A depth-first walk from $start: back at $start is a cycle.
            $seen = [];
            $stack = [[$start, null]];
            $via = null;
            while ($stack) {
                list($n, $first) = array_pop($stack);
                foreach ($edges[$n] as $m => $f) {
                    $step = $first === null ? $f : $first;
                    if ($m === $start) { $via = $step; break 2; }
                    if (isset($seen[$m])) continue;
                    $seen[$m] = true;
                    $stack[] = [$m, $step];
                }
            }
            if ($via === null || !empty($rules[$start]['configError'])) continue;
            $self = isset($owner[$via]) && $owner[$via] === $start;
            $rules[$start]['configError'] = AnnotationRules::TAG_COUNTER . ' reads "[' . $via . ']"'
                . ($self ? ', which is worked out from its own number' : ', whose counter reads this one\'s number back')
                . ' — a counter numbers after the counters it reads, so counters that read each other never number. Remove one of the reads.';
        }
        foreach ($rules as $i => $r) {
            if (!is_array($r) || !empty($r['configError']) || !ModeRegistry::returnFields($r)) continue;
            foreach (array_keys(self::counterReads($r, $dd) + array_fill_keys(array_map('strval', TemporalRules::fields($r)), true)) as $f) {
                if (!isset($owner[$f])) continue;
                $rules[$i]['configError'] = ModeRegistry::tagOfType(isset($r['type']) ? $r['type'] : '') . ' "return": it reads "[' . $f
                    . ']", which ' . AnnotationRules::TAG_COUNTER . ' numbers — the save works returned values out before it gives numbers, so it would read the number one save late.';
                break;
            }
        }
        return $rules;
    }

    /** Counter results of this save, "pid|field|record|event|instance" => an entry as CounterStore::entry() gives it (findingsCounter). */
    private $counterEntryMemo = [];
    /** "pid|field|record" => true: every entry of that record was read into the memo (expectCounterEntries). */
    private $counterEntryLoaded = [];
    /** "pid|field" => CounterStore::defState() */
    private $counterDefMemo = [];
    /** Whether this request logged that the counter tables are missing. */
    private $counterTablesMissing = false;
    /** Whether this request logged that a save ran inside a transaction. */
    private $counterInTransactionLogged = false;
    /** Tests set the counters' log reader here (ValueHistory, an object with endedSince(), or false). */
    private $counterLogOverride = null;
    /** pid => ValueHistory|false */
    private $counterLogMemo = [];

    /**
     * @UVCOUNTER: settle each counter of this save (CounterAssigner): the
     * number it holds, or the one it gets now. Called after the values rules
     * return are written and before any other rule is judged, so a counter's
     * "when" reads a returned value and every rule reads the number this save
     * gave. Counters run in the order counterOrder gives; the numbers a
     * later counter reads are written before it runs, all others in one write
     * at the end. A counter runs when the saved event holds its field, and the
     * saved form holds the field or one its "when", "key" or "with" reads
     * (every counter of the event when the form is not known). Nothing is
     * numbered while a survey response is still open (counter mode
     * "surveySave": "complete"), nor inside a database transaction a caller
     * opened. Each counter is caught on its own; nothing here can stop the
     * save, which REDCap has already written.
     */
    private function assignCounters(array $rules, $logMode, $pid, $record, $instrument, $event_id, $repeat_instance)
    {
        $this->counterEntryMemo = [];
        $this->counterEntryLoaded = [];
        $this->counterUnitMemo = [];
        $dd = $this->dataDictionary($pid);
        if (!$dd) return;
        $counters = self::counterOrder($rules, $dd);
        if (!$counters) return;
        $onForm = $this->fieldsOnInstrument($pid, $instrument);
        $instance = max(1, (int) $repeat_instance);
        if ($this->surveySave && $this->surveyResponseOpen($pid, $record, $instrument, $event_id, $instance)) return;
        if ($this->inOpenTransaction()) {
            if (!$this->counterInTransactionLogged) {
                $this->counterInTransactionLogged = true;
                $this->logUnconfigurable(key($counters), [], 'the save ran inside a database transaction its caller opened, so no counter gave a number; the record is numbered on its next save of a form', $instrument, $event_id, $instance);
            }
            return;
        }
        $assigner = null;
        $queue = [];        // field => ['form' => string, 'text' => string]
        foreach ($counters as $i => $r) {
            if ($queue && array_intersect_key($queue, self::counterReads($r, $dd))) {
                $this->flushCounterWrites($logMode, $pid, $record, $instrument, $event_id, $instance, $queue);
            }
            foreach ((isset($r['fields']) && is_array($r['fields'])) ? $r['fields'] : [] as $field) {
                $field = (string) $field;
                if (!isset($dd[$field]['form_name'])) continue;
                $form = (string) $dd[$field]['form_name'];
                try {
                    $place = $this->counterPlace($r, $field, $form, $pid, $instrument, $event_id, $instance, $onForm);
                    if ($place === null) continue;
                    if ($assigner === null) {
                        $secret = $this->hmacKey();
                        if (!is_string($secret) || strlen($secret) < Scan\CounterStore::SECRET_MIN) {
                            $this->logUnconfigurable($i, [$field], 'the module has no hashing key, so the counter gave no number', $instrument, $event_id, $instance);
                            continue;
                        }
                        $assigner = new Scan\CounterAssigner($this->counterStore(), $secret);
                    }
                    $in = $this->counterInputs($r, $field, $form, $pid, $record, $event_id, $instance, null);
                    // A field that could not be read is not settled; the audit says why.
                    if (!array_key_exists('value', $in)) continue;
                    // Nor is an entry whose "when" or other fields could not be worked out: it is
                    // neither counted nor not counted, and a silent "not counted" gave no number
                    // and said nothing (red team 2026-11-25, integration 1).
                    if ($in['state'] === 'unresolved') {
                        $this->logUnconfigurable($i, [$field], $in['why'], $instrument, $event_id, $instance);
                        continue;
                    }
                    $res = $this->settleCounter($assigner, $r, $field, $form, $in, $pid, $record, $event_id, $place);
                    $this->counterOutcome($logMode, $i, $field, $form, $res, $in, $pid, $record, $instrument, $event_id, $instance, $place, $queue);
                } catch (\Throwable $e) {
                    if (Scan\DbError::isMissingTable($e)) {
                        // The ledger is not there: once per request, and no counter goes on.
                        if (!$this->counterTablesMissing) {
                            $this->counterTablesMissing = true;
                            $this->logUnconfigurable($i, [$field], 'the @UVCOUNTER tables (uv_counter_def, uv_counter, uv_counter_entry, uv_counter_unit) are missing, so no counter gave a number — an administrator can create them by disabling and enabling the module', $instrument, $event_id, $instance);
                        }
                        return;
                    }
                    $this->logAuditError($logMode, $pid, $record, $instrument, $e, 'counter');
                }
            }
        }
        $this->flushCounterWrites($logMode, $pid, $record, $instrument, $event_id, $instance, $queue);
    }

    /** The ledger, one per request. */
    private $counterStoreMemo = null;

    private function counterStore()
    {
        if ($this->counterStoreMemo === null) $this->counterStoreMemo = new Scan\CounterStore(new Scan\ModuleDb($this));
        return $this->counterStoreMemo;
    }

    /**
     * Whether this request runs inside a database transaction (autocommit
     * off), as a caller that saves records in one transaction leaves it: a
     * counter row locked there would make every other save of the counter
     * wait until it commits. A value that cannot be read is no transaction.
     */
    private function inOpenTransaction()
    {
        try {
            $r = (new Scan\ModuleDb($this))->select('SELECT @@autocommit', []);
            return isset($r[0][0]) && (string) $r[0][0] === '0';
        } catch (\Throwable $e) {
            Faults::swallow($e, 'UniversalValidator::inOpenTransaction');
            return false;
        }
    }

    /**
     * Whether a survey save left the response open: the saved instrument's
     * status is not Complete (2). REDCap saves each page a respondent leaves;
     * the number waits for the response to be finished. A status that cannot
     * be read is not open.
     */
    private function surveyResponseOpen($pid, $record, $instrument, $event_id, $instance)
    {
        if (!is_string($instrument) || $instrument === '') return false;
        $status = $instrument . '_complete';
        try {
            $res = [];
            $v = $this->readValues($pid, $record, [$status], $event_id, $instrument, $instance, true, $res);
        } catch (\Throwable $e) {
            Faults::swallow($e, 'UniversalValidator::surveyResponseOpen');
            return false;
        }
        if ((isset($res[$status]) ? $res[$status] : 'ok') !== 'ok') return false;
        $s = isset($v[$status]) && is_scalar($v[$status]) ? trim((string) $v[$status]) : '';
        return $s !== '' && $s !== '2';
    }

    /** One counter entry settled by $assigner (CounterAssigner::settle), with what this save read. */
    private function settleCounter(Scan\CounterAssigner $assigner, array $r, $field, $form, array $in, $pid, $record, $event_id, array $place)
    {
        $format = isset($r['counterFormat']) && is_string($r['counterFormat']) && $r['counterFormat'] !== '' ? $r['counterFormat'] : null;
        $settings = self::counterSettings($r);
        $sameOnRepeat = !isset($r['counterRepeat']) || $r['counterRepeat'] === 'same';
        $dag = null;
        $dagOf = function () use (&$dag, $pid, $record) {
            if ($dag === null) {
                $d = $this->recordDagOf($pid, $record);
                $dag = $d === false ? false : (isset($d['dag']) && is_string($d['dag']) ? $d['dag'] : '');
            }
            return $dag;
        };
        $needDag = in_array('dag', $settings['scope'], true) || ($format !== null && strpos($format, '{dag}') !== false);
        $parts = $in['stratum'];
        $stratum = function () use ($parts, $needDag, $dagOf, $settings, $pid) {
            if (!$needDag || !in_array('dag', $settings['scope'], true)) return $parts;
            $d = $dagOf();
            if ($d === false) return null;
            $token = $this->counterGroupToken($pid, (string) $d);
            if ($token === null) return null;
            return ['dag' => $token] + $parts;
        };
        $pk = $this->recordIdFieldOf($pid);
        return $assigner->settle([
            'counter' => $field,
            'from' => isset($r['counterFrom']) ? (int) $r['counterFrom'] : 1,
            'distinct' => $settings['distinct'],
            'caseSensitive' => $settings['caseSensitive'],
            'configPrint' => Scan\CounterStore::configPrintOf($settings),
            'adoptBelow' => function () use ($pid, $field, $format) { return $this->counterAdoptBelow($pid, $field, $format); },
            // The field's text is read under the record's own group name: "{dag}{seq}"
            // read with any text for {dag} misreads a name that ends in digits.
            'parse' => function ($text) use ($format, $dagOf) {
                $d = $format !== null && strpos($format, '{dag}') !== false ? $dagOf() : '';
                return AnnotationRules::counterNumber($format, $text, $d === false ? null : [(string) $d]);
            },
        ], [
            'pid' => (int) $pid, 'record' => (string) $record,
            'event' => $place['event'], 'instance' => $place['instance'],
            'counted' => $in['state'] === 'counted',
            'value' => (string) $in['value'],
            'stratum' => $stratum,
            'key' => $in['key'], 'marks' => $in['marks'],
            'username' => $this->surveySave ? '' : (string) $this->currentUsername(),
            'source' => Scan\CounterStore::SOURCE_SAVE,
            'label' => function ($seq, $repeat) use ($format, $dagOf, $sameOnRepeat, $needDag) {
                if ($repeat && !$sameOnRepeat) return null;
                $d = $needDag ? $dagOf() : '';
                if ($d === false) throw new \RuntimeException('the record\'s data access group could not be read');
                return AnnotationRules::counterText($format, $seq, (string) $d);
            },
            'ended' => function (array $entry) use ($pid, $record, $form, $settings, $place) {
                return $this->counterEnded($pid, $record, $form, $settings['each'], $place, $entry);
            },
            'gone' => function ($other) use ($pid, $pk) { return $this->recordGone($pid, $other, $pk); },
            // Whether a record that is gone was deleted rather than renamed: only a
            // renamed record's number follows the field that shows it.
            'deleted' => function ($other, $since) use ($pid) {
                $log = $this->counterLog($pid);
                return $log === false ? 'unknown' : (string) $log->endedSince((string) $other, (int) $since);
            },
        ]);
    }

    /** "pid|group id" => the group's counter token (counterGroupToken), once per request. */
    private $counterGroupMemo = [];

    /**
     * What stands for Data Access Group $name (a unique group name) in the
     * strata of the project's counters: CounterStore::groupToken, the name
     * the group had when a counter first saw it, so a group renamed since
     * keeps counting where it was. '' for a record in no group. When the
     * group's id cannot be read, or the token table is not there yet (a
     * server upgraded without its enable hook), the name itself, as before
     * the token: a rename then restarts the count, as it always did, but the
     * counter still numbers. Null when the token cannot be read or made.
     */
    private function counterGroupToken($pid, $name)
    {
        if ($name === '') return '';
        $id = $this->dagIdOf($name);
        if ($id === null || !ctype_digit((string) $id)) return $name;
        $k = (int) $pid . '|' . $id;
        if (!array_key_exists($k, $this->counterGroupMemo)) {
            try {
                $this->counterGroupMemo[$k] = $this->counterStore()->groupToken((int) $pid, (int) $id, $name, time());
            } catch (\Throwable $e) {
                if (!Scan\DbError::isMissingTable($e)) throw $e;
                $this->counterGroupMemo[$k] = $name;
            }
        }
        return $this->counterGroupMemo[$k];
    }

    /**
     * One more than the largest number field $field already holds in the
     * project, read under "format" (AnnotationRules::counterNumber, with
     * {dag} read as any of the project's unique group names, or none), or 0
     * when it holds none: read once, when the counter is made, so the
     * counter never gives a number a record already shows and adopts those
     * on their record's next save. Throws when the values cannot be read:
     * the counter is then not made, and the next save tries again.
     */
    private function counterAdoptBelow($pid, $field, $format)
    {
        $dags = null;
        if ($format !== null && strpos((string) $format, '{dag}') !== false) {
            try {
                $g = is_callable(['\REDCap', 'getGroupNames']) ? \REDCap::getGroupNames(true) : null;
            } catch (\Throwable $e) {
                Faults::swallow($e, 'UniversalValidator::counterAdoptBelow');
                $g = null;
            }
            if (is_array($g)) $dags = array_merge([''], array_map('strval', array_values($g)));
        }
        $max = -1;
        foreach ($this->fieldValuesEverywhere($pid, $field) as $v) {
            $n = AnnotationRules::counterNumber($format, trim((string) $v), $dags);
            if ($n !== null && $n > $max) $max = $n;
        }
        return $max + 1;
    }

    /**
     * Every distinct value $field holds in project $pid, in every record,
     * event and instance: from the project's data table, or, when it cannot
     * be named, from REDCap::getData. Throws when neither can be read.
     *
     * @return string[]
     */
    private function fieldValuesEverywhere($pid, $field)
    {
        $db = new Scan\ModuleDb($this);
        $table = Scan\RecordManifestSource::dataTable($db, (int) $pid);
        if ($table !== null) {
            $rows = $db->select('SELECT DISTINCT value FROM ' . $table . ' WHERE project_id = ? AND field_name = ?', [(int) $pid, (string) $field]);
            $out = [];
            foreach ($rows ?: [] as $row) if (isset($row[0]) && $row[0] !== null) $out[] = (string) $row[0];
            return $out;
        }
        $data = \REDCap::getData(['project_id' => $pid, 'return_format' => 'array', 'fields' => [(string) $field]]);
        if (!is_array($data)) throw new \RuntimeException('the values of "' . $field . '" could not be read');
        $out = [];
        $walk = function ($node) use (&$walk, &$out, $field) {
            if (!is_array($node)) return;
            foreach ($node as $k => $v) {
                if ((string) $k === (string) $field && is_scalar($v)) { if ((string) $v !== '') $out[(string) $v] = true; continue; }
                if (is_array($v)) $walk($v);
            }
        };
        $walk($data);
        return array_map('strval', array_keys($out));
    }

    /**
     * Whether the record that holds a counter entry has been deleted, or its
     * id made again for another record, since the entry was numbered: 'yes',
     * 'no' or 'unknown' (ValueHistory::endedSince). With "each":"instance",
     * also a delete of that instance of the field's form or event.
     */
    private function counterEnded($pid, $record, $form, $each, array $place, array $entry)
    {
        $log = $this->counterLog($pid);
        if ($log === false) return 'unknown';
        $since = !empty($entry['assigned_at']) ? (int) $entry['assigned_at'] : (int) $entry['claimed_at'];
        if ($each !== 'instance') return (string) $log->endedSince($record, $since);
        $fields = [];
        foreach ($this->dataDictionary($pid) ?: [] as $f => $m) {
            if (isset($m['form_name']) && (string) $m['form_name'] === (string) $form) $fields[] = (string) $f;
        }
        return (string) $log->endedSince($record, $since, $place['event'], $place['instance'], $fields);
    }

    /** The project's log reader for the counters (ValueHistory), once per request; false when the log cannot be resolved. */
    private function counterLog($pid)
    {
        if ($this->counterLogOverride !== null) return $this->counterLogOverride;
        $key = (string) (int) $pid;
        if (!array_key_exists($key, $this->counterLogMemo)) {
            $server = new \DateTimeZone(date_default_timezone_get());
            $h = ValueHistory::forProject(new Scan\ModuleDb($this), $pid, [], $server, $server, $this->valueHistoryOptions($pid));
            $this->counterLogMemo[$key] = $h === null ? false : $h;
        }
        return $this->counterLogMemo[$key];
    }

    /** Whether record $record is no longer in project $pid: true, false, or null when that cannot be read. */
    private function recordGone($pid, $record, $pk)
    {
        try {
            $d = \REDCap::getData(['project_id' => $pid, 'return_format' => 'array', 'records' => [(string) $record],
                'fields' => $pk !== '' ? [$pk] : []]);
            if (!is_array($d)) return null;
            return !isset($d[(string) $record]);
        } catch (\Throwable $e) {
            Faults::swallow($e, 'UniversalValidator::recordGone');
            return null;
        }
    }

    /**
     * Where counter $field keeps this save's entry: ['event' => int,
     * 'instance' => int], the ledger's context of the number ("each": a
     * record is event 0 instance 0, an event its id and instance 0, an
     * instance its event and instance; a record counted per arm is the first
     * event of its arm, instance 0, so a record in two arms has one number in
     * each). Null when this save does not count: the saved event does not
     * hold the field's form, the saved form neither holds the field nor one
     * the counter reads ($onForm, null when the form is not known), or the
     * field's form repeats on its own and another form was saved, so the
     * instance number is not the field's.
     */
    private function counterPlace(array $r, $field, $form, $pid, $instrument, $event_id, $instance, $onForm)
    {
        $eventForms = $this->formsForEvent($pid, $event_id);
        if (is_array($eventForms) && !isset($eventForms[$form])) return null;
        if ($onForm !== null) {
            $touches = isset($onForm[$field]);
            if (!$touches) {
                foreach (ModeRegistry::refFields($r) as $f) if (isset($onForm[(string) $f])) { $touches = true; break; }
            }
            if (!$touches) return null;
        }
        $bucket = null;
        try {
            $b = $this->temporalShape($pid)->bucket($event_id, $form);
            if (isset($b['state']) && $b['state'] === 'ok') $bucket = $b['bucket'];
        } catch (\Throwable $e) {
            Faults::swallow($e, 'UniversalValidator::counterPlace');
        }
        if ($bucket === $form && is_string($instrument) && $instrument !== '' && $instrument !== $form) return null;
        $each = isset($r['counterEach']) ? (string) $r['counterEach'] : 'record';
        if ($each === 'instance') return ['event' => (int) $event_id, 'instance' => (int) $instance];
        if ($each === 'event') return ['event' => (int) $event_id, 'instance' => 0];
        if (isset($r['counterScope']) && is_array($r['counterScope']) && in_array('arm', $r['counterScope'], true)) {
            return ['event' => $this->firstEventOfArm($pid, $event_id), 'instance' => 0];
        }
        return ['event' => 0, 'instance' => 0];
    }

    /** The lowest event id of the arm event $event_id is in, or $event_id when the events cannot be read. */
    private function firstEventOfArm($pid, $event_id)
    {
        try {
            $shape = $this->temporalShape($pid);
            $e = $shape->event($event_id);
            if (!is_array($e) || !isset($e['arm'])) return (int) $event_id;
            $first = (int) $event_id;
            foreach ($shape->events() as $id => $other) {
                if (isset($other['arm']) && (string) $other['arm'] === (string) $e['arm'] && (int) $id < $first) $first = (int) $id;
            }
            return $first;
        } catch (\Throwable $e) {
            Faults::swallow($e, 'UniversalValidator::firstEventOfArm');
            return (int) $event_id;
        }
    }

    /**
     * What counter $field reads in one entry of the record: ['state' =>
     * 'counted' | 'not-counted' | 'blank' | 'unresolved', 'why' => ?string,
     * 'stratum' => parts but the group ("dag", added when a number is taken,
     * settleCounter), 'key' => ?values, 'marks' => list, 'value' => the
     * field's saved text, trimmed, when it could be read, 'mdc' => the "key"
     * or "with" field whose Missing Data Code left the person uncounted].
     * 'blank': a "key" or "with" value is blank or a Missing Data Code, or
     * the counter is kept per user and the save has none (a survey, a job),
     * so the person is not counted yet. 'unresolved': a field it reads could
     * not be read. $values, when given, are the entry's values already read
     * (the audit, the scan); else they are read here.
     */
    private function counterInputs(array $r, $field, $form, $pid, $record, $event_id, $instance, $values = null)
    {
        $need = [$field => true];
        foreach (ModeRegistry::refFields($r) as $f) $need[(string) $f] = true;
        $unresolved = null;
        if (!is_array($values)) {
            $res = [];
            $values = $this->readValues($pid, $record, array_keys($need), $event_id, $form, $instance, true, $res);
            foreach ($res as $f => $s) {
                if ($s === 'ok') continue;
                if ((string) $f === (string) $field) {
                    return ['state' => 'unresolved', 'why' => 'the counter could not read ' . self::resolutionProblem($s, $f) . ' — no number given'];
                }
                if ($unresolved === null) $unresolved = 'the counter could not read ' . self::resolutionProblem($s, $f) . ' — no number given';
            }
        }
        $out = ['state' => 'counted', 'why' => null, 'stratum' => [], 'key' => null, 'marks' => [], 'mdc' => null,
                'value' => isset($values[$field]) && is_scalar($values[$field]) ? trim((string) $values[$field]) : ''];
        if ($unresolved !== null) return ['state' => 'unresolved', 'why' => $unresolved] + $out;
        $codes = $this->missingDataCodes($pid);
        $case = !empty($r['counterCase']);
        if (isset($r['counterWhen']) && is_string($r['counterWhen']) && $r['counterWhen'] !== '') {
            $p = Logic::parse($r['counterWhen'], ModeRegistry::condOptions('counterWhen', ['arith' => true]));
            if (empty($p['ok'])) return ['state' => 'unresolved', 'why' => 'the "when" condition cannot be evaluated — no number given'] + $out;
            $limited = false;
            $on = Logic::evaluate($p['ast'], $values, Logic::BLANK_INERT, $case, $this->conditionNumbers($pid), $codes, false, $this->evaluationCharge($pid), $limited);
            if ($limited) return ['state' => 'unresolved', 'why' => self::arithLimitWhy('when') . ' — no number given'] + $out;
            if (!$on) {
                return ['state' => 'not-counted'] + $out;
            }
        }
        $dd = $this->dataDictionary($pid) ?: [];
        $read = function ($f) use ($values) {
            return isset($values[$f]) && is_scalar($values[$f]) ? (string) $values[$f] : '';
        };
        if (isset($r['counterKey']) && is_array($r['counterKey'])) {
            $out['key'] = [];
            foreach ($r['counterKey'] as $f) {
                $v = $read((string) $f);
                if (self::isMissingCode($v, $codes)) return ['state' => 'blank', 'mdc' => (string) $f] + $out;
                if (Logic::lookupTrim($v) === '') return ['state' => 'blank'] + $out;
                $out['key'][] = $v;
                $out['marks'][] = self::numberMarkOf(isset($dd[$f]) ? $dd[$f] : []);
            }
        }
        $with = [];
        foreach ((isset($r['counterWith']) && is_array($r['counterWith'])) ? $r['counterWith'] : [] as $f) {
            $v = $read((string) $f);
            if (self::isMissingCode($v, $codes)) return ['state' => 'blank', 'mdc' => (string) $f] + $out;
            $u = Scan\CounterStore::unitValue($v, $case, self::numberMarkOf(isset($dd[$f]) ? $dd[$f] : []));
            if ($u === null) return ['state' => 'blank'] + $out;
            $with[] = $u;
        }
        $scope = (isset($r['counterScope']) && is_array($r['counterScope'])) ? $r['counterScope'] : [];
        foreach ($scope as $s) {
            if ($s === 'event') $out['stratum']['event'] = (string) (int) $event_id;
            elseif ($s === 'user') {
                $u = $this->surveySave ? null : $this->currentUsername();
                // No user (a survey, a job): no counter of its own to fall into.
                if (!is_string($u) || $u === '') return ['state' => 'blank', 'why' => 'the save has no user'] + $out;
                $out['stratum']['user'] = $u;
            } elseif ($s === 'arm') {
                $e = $this->temporalShape($pid)->event($event_id);
                $out['stratum']['arm'] = is_array($e) && isset($e['arm']) ? (string) $e['arm'] : '';
            }
        }
        if ($with) $out['stratum']['with'] = $with;
        return $out;
    }

    /**
     * What one counter's answer means for this save: the number queued for
     * the field where it is blank (never over a value: text the counter did
     * not give is reported, not replaced), the module log told, the person
     * who saved told on the next page, a paused counter said.
     */
    private function counterOutcome($logMode, $ruleIndex, $field, $form, array $res, array $in, $pid, $record, $instrument, $event_id, $instance, array $place, array &$queue)
    {
        $o = $res['outcome'];
        if (!empty($res['retired'])) {
            $this->logCounter($logMode, $pid, $record, $field, 'retired', null, null, $instrument, $event_id, $instance, $form);
        }
        $why = null;
        if ($o === 'paused') {
            $why = 'the counter was started under another hashing key of the module, so it gives no number until an administrator puts that key back (the system setting log-hmac-key, from a backup)';
        } elseif ($o === 'paused-config') {
            $why = 'the counter\'s "each", "scope", "with", "key", "distinct" or "caseSensitive" changed after it gave numbers, so it gives none until they are put back — to count another way, number a new field';
        } elseif ($o === 'unsure') {
            $why = 'REDCap\'s log could not say whether this record was deleted since it was numbered, so its number was not written back';
        } elseif ($o === 'unresolved') {
            $why = 'the counter could not read the record\'s data access group — no number given';
        }
        if ($why !== null) {
            $this->logUnconfigurable($ruleIndex, [$field], $why, $instrument, $event_id, $instance);
            return;
        }
        if (!in_array($o, ['numbered', 'held', 'repeat', 'moved', 'adopted'], true)) return;
        $text = isset($res['label']) && is_string($res['label']) ? $res['label'] : null;
        $status = $res['seq'] !== null ? Scan\CounterStore::STATUS_ASSIGNED : Scan\CounterStore::STATUS_REPEAT;
        $this->counterDefMemo[$pid . '|' . $field] = 'ok';
        $this->counterEntryMemo[$pid . '|' . $field . '|' . $record . '|' . $place['event'] . '|' . $place['instance']] = [
            'seq' => $res['seq'], 'repeat_of' => $res['repeatOf'], 'status' => $status, 'label' => $text,
            'claimed_at' => 0, 'db_now' => 0, 'assigned_at' => 0,
            'stratum_key' => isset($res['stratumKey']) ? $res['stratumKey'] : null];
        // what this save found of a corrected "key": the audit reads it here
        if (!empty($res['rekeyed'])) $this->counterEntryMemo[$pid . '|' . $field . '|' . $record . '|' . $place['event'] . '|' . $place['instance']]['keyConflict'] = !empty($res['keyConflict']);
        if ($text !== null && $text !== '' && (string) $in['value'] === '') $queue[$field] = ['form' => $form, 'text' => $text];
        if (!empty($res['rekeyed'])) {
            // the "key" was corrected: the person row followed it (CounterAssigner::rekey)
            $this->logCounter($logMode, $pid, $record, $field, 'rekeyed', $res['seq'] !== null ? $res['seq'] : $res['repeatOf'], $text,
                $instrument, $event_id, $instance, $form);
        }
        if ($o === 'held') return;
        $this->logCounter($logMode, $pid, $record, $field, $o, $o === 'repeat' ? $res['repeatOf'] : $res['seq'], $text, $instrument, $event_id, $instance, $form);
        if ($o === 'numbered' || $o === 'repeat') {
            $this->noteAfterSave($pid, $record, $instrument, ['field' => $field, 'type' => 'counter',
                'reason' => $text === null ? 'repeat-blank' : $o, 'value' => (string) $text]);
        }
    }

    /**
     * Write the counter numbers of $queue into their fields of the saved
     * entry, in one REDCap::saveData, as the module (decision 6 of the
     * counter plan: also where the saver may not edit that form), with the
     * save audit kept off for the module's own write ($returnWriting). Only
     * into a context where the field's form already has a row and the field
     * is still blank; the field's own form being saved makes that row.
     * Empties $queue.
     */
    private function flushCounterWrites($logMode, $pid, $record, $instrument, $event_id, $instance, array &$queue)
    {
        if (!$queue) return;
        $writes = $queue;
        $queue = [];
        try {
            $read = [];
            foreach ($writes as $f => $w) { $read[$f] = true; $read[$w['form'] . '_complete'] = true; }
            $pk = $this->recordIdFieldOf($pid);
            if ($pk !== '') $read[$pk] = true;
            $whole = \REDCap::getData(['project_id' => $pid, 'return_format' => 'array', 'records' => [$record], 'fields' => array_keys($read)]);
            if (!is_array($whole) || !isset($whole[$record]) || !is_array($whole[$record])) {
                // a number given and never written: said, never dropped in silence (wargame 2026-12-03, D3)
                throw new \RuntimeException('the counter numbers could not be written into "' . implode('", "', array_keys($writes))
                    . '": REDCap returned no data for the record');
            }
            $contexts = self::recordContexts($whole[$record]);
            $data = [];
            foreach ($writes as $field => $w) {
                $ctx = $this->returnContext($contexts, $w['form'], $event_id, $instance, $pid);
                if ($ctx === null) continue;
                $cur = (isset($ctx['values'][$field]) && !is_array($ctx['values'][$field])) ? trim((string) $ctx['values'][$field]) : '';
                if ($cur !== '') continue;
                if ($ctx['repeatKey'] === null) $data[$record][$ctx['event_id']][$field] = $w['text'];
                else $data[$record]['repeat_instances'][$ctx['event_id']][$ctx['repeatKey']][$ctx['instance']][$field] = $w['text'];
            }
            if (!$data) return;
            $why = null;
            self::$returnWriting = true;
            try {
                $res = \REDCap::saveData($pid, 'array', $data, 'normal');
                if (is_array($res) && !empty($res['errors'])) {
                    $flat = [];
                    array_walk_recursive($res['errors'], function ($v) use (&$flat) { $flat[] = (string) $v; });
                    $why = implode('; ', $flat) ?: 'REDCap refused the save';
                }
            } catch (\Throwable $e) {
                $why = $e->getMessage();
            } finally {
                self::$returnWriting = false;
            }
            if ($why !== null) {
                $this->logAuditError($logMode, $pid, $record, $instrument,
                    new \RuntimeException('the counter numbers could not be written into "' . implode('", "', array_keys($writes)) . '": ' . $why), 'counter');
                return;
            }
            $this->refreshExistsReads($pid, $record);
        } catch (\Throwable $e) {
            self::$returnWriting = false;
            $this->logAuditError($logMode, $pid, $record, $instrument, $e, 'counter');
        }
    }

    /**
     * One module log entry for what a counter did: uvalidate-counter, with
     * the field and what happened (numbered, repeat, moved, adopted,
     * retired). The number follows the project's log mode as a value does
     * (logInvalid): in clear under "raw", as its keyed hash under "hashed",
     * not at all under "none", where the record too is its keyed hash. No
     * "key" or "with" value is written. "saver_may_edit" is 0 when the person
     * who saved may not change the form the number went into: the module
     * wrote it for them (decision 6 of the counter plan).
     */
    private function logCounter($mode, $pid, $record, $field, $outcome, $seq, $text, $instrument, $event_id, $instance, $form = null)
    {
        if ($mode === 'off') return; // the project keeps the module log empty
        try {
            $entry = [
                'field' => (string) $field,
                'outcome' => (string) $outcome,
                'instrument' => (string) $instrument,
                'event_id' => (string) $event_id,
                'instance' => (string) ($instance ?: 1),
            ];
            $shown = $text !== null && $text !== '' ? (string) $text : ($seq !== null ? (string) (int) $seq : '');
            if ($mode === 'raw') {
                if ($seq !== null) $entry['number'] = (string) (int) $seq;
                if ($shown !== '') $entry['value'] = $shown;
            } elseif ($mode !== 'none' && $shown !== '') {
                $h = $this->hashedIdentifier($pid, $shown);
                if ($h !== null) $entry['value_hmac'] = $h;
            }
            if ($mode === 'none') {
                $h = $this->hashedIdentifier($pid, (string) $record);
                if ($h !== null) $entry['record_hmac'] = $h;
                else $entry['hmac_unavailable'] = '1';
            } else {
                $entry['record'] = (string) $record;
            }
            if ($form !== null && $outcome !== 'retired' && $this->returnsBarred($pid, [(string) $field => $shown])) $entry['saver_may_edit'] = '0';
            $this->log('uvalidate-counter', $entry);
        } catch (\Throwable $e) {
            Faults::swallow($e, 'UniversalValidator::logCounter');
        }
    }

    /**
     * Read ahead the counter entries of $recordIds for the counter rules of
     * $rules (the scan reads its records in batches): one statement per
     * batch of CounterStore::ENTRIES_BATCH records instead of one per record
     * and field. findingsCounter takes them from the memo. A failed read
     * leaves the memo as it was, and findingsCounter reads each entry.
     */
    private function expectCounterEntries($pid, array $rules, array $recordIds)
    {
        $this->counterEntryMemo = [];
        $this->counterEntryLoaded = [];
        $this->counterUnitMemo = [];
        $fields = [];
        foreach ($rules as $r) {
            if (!is_array($r) || !empty($r['configError']) || ModeRegistry::modeOfType(isset($r['type']) ? (string) $r['type'] : '') !== 'counter') continue;
            foreach ((isset($r['fields']) && is_array($r['fields'])) ? $r['fields'] : [] as $f) $fields[(string) $f] = true;
        }
        if (!$fields || !$recordIds) return;
        try {
            $rows = $this->counterStore()->entries((int) $pid, array_keys($fields), array_map('strval', $recordIds));
        } catch (\Throwable $e) {
            Faults::swallow($e, 'UniversalValidator::expectCounterEntries');
            return;
        }
        $units = [];        // field => [part|unit => [part, unit]], for counterKeyConflict
        $partOf = [];       // field => true when its "key" is distinct per stratum
        foreach ($rules as $r) {
            if (!is_array($r) || !empty($r['configError']) || !isset($r['counterKey'])) continue;
            foreach ((isset($r['fields']) && is_array($r['fields'])) ? $r['fields'] : [] as $f) {
                $partOf[(string) $f] = self::counterSettings($r)['distinct'] === 'stratum';
            }
        }
        foreach ($rows as $e) {
            $this->counterEntryMemo[$pid . '|' . $e['counter'] . '|' . $e['record'] . '|' . $e['event_id'] . '|' . $e['instance']] = $e;
            if (isset($partOf[$e['counter']]) && $e['unit_key'] !== null) {
                $part = $partOf[$e['counter']] ? $e['stratum_key'] : Scan\CounterStore::NO_PART;
                $units[$e['counter']][$part . '|' . $e['unit_key']] = [$part, $e['unit_key']];
            }
        }
        foreach (array_keys($fields) as $f) foreach ($recordIds as $rec) $this->counterEntryLoaded[$pid . '|' . $f . '|' . $rec] = true;
        foreach ($units as $f => $list) {
            try {
                foreach ($this->counterStore()->unitOwners((int) $pid, (string) $f, array_values($list)) as $pu => $owner) {
                    $this->counterUnitMemo[(int) $pid . '|' . $f . '|' . $pu] = $owner;
                }
            } catch (\Throwable $e) {
                Faults::swallow($e, 'UniversalValidator::expectCounterEntries');
            }
        }
    }

    /** "pid|field|part|unit" => CounterStore::unitOwner(), read ahead by expectCounterEntries or once per request. */
    private $counterUnitMemo = [];

    /**
     * What is wrong between entry $entry and the person its "key" values name
     * now ($in['key']), as a finding reason, or null:
     *   key-changed     a numbered entry whose person row is another
     *                   entry's (that person holds another number), or a
     *                   repeat of a number that person does not hold (holds
     *                   another, or none: CounterAssigner::rekey answers the
     *                   same);
     *   holder-changed  a repeat whose person is still held by the entry
     *                   that holds the number, but that entry's own "key"
     *                   was corrected since and names someone else now: the
     *                   repeat may not be that person (CounterStore::dropUnit
     *                   kept the person for it).
     * A numbered entry whose person nobody holds yet is no conflict (the next
     * save claims them for it, CounterAssigner::rekey). This save's own
     * answer is taken when it corrected the entry's "key" ('keyConflict' in
     * the memo).
     *
     * @return string|null
     */
    private function counterKeyConflict(array $rule, $field, $pid, $record, array $place, array $entry, array $in, $secret)
    {
        if (!isset($rule['counterKey']) || !is_array($in['key'])) return null;
        if (array_key_exists('keyConflict', $entry)) return $entry['keyConflict'] ? 'key-changed' : null;
        $settings = self::counterSettings($rule);
        $unit = Scan\CounterStore::unitKey($secret, (int) $pid, (string) $field, $in['key'], $settings['caseSensitive'],
            is_array($in['marks']) ? $in['marks'] : []);
        if ($unit === null || !isset($entry['stratum_key'])) return null;
        $part = $settings['distinct'] === 'stratum' ? (string) $entry['stratum_key'] : Scan\CounterStore::NO_PART;
        $k = (int) $pid . '|' . $field . '|' . $part . '|' . $unit;
        if (!array_key_exists($k, $this->counterUnitMemo)) {
            $one = $this->counterStore()->unitOwners((int) $pid, (string) $field, [[$part, $unit]]);
            $this->counterUnitMemo[$k] = isset($one[$part . '|' . $unit]) ? $one[$part . '|' . $unit] : null;
        }
        $owner = $this->counterUnitMemo[$k];
        if ($entry['status'] === Scan\CounterStore::STATUS_REPEAT) {
            if ($owner === null || $owner['seq'] === null || $owner['seq'] !== $entry['repeat_of']) return 'key-changed';
            return ($owner['retired'] === 0 && isset($owner['owner_unit']) && $owner['owner_unit'] !== $unit) ? 'holder-changed' : null;
        }
        if ($owner === null || $owner['seq'] === null) return null;
        return ($owner['retired'] === 0 && $owner['record'] === (string) $record
            && $owner['event_id'] === (int) $place['event'] && $owner['instance'] === (int) $place['instance']) ? null : 'key-changed';
    }

    /** The entry of one place, from the memo when it was read ahead or settled by this save, else from the ledger. */
    private function counterEntryOf($pid, $field, $record, array $place)
    {
        $k = $pid . '|' . $field . '|' . $record . '|' . $place['event'] . '|' . $place['instance'];
        if (isset($this->counterEntryMemo[$k])) return $this->counterEntryMemo[$k];
        if (isset($this->counterEntryLoaded[$pid . '|' . $field . '|' . $record])) return null;
        return $this->counterStore()->entry($pid, $field, $record, $place['event'], $place['instance']);
    }

    /**
     * What counter $field's definition says without making it
     * (CounterStore::defState): null when the counter was never made, else
     * 'ok', 'paused-key' or 'paused-config'. Once per request.
     */
    private function counterDefState($pid, $field, array $rule, $secret)
    {
        $k = $pid . '|' . $field;
        if (!array_key_exists($k, $this->counterDefMemo)) {
            $this->counterDefMemo[$k] = $this->counterStore()->defState((int) $pid, (string) $field,
                Scan\CounterStore::keyPrintOf($secret), Scan\CounterStore::configPrintOf(self::counterSettings($rule)));
        }
        return $this->counterDefMemo[$k];
    }

    /**
     * Counter mode (@UVCOUNTER), for the save audit and the scan: the field
     * must hold what the ledger gave this entry. Findings:
     *   unwritten          the ledger holds a number and the field is blank
     *   differs            the field holds something else: a hand-typed or
     *                      imported number, a Missing Data Code, or text in
     *                      a counted entry the counter never numbered
     *   not-numbered       the entry counts ("when" holds, "key" and "with"
     *                      are filled in), its field is blank, and the
     *                      ledger holds no number for it
     *   no-longer-counted  the entry holds its number, and "when" no
     *                      longer holds for it
     *   key-changed        with "key": the person the entry's "key" values
     *                      name now holds another number than the entry
     *                      (its "key" was corrected after it was numbered:
     *                      one person, two numbers; counterKeyConflict)
     *   holder-changed     with "key": a repeat whose number's holder had
     *                      its own "key" corrected since, so the repeat may
     *                      not be that person (counterKeyConflict)
     * A claim younger than CounterAssigner::STALE_CLAIM_SECONDS is a save
     * numbering it right now, and no finding. A voided or retired entry is
     * not counted again. A paused counter, and a ledger that cannot be read,
     * are rule problems rather than findings. The entry comes from the memo
     * when the scan read it ahead (expectCounterEntries) or this save
     * settled it (counterOutcome).
     */
    private function findingsCounter(array $rule, $type, array $values, array $dupes, $onForm, $project_id, $record, $event_id, array $resolution, array $meta = [])
    {
        $out = ['invalid' => [], 'unconfigurable' => []];
        $instance = isset($meta['instance']) ? max(1, (int) $meta['instance']) : 1;
        $dd = $this->dataDictionary($project_id) ?: [];
        $secret = $this->hmacKey();
        if (!is_string($secret) || strlen($secret) < Scan\CounterStore::SECRET_MIN) {
            $out['unconfigurable'][] = ['fields' => $rule['fields'], 'why' => 'the module has no hashing key, so the counter ledger cannot be read — field not checked'];
            return $out;
        }
        foreach ($rule['fields'] as $field) {
            $field = (string) $field;
            if (isset($dupes[$field])) continue;
            if ($onForm !== null && !isset($onForm[$field])) continue;
            if (!isset($dd[$field]['form_name'])) continue;
            $form = (string) $dd[$field]['form_name'];
            $place = $this->counterPlace($rule, $field, $form, $project_id, $form, $event_id, $instance, null);
            if ($place === null) continue;
            $cur = isset($values[$field]) && is_scalar($values[$field]) ? trim((string) $values[$field]) : '';
            $finding = ['field' => $field, 'value' => $cur, 'algo' => 'counter', 'type' => 'counter'];
            try {
                $state = $this->counterDefState($project_id, $field, $rule, $secret);
                if ($state === 'paused-key' || $state === 'paused-config') {
                    $out['unconfigurable'][] = ['fields' => [$field], 'why' => $state === 'paused-key'
                        ? 'the counter was started under another hashing key of the module, so it gives no number until that key is put back — field not checked'
                        : 'the counter\'s settings changed after it gave numbers, so it gives none until they are put back — field not checked'];
                    continue;
                }
                $entry = $state === null ? null : $this->counterEntryOf($project_id, $field, $record, $place);
            } catch (\Throwable $e) {
                $out['unconfigurable'][] = ['fields' => [$field], 'why' => 'the counter ledger could not be read (' . get_class($e) . ') — field not checked'];
                continue;
            }
            $refsOk = true;
            foreach (ModeRegistry::refFields($rule) as $f) {
                if ((isset($resolution[$f]) ? $resolution[$f] : 'ok') !== 'ok') { $refsOk = $f; break; }
            }
            if ($entry !== null && in_array($entry['status'], [Scan\CounterStore::STATUS_ASSIGNED, Scan\CounterStore::STATUS_REPEAT], true)) {
                // Trimmed, as the field is read: a label written before labels were
                // trimmed (a "format" that began or ended with a space) still matches.
                $want = $entry['label'] !== null ? trim((string) $entry['label'])
                    : ($entry['status'] === Scan\CounterStore::STATUS_ASSIGNED ? (string) (int) $entry['seq'] : '');
                if ($cur !== $want) {
                    $out['invalid'][] = $finding + ['reason' => $cur === '' ? 'unwritten' : 'differs'];
                    continue;
                }
                if ($refsOk === true) {
                    $assigned = $entry['status'] === Scan\CounterStore::STATUS_ASSIGNED;
                    $in = $this->counterInputs($rule, $field, $form, $project_id, $record, $event_id, $instance, $values);
                    if ($assigned && $in['state'] === 'not-counted') $out['invalid'][] = $finding + ['reason' => 'no-longer-counted'];
                    elseif ($assigned && $in['state'] === 'unresolved') $out['unconfigurable'][] = ['fields' => [$field], 'why' => $in['why']];
                    elseif ($in['state'] === 'counted'
                            && ($why = $this->counterKeyConflict($rule, $field, $project_id, $record, $place, $entry, $in, $secret)) !== null) {
                        $out['invalid'][] = $finding + ['reason' => $why];
                    }
                }
                continue;
            }
            if ($entry !== null && $entry['status'] === Scan\CounterStore::STATUS_CLAIMING
                    && $entry['db_now'] - $entry['claimed_at'] < Scan\CounterAssigner::STALE_CLAIM_SECONDS) continue;
            if ($entry !== null && $entry['status'] !== Scan\CounterStore::STATUS_CLAIMING) continue;
            if ($refsOk !== true) {
                $out['unconfigurable'][] = ['fields' => [$field], 'why' => 'the counter ' . self::resolutionProblem($resolution[$refsOk], $refsOk) . ' — field not checked'];
                continue;
            }
            $in = $this->counterInputs($rule, $field, $form, $project_id, $record, $event_id, $instance, $values);
            if ($in['state'] === 'counted') {
                $out['invalid'][] = $finding + ['reason' => $cur === '' ? 'not-numbered' : 'differs'];
            } elseif ($in['state'] === 'unresolved') {
                // a "when" that could not be worked out: a rule problem, never a silent pass
                $out['unconfigurable'][] = ['fields' => [$field], 'why' => $in['why']];
            } elseif ($in['state'] === 'blank' && $in['mdc'] !== null) {
                $out['unconfigurable'][] = ['fields' => [$field], 'why' => 'the counter\'s "' . (in_array($in['mdc'], (array) ($rule['counterKey'] ?? []), true) ? 'key' : 'with')
                    . '" field "' . $in['mdc'] . '" holds a Missing Data Code, so this entry is not counted'];
            }
        }
        return $out;
    }

    /**
     * The first of $tags, or of the JUSTIFY_FILLED_FAMILIES (MyCap's and
     * others), that annotation $raw holds, as written, or null: the tags
     * with which REDCap or an app fills a field in itself. The raw text is
     * read, so a tag written inside another tag's value is found too
     * (JUS-4); callers say when it was found only there.
     */
    private static function fillTagIn($raw, array $tags)
    {
        $filled = implode('|', array_map(function ($t) { return preg_quote($t, '/'); }, $tags));
        $families = implode('|', array_map(function ($t) { return preg_quote($t, '/') . '[A-Z0-9-]*[A-Z0-9]'; }, self::JUSTIFY_FILLED_FAMILIES));
        if (preg_match('/@(' . $families . '|' . $filled . ')(?![\w-])/i', $raw, $m)) {
            return $m[1];
        }
        return null;
    }

    /**
     * @UVJUSTIFY "field" hook: the reason cannot be the field itself.
     */
    private function annotateJustifyField(array $frag, $name, array $meta, $pid)
    {
        if (isset($frag['justifyReason']) && $frag['justifyReason'] === $name) {
            return ['error' => '"reason" names this field itself — name the field where the reason is written, e.g. "[' . $name . '_reason]".',
                '_tag' => AnnotationRules::TAG_JUSTIFY];
        }
        return $frag;
    }

    /**
     * @UVJUSTIFY "dictionary" hook: the reason field must exist, sit on the
     * same form as the field, so the reason is given where the value is, and
     * take a reason: a Text or Notes field, a dropdown, radio or SQL field.
     * It must also be a field only the person fills in, since any value in it
     * stands for every broken value of the field: not the record ID field,
     * not one REDCap fills in itself (JUSTIFY_FILLED_TAGS), not a read-only
     * one, not one @HIDDEN, @HIDDEN-FORM or @HIDDEN-SURVEY hides on a form or
     * a survey, since a hidden row gives no reason on the page (@HIDDEN-APP
     * and -PDF are allowed), not one with a @UVJUSTIFY of its own, which would let two
     * fields stand for each other, and not a write-once one, since a reason
     * must be cleared when the value changes for another reason. On a survey
     * that shows one section per page it must be on the page of the field
     * (justifyAcrossPages, which runs after every other refusal). Nor a field
     * whose widget keeps its own copy of the text (JUS-2): the rich text
     * editor (@RICHTEXT) writes its copy into the field after the save guard
     * has read it, and saves markup such as "<p>&nbsp;</p>" for an empty box,
     * which would count as a reason; an ontology search box (BioPortal, FHIR)
     * does the same with its pick.
     *
     * The module's own tags are read as its parser reads them: a tag name
     * inside another tag's value is text (AnnotationRules::maskValues).
     * REDCap's tags are looked for in the annotation as written (JUS-4):
     * REDCap finds an action tag wherever its name stands, also inside
     * another tag's quoted value or an @IF, so "@CHARLIMIT=' @DEFAULT=..'"
     * may still fill the field. A field another rule returns a value to is
     * refused in applyJustify, which sees every rule.
     */
    private function annotateJustifyDictionary(array $frag, $name, $types, $choices, $pid = null)
    {
        $reason = isset($frag['justifyReason']) ? (string) $frag['justifyReason'] : '';
        $dd = $this->dataDictionary($pid) ?: [];
        if ($reason === '' || !$dd) return $frag;
        $err = function ($why) { return ['error' => $why, '_tag' => AnnotationRules::TAG_JUSTIFY]; };
        if (!isset($dd[$reason])) return $err('"reason" names "[' . $reason . ']", which is not a field of this project.');
        $form = isset($dd[$name]['form_name']) ? (string) $dd[$name]['form_name'] : '';
        $there = isset($dd[$reason]['form_name']) ? (string) $dd[$reason]['form_name'] : '';
        if ($form !== $there) {
            return $err('"reason" names "[' . $reason . ']", which is on the form "' . $there . '", not on "' . $form
                . '" with this field — the reason is given on the form where the value is entered.');
        }
        $type = isset($dd[$reason]['field_type']) ? (string) $dd[$reason]['field_type'] : '';
        if (!in_array($type, self::JUSTIFY_REASON_TYPES, true)) {
            return $err('"reason" names "[' . $reason . ']", a "' . $type . '" field — the reason is written in a Text or Notes field, or picked in a dropdown, radio or SQL field.');
        }
        if ($reason === $this->recordIdFieldOf($pid)) {
            return $err('"reason" names "[' . $reason . ']", the record ID field — it is never blank, so it would release every broken value; name a field the person fills in.');
        }
        $raw = isset($dd[$reason]['field_annotation']) ? (string) $dd[$reason]['field_annotation'] : '';
        $ann = AnnotationRules::maskValues($raw);
        // a REDCap tag found only inside another tag's value is named as such
        $inValue = function ($tag) use ($ann) {
            return preg_match('/@' . preg_quote($tag, '/') . '(?![\w-])/i', $ann) ? ''
                : ' (inside another tag\'s value, where REDCap may still read it)';
        };
        $tag = self::fillTagIn($raw, self::JUSTIFY_FILLED_TAGS);
        if ($tag !== null) {
            return $err('"reason" names "[' . $reason . ']", which has @' . strtoupper($tag) . $inValue($tag)
                . ' — REDCap fills it in, so it would hold a reason nobody wrote; name a field the person fills in.');
        }
        if (preg_match('/@(READONLY(?:-[A-Z]+)?)(?![\w-])/i', $raw, $m)) {
            return $err('"reason" names "[' . $reason . ']", which has @' . strtoupper($m[1]) . $inValue($m[1])
                . ' — the person cannot write a reason there; name a field the person fills in.');
        }
        if (preg_match('/@RICHTEXT(?![\w-])/i', $raw)) {
            return $err('"reason" names "[' . $reason . ']", which has @RICHTEXT' . $inValue('RICHTEXT')
                . ' — the rich text editor keeps its own copy of the text and saves markup for an empty box, which would count as a reason; name a plain Text or Notes field.');
        }
        // A Text field's choices hold "SERVICE:CATEGORY" when it searches an
        // ontology (BIOPORTAL:, FHIR: and any other service REDCap adds).
        $service = isset($dd[$reason]['select_choices_or_calculations']) ? ltrim((string) $dd[$reason]['select_choices_or_calculations']) : '';
        if ($type === 'text' && preg_match('/^[A-Za-z][A-Za-z0-9_-]*:/', $service)) {
            return $err('"reason" names "[' . $reason . ']", which searches an ontology'
                . ' — its search box keeps its own text and writes its pick into the field after the save was judged; name a plain Text or Notes field.');
        }
        /* @HIDDEN-FORM and @HIDDEN-SURVEY too (J3A-6): where the row is
           hidden the note and the save would ask for a reason the person
           cannot write, and a reason saved elsewhere gives none there, since
           a hidden row gives no reason on the page. @HIDDEN-APP and
           @HIDDEN-PDF hide nothing on a form or a survey. */
        if (preg_match('/@HIDDEN(-FORM|-SURVEY)?(?![\w-])/i', $raw, $m)) {
            $where = !isset($m[1]) || $m[1] === '' ? 'on every page' : (strtoupper($m[1]) === '-FORM' ? 'on the data entry form' : 'on the survey');
            $tag = 'HIDDEN' . (isset($m[1]) ? strtoupper($m[1]) : '');
            return $err('"reason" names "[' . $reason . ']", which has @' . $tag . $inValue($tag)
                . ' — the field is hidden ' . $where . ', so the person cannot write a reason there; name a field the person fills in.');
        }
        if (preg_match('/' . preg_quote(AnnotationRules::TAG_JUSTIFY, '/') . '(?![\w-])/i', $ann)) {
            return $err('"reason" names "[' . $reason . ']", which carries ' . AnnotationRules::TAG_JUSTIFY
                . ' itself — the two fields could stand for each other; name a field that only holds the reason.');
        }
        if (preg_match('/' . preg_quote(AnnotationRules::TAG_WRITEONCE, '/') . '(?![\w-])/i', $ann)) {
            return $err('"reason" names "[' . $reason . ']", which carries ' . AnnotationRules::TAG_WRITEONCE
                . ' — a saved reason could not be cleared when the value changes for another reason; name a field the person can clear.');
        }
        if (preg_match('/' . preg_quote(AnnotationRules::TAG_COUNTER, '/') . '(?![\w-])/i', $ann)) {
            return $err('"reason" names "[' . $reason . ']", which carries ' . AnnotationRules::TAG_COUNTER
                . ' — the module writes a number there, so it would release every broken value; name a field the person fills in.');
        }
        return $frag;
    }

    /**
     * @UVJUSTIFY "page" hook (JUS-1): the fields whose saved reason is older
     * than their saved value (reasonOlderThanValue) go to the page as the
     * rule's justifyStale, so the page asks for a new reason where the audit
     * and the scan call the finding open. The log is read only for a saved
     * record whose reason field holds a reason. Values that cannot be read
     * add nothing: the page then goes by what it sees.
     */
    private function pageJustify(array $rules, $pid, $context, $record, $instrument, $event_id, $repeat_instance)
    {
        if ($record === null || $record === '' || $pid === null) return $rules;   // a new record: no reason saved yet
        $mine = [];
        $read = [];
        foreach ($rules as $i => $r) {
            if (!is_array($r) || !empty($r['configError']) || ModeRegistry::modeOfType(isset($r['type']) ? $r['type'] : '') !== 'justify') continue;
            if (!isset($r['justifyReason']) || !is_string($r['justifyReason']) || $r['justifyReason'] === '') continue;
            $mine[] = $i;
            $read[$r['justifyReason']] = true;
        }
        if (!$mine) return $rules;
        $resolution = [];
        try {
            $values = $this->readValues($pid, $record, array_keys($read), $event_id, $instrument, $repeat_instance, true, $resolution);
            $codes = $this->missingDataCodes($pid);
        } catch (\Throwable $e) {
            return $rules;
        }
        foreach ($mine as $i) {
            $why = $rules[$i]['justifyReason'];
            if ((isset($resolution[$why]) ? $resolution[$why] : 'ok') !== 'ok') continue;
            if (!isset($values[$why]) || !Logic::reasonGiven($values[$why], $codes)) continue;
            $stale = [];
            foreach ((isset($rules[$i]['fields']) && is_array($rules[$i]['fields'])) ? $rules[$i]['fields'] : [] as $f) {
                if ($this->reasonOlderThanValue($pid, $record, $event_id, $repeat_instance ?: 1, (string) $f, $why)) $stale[] = (string) $f;
            }
            if ($stale) $rules[$i]['justifyStale'] = $stale;
        }
        return $rules;
    }

    /** The field types a @UVJUSTIFY reason may be (annotateJustifyDictionary). */
    const JUSTIFY_REASON_TYPES = ['text', 'notes', 'dropdown', 'radio', 'sql'];

    /**
     * The action tags with which REDCap fills a field in itself, so it never
     * holds a reason (annotateJustifyDictionary). Add a tag here to refuse it.
     * @UVWRITEONCE's lockReadsLate keeps a shorter list on purpose: the page
     * takes the values lockReads compares after REDCap's start-up, so it
     * leaves out only the tags REDCap fills later (@LATITUDE, @LONGITUDE).
     */
    const JUSTIFY_FILLED_TAGS = ['CALCTEXT', 'CALCDATE', 'DEFAULT', 'SETVALUE', 'PREFILL',
        'NOW-SERVER', 'NOW-UTC', 'NOW', 'TODAY-SERVER', 'TODAY-UTC', 'TODAY',
        'APPUSERNAME-APP', 'USERNAME', 'LATITUDE', 'LONGITUDE', 'DOWNLOAD-COUNT',
        'LANGUAGE-CURRENT-FORM', 'LANGUAGE-CURRENT-SURVEY'];

    /**
     * Families of such tags, by the start of their name: every tag of the
     * family is refused, also one a later REDCap adds. MyCap writes the
     * participant's code, join date and time zone into @MC-PARTICIPANT-*
     * fields and a task's dates, status and result into @MC-TASK-* fields
     * (JUS-4). The @MC-FIELD-* tags only pick how MyCap draws a field.
     */
    const JUSTIFY_FILLED_FAMILIES = ['MC-PARTICIPANT-', 'MC-TASK-'];

    /**
     * Justify mode (@UVJUSTIFY) finds nothing of its own: it marks the
     * findings of the field's other rules (markJustified).
     */
    private function findingsJustify(array $rule, $type, array $values, array $dupes, $onForm, $project_id, $record, $event_id, array $resolution, array $meta = [])
    {
        return ['invalid' => [], 'unconfigurable' => []];
    }

    // ---- @UVCONFIRM ----------------------------------------------------------

    /**
     * The field a @UVCONFIRM rule confirms (its "of"), read from the rule or,
     * on a field with several such tags, from its first branch (php/modes.json
     * uniformBranchKeys keeps every branch on one "of"); null when there is
     * none.
     */
    private static function confirmOfOf(array $r)
    {
        foreach (array_merge([$r], (isset($r['branches']) && is_array($r['branches'])) ? $r['branches'] : []) as $n) {
            if (is_array($n) && isset($n['confirmOf'][0]) && is_string($n['confirmOf'][0]) && $n['confirmOf'][0] !== '') return $n['confirmOf'][0];
        }
        return null;
    }

    /** What Logic::confirmVerdict needs of a (flat) @UVCONFIRM rule. */
    private static function confirmSpec(array $r)
    {
        return ['mark' => isset($r['confirmMark']) ? $r['confirmMark'] : null,
                'caseSensitive' => !empty($r['caseSensitive']),
                'digits' => (isset($r['confirmCompare']) ? $r['confirmCompare'] : null) === 'digits'];
    }

    /** The text validations whose entries @UVCONFIRM compares as numbers. */
    const CONFIRM_NUMBER_VALIDATIONS = '/^(?:int|integer|float|number(?:_[1-9]dp)?(?:_comma_decimal)?)$/D';

    /**
     * @UVCONFIRM "field" hook: "of" cannot name the field itself, and the
     * "when" may read neither entry. A condition on the second entry turns
     * the check off as soon as something is typed there ("[phone2]=''"),
     * and one on the first decides from the very value being confirmed.
     */
    private function annotateConfirmField(array $frag, $name, array $meta, $pid)
    {
        $of = self::confirmOfOf($frag);
        if ($of === $name) {
            return ['error' => '"of" names this field itself — put ' . AnnotationRules::TAG_CONFIRM . ' on a second field where the value is typed again, e.g. '
                . AnnotationRules::TAG_CONFIRM . '=[' . $name . '] on "' . $name . '_confirm".', '_tag' => AnnotationRules::TAG_CONFIRM];
        }
        if (isset($frag['when']) && is_string($frag['when']) && $frag['when'] !== '') {
            $p = Logic::parse($frag['when'], ModeRegistry::condOptions('when', ['arith' => true]));
            foreach (!empty($p['ok']) ? Logic::referencedFields($p['ast']) : [] as $ref) {
                $f = (string) $ref[0];
                if ($f !== $name && $f !== $of) continue;
                return ['error' => '"when" reads [' . $f . '], ' . ($f === $name ? 'the second entry' : 'the first entry')
                    . ' — a condition on either entry turns the comparison on or off by the values being compared; base it on another field.',
                    '_tag' => AnnotationRules::TAG_CONFIRM];
            }
        }
        return $frag;
    }

    /**
     * @UVCONFIRM "dictionary" hook: the field "of" names must exist, be a
     * Text field on the same form (so in the same event, and repeating with
     * it or not at all) and carry the same validation, so the two entries
     * are typed and compared alike. A number validation makes the entries
     * compare as numbers (confirmMark point or comma), and then "compare":
     * "digits" is refused. A field marked Identifier needs its second entry
     * marked too, or an export that leaves identifiers out still carries the
     * copy. Both fields must be typed by the person (confirmFieldProblem),
     * and nothing around this field may show the first entry: its label,
     * note, section header or @PLACEHOLDER piping "of", or a field REDCap
     * works out from it (confirmEchoes; the page hides those, named in
     * confirmEcho, while it hides the first entry). Whether each field is
     * confirmed once, whether a save writes either, and whether both are on
     * one survey page is asked once every rule is known (confirmPairs).
     */
    private function annotateConfirmDictionary(array $frag, $name, $types, $choices, $pid = null)
    {
        $of = self::confirmOfOf($frag);
        $dd = $this->dataDictionary($pid) ?: [];
        if ($of === null || !$dd || !isset($dd[$name])) return $frag;
        $tag = AnnotationRules::TAG_CONFIRM;
        $err = function ($why) use ($tag) { return ['error' => $why, '_tag' => $tag]; };
        $ofRef = '"of" names "[' . $of . ']"';
        if (!isset($dd[$of])) return $err($ofRef . ', which is not a field of this project.');
        $type = isset($dd[$of]['field_type']) ? (string) $dd[$of]['field_type'] : '';
        if ($type !== 'text') return $err($ofRef . ', a "' . $type . '" field — ' . $tag . ' compares two Text fields.');
        $form = isset($dd[$name]['form_name']) ? (string) $dd[$name]['form_name'] : '';
        $there = isset($dd[$of]['form_name']) ? (string) $dd[$of]['form_name'] : '';
        if ($form !== $there) {
            return $err($ofRef . ', which is on the form "' . $there . '", not on "' . $form
                . '" with this field — the two entries are typed on one form.');
        }
        $pk = $this->recordIdFieldOf($pid);
        foreach ([$of => $ofRef . ', the record ID field', $name => 'this field is the record ID field'] as $f => $what) {
            if ($f === $pk) return $err($what . ' — the record ID is given before the form opens and cannot be typed again there.');
        }
        $va = self::validationOf($dd[$of]);
        $vb = self::validationOf($dd[$name]);
        if ($va !== $vb) {
            return $err($ofRef . ', which has ' . ($va === '' ? 'no validation' : 'the validation "' . $va . '"')
                . ', and this field has ' . ($vb === '' ? 'none' : '"' . $vb . '"')
                . ' — give both the same validation, so the two entries are typed and compared alike.');
        }
        unset($frag['confirmMark']);
        if (preg_match(self::CONFIRM_NUMBER_VALIDATIONS, $va)) {
            if ((isset($frag['confirmCompare']) ? $frag['confirmCompare'] : null) === 'digits') {
                return $err('"compare":"digits" compares only the digits of a text, such as a phone number typed with spaces or dashes; "['
                    . $of . ']" has the number validation "' . $va . '", so its entries are compared as numbers — leave "compare" out.');
            }
            $frag['confirmMark'] = substr($va, -strlen('_comma_decimal')) === '_comma_decimal' ? 'comma' : 'point';
        }
        $marked = function ($f) use ($dd) { return strtolower(trim(isset($dd[$f]['identifier']) ? (string) $dd[$f]['identifier'] : '')) === 'y'; };
        if ($marked($of) && !$marked($name)) {
            return $err($ofRef . ', which is marked Identifier, and this field is not — mark this field Identifier too,'
                . ' or an export that leaves identifiers out would still carry the second entry.');
        }
        foreach ([$name => 'this field', $of => '"of" field "[' . $of . ']"'] as $f => $who) {
            $why = self::confirmFieldProblem($dd[$f], $who);
            if ($why !== null) return $err($why);
        }
        // the fields on this form that REDCap works out from the first entry
        // and shows; the page hides them while it hides the first entry
        unset($frag['confirmEcho']);
        $echoes = self::confirmEchoes($dd, $form, $of, $name);
        if ($echoes) $frag['confirmEcho'] = $echoes;
        $shown = array_merge([$of], $echoes);
        $pipe = '/\[(' . implode('|', array_map(function ($f) { return preg_quote($f, '/'); }, $shown)) . ')(?=[\]:(])/';
        $what = function ($f) use ($of) {
            return '"[' . $f . ']"' . ($f === $of ? '' : ' (worked out from "[' . $of . ']")');
        };
        $where = ['field_label' => 'label', 'field_note' => 'field note', 'section_header' => 'section header'];
        foreach ($where as $col => $words) {
            if (isset($dd[$name][$col]) && preg_match($pipe, (string) $dd[$name][$col], $pm)) {
                return $err('this field\'s ' . $words . ' pipes ' . $what($pm[1]) . ' — it would show the first entry beside the box where it is typed again; take the piping out.');
            }
        }
        // @PLACEHOLDER='...' or "...": REDCap pipes into the text it shows in the empty box
        $raw = isset($dd[$name]['field_annotation']) ? (string) $dd[$name]['field_annotation'] : '';
        if (stripos($raw, '@PLACEHOLDER') !== false && preg_match_all('/@PLACEHOLDER\s*=\s*(["\'])(.*?)\1/is', $raw, $mm)) {
            foreach ($mm[2] as $text) {
                if (preg_match($pipe, $text, $pm)) {
                    return $err('this field\'s @PLACEHOLDER pipes ' . $what($pm[1]) . ' — it would show the first entry in the box where it is typed again; take the piping out.');
                }
            }
        }
        return $frag;
    }

    /**
     * The fields on $form, other than the pair, whose shown value REDCap
     * works out from the first entry $of: a calc field whose equation reads
     * it, a @CALCTEXT or @CALCDATE whose expression reads it, a @DEFAULT,
     * @SETVALUE or @PREFILL whose text pipes it, and, in turn, any such field
     * that reads one of those. REDCap recalculates the calcs as the first
     * entry is typed, so they would show it while its box is hidden; the
     * page hides them with it (confirmEcho). Reads are looked for in those
     * expressions only, not in the rest of the annotation. In dictionary
     * order, each once.
     *
     * @return string[]
     */
    private static function confirmEchoes(array $dd, $form, $of, $name)
    {
        $reads = [];
        foreach ($dd as $g => $meta) {
            $g = (string) $g;
            if ($g === $name || $g === $of || !is_array($meta)) continue;
            if ((isset($meta['form_name']) ? (string) $meta['form_name'] : '') !== $form) continue;
            $text = '';
            if ((isset($meta['field_type']) ? (string) $meta['field_type'] : '') === 'calc') {
                $text .= ' ' . (isset($meta['select_choices_or_calculations']) ? (string) $meta['select_choices_or_calculations'] : '');
            }
            $ann = isset($meta['field_annotation']) ? (string) $meta['field_annotation'] : '';
            if ($ann !== '' && preg_match('/@(?:CALCTEXT|CALCDATE|DEFAULT|SETVALUE|PREFILL)(?![\w-])/i', $ann)) {
                foreach (self::annotationTags($ann, ['CALCTEXT', 'CALCDATE']) as $t) $text .= ' ' . (string) $t[1];
                if (preg_match_all('/@(?:DEFAULT|SETVALUE|PREFILL)\s*=\s*(["\'])(.*?)\1/is', $ann, $vm)) $text .= ' ' . implode(' ', $vm[2]);
            }
            if (strpos($text, '[') === false) continue;
            if (preg_match_all('/\[([a-z][a-z0-9_]*)(?=[\]:(])/', $text, $m)) $reads[$g] = array_unique($m[1]);
        }
        $echo = [$of => true];
        $out = [];
        do {
            $grew = false;
            foreach ($reads as $g => $refs) {
                if (isset($echo[$g])) continue;
                foreach ($refs as $r) {
                    if (!isset($echo[$r])) continue;
                    $echo[$g] = true;
                    $out[] = $g;
                    $grew = true;
                    break;
                }
            }
        } while ($grew);
        $order = array_flip(array_map('strval', array_keys($dd)));
        usort($out, function ($x, $y) use ($order) { return $order[$x] - $order[$y]; });
        return $out;
    }

    /**
     * Why a field cannot hold one of the two entries of a @UVCONFIRM pair
     * ($who names it in the refusal), or null: the person must type it. Not
     * a field REDCap or an app fills in itself (JUSTIFY_FILLED_TAGS and
     * families), a read-only one, one @HIDDEN, @HIDDEN-FORM, @HIDDEN-SURVEY or
     * @HIDDEN-APP hides (@HIDDEN-PDF hides nothing on a page, and is allowed),
     * one that searches an ontology (its search box writes its pick
     * into the field), one the module numbers (@UVCOUNTER), nor one locked
     * after its first save (@UVWRITEONCE), since a slip in either entry
     * could not be put right. @PASSWORDMASK is allowed. REDCap's tags are
     * looked for in the annotation as written, the module's own as its
     * parser reads them, as annotateJustifyDictionary reads them.
     */
    private static function confirmFieldProblem(array $meta, $who)
    {
        $raw = isset($meta['field_annotation']) ? (string) $meta['field_annotation'] : '';
        $ann = AnnotationRules::maskValues($raw);
        $inValue = function ($t) use ($ann) {
            return preg_match('/@' . preg_quote($t, '/') . '(?![\w-])/i', $ann) ? ''
                : ' (inside another tag\'s value, where REDCap may still read it)';
        };
        $t = self::fillTagIn($raw, self::JUSTIFY_FILLED_TAGS);
        if ($t !== null) return $who . ' has @' . strtoupper($t) . $inValue($t) . ' — REDCap fills it in, so it is no entry the person typed.';
        if (preg_match('/@(READONLY(?:-[A-Z]+)?)(?![\w-])/i', $raw, $m)) {
            return $who . ' has @' . strtoupper($m[1]) . $inValue($m[1]) . ' — the person cannot type there.';
        }
        if (preg_match('/@HIDDEN(-FORM|-SURVEY|-APP)?(?![\w-])/i', $raw, $m)) {
            $t = 'HIDDEN' . (isset($m[1]) ? strtoupper($m[1]) : '');
            return $who . ' has @' . $t . $inValue($t) . ' — the person cannot type an entry into a hidden field.';
        }
        $enum = isset($meta['select_choices_or_calculations']) ? ltrim((string) $meta['select_choices_or_calculations']) : '';
        if (preg_match('/^[A-Za-z][A-Za-z0-9_-]*:/', $enum)) {
            return $who . ' searches an ontology — its search box writes its pick into the field, so it is no entry the person typed.';
        }
        foreach ([AnnotationRules::TAG_COUNTER => 'the module writes a number there, so it is no entry the person typed',
                  AnnotationRules::TAG_WRITEONCE => 'it is locked after its first save, so a slip in either entry could not be put right'] as $mt => $why) {
            if (preg_match('/' . preg_quote($mt, '/') . '(?![\w-])/i', $ann)) return $who . ' carries ' . $mt . ' — ' . $why . '.';
        }
        return null;
    }

    /**
     * @UVCONFIRM across the project, once every rule is known. A field is
     * confirmed by one field only, and only by a first entry: each field of
     * a live confirm rule is refused when another field confirms the same
     * "of", when its "of" is itself a second entry (has a confirm rule of
     * its own), or when the two are on different pages of a survey that
     * shows one section per page (surveyPageNumbers), where the second could
     * never be judged on the page. Each refused field gets a rule of its own
     * carrying its refusal, as justifyAcrossPages splits one. The fields of
     * one rule all name the same "of", so a rule with two or more fields is
     * refused whole (each confirms what the others confirm), and a rule with
     * one field is kept or refused whole; no rule keeps part of its fields.
     * A field another rule returns a value to needs no check here: the
     * returning rule refuses a target that can be typed into, and the
     * @READONLY it asks for is refused by confirmFieldProblem.
     */
    private function confirmPairs(array $rules, $pid)
    {
        $byOf = [];         // "of" => the fields that confirm it
        $confirming = [];   // field => the "of" it confirms
        foreach ($rules as $r) {
            if (!is_array($r) || !empty($r['configError'])) continue;
            if (ModeRegistry::modeOfType(isset($r['type']) ? $r['type'] : '') !== 'confirm') continue;
            $of = self::confirmOfOf($r);
            if ($of === null) continue;
            foreach ((isset($r['fields']) && is_array($r['fields'])) ? $r['fields'] : [] as $f) {
                $byOf[$of][] = (string) $f;
                $confirming[(string) $f] = $of;
            }
        }
        if (!$byOf) return $rules;
        $dd = $this->dataDictionary($pid) ?: [];
        $pagesOf = [];
        $split = [];
        foreach ($rules as $i => $r) {
            if (!is_array($r) || !empty($r['configError']) || ModeRegistry::modeOfType(isset($r['type']) ? $r['type'] : '') !== 'confirm') continue;
            $of = self::confirmOfOf($r);
            if ($of === null) continue;
            $fields = isset($r['fields']) && is_array($r['fields']) ? $r['fields'] : [];
            $mine = [];
            foreach ($fields as $f) {
                $f = (string) $f;
                $others = array_values(array_diff($byOf[$of], [$f]));
                $why = null;
                if ($others) {
                    $why = '"of" names "[' . $of . ']", which ' . (count($others) === 1 ? 'the field "' . $others[0] . '" confirms' : 'the fields "' . implode('", "', $others) . '" confirm')
                        . ' too — keep one ' . AnnotationRules::TAG_CONFIRM . ' for each first entry.';
                } elseif (isset($confirming[$of])) {
                    $why = '"of" names "[' . $of . ']", which is itself a second entry (it confirms "[' . $confirming[$of] . ']") — name the first entry.';
                } else {
                    $form = isset($dd[$f]['form_name']) ? (string) $dd[$f]['form_name'] : '';
                    if ($form !== '' && !isset($pagesOf[$form])) $pagesOf[$form] = $this->surveyPageNumbers($pid, $form);
                    $p = $form === '' ? [] : $pagesOf[$form];
                    if (isset($p[$f], $p[$of]) && $p[$f] !== $p[$of]) {
                        $why = '"of" names "[' . $of . ']", which is on page ' . $p[$of] . ' of the survey "' . $form . '", not on page ' . $p[$f]
                            . ' with this field — the survey shows one section per page, and both entries are typed on one page; put both fields in one section.';
                    }
                }
                if ($why === null) continue;
                $mine[] = array_merge($r, ['fields' => [$f], 'configError' => AnnotationRules::TAG_CONFIRM . ' on "' . $f . '": ' . $why]);
            }
            if (!$mine) continue;
            $rules[$i] = array_shift($mine);
            foreach ($mine as $x) $split[] = $x;
        }
        foreach ($split as $x) $rules[] = $x;
        return $rules;
    }

    /**
     * Confirm mode (@UVCONFIRM): the field holds the second entry of the
     * value saved in its "of" field, and the two must be equal
     * (Logic::confirmVerdict, with the rule's compare, case and number mark).
     * A first entry with no second is "missing", any other difference
     * "differs"; nothing is found while the first is blank and the second is
     * blank or a Missing Data Code, or the first holds a code and the second
     * is blank or the same code. A pair whose row REDCap's branching logic
     * hides, either field's, is not judged, as on the page; a branching
     * logic the module cannot read the way REDCap does makes the pair a rule
     * problem (branchingShows), and so do Missing Data Codes that could not
     * be read, since a code would then read as a value. An "of" that this
     * context could not read is a rule problem, never a finding. The module
     * never changes either value.
     */
    private function findingsConfirm(array $rule, $type, array $values, array $dupes, $onForm, $project_id, $record, $event_id, array $resolution, array $meta = [])
    {
        $out = ['invalid' => [], 'unconfigurable' => []];
        $of = self::confirmOfOf($rule);
        if ($of === null) return $out;
        $state = isset($resolution[$of]) ? $resolution[$of] : 'ok';
        $spec = self::confirmSpec($rule);
        $codes = null;
        foreach ($rule['fields'] as $field) {
            if (isset($dupes[$field])) continue;
            if ($onForm !== null && !isset($onForm[$field])) continue;
            if ($state !== 'ok') {
                $out['unconfigurable'][] = ['fields' => [$field], 'why' => '"of" ' . self::resolutionProblem($state, $of)];
                continue;
            }
            if ($codes === null) {
                $codes = $this->missingDataCodes($project_id);
                $unread = isset($this->configUnread[(int) $project_id]) ? $this->configUnread[(int) $project_id] : [];
                if (isset($unread['the missing data codes']) || isset($unread['the project\'s design'])) $codes = false;
            }
            if ($codes === false) {
                $out['unconfigurable'][] = ['fields' => [$field], 'why' => 'the project\'s Missing Data Codes could not be read, so a code'
                    . ' would read as a value; the two entries are not compared here.'];
                continue;
            }
            $second = isset($values[$field]) ? $values[$field] : null;
            $verdict = Logic::confirmVerdict($spec, isset($values[$of]) ? $values[$of] : null, $second, $codes);
            if ($verdict !== 'missing' && $verdict !== 'differs') continue;
            $hidden = false;
            foreach ([$field, $of] as $f) {
                $shown = $this->branchingShows($project_id, $f, $values, $resolution);
                if ($shown === false) { $hidden = true; break; }
                if (is_string($shown)) { $hidden = str_replace('the requirement is not checked here', 'the two entries are not compared here', $shown); break; }
            }
            if (is_string($hidden)) {
                $out['unconfigurable'][] = ['fields' => [$field], 'why' => $hidden];
                continue;
            }
            if ($hidden) continue;
            $out['invalid'][] = ['field' => $field, 'value' => is_scalar($second) ? (string) $second : '',
                'algo' => 'confirm', 'type' => 'confirm', 'reason' => $verdict];
        }
        return $out;
    }

    /**
     * Whether $user holds one of $roles in project $pid: true, false (also for
     * a user with no rights row in the project, such as a survey respondent or
     * an administrator who was never added), or null when the roles cannot be
     * read. Role names compare as Logic::roleKey; usernames without letter case.
     */
    private function userHoldsRole($pid, $user, array $roles)
    {
        if (!$roles) return false;
        $book = $this->roleBook($pid);
        if ($book === null) return null;
        $u = strtolower(trim((string) $user));
        if ($u === '' || !isset($book['users'][$u])) return false;
        foreach ($roles as $role) {
            if (in_array(Logic::roleKey($role), $book['users'][$u], true)) return true;
        }
        return false;
    }

    /**
     * The project's user roles, once per request (RoleBook::read): null when
     * they cannot be read. Rights that expire are compared with today on
     * PHP's clock, as REDCap compares them.
     */
    private function roleBook($pid)
    {
        if ($this->roleBookOverride !== null) return $this->roleBookOverride === false ? null : $this->roleBookOverride;
        $key = (string) (int) $pid;
        if (array_key_exists($key, $this->roleBookMemo)) return $this->roleBookMemo[$key];
        $today = (new \DateTimeImmutable('now'))->format('Y-m-d');
        return $this->roleBookMemo[$key] = RoleBook::read(new Scan\ModuleDb($this), $pid, $today);
    }

    /**
     * The project's log reader for @UVWRITEONCE (ValueHistory), once per
     * request, keeping the fields the project's write-once rules lock, and
     * each field a reason stands for with its reason field (@UVJUSTIFY,
     * reasonOlderThanValue); false when the log cannot be resolved.
     */
    private function valueHistory($pid)
    {
        if ($this->valueHistoryOverride !== null) return $this->valueHistoryOverride;
        $key = (string) (int) $pid;
        if (!array_key_exists($key, $this->valueHistoryMemo)) {
            $fields = $this->valueHistoryFields($pid);
            $server = new \DateTimeZone(date_default_timezone_get());
            $zone = $this->clockZone($pid);
            $h = ValueHistory::forProject(new Scan\ModuleDb($this), $pid, $fields, $server, $zone === null ? $server : $zone,
                $this->valueHistoryOptions($pid));
            $this->valueHistoryMemo[$key] = $h === null ? false : $h;
        }
        return $this->valueHistoryMemo[$key];
    }

    /**
     * The fields the project's log reader keeps: those its write-once rules
     * lock, and each field a reason stands for with its reason field
     * (justifyBy, JUS-1).
     *
     * @return string[]
     */
    private function valueHistoryFields($pid)
    {
        $fields = [];
        foreach ($this->getRules($pid) as $r) {
            if (!is_array($r)) continue;
            if (isset($r['justifyBy']) && is_array($r['justifyBy'])) {
                foreach ($r['justifyBy'] as $f => $why) {
                    $fields[(string) $f] = true;
                    if (is_string($why) && $why !== '') $fields[$why] = true;
                }
            }
            if ((isset($r['type']) ? $r['type'] : '') !== 'writeonce') continue;
            foreach ((isset($r['fields']) && is_array($r['fields'])) ? $r['fields'] : [] as $f) $fields[(string) $f] = true;
        }
        return array_map('strval', array_keys($fields));
    }

    /**
     * What ValueHistory needs to know of the project: the data dictionary's
     * order, in which the log writes a save's fields, and its Text and Notes
     * fields, whose typed value may look like more lines
     * (ValueHistory::parseRow); the record id field, whose line in an INSERT
     * is the record's start; and whether a DELETE may cover one arm only: a project of
     * several arms, or one whose arms cannot be read.
     */
    private function valueHistoryOptions($pid)
    {
        $dd = $this->dataDictionary($pid) ?: [];
        $arms = [];
        $events = $this->temporalShape($pid, $dd)->events();
        foreach ($events as $e) $arms[isset($e['arm']) ? (string) $e['arm'] : '?'] = true;
        $free = [];
        foreach ($dd as $f => $m) {
            $t = isset($m['field_type']) ? (string) $m['field_type'] : '';
            if ($t === 'text' || $t === 'notes') $free[(string) $f] = true;
        }
        $id = $this->recordIdFieldOf($pid);
        return ['order' => array_flip(array_map('strval', array_keys($dd))), 'freeText' => $free,
                'recordIdField' => $id === '' ? null : $id,
                'multiArm' => !$events || count($arms) !== 1 || isset($arms['?'])];
    }

    /** What a finding carries for the scan (php/modes.json findingKeys "scan"), as violation key => text. */
    private static function scanFindingKeys(array $v)
    {
        $out = [];
        foreach (ModeRegistry::findingKeys() as $fk => $to) {
            if (isset($to['scan'], $v[$fk]) && is_scalar($v[$fk]) && !isset($out[$to['scan']])) $out[$to['scan']] = (string) $v[$fk];
        }
        return $out;
    }

    /**
     * The inputs of a growth-reference range rule, read for one entry:
     * ['state' => 'ok', 'entry', 'table', 'sex' => 'male'|'female', 'x',
     * 'yAdd' (added to the measurement before it is scored)], or
     * ['state' => 'inert', 'why'] when an input is blank (or a Missing Data
     * Code) or unreadable, the sex code is neither "male" nor "female", or the
     * age, length or height is outside the reference, or ['problem' => why]
     * when an input could not be resolved or the reference cannot be read.
     * What the inputs mean is GrowthReference::inputsFor.
     */
    private function growthInputs(array $rule, array $values, array $resolution, $pid)
    {
        $codes = $this->missingDataCodes($pid);
        $read = [];
        foreach (ModeRegistry::operandKeys() as $rk) {
            $k = $rk['key'];
            if (!isset($rule[$k])) continue;
            if (array_key_exists($rk['value'], $rule)) {
                // compiled on the extended (event/instance) path, which resolved it
                $v = $rule[$rk['value']];
                if (!is_string($v)) return ['problem' => 'the input ' . $rule[$k] . ' could not be resolved — field skipped'];
            } else {
                $op = ModeRegistry::operandRef($rule[$k]);
                if ($op === null) return ['problem' => 'the input ' . $rule[$k] . ' cannot be evaluated — field skipped'];
                $state = isset($resolution[$op[1]]) ? $resolution[$op[1]] : 'ok';
                if ($state !== 'ok') return ['problem' => 'the input ' . self::resolutionProblem($state, $op[1])];
                $v = isset($values[$op[1]]) ? $values[$op[1]] : '';
                $v = is_array($v) ? '' : (string) $v;
            }
            // the browser's trim set (QRID_whenTrim): \v or \0 is not whitespace there
            $read[$k] = self::isMissingCode($v, $codes) ? '' : trim($v, " \t\r\n");
        }
        $dir = $this->referenceDir($pid);
        $entry = GrowthReference::entry($rule['rangeReference'], $dir);
        if ($entry === null) {
            $why = GrowthReference::unavailableWhy($rule['rangeReference'], $dir);
            return ['problem' => 'the growth reference "' . $rule['rangeReference'] . '" is not available on this server'
                . ($why !== null ? ' (' . $why . ')' : '') . ' — field skipped'];
        }
        try {
            $table = GrowthReference::table($entry);
        } catch (\Throwable $e) {
            return ['problem' => 'the growth reference "' . $rule['rangeReference'] . '" cannot be used: ' . $e->getMessage()];
        }
        $in = GrowthReference::inputsFor($rule, $read, $entry, $table);
        if ($in['state'] !== 'ok') return $in;
        return ['state' => 'ok', 'entry' => $entry, 'table' => $table, 'sex' => $in['sex'], 'x' => $in['x'], 'yAdd' => $in['yAdd']];
    }

    /**
     * The folder of extra growth references an administrator named in the
     * system setting "reference-data-dir", or null (the bundled ones only).
     *
     * A SETTING THAT COULD NOT BE READ IS NOTED for $pid (W10BF-4): the
     * answer is then "the bundled ones only", which judges a rule against a
     * table the administrator may have replaced, and a scan must ask again
     * rather than judge by it (R5-4).
     *
     * READ ONCE PER REQUEST, when the read works. The rules are checked
     * against the folder when they are compiled, and a scan request then
     * judges its records with them; a second read that failed between the
     * two judged those records against the bundled tables, with nothing to
     * say so. A failed read is not kept, so the next asks again.
     */
    private function referenceDir($pid = null)
    {
        if (array_key_exists('dir', $this->referenceDirMemo)) return $this->referenceDirMemo['dir'];
        try {
            $dir = $this->getSystemSetting('reference-data-dir');
        } catch (\Throwable $e) {
            if ($pid !== null) $this->noteConfigUnread($pid, self::REFERENCES_UNREAD);
            return null;
        }
        return $this->referenceDirMemo['dir'] = (is_string($dir) && trim($dir) !== '') ? trim($dir) : null;
    }

    /** @var array ['dir' => ?string] once "reference-data-dir" was read this request */
    private $referenceDirMemo = [];

    /** What CONFIG_UNREAD names when the growth references could not be read (W10BF-4). */
    const REFERENCES_UNREAD = 'the growth reference folder';

    /** @var array|null a pinned clock (tests); null reads the real one */
    private $clockOverride = null;
    /** Tests set a log reader here (ValueStamps or an object with savedAt()). */
    private $valueStampsOverride = null;
    /** Tests set the @UVWRITEONCE log reader here (ValueHistory, an object with saves() and logTimeOf(), or false). */

    private $valueHistoryOverride = null;
    /** pid => ValueHistory|false */
    private $valueHistoryMemo = [];
    /** Tests set the user roles here (roleBook's shape, or false for "cannot be read"). */
    private $roleBookOverride = null;
    /** pid => roleBook()|null */
    private $roleBookMemo = [];
    /** pid => ValueStamps|null */
    private $valueStampsMemo = [];
    /** @var array zone name ('' = the server's own) => that clock, read once per request */
    private $clockMemo = [];
    /**
     * @var ?array the clock a durable run froze at planning (W10BF-3), while
     * one of its records is judged (durableEvaluateRecord()); null otherwise
     */
    private $judgedClock = null;
    /**
     * @var bool the record judged now has not changed since its run was
     * planned (review rvc2-1), set and cleared with judgedClock
     */
    private $judgedSettled = false;

    /**
     * Today and now for the @UVWINDOW "notFuture" check, read once per request
     * so every field of one save, page or scan request is judged against the
     * same instant. The zone is the project's "window-timezone" setting, else
     * the server's own (the zone REDCap stamps its dates in). A project whose
     * sites sit ahead of the server sets it, or "now" typed there is "future".
     *
     * @return array{today:string, now:string}  'Y-m-d' and 'Y-m-d H:i:s'
     */
    private function serverClock($pid = null)
    {
        if ($this->clockOverride !== null) return $this->clockOverride;
        $zone = $this->clockZone($pid);
        $key = $zone === null ? '' : $zone->getName();
        if (!isset($this->clockMemo[$key])) {
            $now = $zone === null ? new \DateTimeImmutable('now') : new \DateTimeImmutable('now', $zone);
            $this->clockMemo[$key] = self::clockStamp($now);
        }
        return $this->clockMemo[$key];
    }

    /**
     * The clock for one moment: its wall-clock day and time, plus what the page
     * needs to keep that time right while it stays open (QRID_clockAt): the
     * moment in UTC milliseconds, the zone's offset from UTC in seconds, and the
     * zone's next offset change within a year, in UTC milliseconds, with the
     * offset after it (both null when there is none).
     */
    public static function clockStamp(\DateTimeImmutable $now)
    {
        $ts = (int) $now->format('U');
        $out = ['today' => $now->format('Y-m-d'), 'now' => $now->format('Y-m-d H:i:s'),
                'utc' => $ts * 1000 + (int) $now->format('v'), 'offset' => (int) $now->getOffset(),
                'next' => null, 'offsetAfter' => null];
        $changes = $now->getTimezone()->getTransitions($ts, $ts + 366 * 86400);
        if (is_array($changes)) {
            foreach ($changes as $c) {
                if ($c['ts'] > $ts && (int) $c['offset'] !== $out['offset']) {
                    $out['next'] = $c['ts'] * 1000;
                    $out['offsetAfter'] = (int) $c['offset'];
                    break;
                }
            }
        }
        // A moment in an hour the zone's clocks show twice (ClockZones::fold,
        // WIN-4) carries the seconds the clocks went back by: foldFuture in
        // the second showing, with foldUntil, the UTC millisecond it ends, so
        // the page drops it then (QRID_clockAt), and foldPast in the first.
        // TemporalLogic::clockSlack adds them to a date and time's margin. No
        // other moment carries these keys; the page works out the fold of
        // the next change from "next" and "offsetAfter".
        $fold = ClockZones::fold($now->getTimezone(), $ts);
        if ($fold['future'] > 0) {
            $out['foldFuture'] = $fold['future'];
            $out['foldUntil'] = $fold['until'] * 1000;
        }
        if ($fold['past'] > 0) $out['foldPast'] = $fold['past'];
        return $out;
    }

    /** The project's "window-week-start" setting: sunday, else monday. */
    private function weekStart($pid)
    {
        $v = null;
        try { $v = $this->getProjectSetting('window-week-start', $pid); } catch (\Throwable $e) { Faults::swallow($e, 'UniversalValidator::weekStart'); }
        return $v === 'sunday' ? 'sunday' : 'monday';
    }

    /** @var array pid => the "window-timezone" zone (null for none), read once per request */
    private $clockZoneMemo = [];

    /**
     * The project's "window-timezone" setting as a zone; null for none or an
     * unknown name. Read once per request: the scan read and checked the
     * setting for every value it judged, 4,000 times in a scan of 4,000
     * values (WIN-5).
     */
    private function clockZone($pid = null)
    {
        $key = (string) $pid;
        if (array_key_exists($key, $this->clockZoneMemo)) return $this->clockZoneMemo[$key];
        $name = null;
        try { $name = $this->getProjectSetting('window-timezone', $pid); } catch (\Throwable $e) { Faults::swallow($e, 'UniversalValidator::clockZone'); }
        $use = is_string($name) ? ClockZones::resolve(trim($name)) : null;
        return $this->clockZoneMemo[$key] = $use === null ? null : new \DateTimeZone($use);
    }

    /**
     * Whether $name is a timezone the "window-timezone" setting accepts: an
     * IANA name, the backward-compatible ones included. A name saved while it
     * was current (Europe/Kiev before tzdata 2022b, then Europe/Kyiv) was
     * dropped without a word after a tzdata update, and today became the
     * server's date (WIN-4). A server whose PHP does not know the old name
     * opens the zone it names now (ClockZones).
     */
    private static function isClockZone($name)
    {
        return ClockZones::resolve($name) !== null;
    }

    /**
     * Check mode (@UVALIDATE, single|pooled): the check character and/or
     * format of each value, through the same verdict functions the browser
     * twins.
     */
    private function findingsCheck(array $rule, $type, array $values, array $dupes, $onForm, $project_id, $record, $event_id, array $resolution, array $meta = [])
    {
        $out = ['invalid' => [], 'unconfigurable' => []];
        // ONE config array for both verdicts: the single and pooled twins
        // read the same keys, so there is no second argument list to keep in
        // step when a rule gains an option.
        $vcfg = CheckCharacter::ruleConfig($rule);
        $unconfigurable = []; $notChecked = []; $tooLong = []; $scanCap = 0;
        foreach ($rule['fields'] as $field) {
            if (isset($dupes[$field])) continue;
            if ($onForm !== null && !isset($onForm[$field])) continue;
            $value = isset($values[$field]) ? $values[$field] : null;
            // blank as the browser sees it: input.value.trim() === "" (VAL-3)
            if ($value === null || CheckCharacter::browserTrim($value) === '') continue;
            $res = ($type === 'pooled')
                ? CheckCharacter::validatePooledField($vcfg, $value)
                : CheckCharacter::validateSingleField($vcfg, $value);
            if (isset($res['reason']) && $res['reason'] === 'unconfigurable') {
                // The rule cannot produce a trustworthy verdict (unsafe lengths,
                // uncompilable pattern, PCRE engine failure). Surface it instead
                // of treating it as valid — a silent pass is the one outcome an
                // auditor can never see (COR-002).
                $unconfigurable[] = $field;
            } elseif (isset($res['reason']) && $res['reason'] === 'not-checked') {
                // The server cannot say what the browser's RegExp makes of
                // this value: a character outside printable ASCII that the
                // pattern can match and the two engines read differently, or
                // a PCRE limit hit mid-match. Reported, never passed as valid
                // (VAL-1).
                $notChecked[] = $field;
            } elseif (isset($res['reason']) && $res['reason'] === 'over-scan-cap') {
                // A pooled value over the rule's scan cap. The rule is sound;
                // the value was not read, and the log says so (VAL-11).
                $tooLong[] = $field;
                $scanCap = (int) $res['cap'];
            } elseif (empty($res['ok'])) {
                $out['invalid'][] = ['field' => $field, 'value' => $value, 'algo' => $vcfg['algorithm'], 'type' => $type,
                                     'reason' => isset($res['reason']) ? $res['reason'] : ''];
            }
        }
        if ($unconfigurable) {
            $out['unconfigurable'][] = ['fields' => $unconfigurable, 'why' => 'rule cannot be evaluated server-side (unsafe or uncompilable configuration)'];
        }
        if ($notChecked) {
            $out['unconfigurable'][] = ['fields' => $notChecked, 'why' => 'the server cannot tell how the browser reads this value against the format pattern (a character outside printable ASCII that the two regex engines read differently, or a regex engine limit); check the value by hand'];
        }
        if ($tooLong) {
            $out['unconfigurable'][] = ['fields' => $tooLong, 'why' => 'the value is longer than the ' . $scanCap . ' characters this rule reads in one field, so it was not checked; check the value by hand'];
        }
        return $out;
    }

    // -- logging ------------------------------------------------------------

    /** The four "log-values" modes config.json offers. */
    const LOG_MODES = ['hashed', 'none', 'raw', 'off'];

    /**
     * The project's log-privacy mode, resolved with the explicit hook PID.
     * THE ONE READER of "log-values": the save audit, the cross-project
     * lookup log and the reports' record-id posture (hashesRecordIds()) all
     * ask here.
     *
     * A SETTING THAT CANNOT BE READ IS "none" (review CFXB-N3). This answered
     * a read that throws with "hashed", the default mode, which keeps values
     * out of the log but writes the record id raw; so for that request a
     * "none" project, whose record ids identify its participants, logged
     * them raw in every detection, not-evaluated and audit-error entry. A
     * read that throws, and a stored value this build does not know, are
     * "none" now: the record id goes in as its keyed hash and no value is
     * logged. An unset setting is the default mode, "hashed", as before.
     */
    private function logMode($pid)
    {
        try {
            $mode = $this->getProjectSetting('log-values', $pid);
        } catch (\Throwable $e) {
            return 'none';
        }
        if ($mode === null || $mode === '') return 'hashed';
        return in_array($mode, self::LOG_MODES, true) ? $mode : 'none';
    }

    /** What the log's record column holds when the project's mode keeps record ids out and no hash can stand in. */
    const LOG_RECORD_WITHHELD = '[withheld]';

    /**
     * Every module log entry goes through here, so that the log's RECORD
     * COLUMN follows the project's "log-values" mode as the entry's
     * parameters do (FRM-2).
     *
     * The framework's log() takes the record from the "record" parameter and,
     * when the caller passes none, fills the column itself from the page or
     * hook it runs in. In the "none" mode the module passed "record_hmac" and
     * no "record", and in "off" neither, so the raw record id could be stored
     * in the column beside the hash meant to replace it. Nothing in this
     * module reads the framework's source, and whether an empty "record" also
     * counts as none passed differs by reading, so the value written here is
     * never empty where an id must stay out:
     *
     *   - an entry that carries "record_hmac" gets that hash as its record;
     *   - any other entry of a project in the "none" or "off" mode gets
     *     LOG_RECORD_WITHHELD;
     *   - in "hashed" and "raw", which store record ids on purpose, and where
     *     no project is known (a system cron), the entry is passed on as it
     *     came.
     *
     * A caller that names a record itself is left alone: logInvalid() and its
     * siblings do so only in the modes that store the id.
     */
    public function log($message, $parameters = [])
    {
        if (!is_array($parameters)) $parameters = [];
        if (!isset($parameters['record']) || (string) $parameters['record'] === '') {
            $column = $this->logRecordColumn($parameters);
            if ($column !== null) $parameters['record'] = $column;
            else unset($parameters['record']);
        }
        return parent::log($message, $parameters);
    }

    /**
     * What log() writes as the record of an entry that names none: the
     * entry's own record hash, LOG_RECORD_WITHHELD for a project whose mode
     * keeps record ids out, or null to leave the column to the framework.
     */
    private function logRecordColumn(array $parameters)
    {
        if (isset($parameters['record_hmac']) && is_string($parameters['record_hmac']) && $parameters['record_hmac'] !== '') {
            return $parameters['record_hmac'];
        }
        $pid = $this->auditPid;
        if (!$pid && isset($parameters['project_id']) && is_numeric($parameters['project_id'])) $pid = (int) $parameters['project_id'];
        if (!$pid) {
            try {
                $pid = $this->getProjectId();
            } catch (\Throwable $e) {
                Faults::swallow($e, 'UniversalValidator::logRecordColumn');
                $pid = null;
            }
        }
        if (!$pid) return null;
        $mode = $this->logMode($pid);
        return ($mode === 'none' || $mode === 'off') ? self::LOG_RECORD_WITHHELD : null;
    }

    /** Most field names the project setting shared-reference-fields may list. */
    const SHARED_REFERENCE_FIELDS_MAX = 50;

    /**
     * Project setting shared-reference-fields as a set (field => true): the
     * fields whose saved value a data-entry page may read for a rule on
     * another form, whatever the person's rights for the form that holds
     * them (disclosableFields). Names are separated by commas, spaces or new
     * lines; square brackets around a name are allowed. A name that is not a
     * field name is left out, and so is everything past
     * SHARED_REFERENCE_FIELDS_MAX. Unreadable or blank: none.
     */
    private function sharedReferenceFields($pid)
    {
        try {
            $raw = $this->getProjectSetting('shared-reference-fields', $pid);
        } catch (\Throwable $e) {
            return [];
        }
        if (!is_string($raw) || trim($raw) === '') return [];
        $out = [];
        foreach (preg_split('/[\s,;]+/', strtolower($raw), -1, PREG_SPLIT_NO_EMPTY) as $name) {
            $name = trim($name, '[]');
            if (!preg_match('/^[a-z][a-z0-9_]*$/D', $name)) continue;
            $out[$name] = true;
            if (count($out) >= self::SHARED_REFERENCE_FIELDS_MAX) break;
        }
        return $out;
    }

    /**
     * The folder CodeScanner::assets() looks in, null for the module folder.
     * Only tests/hook_php.php sets it, to stand for a deploy that lost a file.
     */
    private $scanAssetDir = null;

    /**
     * The camera scan buttons of a page and what goes with them
     * (php/CodeScanner.php), [] for a page with none of it:
     *   scanFields   field => {mode, separator?}, the fields with a button
     *   scanner      asset name => URL of each file the page loads on the first press
     *   scannerText  the project setting camera-scan-text as CodeScanner::texts()
     *                keeps it, language id => key => text; scannerTextProblems
     *                names what it refused (the page writes it to the console)
     *   enterFields  field => separator, the pooled fields whose text box puts
     *                the separator on Enter
     *   scanWarnings field => [sentence, ...], wrong "scan" or "enter" values
     *   charLimits   field => n, the @CHARLIMIT of a field in scanFields or
     *                enterFields (CodeScanner::charLimit); the page also reads
     *                the box's maxlength, which REDCap 17 no longer sets
     * The buttons need the system setting camera-scan-disabled unticked and
     * every file in the module folder; Enter and the warnings do not, since a
     * hand-held scanner types into the box with or without a camera button.
     * A fault here costs these only: typing and every check go on as before.
     * A read-only or locked form is left to the page, which shows no button
     * on a box it cannot write (QRID_cannotEdit), so no lock is read here.
     *
     * The warnings and scannerTextProblems stay off a survey page, as
     * configuration errors do: a respondent cannot act on them.
     *
     * @param array $rules the page's rules before clientShape, which drops "scan" and "enter"
     */
    private function scanButtons(array $rules, $pid, $instrument, $survey = false)
    {
        if (!$rules || $pid === null) return [];
        try {
            $dd = $this->dataDictionary($pid);
            if (!$dd) return [];
            $onPage = $this->fieldsOnInstrument($pid, $instrument);
            $types = [];
            foreach ($dd as $name => $meta) {
                if ($onPage !== null && !isset($onPage[$name])) continue;
                if (is_array($meta) && isset($meta['field_type']) && is_string($meta['field_type'])) $types[$name] = $meta['field_type'];
            }
            $found = CodeScanner::fields($rules, $types, $this->projectFlag('camera-scan-hide-all', $pid));
            $out = [];
            if ($found['enter']) $out['enterFields'] = $found['enter'];
            if ($found['warnings'] && !$survey) $out['scanWarnings'] = $found['warnings'];
            // REDCap 17's @CHARLIMIT puts no maxlength on the box: the page gets the
            // limit of each field it writes to, by Enter here and by a scan below
            $limits = CodeScanner::charLimits($dd, array_keys($found['enter']));
            if ($limits) $out['charLimits'] = $limits;
            if (!$found['fields'] || $this->systemFlag('camera-scan-disabled')) return $out;
            $assets = CodeScanner::assets($this->scanAssetDir !== null ? $this->scanAssetDir : __DIR__);
            if ($assets === null) return $out;
            $urls = [];
            foreach ($assets as $name => $path) $urls[$name] = $this->stampedUrl($path);
            $limits += CodeScanner::charLimits($dd, array_keys($found['fields']));
            if ($limits) $out['charLimits'] = $limits;
            $out['scanFields'] = $found['fields'];
            $out['scanner'] = $urls;
            $words = CodeScanner::texts($this->projectText('camera-scan-text', $pid));
            if ($words['texts']) $out['scannerText'] = $words['texts'];
            // the project's own mistakes stay off a survey, as the warnings do (review P3W-20)
            if ($words['problems'] && !$survey) $out['scannerTextProblems'] = $words['problems'];
            return $out;
        } catch (\Throwable $e) {
            Faults::swallow($e, 'UniversalValidator::scanButtons');
            return [];
        }
    }

    /** Most set-up warnings shown under one field; the rest are counted. */
    const SETUP_WARNINGS_MAX = 5;

    /**
     * Conditions that compare a choice field with a text that is none of its
     * codes, as field => [sentence, ...] for the fields of $rules (CHOICES-5).
     * [country]='Cameroon', where the code is 1, is never true: a filter with
     * that condition never filtered, and nobody was told. The same slip in a
     * checkbox's code is refused (Logic::checkRefs). This one is a warning and
     * the rule stays: a code taken off the list can still be in saved records,
     * and the rest of the condition works.
     *
     * Asked: = and <> between a radio, dropdown, yes/no or true/false field
     * and a written text, compared the way the rule compares. A blank and a
     * Missing Data Code are answers such a field can hold.
     */
    private function conditionCodeWarnings(array $rules, $pid)
    {
        try {
            $types = $this->projectFieldTypes($pid);
            $choices = $this->projectFieldChoices($pid);
            if (!$types || $choices === null) return [];
            $missing = $this->missingDataCodes($pid);
            $sets = [];     // field => [codes, code => true], or false
            $said = [];     // condition and text mode => [sentence, ...]
            $known = [];    // field, text and text mode => whether it is a code
            $codesOf = function ($f) use (&$sets, $types, $choices) {
                if (!isset($sets[$f])) {
                    $t = isset($types[$f]) ? (string) $types[$f] : '';
                    $c = ($t === 'yesno' || $t === 'truefalse') ? ['1', '0'] : (($t === 'radio' || $t === 'dropdown') && isset($choices[$f]) ? array_map('strval', $choices[$f]) : []);
                    $sets[$f] = $c ? [$c, array_fill_keys($c, true)] : false;
                }
                return $sets[$f];
            };
            $isCode = function ($f, $text, $mode) use (&$known, $codesOf) {
                list($codes, $set) = $codesOf($f);
                if (isset($set[$text])) return true;
                $k = $f . "\n" . json_encode($mode) . "\n" . $text;
                if (!isset($known[$k])) {
                    $known[$k] = false;
                    foreach ($codes as $c) {
                        if (Logic::evaluate(['cmp', '=', ['lit', $c], ['lit', $text]], [], Logic::BLANK_INERT, $mode)) { $known[$k] = true; break; }
                    }
                }
                return $known[$k];
            };
            $walk = function (array $n, $label, $mode, array &$out) use (&$walk, $codesOf, $isCode, $missing) {
                if ($n[0] !== 'cmp') {
                    foreach (Logic::children($n) as $c) $walk($c, $label, $mode, $out);
                    return;
                }
                if ($n[1] !== '=' && $n[1] !== '<>') return;
                foreach ([[2, 3], [3, 2]] as list($a, $b)) {
                    if (($n[$a][0] !== 'ref' && $n[$a][0] !== 'qref') || $n[$a][2] !== null || $n[$b][0] !== 'lit') continue;
                    $f = (string) $n[$a][1];
                    $text = (string) $n[$b][1];
                    if (trim($text) === '' || !$codesOf($f) || Logic::isMissingCode($text, $missing) || $isCode($f, $text, $mode)) continue;
                    $out['The "' . $label . '" condition compares "[' . $f . ']" with \'' . $text . '\', which is not one of its codes ('
                        . self::choiceCodeList($codesOf($f)[0]) . '). Write the code, not the label.'] = true;
                }
            };
            $found = [];
            foreach ($rules as $r) {
                if (!is_array($r) || !empty($r['configError']) || empty($r['fields']) || !is_array($r['fields'])) continue;
                $own = [];
                foreach (array_merge([$r], isset($r['branches']) && is_array($r['branches']) ? $r['branches'] : []) as $node) {
                    if (!is_array($node)) continue;
                    unset($node['branches']);
                    foreach (ModeRegistry::conditionTextsByKey($node) as list($k, $w)) {
                        $mode = in_array($k, ModeRegistry::condKeys('test'), true) ? self::testTextMode($node) : !empty($node['caseSensitive']);
                        $key = $k . "\n" . json_encode($mode) . "\n" . $w;
                        if (!isset($said[$key])) {
                            $said[$key] = [];
                            $p = Logic::parse($w, ModeRegistry::condOptions($k, $this->temporalOptions($pid)));
                            if (!empty($p['ok'])) $walk($p['ast'], ModeRegistry::condLabel($k), $mode, $said[$key]);
                        }
                        $own += $said[$key];
                    }
                }
                foreach ($own ? $r['fields'] : [] as $f) $found[$f] = (isset($found[$f]) ? $found[$f] : []) + $own;
            }
            foreach ($found as $f => $own) {
                $list = array_keys($own);
                $n = count($list);
                if ($n > self::SETUP_WARNINGS_MAX) $list = array_merge(array_slice($list, 0, self::SETUP_WARNINGS_MAX), ['And ' . ($n - self::SETUP_WARNINGS_MAX) . ' more like these.']);
                $found[$f] = $list;
            }
            return $found;
        } catch (\Throwable $e) {
            Faults::swallow($e, 'UniversalValidator::conditionCodeWarnings');
            return [];
        }
    }

    /** A text project setting; null when blank or unreadable. */
    private function projectText($key, $pid)
    {
        try {
            $v = $this->getProjectSetting($key, $pid);
            return is_string($v) && trim($v) !== '' ? $v : null;
        } catch (\Throwable $e) {
            return null;
        }
    }

    /** A checkbox project setting; false when blank or unreadable. */
    private function projectFlag($key, $pid)
    {
        try {
            return in_array($this->getProjectSetting($key, $pid), [true, 1, '1', 'true'], true);
        } catch (\Throwable $e) {
            return false;
        }
    }

    /** A checkbox system setting; false when blank or unreadable. */
    private function systemFlag($key)
    {
        try {
            return in_array($this->getSystemSetting($key), [true, 1, '1', 'true'], true);
        } catch (\Throwable $e) {
            return false;
        }
    }

    /** Project setting quiet-ok: the page shows no line for a field that passes. */
    private function quietOk($pid)
    {
        try {
            return (bool) $this->getProjectSetting('quiet-ok', $pid);
        } catch (\Throwable $e) {
            return false;
        }
    }

    /** Whether verbose diagnostic detail may be logged (admin opt-in per project). */
    private function debugEnabled($pid)
    {
        try {
            return (bool) $this->getProjectSetting('debug-log', $pid);
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * Module-held secret for keyed hashing, generated once and stored as a
     * system setting. A plain unsalted SHA-256 of a low-entropy study ID is
     * enumerable offline and links the same value across projects; an
     * HMAC with a server-held key keeps within-project repeat correlation (the
     * stated purpose) without either property (SEC-004).
     *
     * Made when the module is enabled or upgraded (redcap_module_system_enable,
     * redcap_module_system_change_version), outside any transaction, so a
     * request makes it only where those hooks failed. The module opens
     * transactions only in the scan's stores, which never hash with this key.
     * A request inside a transaction REDCap opened could read past a key
     * committed after that transaction began, and its own key would be
     * committed after the lock went; making the key at enable and upgrade
     * keeps requests out of that case.
     */
    private function hmacKey()
    {
        if ($this->hmacKey !== false) return $this->hmacKey;
        $this->hmacKey = null;
        try {
            $key = $this->getSystemSetting('log-hmac-key');
            if (!is_string($key) || strlen($key) < 64) {
                // Made by one request at a time: two that each made a key would
                // each hash with their own for the rest of the request. Without
                // the lock (another server's database user may lack it) the
                // stored key is read back, which narrows that to a moment.
                $locked = $this->hmacKeyLock(true);
                try {
                    $key = $this->getSystemSetting('log-hmac-key');
                    if (!is_string($key) || strlen($key) < 64) {
                        $key = bin2hex(random_bytes(32));
                        $this->setSystemSetting('log-hmac-key', $key);
                        $stored = $this->getSystemSetting('log-hmac-key');
                        if (is_string($stored) && strlen($stored) >= 64) $key = $stored;
                    }
                } finally {
                    if ($locked) $this->hmacKeyLock(false);
                }
            }
            $this->hmacKey = $key;
        } catch (\Throwable $e) {
            Faults::swallow($e, 'UniversalValidator::hmacKey');
            // System settings unavailable: identifiers are OMITTED below rather
            // than falling back to an unkeyed hash an attacker could enumerate.
        }
        return $this->hmacKey;
    }

    /** Take ($take) or let go of the lock under which hmacKey() makes the key; true when taken. */
    private function hmacKeyLock($take)
    {
        try {
            $sql = $take ? "SELECT GET_LOCK(CONCAT('uvhk', MD5(COALESCE(DATABASE(), ''))), 5)"
                         : "SELECT RELEASE_LOCK(CONCAT('uvhk', MD5(COALESCE(DATABASE(), ''))))";
            $r = (new Scan\ModuleDb($this))->select($sql, []);
            return isset($r[0][0]) && (string) $r[0][0] === '1';
        } catch (\Throwable $e) {
            Faults::swallow($e, 'UniversalValidator::hmacKeyLock');
            return false;
        }
    }

    /** Project-scoped keyed hash of an identifier, or null when no key exists. */
    private function hashedIdentifier($pid, $value)
    {
        $key = $this->hmacKey();
        if ($key === null) return null;
        return hash_hmac('sha256', (string) $value, $key . '|' . (string) $pid);
    }

    /**
     * PRF-9. What the module log already holds, read once per request: a key
     * of loggedAlready() => ['fps' => [fingerprint => true], 'newest' =>
     * [finding => [order, fingerprint]]], or false when the log could not be
     * read, and then every entry is written as before.
     */
    private $loggedBefore = [];

    /**
     * The two entries one finding of the audit is logged as: open, or saved
     * with a reason (@UVJUSTIFY). Both carry the same "finding" key, and the
     * newest entry of a finding decides whether a save writes another
     * (J3A-2): a finding that loses its reason, or gets it back, is logged
     * again, though an entry of that kind for it was written before.
     */
    const FINDING_MESSAGES = ['invalid-id-saved', 'uvalidate-justified'];

    /** How many entries this request wrote, to order them after every row read. */
    private $logWrites = 0;

    /** The project of the save being audited, for logUnconfigurable(). */
    private $auditPid = null;

    /**
     * A keyed fingerprint of what one log entry says, or null without a key.
     * Each part is length-prefixed, so no value can pass for two parts. The
     * key differs from hashedIdentifier()'s, so a fingerprint never equals a
     * value_hmac or record_hmac.
     */
    private function logFingerprint($pid, array $parts)
    {
        if ($pid === null || $pid === '') return null;
        $key = $this->hmacKey();
        if ($key === null) return null;
        $s = '';
        foreach ($parts as $p) {
            $p = (string) $p;
            $s .= strlen($p) . ':' . $p . '|';
        }
        return hash_hmac('sha256', $s, $key . '|fingerprint|' . (string) $pid);
    }

    /**
     * Whether the module log holds an entry with this fingerprint. The read is
     * narrowed by one column or parameter ($where: record, record_hmac or
     * instrument) and made once per request for each value of it. Without a
     * fingerprint, without queryLogs(), or when the read fails, the answer is
     * no, so a standing problem is logged again rather than lost.
     *
     * $finding names the finding an entry of FINDING_MESSAGES is about. Then
     * the newest entry of either kind that names it decides: the save writes
     * nothing only when that entry says what this one would. A finding no
     * entry names yet, logged before entries named their finding, goes by
     * the fingerprint alone, as before.
     */
    private function loggedAlready($message, $where, $value, $fp, $finding = null)
    {
        if ($fp === null || $value === null || $value === '') return false;
        if ($finding !== null) {
            $newest = null;
            foreach (self::FINDING_MESSAGES as $m) {
                $read = $this->fingerprintsOf($m, $where, $value);
                if ($read === false) return false;
                if (isset($read['newest'][$finding]) && ($newest === null || $read['newest'][$finding][0] > $newest[0])) {
                    $newest = $read['newest'][$finding];
                }
            }
            if ($newest !== null) return $newest[1] === $fp;
        }
        $read = $this->fingerprintsOf($message, $where, $value);
        return $read !== false && isset($read['fps'][$fp]);
    }

    /**
     * What the log holds for one kind of entry and one record or instrument,
     * read once per request. The two kinds of entry of a finding
     * (FINDING_MESSAGES) are read together, in one query (JUS-7): a save
     * that logs a finding asks the log once for the record, as it did before
     * @UVJUSTIFY, whether or not the project uses the tag.
     */
    private function fingerprintsOf($message, $where, $value)
    {
        $key = function ($m) use ($where, $value) { return $m . "\0" . $where . "\0" . $value; };
        if (!array_key_exists($key($message), $this->loggedBefore)) {
            $together = in_array($message, self::FINDING_MESSAGES, true) ? self::FINDING_MESSAGES : [$message];
            $read = $this->readFingerprints($together, $where, $value);
            foreach ($together as $m) $this->loggedBefore[$key($m)] = $read === false ? false : $read[$m];
        }
        return $this->loggedBefore[$key($message)];
    }

    /** Count an entry just written, so a second save in this request skips it. */
    private function noteLogged($message, $where, $value, $fp, $finding = null)
    {
        $k = $message . "\0" . $where . "\0" . $value;
        if ($fp !== null && isset($this->loggedBefore[$k]) && $this->loggedBefore[$k] !== false) {
            $this->loggedBefore[$k]['fps'][$fp] = true;
            // after every row read: log ids stay far below this
            if ($finding !== null) $this->loggedBefore[$k]['newest'][$finding] = [(PHP_INT_MAX >> 1) + (++$this->logWrites), $fp];
        }
    }

    /**
     * What the log holds for each of $messages, in one query when there are
     * several ("message in (?, ?)"). A framework that refuses that query is
     * asked once per message instead, as before JUS-7.
     *
     * @param string[] $messages
     * @return array|false message => ['fps' => fingerprint => true, 'newest' =>
     *         finding => [log id, fingerprint] of its newest entry], or false
     *         when the log cannot be read
     */
    private function readFingerprints(array $messages, $where, $value)
    {
        if (!$messages || !in_array($where, ['record', 'record_hmac', 'instrument'], true)) return false;
        if (!is_callable([$this, 'queryLogs'])) return false;
        $messages = array_values(array_map('strval', $messages));
        $out = [];
        foreach ($messages as $m) $out[$m] = ['fps' => [], 'newest' => []];
        $take = function ($res, $only) use (&$out) {
            if (!is_object($res) || !is_callable([$res, 'fetch_assoc'])) return false;
            $i = 0;
            while ($row = $res->fetch_assoc()) {
                $i++;
                $m = $only !== null ? $only : (isset($row['message']) && is_string($row['message']) ? $row['message'] : '');
                if (!isset($out[$m])) continue;
                if (!isset($row['fingerprint']) || !is_string($row['fingerprint']) || $row['fingerprint'] === '') continue;
                $fp = $row['fingerprint'];
                $out[$m]['fps'][$fp] = true;
                if (isset($row['finding']) && is_string($row['finding']) && $row['finding'] !== '') {
                    $order = isset($row['log_id']) && is_numeric($row['log_id']) ? (int) $row['log_id'] : $i;
                    $f = $row['finding'];
                    if (!isset($out[$m]['newest'][$f]) || $order > $out[$m]['newest'][$f][0]) $out[$m]['newest'][$f] = [$order, $fp];
                }
            }
            return true;
        };
        if (count($messages) > 1) {
            try {
                $marks = implode(', ', array_fill(0, count($messages), '?'));
                $res = $this->queryLogs('select log_id, message, fingerprint, finding where message in (' . $marks . ') and ' . $where . ' = ?',
                    array_merge($messages, [(string) $value]));
                if ($take($res, null)) return $out;
            } catch (\Throwable $e) {
                // asked one message at a time below
                Faults::swallow($e, 'UniversalValidator::readFingerprints');
            }
            foreach ($messages as $m) $out[$m] = ['fps' => [], 'newest' => []];
        }
        try {
            foreach ($messages as $m) {
                $res = $this->queryLogs('select log_id, fingerprint, finding where message = ? and ' . $where . ' = ?', [$m, (string) $value]);
                if (!$take($res, $m)) return false;
            }
            return $out;
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * Whether a report names this project's records by their audit-log hash:
     * under log-values = none, where the record id itself identifies the
     * participant. ONE PLACE, read by the legacy report's plan and by the
     * stored report's posture alike (W7-R2).
     *
     * A SETTING THAT CANNOT BE READ HASHES (review rvc2-4). logMode()
     * answered a read that throws with "hashed", which means raw record ids,
     * so for that one request a "none" project's report and its file named
     * every record raw. rvc2-4 gave this method a reading of its own; since
     * CFXB-N3 logMode() itself answers "none" for a read that throws and for
     * a stored value this build does not know, and this asks it, so the log
     * and the reports cannot disagree. An unset setting is the default mode
     * ("hashed"), which names records raw, as before.
     */
    private function hashesRecordIds($pid)
    {
        return $this->logMode($pid) === 'none';
    }

    /**
     * How a stored run's report names records for $pid (W7-R2): the
     * Scan\FindingRowMapper options `recordIds`, `hashRecordId` and
     * `recordIdField`, from the posture the legacy report reads.
     *
     * THE HASHER IS THE AUDIT LOG'S, handed over as a closure because the
     * formula is private: hash_hmac over the id, keyed by the module key and
     * the project, which is what the module log and the legacy report show.
     * Scan\Hmac::P_RECORD is the scan's own record hash and a different
     * formula; a report hashed with it would name records the log has never
     * contained. The closure answers null when no key can be read, and the
     * mapper then shows that the id is unavailable, never the raw id.
     *
     * @return array{recordIds:string, hashRecordId:?\Closure, recordIdField:string}
     */
    public function scanRecordIdPosture($pid)
    {
        $hashed = $this->hashesRecordIds($pid);
        $module = $this;
        return [
            'recordIds'     => $hashed ? Scan\FindingRowMapper::IDS_HASHED : Scan\FindingRowMapper::IDS_RAW,
            'hashRecordId'  => $hashed
                ? function ($id) use ($module, $pid) { return $module->hashedIdentifier($pid, (string) $id); }
                : null,
            'recordIdField' => (string) $this->recordIdFieldOf($pid),
        ];
    }

    /**
     * Every instrument of $pid, from its data dictionary, or null when the
     * dictionary cannot be read or names a field with no instrument (review
     * rvc2-3). The durable scan's Stop asks a reader about these when no scan
     * context can be built for the run (Scan\ScanService::cancelAuth()).
     *
     * @return string[]|null
     */
    public function scanProjectInstruments($pid)
    {
        try {
            $dd = $this->dataDictionary($pid);
        } catch (\Throwable $e) {
            $dd = null;
        }
        if (!is_array($dd) || !$dd) return null;
        $forms = [];
        foreach ($dd as $meta) {
            $f = (is_array($meta) && isset($meta['form_name'])) ? (string) $meta['form_name'] : '';
            if ($f === '') return null;
            $forms[$f] = true;
        }
        return array_map('strval', array_keys($forms));
    }

    /**
     * Record an invalid value found on the server. The "log-values" project
     * setting controls how much identifying material the entry carries (UV-005):
     *   hashed (default) — value as project-keyed HMAC, record ID raw (staff can
     *                      fix the record)
     *   none   (strict)  — value omitted AND record ID as keyed HMAC, for sites
     *                      where record IDs are themselves participant identifiers
     *   raw              — value and record ID raw (explicit opt-in)
     *   off              — no server-side detection logging at all
     * Field / instrument / event / instance are logged in every mode except off.
     * A keyed hash is pseudonymization, not anonymity: treat the module log as
     * identifying data for access/retention purposes (see README).
     *
     * ONE ENTRY PER PROBLEM, NOT PER SAVE (PRF-9). Each entry carries a keyed
     * "fingerprint" of the record, field, event, instance, rule kind, reason
     * and value, and an entry whose fingerprint the log already holds for the
     * record is not written again. The none mode stores no value, but its
     * fingerprint is worked out from the value too (JUS-1): another broken
     * value at a place already logged is a new problem and gets its entry,
     * with or without a reason. The fingerprint is keyed, so it tells a
     * reader of the log only that the value changed. A standing
     * violation was logged on every save: one save of a 500-tag form wrote
     * 249 rows, and the next save of the same values 249 more.
     */
    private function logInvalid($mode, $pid, $record, $field, $value, $algo, $type, $instrument, $event_id, $repeat_instance, $reason, array $extra = [], $message = 'invalid-id-saved')
    {
        if ($mode === 'off') return; // detection logging disabled entirely
        $entry = [
            'field'      => (string) $field,
            'type'       => (string) $type,
            'algorithm'  => (string) $algo,
            'reason'     => (string) $reason,
            'instrument' => (string) $instrument,
            'event_id'   => (string) $event_id,
            'instance'   => (string) ($repeat_instance ?: 1),
        ];
        // as_of: the day a today-relative @UVWINDOW part was judged against.
        foreach ($extra as $k => $v) if (!isset($entry[$k])) $entry[$k] = (string) $v;
        if ($mode === 'none') {
            $h = $this->hashedIdentifier($pid, (string) $record);
            if ($h !== null) $entry['record_hmac'] = $h;
            else $entry['hmac_unavailable'] = '1';
        } else {
            $entry['record'] = (string) $record;
        }
        if ($mode === 'raw') {
            $entry['value'] = $value;
        } elseif ($mode !== 'none' && (string) $value !== '') {
            // A blank value (a required field left empty) has one hash per
            // project, which tells nothing, so it is not stored (REQ-15).
            $h = $this->hashedIdentifier($pid, (string) $value);
            if ($h !== null) $entry['value_hmac'] = $h;
            else $entry['hmac_unavailable'] = '1';
        }
        list($where, $scope) = self::logScope($mode, $entry);
        $parts = [$message, $record, $field, $event_id, $entry['instance'], $type, $algo, $reason, (string) $value];
        ksort($extra);
        foreach ($extra as $k => $v) { $parts[] = (string) $k; $parts[] = (string) $v; }
        $fp = $this->logFingerprint($pid, $parts);
        /* The finding: what both kinds of entry for it share, so neither the
           kind nor the field that holds the reason (J3A-2). */
        $finding = null;
        if (in_array($message, self::FINDING_MESSAGES, true)) {
            $fparts = array_slice($parts, 1, 8);
            foreach ($extra as $k => $v) if ($k !== 'justified_by') { $fparts[] = (string) $k; $fparts[] = (string) $v; }
            $finding = $this->logFingerprint($pid, array_merge(['finding'], $fparts));
        }
        if ($this->loggedAlready($message, $where, $scope, $fp, $finding)) return;
        if ($fp !== null) $entry['fingerprint'] = $fp;
        if ($finding !== null) $entry['finding'] = $finding;
        $this->log($message, $entry);
        $this->noteLogged($message, $where, $scope, $fp, $finding);
    }

    /**
     * The column or parameter that holds an entry's record: "record" where
     * the mode stores the record id, "record_hmac" in the none mode.
     *
     * @return array{0:string, 1:?string}
     */
    private static function logScope($mode, array $entry)
    {
        if ($mode === 'none') return ['record_hmac', isset($entry['record_hmac']) ? $entry['record_hmac'] : null];
        return ['record', isset($entry['record']) ? $entry['record'] : null];
    }

    /**
     * The live uniqueness check has no transport on this page — operational
     * signal, no identifiers. Without it @UVUNIQUE cannot check anything in the
     * browser (it fails open and never traps a save), so this must be visible
     * rather than silent: a project would otherwise believe duplicates were
     * being caught live when nothing was happening. The post-save audit and the
     * Validation scan still catch duplicates either way.
     */
    private function logNoUniqueTransport($why, $instrument, $context)
    {
        try {
            $this->log('uvalidate-no-unique-transport', [
                'why'        => (string) $why,
                'instrument' => (string) $instrument,
                'context'    => (string) $context,
                'effect'     => 'the live duplicate check is inert on this page; the post-save audit and the Validation scan still apply',
            ]);
        } catch (\Throwable $ignored) {
            Faults::swallow($ignored, 'UniversalValidator::logNoUniqueTransport');
        }
    }

    /** A rule the server could not evaluate — operational signal, no identifiers. */
    /**
     * A value a growth rule could not work out a z-score for (a blank or
     * unreadable input, a sex code that is neither code, an age outside the
     * reference): not a finding and not a rule problem, but a project missing
     * its dates of birth should not read as one with no findings. Holds no
     * value; the record follows the project's log mode, as a finding's does.
     */
    private function logNotEvaluated($mode, $pid, $record, $ruleIndex, array $u, $instrument, $event_id, $repeat_instance)
    {
        if ($mode === 'off') return;
        try {
            $entry = [
                'rule'       => (string) ($ruleIndex + 1),
                'field'      => (string) $u['field'],
                'why'        => (string) $u['why'],
                'instrument' => (string) $instrument,
                'event_id'   => (string) $event_id,
                'instance'   => (string) ($repeat_instance ?: 1),
            ];
            if (isset($u['reference'])) $entry['reference'] = (string) $u['reference'];
            if ($mode === 'none') {
                $h = $this->hashedIdentifier($pid, (string) $record);
                if ($h !== null) $entry['record_hmac'] = $h;
                else $entry['hmac_unavailable'] = '1';
            } else {
                $entry['record'] = (string) $record;
            }
            // Once per value it could not work out, as logInvalid() (PRF-9).
            list($where, $scope) = self::logScope($mode, $entry);
            $fp = $this->logFingerprint($pid, ['uvalidate-not-evaluated', $record, $entry['rule'], $entry['field'],
                $entry['why'], $entry['event_id'], $entry['instance'], isset($entry['reference']) ? $entry['reference'] : '']);
            if ($this->loggedAlready('uvalidate-not-evaluated', $where, $scope, $fp)) return;
            if ($fp !== null) $entry['fingerprint'] = $fp;
            $this->log('uvalidate-not-evaluated', $entry);
            $this->noteLogged('uvalidate-not-evaluated', $where, $scope, $fp);
        } catch (\Throwable $ignored) {
            Faults::swallow($ignored, 'UniversalValidator::logNotEvaluated');
        }
    }

    /**
     * A rule problem names no record, so it is written once for each problem
     * at each place of the instrument, not once per save (PRF-9).
     */
    private function logUnconfigurable($ruleIndex, array $fields, $why, $instrument, $event_id, $repeat_instance)
    {
        try {
            $entry = [
                'rule'       => (string) ($ruleIndex + 1),
                'fields'     => implode(', ', $fields),
                'why'        => (string) $why,
                'instrument' => (string) $instrument,
                'event_id'   => (string) $event_id,
                'instance'   => (string) ($repeat_instance ?: 1),
            ];
            $fp = $this->logFingerprint($this->auditPid, ['uvalidate-unconfigurable', $entry['rule'], $entry['fields'],
                $entry['why'], $entry['instrument'], $entry['event_id'], $entry['instance']]);
            if ($this->loggedAlready('uvalidate-unconfigurable', 'instrument', $entry['instrument'], $fp)) return;
            if ($fp !== null) $entry['fingerprint'] = $fp;
            $this->log('uvalidate-unconfigurable', $entry);
            $this->noteLogged('uvalidate-unconfigurable', 'instrument', $entry['instrument'], $fp);
        } catch (\Throwable $ignored) {
            Faults::swallow($ignored, 'UniversalValidator::logUnconfigurable');
        }
    }

    /**
     * An audit failure, logged with the SAME privacy posture the project chose
     * for detections: raw record only in hashed/raw modes, keyed HMAC in strict
     * mode, and NO record identifier at all in off mode (the entry itself is
     * still written — it is operational, not a detection). Exception messages
     * can embed data values, so the message text is only included when the
     * project's debug setting is on; class + file:line are always safe.
     */
    private function logAuditError($mode, $pid, $record, $instrument, \Throwable $e, $stage, $reason = null)
    {
        try {
            $entry = [
                'stage'      => (string) $stage,
                'instrument' => (string) $instrument,
                'error'      => get_class($e),
                'where'      => basename($e->getFile()) . ':' . $e->getLine(),
            ];
            // a fixed code the module chose (RECORD_UNSEEN), never data: shown whatever the debug setting
            if ($reason !== null) $entry['reason'] = (string) $reason;
            if ($mode === 'none') {
                $h = $this->hashedIdentifier($pid, (string) $record);
                if ($h !== null) $entry['record_hmac'] = $h;
            } elseif ($mode !== 'off') {
                $entry['record'] = (string) $record;
            }
            if ($this->debugEnabled($pid)) {
                $entry['detail'] = substr((string) $e->getMessage(), 0, 500);
            }
            $this->log('uvalidate-audit-error', $entry);
        } catch (\Throwable $ignored) {
            Faults::swallow($ignored, 'UniversalValidator::logAuditError');
            // logging itself failed — nothing more we can safely do
        }
    }

    // -- client injection ---------------------------------------------------

    /**
     * The shape of the client config, stated on the page as "configShape".
     * js/engine.js declares the same number (QRID_CONFIG_SHAPE) and checks
     * nothing on a page whose config states another, with a notice to reload,
     * so a cached script never reads a config it was not written for (QUA-7).
     * Raise both together when a change to the config would mislead an older
     * engine; tests/hook_php.php fails while they differ.
     */
    const CONFIG_SHAPE = 1;

    /**
     * The engine's URL with a ?v= that changes whenever the file does. The
     * module folder carries the version, but a release candidate redeployed
     * under the same folder kept the URL, and a browser could serve the old
     * engine from its cache.
     */
    private function engineUrl($pid = null)
    {
        // The project's debug setting loads the readable source, whose stack
        // traces name the engine's own functions.
        $path = $this->debugEnabled($pid) ? 'js/engine.js' : self::servedEngine(__DIR__);
        return $this->stampedUrl($path);
    }

    /**
     * The URL of module file $path (relative to the module folder) with a ?v=
     * that changes whenever the file does, so a browser never runs a cached
     * copy of an older file beside a newer engine.
     */
    private function stampedUrl($path)
    {
        $url = $this->getUrl($path);
        $file = __DIR__ . '/' . $path;
        $stamp = self::CONFIG_SHAPE . '.' . (int) @filemtime($file) . '.' . (int) @filesize($file);
        return $url . (strpos($url, '?') === false ? '?' : '&') . 'v=' . rawurlencode($stamp);
    }

    /**
     * The engine a page loads from module folder $dir: js/engine.min.js
     * (PRF-7: 195 KB in place of 504 KB, 65 KB gzipped in place of 150) while
     * its first line names the CRC-32 of the js/engine.js beside it, which
     * tools/build_engine_min.cjs writes there; else js/engine.js. An
     * engine.js changed without a rebuild is then served as it is, never an
     * older minified copy. Reading the CRC-32 of 500 KB costs about 0.4 ms.
     */
    private static function servedEngine($dir)
    {
        $fh = @fopen($dir . '/js/engine.min.js', 'rb');
        if ($fh === false) return 'js/engine.js';
        $head = fgets($fh, 1024);
        fclose($fh);
        if (!is_string($head) || !preg_match('/ crc32b ([0-9a-f]{8})\. /', $head, $m)) return 'js/engine.js';
        $crc = @hash_file('crc32b', $dir . '/js/engine.js');
        return (is_string($crc) && hash_equals($m[1], $crc)) ? 'js/engine.min.js' : 'js/engine.js';
    }

    private function injectClient($pid = null, $context = 'form', $record = null, $instrument = null, $event_id = null, $repeat_instance = 1)
    {
        $config = $this->buildClientConfig($pid, $context, $record, $instrument, $event_id, $repeat_instance);
        if (empty($config['rules'])) return; // nothing configured for this project
        $engineUrl = $this->engineUrl($pid);
        $config['configShape'] = self::CONFIG_SHAPE;
        // Live uniqueness (@UVUNIQUE) needs a transport: the framework's
        // JavaScript Module Object (module.ajax, CSRF-protected, survey-aware).
        // Initialized only when a unique rule is live, so other pages carry no
        // extra script.
        //
        // is_callable, NOT method_exists: the External Modules framework exposes
        // these through AbstractExternalModule::__call(), and method_exists()
        // returns FALSE for a magic-proxied method. Guarding with method_exists
        // silently skipped this whole block on a real REDCap — no exception, no
        // jsmoName, @UVUNIQUE inert in production — while every mocked test
        // passed, because the test stub declares the methods for real. Found on
        // pid 149, v1.4.0. is_callable() honours __call(), so it is true in both
        // shapes.
        //
        // A missing transport is now LOGGED, not swallowed: the module's rule is
        // that nothing fails silently, and the old empty catch hid exactly the
        // diagnosis this bug needed. The client still fails open (never traps a
        // save) and the post-save audit remains the net.
        //
        // ON A SURVEY, ONLY FOR A RULE THAT ANSWERS SURVEYS (FRM-8). The
        // module object also carries the framework's log(), which
        // enable-no-auth-logging in config.json opens to respondents (the
        // flag is needed: without it log() throws for a survey save and the
        // audit's findings are lost). A lookup rule without "surveys":true
        // asks nothing on a survey, so its page gets no module object.
        $needsTransport = $context === 'survey'
            ? ModeRegistry::rulesNeedOnSurvey($config['rules'], 'transport')
            : ModeRegistry::rulesNeed($config['rules'], 'transport');
        if ($needsTransport) {
            $why = null;
            try {
                if (is_callable([$this, 'initializeJavascriptModuleObject'])) {
                    $js = $this->initializeJavascriptModuleObject();
                    // Older framework builds echo the bootstrap themselves and
                    // return null; newer ones hand back the markup. Support both.
                    if (is_string($js) && $js !== '') echo $js . "\n";
                } else {
                    $why = 'the framework does not expose initializeJavascriptModuleObject()';
                }
                $name = is_callable([$this, 'getJavascriptModuleObjectName'])
                    ? $this->getJavascriptModuleObjectName() : null;
                if (is_string($name) && $name !== '') $config['jsmoName'] = $name;
                elseif ($why === null) $why = 'the framework returned no JavaScript module object name';
            } catch (\Throwable $e) {
                $why = 'the framework threw ' . get_class($e) . ' while initializing the JavaScript module object';
            }
            if ($why !== null) $this->logNoUniqueTransport($why, $instrument, $context);
        }
        // Embed the config as INERT JSON (not executable JS); the engine parses
        // this element itself, so no config global is ever written. The hex
        // flags escape < > & ' " to \uXXXX and the default slash escaping is
        // kept (JSON_UNESCAPED_SLASHES is deliberately NOT used), so no project
        // setting — pattern, strip, keepChars — can close the <script> element
        // or inject markup. Fixes the stored-XSS breakout (UV-001). The resolver
        // charges page values by their size under these same flags (wargame P6).
        $flags = AddressResolver::PAGE_JSON_FLAGS;
        $json = json_encode($config, $flags);
        if ($json === false) {
            // The payload carries SAVED VALUES since cross-form literals (1.6.0)
            // and event/instance snapshots, so one stored value that is not
            // valid UTF-8 (legacy imports) made json_encode fail and the early
            // return below then removed EVERY rule from the page in silence.
            // Only the rule that cannot be encoded is given up, and visibly.
            $config['rules'] = self::encodableRules($config['rules'], $flags, $context === 'survey');
            $json = json_encode($config, $flags);
        }
        if ($json === false) return; // never inject malformed config
        echo '<script type="application/json" id="inspire-validator-config">'
            . $json . '</script>' . "\n";
        // The rows of the growth tables the page names by hash
        // (attachGrowthTables, PRF-7). Parser-inserted scripts run in order, so
        // they are in place when engine.js reads the config.
        $rowScripts = [];
        foreach ((isset($config['growth']) && is_array($config['growth'])) ? $config['growth'] : [] as $g) {
            if (is_array($g) && isset($g['rowsFrom']) && is_string($g['rowsFrom'])) $rowScripts[$g['rowsFrom']] = GrowthReference::rowsPath($g['rowsFrom']);
        }
        foreach ($rowScripts as $path) echo '<script src="' . htmlspecialchars($this->getUrl($path), ENT_QUOTES) . '"></script>' . "\n";
        echo '<script src="' . htmlspecialchars($engineUrl, ENT_QUOTES) . '"></script>' . "\n";
    }

    /**
     * choicesAll is the FIELD's full code list, so every branch of one choices
     * rule carries the same copy: a 2,000-option field with 50 @UVCHOICES tags
     * put 767 KB of repeated codes on every page load. It travels once on the
     * rule and the engine hands it to each branch. Only when EVERY branch
     * agrees, so a branch that lacks the list still fails visibly in the engine
     * instead of inheriting one it was never given.
     */
    private static function hoistChoicesAll(array $rules)
    {
        foreach ($rules as $i => $r) {
            if (!is_array($r) || empty($r['branches']) || !is_array($r['branches']) || count($r['branches']) < 2) continue;
            $all = null;
            foreach ($r['branches'] as $b) {
                if (!is_array($b) || !isset($b['choicesAll']) || !is_array($b['choicesAll'])
                    || ($all !== null && $b['choicesAll'] !== $all)) continue 2;
                $all = $b['choicesAll'];
            }
            $rules[$i]['choicesAll'] = $all;
            foreach ($r['branches'] as $bi => $b) unset($rules[$i]['branches'][$bi]['choicesAll']);
        }
        return $rules;
    }

    /**
     * Replace each rule json_encode() refuses with the deferred stub the engine
     * already renders for an unreadable source, leaving every other rule live.
     * The stub keeps only the rule's type and field names, which are designer
     * configuration and ASCII by validation. It runs after buildClientConfig,
     * so on a survey it says nothing of why (ModeRegistry::withoutSurveyTexts).
     */
    private static function encodableRules(array $rules, $flags, $survey = false)
    {
        foreach ($rules as $i => $rule) {
            if (!is_array($rule) || json_encode($rule, $flags) !== false) continue;
            $stub = [
                'type' => isset($rule['type']) && is_string($rule['type']) ? $rule['type'] : 'single',
                'fields' => array_values(array_filter(
                    isset($rule['fields']) && is_array($rule['fields']) ? $rule['fields'] : [],
                    function ($f) { return is_string($f) && preg_match('/^[a-z][a-z0-9_]*$/D', $f); }
                )),
                'deferred' => true,
                'deferredWhy' => ['A saved value this rule reads is not valid UTF-8 text, so the rule cannot run in the browser.'],
                'blockSave' => 'off',
            ];
            $rules[$i] = $survey ? ModeRegistry::withoutSurveyTexts($stub) : $stub;
        }
        return $rules;
    }

    /** Build the engine's config object from module settings. */
    private function buildClientConfig($pid = null, $context = 'form', $record = null, $instrument = null, $event_id = null, $repeat_instance = 1)
    {
        $rules = $this->getRules($pid);
        // No rule in the project: nothing to put on any page, and nothing below
        // is asked of the dictionary or the person's rights (FRM-10).
        if (!$rules) return ['rules' => []];
        // Inject only rules that touch the instrument being rendered — and only
        // their on-instrument fields. A rule whose field lives on another form can
        // never bind here (its field never appears in this page's DOM), yet each
        // injected rule installs its own document.body MutationObserver; a
        // rule-heavy project otherwise stacks one observer per PROJECT rule on
        // EVERY form, so a single DOM mutation fans out to all of them and freezes
        // the tab (PER-003, the 1.5.1 known perf issue). The post-save audit and the
        // Validation scan still cover every rule on every form.
        $designer = $context !== 'survey' && $this->currentUserDesigns();
        $rules = $this->rulesOnInstrument($rules, $pid, $instrument, $context === 'survey', $designer);

        $config = array_merge($this->defaults(), [
            'singleFields' => [],
            'pooledFields' => [],
            'context'      => $context,
            'rules'        => $rules,
        ]);

        $config['rules'] = $this->foldTemporalRules($rules, $pid, $record, $instrument, $event_id, $repeat_instance, $context);
        // A mode whose rules depend on the saved entry and on who is looking
        // (php/modes.json hooks.page) keeps, drops or narrows them here.
        foreach (ModeRegistry::all() as $m) {
            $hook = ModeRegistry::hook($m['mode'], 'page');
            if ($hook !== null) $config['rules'] = $this->$hook($config['rules'], $pid, $context, $record, $instrument, $event_id, $repeat_instance);
        }
        $config['rules'] = self::markLockReads($config['rules'], $this->fieldsOnInstrument($pid, $instrument), $this->dataDictionary($pid) ?: [],
            ($pid !== null && $event_id !== null) ? $this->temporalShape($pid) : null, $event_id, $repeat_instance);
        // _origin is ours, and it stops here. Not a disclosure - 'settings' or
        // 'annotation' tells a reader nothing - but this payload is built per
        // page and per rule, and an unexplained key in the engine's input is
        // what a future strict-shape check rejects.
        foreach ($config['rules'] as $i => $r) {
            if (is_array($r) && array_key_exists('_origin', $r)) unset($config['rules'][$i]['_origin']);
        }
        // The camera scan buttons and Enter in pooled boxes, read from each
        // rule's "scan" and "enter" before clientShape below drops them
        // (serverKeys): the page gets the answer per field, not the rules'
        // votes (php/CodeScanner.php).
        $config += $this->scanButtons($config['rules'], $pid, $instrument, $context === 'survey');
        // A condition that compares a field with a code it does not have: the
        // person who can correct it is told under the field (CHOICES-5).
        if ($designer) {
            $odd = $this->conditionCodeWarnings($rules, $pid);
            if ($odd) $config['setupWarnings'] = $odd;
        }
        $config['rules'] = self::hoistChoicesAll($config['rules']);
        // Where an @UVEXISTS lookup searches stays on the server: the endpoint
        // re-reads it from the stored rule, so the page never needs it. The
        // one name the page gets is existsSelfIn, the searched field when it
        // is on this same form: the page sends its value (EXS-6), and the
        // endpoint still takes where to look from the stored rule (EXI-15).
        foreach ($config['rules'] as $i => $r) {
            if (is_array($r)) $config['rules'][$i] = ModeRegistry::clientShape($r, $context === 'survey');
        }
        // "Today" for @UVWINDOW notFuture is the SERVER's today, not the
        // computer's: a browser clock set a day ahead must not accept tomorrow's
        // date. Sent only when a rule on this page reads it.
        if (ModeRegistry::rulesNeed($config['rules'], 'clock')) $config['clock'] = $this->serverClock($pid);
        // On a survey, Previous Page and Save & Return Later save without
        // finishing the response; a rule that waits for a complete response
        // does not hold them (REQ-7).
        if ($context === 'survey' && $config['rules']) {
            $partial = ModeRegistry::partialSave();
            if ($partial !== null) {
                foreach ($config['rules'] as $r) {
                    if (is_array($r) && in_array($r['type'] ?? '', $partial['types'], true)) { $config['partialSave'] = $partial; break; }
                }
            }
        }
        // A record not saved yet carries REDCap's guess at its id. The live
        // uniqueness check must not skip a record another user saves under that
        // id meanwhile (UNQ-6), so the page says so. Unknown counts as saved:
        // the check then skips the record, as it always did. The live
        // @UVEXISTS lookup leaves the record being edited out too (a record
        // ID never finds itself), so every mode that asks the server
        // (php/modes.json "needs": "transport") gets the flag (EXI-12).
        if ($record !== null && $record !== '' && $pid !== null && ModeRegistry::rulesNeed($config['rules'], 'transport')) {
            $rd = $this->recordDagOf($pid, $record);
            if (is_array($rd) && $rd['found'] === false) $config['newRecord'] = true;
        }
        // How long a save waits for a live lookup still on its way, when an
        // administrator set another length than the page's own (the engine's
        // QRID_SAVE_HOLD_MS). Sent only to a page with such a lookup.
        $hold = $this->lookupSaveHoldMs();
        if ($hold !== null) {
            foreach ($config['rules'] as $r) {
                if (is_array($r) && in_array($r['type'] ?? '', ['unique', 'exists'], true)) { $config['lookupHoldMs'] = $hold; break; }
            }
        }
        // Quiet mode: a field that passes shows no line (QRID_QUIET_OK).
        if ($pid !== null && $config['rules'] && $this->quietOk($pid)) $config['quietOk'] = true;
        // A form the person may only read, or a locked one, shows the record
        // as it is saved: the page fills no field a rule returns to (EXS-2).
        if ($context !== 'survey' && $record !== null && $record !== '' && $pid !== null) {
            foreach ($rules as $r) {
                if (!is_array($r) || !ModeRegistry::returnFields($r)) continue;
                if ($this->formReadOnly($pid, $record, $instrument, $event_id, $repeat_instance)) $config['formReadOnly'] = true;
                break;
            }
        }
        // The project's Missing Data Codes (codes only, never their labels): a
        // field marked with one holds the code, which the checks leave alone.
        if ($config['rules']) {
            $codes = $pid !== null ? $this->missingDataCodes($pid) : [];
            if ($codes) $config['missingCodes'] = array_map('strval', array_keys($codes));
        }
        // after the codes: a saved input holding one is blank (growthPageNeed)
        $config = $this->attachGrowthTables($config);
        // after the tables: a chart is drawn only where the page judges the rule
        $config = $this->attachGrowthCurves($config);
        // The date fields of this form shown day- or month-first: a condition on
        // the page compares the value REDCap stores (Y-M-D), as the server does.
        if ($config['rules'] && $pid !== null && is_string($instrument) && $instrument !== '') {
            $formats = $this->pageDateFormats($pid, $instrument);
            if ($formats) $config['dateFormats'] = $formats;
            // The fields of this form that hold numbers, with their decimal
            // mark: a condition on the page reads 12,5 as 12.5, as the server
            // does (conditionNumbers, AST-1).
            $marks = array_intersect_key($this->conditionNumbers($pid), $this->fieldsOnInstrument($pid, $instrument) ?: []);
            if ($marks) $config['numberMarks'] = $marks;
        }
        // The saved value of each field a today-relative @UVWINDOW part judges (a
        // "from" of today or now, notPast, notFuture). The page judges a "from"
        // of today or now and notPast only for a value that is new or changed:
        // a saved value is judged against the day it was saved, after saving
        // (findingsWindow). notFuture still flags an unchanged value after
        // today (it was after every earlier day too), but a pass shows no
        // green "OK": the value may have been in the future on its save day
        // (WIN-2). A field whose saved value could not be read, or is not
        // valid UTF-8, maps to null: the page cannot tell whether a value
        // there is new, so it judges it, shows a finding without blocking
        // the save, and says why (WIN-5).
        $todayFields = self::windowTodayFields($config['rules']);
        if ($todayFields) {
            $config['windowSaved'] = $this->windowSavedValues($pid, $record, $instrument, $event_id, $repeat_instance, $todayFields);
        }
        // A survey page never shows why a rule is not checked on it, and a
        // step after clientShape (the growth table cap) may have said why:
        // this pass takes every such text off (surveyShape's "drop" keys).
        // The one step after it, encodableRules, leaves it off on a survey.
        if ($context === 'survey') {
            foreach ($config['rules'] as $i => $r) {
                if (is_array($r)) $config['rules'][$i] = ModeRegistry::withoutSurveyTexts($r);
            }
        }
        return $config;
    }

    /**
     * Whether this person sees $instrument of $record read only (EXS-2): their
     * rights to the form are "read only", the form (this event and
     * instance) or the whole record (in this event's arm) is locked, or the
     * form is a completed survey response not opened for editing. REDCap then disables every
     * field, and a page that filled the returned fields would show values the
     * record does not hold. A lock that cannot be read counts as none: the
     * page fills as it did before.
     *
     * REDCap locks a whole record per arm (redcap_locking_records.arm_id), so
     * the lock asked for is the one of this event's arm (RNG-9): a record
     * locked in another arm left this form editable, and the page filled
     * nothing on it. When the arm cannot be asked (no event, or a REDCap
     * whose table has no arm), any lock of the record counts, as before.
     */
    private function formReadOnly($pid, $record, $instrument, $event_id, $instance)
    {
        if (!is_string($instrument) || $instrument === '') return false;
        $rights = $this->userFormRights($pid);
        $right = (is_array($rights) && isset($rights[$instrument])) ? $rights[$instrument] : null;
        if (ScanPageView::formLevelReads($right) && !ScanPageView::formLevelEdits($right)) return true;
        $db = new Scan\ModuleDb($this);
        try {
            $r = $db->select('SELECT 1 FROM redcap_locking_data WHERE project_id = ? AND record = ? AND event_id = ?'
                . ' AND form_name = ? AND instance = ? LIMIT 1',
                [(int) $pid, (string) $record, (int) $event_id, $instrument, (int) ($instance ?: 1)]);
            if (is_array($r) && $r) return true;
        } catch (\Throwable $e) {
            Faults::swallow($e, 'UniversalValidator::formReadOnly');
        }
        // A whole-record lock is kept per arm (EXI-11, RNG-9): a record of
        // the same name locked in another arm leaves this one open, so the
        // lock is read for the arm of the event shown. A REDCap whose
        // redcap_locking_records has no arm_id is asked without the arm.
        $byArm = false;
        if ((int) $event_id > 0) {
            try {
                $r = $db->select('SELECT 1 FROM redcap_locking_records l WHERE l.project_id = ? AND l.record = ?'
                    . ' AND l.arm_id = (SELECT e.arm_id FROM redcap_events_metadata e WHERE e.event_id = ?) LIMIT 1',
                    [(int) $pid, (string) $record, (int) $event_id]);
                if (is_array($r) && $r) return true;
                $byArm = true;
            } catch (\Throwable $e) {
                // asked without the arm below
                Faults::swallow($e, 'UniversalValidator::formReadOnly');
            }
        }
        if (!$byArm) {
            try {
                $r = $db->select('SELECT 1 FROM redcap_locking_records WHERE project_id = ? AND record = ? LIMIT 1',
                    [(int) $pid, (string) $record]);
                if (is_array($r) && $r) return true;
            } catch (\Throwable $e) {
                Faults::swallow($e, 'UniversalValidator::formReadOnly');
            }
        }
        // A completed survey response (EXI-11): REDCap shows it read only on
        // the data-entry form until a person with the "Edit survey
        // responses" right opens it for editing, which reloads the page with
        // editresp in its address. Wrongly taken as read only, the page
        // fills nothing and the save still writes the values.
        $editing = !empty($_GET['editresp']) && ($right === null || ScanPageView::formLevelEditsResponses($right));
        if (!$editing) {
            try {
                $r = $db->select('SELECT 1 FROM redcap_surveys s'
                    . ' JOIN redcap_surveys_participants p ON p.survey_id = s.survey_id'
                    . ' JOIN redcap_surveys_response r ON r.participant_id = p.participant_id'
                    . ' WHERE s.project_id = ? AND s.form_name = ? AND p.event_id = ? AND r.record = ? AND r.instance = ?'
                    . ' AND r.completion_time IS NOT NULL LIMIT 1',
                    [(int) $pid, $instrument, (int) $event_id, (string) $record, (int) ($instance ?: 1)]);
                if (is_array($r) && $r) return true;
            } catch (\Throwable $e) {
                Faults::swallow($e, 'UniversalValidator::formReadOnly');
            }
        }
        return false;
    }

    /** Whether a @UVWINDOW rule or branch has a part judged against today: a "from" of today or now, notPast or notFuture. */
    private static function windowTodayRelative(array $r)
    {
        $a = isset($r['windowAnchor']) ? $r['windowAnchor'] : null;
        return $a === 'today' || $a === 'now' || !empty($r['windowNotPast']) || !empty($r['windowNotFuture']);
    }

    /** The fields of the page's @UVWINDOW rules with a part judged against today. */
    private static function windowTodayFields(array $rules)
    {
        $out = [];
        foreach ($rules as $r) {
            if (!is_array($r) || !empty($r['configError']) || (isset($r['type']) ? $r['type'] : '') !== 'window') continue;
            $nodes = [$r];
            if (isset($r['branches']) && is_array($r['branches'])) foreach ($r['branches'] as $b) if (is_array($b)) $nodes[] = $b;
            foreach ($nodes as $n) {
                if (!self::windowTodayRelative($n)) continue;
                foreach ((isset($r['fields']) ? $r['fields'] : []) as $f) $out[(string) $f] = true;
            }
        }
        return array_keys($out);
    }

    /**
     * @var ?array what foldRuleConditions() read for the page being built
     * (key, fields, values, resolution), for windowSavedValues() to take
     * (WIN-9). One hand-over: taken or dropped by the next page build, never
     * kept across a save.
     */
    private $pageRead = null;

    /** The entry a page read was made for, as one string. */
    private static function pageReadKey($pid, $record, $instrument, $event_id, $repeat_instance)
    {
        return json_encode([(string) $pid, (string) $record, (string) $instrument, (string) $event_id, (string) $repeat_instance]);
    }

    /**
     * field => saved value (null when it could not be read) for this entry;
     * empty for a record not saved yet. The values come from the read
     * foldRuleConditions() made for this page when it holds every field
     * asked for (WIN-9), else from a read of its own.
     */
    private function windowSavedValues($pid, $record, $instrument, $event_id, $repeat_instance, array $fields)
    {
        $held = $this->pageRead;
        $this->pageRead = null;
        if ($record === null || $record === '' || $pid === null) return new \stdClass();
        $resolution = [];
        if ($held !== null && $held['key'] === self::pageReadKey($pid, $record, $instrument, $event_id, $repeat_instance)
                && !array_diff_key(array_fill_keys(array_map('strval', $fields), true), $held['fields'])) {
            $values = $held['values'];
            $resolution = $held['resolution'];
        } else {
            try {
                $values = $this->readValues($pid, $record, $fields, $event_id, $instrument, $repeat_instance, true, $resolution);
            } catch (\Throwable $e) {
                $values = [];
                foreach ($fields as $f) $resolution[$f] = 'unreadable';
            }
        }
        $out = [];
        foreach ($fields as $f) {
            $ok = (isset($resolution[$f]) ? $resolution[$f] : 'ok') === 'ok';
            $v = isset($values[$f]) ? $values[$f] : '';
            // A value that is not valid UTF-8 would stop the whole page config
            // from encoding; it maps to null, as one that could not be read.
            $out[$f] = ($ok && !is_array($v) && preg_match('//u', (string) $v) === 1) ? (string) $v : null;
        }
        return $out;
    }

    /** field => [type, format] for the date and datetime fields of $instrument not shown as Y-M-D. */
    private function pageDateFormats($pid, $instrument)
    {
        $out = [];
        foreach (($this->dataDictionary($pid) ?: []) as $f => $meta) {
            if (!is_array($meta) || !isset($meta['form_name']) || $meta['form_name'] !== $instrument) continue;
            $tv = TemporalValue::fromValidation(self::validationOf($meta));
            if ($tv !== null && $tv['format'] !== 'ymd') $out[(string) $f] = [$tv['type'], $tv['format']];
        }
        return $out;
    }

    /**
     * The growth tables the @UVRANGE rules on this page read, as
     * config.growth: reference id => GrowthReference::pageCopy. Only the rows
     * the page can read travel (growthPageNeed): one sex's when the sex is a
     * saved value, a few rows when the age or length is, none for a branch
     * whose condition is settled false. The catalog's "pageTables" caps them,
     * counted by GrowthReference::pageWeight (a whole table is tens of
     * kilobytes), and its "pageRows" caps the rows that travel inside the
     * page's own JSON (GrowthReference::pageRows), so a large table from the
     * administrator's folder cannot put megabytes on every view (RNG-7).
     * A rule, or a branch, that needs more, or whose reference can
     * no longer be read, is deferred with the reason (deferredOnSave): the
     * page still checks the measurement itself, and the post-save audit and
     * the scan check the rest.
     */
    private function attachGrowthTables(array $config)
    {
        $dir = null;
        $cap = null;
        $capRows = null;
        $need = [];     // reference id => what the page reads of it
        $entries = [];  // reference id => [entry, table]
        foreach ($config['rules'] as $i => $r) {
            if (!is_array($r) || !empty($r['configError']) || !empty($r['deferred'])) continue;
            $branched = isset($r['branches']) && is_array($r['branches']);
            foreach ($branched ? $r['branches'] : [$r] as $bi => $n) {
                if (!is_array($n) || !isset($n['rangeReference']) || !is_string($n['rangeReference'])) continue;
                // An input withheld from this page means no z-score here: the
                // browser only judges the measurement itself, so the table
                // would be dead weight against the page cap. A branch deferred
                // for another reason is not judged here either.
                if ($this->anyOperandWithheld($n) || !empty($n['deferred'])) continue;
                // A branch whose condition the server settled false can never
                // apply on this page. It is marked idle, so the page does not
                // read the table it was not sent as one it lost (a
                // configuration error that would stop every reference on the
                // field: js/engine.js makeVariant).
                if (isset($n['whenAst']) && is_array($n['whenAst']) && self::settledFalse($n['whenAst'], $n)) {
                    if ($branched) $config['rules'][$i]['branches'][$bi]['growthIdle'] = true;
                    else $config['rules'][$i]['growthIdle'] = true;
                    continue;
                }
                if ($cap === null) {
                    $dir = $this->referenceDir();
                    $cap = GrowthReference::catalog($dir)['pageTables'];
                    $capRows = GrowthReference::catalog($dir)['pageRows'];
                }
                $id = $n['rangeReference'];
                $why = null;
                if (!isset($entries[$id])) {
                    $entry = GrowthReference::entry($id, $dir);
                    if ($entry === null) {
                        $gone = GrowthReference::unavailableWhy($id, $dir);
                        $why = 'the growth reference "' . $id . '" is not available on this server' . ($gone !== null ? ' (' . $gone . ')' : '') . '.';
                    } else {
                        try {
                            $entries[$id] = [$entry, GrowthReference::table($entry)];
                        } catch (\Throwable $e) {
                            $why = 'the growth reference "' . $id . '" cannot be used: ' . $e->getMessage();
                        }
                    }
                }
                if ($why === null) {
                    $want = $this->growthPageNeed($n, $entries[$id][0], $config);
                    $merged = isset($need[$id]) ? self::mergePageNeed($need[$id], $want) : $want;
                    $weigh = function ($rid, array $nn) use (&$entries) {
                        return GrowthReference::pageWeight($nn, $entries[$rid][0], $entries[$rid][1]);
                    };
                    $before = 0.0;
                    foreach ($need as $nid => $nn) $before += $weigh($nid, $nn);
                    $after = $before - (isset($need[$id]) ? $weigh($id, $need[$id]) : 0.0) + $weigh($id, $merged);
                    if ($after > $cap + 1e-9) {
                        $num = function ($w) { return floor($w) == $w ? (string) (int) $w : rtrim(sprintf('%.1f', $w), '0'); };
                        $why = 'this form already carries the rows of ' . $num($before) . ' growth reference table'
                            . ($before == 1 ? '' : 's') . ', and this one would take it past the most one page may carry ('
                            . $cap . '), so this check runs when the record is saved'
                            . (empty($n['rangeReturn']) ? '' : ', and the fields it returns are filled then') . '.';
                    } else {
                        // the rows inside the page's JSON, whatever the tables count
                        $rows = 0;
                        foreach ([$id => $merged] + $need as $nid => $nn) {
                            $rows += GrowthReference::pageRows($nn, $entries[$nid][0], $entries[$nid][1]);
                        }
                        if ($rows > $capRows) {
                            $why = 'this form would carry ' . $rows . ' rows of growth reference tables with this one, more than the most one page may carry ('
                                . $capRows . '), so this check runs when the record is saved'
                                . (empty($n['rangeReturn']) ? '' : ', and the fields it returns are filled then') . '.';
                        } else {
                            $need[$id] = $merged;
                        }
                    }
                }
                if ($why !== null) {
                    // The save's audit reads the table on the server:
                    // deferredOnSave tells the browser to say "checked when
                    // saved", not "not checked at all". A branch is built on
                    // its own in the browser, so only it is marked.
                    $mark = ['deferred' => true, 'deferredOnSave' => true, 'deferredWhy' => [$why]];
                    if ($branched) $config['rules'][$i]['branches'][$bi] = $mark + $config['rules'][$i]['branches'][$bi];
                    else $config['rules'][$i] = $mark + $config['rules'][$i];
                }
            }
        }
        $tables = [];
        foreach ($need as $id => $nn) {
            $full = $nn['xs'] === null && !empty($nn['sexes']['male']) && !empty($nn['sexes']['female']);
            // PRF-7. A page that may read any row of a bundled table names the
            // script that carries them, which the browser caches, instead of
            // inlining 46 to 92 KB on every view (injectClient loads it). A
            // copy limited to a few ages, or to no sex at all, stays inline:
            // it is small, and the file would be a whole table.
            $whole = $nn['xs'] === null && (!empty($nn['sexes']['male']) || !empty($nn['sexes']['female']));
            $tables[$id] = $whole && GrowthReference::rowsFile($entries[$id][0]) !== null
                ? GrowthReference::pageIndex($entries[$id][0])
                : GrowthReference::pageCopy($entries[$id][0], $entries[$id][1], $full ? null : $nn);
        }
        if ($tables) $config['growth'] = $tables;
        return $config;
    }

    /**
     * Whether a folded condition (Logic::fold) is false whatever the page
     * does: every comparison in it was settled on the server.
     */
    private static function settledFalse(array $ast, array $node)
    {
        $live = function ($a) use (&$live) {
            if (!is_array($a) || !isset($a[0])) return true;
            if ($a[0] === 'const') return false;
            if ($a[0] === 'not') return $live($a[1]);
            if ($a[0] === 'and' || $a[0] === 'or') {
                foreach ($a[1] as $c) if ($live($c)) return true;
                return false;
            }
            return true;   // a comparison the page reads, or a node not known here
        };
        if ($live($ast)) return false;
        return !Logic::evaluate($ast, [], Logic::BLANK_INERT, !empty($node['caseSensitive']));
    }

    /**
     * What a page reads of one rule's reference: ['sexes' => [male, female
     * => bool], 'xs' => null (every row) | [axis value, ...]]. A sex saved on
     * another form (a literal input) needs that sex's rows only, or none when
     * it is neither code; an age or length worked out from saved inputs needs
     * the rows at that value only, or none when it cannot be worked out. The
     * reading is the browser's (growthVerdict): trimmed, a Missing Data Code
     * blank, a saved date read as Y-M-D.
     */
    private function growthPageNeed(array $n, array $entry, array $config)
    {
        $codes = isset($config['missingCodes']) && is_array($config['missingCodes']) ? $config['missingCodes'] : [];
        $lit = function ($key) use ($n, $codes) {
            $op = isset($n[$key]) ? $n[$key] : null;
            if (!is_array($op) || !isset($op[0]) || $op[0] !== 'lit') return null;
            $v = trim(is_scalar($op[1] ?? null) ? (string) $op[1] : '', " \t\r\n");
            return in_array($v, $codes, true) ? '' : $v;
        };
        $out = ['sexes' => ['male' => true, 'female' => true], 'xs' => null];
        $sex = $lit('rangeSexOp');
        if ($sex !== null) {
            $which = GrowthReference::sexOf($sex, $n);
            $out['sexes'] = ['male' => $which === 'male', 'female' => $which === 'female'];
        }
        $in = ['comma' => !empty($n['rangeAxisComma'])];
        // A correction of the length or height for how the child was measured
        // moves the axis value: one typed on this page can be either.
        if (isset($n['rangeMeasuredOp']) && isset($entry['position']) && $entry['position']['corrects'] === 'axis') {
            $how = $lit('rangeMeasuredOp');
            if ($how === null) return $out;
            $in['byAdd'] = GrowthReference::positionAdd($entry, GrowthReference::positionOf($how, $n), null, 'axis');
        }
        if (isset($n['rangeAgeDobOp']) || isset($n['rangeAgeAtOp'])) {
            foreach (['dob' => 'rangeAgeDobOp', 'at' => 'rangeAgeAtOp'] as $w => $k) {
                $v = $lit($k);
                if ($v === null) return $out;   // read live on the page: every row
                $type = isset($n['range' . ucfirst($w) . 'Type']) ? $n['range' . ucfirst($w) . 'Type'] : 'date';
                $p = TemporalValue::parse($v, $type, 'ymd');
                if ($p['state'] !== 'ok') { $out['xs'] = []; return $out; }
                $in[$w . 'Days'] = (int) floor($p['seconds'] / 86400);
            }
        } else {
            foreach (['days' => 'rangeAgeDaysOp', 'months' => 'rangeAgeMonthsOp', 'by' => 'rangeByOp'] as $w => $k) {
                if (!isset($n[$k])) continue;
                $v = $lit($k);
                if ($v === null) return $out;
                $in[$w] = $v;
            }
        }
        $a = GrowthReference::axisValue($entry, $in);
        $out['xs'] = $a['state'] === 'ok' ? [$a['x']] : [];
        return $out;
    }

    /**
     * What the growth charts and page tables of this page ("show") need from
     * the server. A chart of measurements gets its reference curves
     * (GrowthCurve::build) in config.growthCurves, keyed by GrowthCurve::key so
     * charts that draw the same curves share one copy, with the rule's
     * growthCurveKey pointing at it; a table of reference values ("rows":
     * "curve") gets its rows in config.growthCurveTables, one copy per table
     * that holds the same values, with the rule's growthTableKey pointing at
     * it. Both are built for the sexes the page can read (growthPageNeed): one
     * when the sex is a saved value, both when it is typed on this page. The
     * reference's source title travels as growthChartSource, for the chart's
     * caption.
     *
     * Only a rule or branch the page judges with its table (config.growth)
     * draws: a deferred one, an idle one or one with an input withheld shows
     * nothing. The catalog's "pageCharts" caps the curve sets and the tables
     * of reference values together; each distinct set counts once, whichever
     * branch it belongs to. A part left off (past the cap, curves that cannot
     * be sent, no sex to draw for, or a "show" that does not fit the reference:
     * annotateRangeDictionary) carries the reason (growthChartWhy, a note for
     * staff), and nothing else changes: a chart never decides what is checked.
     */
    private function attachGrowthCurves(array $config)
    {
        if (empty($config['growth']) || !is_array($config['growth'])) return $config;
        $dir = null;
        $cap = null;
        $sets = [];      // curve key => the curve set
        $setWhy = [];    // curve key => why its curves cannot be sent
        $setZoom = [];   // curve key => the zoom its curves were built for
        $tables = [];    // table key => [sex => rows]
        $tableKeys = []; // what a table of reference values holds => its table key
        $entries = [];   // reference id => [entry, table], or null when it cannot be read
        $used = function () use (&$sets, &$tables) { return count($sets) + count($tables); };
        foreach ($config['rules'] as $i => $r) {
            if (!is_array($r) || !empty($r['configError']) || !empty($r['deferred'])) continue;
            $branched = isset($r['branches']) && is_array($r['branches']);
            foreach ($branched ? $r['branches'] : [$r] as $bi => $n) {
                if (!is_array($n) || !isset($n['rangeShow']) || !is_array($n['rangeShow']) || !$n['rangeShow']) continue;
                if (!isset($n['rangeReference']) || !is_string($n['rangeReference']) || !isset($config['growth'][$n['rangeReference']])) continue;
                if (!empty($n['deferred']) || !empty($n['growthIdle']) || $this->anyOperandWithheld($n)) continue;
                if ($cap === null) {
                    $dir = $this->referenceDir();
                    $cap = GrowthReference::catalog($dir)['pageCharts'];
                }
                $id = $n['rangeReference'];
                if (!array_key_exists($id, $entries)) {
                    $entry = GrowthReference::entry($id, $dir);
                    try {
                        $entries[$id] = $entry === null ? null : [$entry, GrowthReference::table($entry)];
                    } catch (\Throwable $e) {
                        $entries[$id] = null;
                    }
                }
                if ($entries[$id] === null) continue;
                list($entry, $table) = $entries[$id];
                $need = $this->growthPageNeed($n, $entry, $config);
                $sexes = array_keys(array_filter($need['sexes']));
                $show = $n['rangeShow'];
                $add = [];
                // the dictionary hook's reasons (a part that does not fit the reference) stand
                $why = isset($n['growthChartWhy']) && is_array($n['growthChartWhy']) ? $n['growthChartWhy'] : [];
                if (isset($entry['sourceTitle'])) $add['growthChartSource'] = $entry['sourceTitle'];
                $scale = isset($n['rangeMeasureScale']) && is_string($n['rangeMeasureScale']) ? $n['rangeMeasureScale'] : null;
                // a sex saved on another form that is blank or neither code:
                // no curves or reference values to draw for this record
                $noSex = !$sexes
                    ? 'the sex saved for this record is blank or neither the rule\'s male nor its female code, so there is nothing to draw.'
                    : null;
                // a chart of z-scores draws flat lines: it needs no curves
                if (isset($show['chart']) && is_array($show['chart']) && !isset($why['chart'])
                        && (isset($show['chart']['y']) ? $show['chart']['y'] : 'value') === 'value') {
                    $c = $show['chart'];
                    $kinds = GrowthOutputs::lineKinds();
                    $of = $kinds[$c['lines']['kind']];
                    $zs = [];
                    foreach ($c['lines']['values'] as $v) $zs[] = GrowthReference::lineZ($of, $v);
                    // the band is drawn between two more curves: the soft limits
                    $band = null;
                    if (!empty($c['bands'])) {
                        $band = [];
                        foreach (['rangeSoftLo', 'rangeSoftHi'] as $k) {
                            if (isset($n[$k]) && is_string($n[$k]) && $n[$k] !== '') {
                                $band[] = GrowthCurve::numText($n[$k]);
                                $zs[] = (float) $n[$k];
                            } else {
                                $band[] = null;
                            }
                        }
                    }
                    $fixed = isset($c['span']) && is_array($c['span']);
                    $span = GrowthCurve::span($entry, $fixed ? $c['span'] : null);
                    $key = GrowthCurve::key($id, $scale, $span, $c['lines']['kind'], $c['lines']['values'], $band);
                    if ($noSex !== null) {
                        $why['chart'] = $noSex;
                    } elseif (isset($setWhy[$key])) {
                        $why['chart'] = $setWhy[$key];
                    } elseif (!isset($sets[$key]) && $used() >= $cap) {
                        $why['chart'] = self::chartCapWhy($used(), $cap);
                    } else {
                        $set = isset($sets[$key]) ? $sets[$key] : null;
                        // Charts that share these curves may zoom differently: a
                        // fixed span never zooms, an "auto" one zooms to MAX_ZOOM.
                        // The curves are built for the deepest zoom any of them
                        // needs; a set built for a fixed span first drew a
                        // zoomable chart up to 1.43 plot units off, where 0.5 is
                        // the promise (RNG-5).
                        $zoom = $fixed ? 1 : GrowthCurve::MAX_ZOOM;
                        $redo = [];
                        if ($set !== null && isset($setZoom[$key]) && $setZoom[$key] < $zoom) {
                            foreach (['male', 'female'] as $s) {
                                if (array_key_exists($s, $set)) { $redo[] = $s; unset($set[$s]); }
                            }
                        }
                        $setZoom[$key] = isset($setZoom[$key]) ? max($setZoom[$key], $zoom) : $zoom;
                        if ($set === null) {
                            $at = count($c['lines']['values']);
                            $bandAt = null;
                            if ($band !== null) {
                                $bandAt = [$band[0] === null ? null : $at, $band[1] === null ? null : $at + ($band[0] === null ? 0 : 1)];
                            }
                            $set = ['kind' => $c['lines']['kind'], 'values' => $c['lines']['values'], 'band' => $bandAt,
                                    'span' => $span, 'xScale' => $table['scale']];
                        }
                        foreach (array_values(array_unique(array_merge($redo, $sexes))) as $sex) {
                            if (array_key_exists($sex, $set)) continue;
                            $b = GrowthCurve::build($entry, $table, $sex, $zs, $span, $scale, $setZoom[$key]);
                            if (isset($b['why'])) {
                                $setWhy[$key] = $b['why'];
                                break;
                            }
                            $set[$sex] = $b === null ? null : ['d' => $b['d'], 'lines' => $b['lines']];
                            // the least the y axis spans, when the lines do not reach it
                            if ($b !== null && ($b['extent'][0] !== null || $b['extent'][1] !== null)) $set[$sex]['extent'] = $b['extent'];
                        }
                        if (isset($setWhy[$key])) {
                            // every rule drawing these curves is told why; the set is not sent
                            $why['chart'] = $setWhy[$key];
                            unset($sets[$key]);
                        } else {
                            $sets[$key] = $set;
                            $add['growthCurveKey'] = $key;
                        }
                    }
                }
                if (isset($show['table']['rows']) && $show['table']['rows'] === 'curve' && !isset($why['table'])) {
                    $t = $show['table'];
                    $tier = isset($n['rangeReturnLimits']) && $n['rangeReturnLimits'] === 'hard' ? 'Hard' : 'Soft';
                    $lim = function ($k) use ($n) { return isset($n[$k]) && is_string($n[$k]) && $n[$k] !== '' ? $n[$k] : null; };
                    $ctx = ['limits' => ['lo' => $lim('range' . $tier . 'Lo'), 'hi' => $lim('range' . $tier . 'Hi')],
                            'decimals' => isset($n['rangeDecimals']) ? (int) $n['rangeDecimals'] : 1,
                            'percentileDecimals' => isset($n['rangePercentileDecimals']) ? (int) $n['rangePercentileDecimals']
                                : GrowthReference::DEFAULT_PERCENTILE_DECIMALS,
                            'comma' => !empty($n['decimalComma']), 'scale' => $scale,
                            'unit' => isset($n['rangeUnit']) && is_string($n['rangeUnit']) && $n['rangeUnit'] !== '' ? $n['rangeUnit'] : null];
                    $held = json_encode([$id, $t['span'], $t['step'], $t['columns'], $ctx]);
                    if ($noSex !== null) {
                        $why['table'] = $noSex;
                    } elseif (!isset($tableKeys[$held]) && $used() >= $cap) {
                        $why['table'] = self::chartCapWhy($used(), $cap);
                    } else {
                        if (!isset($tableKeys[$held])) {
                            $tableKeys[$held] = 't' . count($tableKeys);
                            $tables[$tableKeys[$held]] = [];
                        }
                        $tk = $tableKeys[$held];
                        foreach ($sexes as $sex) {
                            if (!isset($tables[$tk][$sex])) {
                                $tables[$tk][$sex] = GrowthCurve::tableRows($entry, $table, $sex, $t['span'], $t['step'], $t['columns'], $ctx);
                            }
                        }
                        $add['growthTableKey'] = $tk;
                    }
                }
                if ($why) $add['growthChartWhy'] = $why;
                if (!$add) continue;
                if ($branched) $config['rules'][$i]['branches'][$bi] = $add + $config['rules'][$i]['branches'][$bi];
                else $config['rules'][$i] = $add + $config['rules'][$i];
            }
        }
        // a set given up after an earlier rule took it (its other sex could
        // not be sent): that rule is told why too
        if ($setWhy) {
            foreach ($config['rules'] as $i => $r) {
                if (!is_array($r)) continue;
                $branched = isset($r['branches']) && is_array($r['branches']);
                foreach ($branched ? $r['branches'] : [$r] as $bi => $n) {
                    if (!is_array($n) || !isset($n['growthCurveKey']) || !isset($setWhy[$n['growthCurveKey']])) continue;
                    $n['growthChartWhy'] = ['chart' => $setWhy[$n['growthCurveKey']]]
                        + (isset($n['growthChartWhy']) && is_array($n['growthChartWhy']) ? $n['growthChartWhy'] : []);
                    unset($n['growthCurveKey']);
                    if ($branched) $config['rules'][$i]['branches'][$bi] = $n;
                    else $config['rules'][$i] = $n;
                }
            }
        }
        if ($sets) $config['growthCurves'] = $sets;
        if ($tables) $config['growthCurveTables'] = $tables;
        return $config;
    }

    /** Why a chart or a table of reference values is left off this page: the "pageCharts" cap. */
    private static function chartCapWhy($count, $cap)
    {
        if ($cap === 0) {
            return 'this server shows no growth charts or tables of reference values on a page ("pageCharts" is 0). '
                . 'The check itself is not affected.';
        }
        return 'this form already shows ' . $count . ' growth chart' . ($count === 1 ? '' : 's')
            . ' or table' . ($count === 1 ? '' : 's') . ' of reference values, the most one page may show (' . $cap
            . '). The check itself is not affected.';
    }

    /** Two pages' reads of one reference together: every row either needs. */
    private static function mergePageNeed(array $a, array $b)
    {
        return ['sexes' => ['male' => !empty($a['sexes']['male']) || !empty($b['sexes']['male']),
                            'female' => !empty($a['sexes']['female']) || !empty($b['sexes']['female'])],
                'xs' => ($a['xs'] === null || $b['xs'] === null) ? null : array_merge($a['xs'], $b['xs'])];
    }

    /** True when foldOperand withheld one of this rule's or branch's operands. */
    private function anyOperandWithheld(array $node)
    {
        foreach (ModeRegistry::operandKeys() as $spec) {
            $op = isset($node[$spec['op']]) ? $node[$spec['op']] : null;
            if (is_array($op) && isset($op[0]) && $op[0] === 'withheld') return true;
        }
        return false;
    }

    /**
     * Resolve every "when" condition for THIS page and attach the folded
     * result as the rule's/branch's `whenAst` (SEC-005).
     *
     * A condition may reference fields that are not on the instrument being
     * rendered. Their values must never be sent to the browser: a survey
     * respondent, or a user without rights to that instrument, can read
     * anything the page carries. So each comparison over such a field is
     * evaluated HERE and shipped as a boolean (Logic::fold); comparisons over
     * fields of this instrument stay live and the browser reads them from the
     * form. The page ends up carrying field names, the designer's own
     * literals, and booleans — never a record value.
     *
     * Values are read in ONE getData call for all rules. Without a record
     * (a brand-new form) there is nothing to read and every off-page
     * comparison folds against '' — exactly what REDCap's own branching sees.
     *
     * $alsoRead: fields the page build reads later for this same entry (the
     * saved values of the today-relative @UVWINDOW fields, windowSavedValues).
     * They ride on this call and are kept in $pageRead for that reader, so a
     * page with such a rule asks REDCap for the record once, not twice
     * (WIN-9). They take no part in the folding.
     */
    private function foldRuleConditions(array $rules, $pid, $record, $instrument, $event_id, $repeat_instance, $context = 'form', array $alsoRead = [])
    {
        // nothing read for an earlier page build is handed to this one (WIN-9)
        $this->pageRead = null;
        // condition text => parsed AST, for every live rule/branch on the page
        $asts = [];
        $refs = [];
        $hasOperands = false;
        foreach ($rules as $r) {
            if (!empty($r['configError'])) continue;
            // Both the "when" gate and the "assert" test (constraint mode) are
            // folded the same way: a comparison the browser can read live stays
            // live; one needing an off-instrument field is settled on the server.
            foreach (ModeRegistry::conditionTextsByKey($r) as list($k, $w)) {
                if (isset($asts[$w])) continue;
                $p = Logic::parse($w, ModeRegistry::condOptions($k, ['arith' => true]));
                if (empty($p['ok'])) continue; // a bad condition is already a configError rule
                $asts[$w] = $p['ast'];
                foreach (Logic::referencedFields($p['ast']) as $ref) $refs[$ref[0]] = true;
            }
            // An operand ("from" of @UVWINDOW) is a VALUE the verdict reads, not
            // a comparison, so it cannot be settled to a boolean here; see
            // $foldOperand below.
            foreach (ModeRegistry::operandTexts($r) as $text) {
                $op = ModeRegistry::operandRef($text);
                if ($op === null) continue;
                $refs[$op[1]] = true;
                $hasOperands = true;
            }
        }
        if (!$asts && !$hasOperands) return $rules;

        // Fields the browser can read on this page. An UNKNOWN instrument means
        // the dictionary is unavailable, so we cannot tell what is on the page:
        // nothing is live, and every rule is deferred below. Declaring the refs
        // live instead (the pre-1.6.0 fallback) shipped live ['ref', …] operands
        // for fields that are not in the DOM, which the browser then read as ''
        // and validated against — a verdict computed from a value it never had
        // (M-03). $live = [] alone is not enough: with no live side fold() never
        // sets $frozen, so the deferral has to be forced explicitly.
        $live = $this->fieldsOnInstrument($pid, $instrument);
        $unknownForm = ($live === null);
        if ($unknownForm) $live = [];
        // A survey shown one section per page renders only this page's fields,
        // so a field answered on another page is off-page like a field of
        // another form, and is settled here from the saved response (REQ-4).
        // When the survey has several pages and the one being drawn cannot be
        // told, the fields on the page are unknown, as with an unknown form:
        // nothing is live and every rule with a condition is deferred (AST-6).
        $unknownPage = false;
        // The fields of the survey's other pages: not live here, but the
        // respondent's to change by going back (Logic::fold, $controlled).
        $controlled = [];
        if (!$unknownForm && $context === 'survey') {
            $page = $this->surveyPageFields($pid, $instrument);
            if ($page !== null) {
                $controlled = array_diff_key($live, $page);
                $live = array_intersect_key($live, $page);
            } elseif ($this->surveyPageUnknown($pid, $instrument)) {
                $unknownPage = true;
                $unknownForm = true;
                $live = [];
            }
        }

        $values = [];
        $resolution = [];
        if ($refs && $record !== null && $record !== '') {
            $read = array_values(array_unique(array_merge(array_map('strval', array_keys($refs)), array_map('strval', $alsoRead))));
            try {
                $values = $this->readValues($pid, $record, $read, $event_id, $instrument, $repeat_instance, true, $resolution);
                // Kept whole for windowSavedValues (WIN-9); the folding below
                // sees the fields its conditions name, as before.
                $this->pageRead = ['key' => self::pageReadKey($pid, $record, $instrument, $event_id, $repeat_instance),
                                   'fields' => array_fill_keys($read, true), 'values' => $values, 'resolution' => $resolution];
                $values = array_intersect_key($values, $refs);
                $resolution = array_intersect_key($resolution, $refs);
            } catch (\Throwable $e) {
                // readValues already reports 'unreadable' per field for a failed
                // read; this catch only covers a throw from outside it.
                $resolution = [];
                foreach (array_keys($refs) as $rf) $resolution[$rf] = 'unreadable';
            }
        }

        // Off-page fields this viewer is already entitled to read. Their values
        // may be baked into the shipped condition so a cross-form comparison
        // stays LIVE instead of freezing at page-load truth (see Logic::fold).
        $disclosable = $this->disclosableFields($pid, $context, array_keys($refs), $instrument);

        // Conditions that read a field this person may not read. Such a
        // comparison is sent as its answer, true or false; beside the text of
        // the condition that answer is the saved value ("[status]='1'", true).
        // clientShape() sends words in place of the text (CHOICES-10). A survey
        // page never carries a text.
        $closed = [];   // condition text => true
        if ($context !== 'survey') {
            foreach ($asts as $w => $ast) {
                foreach (Logic::referencedFields($ast) as $ref) {
                    if (!isset($live[$ref[0]]) && !isset($disclosable[$ref[0]])) { $closed[$w] = true; break; }
                }
            }
        }

        // A field we could not actually resolve must never be baked and must
        // never be evaluated: baking it would ship ['lit',''] and validate the
        // user's keystrokes against a value we never read, which is exactly the
        // frozen-verdict class 1.6.0 set out to remove (H-01/H-04/M-01).
        $unresolved = [];
        foreach ($resolution as $f => $state) {
            if ($state !== 'ok') {
                $unresolved[$f] = $state;
                unset($disclosable[$f]);
            }
        }

        // Every condition is folded once per ROLE (gate / assert polarity) and
        // once per CASE MODE: text => [0 => case-insensitive (the default),
        // 1 => case-sensitive], and a test also 2 => "exact" (AST-2). Two
        // rules may share a condition string and differ only in
        // "caseSensitive" or "exact", and an off-page comparison settled to a
        // constant under one mode is not the constant the other would produce.
        $folded = [];
        $foldedAssert = [];
        $numbers = $this->conditionNumbers($pid);
        $codes = $pid !== null ? $this->missingDataCodes($pid) : [];
        $frozen = [];   // condition text => a live side had to be given up
        $blocked = [];  // condition text => field => why it could not be resolved
        $snapshot = []; // condition text => off-page fields baked at render time
        // Arithmetic settled here pays out of the record's evaluation budget, and
        // each comparison's is worked out once for all its folds (Logic::fold).
        $charge = $pid !== null ? $this->evaluationCharge($pid) : null;
        $arithMemo = [];
        foreach ($asts as $w => $ast) {
            $f = false;
            $b = [];
            $sn = [];
            $folded[$w] = [];
            $folded[$w][0] = Logic::fold($ast, $values, $live, $disclosable, $f, $unresolved, $b, $sn, Logic::BLANK_INERT, false, $numbers, $codes, false, $charge, $arithMemo, $controlled);
            // Freshness diagnostics come from reference resolution and liveness
            // alone, never from a verdict, so the pass above already recorded
            // them; this one discards its own.
            $fCs = false;
            $bCs = [];
            $snCs = [];
            $folded[$w][1] = Logic::fold($ast, $values, $live, $disclosable, $fCs, $unresolved, $bCs, $snCs, Logic::BLANK_INERT, true, $numbers, $codes, false, $charge, $arithMemo, $controlled);
            $frozen[$w] = $f || $unknownForm;
            $blocked[$w] = $b;
            $snapshot[$w] = $sn;
            // FOLDED TWICE, because this map is keyed by condition TEXT and one
            // string may legally serve as both a gate and a test — the same rule
            // can carry {"assert":"[a]<=[b]","when":"[a]<=[b]"}. A comparison
            // settled off-page becomes ['const', bool], and since a blank
            // operand now settles to the CALLER's polarity (CRIT-01), one
            // constant cannot stand for both roles: the gate copy would ship an
            // assert's "passes" as "this rule applies". Parsing stays single
            // pass; only the fold is repeated, over a handful of small ASTs.
            // The freshness diagnostics come from reference resolution and
            // liveness alone — never from a verdict — so this pass discards
            // them rather than overwriting the ones above.
            // A test has a third text mode, "exact" (index 2, testTextMode).
            foreach ([0 => false, 1 => true, 2 => Logic::EXACT] as $cs => $mode) {
                $f2 = false;
                $b2 = [];
                $sn2 = [];
                $foldedAssert[$w][$cs] = Logic::fold($ast, $values, $live, $disclosable, $f2, $unresolved, $b2, $sn2, Logic::BLANK_PASSES, $mode, $numbers, $codes, false, $charge, $arithMemo, $controlled);
            }
        }
        // The message of a rule that rests on these fields names them. One on a
        // form this person may not open travels as "": the page then says "a
        // value on another form" (QRID_snapshotNote), not which one.
        $named = function (array $fields) use ($disclosable) {
            return array_values(array_unique(array_map(function ($f) use ($disclosable) {
                return isset($disclosable[$f]) ? (string) $f : '';
            }, array_keys($fields))));
        };
        // With the form unknown, NOTHING is live — not because these fields are
        // genuinely elsewhere but because we cannot see the page at all. Every
        // comparison therefore looks fully off-page. Naming those fields as a
        // snapshot would dress "we cannot tell" up as a freshness warning; the
        // rule is deferred below with its own, accurate reason.
        if ($unknownForm) foreach ($snapshot as $w => $_) $snapshot[$w] = [];
        // Surface every unresolved reference as a visible configuration notice
        // rather than a silent non-verdict. Reasons are collected PER RULE: a
        // page-global list assigned to whichever rule deferred first blamed that
        // rule for a field its own condition never mentions, and told the rule
        // whose problem it actually was nothing at all.
        $notes = [];    // rule index => [reason, ...]
        // A condition that compares what is typed here with an answer this
        // person may not read. The rule is off on this page for them alone, and
        // the audit does check it. It used to be off without a word (CHOICES-3).
        $held = function ($cond) use ($frozen, $blocked, $context, $unknownForm) {
            return $context !== 'survey' && !$unknownForm && !empty($frozen[$cond]) && empty($blocked[$cond]);
        };
        $noteFor = function ($i, $cond) use ($blocked, &$notes) {
            foreach (isset($blocked[$cond]) ? $blocked[$cond] : [] as $field => $state) {
                $notes[$i][$field . '|' . $state] = self::resolutionProblem($state, $field);
            }
        };
        // An OPERAND cannot fold to a boolean: the verdict compares it with
        // what the user types. Five outcomes, in this order:
        //   unresolved         deferred, with the reason
        //   form unknown       deferred (the reason is added at the end)
        //   on this page       live ['ref', field, null], read as typed
        //   entitled off-page  its saved value as ['lit', Y-M-D] plus a
        //                      snapshot note, so the client never blocks on it
        //   anything else      ['withheld']: a survey respondent or a user
        //                      without rights to that form must not see the
        //                      value, and a window built from it would show it.
        //                      The rule stays live for what does not need it
        //                      ("notFuture", "notPast"); the browser says the rest is
        //                      checked after saving.
        // $withhold (ModeRegistry::withholds): the rule checks something that
        // does not need this operand (@UVWINDOW "notFuture" or "notPast"), so an unresolved
        // one is withheld, with its reason ('withheldWhy'), and the rule stays live.
        $foldOperand = function ($text, $withhold = false) use ($live, $values, $disclosable, $unresolved, $unknownForm) {
            $out = ['op' => null, 'deferred' => true, 'why' => [], 'snapshot' => []];
            $op = ModeRegistry::operandRef($text);
            if ($op === null) return $out;
            $f = (string) $op[1];
            if (isset($unresolved[$f])) {
                $out['why'][$f . '|' . $unresolved[$f]] = self::resolutionProblem($unresolved[$f], $f);
                if ($withhold) {
                    $out['op'] = ['withheld'];
                    $out['deferred'] = false;
                    $out['withheldWhy'] = true;
                }
                return $out;
            }
            if ($unknownForm) return $out;
            if (isset($live[$f])) {
                $out['op'] = ['ref', $f, null];
                $out['deferred'] = false;
                return $out;
            }
            $out['deferred'] = false;
            if (isset($disclosable[$f])) {
                $v = isset($values[$f]) ? $values[$f] : '';
                $out['op'] = ['lit', is_array($v) ? '' : (string) $v];
                $out['snapshot'][$f] = true;
            } else {
                $out['op'] = ['withheld'];
            }
            return $out;
        };
        foreach ($rules as $i => $r) {
            if (!empty($r['configError'])) continue;
            // Off-page operands are read ONCE, when the page is built. If someone
            // edits that other form in another tab the verdict here goes stale,
            // and a wrong HARD block would otherwise be a dead end with no
            // explanation (M-02). Name the fields so the client can downgrade the
            // rule to advisory and tell the user to reload. The set is collected
            // across the "when" AND the "assert": staleness in the gate decides
            // whether the rule APPLIES, which is exactly as wrong as a stale
            // verdict, and a rule-level key is written once at the end so the
            // second condition cannot overwrite the first's fields (H-01).
            $snapFields = [];
            // A snapshot read by a condition (not by the "from" date itself): whether
            // the rule applies may be stale, so not even "notFuture" blocks.
            $gateSnap = false;
            foreach (ModeRegistry::conditionTextsByKey(array_diff_key($r, ['branches' => true])) as list(, $w)) {
                if (isset($closed[$w])) $rules[$i]['_closed'] = true;
                if ($held($w)) $notes[$i]['held'] = TemporalRules::HELD_WHY;
            }
            if (isset($r['when']) && isset($folded[$r['when']])) {
                $rules[$i]['whenAst'] = $folded[$r['when']][empty($r['caseSensitive']) ? 0 : 1];
                // An unresolvable "when" gates on a value we never read, so the
                // rule must not act on it either.
                if (!empty($blocked[$r['when']])) { $rules[$i]['deferred'] = true; $noteFor($i, $r['when']); }
                // A gate that had to give up a live side is stale in the same way
                // an assert is: defer rather than gate on page-load truth.
                if (!empty($frozen[$r['when']])) $rules[$i]['deferred'] = true;
                foreach (isset($snapshot[$r['when']]) ? $snapshot[$r['when']] : [] as $sf => $_) { $snapFields[$sf] = true; $gateSnap = true; }
            }
            // The TEST conditions ("assert", and any a mode declares with role
            // "test" in php/modes.json) fold with the test polarity.
            foreach (ModeRegistry::refKeys('cond', 'test') as $rk) {
                $tk = $rk['key'];
                if (!isset($r[$tk]) || !isset($folded[$r[$tk]])) continue;
                $rules[$i][$rk['ast']] = $foldedAssert[$r[$tk]][self::testModeIndex($r)];
                // A frozen TEST must never block: its verdict is stale the
                // moment the user types, and the post-save audit re-checks it.
                if (!empty($frozen[$r[$tk]])) $rules[$i]['deferred'] = true;
                if (!empty($blocked[$r[$tk]])) $noteFor($i, $r[$tk]);
                foreach (isset($snapshot[$r[$tk]]) ? $snapshot[$r[$tk]] : [] as $sf => $_) { $snapFields[$sf] = true; $gateSnap = true; }
            }
            foreach (ModeRegistry::operandKeys() as $rk) {
                if (!isset($r[$rk['key']])) continue;
                $fo = $foldOperand($r[$rk['key']], ModeRegistry::withholds($rk, $r));
                if ($fo['op'] !== null) $rules[$i][$rk['op']] = $fo['op'];
                if ($fo['deferred']) $rules[$i]['deferred'] = true;
                if (!empty($fo['withheldWhy'])) $rules[$i][$rk['op'] . 'Why'] = array_values($fo['why']);
                else foreach ($fo['why'] as $wk => $wt) $notes[$i][$wk] = $wt;
                foreach ($fo['snapshot'] as $sf => $_) $snapFields[$sf] = true;
            }
            if ($snapFields) $rules[$i]['snapshotFields'] = $named($snapFields);
            if ($gateSnap) $rules[$i]['snapshotGate'] = true;
            if (isset($r['branches']) && is_array($r['branches'])) {
                // Both marks below are kept PER BRANCH GROUP. A mode with groups
                // (@UVRANGE: one per reference) chooses a branch once per group
                // (Branching, QRID_activeVariants), so one reference's selector
                // says nothing about which branch of another applies; collected
                // across the rule, a saved value read by one reference's "when"
                // made every other reference on the field advisory. A mode with
                // no groups has one group, which is the whole rule, as before.
                $groupKey = ModeRegistry::branchGroup(ModeRegistry::modeOfType(isset($r['type']) ? $r['type'] : ''));
                // An unresolved SELECTOR makes the branch decision undecidable, and
                // the client would otherwise fall through to the fallback branch and
                // enforce it (H-01). Mark EVERY branch of the group deferred, not
                // just the blocked one, so no branch of it can be selected and
                // enforced on this page.
                $selectorBlocked = [];   // group => field => state
                // A SELECTOR settled on the server picks the branch from page-load
                // truth. Whichever branch that turns out to be, its verdict rests
                // on a value that may already have changed, so the staleness
                // belongs to the whole group — every branch of it is marked,
                // because only the selected one's BLOCK setting is ever consulted
                // (H-01).
                $selectorSnapshot = [];  // group => field => true
                // A FROZEN selector (it reads a field this viewer may not read)
                // carries no verdict at all (Logic::fold, RT-S1), so it can choose
                // no branch: like a blocked one, it defers its whole group, or the
                // page would enforce the fallback branch (RT-S2).
                $selectorFrozen = [];    // group => true
                $selectorHeld = [];      // group => true: frozen for this person alone ($held)
                $groupsSeen = [];
                foreach ($r['branches'] as $bi => $b) {
                    $g = Branching::groupOf($b, $groupKey);
                    $groupsSeen[$g] = true;
                    if (!isset($b['when']) || $b['when'] === '') continue;
                    if (!empty($blocked[$b['when']])) {
                        foreach ($blocked[$b['when']] as $bf => $bstate) $selectorBlocked[$g][$bf] = $bstate;
                    }
                    foreach (isset($snapshot[$b['when']]) ? $snapshot[$b['when']] : [] as $sf => $_) $selectorSnapshot[$g][$sf] = true;
                    if (!empty($frozen[$b['when']])) $selectorFrozen[$g] = true;
                    if ($held($b['when'])) $selectorHeld[$g] = true;
                }
                $severalGroups = count($groupsSeen) > 1;
                foreach ($r['branches'] as $bi => $b) {
                    $g = Branching::groupOf($b, $groupKey);
                    $gBlocked = isset($selectorBlocked[$g]) ? $selectorBlocked[$g] : [];
                    $bWhy = [];
                    $bSnap = isset($selectorSnapshot[$g]) ? $selectorSnapshot[$g] : [];
                    $bGate = (bool) $bSnap;
                    foreach (ModeRegistry::conditionTextsByKey($b) as list(, $w)) {
                        if (isset($closed[$w])) $rules[$i]['branches'][$bi]['_closed'] = true;
                        if ($held($w)) $bWhy['held'] = TemporalRules::HELD_WHY;
                    }
                    if (isset($b['when']) && isset($folded[$b['when']])) {
                        $rules[$i]['branches'][$bi]['whenAst'] = $folded[$b['when']][empty($b['caseSensitive']) ? 0 : 1];
                        if (!empty($blocked[$b['when']])) {
                            $rules[$i]['branches'][$bi]['deferred'] = true;
                            $noteFor($i, $b['when']);
                            foreach ($blocked[$b['when']] as $bf => $bs) $bWhy[$bf . '|' . $bs] = self::resolutionProblem($bs, $bf);
                        }
                        if (!empty($frozen[$b['when']])) $rules[$i]['branches'][$bi]['deferred'] = true;
                    }
                    foreach (ModeRegistry::refKeys('cond', 'test') as $rk) {
                        $tk = $rk['key'];
                        if (!isset($b[$tk]) || !isset($folded[$b[$tk]])) continue;
                        $rules[$i]['branches'][$bi][$rk['ast']] = $foldedAssert[$b[$tk]][self::testModeIndex($b)];
                        if (!empty($frozen[$b[$tk]])) $rules[$i]['branches'][$bi]['deferred'] = true;
                        if (!empty($blocked[$b[$tk]])) {
                            $noteFor($i, $b[$tk]);
                            foreach ($blocked[$b[$tk]] as $bf => $bs) $bWhy[$bf . '|' . $bs] = self::resolutionProblem($bs, $bf);
                        }
                        foreach (isset($snapshot[$b[$tk]]) ? $snapshot[$b[$tk]] : [] as $sf => $_) { $bSnap[$sf] = true; $bGate = true; }
                    }
                    foreach (ModeRegistry::operandKeys() as $rk) {
                        if (!isset($b[$rk['key']])) continue;
                        $fo = $foldOperand($b[$rk['key']], ModeRegistry::withholds($rk, $b));
                        if ($fo['op'] !== null) $rules[$i]['branches'][$bi][$rk['op']] = $fo['op'];
                        if ($fo['deferred']) $rules[$i]['branches'][$bi]['deferred'] = true;
                        if (!empty($fo['withheldWhy'])) $rules[$i]['branches'][$bi][$rk['op'] . 'Why'] = array_values($fo['why']);
                        else foreach ($fo['why'] as $wk => $wt) { $bWhy[$wk] = $wt; $notes[$i][$wk] = $wt; }
                        foreach ($fo['snapshot'] as $sf => $_) $bSnap[$sf] = true;
                    }
                    // M-01: branch configs never inherit rule-level keys on the
                    // client, so a branch's snapshot/deferral diagnostics have to
                    // be written ONTO the branch or they are silently dropped.
                    if ($bSnap) $rules[$i]['branches'][$bi]['snapshotFields'] = $named($bSnap);
                    if ($bGate) $rules[$i]['branches'][$bi]['snapshotGate'] = true;
                    if ($gBlocked) {
                        $rules[$i]['branches'][$bi]['deferred'] = true;
                        // With other groups beside it, the page names this
                        // group's deferral whether or not any of its
                        // conditions holds (QRID_buildVariants).
                        if ($severalGroups) $rules[$i]['branches'][$bi]['selectorBlocked'] = true;
                        foreach ($gBlocked as $bf => $bs) $bWhy[$bf . '|' . $bs] = self::resolutionProblem($bs, $bf);
                    }
                    if (isset($selectorFrozen[$g])) $rules[$i]['branches'][$bi]['deferred'] = true;
                    if (isset($selectorHeld[$g])) $bWhy['held'] = TemporalRules::HELD_WHY;
                    if ($bWhy) $rules[$i]['branches'][$bi]['deferredWhy'] = array_values($bWhy);
                    if (array_keys($bWhy) === ['held']) $rules[$i]['branches'][$bi]['deferredChecked'] = true;
                }
                // Only when no group can choose a branch is the field not
                // checked here at all.
                if (($selectorBlocked || $selectorFrozen) && count($selectorBlocked + $selectorFrozen) === count($groupsSeen)) {
                    $rules[$i]['deferred'] = true;
                    if ($selectorHeld) $notes[$i]['held'] = TemporalRules::HELD_WHY;
                    foreach ($selectorBlocked as $gBlocked) {
                        foreach ($gBlocked as $bf => $bs) {
                            $notes[$i][$bf . '|' . $bs] = self::resolutionProblem($bs, $bf)
                                . ' No branch can be chosen, so the field is not checked here.';
                        }
                    }
                }
            }
        }
        foreach ($notes as $i => $why) {
            if (!isset($rules[$i])) continue;
            $rules[$i]['deferredWhy'] = array_values($why);
            if (array_keys($why) === ['held']) $rules[$i]['deferredChecked'] = true;
        }
        // A rule deferred ONLY because the dictionary was unavailable has no
        // blocked field to name, but the designer still deserves a reason.
        if ($unknownForm) {
            foreach ($rules as $i => $r) {
                if (!empty($r['deferred']) && empty($rules[$i]['deferredWhy'])) {
                    $rules[$i]['deferredWhy'] = [$unknownPage
                        ? 'could not tell which page of the survey is shown, so the fields on it are unknown: the rule is '
                            . 'not checked here rather than checked against values that may not be on the page.'
                        : 'could not read the data dictionary for this project, so the '
                            . 'fields on this form are unknown — the rule is not checked here rather than '
                            . 'checked against values that may not be on the page.'];
                }
            }
        }
        return $rules;
    }

    /**
     * The off-page fields whose SAVED VALUE may be baked into this page's
     * conditions, as (field => true). Everything here fails CLOSED: any doubt
     * returns the field as non-disclosable, which costs only live reactivity
     * (the rule goes advisory and the server audit still RECORDS a violation
     * after the write — detection, not prevention), whereas
     * a wrong "yes" would put a record value in front of someone with no right
     * to it — the SEC-005 leak this module exists to prevent.
     *
     * Three gates, all required:
     *   1. Data entry only. A survey page is rendered for an unauthenticated
     *      respondent, so nothing is ever disclosable there.
     *   2. A REDCap-authenticated username.
     *   3. Per-INSTRUMENT rights for that user: REDCap's own granularity. A
     *      form the user may open is one whose values they can already read,
     *      so baking a value in discloses nothing new — this is exactly what
     *      REDCap's stock branching logic already ships to the page.
     *
     * Fields of the rendered instrument are excluded: they are live refs
     * already and never need a baked literal.
     */
    private function disclosableFields($pid, $context, array $refs, $instrument = null)
    {
        if ($context !== 'form' || !$refs) return [];
        try {
            $dd = $this->dataDictionary($pid);
            if (!$dd) return [];
            $out = [];
            // SHARED REFERENCE FIELDS (project setting shared-reference-fields):
            // fields the project named as readable by every signed-in person
            // at a data-entry form of the record, whatever their rights for
            // the form that holds them - a consent date every later form
            // counts its windows from. Gates 1 and 2 still hold: never a
            // survey page, and only a REDCap-authenticated user. Gate 3 is
            // what the project waived for these fields, and only these.
            if ($this->currentUsername() !== null) {
                $shared = $this->sharedReferenceFields($pid);
                foreach ($refs as $f) {
                    if (!isset($shared[$f]) || !isset($dd[$f]['form_name'])) continue;
                    if ($instrument !== null && $dd[$f]['form_name'] === $instrument) continue;  // already live
                    $out[$f] = true;
                }
            }
            $forms = $this->userFormRights($pid);
            if ($forms === null) return $out;
            $allForms = ($forms === true);
            foreach ($refs as $f) {
                if (!isset($dd[$f]['form_name'])) continue;          // unknown field -> no
                $form = $dd[$f]['form_name'];
                if ($instrument !== null && $form === $instrument) continue;  // already live
                // An administrator reads every instrument, so there is no map
                // to consult and nothing to bar.
                if (!$allForms && !array_key_exists($form, $forms)) continue;   // no entry -> no
                // A level that lets the user read the form, in either of the
                // ways REDCap writes one (ScanPageView::FORM_LEVELS).
                if (!$allForms && !ScanPageView::formLevelReads($forms[$form])) continue;
                $out[$f] = true;
            }
            return $out;
        } catch (\Throwable $e) {
            return [];   // fail closed
        }
    }

    /**
     * This user's per-instrument rights for $pid as (form_name => level), or
     * NULL when they cannot be established — which callers must treat as "no
     * rights", never as "all rights".
     *
     * Deliberately does NOT call \REDCap::getUserRights($pid) as the primary
     * source. That method's FIRST parameter is the user list, not the project
     * id, so passing a pid there returns rights for a user named "151" —
     * i.e. nothing — and the whole feature would go quietly inert on a real
     * REDCap while every mock passed. That is precisely how @UVUNIQUE shipped
     * dead in v1.4.0 (see the is_callable/method_exists note above), so the
     * framework-native User::getRights($pid) is tried FIRST and the static is
     * only a fallback, called with no arguments and filtered here by username.
     *
     * TRI-STATE, and every caller must handle all three:
     *   array  the per-instrument rights map
     *   true   EVERY instrument - a REDCap administrator, who has no rights row
     *   null   could not be established, which clears nothing
     *
     * `true` is not a convenience. Folding it into "an array containing every
     * form" would need the dictionary read here, and would make an
     * administrator's entitlement a snapshot that goes stale the moment an
     * instrument is added.
     */
    private function userFormRights($pid)
    {
        $user = $this->currentUsername();
        if ($user === null) return null;

        // 0. AN ADMINISTRATOR HAS NO RIGHTS ROW TO READ, and never needed one:
        //    a REDCap super-user bypasses project rights entirely. Returning
        //    null here - "rights could not be established" - made every
        //    instrument unclearable and the entitlement gate barred every rule,
        //    which on the first live pilot was indistinguishable from a user
        //    with genuinely no access. Asked of the framework, never inferred
        //    from the absence itself; see ScanPageView::isAdministrator().
        try {
            if (is_callable([$this, 'getUser'])
                    && ScanPageView::isAdministrator($this->getUser())) {
                return true;                      // every instrument; see the tri-state above
            }
        } catch (\Throwable $e) {
            Faults::swallow($e, 'UniversalValidator::userFormRights');
        }

        // 1. Framework-native: an unambiguous, project-scoped signature.
        try {
            if (is_callable([$this, 'getUser'])) {
                $u = $this->getUser();
                if ($u && is_callable([$u, 'getRights'])) {
                    $r = $u->getRights($pid);
                    // Some framework builds key rights BY PROJECT ID. Read
                    // through that shape, not past it: $r['forms'] on a pid-keyed
                    // array is simply unset, which reads here as "rights could
                    // not be established" - safe, but it silently disables the
                    // feature on those builds. ScanPageView::scanScope() already
                    // reads through it for group_id; this is the same shape, one
                    // helper over.
                    if (is_array($r) && isset($r[$pid]) && is_array($r[$pid])) $r = $r[$pid];
                    if (is_array($r) && isset($r['forms']) && is_array($r['forms'])) return $r['forms'];
                }
            }
        } catch (\Throwable $e) {
            Faults::swallow($e, 'UniversalValidator::userFormRights');
        }

        // 2. Fallback: the static, called with NO arguments so the parameter
        //    order cannot be got wrong, then keyed by username. It answers for
        //    the project of the REQUEST whatever $pid is, so it is not asked
        //    about any other project (rights elsewhere: userRightsIn()).
        try {
            if ($this->isOtherProject($pid)) return null;
            if (is_callable(['\REDCap', 'getUserRights'])) {
                $row = self::rightsRowOf(\REDCap::getUserRights(), $user);
                if (isset($row['forms']) && is_array($row['forms'])) return $row['forms'];
            }
        } catch (\Throwable $e) {
            Faults::swallow($e, 'UniversalValidator::userFormRights');
        }
        return null;   // fail closed
    }

    /**
     * One person's row of \REDCap::getUserRights(), or null. REDCap keys it
     * by the username in lower case, however the person signed in.
     */
    private static function rightsRowOf($all, $user)
    {
        if (!is_array($all)) return null;
        foreach ([(string) $user, strtolower((string) $user)] as $name) {
            if (isset($all[$name]) && is_array($all[$name])) return $all[$name];
        }
        return null;
    }

    /**
     * The authenticated username, or null when this request has none (survey
     * respondent, cron, API). Tries the External Modules user object first and
     * falls back to REDCap's USERID constant; both are guarded because neither
     * exists in every context this module runs in.
     */
    private function currentUsername()
    {
        try {
            if (is_callable([$this, 'getUser'])) {
                $u = $this->getUser();
                if ($u && is_callable([$u, 'getUsername'])) {
                    $name = $u->getUsername();
                    if (is_string($name) && $name !== '') return $name;
                }
            }
        } catch (\Throwable $e) {
            Faults::swallow($e, 'UniversalValidator::currentUsername');
        }
        if (defined('USERID')) {
            $name = constant('USERID');
            if (is_string($name) && $name !== '') return $name;
        }
        return null;
    }

    /**
     * Every field one rule READS: its own, its when/assert operands, and its
     * composite unique partners.
     *
     * The same three sources scanPlan() unions into $readSet, gathered per rule
     * rather than per project.
     *
     * IT IS NO LONGER THE ENTITLEMENT DERIVATION, and this sentence replaces one
     * that said it was ("kept beside them so the two cannot drift: a source
     * added to the read set and forgotten here would be a field the scan reads
     * and never checks the reader's right to"). That mechanism is gone: the
     * entitlement now comes from $readSet itself, in scanPlan(), because two
     * derivations of one set is two things that can drift and the drift is what
     * opened the hole. What remains for this helper is the per-rule form the
     * enforceFormRights gate needs - and that gate has no production caller.
     *
     * @return string[]
     */
    private static function ruleRefFields(array $r)
    {
        if (TemporalRules::extended($r)) return TemporalRules::fields($r);
        $out = [];
        foreach ((isset($r['fields']) && is_array($r['fields'])) ? $r['fields'] : [] as $f) {
            $out[(string) $f] = true;
        }
        foreach (ModeRegistry::refFields($r) as $f) $out[(string) $f] = true;
        return array_keys($out);
    }

    /**
     * Whether this reader may read $form, from REDCap's own per-instrument
     * rights. Fails CLOSED at every step.
     *
     * What a level gives is ScanPageView::FORM_LEVELS. A form with NO entry is not an
     * unrestricted form - it is a form the rights row says nothing about, and
     * saying nothing is not granting.
     */
    private static function mayReadForm($rights, $form)
    {
        // TRUE is userFormRights()'s "every instrument": a REDCap administrator,
        // who has no per-instrument rights row because a super-user does not
        // need one. Distinct from NULL, which is "could not be established" and
        // still clears nothing.
        if ($rights === true) return true;
        if (!is_array($rights)) return false;                  // unestablished -> clears nothing
        if (!array_key_exists($form, $rights)) return false;   // no entry -> no
        return ScanPageView::formLevelReads($rights[$form]);   // read only or more, nothing unknown (SEC-1)
    }

    /**
     * All active rules, from BOTH configuration channels:
     *   1. the repeatable "rules" project settings (module Configure dialog),
     *   2. @UVALIDATE field annotations (Online Designer / data dictionary CSV).
     * A field claimed by more than one rule gets a duplicate-rule config error on
     * the client, so the two channels cannot silently fight over a field.
     *
     * $fields: a live lookup asks about one field, so it passes that field and
     * only the rules it can be judged by are built: the field's own tags, the
     * settings rules, and each tag that can return a value, since a return
     * elsewhere can refuse the field's rule. Branching resolves sharing field by
     * field, so the rules on the field come out as the full list has them, but
     * for the other fields a merged rule names (tests/rule_scope_php.php). A
     * lookup reads only its own field of a rule. A page and a save build every
     * rule: staff see the configuration errors of every form (PRF-3).
     */
    /** @var array|null per-request memo: pid => resolved rule list */
    private $rulesMemo = [];

    private function getRules($pid = null, ?array $fields = null)
    {
        // Memoized per request. A finding cites a rule by ORDINAL, and the
        // report resolves that ordinal against getRules() again; unmemoized,
        // those were two independent reads, and anything that changed the rule
        // list between them shifted every ordinal so that every label, message
        // and assertion in the report attached to the wrong rule with nothing to
        // detect it. Stable rule identity is Tasks 5-6; this closes the window
        // in the meantime.
        $topts = $this->temporalOptions($pid, true);
        $key = (string) ($pid === null ? '' : $pid) . '|qualified=' . ($topts['qualified'] ? '1' : '0') . '|arith=' . (empty($topts['arith']) ? '0' : '1');
        if ($fields !== null) {
            $fields = array_values(array_unique(array_map('strval', $fields)));
            sort($fields);
            $key .= '|fields=' . implode(',', $fields);
        }
        if (array_key_exists($key, $this->rulesMemo)) return $this->rulesMemo[$key];

        // WHERE A RULE CAME FROM TRAVELS ON THE RULE.
        //
        // It used to be inferred from a count: the caller was expected to say
        // how many leading entries were settings rules, and everything after
        // that boundary was an annotation rule. No caller ever passed the
        // count, so every settings rule was named through the annotation branch
        // - and the count could not have been made correct anyway, because
        // Branching::resolve() below DROPS rules that lost every field to a
        // branch rule and APPENDS synthesized ones, so no integer boundary
        // survives it. A key on the rule does survive it: resolve() copies
        // surviving rules wholesale.
        $out = [];
        foreach ($this->getSettingRules($pid) as $r) { $r['_origin'] = 'settings'; $out[] = $r; }
        // A PROJECT WITH NO RULE STOPS HERE, before the dictionary is read
        // (FRM-10): no settings row names a field, and the database says that
        // no field's annotation holds a module tag. That answer is false only
        // on evidence (projectHasTags); when it cannot be told, the dictionary
        // is read as before. The empty list is an answer and is remembered.
        if (!$out && $this->projectHasTags($pid) === false) {
            $this->deltaHeldMemo = [];
            $this->deltaTagsMemo = [];
            return $this->rulesMemo[$key] = [];
        }
        $scope = $fields === null ? null : array_fill_keys($fields, true);
        foreach ($this->getAnnotationRules($pid, $scope) as $r) { $r['_origin'] = 'annotation'; $out[] = $r; }
        // Shared fields become explicit per-field branch rules (or config
        // errors when the sharing is illegal), so the client engine, the
        // audit, and the snapshot all consume one resolved structure.
        //
        // Stored only on success: a throw must NOT be memoized as an answer,
        // because a failed read judged as "no rules" is the H-05 mistake.
        //
        // And the DICTIONARY is part of "success". Annotation rules are read out
        // of it and setting rules are validated against it, so a list built
        // without one is not "no rules" - it is "we could not tell". Memoizing
        // that made one transient dictionary failure permanent for the request,
        // which is round 4's A4 defect one layer up: keying the dictionary cache
        // by pid did NOT let a later scan recover, because the poisoned answer
        // had already been stored here. Found by the probe written for A4.
        foreach ($out as &$candidate) {
            if (empty($candidate['configError']) && TemporalRules::extended($candidate)) {
                $dd = $this->dataDictionary($pid) ?: [];
                $errors = TemporalRules::validate($candidate);
                if (!isset($extendedShape)) {
                    $extendedShape = TemporalMetadata::load($pid, $dd, $shapeUnread);
                    // A rule judged against events that could not be read is
                    // a configuration error the project does not have (R5-4).
                    if ($shapeUnread) $this->noteConfigUnread($pid, 'the project\'s events');
                }
                $errors = array_merge($errors, TemporalRules::validateProject($candidate, $extendedShape));
                foreach (TemporalRules::fields($candidate) as $f) {
                    if ($dd && !isset($dd[$f])) $errors[] = 'Unknown referenced field: ' . $f . '.';
                    elseif (in_array($dd[$f]['field_type'] ?? '', ['file', 'descriptive'], true)) $errors[] = 'Referenced field has no comparable value: ' . $f . '.';
                }
                if (!$this->temporalOptions($pid)['qualified']) $errors[] = 'Enable event and instance references in project settings first.';
                if ($errors) $candidate['configError'] = implode(' ', $errors);
            }
        }
        unset($candidate);
        $resolved = $this->confirmPairs($this->justifyAcrossPages(self::applyJustify(self::markCounterChains(self::markReturnClashes(Branching::resolve($out)),
            $this->dataDictionary($pid) ?: [])), $pid), $pid);
        if ($this->dataDictionary($pid)) $this->rulesMemo[$key] = $resolved;
        return $resolved;
    }

    /**
     * A field takes the value of ONE rule. Two rules that return a value to the
     * same field would overwrite each other in whichever order the page and
     * the save run them, so both are refused, naming each other. Rules on one
     * field (branches) share their fields on purpose: only one is active. Two
     * branch groups of one rule (@UVRANGE: two references) are active at the
     * same time, so they may not share a field either.
     *
     * A rule that returns values may not read a field such a rule returns to
     * (its own or another's): the save works out every returned value from the
     * values saved before any is written, so a chain would write a value read
     * one save late, and the page would follow it only a few steps. The rule
     * that reads is refused, naming the rule that writes.
     *
     * A rule of a locking mode (@UVWRITEONCE) may not lock a field another
     * rule returns to: the save writes a returned value again every time, so
     * the lock would either undo the rule or be broken by it. The lock is
     * refused on that field alone, naming the rule that writes: tags that are
     * written alike on several fields are one rule (AnnotationRules::groupMulti),
     * so the field is split off into a rule of its own and the others keep
     * their lock.
     */
    private static function markReturnClashes(array $rules)
    {
        $owner = [];    // target field => index of the rule that claimed it first
        $clash = [];    // rule index => [target field => the other rule's index]
        $why = [];      // rule index => further reasons
        foreach ($rules as $i => $r) {
            if (!is_array($r) || !empty($r['configError'])) continue;
            // One tag written the same way on several fields is one rule with
            // several fields (AnnotationRules::groupMulti), so it is the only
            // owner here, while the value of each field would write the same
            // fields.
            $targets = ModeRegistry::returnFields($r);
            $own = isset($r['fields']) && is_array($r['fields']) ? array_values(array_unique($r['fields'])) : [];
            if ($targets && count($own) > 1) {
                $why[$i][] = 'it is on ' . count($own) . ' fields ("' . implode('", "', $own) . '"), and each would write "['
                    . implode(']", "[', $targets) . ']" — a field takes the value of one rule, so give each field a "return" of its own.';
            }
            foreach ($targets as $f) {
                if (isset($owner[$f]) && $owner[$f] !== $i) {
                    $clash[$i][$f] = $owner[$f];
                    $clash[$owner[$f]][$f] = $i;
                } else {
                    $owner[$f] = $i;
                }
            }
            if (!isset($r['branches']) || !is_array($r['branches'])) continue;
            $mode = ModeRegistry::modeOfType(isset($r['type']) ? $r['type'] : '');
            $key = ModeRegistry::branchGroup($mode);
            if ($key === null) continue;
            $groups = [];
            foreach ($r['branches'] as $b) if (is_array($b)) $groups[Branching::groupOf($b, $key)] = true;
            $seen = [];     // field => the group that returns to it
            $name = ModeRegistry::branchGroupName($mode) ?: 'group';
            $label = function ($x) use ($name) { return $x === '' ? 'the limits without a ' . $name : $name . ' "' . $x . '"'; };
            foreach (array_keys($groups) as $g) {
                foreach (ModeRegistry::returnFields($r, (string) $g) as $f) {
                    if (isset($seen[$f]) && $seen[$f] !== (string) $g) {
                        $why[$i][] = '"[' . $f . ']" is returned to by both ' . $label($seen[$f]) . ' and ' . $label((string) $g)
                            . ', which are judged at the same time — give each its own fields.';
                    } else {
                        $seen[$f] = (string) $g;
                    }
                }
            }
        }
        foreach ($rules as $i => $r) {
            if (!is_array($r) || !empty($r['configError']) || !ModeRegistry::returnFields($r)) continue;
            foreach (TemporalRules::fields($r) as $f) {
                if (!isset($owner[$f])) continue;
                $by = $owner[$f] === $i ? 'this rule' : 'the rule on "' . (isset($rules[$owner[$f]]['fields'][0]) ? $rules[$owner[$f]]['fields'][0] : '?') . '"';
                $why[$i][] = 'it reads "[' . $f . ']", which ' . $by . ' returns a value to — a rule that returns values never '
                    . 'reads a returned value, since the save works every returned value out before it writes any.';
            }
        }
        foreach ($clash as $i => $fields) {
            $parts = [];
            foreach ($fields as $f => $other) {
                $of = isset($rules[$other]['fields'][0]) ? $rules[$other]['fields'][0] : '?';
                $parts[] = '"[' . $f . ']" (also written by the rule on "' . $of . '")';
            }
            $rules[$i]['configError'] = 'a field takes the value of one rule, and this rule\'s "return" shares '
                . implode(', ', $parts) . ' — give each rule its own fields.';
        }
        foreach ($why as $i => $list) {
            if (!empty($rules[$i]['configError'])) continue;
            $rules[$i]['configError'] = ModeRegistry::tagOfType(isset($rules[$i]['type']) ? $rules[$i]['type'] : '')
                . ' "return": ' . implode(' ', array_values(array_unique($list)));
        }
        $split = [];
        foreach ($rules as $i => $r) {
            if (!is_array($r) || !empty($r['configError'])) continue;
            $lockWhy = ModeRegistry::lockReturnWhy(ModeRegistry::modeOfType(isset($r['type']) ? $r['type'] : ''));
            if ($lockWhy === null) continue;
            $fields = isset($r['fields']) && is_array($r['fields']) ? $r['fields'] : [];
            $keep = [];
            $mine = [];     // this rule's refusals, in field order
            foreach ($fields as $f) {
                // a returning rule that is itself refused returns nothing
                if (!isset($owner[$f]) || $owner[$f] === $i || !empty($rules[$owner[$f]]['configError'])) { $keep[] = $f; continue; }
                $by = isset($rules[$owner[$f]]['fields'][0]) ? (string) $rules[$owner[$f]]['fields'][0] : '?';
                $mine[] = array_merge($r, ['fields' => [$f], 'configError' => strtr($lockWhy, ['{field}' => (string) $f, '{by}' => $by])]);
            }
            if (count($keep) === count($fields)) continue;
            if ($keep) {
                $rules[$i]['fields'] = $keep;
            } else {
                // every field refused: the rule's place holds its own first refusal
                $rules[$i] = array_shift($mine);
            }
            foreach ($mine as $x) $split[] = $x;
        }
        foreach ($split as $r) $rules[] = $r;
        return $rules;
    }

    /**
     * A rule on a field that a lock (php/modes.json "lock") holds on this page
     * names in lockReads, for each such field, the other fields it reads that
     * the person may change here: fields of this form ($onPage, field =>
     * true; null when the form's fields are not known) that no lock holds and
     * that REDCap does not fill after the page has started (lockReadsLate).
     * The page takes the value each one opened with after REDCap's own
     * start-up, so a field REDCap fills as the page starts (@NOW, @TODAY,
     * @DEFAULT, @SETVALUE) or one the person cannot change (@READONLY,
     * @HIDDEN) is named: it does not change after that unless the person
     * changes it. The guard item keeps holding the save only once one of
     * them has changed on the page (UV_LOCK_READS in js/engine.js): a
     * violation saved before the page opened does not trap the form, and two
     * locked fields that read each other hold nothing. A rule that reads no
     * such field is not marked. A checkbox is named once per option, as
     * "field(code)", the way the page reads it. A calc, @CALCTEXT or
     * @CALCDATE field is never named, since REDCap works it out again as the
     * page starts: in its place come the fields it is worked out from on
     * this entry that the person may change here, through other calcs too
     * (lockReadsCalc, on the page's event $eventId of $shape and its
     * instance $instance), a checkbox option by option. Those of every calc
     * are worked out together, as the least fixpoint over what each calc
     * reads, so a cycle of calcs gives the same answer whatever the order of
     * the rules. $dd is the data dictionary (field => metadata).
     */
    private static function markLockReads(array $rules, $onPage = null, array $dd = [], ?ProjectShape $shape = null, $eventId = null, $instance = 1)
    {
        $locked = [];
        foreach ($rules as $r) {
            if (!is_array($r) || !empty($r['configError']) || !ModeRegistry::locks(ModeRegistry::modeOfType(isset($r['type']) ? $r['type'] : ''))) continue;
            foreach ((isset($r['fields']) && is_array($r['fields'])) ? $r['fields'] : [] as $f) $locked[(string) $f] = true;
        }
        if (!$locked) return $rules;
        $meta = function ($x) use ($dd) { return isset($dd[$x]) && is_array($dd[$x]) ? $dd[$x] : []; };
        $here = function ($x) use ($locked, $onPage) { return !isset($locked[$x]) && !(is_array($onPage) && !isset($onPage[$x])); };
        // a field that is no calc, as the entries the page compares: field => entry => true
        $plain = function ($x, $code) use ($here, $meta) {
            $m = $meta($x);
            if (!$here($x) || self::lockReadsLate($m)) return [];
            if ((isset($m['field_type']) ? $m['field_type'] : '') !== 'checkbox') return [$x => true];
            $codes = $code !== null ? [$code] : Logic::parseChoiceCodes(isset($m['select_choices_or_calculations']) ? $m['select_choices_or_calculations'] : '');
            $out = [];
            foreach ($codes as $c) $out[$x . '(' . $c . ')'] = true;
            return $out;
        };
        // whether "[token][field]" names this page's event: [event-name], or a name or smart
        // event name that resolves to it for the field's form (ProjectShape::eventId)
        $thisEvent = function ($token, $x) use ($shape, $eventId, $meta) {
            if ($token === 'event-name') return true;
            if ($shape === null || $eventId === null) return false;
            $m = $meta($x);
            $e = $shape->eventId($token, $eventId, isset($m['form_name']) ? (string) $m['form_name'] : '');
            return $e['state'] === 'ok' && (string) $e['event'] === (string) $eventId;
        };
        // every calc the rules read, however far round: calc => [field, code] it reads
        $calcs = [];
        $todo = [];
        foreach ($rules as $r) {
            if (is_array($r) && empty($r['configError'])) foreach (ModeRegistry::refFields($r) as $x) $todo[] = (string) $x;
        }
        while ($todo) {
            $x = array_pop($todo);
            if (isset($calcs[$x])) continue;
            $from = self::lockReadsCalc($meta($x), $thisEvent, $instance);
            if ($from === null) continue;
            $calcs[$x] = $from;
            foreach ($from as $ref) $todo[] = $ref[0];
        }
        // what each calc on this page is worked out from, grown until nothing changes
        $inputs = array_fill_keys(array_keys($calcs), []);
        do {
            $grew = false;
            foreach ($calcs as $c => $from) {
                if (!$here($c)) continue;
                foreach ($from as $ref) {
                    foreach (isset($calcs[$ref[0]]) ? $inputs[$ref[0]] : $plain($ref[0], $ref[1]) as $e => $_) {
                        if (!isset($inputs[$c][$e])) { $inputs[$c][$e] = true; $grew = true; }
                    }
                }
            }
        } while ($grew);
        foreach ($rules as $i => $r) {
            if (!is_array($r) || !empty($r['configError']) || ModeRegistry::locks(ModeRegistry::modeOfType(isset($r['type']) ? $r['type'] : ''))) continue;
            // a reason field (@UVJUSTIFY) only lets the rule's finding save: it is
            // no field the rule judges by, so it never makes a locked field hold the save
            $others = [];
            foreach (array_map('strval', ModeRegistry::refFields($r, ['cond', 'operand', 'fieldList'])) as $x) {
                foreach (isset($calcs[$x]) ? $inputs[$x] : $plain($x, null) as $e => $_) $others[$e] = true;
            }
            $marks = [];
            foreach ((isset($r['fields']) && is_array($r['fields'])) ? $r['fields'] : [] as $f) {
                if (isset($locked[(string) $f]) && $others) $marks[(string) $f] = array_keys($others);
            }
            if ($marks) $rules[$i]['lockReads'] = $marks;
        }
        return $rules;
    }

    /**
     * @UVJUSTIFY on a survey that shows one section per page (JUS-5): REDCap
     * draws only the current page's fields, so a reason field on another
     * page cannot be written where the value is, and the rule would hold
     * that page with no way on. A live justify rule is refused on each field
     * whose reason field is on another page, the field split off as
     * applyJustify splits one, and the rules of that field lose its
     * justifyBy entry, so the audit and the scan release nothing either. It
     * runs last: a pair refused for another cause keeps that cause's words.
     * The same instrument opened as a data entry form shows the error to
     * the designer.
     */
    private function justifyAcrossPages(array $rules, $pid)
    {
        $dd = $this->dataDictionary($pid) ?: [];
        if (!$dd) return $rules;
        $pagesOf = [];      // form => field => page
        $refused = [];      // field => true
        $split = [];
        foreach ($rules as $i => $r) {
            if (!is_array($r) || !empty($r['configError']) || ModeRegistry::modeOfType(isset($r['type']) ? $r['type'] : '') !== 'justify') continue;
            $reason = isset($r['justifyReason']) && is_string($r['justifyReason']) ? $r['justifyReason'] : '';
            if ($reason === '') continue;
            $fields = isset($r['fields']) && is_array($r['fields']) ? $r['fields'] : [];
            $keep = [];
            $mine = [];
            foreach ($fields as $f) {
                $form = isset($dd[$f]['form_name']) ? (string) $dd[$f]['form_name'] : '';
                if ($form !== '' && !isset($pagesOf[$form])) $pagesOf[$form] = $this->surveyPageNumbers($pid, $form);
                $p = $form === '' ? [] : $pagesOf[$form];
                if (!isset($p[(string) $f], $p[$reason]) || $p[(string) $f] === $p[$reason]) { $keep[] = $f; continue; }
                $refused[(string) $f] = true;
                $mine[] = array_merge($r, ['fields' => [$f], 'configError' => AnnotationRules::TAG_JUSTIFY . ' on "' . $f . '": "reason" names "[' . $reason
                    . ']", which is on page ' . $p[$reason] . ' of the survey "' . $form . '", not on page ' . $p[(string) $f]
                    . ' with this field — the survey shows one section per page, and the reason is given on the page where the value is entered;'
                    . ' put both fields in one section.']);
            }
            if (!$mine) continue;
            if ($keep) $rules[$i]['fields'] = $keep;
            else $rules[$i] = array_shift($mine);
            foreach ($mine as $x) $split[] = $x;
        }
        if (!$refused) return $rules;
        foreach ($rules as $i => $r) {
            if (!is_array($r) || !isset($r['justifyBy']) || !is_array($r['justifyBy'])) continue;
            $by = array_diff_key($r['justifyBy'], $refused);
            if ($by) $rules[$i]['justifyBy'] = $by;
            else unset($rules[$i]['justifyBy']);
        }
        foreach ($split as $r) $rules[] = $r;
        return $rules;
    }

    /**
     * @UVJUSTIFY: a reason field stands for the broken rules of the modes a
     * reason covers (php/modes.json "justify") on the field it is written on.
     * Each live rule of such a mode on a field with a live justify rule gets
     * justifyBy (field => reason field), which the audit and the scan read
     * (ruleFindings, ModeRegistry::refFields); the page pairs a field with
     * its reason from the justify rule itself (QRIDJustifyInit). A justify
     * rule on a field that no rule of such a mode checks is a configuration
     * error on that field alone: a tag written alike on several fields is one
     * rule (AnnotationRules::groupMulti), so the field is split off into a
     * rule of its own, as markReturnClashes splits a lock.
     *
     * A justify rule whose reason field another live rule returns a value to
     * (ModeRegistry::returnFields, read as markReturnClashes reads it for a
     * lock) is refused on each of its fields: the save writes that field, so
     * it would hold a reason nobody wrote. A returning rule that is refused
     * itself writes nothing.
     */
    private static function applyJustify(array $rules)
    {
        $writer = [];       // field => the first field of the live rule that returns a value to it
        foreach ($rules as $r) {
            if (!is_array($r) || !empty($r['configError'])) continue;
            foreach (ModeRegistry::returnFields($r) as $f) {
                if (!isset($writer[$f])) $writer[$f] = isset($r['fields'][0]) ? (string) $r['fields'][0] : '?';
            }
        }
        $refused = [];
        foreach ($rules as $i => $r) {
            if (!$writer) break;
            if (!is_array($r) || !empty($r['configError']) || ModeRegistry::modeOfType(isset($r['type']) ? $r['type'] : '') !== 'justify') continue;
            $reason = isset($r['justifyReason']) && is_string($r['justifyReason']) ? $r['justifyReason'] : '';
            if (!isset($writer[$reason])) continue;
            $why = '"reason" names "[' . $reason . ']", which the rule on "' . $writer[$reason] . '" returns a value to'
                . ' — the save writes it, so it would hold a reason nobody wrote; name a field the person fills in.';
            $mine = [];
            foreach ((isset($r['fields']) && is_array($r['fields'])) ? $r['fields'] : [] as $f) {
                $mine[] = array_merge($r, ['fields' => [$f], 'configError' => AnnotationRules::TAG_JUSTIFY . ' on "' . $f . '": ' . $why]);
            }
            $rules[$i] = $mine ? array_shift($mine) : array_merge($r, ['configError' => AnnotationRules::TAG_JUSTIFY . ': ' . $why]);
            foreach ($mine as $x) $refused[] = $x;
        }
        foreach ($refused as $r) $rules[] = $r;
        $reasonOf = [];     // field => reason field
        foreach ($rules as $r) {
            if (!is_array($r) || !empty($r['configError']) || ModeRegistry::modeOfType(isset($r['type']) ? $r['type'] : '') !== 'justify') continue;
            if (!isset($r['justifyReason']) || !is_string($r['justifyReason'])) continue;
            foreach ((isset($r['fields']) && is_array($r['fields'])) ? $r['fields'] : [] as $f) $reasonOf[(string) $f] = $r['justifyReason'];
        }
        if (!$reasonOf) return $rules;
        // A field with a rule a reason covers. A rule refused for its own
        // configuration counts: its error already says what to fix.
        $covered = [];
        foreach ($rules as $i => $r) {
            if (!is_array($r) || !ModeRegistry::justifies(ModeRegistry::modeOfType(isset($r['type']) ? $r['type'] : ''))) continue;
            $by = [];
            foreach ((isset($r['fields']) && is_array($r['fields'])) ? $r['fields'] : [] as $f) {
                if (!isset($reasonOf[(string) $f])) continue;
                $covered[(string) $f] = true;
                $by[(string) $f] = $reasonOf[(string) $f];
            }
            if ($by && empty($r['configError'])) $rules[$i]['justifyBy'] = $by;
        }
        $tags = [];
        $not = [];
        foreach (ModeRegistry::all() as $m) {
            if ($m['mode'] === 'justify') continue;
            if ($m['justify'] === true) $tags[] = $m['tag'];
            // A mode that gives the page no verdict (@UVCOUNTER) holds no
            // save, so nobody would look for a reason to stand for it.
            elseif ($m['clientKeys']) $not[] = $m['tag'];
        }
        $words = function (array $list) {
            $last = array_pop($list);
            return $list ? implode(', ', $list) . ' or ' . $last : (string) $last;
        };
        $why = 'no rule a reason can stand for checks this field — give it a rule of ' . $words($tags)
            . ($not ? ' (a reason does not stand for ' . $words($not) . ')' : '') . '.';
        $split = [];
        foreach ($rules as $i => $r) {
            if (!is_array($r) || !empty($r['configError']) || ModeRegistry::modeOfType(isset($r['type']) ? $r['type'] : '') !== 'justify') continue;
            $fields = isset($r['fields']) && is_array($r['fields']) ? $r['fields'] : [];
            $keep = [];
            $mine = [];
            foreach ($fields as $f) {
                if (isset($covered[(string) $f])) { $keep[] = $f; continue; }
                $mine[] = array_merge($r, ['fields' => [$f], 'configError' => AnnotationRules::TAG_JUSTIFY . ' on "' . $f . '": ' . $why]);
            }
            if (count($keep) === count($fields)) continue;
            if ($keep) {
                $rules[$i]['fields'] = $keep;
            } else {
                $rules[$i] = array_shift($mine);
            }
            foreach ($mine as $x) $split[] = $x;
        }
        foreach ($split as $r) $rules[] = $r;
        return $rules;
    }

    /**
     * Whether REDCap fills a field by itself after the page has started, by
     * its action tags: @LATITUDE and @LONGITUDE, which wait for the
     * browser's position, so the value they write would read as a change by
     * the person. Each is read where annotationTags reads a tag: the name
     * inside another tag's quoted value is text.
     */
    private static function lockReadsLate(array $meta)
    {
        $ann = isset($meta['field_annotation']) ? (string) $meta['field_annotation'] : '';
        return strpos($ann, '@') !== false && self::annotationTags($ann, ['LATITUDE', 'LONGITUDE']) !== [];
    }

    /**
     * The action tags of an annotation that $names lists (upper case, without
     * "@"), in order, each as [name, the text inside its parentheses or null].
     * A tag counts where it starts the annotation or follows a space, "(" or
     * ",", as inside @IF(...), and its name ends before anything but a letter,
     * a digit, "_" or "-"; letter case does not matter. Text in quotes is
     * passed over, so a tag named inside another tag's quoted value
     * (@PLACEHOLDER="near @LATITUDE") is not read, and a quote mark that is
     * never closed makes the rest of the annotation text. The text inside a
     * tag's parentheses runs to the parenthesis that closes the first, quotes
     * respected, or to the end of the annotation when none does.
     */
    private static function annotationTags($ann, array $names)
    {
        $ann = (string) $ann;
        $n = strlen($ann);
        $find = '/\G@(' . implode('|', array_map(function ($x) { return preg_quote((string) $x, '/'); }, $names)) . ')(?![\w-])[ \t]*/i';
        $out = [];
        $i = 0;
        while ($i < $n) {
            $c = $ann[$i];
            if ($c === '"' || $c === "'") {
                $end = strpos($ann, $c, $i + 1);
                if ($end === false) break;
                $i = $end + 1;
                continue;
            }
            if ($c !== '@' || ($i > 0 && strpos(" \t\r\n(,", $ann[$i - 1]) === false) || !preg_match($find, $ann, $m, 0, $i)) {
                $i++;
                continue;
            }
            $i += strlen($m[0]);
            $args = null;
            if ($i < $n && $ann[$i] === '(') {
                $depth = 0;
                for ($j = $i; $j < $n; $j++) {
                    $d = $ann[$j];
                    if ($d === '"' || $d === "'") {
                        $end = strpos($ann, $d, $j + 1);
                        if ($end === false) { $j = $n; break; }
                        $j = $end;
                    } elseif ($d === '(') {
                        $depth++;
                    } elseif ($d === ')' && --$depth === 0) {
                        break;
                    }
                }
                $args = (string) substr($ann, $i + 1, $j - $i - 1);
                $i = $j + 1;
            }
            $out[] = [strtoupper($m[1]), $args];
        }
        return $out;
    }

    /**
     * What a calc, @CALCTEXT or @CALCDATE field's value is worked out from on
     * this entry, as [field, checkbox code or null], or null for a field of
     * any other kind. Of the annotation only the text inside the parentheses
     * of @CALCTEXT(...) and @CALCDATE(...) is read (annotationTags), so a
     * field named in another tag's value is no input. A reference that names
     * an event ("[event][field]") reads that event's value: it is kept when
     * $thisEvent(event, field) says the event is this page's, and left out
     * otherwise, since no one changes that value on this page. A reference
     * followed by an instance reads that instance: "[current-instance]" and
     * the page's own instance number $instance keep it; "[previous-instance]",
     * "[next-instance]", "[first-instance]", "[last-instance]" and any other
     * number name another entry, and it is left out. The name of an
     * "[event][field]" pair's event is no field.
     */
    private static function lockReadsCalc(array $meta, callable $thisEvent, $instance = 1)
    {
        $type = isset($meta['field_type']) ? (string) $meta['field_type'] : '';
        $tags = self::annotationTags(isset($meta['field_annotation']) ? (string) $meta['field_annotation'] : '', ['CALCTEXT', 'CALCDATE']);
        if ($type !== 'calc' && !$tags) return null;
        $text = $type === 'calc' && isset($meta['select_choices_or_calculations']) ? (string) $meta['select_choices_or_calculations'] : '';
        foreach ($tags as $tag) $text .= ' ' . (string) $tag[1];
        preg_match_all('/\[([^\[\]]*)\]/', $text, $m, PREG_OFFSET_CAPTURE);
        $tokens = [];   // [inside the brackets, where it starts, where it ends, field, code]
        foreach ($m[0] as $k => $t) {
            $f = preg_match('/^([a-z][a-z0-9_]*)(?:\(([^()]*)\))?$/D', $m[1][$k][0], $p) ? $p : null;
            $tokens[] = [$m[1][$k][0], $t[1], $t[1] + strlen($t[0]), $f ? $f[1] : null, $f && isset($f[2]) ? $f[2] : null];
        }
        $out = [];
        foreach ($tokens as $k => $t) {
            if ($t[3] === null) continue;
            $next = isset($tokens[$k + 1]) && $tokens[$k + 1][1] === $t[2] ? $tokens[$k + 1] : null;
            if ($next !== null && $next[3] !== null) continue;   // the event of a pair
            if ($next !== null && (in_array($next[0], ['previous-instance', 'next-instance', 'first-instance', 'last-instance'], true)
                    || (ctype_digit($next[0]) && (int) $next[0] !== (int) $instance))) continue;   // another instance
            $prev = $k > 0 && $tokens[$k - 1][2] === $t[1] ? $tokens[$k - 1] : null;
            if ($prev !== null && !$thisEvent($prev[0], $t[3])) continue;   // another event
            $out[$t[3] . "\x1F" . $t[4]] = [$t[3], $t[4]];
        }
        return array_values($out);
    }

    /** Translate the repeatable "rules" project settings into engine rules. */
    private function getSettingRules($pid = null)
    {
        $out = [];
        $subs = $this->getSubSettings('rules', $pid);
        if (!is_array($subs)) return $out;
        // A project with no row that names a field has no settings rule, and
        // the dictionary is not read to find that out (FRM-10).
        $named = false;
        foreach ($subs as $s) {
            if (!self::settingRowNamesNothing($s)) { $named = true; break; }
        }
        if (!$named) return $out;
        $known = $this->projectFieldNames($pid);
        $types = $this->projectFieldTypes($pid);
        $choices = $this->projectFieldChoices($pid);
        $identifiers = $this->projectIdentifierFields($pid);
        $dd = $this->dataDictionary($pid);
        $layout = $pid ? $this->eventLayout($pid) : null;

        foreach ($subs as $s) {
            $rule = $this->settingRowToRule(is_array($s) ? $s : [], $known, $types, $choices, $identifiers, $this->temporalOptions($pid), $dd, $layout,
                $pid ? $this->missingDataCodes($pid) : []);
            if ($rule === null) continue;
            // THE ROW'S OWN ID, CARRIED ONTO THE RULE.
            //
            // ScanPlanner::identify() has always preferred a stored id and has
            // always said so ("a persistent id stored on the row is the right
            // answer, because it survives editing the rule"), and no project
            // ever had one - so the content-hash fallback was what ran, and it
            // cannot survive an edit. Worse, revision() deliberately discards
            // the field list, so two settings rules of the same type and options
            // on DIFFERENT fields share a stem and are told apart only by their
            // position in the list: dragging one row past another swapped their
            // identities and re-attributed every finding stored against them.
            //
            // Attached here rather than in settingRowToRule() because that
            // method returns from two branches and a rule that got its id in
            // only one of them is the same class of half-wiring this release is
            // about.
            if (isset($s['rule-uid']) && is_string($s['rule-uid'])
                    && preg_match('/^[0-9a-f]{16}\z/', $s['rule-uid'])) {
                $rule['rule-uid'] = $s['rule-uid'];
            }
            $out[] = $rule;
        }
        return $out;
    }

    /**
     * Whether a settings-dialog row names no field at all: no field picked and
     * nothing in the fast-entry box. settingRowToRule() answers null for such
     * a row whatever the dictionary holds, so getSettingRules() can skip the
     * dictionary when every row is one (FRM-10). A row that names anything,
     * a misspelt field included, is not one: it is a rule or a configuration
     * error, and both need the dictionary.
     */
    private static function settingRowNamesNothing($s)
    {
        if (!is_array($s)) return true;
        $fields = isset($s['fields']) ? $s['fields'] : [];
        if (!is_array($fields)) $fields = [$fields];
        foreach ($fields as $f) {
            if ($f !== null && $f !== '') return false;
        }
        if (isset($s['fields-csv']) && is_scalar($s['fields-csv'])
                && preg_split('/[,;\s]+/', trim((string) $s['fields-csv']), -1, PREG_SPLIT_NO_EMPTY)) return false;
        return true;
    }

    /**
     * Whether any field of the project carries a module action tag, asked of
     * the database without exporting the data dictionary (FRM-10): true,
     * false, or null when it could not be told.
     *
     * A project with the module on and no rule exported its whole dictionary
     * on every form view, survey page and save, to learn that there was
     * nothing to do. One statement counts the project's fields and those
     * whose annotation holds "@uv", in any letter case, which is the same
     * pre-filter getAnnotationRules() applies to each annotation.
     *
     * FALSE IS ANSWERED ONLY ON EVIDENCE: one row, a field count above zero
     * and a tagged count of zero. No row, a count of zero fields, a statement
     * that fails or a framework without query() is null, and the caller then
     * reads the dictionary as before. "Could not tell" is never "no rules".
     *
     * redcap_metadata.misc is the Field Annotation column. REDCap has no
     * method that answers this without building the whole dictionary (see
     * docs/INSTALL.md, "REDCap internals this module reads").
     */
    private function projectHasTags($pid)
    {
        if (!$pid) return null;
        // a dictionary already in hand answers for nothing: the caller has it
        if (isset($this->ddCache[$pid])) return null;
        if (!is_callable([$this, 'query'])) return null;
        try {
            // ModuleDb::select() throws for a read that failed and for a
            // result it cannot walk, and hands back rows as lists.
            $rows = (new Scan\ModuleDb($this))->select(
                'SELECT COUNT(*), SUM(CASE WHEN LOWER(misc) LIKE ? THEN 1 ELSE 0 END)'
                . ' FROM redcap_metadata WHERE project_id = ?', ['%@uv%', (int) $pid]);
            if (count($rows) !== 1 || !is_array($rows[0]) || count($rows[0]) !== 2) return null;
            $row = array_values($rows[0]);
            if (!is_numeric($row[0]) || !is_numeric($row[1])) return null;
            if ((int) $row[0] < 1) return null;
            return (int) $row[1] > 0;
        } catch (\Throwable $e) {
            Faults::swallow($e, 'UniversalValidator::projectHasTags');
            return null;
        }
    }

    /**
     * Build one engine rule from one settings-dialog row. Shared by the runtime
     * path (getSettingRules) and the save-time gate (validateSettings), so the
     * two can never disagree about what a valid rule is. Returns null for a row
     * with nothing to say, otherwise a rule array (with configError when bad).
     */
    /**
     * The author's own label and message, which belong to EVERY rule kind.
     *
     * These were read inside the constraint|required|unique branch only, so a
     * single or pooled rule - the check-character and ID kinds the module is
     * named after - silently discarded both. The Rule name column was therefore
     * permanently blank for them, MessageCatalog's first tier (the author's own
     * wording) was unreachable for them, and docs/TESTING.md told a tester to
     * verify a label that could never appear on the most common rule kind.
     */
    private static function applyAuthoring(array $rule, array $s)
    {
        if (isset($s['message']) && trim((string) $s['message']) !== '') {
            $rule['message'] = trim((string) $s['message']);
        }
        // "{max}" in a @UVUNIQUE row's message, filled in as the tag fills it.
        AnnotationRules::fillUniqueMax($rule);
        if (isset($s['rule-note']) && trim((string) $s['rule-note']) !== '') {
            $rule['note'] = trim((string) $s['rule-note']);
        }
        return $rule;
    }

    /**
     * The dialog's "compare text case-sensitively" checkbox, shared by every
     * rule kind: ticked = exact-case text in the rule's "when" and "assert".
     * Unticked leaves the key unset, i.e. the case-insensitive default. EM
     * checkbox values arrive as true / 'true' / '1' depending on the read path.
     */
    private static function settingCaseSensitive(array $s)
    {
        return isset($s['case-sensitive']) && in_array($s['case-sensitive'], [true, 'true', '1', 1], true);
    }

    private function settingRowToRule(array $s, $known, $types, $choices = null, $identifiers = null, array $opts = [], $dd = null, $layout = null, array $codes = [])
    {
        // Stored settings can hold surprising shapes after upgrades or manual
        // edits; for these keys only scalars are meaningful — discard anything
        // else instead of warning or letting it reach the engine.
        foreach (['rule-type', 'fields-csv', 'when', 'case-sensitive', 'assert', 'assert-exact', 'message',
                  'unique-with', 'unique-also', 'unique-scope', 'unique-surveys', 'unique-max', 'algorithm', 'source',
                  'suggest-fix', 'camera-scan-hide', 'pattern', 'alternates-json', 'strip',
                  'keep-chars', 'id-lengths', 'id-min-len', 'id-max-len',
                  'expected-count', 'enter-saves', 'block-save'] as $k) {
            if (isset($s[$k]) && !is_scalar($s[$k])) unset($s[$k]);
        }
        // The rule KIND decides which boxes apply and which field types are
        // eligible. single|pooled are the two types of the check mode;
        // constraint (@UVASSERT-style) and required (@UVREQUIRED-style) are
        // the added modes — their rows read only their own boxes below.
        $ruleType = !empty($s['rule-type']) ? (string) $s['rule-type'] : 'single';
        $mode = ModeRegistry::modeOfType($ruleType);
        $fields = isset($s['fields']) ? $s['fields'] : [];
        if (!is_array($fields)) $fields = [$fields];
        $fields = array_values(array_filter($fields, function ($f) {
            return $f !== null && $f !== '';
        }));

        // Fast entry: comma/space-separated field names typed into one box —
        // the quick way to put many fields under one rule. Merged with (and
        // deduplicated against) the field pickers.
        $csvErrors = [];
        if (isset($s['fields-csv']) && trim((string) $s['fields-csv']) !== '') {
            $extra = preg_split('/[,;\s]+/', trim((string) $s['fields-csv']), -1, PREG_SPLIT_NO_EMPTY);
            foreach ($extra as $f) {
                $f = strtolower($f);
                if (!preg_match('/^[a-z][a-z0-9_]*$/', $f)) {
                    $csvErrors[] = 'fast-entry name "' . $f . '" is not a valid REDCap field name.';
                    continue;
                }
                if (!in_array($f, $fields, true)) $fields[] = $f;
            }
        }
        // Every field the admin referenced (pickers + valid-format fast-entry
        // names), captured BEFORE pruning to known fields so an all-invalid
        // rule can still surface its error instead of vanishing silently.
        $referenced = $fields;
        if ($known !== null) {
            $bad = array_values(array_diff($fields, $known));
            if ($bad) {
                $csvErrors[] = 'field(s) not in this project: ' . implode(', ', $bad)
                    . ' — check spelling against the data dictionary.';
                $fields = array_values(array_intersect($fields, $known));
            }
        }
        // A mode this dialog has no boxes for (php/modes.json "dialog": false)
        // is configured with its action tag. A stored row naming one (a hand
        // edit, or an upgrade) is refused visibly rather than assembled from
        // boxes that do not describe it.
        if ($fields && !ModeRegistry::inDialog($mode)) {
            return [
                'type'        => 'single',
                'fields'      => $fields,
                'configError' => 'rule type "' . $ruleType . '" cannot be set up in this dialog — use the '
                    . ModeRegistry::tag($mode) . ' action tag on the field instead.',
            ];
        }
        // Field-type eligibility is per MODE (COR-003, mirrored from the
        // annotation channel, both read from php/modes.json): check-character/
        // regex rules can only attach to Text/Notes inputs; a constraint reads
        // any scalar field's answer; a required rule additionally excludes calc
        // (the person entering data cannot fill a calc, so requiring one would
        // trap them).
        if ($types !== null && $fields) {
            $elig = ModeRegistry::eligibility($mode);
            $allowed = $elig['fieldTypes'];
            $why = $elig['dialogWhy'];
            $wrong = [];
            foreach ($fields as $f) {
                if (isset($types[$f]) && !in_array($types[$f], $allowed, true)) $wrong[] = $f . ' (' . $types[$f] . ')';
            }
            if ($wrong) {
                $csvErrors[] = $why . ' — remove: ' . implode(', ', $wrong) . '.';
                $fields = array_values(array_filter($fields, function ($f) use ($types, $allowed) {
                    return !isset($types[$f]) || in_array($types[$f], $allowed, true);
                }));
            }
        }
        if (!$fields) {
            if ($csvErrors) {
                // No valid field survived. Do NOT silently drop the rule — emit a
                // config-error rule so the mistake is visible (the client renders
                // it as a page-level notice when the named fields aren't present).
                return [
                    'type'        => 'single',
                    'fields'      => $referenced ?: ['(unknown field)'],
                    'configError' => implode(' ', $csvErrors),
                ];
            }
            return null;
        }

        // Constraint / Required / Unique rows: assemble ONLY their own keys —
        // the algorithm/pattern/pooled boxes visible in the shared dialog do
        // not apply to these modes (their labels say so) and must not leak
        // into the rule. checkFragment routes to the mode's own validator.
        if ($mode !== 'check') {
            $rule = ['type' => $ruleType, 'fields' => $fields];
            if ($mode === 'constraint' && isset($s['assert']) && trim((string) $s['assert']) !== '') {
                $rule['assert'] = trim((string) $s['assert']);
            }
            if ($mode === 'constraint' && isset($s['assert-exact']) && in_array($s['assert-exact'], [true, 'true', '1', 1], true)) {
                $rule['exact'] = true;
            }
            if ($mode === 'unique') {
                if (isset($s['unique-with']) && trim((string) $s['unique-with']) !== '') {
                    $rule['uniqueWith'] = array_map('strtolower',
                        preg_split('/[,;\s]+/', trim((string) $s['unique-with']), -1, PREG_SPLIT_NO_EMPTY));
                }
                if (isset($s['unique-also']) && trim((string) $s['unique-also']) !== '') {
                    $rule['uniqueAlso'] = array_map('strtolower',
                        preg_split('/[,;\s]+/', trim((string) $s['unique-also']), -1, PREG_SPLIT_NO_EMPTY));
                }
                if (!empty($s['unique-scope'])) $rule['uniqueScope'] = strtolower((string) $s['unique-scope']);
                if (isset($s['unique-surveys']) && in_array($s['unique-surveys'], [true, 'true', '1', 1], true)) {
                    $rule['uniqueSurveys'] = true;
                }
                // Blank and 1 are the rule without a limit; anything but a
                // whole number is kept as written for checkUnique to refuse.
                $max = isset($s['unique-max']) ? trim((string) $s['unique-max']) : '';
                if ($max !== '' && !(ctype_digit($max) && (int) $max === 1)) {
                    $rule['uniqueMax'] = (ctype_digit($max) && strlen($max) <= 6) ? (int) $max : $max;
                }
            }

            // The author's own name for this rule. config.json has offered

            if (!empty($s['block-save'])) $rule['blockSave'] = $s['block-save'];
            if (isset($s['when']) && trim((string) $s['when']) !== '') $rule['when'] = trim((string) $s['when']);
            if (self::settingCaseSensitive($s)) $rule['caseSensitive'] = true;

            $errors = $csvErrors;
            if (isset($s['references-json']) && trim((string)$s['references-json']) !== '') {
                $rule['references'] = json_decode($s['references-json'], true);
                if (!is_array($rule['references'])) $errors[] = 'Reference bindings must be a JSON object.';
            }
            foreach (AnnotationRules::checkFragment($rule, $opts) as $e) $errors[] = $e;
            // Dictionary-dependent reference checks for every condition key.
            foreach (ModeRegistry::condKeys() as $condKey) {
                if (isset($rule[$condKey]) && $types !== null) {
                    $w = Logic::parse($rule[$condKey], ModeRegistry::condOptions($condKey, $opts));
                    if (!empty($w['ok'])) {
                        $refErrs = Logic::checkRefs($w['ast'], $types, is_array($choices) ? $choices : [], ModeRegistry::condLabel($condKey));
                        foreach ($refErrs as $e) $errors[] = $e;
                        $why = (!$refErrs && is_array($dd) && $dd) ? self::conditionKindProblem($w['ast'], $dd, ModeRegistry::condLabel($condKey), false, $codes,
                            isset($rule['references']) && is_array($rule['references']) ? $rule['references'] : []) : null;
                        if ($why !== null) $errors[] = $why;
                    }
                }
            }
            // The survey opt-in may never sit on an Identifier field (see
            // SURVEY_ON_IDENTIFIER) — the same guard the annotation channel applies.
            // The identifier map is passed IN (like $types/$choices) — resolving
            // it here would need a project id this method does not have, and
            // falling back to getProjectId() is exactly the unreliable read
            // SEC-002 warns about: on an import/API context it returns null, the
            // dictionary comes back empty, and the guard would silently pass.
            if (!empty($rule['uniqueSurveys'])) {
                // The Identifier refusal covers the primary field(s), the
                // composite "with" fields (H-01) and the "also" fields — an
                // identifying value anywhere in the lookup makes the survey
                // answer an existence oracle.
                $withF = (isset($rule['uniqueWith']) && is_array($rule['uniqueWith'])) ? $rule['uniqueWith'] : [];
                $alsoF = (isset($rule['uniqueAlso']) && is_array($rule['uniqueAlso'])) ? $rule['uniqueAlso'] : [];
                $idField = self::firstIdentifier($identifiers, array_merge($fields, $withF, $alsoF));
                if ($idField !== null) $errors[] = 'field "' . $idField . '": ' . self::SURVEY_ON_IDENTIFIER;
                // And every "also" field on each covered field's own instrument.
                if ($idField === null && $alsoF && is_array($dd)) {
                    foreach ($fields as $f) {
                        $off = self::surveyAlsoProblem($dd, $f, $alsoF);
                        if ($off !== null) { $errors[] = $off; break; }
                    }
                }
            }
            // Composite-key fields: exist, scalar, and not one of the covered
            // fields (a self-composite is a tautology).
            if (isset($rule['uniqueWith']) && is_array($rule['uniqueWith']) && !$errors) {
                foreach (self::checkUniqueWith($rule['uniqueWith'], null, $types, $dd) as $e) $errors[] = $e;
                foreach ($fields as $f) {
                    if (in_array($f, $rule['uniqueWith'], true)) {
                        $errors[] = '"with" must not name a field this rule validates ("' . $f . '").';
                    }
                }
                if (!$errors) {
                    foreach ($fields as $f) {
                        $p = self::withPlacementProblem($rule['uniqueWith'], $f, $dd, $layout);
                        if ($p !== null) { $errors[] = $p; break; }
                    }
                }
            }
            // "also" fields: exist, hold one value, and store it the way each
            // covered field does. Naming a covered field is refused per field.
            if (isset($rule['uniqueAlso']) && is_array($rule['uniqueAlso']) && !$errors) {
                foreach (self::checkUniqueAlso($rule['uniqueAlso'], null, $types, null) as $e) $errors[] = $e;
                if (!$errors) {
                    foreach ($fields as $f) {
                        if (in_array($f, $rule['uniqueAlso'], true)) {
                            $errors[] = '"also" must not name a field this rule validates ("' . $f . '") — that field is always searched.';
                            continue;
                        }
                        foreach (self::checkUniqueAlso($rule['uniqueAlso'], $f, null, $dd) as $e) $errors[] = $e;
                        $p = self::alsoPlacementProblem($rule['uniqueAlso'], $f,
                            (isset($rule['uniqueWith']) && is_array($rule['uniqueWith'])) ? $rule['uniqueWith'] : [],
                            isset($rule['uniqueScope']) ? $rule['uniqueScope'] : 'project', $dd, $layout);
                        if ($p !== null) $errors[] = $p;
                    }
                }
            }
            if ($errors) $rule['configError'] = implode(' ', $errors);
            return self::applyAuthoring($rule, $s);
        }

        $rule = [
            'type'   => !empty($s['rule-type']) ? $s['rule-type'] : 'single',
            'fields' => $fields,
        ];
        // Canonicalize the algorithm: the dropdown already stores canonical
        // values, but a shorthand pasted into a future free-text channel (or a
        // hand-edited stored setting) resolves the same way the annotations do.
        if (!empty($s['algorithm']))  $rule['algorithm'] = AnnotationRules::canonicalAlgorithm((string) $s['algorithm']);
        if (!empty($s['source']))     $rule['source']    = $s['source'];
        if (!empty($s['block-save'])) $rule['blockSave'] = $s['block-save'];
        // Presence checks, not empty(): a pattern/strip/keep of the string "0"
        // is legitimate configuration, not an unset box (UX-002).
        if (isset($s['pattern']) && (string) $s['pattern'] !== '')    $rule['idPattern'] = (string) $s['pattern'];
        // Multi-format rules: the dialog holds the same JSON the action tag
        // does, and it is validated by the SAME checkFragment below, so a rule
        // one channel accepts can never be one another channel rejects.
        $altErr = null;
        if (isset($s['alternates-json']) && trim((string) $s['alternates-json']) !== '') {
            $decoded = json_decode(trim((string) $s['alternates-json']), true);
            $twice = is_array($decoded) ? AnnotationRules::duplicateKey(trim((string) $s['alternates-json'])) : null;
            if (!is_array($decoded)) {
                $altErr = 'the "accepted ID formats" box is not valid JSON — it must be a list like '
                    . '[{"pattern":"FC[1-9]-[0-9]{4}","algorithm":"none","lengths":[8]}].';
            } elseif ($twice !== null) {
                $altErr = 'the "accepted ID formats" box names "' . $twice . '" twice in one format. '
                    . 'Only the last one would be read, so keep one.';
            } else {
                $norm = AnnotationRules::normalizeAlternates($decoded);
                if (isset($norm['error'])) $altErr = $norm['error'];
                else $rule['alternates'] = $norm['alternates'];
            }
        }
        if (isset($s['strip']) && (string) $s['strip'] !== '')        $rule['strip']     = (string) $s['strip'];
        if (isset($s['keep-chars']) && (string) $s['keep-chars'] !== '') $rule['keepChars'] = (string) $s['keep-chars'];
        // Optional "when" condition — the rule validates only while it is true.
        // A blank box simply never sets the key (in the annotation JSON channel
        // an explicit "when":"" is a config error instead — it hides a typo).
        if (isset($s['when']) && trim((string) $s['when']) !== '')    $rule['when'] = trim((string) $s['when']);
        if (self::settingCaseSensitive($s)) $rule['caseSensitive'] = true;
        // Opt-in check-character hint. EM checkbox values arrive as true /
        // 'true' / '1' depending on the read path — accept all three; anything
        // else (unchecked, null) leaves the key unset and the default (off).
        if (isset($s['suggest-fix']) && in_array($s['suggest-fix'], [true, 'true', '1', 1], true)) {
            $rule['suggestFix'] = true;
        }
        // The camera scan button is on by default (php/CodeScanner.php); the
        // dialog's checkbox can only take it off, as "scan":false does in a tag.
        if (isset($s['camera-scan-hide']) && in_array($s['camera-scan-hide'], [true, 'true', '1', 1], true)) {
            $rule[CodeScanner::KEY] = false;
        }
        // Enter in a pooled field's text box puts the separator at the caret
        // (CodeScanner); the checkbox leaves Enter to REDCap, as "enter":"save"
        // does in a tag. A box ticked on another rule type is ignored, like
        // the other pooled-only boxes.
        if ($ruleType === 'pooled' && isset($s['enter-saves']) && in_array($s['enter-saves'], [true, 'true', '1', 1], true)) {
            $rule[CodeScanner::ENTER_KEY] = 'save';
        }

        // Strict validation of the numeric controls: a bad value becomes a
        // visible per-rule config error instead of being silently coerced
        // (intval("abc") == 0 used to disable the check quietly) — UV-008.
        $errors = $csvErrors;

        if (isset($s['expected-count']) && trim((string) $s['expected-count']) !== '') {
            $ec = trim((string) $s['expected-count']);
            if (ctype_digit($ec) && (int) $ec > 0) $rule['expectedIds'] = (int) $ec;
            else $errors[] = 'Expected number of IDs must be a positive whole number (got "' . $ec . '").';
        }

        if (isset($s['id-lengths']) && trim((string) $s['id-lengths']) !== '') {
            $parts = preg_split('/[,\s]+/', trim((string) $s['id-lengths']), -1, PREG_SPLIT_NO_EMPTY);
            $lens = [];
            $bad = false;
            foreach ($parts as $p) {
                if (ctype_digit($p) && (int) $p > 0) $lens[] = (int) $p;
                else { $bad = true; break; }
            }
            if ($bad || !$lens) $errors[] = 'Exact ID length(s) must be positive whole numbers, e.g. "10" or "10, 12".';
            else $rule['idLengths'] = $lens;
        }
        foreach (['id-min-len' => 'idMinLen', 'id-max-len' => 'idMaxLen'] as $k => $rk) {
            if (isset($s[$k]) && trim((string) $s[$k]) !== '') {
                $v = trim((string) $s[$k]);
                if (ctype_digit($v) && (int) $v > 0) $rule[$rk] = (int) $v;
                else $errors[] = ($k === 'id-min-len' ? 'Minimum' : 'Maximum') . ' ID length must be a positive whole number.';
            }
        }

        // One shared semantic validator for every configuration channel:
        // algorithm/source/blockSave whitelists, pattern safety (ReDoS gate,
        // ASCII subset, compilability), none-needs-pattern, "when" syntax, and
        // the hard caps that bound the pooled parser's work (COR-002/PER-002).
        if (isset($s['references-json']) && trim((string)$s['references-json']) !== '') {
                $rule['references'] = json_decode($s['references-json'], true);
                if (!is_array($rule['references'])) $errors[] = 'Reference bindings must be a JSON object.';
            }
            foreach (AnnotationRules::checkFragment($rule, $opts) as $e) $errors[] = $e;

        // Dictionary-dependent "when" reference checks (field exists, checkbox
        // needs a real (code), no file/descriptive refs) — only when the
        // dictionary is available, like the field-name checks above.
        if (isset($rule['when']) && $types !== null) {
            $w = Logic::parse($rule['when'], ModeRegistry::condOptions('when', $opts));
            if (!empty($w['ok'])) {
                $refErrs = Logic::checkRefs($w['ast'], $types, is_array($choices) ? $choices : []);
                foreach ($refErrs as $e) $errors[] = $e;
                $why = (!$refErrs && is_array($dd) && $dd) ? self::conditionKindProblem($w['ast'], $dd, 'when', false, $codes,
                    isset($rule['references']) && is_array($rule['references']) ? $rule['references'] : []) : null;
                if ($why !== null) $errors[] = $why;
            }
        }

        if ($altErr !== null) array_unshift($errors, $altErr);
        if ($errors) $rule['configError'] = implode(' ', $errors);

        return self::applyAuthoring($rule, $s);
    }

    /**
     * Save-time gate for the Configure dialog (framework hook): reject a rule
     * set containing invalid rules BEFORE it is stored, so designers see the
     * problem in the dialog instead of data collectors seeing it on a form
     * (COR-002/UX-001). Defensive by design: if the submitted settings shape is
     * not recognized, validation falls back to the runtime config-error channel
     * rather than blocking saves.
     */
    public function validateSettings($settings)
    {
        try {
            if (!is_array($settings)) return null;
            if (!isset($settings['rules']) || !is_array($settings['rules'])) $settings['rules'] = [];
            $pid = null;
            try { $pid = $this->getProjectId(); } catch (\Throwable $e) { Faults::swallow($e, 'UniversalValidator::validateSettings'); }
            $known = $pid ? $this->projectFieldNames($pid) : null;
            $types = $pid ? $this->projectFieldTypes($pid) : null;
            $choices = $pid ? $this->projectFieldChoices($pid) : null;
            $identifiers = $pid ? $this->projectIdentifierFields($pid) : null;
            $dd = $pid ? $this->dataDictionary($pid) : null;
            $layout = $pid ? $this->eventLayout($pid) : null;
            $wasEnabled = $this->temporalOptions($pid, true)['qualified'];
            $enabled = in_array($settings['enable-event-instance-refs'] ?? $wasEnabled, [true,1,'1','true'],true);
            // Turning the dialect off preserves its authored rules for reactivation.
            $parseExtended = $enabled || $wasEnabled;
            // Arithmetic in conditions the same way: a rule that uses it is refused
            // while the setting is off, and turning it off keeps such rules.
            $arithWas = !empty($this->temporalOptions($pid)['arith']);
            $parseArith = $arithWas || in_array($settings['enable-condition-arithmetic'] ?? $arithWas, [true,1,'1','true'], true);
            $errors = ($enabled && !$wasEnabled) ? $this->temporalActivationProblems($pid) : [];
            $errors = array_merge($errors, self::crossSettingsProblems($settings, $pid, $known, $identifiers));
            $zone = (isset($settings['window-timezone']) && is_string($settings['window-timezone']))
                ? trim($settings['window-timezone']) : '';
            if ($zone !== '' && !self::isClockZone($zone)) {
                $errors[] = 'Time zone for @UVWINDOW "notFuture": "' . $zone . '" is not a time zone name. '
                    . 'Use a name such as Africa/Douala or Europe/London, or leave it blank to use the time zone of the server.';
            }
            if (isset($settings['camera-scan-text']) && is_string($settings['camera-scan-text'])) {
                foreach (CodeScanner::texts($settings['camera-scan-text'])['problems'] as $p) {
                    $errors[] = 'Camera scan wording (camera-scan-text): ' . $p;
                }
            }
            $clean = [];    // assembled live rules, for the cross-rule check below
            $rowNums = [];  // their 1-based dialog row numbers, for messages
            foreach (self::rowsFromFlatSettings($settings) as $i => $row) {
                $rule = $this->settingRowToRule($row, $known, $types, $choices, $identifiers, ['qualified' => $parseExtended, 'arith' => $parseArith], $dd, $layout,
                    $pid ? $this->missingDataCodes($pid) : []);
                if ($rule === null) continue;
                if (!empty($rule['configError'])) {
                    $errors[] = 'Rule ' . ($i + 1) . ': ' . $rule['configError'];
                    continue;
                }
                $clean[] = $rule;
                $rowNums[] = $i + 1;
            }
            // Cross-rule sharing legality (branched validation): several rules
            // may cover one field only when the sharing is gated — reject an
            // illegal combination BEFORE it is stored, naming the dialog rows.
            // (Annotations are invisible at dialog-save time; cross-channel
            // conflicts surface at runtime as configError rules instead.)
            foreach (Branching::fieldConflicts($clean) as $field => $c) {
                $nums = [];
                foreach ($c['rules'] as $ri) $nums[] = 'Rule ' . $rowNums[$ri];
                $errors[] = implode(' and ', $nums) . ': ' . Branching::message($field, $c);
            }
            if ($errors) {
                return "The configuration was NOT saved — fix these problems first:\n- " . implode("\n- ", $errors);
            }
            return null;
        } catch (\Throwable $e) {
            return null; // never block settings saves on a validator crash
        }
    }

    /**
     * The problems in the @UVEXISTS cross-project rows of a Configure dialog
     * save: the aliases this project uses, and the projects it answers. A
     * blank row is ignored. $known and $identifiers are this project's field
     * names and Identifier flags (null when unreadable: field checks are then
     * left to the runtime, which refuses what it cannot read).
     * @return string[]
     */
    private static function crossSettingsProblems(array $settings, $pid, $known, $identifiers)
    {
        // Each column is read by instance index, as rowsFromFlatSettings reads
        // the rule rows: a column with a gap must not shift its values into
        // the row above.
        $col = function ($k) use ($settings) {
            return (isset($settings[$k]) && is_array($settings[$k])) ? $settings[$k] : [];
        };
        $rows = function () use ($col) {
            $n = 0;
            foreach (func_get_args() as $k) {
                foreach (array_keys($col($k)) as $i) if (is_int($i) && $i >= $n) $n = $i + 1;
            }
            return $n;
        };
        $isPid = function ($v) { return preg_match('/^[1-9][0-9]{0,9}$/', trim((string) $v)) === 1; };
        $errors = [];
        $aliases = $col('exists-alias');
        $aliasPids = $col('exists-alias-project');
        $seen = [];
        for ($i = 0, $n = $rows('exists-alias', 'exists-alias-project'); $i < $n; $i++) {
            $alias = isset($aliases[$i]) ? strtolower(trim((string) $aliases[$i])) : '';
            $target = isset($aliasPids[$i]) ? trim((string) $aliasPids[$i]) : '';
            if ($alias === '' && $target === '') continue;
            $where = '@UVEXISTS project alias ' . ($i + 1) . ': ';
            if (!preg_match('/^[a-z][a-z0-9_-]{0,39}$/', $alias)) {
                $errors[] = $where . 'the alias must start with a letter and hold only letters, digits, _ and - (at most 40).';
            } elseif (isset($seen[$alias])) {
                $errors[] = $where . 'the alias "' . $alias . '" is set up twice.';
            }
            $seen[$alias] = true;
            if (!$isPid($target)) {
                $errors[] = $where . 'choose the project the alias stands for.';
            } elseif ($pid && (int) $target === (int) $pid) {
                $errors[] = $where . 'the alias stands for this project — a lookup without "project" already looks here.';
            }
        }
        $projects = $col('exists-consumer-project');
        $targets = $col('exists-consumer-targets');
        $returns = $col('exists-consumer-returns');
        $modes = $col('exists-consumer-mode');
        $surveys = $col('exists-consumer-surveys');
        $seen = [];
        for ($i = 0, $n = $rows('exists-consumer-project', 'exists-consumer-targets', 'exists-consumer-returns', 'exists-consumer-mode', 'exists-consumer-surveys'); $i < $n; $i++) {
            $p = isset($projects[$i]) ? trim((string) $projects[$i]) : '';
            $t = isset($targets[$i]) ? trim((string) $targets[$i]) : '';
            if ($p === '' && $t === '') continue;
            $where = 'Projects that may look up values here, row ' . ($i + 1) . ': ';
            if (!$isPid($p)) {
                $errors[] = $where . 'choose the project that may ask.';
            } elseif ($pid && (int) $p === (int) $pid) {
                $errors[] = $where . 'this project does not need to be listed — its own lookups are always answered.';
            } elseif (isset($seen[(int) $p])) {
                $errors[] = $where . 'project ' . (int) $p . ' is listed twice; keep one row for it.';
            }
            if ($isPid($p)) $seen[(int) $p] = true;
            $fields = self::consumerTargets($t);
            if (!$fields) {
                $errors[] = $where . 'list the fields that project may search or filter on, separated by commas ("record" for the record ID).';
                continue;
            }
            foreach (array_keys($fields) as $f) {
                if ($f !== 'record' && is_array($known) && !in_array($f, $known, true)) {
                    $errors[] = $where . '"' . $f . '" is not a field in this project — check the spelling.';
                }
            }
            $mode = isset($modes[$i]) ? trim((string) $modes[$i]) : '';
            if ($mode !== '' && $mode !== 'rights' && $mode !== 'answer') $errors[] = $where . 'choose who gets an answer.';
            $sv = in_array(isset($surveys[$i]) ? $surveys[$i] : false, [true, 1, '1', 'true'], true);
            if ($sv && $mode !== 'answer') {
                $errors[] = $where . 'survey respondents can be answered only when any signed-in user is answered ("Who gets an answer").';
            }
            if ($mode === 'answer' && is_array($identifiers)) {
                foreach (array_keys($fields) as $f) {
                    // "record" is the record-ID field, the first field of the dictionary.
                    $name = $f === 'record' ? ((is_array($known) && $known) ? $known[0] : null) : $f;
                    if ($name !== null && isset($identifiers[$name])) {
                        $errors[] = $where . '"' . $f . '" is an Identifier, so it can be searched only by users with rights in '
                            . 'this project — choose "Only users who have rights" or remove the field.';
                    }
                }
            }
            // Values copied out ("return") are answered only to a user who may
            // read them here: never under "any signed-in user".
            $r = isset($returns[$i]) ? trim((string) $returns[$i]) : '';
            if ($r === '') continue;
            $rf = self::consumerTargets($r);
            if (!$rf) {
                $errors[] = $where . 'the fields it may copy must be field names separated by commas ("record" for the record ID).';
                continue;
            }
            foreach (array_keys($rf) as $f) {
                if ($f !== 'record' && is_array($known) && !in_array($f, $known, true)) {
                    $errors[] = $where . '"' . $f . '" (a field it may copy) is not a field in this project — check the spelling.';
                }
            }
            if ($mode === 'answer') {
                $errors[] = $where . 'values can be copied only by users with rights in this project — choose "Only users who '
                    . 'have rights", or leave the fields it may copy empty.';
            }
        }
        return $errors;
    }

    /**
     * Reassemble per-rule rows from the flat key => [per-instance values] shape
     * validateSettings() receives for repeatable sub-settings.
     */
    private static function rowsFromFlatSettings(array $settings)
    {
        $keys = ['references-json', 'rule-note', 'rule-type', 'fields', 'fields-csv', 'when', 'case-sensitive', 'assert', 'assert-exact', 'message',
                 'unique-with', 'unique-also', 'unique-scope', 'unique-surveys',
                 'algorithm', 'source',
                 'suggest-fix', 'camera-scan-hide', 'pattern', 'alternates-json', 'strip', 'keep-chars', 'id-lengths', 'id-min-len', 'id-max-len',
                 'expected-count', 'enter-saves', 'block-save'];
        $n = count($settings['rules']);
        foreach ($keys as $k) {
            if (isset($settings[$k]) && is_array($settings[$k])) $n = max($n, count($settings[$k]));
        }
        $rows = [];
        for ($i = 0; $i < $n; $i++) {
            $row = [];
            foreach ($keys as $k) {
                $row[$k] = (isset($settings[$k]) && is_array($settings[$k]) && array_key_exists($i, $settings[$k]))
                    ? $settings[$k][$i] : null;
            }
            $rows[] = $row;
        }
        return $rows;
    }

    /**
     * Rules declared as @UVALIDATE field annotations. Parsing and validation live
     * in AnnotationRules (pure, unit-tested); this is only the REDCap glue. Tags
     * on non-text fields become a visible config error rather than a silent no-op.
     */
    /** pid => the parse cache of this request (parsedTags): entries, the keys used, whether it must be written. */
    private $parseCache = [];

    /** A parse cheaper than this many milliseconds is not kept; null is RuleCache::MIN_MS. A test lowers it. */
    private $parseCacheMinMs = null;

    /**
     * AnnotationRules::parseAllTags() for one annotation of $pid, from the
     * project's parse cache when it holds this exact text parsed with these
     * options by this build (php/RuleCache.php says why that cannot be stale).
     *
     * Only a parse that took RuleCache::MIN_MS or longer is kept: one accepted
     * annotation cost 1.1 s on every request (VAL-3), while an ordinary one
     * costs less than looking it up would. What comes out of the cache is the
     * parse and nothing else. The field hooks, the dictionary checks, the
     * grouping and the branching in getAnnotationRules() and getRules() run on
     * it on every request, so an edited dictionary or setting is seen at once.
     *
     * Without a project, or without the module's secret to check the stored
     * text with, the annotation is parsed and nothing is kept.
     */
    private function parsedTags($pid, $ann, array $opts)
    {
        if (!$pid) return AnnotationRules::parseAllTags($ann, $opts);
        $pid = (int) $pid;
        if (!isset($this->parseCache[$pid])) $this->parseCache[$pid] = $this->loadParseCache($pid);
        if ($this->parseCache[$pid]['off']) return AnnotationRules::parseAllTags($ann, $opts);
        $key = RuleCache::key(RuleCache::signature(), $opts, $ann);
        if (isset($this->parseCache[$pid]['entries'][$key])) {
            $this->parseCache[$pid]['used'][$key] = true;
            return $this->parseCache[$pid]['entries'][$key];
        }
        $t = microtime(true);
        $frags = AnnotationRules::parseAllTags($ann, $opts);
        $ms = (microtime(true) - $t) * 1000;
        $min = $this->parseCacheMinMs === null ? RuleCache::MIN_MS : $this->parseCacheMinMs;
        if ($ms >= $min && RuleCache::storable($frags)) {
            $this->parseCache[$pid]['entries'][$key] = $frags;
            $this->parseCache[$pid]['used'][$key] = true;
            $this->parseCache[$pid]['dirty'] = true;
        }
        return $frags;
    }

    /**
     * The project's stored parse cache, opened: ['off' => true] when there is
     * no secret to check it with or it cannot be read. The secret is the one
     * the audit log's hashes use; it is read here and never made, so a page
     * view does not create a system setting.
     */
    private function loadParseCache($pid)
    {
        try {
            $secret = $this->getSystemSetting('log-hmac-key');
            if (!is_string($secret) || strlen($secret) < 64) return ['off' => true];
            $entries = RuleCache::open($this->getProjectSetting(RuleCache::SETTING, $pid), $secret, $pid);
            return ['off' => false, 'secret' => $secret, 'entries' => $entries, 'used' => [], 'dirty' => false];
        } catch (\Throwable $e) {
            Faults::swallow($e, 'UniversalValidator::loadParseCache');
            return ['off' => true];
        }
    }

    /**
     * Write the project's parse cache when this request changed it. After a
     * build of every field ($full) the entries no annotation asked for are
     * dropped first: their text is no longer in the dictionary, or the module
     * or its settings changed. A build for some fields drops nothing.
     */
    private function flushParseCache($pid, $full)
    {
        if (!$pid) return;
        $pid = (int) $pid;
        if (!isset($this->parseCache[$pid]) || $this->parseCache[$pid]['off']) return;
        $c = $this->parseCache[$pid];
        if ($full) {
            $kept = array_intersect_key($c['entries'], $c['used']);
            if (count($kept) !== count($c['entries'])) { $c['entries'] = $kept; $c['dirty'] = true; }
        }
        if ($c['dirty']) {
            $c['dirty'] = false;
            try {
                $sealed = RuleCache::seal($c['entries'], $c['secret'], $pid);
                if ($sealed !== null && is_callable([$this, 'setProjectSetting'])) {
                    $this->setProjectSetting(RuleCache::SETTING, $sealed, $pid);
                }
            } catch (\Throwable $e) {
                Faults::swallow($e, 'UniversalValidator::flushParseCache');
            }
        }
        $this->parseCache[$pid] = $c;
    }

    private function getAnnotationRules($pid = null, ?array $scope = null)
    {
        // the @UVDELTA hooks remember answers for one build of the rules, read
        // with one set of options (deltaRemembered, deltaTagsAsWritten)
        $this->deltaHeldMemo = [];
        $this->deltaTagsMemo = [];
        $dd = $this->dataDictionary($pid);
        if (!$dd) return [];
        $perField = [];
        foreach ($dd as $name => $meta) {
            $ann = isset($meta['field_annotation']) ? (string) $meta['field_annotation'] : '';
            // Cheap pre-filter: every module tag starts with "@UV" (@UVALIDATE,
            // @UVASSERT, …). parseAllTags then finds the real, boundary-checked ones.
            if ($ann === '' || stripos($ann, '@UV') === false) continue;
            // A build for some fields (getRules $fields) reads their tags and
            // every tag that may return a value. A JSON escape could spell
            // "return", so a tag holding a backslash is read too.
            if ($scope !== null && !isset($scope[$name]) && stripos($ann, 'return') === false
                && strpos($ann, '\\') === false) continue;
            $frags = $this->parsedTags($pid, $ann, $this->temporalOptions($pid));
            if ($frags === null) continue; // no module tag (e.g. @UVALIDATED)
            // Field-type eligibility is per MODE (php/modes.json): check-
            // character/regex still needs a Text/Notes input; a constraint
            // (@UVASSERT) reads any scalar field's answer, so it accepts
            // dropdowns/dates/etc. A mode may add its own checks on the field's
            // dictionary row through its "field" hook.
            $ftype = isset($meta['field_type']) ? $meta['field_type'] : '';
            foreach ($frags as $k => $frag) {
                if (isset($frag['error'])) continue;
                $mode = ModeRegistry::modeOfType(isset($frag['type']) ? $frag['type'] : '');
                $why = ModeRegistry::ineligibleWhy($mode, $ftype);
                if ($why !== null) {
                    $frags[$k] = ['error' => $why, '_tag' => ModeRegistry::tag($mode)];
                    continue;
                }
                $hook = ModeRegistry::hook($mode, 'field');
                // $k, the tag's place in $frags, lets a hook tell the tags
                // before it apart (@UVDELTA, review R9-7); the others ignore it
                if ($hook !== null) $frags[$k] = $this->$hook($frag, $name, $meta, $pid, $k);
            }
            $perField[$name] = $frags;
        }
        // Every annotation of the build has been parsed: what the parse cache
        // gained is written, and after a build of every field what it no
        // longer needs is dropped (parsedTags).
        $this->flushParseCache($pid, $scope === null);
        if (!$perField) return [];
        // Dictionary-dependent reference checks for this channel — parseAllTags/
        // checkFragment already validated syntax; whether the referenced fields
        // exist (and checkbox codes are real) needs the dd, which is in hand
        // here. Every condition key is checked (the "when" gate, the "assert"
        // test, ...), then the mode's own "dictionary" hook runs.
        $types = null;
        $choices = null;
        foreach ($perField as $name => $frags) {
            foreach ($frags as $k => $frag) {
                if (isset($frag['error'])) continue;
                $mode = ModeRegistry::modeOfType(isset($frag['type']) ? $frag['type'] : '');
                foreach (ModeRegistry::condKeys() as $condKey) {
                    if (!isset($frag[$condKey])) continue;
                    $w = Logic::parse($frag[$condKey], ModeRegistry::condOptions($condKey, $this->temporalOptions($pid)));
                    if (empty($w['ok'])) continue; // syntax error already surfaced
                    if ($types === null) {
                        $types = $this->projectFieldTypes($pid);
                        $choices = $this->projectFieldChoices($pid);
                    }
                    $errs = Logic::checkRefs($w['ast'], $types === null ? [] : $types, $choices === null ? [] : $choices, ModeRegistry::condLabel($condKey));
                    if (!$errs && $types !== null) {
                        $ddNow = $this->dataDictionary($pid);
                        $why = (is_array($ddNow) && $ddNow) ? self::conditionKindProblem($w['ast'], $ddNow, ModeRegistry::condLabel($condKey), false,
                            $pid ? $this->missingDataCodes($pid) : [], isset($frag['references']) && is_array($frag['references']) ? $frag['references'] : []) : null;
                        if ($why !== null) $errs = [$why];
                    }
                    if ($errs) {
                        $perField[$name][$k] = ['error' => implode(' ', $errs),
                            '_tag' => ModeRegistry::tag($mode)];
                        break;
                    }
                }
                if (isset($perField[$name][$k]['error'])) continue;
                $hook = ModeRegistry::hook($mode, 'dictionary');
                if ($hook === null) continue;
                if ($types === null) {
                    $types = $this->projectFieldTypes($pid);
                    $choices = $this->projectFieldChoices($pid);
                }
                $perField[$name][$k] = $this->$hook($frag, $name, $types, $choices, $pid, $k);
            }
        }
        return AnnotationRules::groupMulti($perField);
    }

    /**
     * @UVUNIQUE "field" hook: refuse the survey opt-in when the primary field,
     * any composite "with" field (H-01) or any "also" field is an Identifier,
     * naming the offending field so a composite hit is not mistaken for the
     * primary one. An "also" field is searched for the typed value, so an
     * answer of "already used" says that value is saved there.
     */
    private function annotateUniqueField(array $frag, $name, array $meta, $pid)
    {
        if (empty($frag['uniqueSurveys'])) return $frag;
        $withF = (isset($frag['uniqueWith']) && is_array($frag['uniqueWith'])) ? $frag['uniqueWith'] : [];
        $alsoF = (isset($frag['uniqueAlso']) && is_array($frag['uniqueAlso'])) ? $frag['uniqueAlso'] : [];
        $idField = self::firstIdentifier($this->projectIdentifierFields($pid), array_merge([$name], $withF, $alsoF));
        if ($idField === null) {
            $off = self::surveyAlsoProblem($this->dataDictionary($pid), $name, $alsoF);
            return $off === null ? $frag : ['error' => $off, '_tag' => AnnotationRules::TAG_UNIQUE];
        }
        $role = $idField === $name ? '' : (in_array($idField, $withF, true) ? 'composite "with" field "' : '"also" field "');
        return ['error' => ($role === '' ? '' : $role . $idField . '": ')
            . self::SURVEY_ON_IDENTIFIER, '_tag' => AnnotationRules::TAG_UNIQUE];
    }

    /**
     * Whether $field is on $instrument, the form or survey the caller of a
     * live lookup has open. A field the dictionary cannot place, or a request
     * with no instrument, is not (fail closed).
     */
    private static function onCallerInstrument($dd, $field, $instrument)
    {
        if ($instrument === null || $instrument === '') return false;
        $home = (is_array($dd) && isset($dd[$field]['form_name'])) ? (string) $dd[$field]['form_name'] : '';
        return $home !== '' && $home === (string) $instrument;
    }

    /**
     * Why the survey opt-in cannot go with these "also" fields, or null.
     *
     * A respondent's "already used" says the value is saved in one of the
     * searched fields. On the tagged field's own instrument those are fields
     * of the survey the respondent is filling in; on any other instrument
     * they may be fields no respondent ever sees, such as a staff-only note,
     * so the opt-in is refused for them. A dictionary that cannot place the
     * fields refuses too.
     */
    private static function surveyAlsoProblem($dd, $field, array $also)
    {
        if (!$also) return null;
        $home = (is_array($dd) && isset($dd[$field]['form_name'])) ? (string) $dd[$field]['form_name'] : null;
        foreach ($also as $a) {
            $form = (is_array($dd) && isset($dd[$a]['form_name'])) ? (string) $dd[$a]['form_name'] : null;
            if ($home !== null && $form === $home) continue;
            return '"also" field "' . $a . '" is not on the instrument of "' . $field . '" ("'
                . ($home === null ? '?' : $home) . '") — with "surveys": true every "also" field must be on that '
                . 'instrument, so a respondent is only told about fields of the survey they are filling in.';
        }
        return null;
    }

    /**
     * @UVUNIQUE "dictionary" hook: composite-key fields must exist and hold ONE
     * scalar value (checkbox is multi-valued; file/descriptive have no
     * comparable value), and "with" naming the field itself is a tautology,
     * not a composite. Each "also" field must exist, hold one value and store
     * it the way the field does (checkUniqueAlso).
     */
    private function annotateUniqueDictionary(array $frag, $name, $types, $choices, $pid = null)
    {
        $errs = [];
        if (isset($frag['uniqueWith'])) $errs = self::checkUniqueWith($frag['uniqueWith'], $name, $types, $this->dataDictionary($pid));
        if (!$errs && isset($frag['uniqueWith']) && is_array($frag['uniqueWith']) && $frag['uniqueWith']) {
            $p = self::withPlacementProblem($frag['uniqueWith'], $name, $this->dataDictionary($pid), $pid ? $this->eventLayout($pid) : null);
            if ($p !== null) $errs[] = $p;
        }
        if (!$errs && isset($frag['uniqueAlso']) && is_array($frag['uniqueAlso'])) {
            $dd = $this->dataDictionary($pid);
            $errs = self::checkUniqueAlso($frag['uniqueAlso'], $name, $types, $dd);
            if (!$errs) {
                $p = self::alsoPlacementProblem($frag['uniqueAlso'], $name,
                    (isset($frag['uniqueWith']) && is_array($frag['uniqueWith'])) ? $frag['uniqueWith'] : [],
                    isset($frag['uniqueScope']) ? $frag['uniqueScope'] : 'project', $dd, $pid ? $this->eventLayout($pid) : null);
                if ($p !== null) $errs[] = $p;
            }
        }
        return $errs ? ['error' => implode(' ', $errs), '_tag' => AnnotationRules::TAG_UNIQUE] : $frag;
    }

    /**
     * @UVEXISTS "field" hook: the survey opt-in is refused when any field the
     * lookup touches is an Identifier — the field itself, the fields it is
     * matched by, the searched fields, and the record-ID field for a record-ID
     * lookup. "Found" on an identifying value is the same existence oracle the
     * @UVUNIQUE refusal closes. Fails CLOSED: flags that cannot be read refuse.
     */
    private function annotateExistsField(array $frag, $name, array $meta, $pid)
    {
        if (empty($frag['existsSurveys'])) return $frag;
        $ids = $this->projectIdentifierFields($pid);
        $touch = array_merge([$name],
            (isset($frag['existsLocal']) && is_array($frag['existsLocal'])) ? $frag['existsLocal'] : [],
            (isset($frag['existsTargets']) && is_array($frag['existsTargets'])) ? $frag['existsTargets'] : []);
        // The searched fields of another project are checked there
        // (annotateExistsRemote).
        if (($frag['existsIn'] ?? null) === 'record' && !isset($frag['existsProject'])) {
            $pk = $this->recordIdFieldOf($pid);
            if ($pk !== '') $touch[] = $pk;
        }
        $hit = $ids === null ? $name : self::firstIdentifier($ids, $touch);
        if ($hit === null) return $frag;
        return ['error' => ($ids === null
                ? 'the survey lookup ("surveys") cannot be enabled while the project\'s Identifier flags cannot be read.'
                : 'field "' . $hit . '" is an Identifier, so the survey lookup ("surveys") cannot be enabled: a survey '
                  . 'answer of "found" would let anyone holding the survey link test whether a value is in this study. '
                  . 'Drop "surveys" (staff still get the live check, and the post-save audit and the Validation scan '
                  . 'still cover survey answers), or un-flag the field if it is not identifying.'),
            '_tag' => AnnotationRules::TAG_EXISTS];
    }

    /**
     * @UVEXISTS "dictionary" hook: the searched field and each "match" field
     * must exist and hold one scalar value, the searched field must not be the
     * field itself, a pair of fields compared with each other must hold the
     * same kind of date (or both no date: REDCap stores dates as Y-M-D and
     * dates compare as stored) and, when both hold numbers, use the same
     * decimal mark, and "event" must name an event of the project. "where"
     * must work against the entry found (existsWhereProblem).
     */
    private function annotateExistsDictionary(array $frag, $name, $types, $choices, $pid = null)
    {
        if (isset($frag['existsProject'])) return $this->annotateExistsRemote($frag, $name, $types, $pid);
        $refuse = function ($why) { return ['error' => $why, '_tag' => AnnotationRules::TAG_EXISTS]; };
        $dd = $this->dataDictionary($pid);
        if (!is_array($dd) || !is_array($types)) return $refuse('the data dictionary could not be read, so "in" cannot be checked.');
        $scalar = self::EXISTS_SCALAR_TYPES;
        // The comparison is on stored text, so two fields match only when REDCap
        // stores them the same way: a datetime to the minute never equals one
        // to the second, nor a time to the minute one to the second.
        $family = function ($f) use ($dd) {
            return self::storedKindOf(isset($dd[$f]) ? self::validationOf($dd[$f]) : '');
        };
        $field = function ($f, $role) use ($types, $scalar) {
            if (!isset($types[$f])) return $role . ' "' . $f . '" is not a field in this project — check the spelling.';
            if (!in_array($types[$f], $scalar, true)) {
                return $role . ' "' . $f . '" is a ' . $types[$f] . ' field — the lookup needs one value per field.';
            }
            return null;
        };
        $in = isset($frag['existsIn']) ? $frag['existsIn'] : '';
        $pairs = [];
        if ($in !== 'record') {
            if ($in === $name) return $refuse('"in" names this field itself — a value is always found in its own field. Name the field that holds the saved values.');
            $why = $field($in, '"in" field');
            if ($why !== null) return $refuse($why);
            $pairs[] = [$in, $name];
        }
        foreach ((isset($frag['existsMatch']) && is_array($frag['existsMatch'])) ? $frag['existsMatch'] : [] as $t => $l) {
            $why = $field((string) $t, '"match" target');
            if ($why === null) $why = $field($l, '"match" field');
            if ($why !== null) return $refuse($why);
            if ($l === $name) return $refuse('"match" uses this field itself for "' . $t . '" — it is already the value looked up.');
            $pairs[] = [(string) $t, $l];
        }
        $mark = function ($f) use ($dd) { return self::numberMarkOf(isset($dd[$f]) ? $dd[$f] : null); };
        foreach ($pairs as list($a, $b)) {
            if ($family($a) !== $family($b)) {
                return $refuse('"' . $a . '" holds ' . $family($a) . ' and "' . $b . '" holds ' . $family($b)
                    . ' — values are compared as REDCap stores them, so both must be the same kind.');
            }
            $why = self::markMismatch($a, $mark($a), $b, $mark($b), '');
            if ($why !== null) return $refuse($why);
        }
        if (isset($frag['existsEvent'])) {
            if ($this->eventIdOf($pid, $frag['existsEvent']) === null) {
                return $refuse('"event" "' . $frag['existsEvent'] . '" is not an event of this project — use its unique event name.');
            }
        }
        $why = $this->existsMatchProblem($frag, $name, $dd, $dd, $pid, '');
        if ($why !== null) return $refuse($why);
        if (isset($frag['existsWhere'])) {
            $why = $this->existsWhereProblem($frag, $name, $dd, $dd, $pid, '');
            if ($why !== null) return $refuse($why);
        }
        if (isset($frag['existsReturn'])) {
            $why = $this->existsReturnProblem($frag, $name, $dd, $dd, $pid, $pid, '', $this->projectIdentifierFields($pid));
            if ($why !== null) return $refuse($why);
        }
        // "in" on this field's own form (EXS-6): the page sends what that
        // field holds there now, and the record being edited is judged by it,
        // as the audit judges the saved record.
        if ($in !== 'record' && isset($dd[$in]['form_name'], $dd[$name]['form_name'])
                && (string) $dd[$in]['form_name'] === (string) $dd[$name]['form_name']) {
            $frag['existsSelfIn'] = (string) $in;
        }
        return $frag;
    }

    /**
     * Why the "return" of an exists rule on $name cannot work, or null; on
     * success $frag gains existsReturnNumbers (the fields here that hold
     * numbers, where "7.80" and "7.8" are one value). $ddThere is the
     * dictionary of the project searched ($pidThere; $there names it in a
     * message, '' for this one), $ddHere this project's; $idsThere its
     * Identifier flags (null: unreadable, every field counts as one).
     *
     * Each field there exists and holds one value, and is read from the entry
     * the lookup found: the form of "in" or a form that does not repeat (an
     * entry of another repeating form would be any of its instances). With
     * "in":"record" every field must be on a form that does not repeat, and a
     * longitudinal project needs "event", the event the values are read from.
     * In a longitudinal project each field's form must also be in every event
     * the entry can be found in ("event", or each event that holds the form
     * of "in", and with "scope":"event" this field's form too): elsewhere the
     * entry has no value for it. The record ID is in every event. Each field here
     * passes returnTargetBasics (on this form, not this field, not a field
     * the lookup reads, not the record ID, not filled by REDCap) and can hold
     * the value (existsReturnPairProblem). A field flagged Identifier there
     * may go only into a field flagged Identifier here, so a de-identified
     * export does not carry it.
     *
     * Another project's forms, events and choice codes are not named here: a
     * refusal that would name them gives CROSS_RETURN_UNAVAILABLE instead, as
     * annotateExistsRemote does for an event that is not one of its events.
     */
    private function existsReturnProblem(array &$frag, $name, array $ddThere, array $ddHere, $pidThere, $pidHere, $there, $idsThere)
    {
        $pkThere = $ddThere ? (string) array_keys($ddThere)[0] : null;
        $hide = function ($why) use ($there, $pidThere) {
            return $there === '' ? $why : sprintf(self::CROSS_RETURN_UNAVAILABLE, (int) $pidThere);
        };
        $shape = $this->existsEntryShape($frag, $name, $ddThere, $ddHere, $pidThere, $there, '"return"', 'copied');
        if (isset($shape['problem'])) return $shape['hide'] ? $hide($shape['problem']) : $shape['problem'];
        $idsHere = $this->projectIdentifierFields($pidHere);
        $inputs = [];
        foreach ((isset($frag['existsLocal']) && is_array($frag['existsLocal'])) ? $frag['existsLocal'] : [] as $l) $inputs[(string) $l] = true;
        if ($there === '') {
            foreach ((isset($frag['existsTargets']) && is_array($frag['existsTargets'])) ? $frag['existsTargets'] : [] as $t) $inputs[(string) $t] = true;
        }
        $numbers = [];
        foreach ($frag['existsReturn'] as $s => $t) {
            $s = (string) $s;
            $src = $s === 'record' ? $pkThere : $s;
            $short = '"return" "' . $s . '"';
            if ($src === null || !isset($ddThere[$src])) return $short . ' is not a field' . ($there === '' ? ' in this project' : $there) . ' — check the spelling.';
            $ms = $ddThere[$src];
            $ts = isset($ms['field_type']) ? (string) $ms['field_type'] : '';
            if (!in_array($ts, self::EXISTS_SCALAR_TYPES, true)) {
                return $short . $there . ' is a ' . $ts . ' field — "return" copies one value per field.';
            }
            // The record ID is in every event of the record, by either name.
            $why = self::existsEntryPlacement($shape, $frag, $ms, $short . $there, 'Copy', 'copy', $src !== $pkThere);
            if ($why !== null) return $hide($why);
            $label = $short . ' field "' . $t . '"';
            $why = self::returnTargetBasics((string) $t, $short, $label, $name, 'this field', $ddHere, $inputs,
                function (array $mt) use ($ms, $label, $s, $there) {
                    return self::existsReturnPairProblem($ms, $mt, $label, $s, $there);
                });
            if ($why !== null) return $why;
            $idThere = $idsThere === null || self::isIdentifier($idsThere, $src);
            if ($idThere && ($idsHere === null || !self::isIdentifier($idsHere, (string) $t))) {
                return $short . $there . ' is an Identifier' . ($idsThere === null ? ' (the Identifier flags could not be read)' : '')
                    . ', so "[' . $t . ']" must be flagged Identifier too — otherwise a de-identified export would carry it.';
            }
            if (self::numberMarkOf($ddHere[(string) $t]) !== null) $numbers[] = (string) $t;
        }
        // Asked last, so a field that cannot take the value at all says why.
        // A rule with "return" never runs on a survey page.
        foreach ($frag['existsReturn'] as $s => $t) {
            $why = self::returnTargetTypable((string) $t, '"return" "' . $s . '" field "' . $t . '"', $ddHere, false);
            if ($why !== null) return $why;
        }
        $frag['existsReturnNumbers'] = $numbers;
        return null;
    }

    /**
     * Where an entry an exists rule finds can be, in project $pidThere, for a
     * part of the rule that reads fields out of it ($key: '"return"' or
     * '"where"'; $done: what is done with those values, for a message):
     * ['in', 'inForm' (the form of "in"; null with "in":"record"),
     * 'repeating' (form => true for the forms that repeat), 'events' (the
     * event ids the entry can be in: "event", or each event that holds the
     * form of "in", and with "scope":"event" this field's form too; null in a
     * classic project), 'byEvent' (event id => form => true)]. Or
     * ['problem' => why, 'hide' => whether the reason describes how the
     * project searched is built, which another project's refusal must not
     * show]. With "in":"record" a longitudinal project needs "event", an
     * event that does not repeat: the record's entry is its row there.
     */
    private function existsEntryShape(array $frag, $name, array $ddThere, array $ddHere, $pidThere, $there, $key, $done)
    {
        $in = isset($frag['existsIn']) ? (string) $frag['existsIn'] : '';
        $inForm = ($in !== 'record' && isset($ddThere[$in]['form_name'])) ? (string) $ddThere[$in]['form_name'] : null;
        $layout = $this->repeatingLayout($pidThere);
        if ($layout === null) {
            return ['problem' => 'which forms repeat in ' . ($there === '' ? 'this project' : 'project ' . (int) $pidThere)
                . ' could not be read, so ' . $key . ' cannot be checked.', 'hide' => false];
        }
        $long = $this->projectLongitudinal($pidThere);
        if ($in === 'record' && !isset($frag['existsEvent']) && $long !== false) {
            return ['problem' => $key . ' with "in":"record" needs "event" in a longitudinal project: the event whose values are '
                . $done . '.', 'hide' => true];
        }
        $events = null;
        $byEvent = [];
        if ($long !== false) {
            $byEvent = $this->eventForms($pidThere);
            if ($byEvent === null) {
                return ['problem' => 'which forms each event holds in ' . ($there === '' ? 'this project' : 'project ' . (int) $pidThere)
                    . ' could not be read, so ' . $key . ' cannot be checked.', 'hide' => false];
            }
            if (isset($frag['existsEvent'])) {
                $ev = $there === '' ? $this->eventIdOf($pidThere, $frag['existsEvent']) : $this->eventIdIn($pidThere, $frag['existsEvent']);
                $events = $ev === null ? [] : [(int) $ev];
            } else {
                // "scope":"event" looks only in the event of the entry being
                // edited, so only in events that also hold this field's form
                // (the scope is this project's: refused with "project").
                $home = (($frag['existsScope'] ?? null) === 'event' && $there === '' && isset($ddHere[$name]['form_name']))
                    ? (string) $ddHere[$name]['form_name'] : null;
                $events = [];
                foreach ($byEvent as $e => $forms) {
                    if ($inForm === null || !isset($forms[$inForm])) continue;
                    if ($home !== null && !isset($forms[$home])) continue;
                    $events[] = (int) $e;
                }
            }
        }
        if ($in === 'record' && $events && isset($layout['events'][$events[0]])) {
            return ['problem' => $key . ' with "in":"record" reads one entry of "event" "' . $frag['existsEvent'] . '"' . $there
                . ', and that event repeats — name an event that does not repeat.', 'hide' => true];
        }
        return ['in' => $in, 'inForm' => $inForm, 'repeating' => $layout['forms'], 'events' => $events, 'byEvent' => $byEvent];
    }

    /**
     * Why a field of the project searched ($meta, its dictionary row) cannot
     * be read from the one entry an exists rule finds (existsEntryShape
     * $shape), or null: it is on another form that repeats, or (when
     * $checkEvents: the record ID is in every event) on a form missing from
     * an event the entry can be in. $label starts the message; $Verb/$verb
     * say what the rule does with such fields ("Copy", "Test").
     */
    private static function existsEntryPlacement(array $shape, array $frag, array $meta, $label, $Verb, $verb, $checkEvents = true)
    {
        $form = isset($meta['form_name']) ? (string) $meta['form_name'] : '';
        $in = $shape['in'];
        // inForm is null with "in":"record": no repeating form is allowed
        if (isset($shape['repeating'][$form]) && $form !== $shape['inForm']) {
            return $label . ' is on the repeating form "' . $form . '"'
                . ($in === 'record' ? '' : ', not on "' . (string) $shape['inForm'] . '" with "' . $in . '"')
                . ' — the lookup finds one entry, and that form holds many. ' . $Verb
                . ' fields of the form the lookup searches, or of a form that does not repeat.';
        }
        if ($checkEvents && $shape['events'] !== null && $form !== $shape['inForm']) {
            foreach ($shape['events'] as $e) {
                if (isset($shape['byEvent'][$e][$form])) continue;
                return $label . ' is on the form "' . $form . '", which is not in every event '
                    . (isset($frag['existsEvent']) ? '"' . $frag['existsEvent'] . '" names' : 'that holds "' . (string) $shape['inForm'] . '"')
                    . ' — the entry found there has no value for it. Name an "event" that holds both forms, or ' . $verb
                    . ' fields of a form every such event holds.';
            }
        }
        return null;
    }

    /**
     * Why a "match" target of an exists rule on $name cannot be read from the
     * entry the lookup finds in project $pidThere, or null (EXI-10): it is on
     * another form that repeats, or on a form missing from an event the
     * entry can be in (existsEntryPlacement, as "where" and "return" are
     * checked). Such a rule was accepted, and then every value was "not
     * found": the entry never holds the target. Where what repeats, or which
     * forms an event holds, cannot be read, the rule is left as it is: it
     * may be one that works. Another project's forms and events are not
     * named: its refusal is CROSS_UNAVAILABLE.
     */
    private function existsMatchProblem(array $frag, $name, array $ddThere, array $ddHere, $pidThere, $there)
    {
        $match = (isset($frag['existsMatch']) && is_array($frag['existsMatch'])) ? $frag['existsMatch'] : [];
        if (!$match) return null;
        $shape = $this->existsEntryShape($frag, $name, $ddThere, $ddHere, $pidThere, $there, '"match"', 'matched');
        if (isset($shape['problem'])) return null;
        $pkThere = $ddThere ? (string) array_keys($ddThere)[0] : null;
        foreach ($match as $t => $_) {
            $t = (string) $t;
            if (!isset($ddThere[$t]) || !is_array($ddThere[$t])) continue;
            $why = self::existsEntryPlacement($shape, $frag, $ddThere[$t], '"match" target "[' . $t . ']"' . $there, 'Match',
                'match', $t !== $pkThere);
            if ($why !== null) return $there === '' ? $why : sprintf(self::CROSS_UNAVAILABLE, (int) $pidThere);
        }
        return null;
    }

    /**
     * Why the "where" of an exists rule on $name cannot work against project
     * $pidThere (dictionary $ddThere; $there names it in a message, '' for
     * this one), or null:
     *   - each field it tests is a field there, a checkbox tested as
     *     [field(code)] with one of its codes (Logic::checkRefs);
     *   - a field compared with a field holds the same kind of date, time or
     *     neither, and numbers with the same decimal mark;
     *   - a date, datetime or time field is compared with a literal written
     *     as REDCap stores it (Y-M-D, H:M), a number field with no comma in
     *     its literal ("3,5" would be read as text: write "3.5");
     *   - each field can be read from the entry found (existsEntryShape,
     *     existsEntryPlacement): a field the entry has no value for would read
     *     blank, and a blank passes "<>".
     * Another project's refusal is CROSS_FILTER_UNAVAILABLE whenever the
     * reason would describe its fields, codes, forms or events.
     */
    private function existsWhereProblem(array $frag, $name, array $ddThere, array $ddHere, $pidThere, $there)
    {
        $hide = function ($why) use ($there, $pidThere) {
            return $there === '' ? $why : sprintf(self::CROSS_FILTER_UNAVAILABLE, (int) $pidThere);
        };
        // arithmetic was held to the project's setting by existsWhereErrors
        $p = Logic::parse((string) $frag['existsWhere'], AnnotationRules::whereOptions(['arith' => true]));
        if (empty($p['ok'])) return 'the "where" condition ' . $p['error'];
        $types = [];
        $choices = [];
        foreach ($ddThere as $f => $m) {
            $types[$f] = isset($m['field_type']) ? (string) $m['field_type'] : '';
            if ($types[$f] === 'checkbox') {
                $choices[$f] = Logic::parseChoiceCodes(isset($m['select_choices_or_calculations']) ? $m['select_choices_or_calculations'] : '');
            }
        }
        $errs = Logic::checkRefs($p['ast'], $types, $choices, 'where');
        if ($errs) return $hide(implode(' ', $errs));
        $why = self::conditionKindProblem($p['ast'], $ddThere, 'where', true, $pidThere ? $this->missingDataCodes($pidThere) : []);
        if ($why !== null) return $hide($why);
        $shape = $this->existsEntryShape($frag, $name, $ddThere, $ddHere, $pidThere, $there, '"where"', 'tested');
        if (isset($shape['problem'])) return $shape['hide'] ? $hide($shape['problem']) : $shape['problem'];
        $pkThere = $ddThere ? (string) array_keys($ddThere)[0] : null;
        foreach (AnnotationRules::existsWhereFieldsOf((string) $frag['existsWhere']) as $f) {
            $why = self::existsEntryPlacement($shape, $frag, $ddThere[$f], '"where" field "[' . $f . ']"' . $there, 'Test', 'test',
                $f !== $pkThere);
            if ($why !== null) return $hide($why);
        }
        return null;
    }

    /**
     * The first comparison of a parsed condition that cannot answer as meant
     * against the fields of $dd, or null. $key names the condition in the
     * message ("where", "assert", "when"). Values are compared as REDCap
     * stores them, so two fields must hold the same kind of value (two dates
     * may differ in their time, two times in their seconds:
     * conditionKindsMeet), and a literal compared with a date, a time or a number must be written the
     * stored way (AST-4: '01-01-2000' against a D-M-Y field compared as text
     * and passed every date before 2000). $sameMark also asks two number
     * fields for the same decimal mark: a "where" compares stored text, while
     * "assert" and "when" read each number by its own mark (AST-1).
     * $codes are the project's Missing Data Codes: = and <> may compare a
     * field with one as written, [visit_date]<>'UNK' (AST-10).
     */
    private static function conditionKindProblem(array $n, array $dd, $key, $sameMark, array $codes = [], array $references = [])
    {
        if ($n[0] === 'cmp' && isset($n[4])) {
            // First as a comparison without a unit: a misspelled literal or a
            // field of another kind is the plainer mistake.
            $unit = $n[4];
            unset($n[4]);
            $why = self::conditionKindProblem($n, $dd, $key, $sameMark, $codes, $references);
            if ($why !== null) return $why;
            $sides = [];
            foreach ([$n[2], $n[3]] as $op) $sides[] = self::operandKind($op, $dd, $references);
            return self::conditionUnitProblem($unit, $sides, '"' . $key . '"');
        }
        if ($n[0] === 'and' || $n[0] === 'or') {
            foreach ($n[1] as $c) {
                $why = self::conditionKindProblem($c, $dd, $key, $sameMark, $codes, $references);
                if ($why !== null) return $why;
            }
            return null;
        }
        if ($n[0] === 'not') return self::conditionKindProblem($n[1], $dd, $key, $sameMark, $codes, $references);
        // A node of a kind this check was not taught throws (Logic::children)
        // rather than passing as "nothing to check" (review A1).
        if ($n[0] !== 'cmp') { Logic::children($n); return null; }
        $label = '"' . $key . '"';
        if ($n[2][0] === 'arith' || $n[3][0] === 'arith') return self::arithKindProblem($n, $dd, $label, $references);
        foreach ([$n[2], $n[3]] as $op) if (!Logic::isLeafOperand($op)) Logic::children($op);
        // A checkbox box ([cb(code)]) reads "1" or "0": no kind to compare.
        $field = function ($op) {
            return (($op[0] === 'ref' || $op[0] === 'qref') && $op[2] === null) ? $op[1] : null;
        };
        $kind = function ($f) use ($dd) { return self::storedKindOf(isset($dd[$f]) ? self::validationOf($dd[$f]) : ''); };
        $mark = function ($f) use ($dd) { return self::numberMarkOf(isset($dd[$f]) ? $dd[$f] : null); };
        $a = $field($n[2]);
        $b = $field($n[3]);
        if ($a !== null && $b !== null) {
            if (!self::conditionKindsMeet($kind($a), $kind($b))) {
                // A Text field that copies a date is the usual case: name the repair.
                $bare = '';
                foreach ([$a, $b] as $f) {
                    if ($kind($f) !== self::storedKindOf('') || ($dd[$f]['field_type'] ?? '') !== 'text' || $mark($f) !== null) continue;
                    $bare = ' If "[' . $f . ']" holds a date or a time, give it that validation.';
                }
                return $label . ' compares "[' . $a . ']", which holds ' . $kind($a) . ', with "[' . $b . ']", which holds '
                    . $kind($b) . ' — values are compared as REDCap stores them, so both must be the same kind.' . $bare;
            }
            return $sameMark ? self::markMismatch($a, $mark($a), $b, $mark($b), '') : null;
        }
        $f = $a !== null ? $a : $b;
        $lit = $n[2][0] === 'lit' ? $n[2] : ($n[3][0] === 'lit' ? $n[3] : null);
        if ($f === null || $lit === null || $lit[1] === '') return null;
        $k = $kind($f);
        $v = (string) $lit[1];
        // A field marked with a Missing Data Code holds it as written, so =
        // and <> may test for one. < > <= >= on a code have no answer.
        if (($n[1] === '=' || $n[1] === '<>') && Logic::isMissingCode($v, $codes)) return null;
        $shown = '"[' . $f . ']"';
        if (strpos($k, 'dates') === 0 && !preg_match(AnnotationRules::WINDOW_LITERAL_RE, $v)) {
            return $label . ' compares ' . $shown . ', which holds ' . $k . ', with \'' . $v . '\' — dates are compared as REDCap '
                . 'stores them, so write it as Y-M-D, such as \'2026-03-01\'' . ($k === 'dates' ? '' : ' or \'2026-03-01 08:30\'') . '.';
        }
        // Written the stored way, but no day of the calendar or no time of the
        // day: '2024-02-31' was accepted and compared as text (AST-8).
        if (strpos($k, 'dates') === 0 && (!checkdate((int) substr($v, 5, 2), (int) substr($v, 8, 2), (int) substr($v, 0, 4))
                || (strlen($v) > 10 && ((int) substr($v, 11, 2) > 23 || (int) substr($v, 14, 2) > 59 || (int) substr($v, 17, 2) > 59)))) {
            return $label . ' compares ' . $shown . ', which holds ' . $k . ', with \'' . $v . '\', which is not a date in the calendar'
                . ($k === 'dates' ? '' : ' with a time of the day') . '. For the end of a month, write its last day.';
        }
        if (strpos($k, 'times') === 0 && !preg_match('/^\d{2}:\d{2}(?::\d{2})?$/D', $v)) {
            return $label . ' compares ' . $shown . ', which holds ' . $k . ', with \'' . $v . '\' — write the time as REDCap stores it, such as \'08:30\'.';
        }
        if ($k === 'minutes and seconds' && !preg_match('/^\d{2}:\d{2}$/D', $v)) {
            return $label . ' compares ' . $shown . ', which holds ' . $k . ', with \'' . $v . '\' — write it as REDCap stores it, such as \'02:30\'.';
        }
        if ($mark($f) !== null && strpos($v, ',') !== false) {
            return $label . ' compares ' . $shown . ', which holds numbers, with \'' . $v . '\' — write numbers in ' . $label . ' with a '
                . 'decimal point, such as \'' . str_replace(',', '.', $v) . '\'.';
        }
        // A number has no order against a text, so < > <= >= with one could
        // never hold: [n]>='abc' on an integer field was accepted (AST-8).
        // "assert" and "when" only: a "where" compares stored text.
        if (!$sameMark && $mark($f) !== null && isset(Logic::ORDERED_OPS[$n[1]]) && !preg_match(Logic::NUM_RE, trim($v, " \t\r\n"))) {
            return $label . ' compares ' . $shown . ', which holds numbers, with \'' . $v . '\', which is not a number written in digits, '
                . 'so ' . $n[1] . ' could never hold. Write a number, such as 5 or 12.5.';
        }
        return null;
    }

    /**
     * One operand of a comparison as [its name, the kind it holds], for
     * conditionUnitProblem(). A checkbox box reads 1 or 0, and a binding that
     * counts, works out a number or measures an elapsed time holds no date; any
     * other holds what its field holds.
     */
    private static function operandKind(array $op, array $dd, array $references)
    {
        if ($op[0] === 'lit') return ["'" . $op[1] . "'", self::literalKindOf($op[1])];
        $none = self::storedKindOf('');
        if ($op[0] === 'binding') {
            $b = isset($references[$op[1]]) && is_array($references[$op[1]]) ? $references[$op[1]] : [];
            $name = '"{' . $op[1] . '}"';
            if (isset($b['elapsedFrom']) || !in_array($b['aggregate'] ?? 'any', ['any', 'all'], true)) return [$name, $none];
            $f = isset($b['field']) && is_string($b['field']) ? $b['field'] : '';
            return [$name, self::storedKindOf(isset($dd[$f]) ? self::validationOf($dd[$f]) : '')];
        }
        $f = $op[1];
        if ($op[2] !== null) return ['"[' . $f . '(' . $op[2] . ')]"', $none];
        return ['"[' . $f . ']"', self::storedKindOf(isset($dd[$f]) ? self::validationOf($dd[$f]) : '')];
    }

    /**
     * Why a comparison with arithmetic ($cmp) cannot answer against the
     * fields of $dd, or null. Every field in it, inside the arithmetic or
     * compared with it, must hold numbers: a Text field validated as a number
     * or an integer, a calc, a slider, a yes/no or true/false field, a
     * checkbox option, or a radio or dropdown field whose codes are all
     * numbers. A date or a time is refused with a pointer to @UVWINDOW. A
     * field the dictionary does not have is Logic::checkRefs' to name.
     *
     * A binding ({k}) of $references reads its field the same way, unless
     * its aggregate counts (count, exists, populated-count, distinct-count)
     * or it is an elapsed time: those are numbers whatever the field holds.
     * A typed binding and a set are TemporalRules::validate's to refuse
     * (RT-E2).
     */
    private static function arithKindProblem(array $cmp, array $dd, $label, array $references = [])
    {
        foreach (Logic::leaves($cmp) as $op) {
            if ($op[0] === 'binding') {
                $b = isset($references[$op[1]]) && is_array($references[$op[1]]) ? $references[$op[1]] : null;
                $agg = $b !== null && isset($b['aggregate']) ? $b['aggregate'] : null;
                if ($b === null || !isset($b['field']) || !is_string($b['field']) || isset($b['type']) || isset($b['elapsedFrom'])
                    || in_array($agg, ['count', 'exists', 'populated-count', 'distinct-count', 'any', 'all'], true)) continue;
                $f = $b['field'];
                $shown = '"{' . $op[1] . '}" (field "' . $f . '")';
            } else {
                if (($op[0] !== 'ref' && $op[0] !== 'qref') || $op[2] !== null) continue;
                $f = $op[1];
                $shown = '"[' . $f . ']"';
            }
            if (!isset($dd[$f]) || !is_array($dd[$f])) continue;
            $meta = $dd[$f];
            $type = isset($meta['field_type']) ? (string) $meta['field_type'] : '';
            if (self::numberMarkOf($meta) !== null || $type === 'yesno' || $type === 'truefalse') continue;
            $kind = self::storedKindOf(self::validationOf($meta));
            if ($type === 'text' && $kind !== 'no date or time') {
                return $label . ' uses ' . $shown . ', which holds ' . $kind . ', in arithmetic. Arithmetic in a condition does not work with '
                    . 'dates or times: check a date against another date with @UVWINDOW.';
            }
            if ($type === 'radio' || $type === 'dropdown') {
                $codes = Logic::parseChoiceCodes(isset($meta['select_choices_or_calculations']) ? $meta['select_choices_or_calculations'] : '');
                $text = array_values(array_filter($codes, function ($c) { return !preg_match(Logic::NUM_RE, (string) $c); }));
                if ($codes && !$text) continue;
                return $label . ' uses ' . $shown . ' in arithmetic, but ' . ($text ? 'its choice code "' . $text[0] . '" is not a number' : 'it has no choices')
                    . '. Arithmetic reads a choice by its code, so every code must be a number.';
            }
            return $label . ' uses ' . $shown . ' in arithmetic, but it ' . ($type === 'text' ? 'is a Text field with no number validation' : 'is a ' . $type . ' field')
                . ', which can hold text. Arithmetic needs a field that holds numbers: a Text field validated as a number or an integer, a calc, '
                . 'a slider, a yes/no or true/false field, a checkbox option, or a radio or dropdown field whose codes are all numbers.';
        }
        return null;
    }

    /**
     * Why field $mt here cannot hold every value field $ms there may hold, or
     * null. A choice (dropdown, radio, yes/no, true/false) goes into a choice
     * field that has every one of its codes, or into a Text field without
     * validation, which gets the code. A Text field with validation takes a
     * value of the same kind: the same kind of date or time (the order the
     * date is shown in may differ: REDCap stores Y-M-D), a number with the
     * same decimal mark and, when the field fixes the decimal places
     * (integer, number_Ndp), from a field that fixes the same number of
     * them, or any other validation only from the
     * same one. A Notes field and a Text field without validation take any
     * value. Nothing goes into a calc, slider, SQL, checkbox, file or
     * descriptive field.
     */
    private static function existsReturnPairProblem(array $ms, array $mt, $label, $s, $there)
    {
        $choice = ['dropdown', 'radio', 'yesno', 'truefalse'];
        $ts = isset($ms['field_type']) ? (string) $ms['field_type'] : '';
        $tt = isset($mt['field_type']) ? (string) $mt['field_type'] : '';
        if (!in_array($tt, array_merge(['text', 'notes'], $choice), true)) {
            return $label . ' is a ' . $tt . ' field — a copied value goes into a Text, Notes, dropdown, radio, yes/no or true/false field.';
        }
        $vs = strtolower(self::validationOf($ms));
        $vt = strtolower(self::validationOf($mt));
        if (in_array($tt, $choice, true)) {
            if (!in_array($ts, $choice, true)) {
                return $label . ' is a ' . $tt . ' field, and "' . $s . '"' . $there . ' is a ' . $ts
                    . ' field — a choice field takes the code of a choice field.';
            }
            $missing = array_diff(self::choiceCodesOf($ms), self::choiceCodesOf($mt));
            if ($missing) {
                // Another project's codes are not shown (existsReturnProblem).
                if ($there !== '') {
                    return $label . ' lacks a choice code that "' . $s . '"' . $there . ' can hold — give it every code of that field.';
                }
                return $label . ' has no choice ' . implode(', ', array_map(function ($c) { return '"' . $c . '"'; }, array_slice(array_values($missing), 0, 5)))
                    . ' that "' . $s . '" can hold — give it every code of that field.';
            }
            return null;
        }
        if ($tt === 'notes' || $vt === '') return null;
        if (in_array($ts, $choice, true) || $ts === 'sql') {
            return $label . ' has "' . $vt . '" validation, and "' . $s . '"' . $there . ' holds choice codes — copy it into a '
                . 'Text field without validation, or into a choice field.';
        }
        $kindS = self::storedKindOf($vs);
        $kindT = self::storedKindOf($vt);
        if ($kindS !== 'no date or time' || $kindT !== 'no date or time') {
            if ($kindS !== $kindT) {
                return $label . ' holds ' . $kindT . ' and "' . $s . '"' . $there . ' holds ' . $kindS . ' — the value is copied as '
                    . 'REDCap stores it, so both must be the same kind.';
            }
            return null;
        }
        $markT = self::numberMarkOf($mt);
        if ($markT !== null) {
            $markS = self::numberMarkOf($ms);
            if ($markS === null) {
                return $label . ' holds numbers and "' . $s . '"' . $there . ' does not — give "' . $s . '" number validation, or '
                    . 'copy it into a Text field without validation.';
            }
            $why = self::markMismatch($s, $markS, (string) ($mt['field_name'] ?? 'the field here'), $markT, $there);
            if ($why !== null) return $label . ': ' . $why;
            // REDCap's number_Ndp takes exactly N decimal places, and the value
            // is copied as saved: "7" fails number_1dp as "7.25" does.
            $placesS = self::numberPlaces($ms);
            $placesT = self::numberPlaces($mt);
            if ($placesT !== null && $placesS !== $placesT) {
                return $label . ' takes ' . ($placesT === 0 ? 'whole numbers' : 'numbers with exactly ' . $placesT . ' decimal place' . ($placesT === 1 ? '' : 's'))
                    . ' and "' . $s . '"' . $there . ' holds ' . ($placesS === null ? 'any number of decimals' : ($placesS === 0 ? 'whole numbers' : $placesS . ' decimal place' . ($placesS === 1 ? '' : 's')))
                    . ' — give it the same validation as "' . $s . '", or number validation without a place count.';
            }
            return null;
        }
        if ($vs !== $vt) {
            return $label . ' has "' . $vt . '" validation and "' . $s . '"' . $there . ' has ' . ($vs === '' ? 'none' : '"' . $vs . '"')
                . ' — a copied value must pass the field\'s validation, so both need the same one (or none here).';
        }
        return null;
    }

    /**
     * The decimal places a number field allows: 0 for an integer, N for
     * number_Ndp (comma or point), null for any (number, float, a calc, a
     * slider: whole numbers, but REDCap stores what it is given). Only asked
     * of fields numberMarkOf says hold numbers.
     */
    private static function numberPlaces(array $meta)
    {
        $type = isset($meta['field_type']) ? (string) $meta['field_type'] : '';
        if ($type !== 'text') return null;
        $v = strtolower(self::validationOf($meta));
        if ($v === 'int' || $v === 'integer') return 0;
        if (preg_match('/^number_([1-9])dp(?:_comma_decimal)?$/', $v, $m)) return (int) $m[1];
        return null;
    }

    /** The choice codes of a dropdown or radio row; yes/no and true/false hold 1 and 0. */
    private static function choiceCodesOf(array $meta)
    {
        $type = isset($meta['field_type']) ? (string) $meta['field_type'] : '';
        if ($type === 'yesno' || $type === 'truefalse') return ['1', '0'];
        return Logic::parseChoiceCodes(isset($meta['select_choices_or_calculations']) ? $meta['select_choices_or_calculations'] : '');
    }

    /**
     * What repeats in project $pid, or null when that cannot be read:
     * 'forms' => the instruments that repeat on their own in any event
     * (form => true), 'events' => the events that repeat as a whole
     * (event_id => true). REDCap lists a repeating event as "WHOLE", as a
     * node keyed '' or as a bare list; every form of its instance belongs to
     * that one instance, so its forms are not listed.
     */
    private function repeatingLayout($pid)
    {
        $map = $this->repeatingMap($pid);
        if ($map === null) return null;
        $out = ['forms' => [], 'events' => []];
        foreach ($map ?: [] as $event => $node) {
            $whole = !is_array($node);
            foreach (is_array($node) ? $node : [] as $form => $_) {
                if (is_string($form) && $form !== '') $out['forms'][$form] = true;
                else $whole = true;
            }
            if ($whole) $out['events'][(int) $event] = true;
        }
        return $out;
    }

    /**
     * Where REDCap's map of what repeats is read from, in order of trust. Each
     * name is a method repeatMapFrom<Name>($pid). REDCap 17 exposes the map
     * on the \Project object only; some builds also offer the static
     * \REDCap::getRepeatingFormsEvents. Add a source here and a method below.
     */
    const REPEAT_MAP_SOURCES = ['Project', 'Static'];

    /**
     * REDCap's map of what repeats in project $pid: [event_id => node], a node
     * being [form => custom label] for the forms that repeat on their own, or
     * "WHOLE", a node keyed '' or a bare list for an event that repeats as a
     * whole. false when a source answered null or false (each caller keeps
     * its own reading of that); null when no source could be read. The first
     * source that is offered and answers with an array, null or false
     * decides; one that is not offered, throws or answers anything else hands
     * over to the next.
     */
    private function repeatingMap($pid)
    {
        foreach (self::REPEAT_MAP_SOURCES as $name) {
            try {
                $got = $this->{'repeatMapFrom' . $name}((int) $pid);
            } catch (\Throwable $e) {
                continue;
            }
            if (!is_array($got) || !$got[0]) continue;
            if (is_array($got[1])) return $got[1];
            if ($got[1] === null || $got[1] === false) return false;
        }
        return null;
    }

    /** [offered, answer] from \Project::getRepeatingFormsEvents() of project $pid. */
    private function repeatMapFromProject($pid)
    {
        $p = $this->projectObject($pid);
        if (!$p || !is_callable([$p, 'getRepeatingFormsEvents'])) return [false, null];
        return [true, $p->getRepeatingFormsEvents()];
    }

    /** [offered, answer] from the static \REDCap::getRepeatingFormsEvents($pid). */
    private function repeatMapFromStatic($pid)
    {
        if (!is_callable(['\REDCap', 'getRepeatingFormsEvents'])) return [false, null];
        return [true, \REDCap::getRepeatingFormsEvents($pid)];
    }

    /** The forms of each event of project $pid (event_id => form => true), or null when they cannot be read. */
    private function eventForms($pid)
    {
        $p = $this->projectObject($pid);
        if (!$p || !isset($p->eventsForms) || !is_array($p->eventsForms)) return null;
        $out = [];
        foreach ($p->eventsForms as $e => $forms) {
            if (!is_array($forms)) continue;
            foreach ($forms as $f) if (is_string($f) && $f !== '') $out[(int) $e][$f] = true;
        }
        return $out;
    }

    /** Whether project $pid is longitudinal, or null when that cannot be read. */
    private function projectLongitudinal($pid)
    {
        $p = $this->projectObject($pid);
        if ($p && isset($p->longitudinal)) return (bool) $p->longitudinal;
        return null;
    }

    /**
     * Why two fields compared by value cannot be (one holds numbers with a
     * decimal point, the other with a decimal comma), or null. $where names
     * the project of $a when it is another one.
     */
    private static function markMismatch($a, $markA, $b, $markB, $where)
    {
        if ($markA === null || $markB === null || $markA === $markB) return null;
        return '"' . $a . '"' . $where . ' holds ' . self::numberMarkWords($markA) . ' and "' . $b . '" holds '
            . self::numberMarkWords($markB) . ' — numbers are compared by value, so both must use the same decimal mark.';
    }

    /** Field types whose saved value is one comparable value. */
    const EXISTS_SCALAR_TYPES = ['text', 'notes', 'dropdown', 'radio', 'yesno', 'truefalse', 'sql', 'slider', 'calc'];

    /**
     * The @UVEXISTS "dictionary" hook for a rule that searches another project,
     * in this order: the server switch, the alias, the other project's
     * agreement (one message for every reason, CROSS_UNAVAILABLE), and only
     * then that project's dictionary: its searched fields exist and hold one
     * value, each compared pair holds the same kind of date, "event" is one of
     * its events, "surveys" is allowed there, and under the "answer" agreement
     * no searched field is an Identifier there. The "where" fields are
     * searched fields here: the agreement must list them, and "answer" refuses
     * an Identifier among them. "where" must work against that project's
     * entries (existsWhereProblem, one refusal that names nothing there). The
     * resolved project id is kept on the rule as existsPid.
     */
    private function annotateExistsRemote(array $frag, $name, $types, $pid)
    {
        // A REFUSAL RESTING ON A READ THAT FAILED IS NOTED (review R5-4). It
        // stays a refusal - the lookup cannot be checked - but it becomes a
        // configuration error the project does not really have, and the scan
        // fingerprint carries it.
        $b = null;
        $refuse = function ($why) use ($pid, &$b) {
            if ($this->crossUnread($b === null ? 0 : $b)) {
                $this->noteConfigUnread($pid, 'another project\'s settings');
            }
            return ['error' => $why, '_tag' => AnnotationRules::TAG_EXISTS];
        };
        if (!$this->crossProjectOn()) {
            return $refuse('looking in another project ("project") is turned off on this REDCap server — an '
                . 'administrator can turn it on in the module\'s Control Center settings.');
        }
        $b = $this->existsProjectPid($pid, $frag['existsProject']);
        if ($b === null) {
            return $refuse('"project":"' . $frag['existsProject'] . '" is not an alias set up in this project — add it '
                . 'under "@UVEXISTS project aliases" in the module\'s project settings, or use the project id.');
        }
        if ((int) $b === (int) $pid) return $refuse('"project" names this project — leave "project" out to look in this project.');
        $frag['existsPid'] = $b;
        $c = $this->crossGate($pid, $frag);
        if ($c === null) return $refuse(sprintf(self::CROSS_UNAVAILABLE, $b));
        $ddB = $this->dataDictionary($b);
        $ddA = $this->dataDictionary($pid);
        if (!is_array($ddB) || !is_array($ddA) || !is_array($types)) {
            return $refuse('the data dictionary of project ' . $b . ' or of this project could not be read, so the lookup cannot be checked.');
        }
        $remote = function ($f, $role) use ($ddB, $b) {
            if (!isset($ddB[$f])) return $role . ' "' . $f . '" is not a field of project ' . $b . ' — check the spelling.';
            $t = isset($ddB[$f]['field_type']) ? (string) $ddB[$f]['field_type'] : '';
            if (!in_array($t, self::EXISTS_SCALAR_TYPES, true)) {
                return $role . ' "' . $f . '" of project ' . $b . ' is a ' . $t . ' field — the lookup needs one value per field.';
            }
            return null;
        };
        $kindB = function ($f) use ($ddB) { return self::storedKindOf(isset($ddB[$f]) ? self::validationOf($ddB[$f]) : ''); };
        $kindA = function ($f) use ($ddA) { return self::storedKindOf(isset($ddA[$f]) ? self::validationOf($ddA[$f]) : ''); };
        $pairs = [];
        $in = isset($frag['existsIn']) ? $frag['existsIn'] : '';
        if ($in !== 'record') {
            $why = $remote($in, '"in" field');
            if ($why !== null) return $refuse($why);
            $pairs[] = [$in, $name];
        }
        foreach ((isset($frag['existsMatch']) && is_array($frag['existsMatch'])) ? $frag['existsMatch'] : [] as $t => $l) {
            $why = $remote((string) $t, '"match" target');
            if ($why !== null) return $refuse($why);
            if (!isset($types[$l])) return $refuse('"match" field "' . $l . '" is not a field in this project — check the spelling.');
            if (!in_array($types[$l], self::EXISTS_SCALAR_TYPES, true)) {
                return $refuse('"match" field "' . $l . '" is a ' . $types[$l] . ' field — the lookup needs one value per field.');
            }
            if ($l === $name) return $refuse('"match" uses this field itself for "' . $t . '" — it is already the value looked up.');
            $pairs[] = [(string) $t, $l];
        }
        foreach ($pairs as list($there, $here)) {
            if ($kindB($there) !== $kindA($here)) {
                return $refuse('"' . $there . '" of project ' . $b . ' holds ' . $kindB($there) . ' and "' . $here . '" holds '
                    . $kindA($here) . ' — values are compared as REDCap stores them, so both must be the same kind.');
            }
            $why = self::markMismatch($there, self::numberMarkOf(isset($ddB[$there]) ? $ddB[$there] : null),
                $here, self::numberMarkOf(isset($ddA[$here]) ? $ddA[$here] : null), ' of project ' . $b);
            if ($why !== null) return $refuse($why);
        }
        // The agreement lists fields, not events: whether a name is an event
        // there gets the same one answer as every other refusal, so a designer
        // here cannot use the setup error to list that project's events.
        if (isset($frag['existsEvent']) && $this->eventIdIn($b, $frag['existsEvent']) === null) {
            return $refuse(sprintf(self::CROSS_UNAVAILABLE, $b));
        }
        if (!empty($frag['existsSurveys']) && empty($c['surveys'])) {
            return $refuse('project ' . $b . ' does not answer survey respondents of this project — drop "surveys", or ask '
                . 'that project to allow survey answers for this project.');
        }
        if ($c['mode'] === 'answer') {
            $hit = $this->crossIdentifier($b, $frag);
            if ($hit !== null) {
                return $refuse('field "' . $hit . '" of project ' . $b . ' is an Identifier there. That project answers any '
                    . 'signed-in user of this project, so its identifying fields cannot be searched; it can answer only '
                    . 'users with rights there instead ("Who gets an answer").');
            }
        }
        $why = $this->existsMatchProblem($frag, $name, $ddB, $ddA, $b, ' of project ' . $b);
        if ($why !== null) return $refuse($why);
        // crossGate already required every "where" field to be on the
        // agreement's list of fields it may search.
        if (isset($frag['existsWhere'])) {
            $why = $this->existsWhereProblem($frag, $name, $ddB, $ddA, $b, ' of project ' . $b);
            if ($why !== null) return $refuse($why);
        }
        // crossGate already required every copied field to be on the agreement's
        // "return" list, which the "answer" mode never has.
        if (isset($frag['existsReturn'])) {
            $why = $this->existsReturnProblem($frag, $name, $ddB, $ddA, $b, $pid, ' of project ' . $b, $this->projectIdentifierFields($b));
            if ($why !== null) return $refuse($why);
        }
        return $frag;
    }

    /**
     * @UVCHOICES "field" hook: matrix rows render different markup than
     * standalone choice fields, so the client cannot hide their options
     * reliably. Refuse instead of half-working.
     */
    private function annotateChoicesField(array $frag, $name, array $meta, $pid)
    {
        $grid = isset($meta['matrix_group_name']) ? trim((string) $meta['matrix_group_name']) : '';
        if ($grid === '') return $frag;
        return ['error' => AnnotationRules::TAG_CHOICES . ' does not support matrix fields '
            . '(this field is in matrix "' . $grid . '") — move the field out of the matrix to filter its choices.',
            '_tag' => AnnotationRules::TAG_CHOICES];
    }

    /**
     * @UVCHOICES "dictionary" hook: codes must exist in the field's OWN choice
     * list, and the full code list travels on the rule (choicesAll) so the
     * client can compute a "show" whitelist's complement without enumerating
     * the DOM (checkbox inputs are only findable by exact name, code included).
     * choicesAll is part of groupMulti's canonical key, so two fields with
     * identical tags but different choice lists never share a rule.
     */
    private function annotateChoicesDictionary(array $frag, $name, $types, $choices, $pid = null)
    {
        $field = $this->choiceField($name, is_array($choices) && isset($choices[$name]) ? $choices[$name] : [], $pid);
        $all = $field['all'];
        $tag = AnnotationRules::TAG_CHOICES;
        if (!$all) {
            return ['error' => 'this field has no parseable choice list — ' . $tag . ' has nothing to filter.', '_tag' => $tag];
        }
        $hide = isset($frag['choicesHide']);
        $key = $hide ? 'choicesHide' : 'choicesShow';
        $authored = isset($frag[$key]) ? $frag[$key] : [];
        // A code written as a number with a decimal point: JSON reads 1.10 as
        // 1.1. It is the field's code of that size, however that is written,
        // and with two of them (1.1 and 1.10) nobody can tell which was meant
        // (CHOICES-9).
        foreach (isset($frag['choicesNumbers']) ? $frag['choicesNumbers'] : [] as $n) {
            $same = array_values(array_filter($all, function ($c) use ($n) { return is_numeric($c) && (float) $c === (float) $n; }));
            if (count($same) > 1) {
                return ['error' => '"' . ($hide ? 'hide' : 'show') . '" holds the number ' . $n . ' without quotes, and this field has the codes '
                    . self::choiceCodeList($same) . ', which are the same number — write the code in quotes, such as "' . $same[0] . '".', '_tag' => $tag];
            }
            if ($same) $authored = array_values(array_unique(array_map(function ($c) use ($n, $same) { return $c === $n ? $same[0] : $c; }, $authored)));
        }
        unset($frag['choicesNumbers']);
        if (isset($frag[$key])) $frag[$key] = $authored;
        $missing = [];
        foreach ($authored as $c) if (!isset($field['set'][$c])) $missing[] = $c;
        if ($missing) {
            return ['error' => 'choice code(s) '
                . self::choiceCodeList(array_map('json_encode', $missing))
                . ' do not exist on this field — its codes are: ' . self::choiceCodeList($all) . '.', '_tag' => $tag];
        }
        // A "hide" of every code leaves nothing to pick, and with @UVREQUIRED
        // a save that can never pass (CHO-14).
        $list = array_fill_keys($authored, true);
        if ($hide && count($list) === count($field['set'])) {
            return ['error' => '"hide" lists every choice of this field (' . self::choiceCodeList($all) . '), so it could never be '
                . 'answered — to take the question away, hide the field with branching logic.', '_tag' => $tag];
        }
        // The same dead end reached with REDCap's own @HIDECHOICE or
        // @SHOWCHOICE on the field: the codes it takes away are never offered,
        // so a rule that hides all the others, or shows only those, leaves
        // nothing to pick (CHO-10 of the 2026-11-13 review, CHOICES-14).
        if ($field['static']) {
            $left = false;
            foreach ($hide ? $all : $authored as $c) {
                if (!isset($field['static'][$c]) && !($hide && isset($list[$c]))) { $left = true; break; }
            }
            if (!$left) {
                $by = implode(' and ', $field['staticBy']);
                $many = count($field['staticBy']) > 1;
                $gone = [];
                foreach ($all as $c) if (isset($field['static'][$c])) $gone[] = $c;
                return ['error' => ($hide
                        ? '"hide" lists every choice of this field that ' . $by . ($many ? ' leave (' : ' leaves (')
                        : '"show" lists only choices that ' . $by . ($many ? ' take away (' : ' takes away ('))
                    . $by . ($many ? ' hide ' : ' hides ') . self::choiceCodeList($gone)
                    . '), so it could never be answered — to take the question away, hide the field with branching logic.', '_tag' => $tag];
            }
        }
        // One list for all tags of the field: a copy per tag took about
        // 27 MB for each field with 5,000 choices and 200 tags, on every page
        // and every save of the project (CHOICES-1).
        $frag['choicesAll'] = $all;
        return $frag;
    }

    /** @var array|null what choiceField() worked out for the field whose tags are being checked */
    private $choiceFieldMemo = null;

    /**
     * What the tags of one @UVCHOICES field are checked against, worked out
     * once for all of them: the codes ('all'), the same as code => true
     * ('set'), the codes REDCap's own tags take away ('static', by the tags
     * named in 'staticBy'). Only the last field is kept, since the tags of a
     * field are checked one after another.
     */
    private function choiceField($name, array $raw, $pid)
    {
        $dd = $pid ? $this->dataDictionary($pid) : null;
        $ann = (is_array($dd) && isset($dd[$name]['field_annotation'])) ? (string) $dd[$name]['field_annotation'] : '';
        $m = $this->choiceFieldMemo;
        if ($m !== null && $m['name'] === $name && $m['ann'] === $ann && $m['raw'] === $raw) return $m;
        $all = array_map('strval', $raw);
        $set = array_fill_keys($all, true);
        $static = [];
        $by = [];
        $hidden = array_fill_keys(self::staticChoiceCodes('@HIDECHOICE', $ann), true);
        if ($hidden) { $static = $hidden; $by[] = '@HIDECHOICE'; }
        $shown = array_fill_keys(self::staticChoiceCodes('@SHOWCHOICE', $ann), true);
        // A @SHOWCHOICE that names none of the codes says nothing about them.
        if (array_intersect_key($set, $shown)) { $static += array_diff_key($set, $shown); $by[] = '@SHOWCHOICE'; }
        return $this->choiceFieldMemo = ['name' => $name, 'ann' => $ann, 'raw' => $raw, 'all' => $all, 'set' => $set,
                                         'static' => $static, 'staticBy' => $by];
    }

    /**
     * Choice codes for a set-up message: the first $max, then how many more.
     * A field may have thousands of codes, and the message travels in the
     * page's configuration on every form that carries the field (CHO-7 of
     * the 2026-11-13 review).
     */
    private static function choiceCodeList(array $codes, $max = 20)
    {
        $codes = array_values($codes);
        $n = count($codes);
        if ($n <= $max) return implode(', ', $codes);
        return implode(', ', array_slice($codes, 0, $max)) . ' and ' . ($n - $max) . ' more';
    }

    /**
     * The choice codes one of REDCap's own tags names for a field
     * (@HIDECHOICE, @SHOWCHOICE), as strings; [] when the annotation does not
     * carry the tag. REDCap reads the value in quotes after the tag, a
     * comma-separated list of codes.
     */
    private static function staticChoiceCodes($tag, $ann)
    {
        if ($ann === '' || stripos($ann, $tag) === false) return [];
        if (!preg_match('/' . $tag . '\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s@]+))/i', $ann, $m)) return [];
        $raw = '';
        for ($g = 1; $g <= 3; $g++) {
            if (isset($m[$g]) && $m[$g] !== '') $raw = $m[$g];
        }
        $out = [];
        foreach (explode(',', $raw) as $c) {
            $c = trim($c);
            if ($c !== '') $out[] = $c;
        }
        return $out;
    }

    /**
     * @UVWINDOW "field" hook: the field must hold a date, which in REDCap is a
     * Text field with date, datetime or datetime-with-seconds validation. Its
     * type and display format travel on the rule: the browser reads the value
     * as typed, the server reads it as saved (always Y-M-D), and the message
     * shows the bounds the way the field shows dates. Both keys are part of
     * groupMulti's canonical key, so fields with different formats never share
     * a rule.
     */
    private function annotateWindowField(array $frag, $name, array $meta, $pid)
    {
        $validation = self::validationOf($meta);
        $tv = TemporalValue::fromValidation($validation);
        if ($tv === null) {
            return ['error' => AnnotationRules::TAG_WINDOW . ' needs a date field — give this Text field date, datetime '
                . 'or datetime-with-seconds validation' . ($validation !== '' ? ' (it has "' . $validation . '")' : '') . '.',
                '_tag' => AnnotationRules::TAG_WINDOW];
        }
        $unit = isset($frag['windowUnit']) ? $frag['windowUnit'] : null;
        if ($tv['type'] === 'date' && ($unit === 'minutes' || $unit === 'hours')) {
            return ['error' => '"unit" "' . $unit . '" needs a datetime field — this field holds dates without a time, '
                . 'so use days, weeks, months or years.', '_tag' => AnnotationRules::TAG_WINDOW];
        }
        // A "from" of today, now or a written date: of the field's kind, except
        // for a period, which reads only the anchor's day.
        $anchor = isset($frag['windowAnchor']) ? $frag['windowAnchor'] : null;
        $clockAnchor = $anchor === 'today' || $anchor === 'now';
        $hasPeriod = isset($frag['windowPeriod']);
        if ($anchor === 'now' && $tv['type'] === 'date') {
            return ['error' => '"from": "now" is a date and time — this field holds dates without a time, so count from "today".',
                '_tag' => AnnotationRules::TAG_WINDOW];
        }
        if ($anchor === 'today' && $tv['type'] !== 'date' && !$hasPeriod) {
            return ['error' => '"from": "today" is a date — this field holds dates with a time, so count from "now".',
                '_tag' => AnnotationRules::TAG_WINDOW];
        }
        if ($anchor !== null && !$clockAnchor && !$hasPeriod) {
            $at = TemporalLogic::anchorType($anchor);
            if ($at !== null && TemporalValue::family($at) !== TemporalValue::family($tv['type'])) {
                return ['error' => '"from" "' . $anchor . '" is ' . ($at === 'date' ? 'a date without a time' : 'a date with a time')
                    . ' and this field holds ' . ($tv['type'] === 'date' ? 'dates without a time' : 'dates with a time')
                    . ' — write the "from" date the way this field holds dates.', '_tag' => AnnotationRules::TAG_WINDOW];
            }
        }
        // A week starts on the rule's "weekStart", else the project's setting.
        if ($hasPeriod && $frag['windowPeriod'] === 'week' && !isset($frag['windowWeekStart'])) {
            $frag['windowWeekStart'] = $this->weekStart($pid);
        }
        // The parts judged against the project's clock (notFuture, notPast, a
        // "from" of today or now) need the field's value in the clock's zone. A
        // default filled in by @NOW-UTC / @TODAY-UTC (UTC) or @NOW-SERVER /
        // @TODAY-SERVER (the server's zone) is in another zone: where that zone
        // runs ahead, the value reads as in the future; behind, as in the past.
        $clockParts = !empty($frag['windowNotFuture']) || !empty($frag['windowNotPast']) || $clockAnchor;
        if ($clockParts && isset($meta['field_annotation']) && is_string($meta['field_annotation'])
                && preg_match('/@(NOW|TODAY)-(UTC|SERVER)(?![A-Za-z0-9_-])/', $meta['field_annotation'], $tm)) {
            $serverZone = new \DateTimeZone(date_default_timezone_get());
            $fillZone = $tm[2] === 'UTC' ? new \DateTimeZone('UTC') : $serverZone;
            $compZone = $this->clockZone($pid);
            if ($compZone === null) $compZone = $serverZone;
            $ahead = self::zoneAhead($fillZone, $compZone, time());
            $behind = self::zoneAhead($compZone, $fillZone, time());
            $filled = ' cannot be judged on a field filled by @' . $tm[1] . '-' . $tm[2] . ': that value is '
                . $fillZone->getName() . ' time, which ';
            $why = [];
            if (!empty($frag['windowNotFuture']) && $ahead) {
                $why[] = '"notFuture"' . $filled . 'runs ahead of the time this rule compares with (' . $compZone->getName()
                    . '), so it would read as in the future.';
            }
            if (!empty($frag['windowNotPast']) && $behind) {
                $why[] = '"notPast"' . $filled . 'runs behind the time this rule compares with (' . $compZone->getName()
                    . '), so it would read as in the past.';
            }
            if ($clockAnchor && ($ahead || $behind)) {
                $why[] = '"from": "' . $anchor . '"' . $filled . 'is not the time this rule compares with (' . $compZone->getName() . ').';
            }
            if ($why) {
                $text = implode(' ', $why) . ' Set the project setting Time zone for @UVWINDOW "notFuture" to '
                    . $fillZone->getName() . ', or fill the field with @' . $tm[1]
                    . ' if the computers entering data are set to ' . $compZone->getName() . ' time.';
                // A window or period counted from a field or a written date stays:
                // only the parts judged against the clock are dropped, with a note.
                if (!isset($frag['windowFrom']) && ($anchor === null || $clockAnchor)) {
                    return ['error' => $text, '_tag' => AnnotationRules::TAG_WINDOW];
                }
                unset($frag['windowNotFuture'], $frag['windowNotPast']);
                $frag['windowNotFutureOff'] = [$text];
            }
        }
        $frag['dateType'] = $tv['type'];
        $frag['dateFormat'] = $tv['format'];
        return $frag;
    }

    /**
     * Whether $zone's clock is ahead of $than's at $from, or after any change
     * of either zone within the next year.
     */
    private static function zoneAhead(\DateTimeZone $zone, \DateTimeZone $than, $from)
    {
        $points = [(int) $from];
        foreach ([$zone, $than] as $z) {
            $changes = $z->getTransitions((int) $from, (int) $from + 366 * 86400);
            if (is_array($changes)) {
                foreach ($changes as $c) if ($c['ts'] > $from) $points[] = (int) $c['ts'];
            }
        }
        foreach ($points as $ts) {
            $at = new \DateTimeImmutable('@' . $ts);
            if ($zone->getOffset($at) > $than->getOffset($at)) return true;
        }
        return false;
    }

    /**
     * @UVRANGE "field" hook: a Text field must take numbers (validation none,
     * integer or number in any of its forms — modes.json
     * eligibility.textValidations); a calc and a slider always do. A
     * *_comma_decimal field is marked so both runtimes read 17,5 as 17.5, and
     * a calc is marked so the browser never blocks a value nobody typed. The
     * two ranges travel as display texts too ("12 to 17.5 g/dL"), written with
     * the field's own decimal mark, for the message and the scan report.
     */
    private function annotateRangeField(array $frag, $name, array $meta, $pid)
    {
        $ftype = isset($meta['field_type']) ? $meta['field_type'] : '';
        if ($ftype === 'text') {
            $validation = self::validationOf($meta);
            $re = ModeRegistry::eligibility('range')['textValidations'] ?? null;
            if (!is_string($re) || !preg_match('~' . $re . '~', $validation)) {
                return ['error' => AnnotationRules::TAG_RANGE . ' needs a number field — give this Text field integer or '
                    . 'number validation, or none (it has "' . $validation . '").', '_tag' => AnnotationRules::TAG_RANGE];
            }
            if (substr($validation, -strlen('_comma_decimal')) === '_comma_decimal') $frag['decimalComma'] = true;
        } elseif ($ftype === 'calc') {
            $frag['rangeComputed'] = true;
        }
        // Bounds a rule returns, or its page table shows, are written with the
        // decimals the measured field takes: none for an integer, N for
        // number_Ndp, one otherwise ("decimals" says otherwise). Resolved
        // here so both runtimes get a number, never a default of their own:
        // for every rule that returns values, and for a page table with a
        // column written with "decimals" (the catalog's "places").
        $columns = isset($frag['rangeShow']['table']['columns']) && is_array($frag['rangeShow']['table']['columns'])
            ? $frag['rangeShow']['table']['columns'] : [];
        $dec = function ($e) { return isset($e['places']) && $e['places'] === 'decimals'; };
        if ((isset($frag['rangeReturn']) || ($columns && GrowthOutputs::problem() === null && GrowthOutputs::anyWhere($columns, $dec, 'column')))
                && !array_key_exists('rangeDecimals', $frag)) {
            $v = $ftype === 'text' ? strtolower(self::validationOf($meta)) : '';
            if (preg_match('/^number_([1-9])dp/', $v, $dp)) $frag['rangeDecimals'] = min((int) $dp[1], GrowthReference::MAX_DECIMALS);
            elseif ($v === 'int' || $v === 'integer') $frag['rangeDecimals'] = 0;
            else $frag['rangeDecimals'] = 1;
        }
        // A percentile is not in the field's unit: one decimal unless
        // "percentileDecimals" says otherwise, set only when a value written
        // with it is returned or shown (the catalog's "places").
        $pct = function ($e) { return isset($e['places']) && $e['places'] === 'percentileDecimals'; };
        if (!array_key_exists('rangePercentileDecimals', $frag) && GrowthOutputs::problem() === null
                && ((isset($frag['rangeReturn']) && is_array($frag['rangeReturn']) && GrowthOutputs::anyWhere(array_keys($frag['rangeReturn']), $pct))
                    || GrowthOutputs::anyWhere($columns, $pct, 'column'))) {
            $frag['rangePercentileDecimals'] = GrowthReference::DEFAULT_PERCENTILE_DECIMALS;
        }
        $unit = isset($frag['rangeUnit']) ? $frag['rangeUnit'] : '';
        $comma = !empty($frag['decimalComma']);
        // With a growth reference the limits are z-scores: plain numbers,
        // whatever the field's decimal mark.
        $growth = isset($frag['rangeReference']);
        foreach (['Soft', 'Hard'] as $t) {
            $text = self::rangeText($frag['range' . $t . 'Lo'] ?? null, $frag['range' . $t . 'Hi'] ?? null,
                $growth ? '' : $unit, $growth ? false : $comma);
            if ($text !== null) $frag['range' . $t . 'Text'] = ($growth ? 'z-score ' : '') . $text;
        }
        return $frag;
    }

    /**
     * @UVRANGE "dictionary" hook, for a rule with a growth "reference": the
     * reference must be one this server has, with a table that reads; its
     * axis decides between "age" and "by"; and every input must be a field of
     * the right kind. "sex" is a field holding one code (and when it lists
     * its choices, "male" and "female" must be among them); "dob" and "at"
     * are date fields; "days", "months" and "by" are number fields. No input
     * may be the measured field itself. The date types and formats, and
     * whether the number inputs use a decimal comma, travel on the rule.
     */
    private function annotateRangeDictionary(array $frag, $name, $types, $choices, $pid = null)
    {
        if (!isset($frag['rangeReference'])) return $frag;
        $refuse = function ($why) { return ['error' => $why, '_tag' => AnnotationRules::TAG_RANGE]; };
        $id = $frag['rangeReference'];
        $dir = $this->referenceDir($pid);
        $catalog = GrowthReference::catalog($dir);
        $entry = GrowthReference::entry($id, $dir);
        $gone = GrowthReference::unavailableWhy($id, $dir);
        // A REFUSAL RESTING ON A FOLDER THAT COULD NOT BE READ IS NOTED
        // (W10BF-4, review R5-4). It stays a refusal - the rule cannot be
        // checked - but the project has no such configuration error, and a
        // scan run on with the rule as one reports a problem the next read
        // may not have. durableScanContext() hands it back as `unread`.
        if ($entry === null && $catalog['unread'] !== null) $this->noteConfigUnread($pid, self::REFERENCES_UNREAD);
        if ($entry === null && $gone !== null) {
            // meant to be there: the extra folder cannot be read, or its entry for this id is broken
            return $refuse('"reference" "' . $id . '" cannot be used: ' . $gone);
        }
        if ($entry === null) {
            $known = array_keys($catalog['references']);
            sort($known);
            return $refuse('"reference" "' . $id . '" is not a growth reference this server has — '
                . ($known ? 'it has ' . implode(', ', $known) . '.' : 'it has none.')
                . ($catalog['problems'] ? ' Problems reading the references: ' . implode(' ', $catalog['problems']) : ''));
        }
        $lim = function ($k) use ($frag) { return isset($frag[$k]) && is_string($frag[$k]) ? $frag[$k] : null; };
        try {
            $table = GrowthReference::table($entry);
            $out = GrowthReference::limitProblem($entry, $table, [
                'soft' => [$lim('rangeSoftLo'), $lim('rangeSoftHi')],
                'hard' => [$lim('rangeHardLo'), $lim('rangeHardHi')],
            ]);
        } catch (\Throwable $e) {
            // A table file that would not open, as the folder above (W10BF-4).
            if ($e->getCode() === GrowthReference::E_UNREAD) $this->noteConfigUnread($pid, self::REFERENCES_UNREAD);
            return $refuse('"reference" "' . $id . '" cannot be used: ' . $e->getMessage());
        }
        if ($out !== null) return $refuse('"reference" "' . $id . '": ' . $out);
        // A chart's or a table's "span" outside the reference, or a table of
        // reference values past its row cap over the span, leaves that part
        // off the page with the reason for staff (attachGrowthCurves keeps
        // it). The reference can change under the rule, and what the page
        // shows never decides what is checked, so the rule stands.
        if (isset($frag['rangeShow']) && is_array($frag['rangeShow'])) {
            $whys = GrowthCurve::showProblems($frag['rangeShow'], $entry);
            if ($whys) $frag['growthChartWhy'] = $whys;
        }
        // "plausible" is in the reference's unit, after "measureScale"
        $pt = self::rangeText($lim('rangePlausibleLo'), $lim('rangePlausibleHi'), (string) $entry['unit'], false);
        if ($pt !== null) $frag['rangePlausibleText'] = $pt;
        $byAge = $entry['axis'] === 'age';
        if ($byAge && isset($frag['rangeBy'])) {
            return $refuse('"' . $id . '" is read by age — give "age" instead of "by".');
        }
        if (!$byAge && !isset($frag['rangeBy'])) {
            return $refuse('"' . $id . '" is read by ' . $entry['axis'] . ' — give "by", the field holding the '
                . $entry['axis'] . ' in cm, instead of "age".');
        }
        // The index says which references WHO corrects for how the child was
        // measured ("position", GrowthReference::positionProblem).
        if (isset($frag['rangeMeasured']) && !isset($entry['position'])) {
            return $refuse('"' . $id . '" has no correction for how the child was measured, so "measured" does not apply. '
                . 'Where a value needs one, such as a BMI, correct the length or height in the calc that works the value out.');
        }
        $dd = $this->dataDictionary($pid);
        $opts = $this->temporalOptions($pid);
        $comma = false;
        $inputFields = [];
        // an input that holds one code of a few, and the rule's name for each
        $coded = ['rangeSex' => ['what' => '"sex"', 'codes' => ['rangeMale' => '"male"', 'rangeFemale' => '"female"']],
                  'rangeMeasured' => ['what' => '"measured"', 'codes' => ['rangeLying' => '"measured" "lying"', 'rangeStanding' => '"measured" "standing"']]];
        foreach (['rangeSex' => '"sex"', 'rangeAgeDob' => '"age" "dob"', 'rangeAgeAt' => '"age" "at"',
                  'rangeAgeDays' => '"age" "days"', 'rangeAgeMonths' => '"age" "months"', 'rangeBy' => '"by"',
                  'rangeMeasured' => '"measured" "field"'] as $k => $label) {
            if (!isset($frag[$k])) continue;
            $op = ModeRegistry::operandRef($frag[$k], $opts);
            if ($op === null) return $frag;   // refused already by AnnotationRules::checkRange
            $f = (string) $op[1];
            if (!$dd || !isset($dd[$f])) return $refuse($label . ' names "[' . $f . ']", which is not a field in this project.');
            if ($f === $name) return $refuse($label . ' names the measured field itself.');
            $meta = $dd[$f];
            $ftype = isset($meta['field_type']) ? $meta['field_type'] : '';
            if (isset($coded[$k])) {
                $what = $coded[$k]['what'];
                if (!in_array($ftype, ['radio', 'dropdown', 'yesno', 'truefalse', 'text', 'calc', 'sql'], true)) {
                    return $refuse($what . ' field "' . $f . '" is a ' . $ftype . ' field — it must hold one code (a radio, '
                        . 'a dropdown or a Text field).');
                }
                $codes = in_array($ftype, ['yesno', 'truefalse'], true) ? ['1', '0']
                    : (isset($choices[$f]) && in_array($ftype, ['radio', 'dropdown'], true) ? $choices[$f] : null);
                if ($codes !== null) {
                    // matched as the rule matches a value: letter case ignored
                    // unless caseSensitive (GrowthReference::sexOf, positionOf)
                    $fold = empty($frag['caseSensitive']);
                    $key = function ($v) use ($fold) { $v = (string) $v; return $fold ? Logic::foldAscii($v) : $v; };
                    foreach ($coded[$k]['codes'] as $ck => $word) {
                        $want = $key($frag[$ck]);
                        $hits = array_values(array_filter(array_map('strval', $codes), function ($c) use ($key, $want) { return $key($c) === $want; }));
                        if ($hits === []) {
                            return $refuse($word . ' is "' . $frag[$ck] . '", which is not a choice of ' . $what . ' field "'
                                . $f . '" (its codes are ' . implode(', ', $codes) . ').');
                        }
                        if (count($hits) > 1) {
                            return $refuse($word . ' is "' . $frag[$ck] . '", which matches the codes ' . implode(' and ', $hits)
                                . ' of ' . $what . ' field "' . $f . '" when letter case is ignored. Add "caseSensitive": true to tell them apart.');
                        }
                    }
                }
            } elseif ($k === 'rangeAgeDob' || $k === 'rangeAgeAt') {
                $tv = $ftype === 'text' ? TemporalValue::fromValidation(self::validationOf($meta)) : null;
                if ($tv === null) {
                    return $refuse($label . ' field "' . $f . '" is not a date field — it needs date, datetime or '
                        . 'datetime-with-seconds validation.');
                }
                $w = $k === 'rangeAgeDob' ? 'Dob' : 'At';
                $frag['range' . $w . 'Type'] = $tv['type'];
                $frag['range' . $w . 'Format'] = $tv['format'];
            } else {
                $validation = $ftype === 'text' ? self::validationOf($meta) : '';
                $re = ModeRegistry::eligibility('range')['textValidations'] ?? null;
                // The measured field may be a Text field without validation (its
                // own value is judged, "not a number" included); an input may not:
                // a typo there would only switch the check off, with no finding.
                if (!($ftype === 'calc' || ($ftype === 'text' && $validation !== '' && is_string($re) && preg_match('~' . $re . '~', $validation)))) {
                    return $refuse($label . ' field "' . $f . '" is not a number field — it needs integer or number '
                        . 'validation, or to be a calc.');
                }
                if (substr($validation, -strlen('_comma_decimal')) === '_comma_decimal') $comma = true;
                // Whole months on a table read by day: an infant of 1 month and
                // 29 days is judged as 1 month old, and an underweight one
                // passes (a z-score off by up to 2 in the first months).
                if ($k === 'rangeAgeMonths' && $entry['axisUnit'] === 'days' && in_array($validation, ['int', 'integer'], true)) {
                    return $refuse('"age" "months" field "' . $f . '" holds whole months, but "' . $id . '" is read by day, '
                        . 'so an infant of 1 month and 29 days would be judged as 1 month old. Give "dob" and "at", an age '
                        . 'in days, or a number field or calc that keeps the part month (datediff with "M", not rounded).');
                }
            }
            $inputFields[$f] = true;
        }
        if ($comma) $frag['rangeAxisComma'] = true;
        if (isset($frag['rangeReturn']) && is_array($frag['rangeReturn'])) {
            $marks = [];
            $why = $this->returnTargetsProblem($frag, $name, is_array($dd) ? $dd : [], $inputFields, $marks);
            if ($why !== null) return $refuse($why);
            // A growth rule fills its fields on a survey page too.
            foreach ($frag['rangeReturn'] as $k => $t) {
                $why = self::returnTargetTypable((string) $t, '"return" "' . $k . '" field "' . $t . '"', is_array($dd) ? $dd : [], true);
                if ($why !== null) return $refuse($why);
            }
            $frag['rangeReturnComma'] = $marks;
        }
        return $frag;
    }

    /**
     * Why the fields a growth rule returns values to cannot take them, or null;
     * $marks gets value name => whether that field writes a decimal comma.
     *
     * A value is written into the page being edited, so each field must be a
     * Text field of the measured field's own form (and so of its event and
     * instance), and not the measured field, an input of the rule or the record
     * ID. What each value is comes from php/growth_outputs.json
     * (GrowthOutputs): a text ("range", "7.8 to 11.9 kg") needs a field without
     * validation; a number needs none or number validation that takes the
     * decimals it is written with (number_Ndp: exactly N): two for z,
     * "decimals" for a bound or a value at a z-score or percentile,
     * "percentileDecimals" for the percentile. A number written with 0
     * decimals may also go into an integer field, when the catalog allows it
     * (not z). A number goes in the field's own decimal mark; a field without
     * validation takes the measured field's.
     */
    private function returnTargetsProblem(array $frag, $name, array $dd, array $inputs, array &$marks)
    {
        $catalog = GrowthOutputs::problem();
        if ($catalog !== null) return '"return" cannot be checked: ' . $catalog . '.';
        $own = !empty($frag['decimalComma']);
        $decimals = isset($frag['rangeDecimals']) ? (int) $frag['rangeDecimals'] : 1;
        $pctDecimals = isset($frag['rangePercentileDecimals']) ? (int) $frag['rangePercentileDecimals']
            : GrowthReference::DEFAULT_PERCENTILE_DECIMALS;
        foreach ($frag['rangeReturn'] as $k => $t) {
            $k = (string) $k;
            $known = GrowthOutputs::parse($k);
            if (isset($known['error'])) return $known['error'];
            $spec = GrowthOutputs::spec($known['of']);
            $label = '"return" "' . $k . '" field "' . $t . '"';
            $why = self::returnTargetBasics($t, '"return" "' . $k . '"', $label, $name, 'the measured field', $dd, $inputs,
                function (array $m) use ($label) {
                    $ftype = isset($m['field_type']) ? $m['field_type'] : '';
                    return $ftype !== 'text' ? $label . ' is a ' . $ftype . ' field — a returned value goes into a Text field.' : null;
                });
            if ($why !== null) return $why;
            $m = $dd[$t];
            $v = strtolower(self::validationOf($m));
            if ($spec['written'] === 'text') {
                if ($v !== '') {
                    return $label . ' has "' . $v . '" validation, which would refuse a text such as "7.8 to 11.9 kg" — remove the validation.';
                }
                $marks[$k] = $own;
                continue;
            }
            if ($v === '') {
                $marks[$k] = $own;
                continue;
            }
            // The decimals the value is written with, and the key that sets them.
            $need = $spec['places'] === 'z' ? 2 : ($spec['places'] === 'percentileDecimals' ? $pctDecimals : $decimals);
            $placesKey = $spec['places'] === 'percentileDecimals' ? 'percentileDecimals' : 'decimals';
            $placesMax = $spec['places'] === 'percentileDecimals' ? GrowthReference::MAX_PERCENTILE_DECIMALS : GrowthReference::MAX_DECIMALS;
            // A value written without decimals ("decimals":0) is a whole number.
            if (($v === 'int' || $v === 'integer') && $spec['integer']) {
                if ($need > 0) {
                    return $label . ' has "' . $v . '" validation and this value is written with ' . $need . ' decimal place'
                        . ($need === 1 ? '' : 's') . ' — set "' . $placesKey . '" to 0, or give it number validation.';
                }
                $marks[$k] = false;
                continue;
            }
            if (!preg_match('/^(?:float|number)(?:_([1-9])dp)?(_comma_decimal)?$/', $v, $mm)) {
                return $label . ' has "' . $v . '" validation, which cannot hold a number written with decimals — give it number '
                    . 'validation, or none.';
            }
            // REDCap's number_Ndp takes exactly N decimal places, and a value
            // is written with exactly $need.
            $room = (isset($mm[1]) && $mm[1] !== '') ? (int) $mm[1] : null;
            if ($room !== null && $need !== $room) {
                return $label . ' takes exactly ' . $room . ' decimal place' . ($room === 1 ? '' : 's') . ' and this value is written with ' . $need
                    . ' — give it number validation without a place count'
                    . ($spec['places'] === 'z' ? ', or number_2dp'
                        : ($room <= $placesMax ? ', or set "' . $placesKey . '" to ' . $room : '')) . '.';
            }
            $marks[$k] = !empty($mm[2]);
        }
        return null;
    }

    /**
     * Why field $t cannot take a value a rule on $name returns, by the checks
     * every mode shares, or null. A value is written into the page being
     * edited, so $t must be a field of this project on $name's form (and so in
     * its event and instance), and not $name itself ($what names it in the
     * message), a field the rule reads ($inputs), or the record ID. $type, when
     * given, says why the field's type cannot hold the value (null when it
     * can); it runs before the form is compared. Last, REDCap must not fill $t
     * itself: @CALCTEXT, @CALCDATE and @SETVALUE write their own value, and
     * the two writers would overwrite each other; nor show a widget that keeps
     * its own text (@RICHTEXT, a BioPortal ontology search). $short names the
     * "return" entry and $label the entry with its field.
     */
    private static function returnTargetBasics($t, $short, $label, $name, $what, array $dd, array $inputs, ?callable $type = null)
    {
        if (!isset($dd[$t])) return $label . ' is not a field in this project.';
        if ($t === $name) return $short . ' is ' . $what . ' itself — write the value to a field of its own.';
        if (isset($inputs[$t])) return $label . ' is read by this rule — write the value to a field of its own.';
        $pk = $dd ? array_keys($dd)[0] : null;
        if ($t === $pk) return $label . ' is the record ID.';
        $m = $dd[$t];
        if ($type !== null) {
            $why = $type($m);
            if ($why !== null) return $why;
        }
        $home = isset($dd[$name]['form_name']) ? (string) $dd[$name]['form_name'] : null;
        $form = isset($m['form_name']) ? (string) $m['form_name'] : null;
        if ($home === null || $form !== $home) {
            return $label . ' is on the form "' . ($form === null ? '?' : $form) . '", not on "' . ($home === null ? '?' : $home)
                . '" with ' . $what . ' — a value is written into the page being edited, so the field must be on that form.';
        }
        $note = isset($m['field_annotation']) ? (string) $m['field_annotation'] : '';
        if (preg_match('/@(CALCTEXT|CALCDATE|SETVALUE|PREFILL)\b/i', $note, $tag)) {
            return $label . ' is filled by REDCap\'s @' . strtoupper($tag[1]) . ', which would overwrite the returned value '
                . '(and the other way round) — remove @' . strtoupper($tag[1]) . ', or write to another field.';
        }
        // Widgets that keep their own copy of the text: the page writes the
        // field under them, the widget goes on showing (and, for the rich
        // text editor, saving) its own.
        if (preg_match('/@RICHTEXT\b/i', $note)) {
            return $label . ' shows a rich text editor (@RICHTEXT), which keeps its own copy of the text and saves it over the '
                . 'returned value — remove @RICHTEXT, or write to another field.';
        }
        $enum = isset($m['select_choices_or_calculations']) ? ltrim((string) $m['select_choices_or_calculations']) : '';
        if (isset($m['field_type']) && $m['field_type'] === 'text' && stripos($enum, 'BIOPORTAL:') === 0) {
            return $label . ' searches an ontology (BioPortal), whose search box keeps its own text — write to a field without one.';
        }
        return null;
    }

    /**
     * @UVDELTA "field" hook. The field must hold numbers, as @UVRANGE's must
     * (modes.json eligibility.textValidations); a *_comma_decimal field is
     * marked so both runtimes read 17,5 as 17.5, and a calc so the browser
     * never blocks a value nobody typed. A "vs" shorthand is written out as
     * the reference it stands for (AnnotationRules::DELTA_SHORTHANDS), and the
     * rule's branch group follows it. A "vs" that names the field itself on
     * this entry is refused: it would compare the value with itself. The
     * limits travel as words (deltaText) and "vs" as a name (deltaVsLabel),
     * for the message and the scan report. $at is the tag's place in the
     * field's parseAllTags list, so the advice can tell the tags before it
     * apart (deltaGroupsTaken), and the answer is worked out once for the
     * tag (deltaRemembered).
     */
    private function annotateDeltaField(array $frag, $name, array $meta, $pid, $at = null)
    {
        return $this->deltaRemembered('field', $name, $at, function () use ($frag, $name, $meta, $pid, $at) {
            return $this->deltaFieldHook($frag, $name, $meta, $pid, $at);
        });
    }

    /** annotateDeltaField's answer, worked out. */
    private function deltaFieldHook(array $frag, $name, array $meta, $pid, $at)
    {
        $tag = AnnotationRules::TAG_DELTA;
        $ftype = isset($meta['field_type']) ? $meta['field_type'] : '';
        if ($ftype === 'text') {
            $validation = self::validationOf($meta);
            $re = ModeRegistry::eligibility('delta')['textValidations'] ?? null;
            if (!is_string($re) || !preg_match('~' . $re . '~', $validation)) {
                return ['error' => $tag . ' needs a number field — give this Text field integer or number validation, '
                    . 'or none (it has "' . $validation . '").', '_tag' => $tag];
            }
            if (substr($validation, -strlen('_comma_decimal')) === '_comma_decimal') $frag['decimalComma'] = true;
            // Nothing else says this field's value must be a number, so the rule does (DLT-2).
            if ($validation === '') $frag['deltaUnvalidated'] = true;
        } elseif ($ftype === 'calc') {
            $frag['deltaComputed'] = true;
        }
        $short = isset($frag['deltaVsName']) && isset(AnnotationRules::DELTA_SHORTHANDS[$frag['deltaVsName']])
            ? $frag['deltaVsName'] : null;
        if ($short !== null) {
            $frag['deltaVs'] = sprintf(AnnotationRules::DELTA_SHORTHANDS[$short], $name);
        } else {
            $op = ModeRegistry::operandRef($frag['deltaVs'], $this->temporalOptions($pid));
            if ($op !== null && $op[0] === 'ref' && $op[1] === $name) {
                $advice = $this->deltaSelfAdvice($op, $name, $meta, $pid, $frag, $at);
                return ['error' => '"vs" names this field itself — compare it with another entry'
                    . ($advice !== null ? $advice['text'] : '') . '.', '_tag' => $tag]
                    + self::deltaAdvisedGroup($advice !== null ? $advice['vs'] : null, $name, $frag);
            }
        }
        $frag['deltaGroup'] = AnnotationRules::deltaGroup($frag['deltaVs'], isset($frag['deltaDirection']) ? $frag['deltaDirection'] : 'both');
        $frag['deltaText'] = self::deltaText($frag, !empty($frag['decimalComma']));
        $labels = ['previous-event' => 'the previous event', 'previous-instance' => 'the previous instance',
                   'first-event' => 'the first event', 'first-instance' => 'the first instance'];
        $frag['deltaVsLabel'] = $short !== null ? $labels[$short] : (string) $frag['deltaVs'];
        return $frag;
    }

    /**
     * What to write instead of a plain "vs" that names the field itself, as
     * ['vs' => the shorthand or reference, 'text' => ", as ..." to append],
     * or null. A shorthand comes first, the first that the field's events
     * accept (deltaShorthandProblem, on a layout it could read), then a
     * written reference (deltaSuggestion), each checked as the dictionary
     * hook will check it, and none that repeats the branch group of another
     * @UVDELTA tag on the field (deltaGroupsTaken, with the tag's place $at);
     * either needs event and instance references on. When there is none
     * because of those groups, 'vs' is null and 'text' says why
     * (deltaHeldNote).
     */
    private function deltaSelfAdvice(array $op, $name, array $meta, $pid, array $frag, $at = null)
    {
        $form = isset($meta['form_name']) ? (string) $meta['form_name'] : '';
        if ($form === '' || $pid === null) return null;
        $shape = $this->temporalShape($pid);
        $needs = empty($this->temporalOptions($pid)['qualified']) ? self::DELTA_NEEDS_REFS : '';
        $direction = isset($frag['deltaDirection']) ? $frag['deltaDirection'] : 'both';
        $taken = $this->deltaGroupsTaken($frag, $name, isset($meta['field_annotation']) ? $meta['field_annotation'] : '', $pid, $at);
        foreach (array_keys(AnnotationRules::DELTA_SHORTHANDS) as $short) {
            $readable = true;
            if (self::deltaShorthandProblem($shape, $short, $form, $name, [], $direction, false, $readable) !== null || !$readable) continue;
            if (self::deltaHeld($taken, AnnotationRules::deltaGroup(sprintf(AnnotationRules::DELTA_SHORTHANDS[$short], $name), $direction))) continue;
            return ['vs' => $short, 'text' => ', as "vs":"' . $short . '"' . $needs];
        }
        $c = self::deltaSuggestion($shape, $op, $name, $form, $form, $name, false, $taken, $direction);
        if ($c !== null) return ['vs' => $c['ref'], 'text' => ', as "vs":"' . $c['ref'] . '"' . ($c['qualified'] ? $needs : '')];
        $note = self::deltaHeldNote($taken);
        return $note !== '' ? ['vs' => null, 'text' => $note] : null;
    }

    /**
     * The key a refused tag ($frag) of field $name carries for
     * deltaHeldGroup: the branch group of $vs, the shorthand or reference
     * its refusal suggests, with the tag's direction; nothing when it
     * suggests none. Error fragments keep only "error" and "_tag" in the
     * rules (AnnotationRules::groupMulti), so the key goes no further.
     */
    private static function deltaAdvisedGroup($vs, $name, array $frag)
    {
        if ($vs === null) return [];
        $ref = isset(AnnotationRules::DELTA_SHORTHANDS[$vs]) ? sprintf(AnnotationRules::DELTA_SHORTHANDS[$vs], $name) : $vs;
        return ['_deltaAdvised' => AnnotationRules::deltaGroup($ref, isset($frag['deltaDirection']) ? $frag['deltaDirection'] : 'both')];
    }

    /**
     * The branch groups (AnnotationRules::deltaGroup) that the field's other
     * @UVDELTA tags will hold where $frag's would meet them. A suggestion in
     * one of them would be refused once written back, or would validate
     * nothing at times: Branching allows one rule without a "when" per
     * group, refuses two whose conditions are the same (Branching::whenKeys:
     * keyword case, spacing, quote style, parentheses, the order of and/or
     * members and of a comparison's sides aside, and letter case unless
     * caseSensitive; reviews R8-4, R9-1), and at run time validates nothing
     * while two conditions of one group are true. So an unconditional
     * $frag, which becomes the else branch, meets only tags without a
     * "when"; a conditional one meets every tag with a "when", unless the
     * two conditions can never be true at once (Branching::whenExclusive,
     * review R10-1).
     *
     * A tag before $frag's own ($at, its place in the field's parseAllTags
     * list) that is refused with a suggestion holds the group of that
     * suggestion, which is what will be written in its place
     * (deltaHeldGroup); every other tag holds its own. A tag that failed to
     * parse holds the group its JSON names, read leniently
     * (deltaTagsAsWritten), since fixing the key it failed on brings it back
     * (review R9-7); one that cannot be read even so (an unknown key, or a
     * "vs", "direction" or "when" the parser would refuse) could hold any,
     * so the answer is every group (DELTA_ANY_GROUP, reviews R10-2, R11-1,
     * R12-2).
     * $frag's own tag is among them; its "vs" is never suggested back.
     *
     * Each hook asks this only once a suggestion is searched for, so an
     * accepted tag never pays for it (review R9-8).
     */
    private function deltaGroupsTaken(array $frag, $name, $annotation, $pid, $at = null)
    {
        $own = Branching::whenKeys($frag);
        $taken = [];
        foreach ($this->deltaTagsAsWritten((string) $annotation, $pid) as $i => $t) {
            if ($t === null) return [self::DELTA_ANY_GROUP => true];
            $keys = $t['keys'];
            if ($own === [] ? $keys !== [] : ($keys === [] || (!array_intersect($own, $keys) && Branching::whenExclusive($frag, $t['frag'])))) continue;
            $f = $t['frag'];
            $group = !$t['failed'] && $at !== null && $i < $at ? $this->deltaHeldGroup($f, $i, $name, $pid) : null;
            if ($group === null) {
                $vs = isset($f['deltaVsName'], AnnotationRules::DELTA_SHORTHANDS[$f['deltaVsName']])
                    ? sprintf(AnnotationRules::DELTA_SHORTHANDS[$f['deltaVsName']], $name) : $f['deltaVs'];
                $group = AnnotationRules::deltaGroup($vs, isset($f['deltaDirection']) ? $f['deltaDirection'] : 'both');
            }
            $taken[$group] = true;
        }
        return $taken;
    }

    /** A key of deltaGroupsTaken's answer: every group is held (review R10-2). */
    const DELTA_ANY_GROUP = '*';
    /** The key deltaHeld adds to $taken once a candidate is passed over for a held group. */
    const DELTA_PASSED = '#';
    /** Said where nothing is suggested because another tag cannot be read (review R10-2). */
    const DELTA_UNREAD = ' (nothing is suggested while another @UVDELTA tag on this field cannot be read; fix that tag first)';
    /**
     * Said where nothing is suggested and an entry was passed over for
     * another tag's group (review R10-1), with the rule deltaGroupsTaken
     * applies in the docs' words (Branching::whenExclusive, reviews R11-2,
     * R12-1): Logic::requiredValues counts only a field written without an
     * event or instance, and keys a checkbox by its box.
     */
    const DELTA_HELD = ' (an entry another @UVDELTA tag on this field compares with in the same direction is not suggested, '
        . 'unless just one of the two tags has a "when", or each "when" tests one field, written without an event or instance '
        . '(each checkbox box counts as its own field), for equality with a value, alone or as part of an "and", '
        . 'and no value equals both as conditions compare values)';

    /** deltaTagsAsWritten's answers, by annotation, for one build of the rules. */
    private $deltaTagsMemo = [];

    /**
     * The @UVDELTA tags of an annotation as written, by their place in its
     * parseAllTags list, read once for each build of the rules (review
     * R10-3): each as ['frag' => its fragment, 'failed' => whether it failed
     * to parse, 'keys' => Branching::whenKeys], where a tag that failed to
     * parse gives the keys its JSON names (AnnotationRules::deltaBranchAsWritten);
     * null for one that cannot be read even so. parseAllTags reads
     * each tag's values in order, so its n-th @UVDELTA entry is the n-th
     * value extractTagsDetailed reads.
     */
    private function deltaTagsAsWritten($annotation, $pid)
    {
        if (isset($this->deltaTagsMemo[$annotation])) return $this->deltaTagsMemo[$annotation];
        $frags = AnnotationRules::parseAllTags($annotation, $this->temporalOptions($pid));
        $reads = AnnotationRules::extractTagsDetailed($annotation, AnnotationRules::TAG_DELTA, ModeRegistry::bareValue('delta'));
        $out = [];
        $n = 0;
        foreach (is_array($frags) ? $frags : [] as $i => $f) {
            if (!is_array($f)) continue;
            $failed = isset($f['error']);
            if ($failed ? (!isset($f['_tag']) || $f['_tag'] !== AnnotationRules::TAG_DELTA) : (!isset($f['type']) || $f['type'] !== 'delta')) continue;
            $read = isset($reads[$n]) ? $reads[$n] : null;
            $n++;
            if ($failed) $f = $read !== null && $read['error'] === null ? AnnotationRules::deltaBranchAsWritten($read['value']) : null;
            if ($f === null) { $out[$i] = null; continue; }
            if (!isset($f['deltaVs']) || !is_string($f['deltaVs'])) continue;
            $out[$i] = ['frag' => $f, 'failed' => $failed, 'keys' => Branching::whenKeys($f)];
        }
        return $this->deltaTagsMemo[$annotation] = $out;
    }

    /**
     * The branch group tag $f (at place $i of field $name's parseAllTags
     * list) will hold: that of the reference its refusal suggests when the
     * field or the dictionary hook refuses it with one (the "_deltaAdvised"
     * key, deltaAdvisedGroup), else its own; null for a tag refused with no
     * suggestion, for which deltaGroupsTaken counts the group as written.
     * The hooks run as getAnnotationRules runs them, without the check of
     * the fields a "when" names (Logic::checkRefs): the "vs" holds its group
     * once that is fixed. Each refused tag asks this of every tag before it;
     * the hooks remember their answers (deltaRemembered), so the hook pass
     * and these questions search once for each tag.
     */
    private function deltaHeldGroup(array $f, $i, $name, $pid)
    {
        $dd = $this->dataDictionary($pid);
        $meta = is_array($dd) && isset($dd[$name]) && is_array($dd[$name]) ? $dd[$name] : [];
        $r = $this->annotateDeltaField($f, $name, $meta, $pid, $i);
        if (!isset($r['error'])) $r = $this->annotateDeltaDictionary($r, $name, null, null, $pid, $i);
        return isset($r['error']) ? (isset($r['_deltaAdvised']) ? $r['_deltaAdvised'] : null)
            : (isset($r['deltaGroup']) ? $r['deltaGroup'] : null);
    }

    /** The @UVDELTA hooks' answers, by hook, field and place, for one build of the rules. */
    private $deltaHeldMemo = [];

    /**
     * Hook $hook's answer for the tag at place $at of field $name, worked
     * out by $work the first time it is asked in a build of the rules
     * (getAnnotationRules starts each with none). The hook pass and
     * deltaHeldGroup ask the same hook of the same tag, given the same
     * fragment, so each refused tag's suggestion is searched once (review
     * R10-3). A call without a place is not remembered.
     */
    private function deltaRemembered($hook, $name, $at, \Closure $work)
    {
        if ($at === null) return $work();
        $key = $hook . '|' . $name . '|' . $at;
        if (!array_key_exists($key, $this->deltaHeldMemo)) $this->deltaHeldMemo[$key] = $work();
        return $this->deltaHeldMemo[$key];
    }

    /**
     * Whether branch group $group is held: in $taken (deltaGroupsTaken), or
     * $taken holds every group. $taken may be a function that returns the
     * groups: it is called the first time, and its answer replaces it
     * (review R9-8). A held group is noted in $taken (DELTA_PASSED), so a
     * refusal that suggests nothing can say why (deltaHeldNote).
     */
    private static function deltaHeld(&$taken, $group)
    {
        if ($taken instanceof \Closure) $taken = $taken();
        if (!isset($taken[self::DELTA_ANY_GROUP]) && !isset($taken[$group])) return false;
        $taken[self::DELTA_PASSED] = true;
        return true;
    }

    /**
     * What a refusal that suggests nothing adds when deltaHeld passed an
     * entry over: that another tag on the field cannot be read
     * (DELTA_UNREAD), or that another tag holds the group (DELTA_HELD). ''
     * when no entry got that far.
     */
    private static function deltaHeldNote($taken)
    {
        if (!is_array($taken) || !isset($taken[self::DELTA_PASSED])) return '';
        return isset($taken[self::DELTA_ANY_GROUP]) ? self::DELTA_UNREAD : self::DELTA_HELD;
    }

    /**
     * @UVDELTA "dictionary" hook. The "vs" field must exist and hold numbers
     * (a Text field with number validation or none, a calc or a slider); its
     * decimal comma travels as deltaVsComma. A reference that could not be
     * read on any save of some entry, or never finds an entry at all, is
     * refused (deltaDeadReference). So is one that always names
     * this same entry, since the change would always be 0: [event-name][weight],
     * [weight][current-instance], and the one event the form is on, by its
     * name or as [first-event-name] or [last-event-name] (deltaNamesItself).
     * A shorthand must name something in every entry it can:
     * deltaShorthandProblem. A refusal that suggests a reference carries its
     * branch group for the tags after this one (deltaAdvisedGroup); $at is
     * the tag's place in the field's parseAllTags list, and with it the
     * answer is worked out once for the tag (deltaRemembered).
     */
    private function annotateDeltaDictionary(array $frag, $name, $types, $choices, $pid = null, $at = null)
    {
        return $this->deltaRemembered('dictionary', $name, $at, function () use ($frag, $name, $pid, $at) {
            return $this->deltaDictionaryHook($frag, $name, $pid, $at);
        });
    }

    /** annotateDeltaDictionary's answer, worked out. */
    private function deltaDictionaryHook(array $frag, $name, $pid, $at)
    {
        $tag = AnnotationRules::TAG_DELTA;
        $refuse = function ($why, $advised = null) use ($tag, $name, $frag) {
            return ['error' => $why, '_tag' => $tag] + self::deltaAdvisedGroup($advised, $name, $frag);
        };
        if (!isset($frag['deltaVs']) || !is_string($frag['deltaVs'])) return $frag;
        $op = ModeRegistry::operandRef($frag['deltaVs'], $this->temporalOptions($pid));
        if ($op === null) return $frag;   // refused already by AnnotationRules::checkDelta
        $f = (string) $op[1];
        $dd = $this->dataDictionary($pid);
        if (!$dd || !isset($dd[$f])) return $refuse('"vs" names "[' . $f . ']", which is not a field in this project.');
        $meta = $dd[$f];
        $ftype = isset($meta['field_type']) ? $meta['field_type'] : '';
        $validation = $ftype === 'text' ? self::validationOf($meta) : '';
        $re = ModeRegistry::eligibility('delta')['textValidations'] ?? null;
        if (!in_array($ftype, ['calc', 'slider'], true) && !($ftype === 'text' && is_string($re) && preg_match('~' . $re . '~', $validation))) {
            return $refuse('"vs" field "' . $f . '" is not a number field — it needs integer or number validation, or none, '
                . 'or to be a calc or a slider.');
        }
        if (substr($validation, -strlen('_comma_decimal')) === '_comma_decimal') $frag['deltaVsComma'] = true;
        $short = isset($frag['deltaVsName']) ? $frag['deltaVsName'] : null;
        $form = isset($dd[$name]['form_name']) ? (string) $dd[$name]['form_name'] : '';
        $shape = $this->temporalShape($pid, $dd);
        $direction = isset($frag['deltaDirection']) ? $frag['deltaDirection'] : 'both';
        $annotation = isset($dd[$name]['field_annotation']) ? $dd[$name]['field_annotation'] : '';
        // worked out only once a suggestion is searched for (review R9-8)
        $taken = function () use ($frag, $name, $annotation, $pid, $at) { return $this->deltaGroupsTaken($frag, $name, $annotation, $pid, $at); };
        $advised = null;
        if ($short === null) {
            $vsForm = isset($meta['form_name']) ? (string) $meta['form_name'] : '';
            $refsOn = !empty($this->temporalOptions($pid)['qualified']);
            $dead = self::deltaDeadReference($shape, $op, $f, $form, $vsForm, $refsOn, $name, $taken, $direction, $advised);
            if ($dead !== null) return $refuse($dead, $advised);
            if ($op[0] === 'qref' && $f === $name && self::deltaNamesItself($shape, $op, $form)) {
                $c = self::deltaSuggestion($shape, $op, $f, $form, $vsForm, $name, false, $taken, $direction);
                return $refuse('"vs" names this field in this same entry, so the change would always be 0 — compare it with another entry'
                    . ($c !== null ? ', as "' . $c['ref'] . '"' . ($c['qualified'] && !$refsOn ? self::DELTA_NEEDS_REFS : '') : self::deltaHeldNote($taken)) . '.',
                    $c !== null ? $c['ref'] : null);
            }
            return $frag;
        }
        $readable = null;
        $why = self::deltaShorthandProblem($shape, $short, $form, $name, $taken, $direction, true, $readable, $advised);
        return $why === null ? $frag : $refuse($why, $advised);
    }

    /**
     * Whether a written-out "vs" reference to the field itself ($op, a qref)
     * names the entry being judged in every entry of $form. At each event
     * that holds the form, its event token must resolve to that same event
     * (none, [event-name], [first-event-name] where no earlier event of the
     * arm holds the form, or the one event's name), and its instance must be
     * this one: none or [current-instance]. (Any instance of a form that does
     * not repeat is refused before this, by deltaDeadReference.) A layout that
     * cannot be read answers false; the resolver reports it on each save.
     */
    private static function deltaNamesItself(ProjectShape $shape, array $op, $form)
    {
        $event = isset($op[3]) ? $op[3] : null;
        $instance = isset($op[4]) ? $op[4] : null;
        if ($instance !== null && $instance !== 'current-instance') return false;
        $hosts = [];
        foreach ($shape->events() as $id => $e) {
            if (!isset($e['forms']) || !is_array($e['forms'])) return false;
            if (in_array($form, $e['forms'], true)) $hosts[] = $id;
        }
        if (!$hosts) return false;
        foreach ($hosts as $h) {
            $r = $shape->eventId($event, $h, $form);
            if (!isset($r['state']) || $r['state'] !== 'ok' || (string) $r['event'] !== (string) $h) return false;
        }
        return true;
    }

    /**
     * What keeps a "vs" reference ($op, written plain or out) on a field of
     * $form from being read on some save, or null. Each event that holds
     * $form is asked what AddressResolver::resolve (or, with references off,
     * the plain read of this event) would answer there, in its order:
     *  - the reference lands on an event that does not hold the "vs" form
     *    ($vsForm): kind "missing", or "nowhere" when no event holds it;
     *  - it names an instance of a form held once there: "flat";
     *  - it names a relative instance ([current-instance], [previous-instance],
     *    [next-instance]) where this field's own form is held once: "own",
     *    since a relative instance counts from this field's instance;
     *  - it names no instance of a form that repeats there, and the row is not
     *    this field's own (its own repeating form, or a form of the same
     *    repeating event): "ambiguous";
     *  - and a relative event token finds no event from any of them, so the
     *    rule would never compare anything: "absent".
     * An event the token finds nothing from (the first visit has no previous
     * one) is not a problem by itself. A layout that cannot be read answers
     * null; the resolver reports it on each save. The answer is
     * ['kind' => ..., 'events' => the event ids concerned].
     */
    private static function deltaReferenceProblem(ProjectShape $shape, array $op, $form, $vsForm)
    {
        // The answer depends on the layout and on these parts of the reference alone,
        // so the fields of one form that write the same reference share it (review DLT-8).
        $key = 'deltaReference|' . serialize([$op[0], isset($op[3]) ? $op[3] : null, isset($op[4]) ? $op[4] : null, (string) $form, (string) $vsForm]);
        return $shape->remember($key, function () use ($shape, $op, $form, $vsForm) {
            return self::deltaReferenceLayout($shape, $op, $form, $vsForm);
        });
    }

    /** deltaReferenceProblem(), worked out from the layout. */
    private static function deltaReferenceLayout(ProjectShape $shape, array $op, $form, $vsForm)
    {
        $token = $op[0] === 'qref' && isset($op[3]) ? (string) $op[3] : null;
        $sel = $op[0] === 'qref' && isset($op[4]) ? (string) $op[4] : null;
        $relative = in_array($token, ['previous-event-name', 'next-event-name', 'first-event-name', 'last-event-name'], true);
        $named = $token !== null && $token !== 'event-name' && !$relative;
        $add = function (array &$list, $id) { if (!in_array($id, $list, true)) $list[] = $id; };
        $missing = $flat = $own = $amb = [];
        $hosts = 0;
        $absent = 0;
        $held = false;
        foreach ($shape->events() as $id => $e) {
            if (!isset($e['forms']) || !is_array($e['forms'])) return null;
            if (in_array($vsForm, $e['forms'], true)) $held = true;
            if (!in_array($form, $e['forms'], true)) continue;
            $hosts++;
            $r = $shape->eventId($token, $id, $vsForm);
            if (isset($r['state']) && $r['state'] === 'absent') { $absent++; continue; }
            if (!isset($r['state']) || $r['state'] !== 'ok') continue;
            $b = $shape->bucket($r['event'], $vsForm);
            if (isset($b['state']) && $b['state'] === 'missing') { $add($missing, $named ? $r['event'] : $id); continue; }
            if (!isset($b['state']) || $b['state'] !== 'ok' || !array_key_exists('bucket', $b)) continue;
            $src = $shape->bucket($id, $form);
            if (!isset($src['state']) || $src['state'] !== 'ok' || !array_key_exists('bucket', $src)) return null;
            if ($sel === null) {
                $ownRow = (string) $r['event'] === (string) $id && $src['bucket'] === $b['bucket'];
                if ($b['bucket'] !== null && !$ownRow) $add($amb, $r['event']);
            } elseif ($b['bucket'] === null) {
                $add($flat, $r['event']);
            } elseif (in_array($sel, ['current-instance', 'previous-instance', 'next-instance'], true) && $src['bucket'] === null) {
                $add($own, $id);
            }
        }
        if ($hosts === 0) return null;
        if (!$held) return ['kind' => 'nowhere', 'events' => []];
        if ($missing) return ['kind' => 'missing', 'events' => $missing];
        if ($flat) return ['kind' => 'flat', 'events' => $flat];
        if ($own) return ['kind' => 'own', 'events' => $own];
        if ($amb) return ['kind' => 'ambiguous', 'events' => $amb];
        if ($relative && $absent === $hosts) return ['kind' => 'absent', 'events' => []];
        return null;
    }

    /**
     * Why a "vs" reference ($op) on field $name of $form could not be read on
     * some save of some entry (deltaReferenceProblem), as a refusal, or null.
     * The refusal quotes the reference as it was written and ends with one
     * that works (deltaSuggestion, outside the branch groups in $taken), or
     * says what the search tried, and why it passed one over
     * (deltaHeldNote); $advised is set to the reference it suggests.
     * $refsOn says whether that reference can be used as the settings
     * stand.
     */
    private static function deltaDeadReference(ProjectShape $shape, array $op, $f, $form, $vsForm, $refsOn, $name, $taken = [], $direction = 'both', &$advised = null)
    {
        $advised = null;
        $p = self::deltaReferenceProblem($shape, $op, $form, $vsForm);
        if ($p === null) return null;
        $token = $op[0] === 'qref' && isset($op[3]) ? (string) $op[3] : null;
        $sel = $op[0] === 'qref' && isset($op[4]) ? (string) $op[4] : null;
        $written = ($token !== null ? '[' . $token . ']' : '') . '[' . $f . ']' . ($sel !== null ? '[' . $sel . ']' : '');
        $many = count($shape->events()) > 1;
        $names = [];
        foreach ($p['events'] as $id) {
            $e = $shape->event($id);
            $names[] = isset($e['name']) && $e['name'] !== '' ? (string) $e['name'] : (string) $id;
        }
        $at = $many && $names ? ' at "' . implode('", "', $names) . '"' : '';
        $plain = $token === null || $token === 'event-name';
        switch ($p['kind']) {
            case 'nowhere':
                return '"vs" names "' . $written . '", but "' . $f . '" is on the form "' . $vsForm . '", which is not designated at any event.';
            case 'missing':
                $why = '"vs" names "' . $written . '", but "' . $f . '" is on the form "' . $vsForm . '", which is not designated' . $at
                    . ($plain ? ' where this field is entered' : '');
                break;
            case 'flat':
                $why = '"vs" names "' . $written . '", but its form "' . $vsForm . '" does not repeat' . $at
                    . ', and an instance can be named only where the form repeats';
                break;
            case 'own':
                $why = '"vs" names "' . $written . '", but this field\'s form "' . $form . '" does not repeat' . $at
                    . ', and [current-instance], [previous-instance] and [next-instance] count from this field\'s own instance';
                break;
            case 'ambiguous':
                $why = '"vs" names "' . $written . '" with no instance, but its form "' . $vsForm . '" repeats' . $at
                    . ', so which instance it means is not said';
                break;
            default:
                $why = '"vs" names "' . $written . '", but from no event where this field is entered does "[' . $token
                    . ']" find an event holding "' . $vsForm . '", so nothing would ever be compared';
        }
        $tried = '';
        $c = self::deltaSuggestion($shape, $op, $f, $form, $vsForm, $name, in_array($p['kind'], ['flat', 'own', 'ambiguous'], true), $taken, $direction, $tried);
        if ($c !== null) {
            $advised = $c['ref'];
            return $why . ' — write it as "' . $c['ref'] . '"' . ($c['qualified'] && !$refsOn ? self::DELTA_NEEDS_REFS : '') . '.';
        }
        $note = self::deltaHeldNote($taken);
        if ($note === self::DELTA_UNREAD) return $why . $note . '.';
        return $why . ' — and none of the references to "[' . $f . ']" this check tried (' . $tried . ') works'
            . ($many ? ' from every event where this field is entered' : '') . $note . '.';
    }

    /** Appended to a suggested reference that needs a setting turned on. */
    const DELTA_NEEDS_REFS = ' (this needs event and instance references, a project setting)';

    /**
     * A reference to $f that deltaReferenceProblem accepts at every event of
     * $form, as ['ref' => text, 'qualified' => whether it names an event or
     * an instance], or null; then $tried says, in words, what was tried. The
     * events, in turn:
     *  - the event as written ($keepEvent), when only the instance is wrong;
     *  - on a field compared with its own form, the previous and first
     *    events, then the first event that holds the form, named outright;
     *    with another form, up to five events named outright first, then the
     *    first, previous and last events;
     *  - then this event (a plain reference).
     * The next event is never offered, nor, on the field's own form, the last
     * event or a later one named outright, and the event as written goes by
     * the same rule (review R9-4): each is a later visit from every event but
     * one, blank at first entry, where "direction" would read backwards
     * against "an earlier value" (review R8-7). Each event goes with the
     * instance as written, then none, then [last-instance] and
     * [previous-instance], and for a reference to $name itself
     * [first-instance] last (review R9-6). Each candidate is checked by
     * deltaCandidate, which also keeps a reference to $name itself off this
     * same entry and off an instance that does not fit where its event
     * lands. A token that lands on the event it is read from, from every
     * event of $form, means this event and is left to the plain reference
     * (deltaLandsOwn); the event as written is tried even so.
     *
     * An event is named outright, the one as written included, only when
     * every event of $form is in its arm: from another arm it holds a value
     * only for a record entered in that arm too, and for every other record
     * the check would stop without saying so. One event means no event to
     * name: only this event is tried, with each instance. A $form designated
     * at no event gets nothing, since no event could check what is offered.
     * No candidate whose branch group is held is offered (deltaHeld, review
     * R8-4); $taken comes back as deltaHeld leaves it.
     *
     * Each candidate asks every event of $form, and a relative event token
     * walks the arm from each, so the search costs about the square of the
     * number of events: half a second at 600 events. Rules are built once per
     * request, so this runs for each refused reference on every data entry
     * page, survey page and save that reads the rules.
     */
    private static function deltaSuggestion(ProjectShape $shape, array $op, $f, $form, $vsForm, $name, $keepEvent, &$taken = [], $direction = 'both', &$tried = null)
    {
        $token = $op[0] === 'qref' && isset($op[3]) ? (string) $op[3] : null;
        $sel = $op[0] === 'qref' && isset($op[4]) ? (string) $op[4] : null;
        $tried = '';
        $arms = [];
        $holders = [];
        $armOf = [];    // event name => arm
        foreach ($shape->events() as $id => $e) {
            if (!isset($e['forms']) || !is_array($e['forms'])) return null;
            $arm = isset($e['arm']) ? (string) $e['arm'] : '';
            if (isset($e['name']) && $e['name'] !== '') $armOf[(string) $e['name']] = $arm;
            if (in_array($form, $e['forms'], true)) $arms[$arm] = true;
            if (in_array($vsForm, $e['forms'], true) && isset($e['name']) && $e['name'] !== '') $holders[] = [$arm, (string) $e['name']];
        }
        if (!$arms) return null;    // $form at no event: no event can check a candidate
        $inArm = $token === null || $token === 'event-name' || in_array($token, ['previous-event-name', 'next-event-name', 'first-event-name', 'last-event-name'], true)
            || (count($arms) === 1 && isset($armOf[$token]) && isset($arms[$armOf[$token]]));
        // on its own form a later event is a later visit: of the events named outright only
        // the arm's first holder is offered, and the event as written goes by the same rule
        $first = null;
        foreach ($holders as $h) if ($first === null && isset($arms[$h[0]])) $first = $h[1];
        $later = $token === 'next-event-name'
            || ($vsForm === $form && !in_array($token, [null, 'event-name', 'previous-event-name', 'first-event-name', $first], true));
        $kept = $keepEvent && $inArm && !$later;
        $tokens = $kept ? [$token] : [];
        $named = [];
        $many = count($shape->events()) > 1;
        $relatives = $vsForm === $form ? ['previous-event-name', 'first-event-name'] : ['first-event-name', 'previous-event-name', 'last-event-name'];
        if ($many) {
            if (count($arms) === 1) foreach ($holders as $h) if (isset($arms[$h[0]]) && count($named) < ($vsForm === $form ? 1 : 5)) $named[] = $h[1];
            $tokens = array_merge($tokens, $vsForm === $form ? array_merge($relatives, $named) : array_merge($named, $relatives), [null]);
        } else {
            $tokens[] = null;
        }
        // for the field itself [first-instance] comes last: it fits where neither [last-instance]
        // nor [previous-instance] does, as at a first visit that alone repeats (review R9-6)
        $try = [null, 'last-instance', 'previous-instance'];
        if ($f === $name) $try[] = 'first-instance';
        $seen = [serialize([$token, $sel]) => true];
        $instances = [];
        foreach ($tokens as $t) {
            // a token that lands on the event it is read from, from every event of $form,
            // means this event: the plain reference, tried last, says so in fewer words
            if ($t !== null && !($kept && $t === $token) && self::deltaLandsOwn($shape, $t, $form, $vsForm)) continue;
            $sels = [$sel];
            foreach ($try as $s) if (!in_array($s, $sels, true)) $sels[] = $s;
            foreach ($sels as $s) {
                $instances[$s === null ? '' : $s] = true;
                $key = serialize([$t, $s]);
                if (isset($seen[$key])) continue;
                $seen[$key] = true;
                $ref = self::deltaCandidate($shape, $t, $f, $s, $form, $vsForm, $name, $taken, $direction);
                if ($ref !== null) return ['ref' => $ref, 'qualified' => $t !== null || $s !== null];
            }
        }
        $tried = self::deltaTriedText($many, $kept ? $token : false, $relatives, $named, $sel, $instances);
        return null;
    }

    /**
     * Event token $t (or none), field $f and instance $s (or none) written
     * as a reference, when it can be suggested to field $name of $form, else
     * null. deltaReferenceProblem must accept it at every event of $form. A
     * reference to $name itself must not be the plain one or name this same
     * entry (deltaNamesItself), and its instance must fit where the event
     * lands (deltaSelfInstanceFits). Its branch group, with $direction, must
     * not be held (deltaHeld), which is asked only of a candidate that gets
     * that far (review R9-8).
     */
    private static function deltaCandidate(ProjectShape $shape, $t, $f, $s, $form, $vsForm, $name, &$taken, $direction)
    {
        $cop = $t === null && $s === null ? ['ref', $f, null] : ['qref', $f, null, $t, $s];
        if (self::deltaReferenceProblem($shape, $cop, $form, $vsForm) !== null) return null;
        if ($f === $name && ($cop[0] === 'ref' || self::deltaNamesItself($shape, $cop, $form)
                || !self::deltaSelfInstanceFits($shape, $t, $s, $form))) return null;
        $ref = ($t !== null ? '[' . $t . ']' : '') . '[' . $f . ']' . ($s !== null ? '[' . $s . ']' : '');
        return self::deltaHeld($taken, AnnotationRules::deltaGroup($ref, $direction)) ? null : $ref;
    }

    /**
     * Whether event token $t, read for $vsForm, lands from every event of
     * $form on that same event, and so says what the plain reference says:
     * no token and [event-name] always do. A token that finds no event from
     * one of them does not: there it reads nothing, where the plain
     * reference reads this event (review R9-2).
     */
    private static function deltaLandsOwn(ProjectShape $shape, $t, $form, $vsForm)
    {
        if ($t === null || $t === 'event-name') return true;
        foreach ($shape->events() as $id => $e) {
            if (!isset($e['forms']) || !is_array($e['forms']) || !in_array($form, $e['forms'], true)) continue;
            $r = $shape->eventId($t, $id, $vsForm);
            if (!isset($r['state']) || $r['state'] !== 'ok' || (string) $r['event'] !== (string) $id) return false;
        }
        return true;
    }

    /**
     * Whether instance $s of a reference to the field itself fits each event
     * that token $t lands on from an event of $form, where the form repeats
     * there. [next-instance] fits nowhere: at this entry's own event it is a
     * later entry of the same visit, and at another event it counts from this
     * entry's instance number (review R9-5). At this entry's own event
     * [last-instance] is the newest entry, perhaps this one or a later one
     * (review R8-2), and so is a numbered instance after the first. At
     * another event [previous-instance] and [current-instance] count from this
     * entry's instance number (review R8-1, R9-5). [first-instance] and
     * instance 1 fit anywhere: at this entry's own event they are an earlier
     * entry, or this one at instance 1. Where the form does not repeat,
     * deltaReferenceProblem decides; a layout it cannot read is left to the
     * resolver.
     */
    private static function deltaSelfInstanceFits(ProjectShape $shape, $t, $s, $form)
    {
        if ($s === 'next-instance') return false;
        $numbered = is_string($s) && ctype_digit($s) && (int) $s > 1;
        if (!$numbered && !in_array($s, ['last-instance', 'previous-instance', 'current-instance'], true)) return true;
        foreach ($shape->events() as $id => $e) {
            if (!isset($e['forms']) || !is_array($e['forms']) || !in_array($form, $e['forms'], true)) continue;
            $r = $shape->eventId($t, $id, $form);
            if (!isset($r['state']) || $r['state'] !== 'ok') continue;
            $b = $shape->bucket($r['event'], $form);
            if (!isset($b['state']) || $b['state'] !== 'ok' || $b['bucket'] === null) continue;
            $own = (string) $r['event'] === (string) $id;
            if (($s === 'last-instance' || $numbered) ? $own : !$own) return false;
        }
        return true;
    }

    /**
     * What deltaSuggestion tried, in words, for the refusal that says none of
     * it works: the events (when the project has more than one) and the
     * instances. $kept is the event token kept as written, false when none
     * was; $relatives the relative event tokens tried; $instances the
     * instance selectors met ('' for none).
     */
    private static function deltaTriedText($many, $kept, array $relatives, array $named, $sel, array $instances)
    {
        $join = function (array $parts, $last) {
            $tail = array_pop($parts);
            return $parts ? implode(', ', $parts) . $last . $tail : $tail;
        };
        $events = [];
        if ($many) {
            if ($kept !== false) $events[] = $kept === null || $kept === 'event-name' ? 'this event' : 'the event as written';
            $rel = array_map(function ($t) { return substr($t, 0, strpos($t, '-')); }, $relatives);
            $events[] = 'the ' . $join(in_array('previous', $rel, true) ? array_merge(['previous'], array_values(array_diff($rel, ['previous']))) : $rel, ' or ') . ' event';
            if ($named) $events[] = (count($named) === 1 ? 'the event ' : 'the events ') . $join(array_map(function ($n) { return '"' . $n . '"'; }, $named), ' and ');
            if (!in_array('this event', $events, true)) $events[] = 'this event';
        }
        $words = [];
        if ($sel !== null) $words[] = 'the instance as written';
        if (isset($instances[''])) $words[] = $words ? 'none' : 'no instance';
        if (isset($instances['last-instance']) && $sel !== 'last-instance') $words[] = 'the last';
        if (isset($instances['previous-instance']) && $sel !== 'previous-instance') $words[] = 'the previous';
        if (isset($instances['first-instance']) && $sel !== 'first-instance') $words[] = 'the first';
        $last = end($words);
        if ($last === 'the last' || $last === 'the previous' || $last === 'the first') $words[count($words) - 1] .= ' one';
        return ($events ? $join($events, ', or ') . ', ' : '') . 'with ' . $join($words, ' or ');
    }

    /**
     * Why a "vs" shorthand on a field of $form cannot name an entry to compare
     * with, or null. Each entry resolves its own shorthand (ProjectShape at
     * run time), so this asks of every event that holds the form, arm by arm:
     *  - an event shorthand needs, for at least one event, an earlier event of
     *    the same arm that holds the form, and no event it names may hold the
     *    form more than once (the form repeats there, or the whole event
     *    does): which instance it means would not be said;
     *  - an instance shorthand needs the form to repeat at every event that
     *    holds it, on its own or with the whole event: where it does not,
     *    there is no other instance.
     * A layout that cannot be read answers null, and sets $readable false;
     * the resolver then reports what it cannot resolve, on each save. The
     * refusal of a shorthand that names a repeating event ends with a
     * written reference that works there ($example), and sets $advised to
     * it: the shorthand's own event token with [last-instance], else with
     * [first-instance], each checked by deltaCandidate outside the branch
     * groups in $taken. Any other event, named outright or relative, would
     * mean another entry than the shorthand did in some project (review
     * R8-5, R9-3), so when neither instance works there is no example, and
     * the refusal says why when one was passed over (deltaHeldNote).
     */
    private static function deltaShorthandProblem(ProjectShape $shape, $short, $form, $name, $taken = [], $direction = 'both', $example = true, &$readable = null, &$advised = null)
    {
        // Whether a shorthand fits a form is the layout's to say, the same for every field
        // of the form, so it is worked out once (review DLT-8). A refusal can name the
        // field and its other tags, so it is worked out for each field that gets one.
        $kept = $shape->remember('deltaShorthand|' . serialize([(string) $short, (string) $form]), function () use ($shape, $short, $form, $name) {
            $read = null;
            $why = self::deltaShorthandLayout($shape, $short, $form, $name, [], 'both', false, $read);
            return ['fits' => $why === null, 'readable' => $read];
        });
        if ($kept['fits']) {
            $readable = $kept['readable'];
            $advised = null;
            return null;
        }
        return self::deltaShorthandLayout($shape, $short, $form, $name, $taken, $direction, $example, $readable, $advised);
    }

    /** deltaShorthandProblem(), worked out from the layout. */
    private static function deltaShorthandLayout(ProjectShape $shape, $short, $form, $name, $taken = [], $direction = 'both', $example = true, &$readable = null, &$advised = null)
    {
        $readable = false;
        $advised = null;
        $hosts = [];
        foreach ($shape->events() as $id => $event) {
            if (!isset($event['forms']) || !is_array($event['forms'])) return null;
            if (in_array($form, $event['forms'], true)) $hosts[] = $id;
        }
        if (!$hosts) return null;
        $label = function ($id) use ($shape) {
            $e = $shape->event($id);
            return isset($e['name']) && $e['name'] !== '' ? (string) $e['name'] : (string) $id;
        };
        $list = function (array $names) {
            $last = array_pop($names);
            return ($names ? '"' . implode('", "', $names) . '" and ' : '') . '"' . $last . '"';
        };
        if ($short === 'previous-instance' || $short === 'first-instance') {
            $flat = [];
            foreach ($hosts as $id) {
                $b = $shape->bucket($id, $form);
                if ($b['state'] !== 'ok') return null;
                if ($b['bucket'] === null) $flat[] = $label($id);
            }
            $readable = true;
            if (!$flat) return null;
            return '"vs": "' . $short . '" needs a form that repeats — "' . $form . '" does not repeat '
                . (count($hosts) === 1 ? 'in this project' : 'at ' . $list($flat)) . '.';
        }
        $token = $short === 'previous-event' ? 'previous-event-name' : 'first-event-name';
        $pairs = 0;
        $repeating = [];
        foreach ($hosts as $id) {
            $t = $shape->eventId($token, $id, $form);
            if ($t['state'] === 'absent') continue;
            if ($t['state'] !== 'ok') return null;
            if ((string) $t['event'] === (string) $id) continue;   // the first event itself: nothing earlier
            $pairs++;
            $b = $shape->bucket($t['event'], $form);
            if ($b['state'] !== 'ok') return null;
            if ($b['bucket'] !== null) $repeating[(string) $t['event']] = $label($t['event']);
        }
        $readable = true;
        if ($pairs === 0) {
            return '"vs": "' . $short . '" needs the form on two or more events of one arm — "' . $form . '" is on '
                . (count($hosts) === 1 ? 'one event' : 'no two events of the same arm') . ' in this project.';
        }
        if ($repeating) {
            $c = null;
            if ($example) foreach (['last-instance', 'first-instance'] as $s) {
                $c = self::deltaCandidate($shape, $token, $name, $s, $form, $form, $name, $taken, $direction);
                if ($c !== null) break;
            }
            $advised = $c;
            return '"vs": "' . $short . '" names ' . $list(array_values($repeating)) . ', where "' . $form . '" repeats, and does not say which '
                . 'instance to compare with — name the event and the instance' . ($c !== null ? ', as "vs":"' . $c . '"' : self::deltaHeldNote($taken)) . '.';
        }
        return null;
    }

    /**
     * An @UVDELTA rule's limits in words, for the message and the scan
     * report: "a change of at most 5 kg and 10%", "a rise of at most 10%",
     * "no fall". A comma field shows 2,5.
     */
    private static function deltaText(array $frag, $comma)
    {
        $f = function ($n) use ($comma) { return $comma ? str_replace('.', ',', (string) $n) : (string) $n; };
        $dir = isset($frag['deltaDirection']) ? $frag['deltaDirection'] : 'both';
        $word = $dir === 'up' ? 'rise' : ($dir === 'down' ? 'fall' : 'change');
        $max = isset($frag['deltaMax']) && is_string($frag['deltaMax']) ? $frag['deltaMax'] : null;
        $pct = isset($frag['deltaMaxPct']) && is_string($frag['deltaMaxPct']) ? $frag['deltaMaxPct'] : null;
        // "max": 0 allows no move at all: a percent says nothing more
        // ("maxPct": 0 is refused, AnnotationRules::checkDelta)
        if ($max !== null && Logic::numCompare($max, '0') === 0) return 'no ' . $word;
        $parts = [];
        if ($max !== null) $parts[] = $f($max) . (isset($frag['deltaUnit']) && $frag['deltaUnit'] !== '' ? ' ' . $frag['deltaUnit'] : '');
        if ($pct !== null) $parts[] = $f($pct) . '%';
        return 'a ' . $word . ' of at most ' . implode(' and ', $parts);
    }

    /**
     * Why a person could type into field $t, which a rule fills, or null
     * (EXS-13). The next answer replaces or empties what was typed, without a
     * word, so the field must be @READONLY or @HIDDEN where the rule fills
     * it: on the data-entry form, and with $surveys on a survey page too. The
     * -FORM and -SURVEY forms of each tag count for their own page. A tag
     * name inside another tag's value is text (AnnotationRules::maskValues):
     * "@PLACEHOLDER='not @READONLY'" leaves the field open to typing.
     */
    private static function returnTargetTypable($t, $label, array $dd, $surveys)
    {
        $note = AnnotationRules::maskValues(isset($dd[$t]['field_annotation']) ? (string) $dd[$t]['field_annotation'] : '');
        $locked = function ($page) use ($note) {
            return preg_match('/@(?:READONLY|HIDDEN)(?:-' . $page . ')?(?![-\w])/i', $note) === 1;
        };
        $form = $locked('FORM');
        $survey = !$surveys || $locked('SURVEY');
        if ($form && $survey) return null;
        $where = !$form && !$survey ? '' : (!$form ? ' on the data-entry form' : ' on a survey page');
        return $label . ' can be typed into' . $where . ', and the rule replaces what is typed there — give it @READONLY'
            . ($where === '' ? '' : ' (or @READONLY' . (!$form ? '-FORM' : '-SURVEY') . ')') . '.';
    }

    /**
     * One tier of an @UVRANGE rule in words: "12 to 17.5 g/dL", "at least 12",
     * "at most 17.5"; null for a tier with no limits. A comma field shows 17,5.
     */
    private static function rangeText($lo, $hi, $unit, $comma)
    {
        $f = function ($n) use ($comma) { return $comma ? str_replace('.', ',', (string) $n) : (string) $n; };
        $u = $unit !== '' ? ' ' . $unit : '';
        if ($lo !== null && $hi !== null) return $f($lo) . ' to ' . $f($hi) . $u;
        if ($lo !== null) return 'at least ' . $f($lo) . $u;
        if ($hi !== null) return 'at most ' . $f($hi) . $u;
        return null;
    }

    /**
     * @UVWINDOW "dictionary" hook: the "from" field must exist, must be a date
     * field of the same kind (a date window counts from a date, a datetime
     * window from a datetime), and must not be the field itself unless it is
     * read in another event or instance. Its type and format travel on the
     * rule the same way the field's own do.
     */
    private function annotateWindowDictionary(array $frag, $name, $types, $choices, $pid = null)
    {
        if (!isset($frag['windowFrom'])) return $frag;
        $op = ModeRegistry::operandRef($frag['windowFrom'], $this->temporalOptions($pid));
        if ($op === null) return $frag;   // refused already by AnnotationRules::checkWindow
        $from = (string) $op[1];
        $refuse = function ($why) { return ['error' => $why, '_tag' => AnnotationRules::TAG_WINDOW]; };
        $dd = $this->dataDictionary($pid);
        if (!$dd || !isset($dd[$from])) {
            return $refuse('"from" names "[' . $from . ']", which is not a field in this project.');
        }
        // [event-name][f] and [f][current-instance] are this same entry too. Another
        // event or instance is not, except where it happens to be the current one;
        // TemporalRules marks that case and the window then does not apply.
        if ($from === $name && ($op[0] === 'ref'
                || (in_array($op[3], [null, 'event-name'], true) && in_array($op[4], [null, 'current-instance'], true)))) {
            return $refuse('"from" names this field itself — a window needs another date to count from.');
        }
        $meta = $dd[$from];
        $tv = (isset($meta['field_type']) && $meta['field_type'] === 'text')
            ? TemporalValue::fromValidation(self::validationOf($meta)) : null;
        if ($tv === null) {
            return $refuse('"from" field "' . $from . '" is not a date field — it needs date, datetime or '
                . 'datetime-with-seconds validation.');
        }
        $own = isset($frag['dateType']) ? $frag['dateType'] : null;
        // A period reads only the "from" date's day, so it may count from
        // either kind of date, as the verdict and a written "from" already
        // allowed (WIN-8).
        if (!isset($frag['windowPeriod']) && TemporalValue::family($tv['type']) !== TemporalValue::family($own)) {
            return $refuse('"from" field "' . $from . '" holds ' . ($tv['type'] === 'date' ? 'dates' : 'dates with a time')
                . ' and this field holds ' . ($own === 'date' ? 'dates' : 'dates with a time')
                . ' — a window counts a date from a date, or a datetime from a datetime.');
        }
        // A plain [field], and [field][N] or [event-name][field], is read in the
        // same event. Where no event collects both forms, the "from" date is
        // blank on every entry of this field.
        $sameEvent = $op[0] === 'ref' || ($op[0] === 'qref' && in_array($op[3], [null, 'event-name'], true));
        if ($sameEvent && isset($dd[$name]['form_name'], $meta['form_name'])
                && $dd[$name]['form_name'] !== $meta['form_name']) {
            $sets = $this->formEventSets($pid);
            $hostForm = $dd[$name]['form_name'];
            $fromForm = $meta['form_name'];
            if ($sets !== null && isset($sets[$hostForm], $sets[$fromForm])
                    && !array_intersect_key($sets[$hostForm], $sets[$fromForm])) {
                return $refuse('"from" field "' . $from . '" is on the form "' . $fromForm . '", which no event of this '
                    . 'field collects, so it would always be blank here — name its event, as [event_name][' . $from
                    . '] (this needs event and instance references, a project setting).');
            }
        }
        $frag['fromType'] = $tv['type'];
        $frag['fromFormat'] = $tv['format'];
        return $frag;
    }

    /**
     * Data dictionary for the project (cached per request), or null. Prefers an
     * explicitly passed $pid (the hook's project_id) over $this->getProjectId(),
     * which is unreliable in import/API/cron save contexts — without this, the
     * dictionary silently fails to load there and every @UVALIDATE rule is dropped
     * from the server-side audit.
     */
    private function dataDictionary($pid = null)
    {
        // KEYED BY PID, and only successes are kept.
        //
        // This was one slot, tested before $pid was even read, and it stored the
        // FAILURE as eagerly as the answer. Two consequences, both bad:
        //
        //   - a single transient read failure disabled every annotation rule,
        //     every field-name check and every host resolution for the rest of
        //     the request, and no later call could recover it because no later
        //     call asked again;
        //   - the docblock above promises that an explicitly passed $pid is
        //     preferred, precisely because getProjectId() is unreliable in
        //     import/API/cron contexts - but after the first call the argument
        //     was never looked at again, so one call without a project context
        //     poisoned every subsequent call that DID pass the right pid.
        //
        // The scan reports its own failure honestly; redcap_save_record shares
        // this helper and would drop the rule set in silence, which is the class
        // of failure the module exists to prevent.
        if (!$pid) $pid = $this->getProjectId();
        if (!$pid) return null;
        if (isset($this->ddCache[$pid])) return $this->ddCache[$pid];
        try {
            $dd = \REDCap::getDataDictionary($pid, 'array');
            if (is_array($dd) && $dd) {
                $this->ddCache[$pid] = $dd;
                return $dd;
            }
        } catch (\Throwable $e) {
            Faults::swallow($e, 'UniversalValidator::dataDictionary');
            // outside project context (or dictionary unavailable): no annotation
            // rules and no field-name checking, never a fatal error
        }
        return null;   // NOT cached: a read that failed is not an answer
    }

    /** Field names of the project, or null when the dictionary is unavailable. */
    private function projectFieldNames($pid = null)
    {
        $dd = $this->dataDictionary($pid);
        return $dd ? array_keys($dd) : null;
    }

    /**
     * Field name => true for every field REDCap flags as an Identifier, or null
     * when the dictionary is unavailable. Used to REFUSE the @UVUNIQUE survey
     * opt-in on identifying fields: a survey-side used/free reply is an
     * unauthenticated existence oracle, and on an identifier that means anyone
     * holding the survey link could test whether a specific person is in the
     * study. REDCap already knows which fields those are — so the module does
     * not rely on the designer reading a warning (security scan 15 Jul 2026,
     * no-auth-ajax advisory).
     */
    private function projectIdentifierFields($pid = null)
    {
        // The one parser of the flag, shared with the report (W7-R9).
        $dd = $this->dataDictionary($pid);
        return ScanDimensions::identifierFlags(is_array($dd) ? $dd : []);
    }

    /** Field name => field type map, or null when the dictionary is unavailable. */
    private function projectFieldTypes($pid = null)
    {
        $dd = $this->dataDictionary($pid);
        if (!$dd) return null;
        $types = [];
        foreach ($dd as $name => $meta) {
            $types[$name] = isset($meta['field_type']) ? $meta['field_type'] : '';
        }
        return $types;
    }

    /** The trimmed validation name of one dictionary row ('' for none). */
    private static function validationOf(array $meta)
    {
        return isset($meta['text_validation_type_or_show_slider_number'])
            ? trim((string) $meta['text_validation_type_or_show_slider_number']) : '';
    }

    /**
     * Values typed on a page, rewritten into the form REDCap stores. A date or
     * datetime input holds the value the way the field displays it (31-12-2024
     * on a D-M-Y field), while getData returns Y-M-D, so an exact comparison of
     * the two never matches. A value that is not a complete date in the field's
     * format stays as typed, and so does every value when the dictionary cannot
     * be read.
     */
    private function storedFormOf($pid, array $values)
    {
        $dd = $this->dataDictionary($pid);
        if (!$dd) return $values;
        foreach ($values as $f => $v) {
            if (!isset($dd[$f]) || !is_array($dd[$f])) continue;
            $tv = TemporalValue::fromValidation(self::validationOf($dd[$f]));
            if ($tv === null) continue;
            $p = TemporalValue::parse(trim((string) $v), $tv['type'], $tv['format']);
            if ($p['state'] === 'ok') $values[$f] = TemporalValue::format($p['value'], $tv['type'], 'ymd');
        }
        return $values;
    }

    /**
     * The inverse of storedFormOf: stored values (field => value) rewritten
     * the way each field of project $pid shows them on a page, so a date
     * copied by @UVEXISTS "return" lands in a D-M-Y field as 31-12-2024. A
     * value that is not a complete stored date stays as it is, and so does
     * every value when the dictionary cannot be read.
     */
    private function displayFormOf($pid, array $values)
    {
        $dd = $this->dataDictionary($pid);
        if (!$dd) return $values;
        foreach ($values as $f => $v) {
            if (!isset($dd[$f]) || !is_array($dd[$f])) continue;
            $tv = TemporalValue::fromValidation(self::validationOf($dd[$f]));
            if ($tv === null) continue;
            $p = TemporalValue::parse(trim((string) $v), $tv['type'], 'ymd');
            if ($p['state'] === 'ok') $values[$f] = TemporalValue::format($p['value'], $tv['type'], $tv['format']);
        }
        return $values;
    }

    /**
     * Choice field => [choice codes] map, or null when the dictionary is
     * unavailable. Covers the multiple-choice family (checkbox, radio,
     * dropdown) — Logic::checkRefs consults it for checkbox "when" references
     * only, and @UVCHOICES eligibility/code checks read the radio/dropdown
     * rows. Calc/sql rows are excluded: their
     * select_choices_or_calculations holds an equation/query, not choices.
     */
    private function projectFieldChoices($pid = null)
    {
        $dd = $this->dataDictionary($pid);
        if (!$dd) return null;
        $choices = [];
        foreach ($dd as $name => $meta) {
            $ftype = isset($meta['field_type']) ? $meta['field_type'] : '';
            if (!in_array($ftype, ['checkbox', 'radio', 'dropdown'], true)) continue;
            $raw = isset($meta['select_choices_or_calculations']) ? $meta['select_choices_or_calculations'] : '';
            $codes = Logic::parseChoiceCodes($raw);
            if ($codes) $choices[$name] = $codes;
        }
        return $choices;
    }

    /**
     * The set of field names on one instrument (field => true), or null when the
     * instrument or dictionary is unknown — null means "do not filter", the
     * conservative choice for import/API contexts where the hook's instrument
     * argument may be absent or not match a form name.
     */
    /**
     * The fields on the page of a multi-page survey that REDCap is rendering,
     * as field => true, or null when the whole instrument is on one page or
     * the page cannot be told (REQ-4).
     *
     * A survey set to show one section per page renders only the current
     * page's fields, so a "when" over a field answered on an earlier page
     * read a blank in the browser. REDCap sets $_GET['__page__'] to the page
     * it draws before redcap_survey_page_top runs. The pages follow the
     * dictionary the way REDCap's getPageFields() splits them: each field with
     * a section header starts a new page, except the first field, and the
     * record id field is on none.
     */
    private function surveyPageFields($pid, $instrument)
    {
        $page = (isset($_GET['__page__']) && is_scalar($_GET['__page__'])) ? (string) $_GET['__page__'] : '';
        if (!$instrument || !preg_match('/^[1-9][0-9]{0,4}$/D', $page)) return null;
        $pages = $this->surveyPages($pid, $instrument);
        return isset($pages[(int) $page]) ? $pages[(int) $page] : null;
    }

    /**
     * The pages of a survey shown one section per page, as page number =>
     * field => true; [] when $instrument is not such a survey, has one page,
     * or the dictionary cannot be read.
     */
    private function surveyPages($pid, $instrument)
    {
        if (!$instrument || !$this->surveyBySection($pid, $instrument)) return [];
        $dd = $this->dataDictionary($pid);
        if (!$dd) return [];
        $pk = (string) array_key_first($dd);
        $pages = [];
        $n = 1;
        $seen = 0;
        foreach ($dd as $name => $meta) {
            if (!isset($meta['form_name']) || $meta['form_name'] !== $instrument || (string) $name === $pk) continue;
            if ($seen > 0 && isset($meta['section_header']) && (string) $meta['section_header'] !== '') $n++;
            $pages[$n][(string) $name] = true;
            $seen++;
        }
        return count($pages) > 1 ? $pages : [];
    }

    /**
     * Whether $instrument is a survey of several pages and the page REDCap is
     * drawing cannot be told: $_GET['__page__'] is absent, not a number, or
     * names no page. The fields on the page are then unknown. Reading that as
     * "the whole instrument is on the page" shipped a live reference to a
     * field of another page, which the browser read as blank: a matching
     * second e-mail address was then held by a hard block (AST-6).
     */
    private function surveyPageUnknown($pid, $instrument)
    {
        return $this->surveyPages($pid, $instrument) && $this->surveyPageFields($pid, $instrument) === null;
    }

    /**
     * What a survey shown one section per page does to the rules that read a
     * field of another page than the field they check, as rule index =>
     * ['fields' => the rule's fields on $instrument, 'why' => text] (AST-2).
     * The survey page settles such a comparison from the saved response or
     * leaves the rule unchecked, and no block holds there (foldRuleConditions).
     * The data entry form shows the whole instrument, so nothing on it tells
     * the designer; the save audit logs this once for each rule.
     */
    private function surveyCrossPageRules(array $rules, $pid, $instrument)
    {
        $pageOf = [];
        foreach ($this->surveyPages($pid, $instrument) as $n => $fields) {
            foreach ($fields as $f => $_) $pageOf[$f] = $n;
        }
        $out = [];
        if (!$pageOf) return $out;
        foreach ($rules as $i => $r) {
            if (!empty($r['configError']) || !isset($r['fields']) || !is_array($r['fields'])) continue;
            // A mode that sends the page none of its keys (@UVCOUNTER) gives
            // the page no verdict, so a page split changes nothing for it.
            $mode = ModeRegistry::modeOfType(isset($r['type']) ? (string) $r['type'] : '');
            if ($mode !== null && !ModeRegistry::mode($mode)['clientKeys']) continue;
            $own = [];
            foreach ($r['fields'] as $f) if (is_string($f) && isset($pageOf[$f])) $own[$f] = $pageOf[$f];
            if (!$own) continue;
            $read = [];
            foreach (ModeRegistry::conditionTextsByKey($r) as list($k, $w)) {
                $p = Logic::parse($w, ModeRegistry::condOptions($k, ['arith' => true]));
                if (empty($p['ok'])) continue;
                foreach (Logic::referencedFields($p['ast']) as $ref) $read[$ref[0]] = true;
            }
            foreach (ModeRegistry::operandTexts($r) as $text) {
                $op = ModeRegistry::operandRef($text);
                if ($op !== null) $read[(string) $op[1]] = true;
            }
            $other = [];
            foreach ($read as $f => $_) {
                if (isset($pageOf[$f]) && array_diff($own, [$pageOf[$f]])) $other[] = '[' . $f . ']';
            }
            if (!$other) continue;
            $out[$i] = ['fields' => array_keys($own), 'why' => 'on the survey, shown one section per page, this rule reads '
                . implode(', ', $other) . ' on another page than the field it checks. The survey page then shows no verdict, or shows one '
                . 'that does not hold the save, whatever "blockSave" says; the audit after a save still checks the value. '
                . 'Put the fields in one section to check and hold the save on the page.'];
        }
        return $out;
    }

    /**
     * The survey page each field of $instrument is on (field => page, from
     * 1), or [] when the instrument is no survey that shows one section per
     * page or the dictionary cannot be read. Split as surveyPageFields
     * splits: each field with a section header starts a new page, except
     * the first field, and the record id field is on none.
     */
    private function surveyPageNumbers($pid, $instrument)
    {
        if (!$instrument || !$this->surveyBySection($pid, $instrument)) return [];
        $dd = $this->dataDictionary($pid);
        if (!$dd) return [];
        $pk = (string) array_key_first($dd);
        $out = [];
        $n = 1;
        foreach ($dd as $name => $meta) {
            if (!isset($meta['form_name']) || $meta['form_name'] !== $instrument || (string) $name === $pk) continue;
            if ($out && isset($meta['section_header']) && (string) $meta['section_header'] !== '') $n++;
            $out[(string) $name] = $n;
        }
        return $out;
    }

    /** Whether $instrument is a survey set to show one section per page. */
    private function surveyBySection($pid, $instrument)
    {
        $proj = $this->projectObject($pid);
        if ($proj === null || !isset($proj->forms[$instrument]['survey_id'])) return false;
        $sid = $proj->forms[$instrument]['survey_id'];
        return isset($proj->surveys[$sid]) && is_array($proj->surveys[$sid])
            && !empty($proj->surveys[$sid]['question_by_section']);
    }

    private function fieldsOnInstrument($pid, $instrument)
    {
        if (!$instrument) return null;
        $dd = $this->dataDictionary($pid);
        if (!$dd) return null;
        $set = [];
        foreach ($dd as $name => $meta) {
            if (isset($meta['form_name']) && $meta['form_name'] === $instrument) $set[$name] = true;
        }
        return $set ?: null;
    }

    /**
     * Keep only the rules — and, within each, the fields — that live on the
     * instrument being rendered, so the browser installs a validator (and its
     * MutationObserver) ONLY for fields actually on the page (PER-003, the 1.5.1
     * perf issue). Config-error rules are kept unchanged so their notice still
     * surfaces. An unknown instrument or dictionary means "do not filter" — the
     * conservative choice for contexts where the form is not identifiable, matching
     * fieldsOnInstrument()'s null contract elsewhere in the audit.
     *
     * Configuration errors: a user with design rights ($designer) sees every
     * one, on any form, since they can fix them. Anyone else sees only those
     * of the fields on this page. Every data-entry page listed the whole
     * project's errors, with field names and code lists of forms the user
     * may not open, to every user (LIVE-4).
     */
    private function rulesOnInstrument(array $rules, $pid, $instrument, $survey = false, $designer = false)
    {
        $onForm = $this->fieldsOnInstrument($pid, $instrument);
        if ($onForm === null) {
            // A page that cannot place its errors keeps them only for a
            // designer: the notice is muted on a survey, and the rule names
            // other forms (LIVE-2, LIVE-4).
            if (!$survey && $designer) return $rules;
            return array_values(array_filter($rules, function ($r) { return empty($r['configError']); }));
        }
        // A survey shown one section per page renders only this page's fields.
        $onPage = $survey ? $this->surveyPageFields($pid, $instrument) : null;
        $out = [];
        foreach ($rules as $r) {
            if (!empty($r['configError'])) {
                // A designer sees every configuration error, on any form.
                // Any other page keeps only those of its own fields; a survey
                // shows them as "not available" under the field
                // (ModeRegistry::clientShape): it showed none of the others,
                // and its source carried them all (LIVE-2, CHO-6, LIVE-4).
                if ($survey || !$designer) {
                    $own = [];
                    foreach ((isset($r['fields']) && is_array($r['fields'])) ? $r['fields'] : [] as $f) {
                        if (isset($onForm[$f]) && ($onPage === null || isset($onPage[$f]))) $own[] = $f;
                    }
                    if (!$own) continue;
                    $r['fields'] = $own;
                }
                $out[] = $r;
                continue;
            }
            if (empty($r['fields']) || !is_array($r['fields'])) continue;
            $onFields = [];
            foreach ($r['fields'] as $f) {
                if (isset($onForm[$f])) $onFields[] = $f;
            }
            if (!$onFields) continue;           // no field of this rule is on this form
            $r['fields'] = $onFields;           // inject only the on-form fields
            $out[] = $r;
        }
        return $out;
    }

    /**
     * Refusal wording for the @UVUNIQUE survey opt-in on an Identifier field.
     * Shared by both configuration channels so the message cannot drift.
     */
    const SURVEY_ON_IDENTIFIER =
        'the survey uniqueness check ("surveys") cannot be enabled on a field REDCap marks as an '
        . 'Identifier: a survey answer of "already used" would let anyone holding the survey link test '
        . 'whether a specific person is in this study. Drop "surveys" (staff still get the live check, '
        . 'and survey submissions are still covered by the post-save audit and the Validation scan), or '
        . 'un-flag the field as an Identifier if it truly is not one.';

    /** Whether $field is flagged as an Identifier ($ids may be null = unknown). */
    private static function isIdentifier($ids, $field)
    {
        return is_array($ids) && isset($ids[$field]);
    }

    /**
     * The first of $fields that $ids flags as an Identifier, or null. Used to
     * refuse the @UVUNIQUE survey opt-in when EITHER the primary field OR any
     * composite "with" field is an Identifier (H-01): a survey "already used"
     * answer whose key includes an identifying value is the same unauthenticated
     * existence-oracle risk the single-field refusal closes.
     */
    private static function firstIdentifier($ids, array $fields)
    {
        foreach ($fields as $f) {
            if (is_string($f) && $f !== '' && self::isIdentifier($ids, $f)) return $f;
        }
        return null;
    }

    /**
     * Dictionary checks for a unique rule's composite "with" fields: each must
     * exist, hold one scalar value, and not be the unique field itself.
     * Returns a list of error strings, [] when sound. Shared by the annotation
     * and dialog channels ($selfField is null for a dialog rule covering
     * several fields — the self-reference check then runs per covered field
     * in the caller).
     */
    private static function checkUniqueWith(array $with, $selfField, $types, $dd = null)
    {
        $errors = [];
        $scalar = ['text', 'notes', 'dropdown', 'radio', 'yesno', 'truefalse', 'sql', 'slider', 'calc'];
        // The record ID field is the dictionary's first (LKE-5). No two
        // records share an ID, so with it in "with" the rule could never
        // find a duplicate, and said nothing of it.
        $pk = null;
        if (is_array($dd) && $dd) {
            reset($dd);
            $pk = (string) key($dd);
        }
        foreach ($with as $w) {
            if (!is_string($w) || $w === '') continue; // shape errors already caught by checkUnique
            if ($selfField !== null && $w === $selfField) {
                $errors[] = '"with" must not name the unique field itself ("' . $w . '").';
                continue;
            }
            if ($pk !== null && $w === $pk) {
                $errors[] = '"with" must not name the record ID field ("' . $w . '"): no two records share an ID, so the rule could never find a duplicate.';
                continue;
            }
            if (is_array($types)) {
                if (!isset($types[$w])) {
                    $errors[] = '"with" field "' . $w . '" is not in this project — check the spelling.';
                } elseif (!in_array($types[$w], $scalar, true)) {
                    $errors[] = '"with" field "' . $w . '" is a ' . $types[$w]
                        . ' field — composite keys need one scalar value per field.';
                }
            }
        }
        return $errors;
    }

    /**
     * Dictionary checks for a unique rule's "also" fields: each must exist,
     * hold one value, not be the unique field itself, and store its value the
     * way $selfField does - the same kind of date or none, and text, or
     * numbers with the same decimal mark. A value is looked for as it is
     * stored (Logic::lookupKey), and a number never equals text there, so a
     * pair that stores values differently could never match, and "007" in a
     * number field would match "7" in one direction and not in the other.
     * Returns a list of error strings, [] when sound. $selfField is null for a
     * dialog rule covering several fields; the caller then checks each.
     * $dd is the data dictionary; without it only names and types are checked.
     */
    private static function checkUniqueAlso(array $also, $selfField, $types, $dd)
    {
        $errors = [];
        foreach ($also as $a) {
            if (!is_string($a) || $a === '') continue; // shape errors already caught by checkUnique
            if ($selfField !== null && $a === $selfField) {
                $errors[] = '"also" must not name the unique field itself ("' . $a . '") — that field is always searched.';
                continue;
            }
            if (is_array($types)) {
                if (!isset($types[$a])) {
                    $errors[] = '"also" field "' . $a . '" is not in this project — check the spelling.';
                    continue;
                }
                if (!in_array($types[$a], self::EXISTS_SCALAR_TYPES, true)) {
                    $errors[] = '"also" field "' . $a . '" is a ' . $types[$a]
                        . ' field — the value is looked for in fields that hold one value.';
                    continue;
                }
            }
            if ($selfField === null || !is_array($dd) || !isset($dd[$selfField], $dd[$a])) continue;
            $kindSelf = self::storedKindOf(self::validationOf($dd[$selfField]));
            $kindAlso = self::storedKindOf(self::validationOf($dd[$a]));
            if ($kindSelf !== $kindAlso) {
                $errors[] = '"' . $selfField . '" holds ' . $kindSelf . ' and "also" field "' . $a . '" holds ' . $kindAlso
                    . ' — values are compared as REDCap stores them, so both must be the same kind.';
                continue;
            }
            $markSelf = self::numberMarkOf($dd[$selfField]);
            $markAlso = self::numberMarkOf($dd[$a]);
            if ($markSelf !== $markAlso) {
                $errors[] = '"' . $selfField . '" holds ' . (self::numberMarkWords($markSelf) ?? 'text')
                    . ' and "also" field "' . $a . '" holds ' . (self::numberMarkWords($markAlso) ?? 'text')
                    . ' — both must hold text, or both numbers with the same decimal mark '
                    . '(validate both fields the same way).';
            }
        }
        return $errors;
    }

    /** Fields claimed by more than one live (non-config-error) rule. */
    private static function duplicateFields(array $rules)
    {
        // Count per (field, MODE): a check rule and a constraint rule may share
        // a field (they compose — both audit it); only two rules of the SAME
        // mode on one field are a genuine duplicate (post-Branching this should
        // not occur, but the guard stays as a safety net).
        $counts = [];
        foreach ($rules as $r) {
            if (!empty($r['configError'])) continue;
            if (empty($r['fields']) || !is_array($r['fields'])) continue;
            $mode = ModeRegistry::modeOfType(isset($r['type']) ? $r['type'] : '');
            $seen = [];
            foreach ($r['fields'] as $f) {
                if (isset($seen[$f])) continue; // a field twice in ONE rule is not a cross-rule dupe
                $seen[$f] = true;
                $key = $f . "\x1F" . $mode;
                $counts[$key] = isset($counts[$key]) ? $counts[$key] + 1 : 1;
            }
        }
        $dupes = [];
        foreach ($counts as $key => $c) {
            if ($c > 1) $dupes[] = substr($key, 0, strrpos($key, "\x1F"));
        }
        return array_values(array_unique($dupes));
    }

    // -- project scan (retrospective validation report) ----------------------

    /**
     * Install the durable scan's tables when an administrator asks for them.
     *
     * WHY IT IS TIED TO SAVING THE SETTING, and not to anything else. The
     * schema is ten tables; creating them on every installation that merely has
     * this module enabled would put ten tables into databases whose owners
     * never asked for the feature. Creating them lazily when somebody OPENS a
     * page would be worse - ScanService says so in as many words: a migration
     * that runs because someone opened a page is a migration nobody chose.
     *
     * Ticking the installation-wide switch and pressing Save IS the choice, so
     * that is where it happens. The statements are all CREATE TABLE IF NOT
     * EXISTS, so saving the settings again is a no-op, and a migration that
     * fails leaves the feature disabled with a health check that says which
     * tables are missing.
     *
     * FOUND BY THE PILOT, NOT BY THE SUITE. Every test built its tables
     * directly, so the whole suite was green over a module that had no way to
     * create them at all - the same shape as v1.4.0's production-inert
     * @UVUNIQUE, and the reason the plan asks for a real-server pilot before
     * this is enabled anywhere.
     *
     * @param ?int $project_id null when the SYSTEM configuration was saved
     */
    public function redcap_module_save_configuration($project_id = null)
    {
        if ($project_id !== null) {
            // Project settings install nothing, but this is the one moment the
            // module is certain the rule list has just been edited, so it is
            // where a rule row is given the identity it will keep.
            $this->mintRuleIds($project_id);
            return;
        }
        // BESIDE the scan's schema, not inside it. uv_rate_bucket backs the
        // survey throttle, which runs whether or not the scan was ever asked
        // for; installScanSchema() below returns early unless the scan flag is
        // set, and gating the throttle's storage on the scan's flag is what
        // left the module's only unauthenticated endpoint unthrottled by
        // default. See Schema::ensureRateBucket().
        $this->ensureModuleTables();
        $this->installScanSchema();
    }

    /**
     * Give every settings rule row a persistent id, once, and never again.
     *
     * WHY A ROW NEEDS AN ID. ScanPlanner::identify() prefers a stored id and
     * always has - its comment says "a persistent id stored on the row is the
     * right answer, because it survives editing the rule" - but nothing ever
     * minted one, so every project ran the content-hash fallback. That fallback
     * cannot survive an edit, and it is worse than it looks: revision()
     * deliberately excludes the field list, so two rules of the same type and
     * options on DIFFERENT fields hash the same and are separated only by their
     * position. Dragging one row above the other swapped their identities and
     * re-attributed every finding already stored against them.
     *
     * NEVER REGENERATED. An id that changes is worse than no id, because a
     * changed id silently orphans findings instead of merely failing to match
     * them. A row whose stored value is already a valid id is left exactly as
     * it is; only blanks and malformed values are filled.
     *
     * NEVER FATAL. This runs inside a framework hook during a settings save. A
     * failure here degrades to the old content-hash naming, which is what
     * shipped for every release before this one; failing the administrator's
     * save over it would be a much worse outcome than the fallback.
     */
    private function mintRuleIds($pid)
    {
        try {
            if (!is_callable([$this, 'setProjectSetting'])) return;
            $subs = $this->getSubSettings('rules', $pid);
            if (!is_array($subs) || !$subs) return;

            $col = [];
            $minted = 0;
            foreach ($subs as $s) {
                $cur = (is_array($s) && isset($s['rule-uid']) && is_string($s['rule-uid']))
                    ? $s['rule-uid'] : '';
                if (preg_match('/^[0-9a-f]{16}\z/', $cur)) { $col[] = $cur; continue; }
                $col[] = bin2hex(random_bytes(8));
                $minted++;
            }
            if ($minted === 0) return;

            // Written as the whole parallel column, because that is how the
            // framework stores a repeatable sub-setting: a partial write would
            // shift every row's id by one, which is the exact failure mode the
            // id exists to prevent.
            $this->setProjectSetting('rule-uid', $col, $pid);
            $this->log('scan-rule-ids-minted', ['rows' => count($col), 'minted' => $minted]);
        } catch (\Throwable $e) {
            // Class only: the message comes from the framework's error path and
            // can carry statement text.
            try { $this->log('scan-rule-ids-mint-failed', ['error' => get_class($e)]); }
            catch (\Throwable $ignored) { Faults::swallow($ignored, 'UniversalValidator::mintRuleIds'); }
        }
    }

    /**
     * The same install, on the other administrator action that can request it.
     *
     * A module enabled while its switch is already on - a reinstall, or a
     * version upgrade - never passes through save_configuration, so the schema
     * would stay missing until somebody happened to re-save a setting they had
     * not changed.
     */
    public function redcap_module_system_enable($version = null)
    {
        // THE ENABLE MARKER FIRST (review rv10a2-3): Start and work refuse
        // while the disable marker is newer than this one
        // (ScanService::disabling()), so an enable after a disable is what
        // lets scans run again at once.
        try {
            $this->setSystemSetting(self::SCAN_ENABLED_AT, Scan\ScanService::markerNow());
        } catch (\Throwable $e) {
            // Logged, never thrown; without it the refusal ends on its own
            // after ScanService::DISABLING_SECONDS.
            $this->scanDisableFailed('enable-marker', $e);
        }
        // See the note in redcap_module_save_configuration(): the throttle's
        // table is not the scan's, and is installed either way.
        $this->ensureModuleTables();
        $this->installScanSchema();
        // The keyed-hash secret, made here outside any request's work (hmacKey()).
        $this->hmacKey();
        $missing = $this->missingPhpExtensions();
        if ($missing) $this->logMissingExtensions($missing, 'enable');
    }

    /**
     * The PHP extensions the module needs that this server does not load
     * (ScanCapabilities::PHP_EXTENSIONS); [] on a standard install. Public so
     * ScanService can ask the module, and a test can answer for a server
     * without them.
     *
     * @return string[]
     */
    public function missingPhpExtensions()
    {
        return ScanCapabilities::missingExtensions();
    }

    /** Whether this request has logged the missing extensions already. */
    private $missingLogged = false;

    /**
     * One module log entry, uvalidate-missing-extension, naming what is
     * missing and where it was found: 'enable', 'upgrade' or 'save'. Once per
     * request, so an import of many records writes one.
     */
    private function logMissingExtensions(array $missing, $where)
    {
        if ($this->missingLogged) return;
        $this->missingLogged = true;
        try {
            $this->log('uvalidate-missing-extension', [
                'extensions' => implode(',', $missing),
                'where'      => (string) $where,
                'effect'     => 'the save audit and the validation scan do not run on this server',
            ]);
        } catch (\Throwable $e) {
            Faults::swallow($e, 'UniversalValidator::logMissingExtensions');
        }
    }

    /**
     * A new version of the module was installed. A schema change it carries
     * (version 3 adds finding.as_of) is applied now, not at the next settings
     * save: until then health() reports the old version and the durable scan
     * stays disabled.
     */
    public function redcap_module_system_change_version($version = null, $old_version = null)
    {
        $this->ensureModuleTables();
        $this->installScanSchema();
        $this->hmacKey();
        $missing = $this->missingPhpExtensions();
        if ($missing) $this->logMissingExtensions($missing, 'upgrade');
    }

    /**
     * The module is being switched off on this server (M17).
     *
     * A disabled module answers no request and runs no cron, so whatever it
     * holds now it holds until it is enabled again: a worker slot leased by a
     * worker that will never renew it, a run keeping its project's one active
     * slot, a maintenance pass in another process still walking the projects.
     * In this order:
     *
     *   1. THE STOP MARKER, first and alone: SCAN_DISABLED_AT, the time. A
     *      maintenance pass that began at or before it stops at its next unit
     *      (scanMaintenance()'s `stopped`), and Start and work refuse from
     *      here on (ScanService::disabling()). The framework starts no new
     *      pass for a disabled module.
     *   2. EVERY ACTIVE RUN STOPPED, THEN EVERY WORKER SLOT RELEASED
     *      (ScanMaintenance::disable()): each run cancelled with
     *      ScanMaintenance::DISABLED_WHY, and as many as its budget allows
     *      finished by the finisher Stop uses. Only where the scan is switched
     *      on and its tables are healthy, the crons' own gates: with the switch
     *      off no worker runs and Start refuses, and an installation that never
     *      turned the scan on has its schema inspected by nobody.
     *   3. NOTHING DELETED, unless the installation opted in with
     *      SCAN_DROP_ON_DISABLE (off by default). Then every table the module
     *      created is dropped, the version table last, and the crons' saved
     *      cursors are forgotten with the rows they pointed into.
     *
     * NEVER THROWS: a throw here would fail the administrator's disable.
     */
    public function redcap_module_system_disable($version = null)
    {
        try {
            $this->setSystemSetting(self::SCAN_DISABLED_AT, Scan\ScanService::markerNow());
        } catch (\Throwable $e) {
            $this->scanDisableFailed('marker', $e);
        }
        try {
            $m = $this->scanDisabler('disable');
            $why = $this->scanDisableGate();
            if ($why !== null) {
                $this->log('scan-disable', ['stopped' => 0, 'why' => $why]);
            } else {
                $this->log('scan-disable', $m->disable());
            }
            $drop = $this->getSystemSetting(self::SCAN_DROP_ON_DISABLE);
            if ($drop === true || $drop === 1 || $drop === '1' || $drop === 'true') {
                $n = $m->dropTables();
                // Empty, which scanCronState() reads as a pass from the start.
                foreach (['reap', 'retention'] as $what) $this->setSystemSetting('scan-cron-state-' . $what, '');
                $this->log('scan-disable-dropped', ['tables' => (int) $n]);
            }
        } catch (\Throwable $e) {
            $this->scanDisableFailed('disable', $e);
        }
    }

    /**
     * The module disabled for one project (review rv10a2-7). That project's
     * active run is stopped, the slots held for it freed, and the run
     * finished as cancelled with ScanMaintenance::PROJECT_DISABLED_WHY
     * (ScanMaintenance::disableProject()). Before this the run held the
     * project's slot until the reaper expired it, staleHours later, as
     * abandoned. Under the system disable's gates; nothing deleted; never
     * thrown.
     *
     * THE PROJECT'S STOP MARKER FIRST (review rvf2-1), as the system hook
     * writes its own: PROJECT_DISABLED_AT, the time, before the project's
     * active run is read. From then on Start refuses for the project, and a
     * Start already past that check ends the run it made
     * (ScanService::disabling()), so no run is made behind the one read.
     */
    public function redcap_module_project_disable($version = null, $project_id = null)
    {
        try {
            $pid = (int) $project_id;
            if ($pid < 1) return;
            try {
                $this->setProjectSetting(Scan\ScanService::PROJECT_DISABLED_AT, Scan\ScanService::markerNow(), $pid);
            } catch (\Throwable $e) {
                $this->scanDisableFailed('project-marker', $e);
            }
            // The value index of the project's live lookups goes with the
            // module (FRM-7): hashes of its saved values are not kept for a
            // project that no longer uses it. Whatever the scan's switch
            // says, and before its gate, which may return.
            $this->forgetLookupIndex($pid);
            $why = $this->scanDisableGate();
            if ($why !== null) {
                $this->log('scan-project-disable', ['project_id' => $pid, 'stopped' => 0, 'why' => $why]);
                return;
            }
            $this->log('scan-project-disable',
                ['project_id' => $pid] + $this->scanDisabler('disable-project')->disableProject($pid));
        } catch (\Throwable $e) {
            $this->scanDisableFailed('project-disable', $e);
        }
    }

    /**
     * Clear what the value index holds for $pid (Scan\LookupIndex::forgetProject)
     * and say so in the module log. Never thrown. Works with the index turned
     * off too: rows written before it was turned off are still there.
     */
    private function forgetLookupIndex($pid)
    {
        try {
            if (!is_callable([$this, 'query'])) return;
            $ok = (new Scan\LookupIndex($this))->forgetProject($pid);
            $this->log('lookup-index-project-cleared', ['project_id' => (int) $pid, 'cleared' => $ok ? '1' : '0']);
        } catch (\Throwable $e) {
            $this->scanDisableFailed('lookup-index-clear', $e);
        }
    }

    /**
     * The tables the module makes without the durable scan being asked for
     * (FRM-6), on the three administrator actions that can need them: saving
     * the system configuration, enabling the module, installing a version.
     *
     *   - uv_rate_bucket, always: one small counter table. The limit on
     *     unauthenticated survey lookups counts in it, and those lookups are
     *     refused while it is missing (LiveLookups::surveyRateLimited).
     *   - the five tables of the value index (uv_lookup_key, uv_lookup_field,
     *     uv_lookup_sync, uv_lookup_record, uv_lookup_def), unless an administrator turned
     *     the index off (lookup-index-system-off). They hold nothing until a
     *     project uses @UVUNIQUE or @UVEXISTS.
     *   - the five tables of the @UVCOUNTER ledger (uv_counter_def,
     *     uv_counter, uv_counter_entry, uv_counter_unit, uv_counter_group),
     *     always. They hold nothing until a project uses @UVCOUNTER.
     *
     * The scan's twelve other tables are made by installScanSchema() and only
     * with its switch on. Each statement is CREATE TABLE IF NOT EXISTS.
     * Nothing here is made during data entry.
     */
    private function ensureModuleTables()
    {
        Scan\Schema::ensureRateBucket($this);
        $off = false;
        try {
            $off = (bool) $this->getSystemSetting('lookup-index-system-off');
        } catch (\Throwable $e) {
            Faults::swallow($e, 'UniversalValidator::ensureModuleTables');
        }
        if (!$off) Scan\Schema::ensureLookupIndex($this);
        Scan\Schema::ensureCounterTables($this);
    }

    /**
     * The module enabled for one project: its enable marker, so a Start right
     * after a project disable and enable is not refused for
     * ScanService::DISABLING_SECONDS (review rvf2-1). Never thrown.
     */
    public function redcap_module_project_enable($version = null, $project_id = null)
    {
        $pid = (int) $project_id;
        if ($pid < 1) return;
        try {
            $this->setProjectSetting(Scan\ScanService::PROJECT_ENABLED_AT, Scan\ScanService::markerNow(), $pid);
        } catch (\Throwable $e) {
            $this->scanDisableFailed('project-enable-marker', $e);
        }
    }

    /**
     * Why a disable hook may not touch the scan tables, or null when it may:
     * the crons' own gates. With the scan switched off no worker runs and
     * Start refuses, and an installation that never turned the scan on has
     * its schema inspected by nobody.
     */
    private function scanDisableGate()
    {
        $on = $this->getSystemSetting(Scan\ScanService::SYS_FLAG);
        if (!($on === true || $on === 1 || $on === '1' || $on === 'true')) {
            return 'the durable scan is not enabled here';
        }
        if (!is_callable([$this, 'query']) || empty(Scan\Schema::health($this)['ok'])) {
            return 'the scan tables are not ready';
        }
        return null;
    }

    /** The maintenance a disable hook works through, its log entries marked $what. */
    private function scanDisabler($what)
    {
        $sys = $this->scanSystemPolicy();
        return new Scan\ScanMaintenance(new Scan\ModuleDb($this), [
            'policy' => function ($pid) use ($sys) { return $this->scanPolicyOf($pid, $sys); },
            'log'    => function ($event, array $context) use ($what) {
                $this->log($event, array_merge(['what' => (string) $what], $context));
            },
        ]);
    }

    /** The disable hook's failure, logged as class and redacted detail, never thrown. */
    private function scanDisableFailed($step, \Throwable $e)
    {
        try {
            $this->log('scan-disable-failed', ['step' => (string) $step, 'error' => get_class($e),
                'detail' => Scan\DbError::safe($e)]);
        } catch (\Throwable $ignored) {
            Faults::swallow($ignored, 'UniversalValidator::scanDisableFailed');
        }
    }

    /**
     * The system setting the disable hook writes its time to (M17). Written
     * out, not as Scan\ScanService::DISABLED_AT: a constant that names
     * another class makes PHP read that class's file, 193 KB, when the module
     * object is built on every project page (FRM-4). tests/autoload_php.php
     * holds the two equal.
     */
    const SCAN_DISABLED_AT = 'scan-disabled-at';

    /** The system setting the enable hook writes its time to (review rv10a2-3). As above. */
    const SCAN_ENABLED_AT = 'scan-enabled-at';

    /** The opt-in that lets the disable hook drop the module's tables. Off by default. */
    const SCAN_DROP_ON_DISABLE = 'scan-system-drop-tables-on-disable';

    /**
     * Seconds between two reads of the stop marker by a running pass: often
     * enough that a disable is honoured within a unit or two, rarely enough
     * that a pass over many projects is not a settings read per project.
     */
    const SCAN_STOP_LOOK_EVERY = 5;

    /**
     * Migrate, but only when the installation has asked for the feature.
     *
     * Returns nothing and throws nothing: this runs inside a framework hook
     * during a settings save, and an exception here would fail the SAVE - so an
     * administrator ticking a box would be told their settings could not be
     * stored, which is both wrong and unactionable. The health check on the
     * scan page is where a failure is reported, and it names the tables.
     */
    private function installScanSchema()
    {
        try {
            $on = $this->getSystemSetting(Scan\ScanService::SYS_FLAG);
            if (!($on === true || $on === 1 || $on === '1' || $on === 'true')) return;
            $r = Scan\Schema::migrate($this);
            // Recorded either way. A migration is the one thing here that
            // changes the database, and "it was attempted and this happened" is
            // what an administrator needs when the page later says the tables
            // are not ready.
            $this->log('scan-schema-migrate', [
                'ok' => empty($r['ok']) ? 0 : 1,
                'from' => isset($r['from']) ? (string) $r['from'] : '?',
                'to' => isset($r['to']) ? (string) $r['to'] : '?',
                'applied' => isset($r['applied']) ? (int) $r['applied'] : 0,
                // every version applied again over tables that were lost
                'rebuilt' => empty($r['rebuilt']) ? 0 : 1,
                'why' => isset($r['why']) ? (string) $r['why'] : '',
            ]);
            if (empty($r['ok'])) return;

            // AND PROVISION THE WORKER SLOTS, because creating the table does
            // not create the rows.
            //
            // Leasing a slot is an UPDATE against precreated rows - deliberately,
            // so that two workers racing are serialised by InnoDB and exactly one
            // sees a row changed. The consequence is that the COUNT OF ROWS IS
            // THE LIMIT, and a table with no rows is a limit of zero: every
            // worker is refused, forever, and told the server is busy.
            //
            // The first live pilot hit exactly that. The scan planned, froze a
            // 39-record manifest, and then could not do a single batch, because
            // provision() had no caller anywhere outside its own tests - the
            // same shape as the migration it now sits beside.
            //
            // Raising the limit adds rows here on the next save. LOWERING it
            // takes effect at once, because acquire() takes no slot numbered
            // above the limit (review R4-4), and the free rows above it are
            // removed here; a row still leased is removed by the reap cron once
            // its holder lets go (W1-N1). A leased row is never deleted under
            // its worker.
            $limitKey = 'scan-system-max-concurrent-projects';
            // Through ScanPolicy so an unset or malformed setting lands on the
            // documented default rather than on zero, which would provision
            // nothing and reproduce the very fault this fixes.
            $policy = Scan\ScanPolicy::resolve(
                [$limitKey => $this->getSystemSetting($limitKey)], []);
            $slots = new Scan\WorkerSlots(new Scan\ModuleDb($this));
            $added = $slots->provision($policy['maxProjects']);
            $removed = $slots->shrinkTo($policy['maxProjects']);
            $census = $slots->census();
            $this->log('scan-slots-provision', [
                'limit' => (int) $policy['maxProjects'],
                'added' => (int) $added,
                'removed' => (int) $removed,
                'total' => (int) $census['total'],
            ]);
        } catch (\Throwable $e) {
            // Swallowed on purpose - see the docblock - but NEVER SILENTLY.
            //
            // THE LEADING BACKSLASH IS THE WHOLE POINT. This file declares
            // `namespace INSPIRE\UniversalValidator`, so an unqualified
            // `catch (Throwable)` names INSPIRE\UniversalValidator\Throwable -
            // a class that does not exist. PHP does not warn about that; it
            // simply never matches. This catch was inert from the day it was
            // written, so anything thrown after the migration returned - the
            // log, the policy read, the slot provisioning - escaped it and took
            // the administrator's settings save down with it, which is the
            // exact outcome the docblock above promises cannot happen.
            //
            // And a catch that finally starts catching must not trade a loud
            // failure for an invisible one: without this line a slot-
            // provisioning failure would vanish, and the operator would meet it
            // later as the 1.9.5 pilot symptom - "the server is busy" over an
            // empty slot pool - with nothing anywhere to explain it. The CLASS
            // only: the message is written by the framework's error path and
            // can carry statement text.
            try { $this->log('scan-schema-install-failed', ['error' => get_class($e)]); }
            catch (\Throwable $ignored) { Faults::swallow($ignored, 'UniversalValidator::installScanSchema'); }
        }
    }

    // -- scheduled maintenance ---------------------------------------------

    /**
     * Free what is stuck: abandoned runs, worker slots above the limit, and
     * the previous reports of every project whose latest whole-project run
     * finished complete.
     *
     * php/Scan/ScanRetention.php held the reaper for releases before anything
     * called it (H-2): a run whose browser closed kept its project's one scan
     * slot, and every later scan there was told the server was busy, for ever.
     * Fifteen minutes is chosen against the lease, not against the retention
     * windows: a slot is the scarce thing.
     *
     * The pass is Scan\ScanMaintenance::reap(): every project with scan data, a
     * census page at a time, under a budget well inside cron_max_run_time, and
     * resumed by the next pass where this one stopped (wave 10, B6).
     *
     * NEVER THROWS. A cron method that throws is reported to administrators on
     * every tick and has no user who can act on it, so the same posture as
     * installScanSchema applies - do nothing, loudly, in the module log.
     */
    public function uvScanReapCron($cronInfo = [])
    {
        return $this->scanMaintenance('reap', $cronInfo, function (Scan\ScanMaintenance $m, array $state, $seconds) {
            return $m->reap($state, $seconds);
        });
    }

    /**
     * Forget what retention says to: revoked previews, finished runs past
     * their project's retention, and value previews past their window.
     *
     * The column, not the row, for a value: the finding stays true and stops
     * being a copy of the project. Whole runs go once the project's runDays
     * have passed, a bounded page per statement (wave 8 paged them; a
     * single DELETE of 500,000 findings measured 160 seconds holding its row
     * locks), scoped by project and generation (wave 4). Hourly, so a sweep
     * that needs more than one pass's budget is not a day behind; the value
     * sweep itself restarts once a day (ScanMaintenance::SWEEP_EVERY).
     *
     * The pass is Scan\ScanMaintenance::retain(); see reap() above for the
     * budget, the census and the cursors.
     */
    public function uvScanExpireValuesCron($cronInfo = [])
    {
        return $this->scanMaintenance('retention', $cronInfo, function (Scan\ScanMaintenance $m, array $state, $seconds) {
            return $m->retain($state, $seconds);
        });
    }

    /**
     * Seconds into a run of the lookup index cron after which it starts no
     * further field. config.json gives a run 240 s of every 300; a field
     * started at 150 s has 90 s left, and a field of 400,000 values took 61 s
     * to build on the test server. At 60 a run built one such field, and a
     * project whose fields were all reset waited a run for each (UNQ-3). A
     * run every minute would outlast its interval with one such build
     * (tests/scan_cron_php.php), so the fields a rule names are asked for
     * ahead instead (lookupPrebuild).
     */
    const LOOKUP_CRON_SECONDS = 150;

    /**
     * Seconds of a lookup index cron run that read projects' rules for the
     * fields to build before anyone asks (lookupPrebuild); the rest builds.
     */
    const LOOKUP_PREBUILD_SECONDS = 30;
    /**
     * Seconds between two laps of lookupPrebuild over every project the
     * module is on in. A lap that does not fit in one run goes on in the
     * next, from LOOKUP_PREBUILD_CURSOR.
     */
    const LOOKUP_PREBUILD_EVERY = 900;
    /** System setting, not in config.json: when the last lap of lookupPrebuild ended. */
    const LOOKUP_PREBUILD_AT = 'lookup-prebuild-at';
    /** System setting, not in config.json: the last project a lap not yet ended read, 0 between laps. */
    const LOOKUP_PREBUILD_CURSOR = 'lookup-prebuild-cursor';

    /**
     * Ask the value index for every entry the rules of each project the
     * module is on in will look in (lookupIndexWants, LookupIndex::want), so
     * the cron builds a large field before anyone types a value in it, and
     * keeps it while a rule names it. Before, a field was built only once a
     * lookup had asked: after an upgrade that changed the keys (2.5.0), a
     * dictionary change, or a month without lookups, every lookup in a field
     * of more than LIVE_WHOLE_READ_ROWS values said "could not check" until
     * the next cron run had built it.
     *
     * One lap reads every project in id order, at most LOOKUP_PREBUILD_SECONDS
     * a run, and a lap starts at most every LOOKUP_PREBUILD_EVERY seconds. A
     * project that cannot be read is passed over until the next lap. Each
     * project's dictionary and rules are let go once read, so a lap over a
     * thousand projects holds one at a time. Never throws.
     *
     * @return array ['projects' => read this run, 'entries' => entries asked for]
     */
    private function lookupPrebuild($idx, $until)
    {
        $out = ['projects' => 0, 'entries' => 0];
        try {
            if (!is_callable([$this, 'getProjectsWithModuleEnabled'])) return $out;
            $now = time();
            $cursor = (int) $this->getSystemSetting(self::LOOKUP_PREBUILD_CURSOR);
            if ($cursor <= 0 && $now - (int) $this->getSystemSetting(self::LOOKUP_PREBUILD_AT) < self::LOOKUP_PREBUILD_EVERY) return $out;
            $pids = [];
            foreach ((array) $this->getProjectsWithModuleEnabled() as $p) {
                if (is_numeric($p) && (int) $p > $cursor) $pids[(int) $p] = true;
            }
            $pids = array_keys($pids);
            sort($pids);
            $stop = min((int) $until, $now + self::LOOKUP_PREBUILD_SECONDS);
            $ended = true;
            foreach ($pids as $pid) {
                if (time() >= $stop) {
                    $ended = false;
                    break;
                }
                try {
                    foreach ($this->lookupIndexWants($pid) as $p => $w) {
                        $n = $idx->want($p, isset($w['fields']) ? $w['fields'] : [], isset($w['defs']) ? $w['defs'] : [], $now);
                        if ($n) $out['entries'] += $n;
                    }
                } catch (\Throwable $e) {
                    Faults::swallow($e, 'UniversalValidator::lookupPrebuild');
                }
                $out['projects']++;
                $cursor = $pid;
                // One project's dictionary and rules at a time (SCAN_MEMOS).
                $this->resetScanMemos();
            }
            if ($ended) {
                $this->setSystemSetting(self::LOOKUP_PREBUILD_CURSOR, '0');
                $this->setSystemSetting(self::LOOKUP_PREBUILD_AT, (string) time());
            } else {
                $this->setSystemSetting(self::LOOKUP_PREBUILD_CURSOR, (string) $cursor);
            }
        } catch (\Throwable $e) {
            Faults::swallow($e, 'UniversalValidator::lookupPrebuild');
        }
        return $out;
    }

    /**
     * Build the value index of the live lookups (Scan\LookupIndex): first ask
     * for the fields every project's rules look in (lookupPrebuild), then
     * build the fields a lookup or that pass asked for, rebuild each field a
     * day before its weekly rebuild falls due, and drop the keys of fields no
     * rule names and no lookup asked for in 30 days (LookupIndex::maintain()).
     *
     * It runs whether or not the Validation scan is on, as the lookups do, and
     * does nothing when the system setting turns the index off. NEVER THROWS,
     * for the reason the scan crons give.
     *
     * A run that could not do its work says why in its summary and, once a
     * day, in the module log (noteLookupIndexDown, UNQ-9): tables that
     * cannot be read or a lock the server refuses leave every large field
     * unchecked by the live lookups and the save audit, and "0 built" said
     * nothing of it.
     *
     * @return string the one-line summary REDCap shows beside the cron
     */
    public function uvLookupIndexCron($cronInfo = [])
    {
        // This cron runs on every installation, whatever is switched on, so it
        // also keeps the module log from growing without end (FRM-11).
        $this->pruneOperationalLog();
        try {
            $until = time() + self::LOOKUP_CRON_SECONDS;
            $idx = $this->lookupIndex();
            if ($idx === null) return 'the lookup index is turned off here; nothing to do';
            $pre = $this->lookupPrebuild($idx, $until);
            $r = $idx->maintain($until);
            // A lookup that waits for the cron says so when none has run
            // (LookupIndex::CRON_GRACE). Written on every pass on purpose: it
            // is the one sign a lookup has that a cron is alive, and it is one
            // settings row updated in place, so nothing grows.
            $this->setSystemSetting(self::LOOKUP_CRON_AT, (string) time());
            $why = (isset($r['why']) && is_array($r['why'])) ? $r['why'] : [];
            // Fields in a cooldown or behind another build are waiting their turn, not stuck.
            $stuck = array_intersect_key($why, ['lock' => 1, 'tables' => 1, 'error' => 1]);
            if ($stuck) $this->noteLookupIndexDown($stuck);
            $said = [];
            foreach ($why as $k => $n) $said[] = (int) $n . ' x ' . self::lookupIndexProblem($k);
            return sprintf('lookup index: %d field(s) built, %d dropped, %d waiting, %d left for the next run, %d project(s) brought up to date',
                $r['built'], $r['dropped'], $r['waiting'], $r['left'], isset($r['synced']) ? $r['synced'] : 0)
                . ($pre['projects'] ? sprintf('; %d project(s) read for the fields their rules look in (%d entries)', $pre['projects'], $pre['entries']) : '')
                . ($said ? '; not done: ' . implode(', ', $said) : '');
        } catch (\Throwable $e) {
            Faults::swallow($e, 'UniversalValidator::uvLookupIndexCron');
            $this->noteLookupIndexDown(['error' => 1], $e);
            return 'lookup index: this run could not read its tables (' . get_class($e) . '); fields too large to read whole are not checked by the live lookups or the save audit meanwhile';
        }
    }

    /** System setting, not in config.json: the day noteLookupIndexDown() last wrote. */
    const LOOKUP_DOWN_SAID = 'lookup-index-down-said';

    /**
     * Record in the module log that the lookup index cron could not do its
     * work, at most once a day: $why is LookupIndex::maintain()'s count of
     * reasons. The exception's class and redacted detail only, never its
     * message (Scan\DbError). Never throws.
     */
    private function noteLookupIndexDown(array $why, ?\Throwable $e = null)
    {
        try {
            $day = date('Y-m-d');
            if ((string) $this->getSystemSetting(self::LOOKUP_DOWN_SAID) === $day) return;
            $this->setSystemSetting(self::LOOKUP_DOWN_SAID, $day);
            $said = [];
            foreach ($why as $k => $n) $said[] = (int) $n . ' x ' . self::lookupIndexProblem($k);
            $this->log('uv-lookup-index-unavailable', [
                'why'    => implode(', ', $said),
                'class'  => $e === null ? '' : get_class($e),
                'detail' => $e === null ? '' : Scan\DbError::safe($e),
            ]);
        } catch (\Throwable $ignored) {
            Faults::swallow($ignored, 'UniversalValidator::noteLookupIndexDown');
        }
    }

    /** LookupIndex::lastProblem()'s word, in words for a log row or a summary. */
    private static function lookupIndexProblem($why)
    {
        switch ((string) $why) {
            case 'off':      return 'the index is turned off on this server';
            case 'tables':   return 'the project\'s data or log table could not be found';
            case 'lock':     return 'the index was held by another request, or the server refused its lock';
            case 'cron':     return 'the module\'s cron has not built it yet';
            case 'no-cron':  return 'the module\'s cron has not run in the last ' . (int) (Scan\LookupIndex::CRON_GRACE / 60) . ' minutes';
            case 'cooldown': return 'many records changed at once and it is being rebuilt';
            case 'building': return 'it is being built';
            case 'behind':   return 'the module\'s cron is bringing it up to date';
            default:         return 'its tables could not be read';
        }
    }

    /**
     * The policy a maintenance pass applies to one project, or the
     * installation's with null: the same settings, through the same
     * resolve(), as ScanService::policy() reads for a scan. $sys is the
     * installation's settings, read once per pass by scanSystemPolicy(), so a
     * lap over many projects reads only each project's own.
     */
    private function scanPolicyOf($pid, array $sys)
    {
        $prj = [];
        if ($pid !== null) {
            foreach (Scan\ScanMaintenance::PROJECT_POLICY_KEYS as $k) $prj[$k] = $this->getProjectSetting($k, (int) $pid);
        }
        return Scan\ScanPolicy::resolve($sys, $prj);
    }

    /**
     * ScanMaintenance's `stopped` for a pass that began at $began: true once
     * the disable hook's marker is at or after it (M17). A marker from an
     * earlier disable is older than any pass of the enable that followed, so
     * it stops nothing. Read at most every SCAN_STOP_LOOK_EVERY seconds, and
     * once true it stays true.
     */
    private function scanStopMarker($began)
    {
        $looked = null;
        $stop = false;
        return function () use ($began, &$looked, &$stop) {
            if ($stop) return true;
            $t = microtime(true);
            if ($looked !== null && $t - $looked < self::SCAN_STOP_LOOK_EVERY) return false;
            $looked = $t;
            $at = $this->getSystemSetting(self::SCAN_DISABLED_AT);
            $stop = is_numeric($at) && (int) $at >= (int) $began;
            return $stop;
        };
    }

    /**
     * The instance properties that remember something about a project, or
     * about the user's standing in one, for the rest of the request (MEMO
     * LIFETIME, W8-N10). A page request is one project and one user, so the
     * memos are right there. A cron runs many projects through this one
     * instance, so resetScanMemos() puts every one of these back to its
     * declared default before each project's work (ScanMaintenance's
     * `enter`): rules, rights, data dictionary or consent read for one
     * project are never the answer for the next. Pid-keyed memos are reset too: a pass
     * that comes back to a project later in the same process reads it again.
     *
     * tests/scan_cron_php.php holds this list and SCAN_NOT_MEMOS to exactly
     * the class's own instance properties, so a memo added later fails there
     * until it is put in one of the two.
     */
    const SCAN_MEMOS = [
        'ddCache', 'hmacKey', 'existsIndexes', 'groupVisibility', 'groupVisibilityRead', 'existsLookupMemo',
        'existsReads', 'recordIds', 'recordRows', 'crossConsents', 'projectObjects', 'rightsIn', 'groupRefusals',
        'crossReadFailed', 'configUnread', 'missingCodesMemo', 'crossIds', 'crossBudgetFailSaid',
        'crossExtraRead', 'crossSource', 'valueStampsMemo', 'clockMemo', 'rulesMemo', 'repeatFormsCache',
        'repeatProbeCache', 'eventFormsCache', 'mappedFormsCache', 'formEventsCache', 'eventLayoutCache',
        'temporalPid', 'temporalBudget', 'arithBudget', 'temporalResolver', 'temporalUniqueIndex', 'temporalShapes',
        'conditionNumbersCache', 'branchingCache', 'hideTagsCache', 'choicesMemo', 'choiceFieldMemo', 'valueHistoryMemo', 'roleBookMemo',
        'clockZoneMemo', 'loggedBefore', 'logWrites', 'deltaTagsMemo', 'deltaHeldMemo', 'lookupIndexer', 'fieldValuesReader',
        'uniqueMaxLimits', 'temporalOptionsMemo', 'referenceDirMemo', 'parseCache',
        'counterEntryMemo', 'counterEntryLoaded', 'counterDefMemo', 'counterLogMemo', 'counterStoreMemo',
        'counterGroupMemo', 'counterUnitMemo',
    ];

    /**
     * The instance properties that are not memos: what a test pinned
     * (existsIndexCap, clockOverride, valueStampsOverride, valueHistoryOverride,
     * roleBookOverride), the record save in progress (returnQueue,
     * returnBarred, surveySave, auditPid, uniqueAuditPlan, uniqueAuditReads)
     * and the legacy scan's count (scanJustified), which a cron pass is never
     * inside, whether this request has logged the missing PHP extensions
     * (missingLogged), which is said of the server, not of a project, and the
     * clock of the scan record being judged and whether it changed since
     * planning (judgedClock, judgedSettled), which durableEvaluateRecord()
     * sets and clears around that one record, whether a page hook of
     * this request has already reported its failure (pageHookFailed), and
     * whether this request has said that the counter tables are missing or
     * that a save ran inside a transaction (counterTablesMissing,
     * counterInTransactionLogged), with the counters' log reader a test pins
     * (counterLogOverride), the record the save audit is checking with
     * whether REDCap returns nothing for it (savingRecord, savedUnseen),
     * which auditSave() sets and puts back around that one save, and the
     * folder the camera scanner's files are looked for in, which a test pins
     * (scanAssetDir).
     */
    const SCAN_NOT_MEMOS = ['existsIndexCap', 'clockOverride', 'valueStampsOverride', 'returnQueue', 'surveySave', 'pageHookFailed',
        'returnBarred', 'valueHistoryOverride', 'roleBookOverride', 'auditPid', 'uniqueAuditPlan', 'uniqueAuditReads',
        'scanJustified', 'missingLogged', 'judgedClock', 'judgedSettled', 'liveReadSkipped', 'parseCacheMinMs', 'pageRead',
        'counterTablesMissing', 'counterInTransactionLogged', 'counterLogOverride', 'savingRecord', 'savedUnseen', 'scanAssetDir'];

    /** Every SCAN_MEMOS property back to its declared default. */
    private function resetScanMemos()
    {
        static $defaults = null;
        if ($defaults === null) $defaults = (new \ReflectionClass(self::class))->getDefaultProperties();
        foreach (self::SCAN_MEMOS as $p) $this->$p = $defaults[$p];
    }

    /** The installation's scan settings a maintenance pass resolves policy from. */
    private function scanSystemPolicy()
    {
        $sys = [];
        foreach (Scan\ScanMaintenance::SYSTEM_POLICY_KEYS as $k) $sys[$k] = $this->getSystemSetting($k);
        return $sys;
    }

    /**
     * Where a pass's cursors are kept between passes: one system setting per
     * cron, the whole state as JSON (review R8-3: the whole cursor arrays,
     * never an id taken out of them).
     *
     * UNREADABLE STARTS OVER, AND SAYS SO. Every unit a pass runs is
     * idempotent, so starting from the first project and the first window is
     * rework, never a skip. A revocation in progress at that moment loses its
     * cursor: its runs are already marked expired, so its remaining previews
     * are served to nobody, and they go with their runs.
     */
    private function scanCronState($key)
    {
        $raw = $this->getSystemSetting($key);
        if ($raw === null || $raw === '') return [];
        $state = is_array($raw) ? $raw : json_decode((string) $raw, true);
        if (is_array($state)) return $state;
        $this->log('scan-cron-state-unreadable', ['key' => (string) $key]);
        return [];
    }

    /**
     * The shared body of both crons: refuse cheaply unless the feature is on and
     * its tables are actually there, then do the work and log what happened.
     *
     * Checked in that order for the same reason ScanService::available() uses
     * it: an installation that never turned the scan on should not have its
     * schema inspected on a timer.
     *
     * THE BUDGET IS THE CRON'S OWN DECLARATION. The framework hands the cron
     * method its config.json entry; a pass is given
     * ScanMaintenance::BUDGET_SHARE of its cron_max_run_time, so the pass that
     * starts its last page near the end still finishes far inside the time
     * the framework allows it. The state is saved at the pass's checkpoints
     * and at its end.
     *
     * @return string the one-line summary REDCap shows beside the cron
     */
    private function scanMaintenance($what, $cronInfo, callable $work)
    {
        try {
            $on = $this->getSystemSetting(Scan\ScanService::SYS_FLAG);
            if (!($on === true || $on === 1 || $on === '1' || $on === 'true')) {
                return 'the durable validation scan is not enabled here; nothing to do';
            }
            if (!is_callable([$this, 'query'])) {
                return 'this framework build exposes no query(); nothing to do';
            }
            $health = Scan\Schema::health($this);
            if (empty($health['ok'])) {
                // Reported, never repaired on a timer. A migration nobody chose
                // is the thing installScanSchema is careful not to do either.
                // Said when the reason is new and once a day while it lasts,
                // not on every pass (FRM-11).
                $why = isset($health['why']) ? (string) $health['why'] : 'schema not ready';
                if ($this->cronSaysAgain('skipped-' . $what, $why)) {
                    $this->log('scan-cron-skipped', ['what' => (string) $what, 'why' => $why]);
                }
                return 'the scan tables are not ready; nothing was done';
            }
            $key = 'scan-cron-state-' . $what;
            $began = time();
            $save = function (array $state) use ($key, $began) {
                // NOT OVER A DISABLE THAT CAME AFTER THE PASS BEGAN (review
                // rv10a2-4). A disable that drops the tables empties this
                // cursor with them; a pass that read its census before the
                // drop wrote its own back over it. The marker is read here
                // every time, not every few seconds as `stopped` reads it,
                // since a save is the last thing a pass does.
                $at = $this->getSystemSetting(self::SCAN_DISABLED_AT);
                if (is_numeric($at) && (int) $at >= $began) return;
                // An idle pass ends where it began: no write then (FRM-11).
                $json = json_encode($state);
                if ($json === (string) $this->getSystemSetting($key)) return;
                $this->setSystemSetting($key, $json);
            };
            $sys = $this->scanSystemPolicy();
            $m = new Scan\ScanMaintenance(new Scan\ModuleDb($this), [
                'policy' => function ($pid) use ($sys) { return $this->scanPolicyOf($pid, $sys); },
                'log'    => function ($event, array $context) use ($what) {
                    $this->log($event, array_merge(['what' => (string) $what], $context));
                },
                'save'   => $save,
                'stopped' => $this->scanStopMarker($began),
                // A FRESH START FOR EVERY PROJECT (MEMO LIFETIME). The passes
                // build no ScanService: every statement goes through the store
                // or ScanRetention, which keep nothing between calls. What
                // this instance remembers is reset before each project's work.
                'enter'  => function ($pid) { $this->resetScanMemos(); },
            ]);
            $max = (is_array($cronInfo) && isset($cronInfo['cron_max_run_time']))
                ? (int) $cronInfo['cron_max_run_time'] : 0;
            $r = $work($m, $this->scanCronState($key),
                Scan\ScanMaintenance::budgetFor($max > 0 ? $max : self::SCAN_CRON_MAX_RUN_TIME));
            $save($r['state']);
            $out = $r['out'];
            // A pass that found nothing to do writes no row (FRM-11): the two
            // crons wrote 120 a day on an idle server, for ever. REDCap's own
            // cron history keeps the summary returned below for every pass.
            if (self::cronDidWork($out)) {
                $this->log('scan-cron', array_merge(['what' => (string) $what], $out));
            }
            $bits = [];
            foreach ($out as $k => $v) $bits[] = $k . '=' . $v;
            return $what . ': ' . implode(', ', $bits);
        } catch (\Throwable $e) {
            // Same posture as installScanSchema: a throw out of a cron is mailed
            // to administrators every tick and nobody can act on it. The class
            // and the redacted detail: the message can carry statement text.
            try {
                $this->log('scan-cron-failed', ['what' => (string) $what,
                    'error' => get_class($e), 'detail' => Scan\DbError::safe($e)]);
            } catch (\Throwable $ignored) {
                Faults::swallow($ignored, 'UniversalValidator::scanMaintenance');
            }
            return $what . ': failed, logged to the module log';
        }
    }

    /** The counts of a maintenance pass that say what it looked at, not what it did. */
    const CRON_VISIT_COUNTS = ['projects'];

    /**
     * Whether a maintenance pass's counts say it did anything: any count
     * above zero, or anything that is not a count. The counts of what it
     * only looked at (CRON_VISIT_COUNTS) do not make a pass worth a log row.
     */
    private static function cronDidWork(array $out)
    {
        foreach ($out as $k => $v) {
            if (in_array($k, self::CRON_VISIT_COUNTS, true)) continue;
            if (is_bool($v)) { if ($v) return true; continue; }
            if (is_numeric($v)) { if ((float) $v != 0.0) return true; continue; }
            if ($v !== null && $v !== '' && $v !== []) return true;
        }
        return false;
    }

    /** Seconds before a cron repeats a log line that says the same as its last. */
    const CRON_SAY_AGAIN_AFTER = 86400;

    /**
     * Whether a cron should write a line it writes on every pass while a
     * condition lasts: true when $text differs from what it last said under
     * $topic, or that was CRON_SAY_AGAIN_AFTER seconds ago. The memory is one
     * system setting per topic, written only when this answers true. When it
     * cannot be read or written the line is written, as before.
     */
    private function cronSaysAgain($topic, $text)
    {
        try {
            $key = 'cron-said-' . preg_replace('/[^a-z0-9-]/', '-', strtolower((string) $topic));
            $mark = hash('sha256', (string) $text);
            $now = time();
            $last = json_decode((string) $this->getSystemSetting($key), true);
            if (is_array($last) && isset($last[0], $last[1]) && $last[0] === $mark
                    && is_int($last[1]) && $now - $last[1] < self::CRON_SAY_AGAIN_AFTER && $last[1] <= $now) {
                return false;
            }
            $this->setSystemSetting($key, json_encode([$mark, $now]));
        } catch (\Throwable $e) {
            Faults::swallow($e, 'UniversalValidator::cronSaysAgain');
        }
        return true;
    }

    /**
     * The module log entries that say how the module ran, not what it found:
     * a cron pass, a skipped pass, a counter that could not be kept, a page
     * that got no transport, the places a request caught an exception.
     * pruneOperationalLog() removes those older than OPERATIONAL_LOG_DAYS.
     *
     * NEVER A FINDING. invalid-id-saved, uvalidate-justified,
     * uvalidate-not-evaluated, uvalidate-unconfigurable, uvalidate-audit-error,
     * the lookup-into-another-project lines and the scan's own audit entries
     * are the project's record of its data and are kept until an
     * administrator removes them; the audit also reads them back so that a
     * standing problem is logged once (loggedAlready).
     */
    const OPERATIONAL_LOG_MESSAGES = ['scan-cron', 'scan-cron-skipped', 'scan-cron-failed', 'scan-cron-state-unreadable',
        'uvalidate-faults', 'uvalidate-no-unique-transport', 'uvalidate-page-error', 'uv-throttle-storage-unavailable'];

    /** Days an operational entry is kept. */
    const OPERATIONAL_LOG_DAYS = 90;

    /** System setting, not in config.json: when pruneOperationalLog() last ran. */
    const LOG_PRUNED_AT = 'log-pruned-at';

    /**
     * Once a day, remove the operational entries (OPERATIONAL_LOG_MESSAGES)
     * older than OPERATIONAL_LOG_DAYS from the module log (FRM-11). Nothing
     * removed them before, so the log of a busy installation only grew.
     * Through the framework's removeLogs(), which only ever touches this
     * module's entries; where the framework has none, nothing is removed.
     * Never thrown: it runs inside a cron.
     *
     * @return ?bool true when a removal ran, false when it failed, null when it was not due
     */
    private function pruneOperationalLog()
    {
        try {
            $now = time();
            $last = $this->getSystemSetting(self::LOG_PRUNED_AT);
            if (is_numeric($last) && (int) $last <= $now && $now - (int) $last < 86400) return null;
            if (!is_callable([$this, 'removeLogs'])) return null;
            // The mark first: a removal that fails is tried again tomorrow, not every five minutes.
            $this->setSystemSetting(self::LOG_PRUNED_AT, (string) $now);
            $marks = implode(', ', array_fill(0, count(self::OPERATIONAL_LOG_MESSAGES), '?'));
            $before = date('Y-m-d H:i:s', $now - self::OPERATIONAL_LOG_DAYS * 86400);
            $this->removeLogs('message in (' . $marks . ') and timestamp < ?',
                array_merge(self::OPERATIONAL_LOG_MESSAGES, [$before]));
            return true;
        } catch (\Throwable $e) {
            Faults::swallow($e, 'UniversalValidator::pruneOperationalLog');
            return false;
        }
    }

    /**
     * cron_max_run_time when the framework hands the cron method no entry: the
     * shorter of the two this module declares, so the budget derived from it
     * fits either.
     */
    const SCAN_CRON_MAX_RUN_TIME = 300;

    /**
     * Show the "Validation scan" project link only to users who can already
     * see the whole design (design rights). The page re-checks; this only
     * governs the sidebar link.
     */
    public function redcap_module_link_check_display($project_id, $link)
    {
        return $this->currentUserDesigns() ? $link : null;
    }

    /**
     * Whether the signed-in user has design rights in this project; false
     * when that cannot be read. is_callable, not method_exists: the framework
     * serves some methods through __call().
     */
    private function currentUserDesigns()
    {
        try {
            $user = $this->getUser();
            return $user && is_callable([$user, 'hasDesignRights']) && $user->hasDesignRights();
        } catch (\Throwable $e) {
            return false;
        }
    }

    /** Longest value the report will carry. A report is not a second copy of the project. */
    const REPORT_VALUE_MAX = 120;
    /** What reportValue() shows in place of an identifier field's value. */
    const REPORT_REDACTED = '[identifier withheld]';

    // The Validation scan lives in php/ScanRuns.php (QUA-2).

    /**
     * New questions a signed-in caller of the live lookups (unique-check,
     * exists-check) may ask per minute and session, when the system setting
     * lookup-new-values-per-minute is blank (LiveLookups::signedInRateLimited).
     * A question the session asked before is not counted.
     */
    const THROTTLE_SIGNED_IN = 120;
    /** Seconds a question stays remembered as asked, and the most that are remembered. */
    const THROTTLE_SEEN_SECONDS = 600;
    const THROTTLE_SEEN_MAX = 400;

    /** Per-session window. Cheap, and keyed on something the caller controls. */
    const THROTTLE_SESSION = 30;

    /**
     * Per-project windows, which are keyed on something the caller does not.
     *
     * The sessionless cap is the older number and keeps its meaning: a
     * cookieless enumerator gets 600 a minute for the whole project, so a
     * six-digit space takes 1,000,000 / 600 minutes, about 28 hours. The
     * sessioned cap has to sit above what a busy public survey really spends -
     * tier 1 allows each session 30 a minute, so 600 would be twenty people
     * typing at once - while still being a bound rather than none. Only a
     * session with history spends it (SESSION_HISTORY).
     */
    const THROTTLE_PROJECT_ANON = 600;
    const THROTTLE_PROJECT_SESSIONED = 6000;
    /**
     * Sessionless checks one address may make on a project per minute
     * (LiveLookups::surveyAddressLimited, UNQ-4): half the project's
     * sessionless cap, so no single address can spend it.
     */
    const THROTTLE_ADDRESS = 300;
    /**
     * Rate buckets from this number up count by address: (minute mod 1024)
     * * 2^21 + 21 bits of a hash of the address. The tiers below count from
     * minute * RATE_TIERS, which stays under it for some seven centuries.
     */
    const ADDRESS_BUCKETS = 2147483648;
    /**
     * Seconds a session must have been checking before its checks count in the
     * sessioned bucket (UNQ-8). A fresh session costs nothing to make: a
     * caller who drops the cookie on every request got the 6,000 cap and
     * never met tier 1. Its first minute is charged to the 600 bucket.
     */
    const SESSION_HISTORY = 60;
    /**
     * Whole-field reads an unauthenticated @UVEXISTS caller may cause per
     * project per minute (surveyFullReadAllowed). Over it, a lookup that needs
     * one answers unknown, which a survey page shows as nothing.
     */
    const THROTTLE_SURVEY_FULL_READS = 60;
    /**
     * Rate-bucket tiers, interleaved in one bucket column: minute * RATE_TIERS
     * + tier. 0 = survey callers with no session, 1 = with a session, 2 =
     * whole-field reads for survey lookups; lookups in another project, counted
     * under that project's id: 3 = staff, 4 = survey callers, 5 = post-save
     * audits and scans (crossRateLimited). Raising the count moves every new
     * bucket number above every old one, so an upgrade never mixes the two.
     */
    const RATE_TIERS = 6;
    /**
     * Lookups in one project that survey callers of every project together may
     * make per minute (tier 4). Not a setting, for the reason
     * surveyRateLimited gives: a mistyped limit would switch off a control.
     */
    const THROTTLE_CROSS_SURVEY = 120;

    // The live lookups and their throttles live in php/LiveLookups.php (QUA-2).

    /**
     * A REDCap filterLogic that narrows a collision lookup to candidate matches,
     * so the live endpoint does not export the whole project on every call (F4).
     * Only values made of a safe character set (letters, digits, and the ID/date
     * punctuation . _ : / - and space) are inlined — anything that could break the
     * logic literal (a quote, a bracket, an operator) returns null and the caller
     * falls back to the full scan. Blank composite components are left
     * unconstrained (the exact PHP comparison still requires them blank). The
     * primary field is never blank (guarded in findCollision), so at least it is
     * always constrained. Returns null when nothing can be safely constrained.
     *
     * A clause compares as the rule does where REDCap can: a number in a
     * field that holds them ($marks 'point') unquoted, so REDCap compares it
     * by value; letters under a rule that ignores case ($fold) through
     * lower(). It can still miss a value Logic::lookupKey calls equal (a
     * saved value with spaces around it, a comma-decimal number written
     * another way), so a narrowed read settles only a hit: findCollision
     * confirms every miss with a full read. Whatever else a clause lets
     * through, the PHP comparison drops.
     *
     * $also are the other fields the primary value is looked for in
     * (@UVUNIQUE "also"): the value's clause becomes an OR over the primary
     * field and each of them, ANDed with the composite clauses as before.
     */
    private static function collisionFilterLogic(array $need, array $target, $fold = false, array $marks = [], array $also = [])
    {
        reset($need);
        $primary = current($need);
        $clauses = [];
        foreach ($need as $f) {
            $tv = isset($target[$f]) ? $target[$f] : '';
            if ($tv === '') continue;                                       // don't constrain a blank component
            // unsafe to inline -> full scan; D: a line break before the end does not pass (UNQ-10)
            if (!preg_match('/^[A-Za-z0-9 ._:\/-]+$/D', $tv)) return null;
            $slots = $f === $primary ? array_merge([$f], $also) : [$f];
            $any = [];
            foreach ($slots as $sf) $any[] = self::collisionClause($sf, $tv, $fold, isset($marks[$sf]) ? $marks[$sf] : null);
            $clauses[] = count($any) > 1 ? '(' . implode(' or ', $any) . ')' : $any[0];
        }
        return $clauses ? implode(' and ', $clauses) : null;
    }

    /** One collisionFilterLogic clause: field $f holds $tv, compared as the rule compares. */
    private static function collisionClause($f, $tv, $fold, $mark)
    {
        $n = $mark === 'point' ? Logic::numberKey($tv, 'point') : null;
        if ($n !== null) return '[' . $f . '] = ' . $n;
        if ($fold && preg_match('/[A-Za-z]/', $tv)) return 'lower([' . $f . "]) = '" . Logic::foldAscii($tv) . "'";
        return '[' . $f . "] = '" . $tv . "'";
    }

    /**
     * Scan every OTHER record for the candidate value(s). Values compare by
     * Logic::lookupKey, as @UVEXISTS compares them: trimmed, letter case
     * ignored unless $fold is false (the rule's caseSensitive), and numbers by
     * value in a field that holds them (numberMarkOf), on stored values
     * (dropdown/radio codes, canonical Y-M-D dates) on both sides. A blank
     * primary value never collides; composite "with" components match
     * blank-to-blank. Each
     * other record is compared as its MERGED contexts (base-event row + each
     * repeat instance), so a composite key that spans an event-level field and a
     * repeating-instrument field is matched exactly the way the Validation scan
     * matches it — the per-save audit and the scan can no longer disagree (H-03).
     * Scopes: project (default), event (same event only), dag (records in the
     * same Data Access Group). Under dag the group of the record being checked
     * is read before anything else (recordDagOf); a record not saved yet is
     * created in the acting user's group, or in none. Records in no group are
     * one group of their own (UNQ-1): they are compared with each other and
     * with nothing else, as README says and as @UVEXISTS does, in the live
     * check, the audit and the scan alike.
     * Returns null (no other record holds the value), ['record' => id,
     * 'dag' => nameOrNull, 'field' => the field it was found in], or false
     * when the lookup could not be settled: a read failed, the group could
     * not be told, or $mayFullRead refused the read.
     *
     * $also (@UVUNIQUE "also") are other fields the value is looked for in:
     * a value saved in the primary field OR in any of them, in another record,
     * collides. The composite "with" fields still have to match in the same
     * entry as the field the value was found in, and the record being checked
     * is still left out entirely: its own fields are compared by @UVASSERT.
     *
     * $mayFullRead (a survey's read budget) is asked once, before any read
     * but that of the lookup index: the read of the field in the data table,
     * and where that cannot be read the narrowed and the full export. A
     * narrowed miss is never final: the filter cannot see a saved value with
     * spaces around it, which the comparison here trims. A saved Missing
     * Data Code in the tagged field, or in an "also" field, is no duplicate
     * (the scan skips them too).
     *
     * NO READ OF A WHOLE FIELD ABOVE LIVE_WHOLE_READ_ROWS (UNQ-3). Every
     * caller is inside somebody's request: a person at a form, a survey
     * respondent, or the save that the audit follows. Where the lookup index
     * cannot answer for a field that large, the answer is false with
     * liveReadSkipped set: "could not check" live, "not checked" in the
     * audit, and the cron builds the index.
     */
    private function findCollision($pid, $field, array $with, $scope, array $values, $excludeRecord, $event_id, $groupId = null, $narrow = false, $fold = true, ?callable $mayFullRead = null, array $also = [])
    {
        $need = array_merge([$field], $with);
        $also = array_values(array_diff(array_unique($also), $need));
        $marks = $this->lookupMarks($pid, array_merge($need, $also));
        $codes = $this->missingDataCodes($pid);
        $target = [];
        $keys = [];
        foreach ($need as $f) {
            $target[$f] = isset($values[$f]) ? Logic::lookupTrim($values[$f]) : '';
            $keys[$f] = $target[$f] === '' ? '' : Logic::lookupKey($target[$f], $fold, $marks[$f]);
        }
        if ($target[$field] === '') return null;

        // The group to stay in under "dag": '' is the group of records in no
        // group, and a group whose name cannot be read is not that (UNQ-1).
        $currentDag = null;
        if ($scope === 'dag') {
            $rd = $this->recordDagOf($pid, $excludeRecord);
            if ($rd === false) return false;
            if ($rd['found']) {
                $currentDag = (string) $rd['dag'];
            } elseif ($groupId !== null && $groupId !== '') {
                $currentDag = ScanPageView::dagNameOf($groupId);
                if ($currentDag === null) return false;
            } else {
                $currentDag = '';
            }
        }

        $params = [
            'project_id'    => $pid,
            'return_format' => 'array',
            'fields'        => array_merge($need, $also),
            'exportDataAccessGroups' => true,
        ];
        if ($scope === 'event' && $event_id) $params['events'] = [$event_id];

        // The records that hold the value, from the lookup index or the data
        // table (UNQ-7, PRF-2): getData then builds those records only, and a
        // miss needs no export at all. [false] when neither can be read
        // ($via says which may be tried), and the export below answers.
        //
        // The table and the index are read by the module, so they name the
        // records of every Data Access Group. getData may leave out the ones
        // of other groups for a user who is in one (UNQ-2): a record it does
        // not hand back is compared from its rows in the data table
        // (collisionBeyondReach), so a value another site holds is a
        // duplicate here too, and that record is named to nobody.
        $fromTable = function ($via) use ($pid, $field, $need, $also, $target, $keys, $marks, $fold, $currentDag, $excludeRecord, $codes, $params, $scope, $event_id) {
            $eventOnly = ($scope === 'event' && $event_id) ? $event_id : null;
            $cand = $this->collisionCandidates($pid, $target[$field], array_merge([$field], $also), $marks, $fold,
                                               $excludeRecord, $eventOnly, $via, $codes);
            if ($cand === null) return [false];
            if (!$cand) return [true, null];
            $data = $this->dataWithGroups($params + ['records' => $cand], $scope === 'dag');
            if (!is_array($data)) return [true, false];
            $hit = self::collisionIn($data, $target, $keys, $marks, $fold, $currentDag, $excludeRecord, $codes, $also);
            if ($hit !== null) return [true, $hit];
            $seen = [];
            foreach ($data as $rec => $node) {
                if (is_array($node)) $seen[(string) $rec] = true;
            }
            $unseen = array_values(array_filter($cand, function ($r) use ($seen) { return !isset($seen[$r]); }));
            if (!$unseen) return [true, null];
            return [true, $this->collisionBeyondReach($pid, $unseen, $need, $also, $target, $keys, $marks, $fold, $currentDag, $codes, $eventOnly)];
        };
        // Where neither the table nor the index can be read, the exports
        // below are all there is, and for a user in a group they may hold
        // that group's records only. A miss is then not settled, except
        // under "dag", which looks in that one group anyway.
        $settle = function ($r) use ($pid, $scope, $groupId) {
            return ($r === null && $scope !== 'dag' && $this->callerInGroup($pid, $groupId)) ? false : $r;
        };
        // Signed-in callers and the save audit start there. A survey asks the
        // lookup index first, outside the read budget: it reads the records
        // it names, not the field. Where the index cannot answer, the budget
        // is asked before any other read is made for a survey (UNQ-5): the
        // narrowed read below ran first, 600 filtered exports a minute for
        // anyone with the link, and it now runs only where the data table
        // cannot be read at all.
        $t = $fromTable($mayFullRead === null ? 'any' : 'index');
        if ($t[0]) return $t[1];
        // A field too large to read whole inside a request (wholeFieldRecords):
        // not settled, and the exports below, which cost more than the read
        // left out, are not made either.
        if ($this->liveReadSkipped) return false;
        if ($mayFullRead !== null) {
            if (!call_user_func($mayFullRead)) return false;
            $t = $fromTable('table');
            if ($t[0]) return $t[1];
            if ($this->liveReadSkipped) return false;
        }

        // Live-endpoint amplification guard (F4): the no-auth path would otherwise
        // export the WHOLE project on every call. Narrow the read to candidate
        // matches with a filterLogic, so REDCap returns only the few records that
        // could collide. Best-effort — a value that cannot be safely inlined, or a
        // build that does not honor filterLogic, falls back to the full read. The
        // exact comparison below stays authoritative and the post-save audit (which
        // never narrows) is the correctness backstop, so this only ever saves work:
        // it can never turn a real duplicate into a missed save.
        // F4-DAG-01: dag scope did not narrow, because the group of the current
        // record was read from its node in the result, which a value-filtered
        // read leaves out. The group is now read on its own above, so dag scope
        // narrows like the others.
        //
        // Only a hit settles the lookup here; a miss falls through to the full
        // read (collisionFilterLogic says why).
        if ($narrow) {
            $fl = self::collisionFilterLogic($need, $target, $fold, $marks, $also);
            if ($fl !== null) {
                try {
                    $n = $this->dataWithGroups($params + ['filterLogic' => $fl], $scope === 'dag');
                    if (is_array($n)) {
                        $hit = self::collisionIn($n, $target, $keys, $marks, $fold, $currentDag, $excludeRecord, $codes, $also);
                        if ($hit !== null) return $hit;
                    }
                } catch (\Throwable $e) {
                    Faults::swallow($e, 'UniversalValidator::findCollision');
                    // filterLogic unsupported/malformed here — fall back below.
                }
            }
        }
        $shared = $this->sharedCollisionRead($params, $scope === 'dag');
        if ($shared !== null) {
            if ($shared === false) return false;
            return $settle($this->collisionInShared($shared, $target, $keys, $marks, $fold, $currentDag, $excludeRecord, $codes, $also));
        }
        $data = $this->dataWithGroups($params, $scope === 'dag');
        if (!is_array($data)) return false;
        return $settle(self::collisionIn($data, $target, $keys, $marks, $fold, $currentDag, $excludeRecord, $codes, $also));
    }

    /**
     * Whether the person this request acts for is in a Data Access Group, so
     * that REDCap::getData may hand back that group's records only. $groupId
     * is the group the framework named for the caller, when it named one. A
     * request with no user (a survey, a job) is in none; rights that cannot
     * be read count as in one, so nothing is called unused on a read that
     * may not have seen it.
     */
    private function callerInGroup($pid, $groupId = null)
    {
        if ($groupId !== null && $groupId !== '') return true;
        if ($this->currentUsername() === null) return false;
        $rights = $this->userRightsIn($pid);
        return $rights === null || $rights['group'] !== null;
    }

    /**
     * findCollision's answer over $records, which hold the value (the data
     * table or the lookup index named them) and which REDCap::getData did
     * not hand back: records of another Data Access Group than the user's,
     * or deleted a moment ago (UNQ-2). The same comparison (collisionIn),
     * over nodes built from their rows in the data table (FieldValues::
     * rowsOf), each with its group from its "__GROUPID__" row. A hit carries
     * 'beyond' => true: the record is one REDCap did not show this caller,
     * and the live answer names neither it nor the field the value is in.
     *
     * A rule with no "with" tests one value, so every row is a context of
     * its own. A composite key needs the entry each row belongs to: a row of
     * an instrument that repeats in its event, or of an event that repeats,
     * is an instance over the event's other rows, as getData arranges them.
     * False (not settled) when the rows, a group's name under "dag", or for
     * a composite key the repeating layout or the dictionary cannot be read.
     */
    private function collisionBeyondReach($pid, array $records, array $need, array $also, array $target, array $keys, array $marks, $fold, $currentDag, array $codes, $eventId)
    {
        $nodes = $this->beyondReachNodes($pid, $records, $need, $also, $currentDag, $eventId);
        if ($nodes === false) return false;
        if (!$nodes) return null;
        $hit = self::collisionIn($nodes, $target, $keys, $marks, $fold, $currentDag, null, $codes, $also);
        return $hit === null ? null : $hit + ['beyond' => true];
    }

    /**
     * The records of $records as getData would build them for findCollision
     * (collisionBeyondReach), from their rows of $need and $also in the data
     * table (in event $eventId when not null), each with its group from its
     * "__GROUPID__" row: record => node, a record with no such row left
     * out. False when the rows, a group's name under "dag" ($currentDag not
     * null), or for a composite key ($need has "with" fields) the repeating
     * layout or the dictionary cannot be read.
     *
     * @return array|false
     */
    private function beyondReachNodes($pid, array $records, array $need, array $also, $currentDag, $eventId)
    {
        $fv = $this->fieldValues();
        $rows = $fv->rowsOf($pid, array_merge($need, $also), $records, $eventId);
        if ($rows === null) return false;
        // A record with no row of the fields holds nothing: no group to read.
        if (!$rows) return [];
        $dagOf = $this->groupNamesOf($pid, $records);
        if ($dagOf === null) return false;
        // "record IN (...)" goes by the table's collation: only the records named count.
        $want = array_flip(array_map('strval', $records));
        foreach ($dagOf as $rec => $name) {
            if (isset($want[$rec]) && $name === null && $currentDag !== null) return false;
        }
        $composite = count($need) > 1;
        $rep = $composite ? $this->repeatingMap($pid) : null;
        // false is REDCap's answer for a project where nothing repeats:
        // every row is then its event's own row. Null is a read that failed.
        if ($rep === false) $rep = [];
        $dd = $composite ? $this->dataDictionary($pid) : null;
        if ($composite && (!is_array($rep) || !is_array($dd))) return false;
        $nodes = [];
        $n = 0;
        foreach ($rows as $r) {
            list($rec, $evt, $f, $v, $inst) = $r;
            if (!isset($want[$rec])) continue;
            $dag = isset($dagOf[$rec]) ? ['redcap_data_access_group' => $dagOf[$rec]] : [];
            if (!$composite) {
                $nodes[$rec]['repeat_instances'][$evt][''][++$n] = [$f => $v] + $dag;
                continue;
            }
            $bucket = self::repeatBucketOf($rep, $evt, isset($dd[$f]['form_name']) ? (string) $dd[$f]['form_name'] : '');
            if ($bucket === false) return false;
            if (!isset($nodes[$rec][$evt])) $nodes[$rec][$evt] = $dag;
            if ($bucket === null) $nodes[$rec][$evt][$f] = $v;
            else $nodes[$rec]['repeat_instances'][$evt][$bucket][$inst][$f] = $v;
        }
        return $nodes;
    }

    /**
     * Where getData puts a row of a field of $form in event $evt, by the
     * project's repeating map $rep (repeatingMap): null for the event's own
     * row, '' for an instance of an event that repeats as a whole, the form
     * name for an instance of an instrument that repeats there. False when
     * the field's form is not known and the event has repeating instruments.
     */
    private static function repeatBucketOf(array $rep, $evt, $form)
    {
        if (!isset($rep[$evt])) return null;
        $node = $rep[$evt];
        if (!is_array($node)) return '';
        foreach ($node as $name => $_) {
            if (!is_string($name) || $name === '') return '';
        }
        if (!$node) return null;
        if ($form === '') return false;
        return isset($node[$form]) ? $form : null;
    }

    /** Candidates a @UVUNIQUE "max" count asks for beyond the holders it still needs (countHolders). */
    const HOLDER_PAGE_SLACK = 16;
    /** Pages of one searched field a "max" count reads before it gives up (countHolders). */
    const HOLDER_PAGES = 10;
    /** Candidates, in multiples of unique-max-table-limit, a "max" count narrows to the stratum in the data table (countHolders). */
    const HOLDER_STRATUM_TIMES = 10;
    /** Default of the system setting unique-max-live-limit. */
    const UNIQUE_MAX_LIVE_LIMIT = 500;
    /** Default of the system setting unique-max-table-limit. */
    const UNIQUE_MAX_TABLE_LIMIT = 5000;

    /**
     * How many other records hold the value of a @UVUNIQUE rule with "max",
     * counted up to $max: that number, or a word for why it could not be
     * counted:
     *   'limit'  $max is above the live counting limit (unique-max-live-limit);
     *   'many'   no index could answer, and the count turned down
     *            unique-max-table-limit records of the data table without
     *            reaching $max, or the stratum had to be told among more
     *            than HOLDER_STRATUM_TIMES times that many;
     *   'budget'  a survey's read budget refused the data table read;
     *   'skipped' no index could answer, and the searched fields hold more
     *            than LIVE_WHOLE_READ_ROWS rows, which no request reads
     *            (wholeFieldRecords, UNQ-3);
     *   'unread'  a read failed (the rows of a record getData left out
     *            count only when fewer than $max holders were found), or the
     *            group could not be told.
     * The Validation scan counts every holder, so it decides what these leave.
     *
     * A holder is compared as findCollision compares a record (collisionIn,
     * one record at a time): the value in $field or one of $also, the "with"
     * values in the same entry, in scope, never the record being checked and
     * never by a Missing Data Code. A record counts once however many of its
     * entries or fields hold the value. A record getData leaves out (another
     * Data Access Group than the caller's, UNQ-2) is built from its rows in
     * the data table and compared the same way (beyondReachNodes), and is
     * never named.
     *
     * COST. The candidates come from the value index a page at a time, in
     * byte order: the field's own entry for a rule with no "with" and scope
     * project, else a composite entry keyed by the "with" values and the
     * event or group (LookupIndex::compositeCandidates), so the records of
     * another stratum are never read. A page asks for the holders still
     * needed plus HOLDER_PAGE_SLACK, and one getData of its records confirms
     * it. Only a stale key, a hash collision, a Missing Data Code or letter
     * case under caseSensitive (the index ignores case) turns a candidate
     * down, so a count usually reads about $max keys and $max records,
     * however many records hold the value. The pages past each searched
     * field's first share HOLDER_PAGES: when candidates that are turned down
     * fill them, the data table finishes the count.
     *
     * Without an index (turned off, not built yet, or a repeat setup that
     * cannot be read, which the composite entry needs) the records come from
     * the data table as findCollision reads them (collisionCandidates),
     * narrowed to the stratum there (holderStratum), and are confirmed in
     * chunks that double, so a count makes a few getData calls; a survey pays
     * for that read from its budget. That read costs what the field's rows
     * cost, which is why the index is there. Telling the stratum costs a read
     * of each candidate's "with" and group rows, so more than
     * HOLDER_STRATUM_TIMES times unique-max-table-limit candidates answer
     * 'many' before it.
     */
    private function countHolders($pid, $field, array $with, $scope, array $values, $excludeRecord, $event_id, $groupId, $max, $fold = true, ?callable $mayFullRead = null, array $also = [])
    {
        $max = (int) $max;
        if ($max > $this->uniqueMaxLimit('unique-max-live-limit', self::UNIQUE_MAX_LIVE_LIMIT)) return 'limit';
        $need = array_merge([$field], $with);
        $also = array_values(array_diff(array_unique($also), $need));
        $slots = array_merge([$field], $also);
        $marks = $this->lookupMarks($pid, array_merge($need, $also));
        $codes = $this->missingDataCodes($pid);
        $target = [];
        $keys = [];
        foreach ($need as $f) {
            $target[$f] = isset($values[$f]) ? Logic::lookupTrim($values[$f]) : '';
            $keys[$f] = $target[$f] === '' ? '' : Logic::lookupKey($target[$f], $fold, $marks[$f]);
        }
        if ($target[$field] === '') return 0;
        // With no event to stay in, "event" reads the project, as in findCollision.
        if ($scope === 'event' && !$event_id) $scope = 'project';

        // The group to stay in, as findCollision tells it, and its id, which
        // the composite entry is keyed by ('' for records in no group).
        $currentDag = null;
        $dagId = '';
        if ($scope === 'dag') {
            $rd = $this->recordDagOf($pid, $excludeRecord);
            if ($rd === false) return 'unread';
            if ($rd['found']) {
                $currentDag = (string) $rd['dag'];
            } elseif ($groupId !== null && $groupId !== '') {
                $currentDag = ScanPageView::dagNameOf($groupId);
                if ($currentDag === null) return 'unread';
            } else {
                $currentDag = '';
            }
            if ($currentDag !== '') {
                $dagId = $this->dagIdOf($currentDag);
                if ($dagId === null) return 'unread';
            }
        }

        $params = [
            'project_id'    => $pid,
            'return_format' => 'array',
            'fields'        => array_merge($need, $also),
            'exportDataAccessGroups' => true,
        ];
        if ($scope === 'event') $params['events'] = [$event_id];
        $skip = ($excludeRecord === null || $excludeRecord === '') ? null : (string) $excludeRecord;
        $eventId = $scope === 'event' ? $event_id : null;
        $held = [];
        $failed = false;
        // Confirm the records $recs, adding the ones that hold the value to
        // $held: null when done, else the word countHolders answers. A record
        // getData leaves out is built from the data table (beyondReachNodes);
        // a read of those rows that fails sets $failed, which matters only if
        // the records that could be read do not reach $max ($answer).
        $confirm = function (array $recs) use (&$held, &$failed, $pid, $params, $need, $target, $keys, $marks, $fold, $currentDag, $skip, $codes, $also, $eventId) {
            $ask = [];
            foreach ($recs as $r) {
                if ($r !== $skip && !isset($held[$r])) $ask[] = $r;
            }
            if (!$ask) return null;
            $data = $this->dataWithGroups($params + ['records' => $ask], $currentDag !== null);
            if (!is_array($data)) return 'unread';
            $seen = [];
            foreach ($data as $rec => $node) {
                if (!is_array($node)) continue;
                $seen[(string) $rec] = true;
                if (self::collisionIn([$rec => $node], $target, $keys, $marks, $fold, $currentDag, $skip, $codes, $also) !== null) {
                    $held[(string) $rec] = true;
                }
            }
            $unseen = [];
            foreach ($ask as $r) {
                if (!isset($seen[(string) $r])) $unseen[] = (string) $r;
            }
            if (!$unseen) return null;
            $nodes = $this->beyondReachNodes($pid, $unseen, $need, $also, $currentDag, $eventId);
            if ($nodes === false) {
                $failed = true;
                return null;
            }
            foreach ($nodes as $rec => $node) {
                if (self::collisionIn([$rec => $node], $target, $keys, $marks, $fold, $currentDag, $skip, $codes, $also) !== null) {
                    $held[(string) $rec] = true;
                }
            }
            return null;
        };
        $answer = function () use (&$held, &$failed, $max) {
            $n = count($held);
            if ($n >= $max) return $max;
            return $failed ? 'unread' : $n;
        };

        $idx = $this->lookupIndex();
        $composite = $with || $scope !== 'project';
        $rep = ($idx !== null && $composite) ? $this->compositeRepOf($pid, array_merge($slots, $with)) : null;
        if ($idx !== null && (!$composite || $rep !== null)) {
            $wv = [];
            foreach ($with as $w) $wv[$w] = $target[$w];
            $page = function ($s, $after, $limit) use ($idx, $pid, $composite, $rep, $with, $wv, $scope, $marks, $target, $field, $event_id, $dagId) {
                if (!$composite) return $idx->fieldCandidates($pid, $s, $marks[$s], $target[$field], $after, $limit);
                $parts = array_flip(array_merge([$s], $with));
                return $idx->compositeCandidates($pid,
                    ['slot' => $s, 'with' => $with, 'scope' => $scope,
                     'marks' => array_intersect_key($marks, $parts), 'rep' => array_intersect_key($rep, $parts)],
                    ['value' => $target[$field], 'with' => $wv, 'event' => (string) $event_id, 'dag' => $dagId],
                    $after, $limit);
            };
            // A page goes to getData only through the data table's rows of
            // the field (tableRecordsAmong, one read a page, as indexedRecords
            // filters findCollision's candidates): a stale key, a Missing Data
            // Code and, under caseSensitive, another letter case are turned
            // down there, so a page of them costs no record read. One more
            // query a page, which a page of keys the index has not dropped
            // pays back.
            $accept = self::candidateAccept($target[$field], $slots, $marks, $fold, $codes);
            $answered = true;
            $more = 0;
            foreach ($slots as $s) {
                $after = '';
                for ($n = 0; ; $n++) {
                    $want = $max - count($held);
                    if ($want <= 0) return $max;
                    // Past each field's first page, the pages share HOLDER_PAGES.
                    if ($n > 0 && ++$more > self::HOLDER_PAGES) { $answered = false; break 2; }
                    $limit = $want + self::HOLDER_PAGE_SLACK + ($skip === null ? 0 : 1);
                    $recs = $page($s, $after, $limit);
                    if ($recs === null) { $answered = false; break 2; }
                    $hold = $recs ? $this->tableRecordsAmong($pid, [$s], $eventId, $recs, $accept) : [];
                    // A failed read of the rows sends the page to getData as
                    // it is: the index and getData still count without the
                    // data table, as before the filter.
                    if ($hold === null) $hold = $recs;
                    if (($w = $confirm($hold)) !== null) return $w;
                    if (count($recs) < $limit) break;
                    $after = (string) end($recs);
                }
            }
            if ($answered) return $answer();
            // The index stopped answering part way, or its pages filled with
            // candidates that were turned down: the data table finishes the
            // count. The holders confirmed so far stay counted.
        }

        if ($mayFullRead !== null && !call_user_func($mayFullRead)) return 'budget';
        $cand = $this->collisionCandidates($pid, $target[$field], $slots, $marks, $fold, $skip, $eventId, 'table', $codes);
        if ($cand === null) return $this->liveReadSkipped ? 'skipped' : 'unread';
        $limit = $this->uniqueMaxLimit('unique-max-table-limit', self::UNIQUE_MAX_TABLE_LIMIT);
        // The stratum is told by a read of each candidate's rows, so it is
        // told among HOLDER_STRATUM_TIMES times the table limit at most.
        $narrows = $scope === 'dag';
        foreach ($with as $w) {
            if ($target[$w] !== '') $narrows = true;
        }
        if ($narrows && count($cand) > self::HOLDER_STRATUM_TIMES * $limit) return 'many';
        $cand = $this->holderStratum($pid, $cand, $with, $target, $marks, $fold, $scope, $dagId, $eventId);
        if ($cand === null) return 'unread';
        // Every candidate not counted yet is confirmed again below, and a
        // record the data table does not name holds nothing, so what the
        // index pages could not read is read here afresh.
        $failed = false;
        // Chunks that double: a few getData calls whatever the candidates,
        // and the count stops once $max hold the value.
        $size = $max + self::HOLDER_PAGE_SLACK;
        for ($at = 0, $all = count($cand); $at < $all; $size *= 2) {
            if ($at >= $limit) return 'many';
            $chunk = array_slice($cand, $at, min($size, $limit - $at));
            if (($w = $confirm($chunk)) !== null) return $w;
            if (count($held) >= $max) return $max;
            $at += count($chunk);
        }
        return $answer();
    }

    /**
     * The records of $recs with a row of $fields (in event $eventId when not
     * null) that $accept takes (Scan\FieldValues::recordsAmong), or null when
     * the table cannot be read. The table matches record names by its
     * collation, so a record it hands back is kept only when it was asked
     * for under that name: one in another letter case is another record.
     *
     * @return string[]|null
     */
    private function tableRecordsAmong($pid, array $fields, $eventId, array $recs, callable $accept)
    {
        $got = $this->fieldValues()->recordsAmong($pid, $fields, $eventId, $recs, $accept);
        if ($got === null) return null;
        $asked = array_flip($recs);
        return array_values(array_filter(array_map('strval', $got), function ($r) use ($asked) { return isset($asked[$r]); }));
    }

    /**
     * The records of $cand that can be in the checked record's stratum,
     * read from the data table: for each "with" field with a value, those
     * with a row of it that has the value's key (in event $eventId when not
     * null); under scope dag, those whose __GROUPID__ row is group $dagId, or
     * that have none when $dagId is '' (records in no group). A superset of
     * the records collisionIn counts, so a count with no index confirms the
     * records of its stratum, not every record that holds the value. Null
     * when the table cannot be read.
     *
     * @return string[]|null
     */
    private function holderStratum($pid, array $cand, array $with, array $target, array $marks, $fold, $scope, $dagId, $eventId)
    {
        foreach ($with as $w) {
            if (!$cand) return [];
            // A blank part matches a blank: a record with no row of it too.
            if ($target[$w] === '') continue;
            $mark = isset($marks[$w]) ? $marks[$w] : null;
            $key = Logic::lookupKey($target[$w], $fold, $mark);
            $cand = $this->tableRecordsAmong($pid, [$w], $eventId, $cand, function ($f, $v) use ($key, $fold, $mark) {
                return Logic::lookupKey(Logic::lookupTrim($v), $fold, $mark) === $key;
            });
            if ($cand === null) return null;
        }
        if ($scope !== 'dag' || !$cand) return $cand;
        $dagId = (string) $dagId;
        $grouped = $this->tableRecordsAmong($pid, ['__GROUPID__'], null, $cand, function ($f, $v) use ($dagId) {
            return $dagId === '' ? trim((string) $v) !== '' : trim((string) $v) === $dagId;
        });
        if ($grouped === null) return null;
        return $dagId === '' ? array_values(array_diff($cand, $grouped)) : $grouped;
    }

    /** What a countHolders() word means, for the person checking, or in the save audit's log ($audit). */
    private static function holderProblem($why, $audit = false)
    {
        switch ($why) {
            case 'limit': return $audit
                ? 'this limit is higher than the module counts when a record is saved; the Validation scan checks it'
                : 'this limit is higher than the module counts while you type; the Validation scan checks it';
            case 'many':  return 'the saved values could not be counted here; the Validation scan checks them';
            case 'budget': return 'too many checks in the last minute';
            case 'skipped': return self::LIVE_READ_SKIPPED_WHY;
            default:      return 'the saved values could not be counted just now';
        }
    }

    /** @var array system setting => its whole-number value, once read */
    private $uniqueMaxLimits = [];

    /** A @UVUNIQUE "max" limit from the system setting $key: a whole number of 1 or more, else $default. */
    private function uniqueMaxLimit($key, $default)
    {
        if (!array_key_exists($key, $this->uniqueMaxLimits)) {
            $v = null;
            try {
                $v = $this->getSystemSetting($key);
            } catch (\Throwable $e) {
                Faults::swallow($e, 'UniversalValidator::uniqueMaxLimit');
            }
            $v = is_scalar($v) ? trim((string) $v) : '';
            $this->uniqueMaxLimits[$key] = (ctype_digit($v) && strlen($v) <= 9 && (int) $v >= 1) ? (int) $v : (int) $default;
        }
        return $this->uniqueMaxLimits[$key];
    }

    /** The id of the Data Access Group named $name (its unique name), or null when it cannot be read. */
    private function dagIdOf($name)
    {
        try {
            $g = is_callable(['\REDCap', 'getGroupNames']) ? \REDCap::getGroupNames(true) : null;
        } catch (\Throwable $e) {
            Faults::swallow($e, 'UniversalValidator::dagIdOf');
            return null;
        }
        if (!is_array($g)) return null;
        foreach ($g as $id => $n) {
            if ((string) $n === (string) $name) return (string) $id;
        }
        return null;
    }

    /**
     * LookupIndex::compositeCandidates()'s 'rep' for $fields: field =>
     * [event id => bucket] for each event where the field repeats, its form
     * when the form repeats there, '' when the whole event does. The repeat
     * setup is read as repeatingLayout() reads it (repeatingMap): false,
     * REDCap's answer for a project where nothing repeats, gives no bucket.
     * Null when the repeat setup (a read that failed) or a field's form
     * cannot be read: the index keys an entry the way it is told, so it is
     * not asked then.
     */
    private function compositeRepOf($pid, array $fields)
    {
        $rep = $this->repeatingMap($pid);
        $dd = $this->dataDictionary($pid);
        if ($rep === null || !is_array($dd)) return null;
        $out = [];
        foreach ($fields as $f) {
            if (!isset($dd[$f]['form_name']) || (string) $dd[$f]['form_name'] === '') return null;
            $out[$f] = [];
        }
        foreach (is_array($rep) ? $rep : [] as $ev => $node) {
            $whole = !is_array($node);
            if (!$whole) {
                foreach ($node as $form => $_) {
                    if (!is_string($form) || $form === '') { $whole = true; break; }
                }
            }
            foreach ($fields as $f) {
                $form = (string) $dd[$f]['form_name'];
                if ($whole) $out[$f][(string) $ev] = '';
                elseif (isset($node[$form])) $out[$f][(string) $ev] = $form;
            }
        }
        return $out;
    }

    /**
     * The test a data table row ($f, $v) passes to name a candidate for
     * $value in $fields (Scan\FieldValues::recordsAmong): $v has the lookup
     * key of $value under $f's number mark ($marks), letter case folded when
     * $fold, and is not one of the Missing Data Codes $codes (a saved code is
     * no duplicate, collisionIn). Shared by collisionCandidates and the pages
     * of countHolders, so both turn down the same rows.
     */
    private static function candidateAccept($value, array $fields, array $marks, $fold, array $codes)
    {
        $keyOf = [];
        foreach ($fields as $f) $keyOf[$f] = Logic::lookupKey($value, $fold, isset($marks[$f]) ? $marks[$f] : null);
        return function ($f, $v) use ($keyOf, $value, $fold, $marks, $codes) {
            if (!isset($keyOf[$f])) return false;
            if ($v === $value) return !($codes && self::isMissingCode($v, $codes));
            $k = $keyOf[$f];
            // A text key is the trimmed, folded value: a shorter stored
            // value cannot reach it.
            if ($k[0] === '=' && strlen($v) < strlen($k) - 1) return false;
            if (Logic::lookupKey($v, $fold, isset($marks[$f]) ? $marks[$f] : null) !== $k) return false;
            return !($codes && self::isMissingCode(Logic::lookupTrim($v), $codes));
        };
    }

    /**
     * The records other than $excludeRecord with a row of $fields whose value
     * has the lookup key of $value under that field's number mark, and is
     * not one of the Missing Data Codes $codes (a value with the key of a
     * code under letter case, since $value itself is never a code); or null
     * when it cannot be read. A superset of the records collisionIn can
     * match: a context takes its values from these rows only.
     *
     * $via: 'any' asks the lookup index (Scan\LookupIndex) and then the whole
     * field in the data table (Scan\FieldValues); 'index' the index alone;
     * 'table' the data table alone. Both answer the same records.
     */
    private function collisionCandidates($pid, $value, array $fields, array $marks, $fold, $excludeRecord, $eventId, $via = 'any', array $codes = [])
    {
        $accept = self::candidateAccept($value, $fields, $marks, $fold, $codes);
        $this->liveReadSkipped = false;
        $recs = $via === 'table' ? null : $this->indexedRecords($pid, $fields, $marks, $value, $eventId, $accept);
        if ($recs === null && $via !== 'index') $recs = $this->wholeFieldRecords($pid, $fields, $eventId, $accept);
        if ($recs === null || $excludeRecord === null || $excludeRecord === '') return $recs;
        $skip = (string) $excludeRecord;
        return array_values(array_filter($recs, function ($r) use ($skip) { return $r !== $skip; }));
    }

    /**
     * The records of project $pid with a row of $field whose value an
     * @UVEXISTS lookup of $value matches (existsRowMatch: trimmed, letter case
     * ignored when $fold, numbers by value under $mark, a Missing Data Code
     * never), in event $event (null: any), less $skip; read from the data
     * table (Scan\FieldValues) or the lookup index, neither of which REDCap
     * confines to the user's Data Access Group. Null when neither can be
     * read; $via as for collisionCandidates.
     */
    private function existsCandidates($pid, $field, $value, $fold, $mark, array $codes, $event, $skip = null, $via = 'any')
    {
        $key = Logic::lookupKey($value, $fold, $mark);
        $accept = function ($f, $v) use ($value, $key, $fold, $mark, $codes) {
            if ($v === $value) return !($codes && self::isMissingCode($v, $codes));
            // A text key is the trimmed, folded value: a shorter stored
            // value cannot reach it.
            if ($key[0] === '=' && strlen($v) < strlen($key) - 1) return false;
            $t = Logic::lookupTrim($v);
            if ($codes && self::isMissingCode($t, $codes)) return false;
            return Logic::lookupKey($t, $fold, $mark) === $key;
        };
        $this->liveReadSkipped = false;
        $recs = $via === 'table' ? null : $this->indexedRecords($pid, [$field], [$field => $mark], $value, $event, $accept);
        if ($recs === null && $via !== 'index') $recs = $this->wholeFieldRecords($pid, [$field], $event, $accept);
        if ($recs === null || $skip === null || $skip === '') return $recs;
        $skip = (string) $skip;
        return array_values(array_filter($recs, function ($r) use ($skip) { return $r !== $skip; }));
    }

    /**
     * A field lookup (findExisting) answered from the records the data table
     * shows holding the value (existsCandidates), or null when the table
     * cannot be read and the caller reads as before (EXS-4, EXS-1).
     *
     * Only those records are exported, with the fields the rule tests, and
     * judged as the full read judged them, so the answer does not change.
     * No record holding the value is "not found": the table is not confined
     * to the caller's Data Access Group, so the miss needs no evidence of what
     * the read could see (existsMiss). A record the table names but getData
     * does not hand back is in another group (REDCap confined the read), or
     * went in between. For a rule that tests only the value, the table row is
     * the whole test, so the value is found there; the record is never named
     * to the caller (its group is not known here). A rule with "match",
     * "where" or "return" cannot be judged on a record it cannot read: the
     * answer is unknown. Under "scope":"dag" such a record is in another
     * group than the one the rule looks in, so it is left out.
     */
    private function existsFromTable($pid, array $spec, array $params, $scope, $dag, $prefer, $value, array $opts, $via = 'any')
    {
        $in = $spec['in'];
        // The record being edited stays a candidate (EXI-1): only its entry
        // on the page is left out, by existsMatchIn and existsHitsIn.
        $cands = $this->existsCandidates($pid, $in, $value, $spec['fold'], isset($spec['marks'][$in]) ? $spec['marks'][$in] : null,
            $spec['codes'], $spec['event'], null, $via);
        if ($cands === null) return null;
        $notFound = ['state' => 'not-found', 'record' => null, 'dag' => null];
        if (!$cands) return $notFound;
        // The candidates are read EXISTS_CANDIDATE_CHUNK records at a time,
        // and no further than the answer needs (EXI-9): a site code 5,000
        // records hold was 5,000 records exported for a rule the first one
        // settles. A rule that copies values reads on until two entries
        // disagree; a miss reads every candidate, a chunk in memory at a time.
        $filtered = false;
        $beyond = false;
        $unseen = false;
        $hits = [];
        $fallback = null;
        $read = 0;
        $plain = count($spec['target']) === 1 && $spec['where'] === null && !$spec['returns'];
        foreach (array_chunk($cands, self::EXISTS_CANDIDATE_CHUNK) as $chunk) {
            $data = $this->dataWithGroups($params + ['records' => $chunk], $scope === 'dag' || $spec['judgeIn'] !== null);
            if (!is_array($data)) return ['state' => 'unknown', 'record' => null, 'dag' => null];
            $read += count($chunk);
            foreach ($chunk as $rec) {
                if (!isset($data[$rec]) || !is_array($data[$rec])) { $unseen = true; break; }
            }
            if ($spec['returns']) {
                foreach (self::existsHitsIn($data, $spec, $scope, $dag, $filtered, $beyond) as $h) $hits[] = $h;
                if ($hits && isset(self::existsReturnOutcome($hits, $spec['returns'], $prefer)['returnConflict'])) break;
                continue;
            }
            $hit = self::existsMatchIn($data, $spec, $scope, $dag, $prefer, $filtered, $beyond);
            if ($hit !== null) {
                // In the caller's group (or the caller is in none): the one to show.
                if ($prefer === null || $hit['dag'] === $prefer) return ['state' => 'found'] + $hit;
                if ($fallback === null) $fallback = $hit;
            }
            // Found, but only outside the caller's group so far: a few more
            // records may hold one inside it that can be named, no more.
            if (($fallback !== null || ($plain && $unseen)) && $read >= self::EXISTS_PREFER_READS) break;
        }
        if ($hits) {
            $best = self::bestExistsHit($hits, $prefer);
            return ['state' => 'found', 'record' => $best['record'], 'dag' => $best['dag']]
                + self::existsReturnOutcome($hits, $spec['returns'], $prefer);
        }
        if ($fallback !== null) return ['state' => 'found'] + $fallback;
        // Saved in another group, where "match" and "where" are not judged (EXI-3).
        if ($beyond) return ['state' => 'unknown', 'record' => null, 'dag' => null, 'why' => self::EXISTS_BEYOND_GROUP_WHY];
        if ($unseen && $scope !== 'dag') return $this->existsUnseenAnswer($plain, $opts);
        // Another project, confined to the caller's group there: a record
        // not handed back may be one of that group that this project's
        // restrictions kept from the read. The export decides, with the
        // evidence it needs (existsMiss).
        if ($unseen && !empty($opts['foreign'])) return null;
        return self::existsFilteredMiss($notFound, $filtered);
    }

    /** Records one getData call reads of the candidates the data table names (existsFromTable). */
    const EXISTS_CANDIDATE_CHUNK = 200;
    /** Candidates read looking for a holder in the caller's own group, once one outside it is known. */
    const EXISTS_PREFER_READS = 1000;

    /**
     * The answer when the data table names a record that holds the value and
     * getData does not hand it back (existsFromTable, existsRecordFromTable).
     * For a caller in a Data Access Group that is a record of another group,
     * which REDCap confined the read to: a rule that tests only the value
     * ($plain) has its whole test in the table row, so the value is found,
     * and the record is never named. Any other rule cannot be judged on a
     * record it cannot read: unknown. For a caller in no group REDCap confines
     * nothing, so the row belongs to no record that can be read (a row left
     * behind, or a record deleted in between): unknown, never "found" in a
     * record staff would then be shown by name (EXI-13). A lookup in another
     * project keeps "found" for a plain rule: its read may be confined by
     * this project's restrictions, and the row is saved there.
     */
    private function existsUnseenAnswer($plain, array $opts)
    {
        $inGroup = isset($opts['callerDag']) && $opts['callerDag'] !== null;
        if ($plain && ($inGroup || !empty($opts['foreign']))) return ['state' => 'found', 'record' => null, 'dag' => false];
        return ['state' => 'unknown', 'record' => null, 'dag' => null,
                'why' => $inGroup ? self::EXISTS_BEYOND_GROUP_WHY : 'the saved values could not be read just now'];
    }

    /**
     * The records the lookup index names for $value in $fields, confirmed
     * against their rows in the data table with $accept; null when the index
     * cannot answer (Scan\LookupIndex) or is turned off, and the caller reads
     * the whole field instead. The confirmed list is the one the whole-field
     * read gives, restricted to records the index names, and the index names
     * every record that holds the value.
     */
    private function indexedRecords($pid, array $fields, array $marks, $value, $eventId, callable $accept)
    {
        $idx = $this->lookupIndex();
        if ($idx === null) return null;
        $fm = [];
        foreach ($fields as $f) $fm[(string) $f] = isset($marks[$f]) ? $marks[$f] : null;
        $cand = $idx->candidates($pid, $fm, $value);
        if ($cand === null) return null;
        return $this->fieldValues()->recordsAmong($pid, $fields, $eventId, $cand, $accept);
    }

    /**
     * The value index entries the live lookups of project $pid look in, by
     * the project each is in, for the cron to build before any lookup asks
     * (lookupPrebuild, Scan\LookupIndex::want): pid => ['fields' => field =>
     * number mark, 'defs' => composite definitions]. Made as the lookups
     * make them, from the same rules (getRules) and the same marks
     * (lookupMarks):
     * - @UVUNIQUE: the field and its "also" fields, each under its own mark
     *   (findCollision, collisionCandidates, and countHolders for a "max"
     *   rule); for a "max" rule keyed with other fields, its event or its
     *   group, one composite entry per searched field (countHolders);
     * - @UVEXISTS: the field it looks in, or the record ID field, in this
     *   project, or in the project it names when that project answers it
     *   (existsSpec, crossLookup, crossGate).
     * A rule with a configuration error asks nothing, as on the page. An
     * entry made here that a lookup would make otherwise costs a build, and
     * the lookup's spec wins (LookupIndex::want).
     *
     * @return array
     */
    private function lookupIndexWants($pid)
    {
        $pid = (int) $pid;
        $out = [];
        $plain = function ($p, array $fields) use (&$out) {
            $marks = $this->lookupMarks($p, $fields);
            foreach ($fields as $f) $out[(int) $p]['fields'][(string) $f] = $marks[$f];
        };
        foreach ($this->getRules($pid) as $r) {
            if (!is_array($r) || !empty($r['configError'])) continue;
            $fields = (isset($r['fields']) && is_array($r['fields'])) ? array_map('strval', $r['fields']) : [];
            foreach (self::uniqueVariants($r) as $v) {
                if (!is_array($v)) continue;
                $mode = ModeRegistry::modeOfType(isset($v['type']) ? $v['type'] : (isset($r['type']) ? $r['type'] : ''));
                if ($mode === 'unique') {
                    $with = (isset($v['uniqueWith']) && is_array($v['uniqueWith'])) ? $v['uniqueWith'] : [];
                    $alsoAll = (isset($v['uniqueAlso']) && is_array($v['uniqueAlso'])) ? $v['uniqueAlso'] : [];
                    $scope = isset($v['uniqueScope']) ? $v['uniqueScope'] : (isset($r['uniqueScope']) ? $r['uniqueScope'] : 'project');
                    $max = isset($v['uniqueMax']) ? (int) $v['uniqueMax'] : (isset($r['uniqueMax']) ? (int) $r['uniqueMax'] : 1);
                    $composite = $max > 1 && ($with || $scope !== 'project');
                    // Past the live limit a "max" lookup answers before any read.
                    if ($max > 1 && $max > $this->uniqueMaxLimit('unique-max-live-limit', self::UNIQUE_MAX_LIVE_LIMIT)) continue;
                    foreach ($fields as $field) {
                        // As countHolders and findCollision make them.
                        $need = array_merge([$field], $with);
                        $also = array_values(array_diff(array_unique($alsoAll), $need));
                        $slots = array_merge([$field], $also);
                        if (!$composite) {
                            $plain($pid, $slots);
                            continue;
                        }
                        $marks = $this->lookupMarks($pid, array_merge($need, $also));
                        $rep = $this->compositeRepOf($pid, array_merge($slots, $with));
                        if ($rep === null) continue;
                        foreach ($slots as $s) {
                            $parts = array_flip(array_merge([$s], $with));
                            $out[$pid]['defs'][] = ['slot' => $s, 'with' => $with, 'scope' => $scope,
                                'marks' => array_intersect_key($marks, $parts), 'rep' => array_intersect_key($rep, $parts)];
                        }
                    }
                } elseif ($mode === 'exists') {
                    $in = isset($v['existsIn']) ? (string) $v['existsIn'] : '';
                    if ($in === '') continue;
                    $p = $pid;
                    if (!empty($v['existsPid'])) {
                        $p = (int) $v['existsPid'];
                        if ($p <= 0 || $this->crossGate($pid, $v) === null) continue;
                    }
                    if ($in !== 'record') {
                        $plain($p, [$in]);
                        continue;
                    }
                    $pk = $this->recordIdFieldOf($p);
                    if ($pk !== '') $plain($p, [$pk]);
                }
            }
        }
        return $out;
    }

    /** @var Scan\LookupIndex|false|null false when turned off */
    private $lookupIndexer = null;

    /** System setting, not in config.json: when uvLookupIndexCron() last ran. */
    const LOOKUP_CRON_AT = 'lookup-index-cron-at';

    /** The lookup index, or null when an administrator turned it off. */
    private function lookupIndex()
    {
        if ($this->lookupIndexer === null) {
            $off = false;
            $cronAt = 0;
            try {
                $off = (bool) $this->getSystemSetting('lookup-index-system-off');
                $cronAt = (int) $this->getSystemSetting(self::LOOKUP_CRON_AT);
            } catch (\Throwable $e) {
                Faults::swallow($e, 'UniversalValidator::lookupIndex');
            }
            // The keys are hashed with the module's secret (FRM-7); without
            // one the index answers nothing and the lookups read the data table.
            $this->lookupIndexer = $off ? false : new Scan\LookupIndex($this, ['cronAt' => $cronAt, 'keySecret' => $this->hmacKey()]);
        }
        return $this->lookupIndexer === false ? null : $this->lookupIndexer;
    }

    /** @var Scan\FieldValues|null */
    private $fieldValuesReader = null;

    private function fieldValues()
    {
        if ($this->fieldValuesReader === null) $this->fieldValuesReader = new Scan\FieldValues($this);
        return $this->fieldValuesReader;
    }

    /**
     * Rows of the searched fields above which no lookup reads the whole
     * field when the value index cannot answer (UNQ-3): the read takes
     * seconds at this size and 33 to 39 s at 400,000 rows, inside the request
     * of a person at a form, of a survey respondent, or of the save the audit
     * follows. The live lookup answers "could not check" at once and the
     * audit logs the field as not checked; the cron builds the index
     * (uvLookupIndexCron), and the Validation scan reads in full as before.
     * With the index turned off there is no other way to answer, so such a
     * field is checked by the scan only.
     */
    const LIVE_WHOLE_READ_ROWS = 50000;
    /** What such a lookup tells the person. */
    const LIVE_READ_SKIPPED_WHY = 'the lookup for this field is still being prepared';
    /** What the save audit logs for a field it left unchecked for that reason; why the index did not answer follows. */
    const AUDIT_READ_SKIPPED_WHY = 'the field holds more saved values than a save may read, and its value index could not answer';
    /** @var bool the last lookup left a whole-field read out (wholeFieldRecords) */
    private $liveReadSkipped = false;

    /** AUDIT_READ_SKIPPED_WHY with the index's reason (LookupIndex::lastProblem). */
    private function auditReadSkippedWhy()
    {
        $idx = $this->lookupIndex();
        $why = $idx === null ? 'off' : (is_callable([$idx, 'lastProblem']) ? $idx->lastProblem() : null);
        return self::AUDIT_READ_SKIPPED_WHY . ($why === null ? '' : ' (' . self::lookupIndexProblem($why) . ')')
            . ' - field not checked';
    }

    /**
     * FieldValues::recordsWhere(), which reads every row of $fields; null,
     * with liveReadSkipped set, when that is more than LIVE_WHOLE_READ_ROWS
     * rows. One bounded count through the (project_id, field_name) index
     * decides (FieldValues::moreRowsThan). A count that cannot be made is a
     * table that cannot be read, which recordsWhere answers with null too.
     */
    private function wholeFieldRecords($pid, array $fields, $eventId, callable $accept)
    {
        if ($this->fieldValues()->moreRowsThan($pid, $fields, self::LIVE_WHOLE_READ_ROWS) === true) {
            $this->liveReadSkipped = true;
            return null;
        }
        return $this->fieldValues()->recordsWhere($pid, $fields, $eventId, $accept);
    }

    /**
     * The save audit's shared read for $params (PRF-1): the event filter it
     * belongs to, or false when that read failed, or with $must when the
     * records' groups could not be read (dataWithGroups). Null outside the audit, or
     * for fields the audit did not plan, and the caller reads on its own.
     *
     * In the save audit (beginUniqueAudit) every unique rule of the save
     * shares one read per event filter, of the union of their fields, and a
     * rule compares only the records that hold its value (collisionInShared).
     * Before, every unique field of a save exported the whole project again
     * and built every record's contexts.
     */
    private function sharedCollisionRead(array $params, $must = false)
    {
        $plan = $this->uniqueAuditPlan;
        if ($plan === null || (int) $plan['pid'] !== (int) $params['project_id']) return null;
        $ek = isset($params['events']) ? implode(',', $params['events']) : '*';
        $union = isset($plan['fields'][$ek]) ? $plan['fields'][$ek] : [];
        if (array_diff($params['fields'], $union)) return null;
        if (!array_key_exists($ek, $this->uniqueAuditReads)) {
            $data = $this->dataWithGroups(['fields' => $union] + $params, false, $told);
            if (!is_array($data)) {
                $this->uniqueAuditReads[$ek] = false;
            } else {
                $recs = [];
                foreach ($data as $rec => $node) {
                    if (is_array($node)) $recs[] = [(string) $rec, $node];
                }
                $this->uniqueAuditReads[$ek] = ['records' => $recs, 'told' => $told];
            }
        }
        $read = $this->uniqueAuditReads[$ek];
        return ($read === false || ($must && !$read['told'])) ? false : $ek;
    }

    /**
     * collisionIn over the shared read $ek: the same answer, the same first
     * match in record order. One pass over each searched field's values finds
     * the records that hold the value's key, and collisionIn compares only
     * those, so no per-record context is built for the others.
     */
    private function collisionInShared($ek, array $target, array $keys, array $marks, $fold, $currentDag, $excludeRecord, array $codes = [], array $also = [])
    {
        reset($target);
        $primary = key($target);
        $records = $this->uniqueAuditReads[$ek]['records'];
        $hits = [];
        foreach (array_merge([$primary], $also) as $f) {
            $mark = isset($marks[$f]) ? $marks[$f] : null;
            $key = Logic::lookupKey($target[$primary], $fold, $mark);
            foreach ($records as $ord => $r) {
                if (isset($hits[$ord])) continue;
                foreach (self::contextValuesOf($r[1], $f) as $v) {
                    if ($v === null || is_array($v)) continue;
                    $rv = Logic::lookupTrim($v);
                    if ($rv !== '' && Logic::lookupKey($rv, $fold, $mark) === $key) { $hits[$ord] = true; break; }
                }
            }
        }
        if (!$hits) return null;
        ksort($hits);
        $subset = [];
        foreach (array_keys($hits) as $o) $subset[$records[$o][0]] = $records[$o][1];
        return self::collisionIn($subset, $target, $keys, $marks, $fold, $currentDag, $excludeRecord, $codes, $also);
    }

    /**
     * The value of $f in each context recordContexts($node) gives, in the
     * same order, without building the contexts: a repeat instance holds its
     * own non-blank value, or else its event's.
     */
    private static function contextValuesOf(array $node, $f)
    {
        $out = [];
        foreach ($node as $k => $row) {
            if ($k === 'repeat_instances' || !is_array($row)) continue;
            $out[] = (isset($row[$f]) && $row[$f] !== '') ? $row[$f] : null;
        }
        if (isset($node['repeat_instances']) && is_array($node['repeat_instances'])) {
            foreach ($node['repeat_instances'] as $evt => $byInstr) {
                if (!is_array($byInstr)) continue;
                $base = (isset($node[$evt]) && is_array($node[$evt]) && isset($node[$evt][$f]) && $node[$evt][$f] !== '') ? $node[$evt][$f] : null;
                foreach ($byInstr as $byInst) {
                    if (!is_array($byInst)) continue;
                    foreach ($byInst as $row) {
                        if (!is_array($row)) continue;
                        $out[] = (isset($row[$f]) && $row[$f] !== '') ? $row[$f] : $base;
                    }
                }
            }
        }
        return $out;
    }

    /** @var array|null pid and event filter => fields the save's unique rules read (sharedCollisionRead) */
    private $uniqueAuditPlan = null;
    /** @var array event filter => the shared read of this save's audit, prepared, or false when it failed */
    private $uniqueAuditReads = [];


    /**
     * Start sharing the full reads of the unique rules among $rules for one
     * save of a record in $pid on $event_id. endUniqueAudit() drops them.
     */
    private function beginUniqueAudit(array $rules, $pid, $event_id)
    {
        $fields = [];
        foreach ($rules as $r) {
            if (!empty($r['configError']) || ModeRegistry::modeOfType(isset($r['type']) ? $r['type'] : '') !== 'unique') continue;
            foreach (self::uniqueVariants($r) as $v) {
                // A "max" rule counts its holders from the index (countHolders),
                // never from the shared read.
                if (isset($v['uniqueMax']) && (int) $v['uniqueMax'] > 1) continue;
                $scope = isset($v['uniqueScope']) ? $v['uniqueScope'] : (isset($r['uniqueScope']) ? $r['uniqueScope'] : 'project');
                $ek = ($scope === 'event' && $event_id) ? (string) $event_id : '*';
                $with = (isset($v['uniqueWith']) && is_array($v['uniqueWith'])) ? $v['uniqueWith'] : [];
                $also = (isset($v['uniqueAlso']) && is_array($v['uniqueAlso'])) ? $v['uniqueAlso'] : [];
                foreach (array_merge($r['fields'], $with, $also) as $f) $fields[$ek][(string) $f] = true;
            }
        }
        $this->uniqueAuditReads = [];
        $this->uniqueAuditPlan = $fields ? ['pid' => (int) $pid, 'fields' => array_map('array_keys', $fields)] : null;
    }

    private function endUniqueAudit()
    {
        $this->uniqueAuditPlan = null;
        $this->uniqueAuditReads = [];
    }

    /**
     * findCollision's comparison over one exported data set: the colliding
     * ['record','dag','field'], or null. The primary value is looked for in
     * the primary field and then in each of $also, keyed with that field's
     * own number mark; the composite components must match in the same
     * merged context either way. $currentDag is the group to stay in ('' for
     * records in no group), or null when the scope is not "dag".
     */
    private static function collisionIn(array $data, array $target, array $keys, array $marks, $fold, $currentDag, $excludeRecord, array $codes = [], array $also = [])
    {
        reset($target);
        $primary = key($target);
        $slots = [$primary => $keys[$primary]];
        foreach ($also as $a) {
            $slots[$a] = Logic::lookupKey($target[$primary], $fold, isset($marks[$a]) ? $marks[$a] : null);
        }

        foreach ($data as $rec => $node) {
            if ($excludeRecord !== null && $excludeRecord !== '' && (string) $rec === (string) $excludeRecord) continue;
            if (!is_array($node)) continue;
            $dag = self::dagOfRecordNode($node);
            if ($currentDag !== null && (string) $dag !== $currentDag) continue;
            // Compare against MERGED contexts (base event row + each repeat
            // instance), not raw rows, so a composite spanning an event field and a
            // repeat-instrument field is detected — the same view the scan uses (H-03).
            foreach (self::recordContexts($node) as $ctx) {
                $row = $ctx['values'];
                $match = true;
                foreach ($target as $f => $tv) {
                    if ($f === $primary) continue;
                    $rv = (isset($row[$f]) && !is_array($row[$f])) ? Logic::lookupTrim($row[$f]) : '';
                    // A blank component's key is '', which no lookupKey equals, so it
                    // matches only a blank stored value (the line below).
                    if ($rv === $tv) continue;
                    if (Logic::lookupKey($rv, $fold, $marks[$f]) !== $keys[$f]) { $match = false; break; }
                }
                if (!$match) continue;
                foreach ($slots as $f => $key) {
                    $rv = (isset($row[$f]) && !is_array($row[$f])) ? Logic::lookupTrim($row[$f]) : '';
                    if ($rv === '' || ($codes && self::isMissingCode($rv, $codes))) continue;
                    if ($rv === $target[$primary] || Logic::lookupKey($rv, $fold, isset($marks[$f]) ? $marks[$f] : null) === $key) {
                        return ['record' => (string) $rec, 'dag' => $dag, 'field' => (string) $f];
                    }
                }
            }
        }
        return null;
    }

    /** Every data row of one record node: plain event rows + repeat instances. */
    private static function rowNodes(array $recordNode)
    {
        $rows = [];
        foreach ($recordNode as $k => $node) {
            if ($k === 'repeat_instances') {
                if (!is_array($node)) continue;
                foreach ($node as $byInstr) {
                    if (!is_array($byInstr)) continue;
                    foreach ($byInstr as $byInst) {
                        if (!is_array($byInst)) continue;
                        foreach ($byInst as $row) {
                            if (is_array($row)) $rows[] = $row;
                        }
                    }
                }
            } elseif (is_array($node)) {
                $rows[] = $node;
            }
        }
        return $rows;
    }

    /** The exported DAG unique name of a record node, or null. */
    private static function dagOfRecordNode(array $recordNode)
    {
        foreach (self::rowNodes($recordNode) as $row) {
            if (isset($row['redcap_data_access_group']) && !is_array($row['redcap_data_access_group'])
                && $row['redcap_data_access_group'] !== '') {
                return (string) $row['redcap_data_access_group'];
            }
        }
        return null;
    }

    // dagNameOf() USED TO LIVE HERE, as a byte-for-byte copy of the six lines
    // inside ScanPageView::scanScope(). Two copies of one lookup is two chances
    // for one of them to drift, and the axis defect this release fixes is
    // precisely that shape one layer up. It is now
    // ScanPageView::dagNameOf(), which the page, this file's live unique-check
    // endpoint and the legacy scan the suites run (tests/support/scan_facade.php)
    // all call.

    // -- server-side value read --------------------------------------------

    /**
     * Read the configured fields for one record, scoped to the event and repeat
     * instance that were actually saved. Handles both the classic
     * [record][event][field] layout and the
     * [record]['repeat_instances'][event][instrument|''][instance][field] layout
     * of repeating instruments/events, so the audit checks the saved value rather
     * than a stale value from a different instance (UV-004).
     *
     * Event scoping is strict: when the hook supplied an event ID, only that
     * event's node is read — a value from another event must never be validated
     * (or logged) as this event's value (COR-001). The whole-record scan runs
     * ONLY when no event ID was supplied at all.
     *
     * Returns a map of field => string value (only fields that had a value).
     */
    private function readValues($project_id, $record, array $fields, $event_id, $instrument, $repeat_instance, $keepArrays = false, ?array &$resolution = null)
    {
        // THREE-STATE RESOLUTION (1.6.0). $resolution, when the caller passes
        // it, reports for every requested field exactly one of:
        //   'ok'        - located in a node this context may read (value may be
        //                 empty; a saved blank IS a value and folds as '')
        //   'missing'   - the read succeeded but the field was not present in
        //                 any node scoped to this record/event/instance. That
        //                 covers a field collected only on ANOTHER event.
        //   'ambiguous' - the field lives in a repeating instrument OTHER than
        //                 the one being rendered/saved, so which instance pairs
        //                 with this one is undefined (see below).
        //   'unreadable'- the read itself failed or came back malformed.
        //
        // Callers must treat anything other than 'ok' as "no answer" and refuse
        // to validate on it. Before 1.6.0 all four collapsed to "absent from the
        // map", which Logic::operandValue then rendered as '' — so a failed
        // read, an off-event field and a cross-repeat reference were all
        // indistinguishable from a genuine blank, and the module confidently
        // validated against a value it had never read (H-01/H-04/M-01).
        $resolution = [];
        if (!$fields) return [];
        // Default 'ok'. In REDCap a blank field is simply ABSENT from getData
        // output, so absence must NOT by itself mean unresolvable - that would
        // defer every legitimately empty reference. Only a positively
        // established problem downgrades a field.
        foreach ($fields as $f) $resolution[$f] = 'ok';

        // Ask for the RECORD ID field alongside the requested ones. REDCap omits
        // a blank field from getData output, so a record whose every REQUESTED
        // field is blank comes back with no node at all — indistinguishable, from
        // the outside, from a read that failed. The record id is stored for every
        // existing record and is never blank, so requesting it turns "did this
        // read work" into a positive fact instead of an inference (H-06).
        // It also keeps the repeat_instances buckets in the result, which is what
        // resolveOne() needs to tell a genuine blank from a value on another
        // repeating instrument — without them an all-blank read would resolve
        // 'ok' where it should be 'ambiguous'.
        // $fields is deliberately NOT widened: it keys $resolution and the value
        // map, and the caller asked about its own fields only.
        $pk = $this->recordIdFieldOf($project_id);   // '' when unknown; the guard below still holds
        $readFields = $fields;
        if ($pk !== '' && !in_array($pk, $readFields, true)) $readFields[] = $pk;

        $params = [
            'project_id'    => $project_id,
            'return_format' => 'array',
            'records'       => [$record],
            'fields'        => $readFields,
        ];
        if ($event_id) $params['events'] = [$event_id];
        // A throw is deliberately NOT caught here: redcap_save_record's outer
        // handler turns it into a visible audit-error log entry, and
        // foldRuleConditions marks every field 'unreadable' in its own catch.
        $data = \REDCap::getData($params);
        // A non-array result, or a record node that is not an array, is a failed
        // read — NOT an empty record. Both used to return [] indistinguishably.
        if (!is_array($data)) {
            foreach ($fields as $f) $resolution[$f] = 'unreadable';
            return [];
        }
        // The record is not in the result. That is TWO different situations, and
        // collapsing them switched working rules off (H-06): an EMPTY result means
        // REDCap holds nothing for this record — every requested field is simply
        // blank, which is an answer — whereas a result carrying OTHER records but
        // not the one asked for is anomalous and must not be read as blank.
        //
        // This is the same principle the per-field default above rests on, applied
        // one level up: absence is not, by itself, a failed read. Getting it wrong
        // here deferred every rule on a form whose referenced fields were all still
        // empty — telling the user "reading its saved value failed" when nothing had
        // failed, and silently demoting a blockSave:"hard" rule to advisory on
        // exactly the pass where the field is first filled in.
        if (!isset($data[$record])) {
            // nothing stored for this record: all blank, all 'ok' -- unless the save
            // audit is checking it, when REDCap has just written it (savedRecordUnseen)
            if (!$data && !$this->savedRecordUnseen($project_id, $record)) return [];
            foreach ($fields as $f) $resolution[$f] = 'unreadable';
            return [];
        }
        if (!is_array($data[$record])) {
            foreach ($fields as $f) $resolution[$f] = 'unreadable';   // malformed node
            return [];
        }
        $rec = $data[$record];

        // field => the instrument that owns it, so a reference is resolved
        // through ITS OWN form rather than through whichever form happens to be
        // rendering. Unknown dictionary => no map; every repeat bucket other
        // than the rendered one is then treated as ambiguous, which is the
        // conservative direction.
        $formOf = [];
        $dd = $this->dataDictionary($project_id);
        if ($dd) {
            foreach ($fields as $f) {
                if (isset($dd[$f]['form_name'])) $formOf[$f] = $dd[$f]['form_name'];
            }
        }

        // Which forms this event actually collects. A reference to a field on a
        // form NOT designated for this event can never be read here, so it is
        // 'missing' (M-01) - that is a positive fact from the project's
        // instrument-event mapping, unlike mere absence from the data, which is
        // just a blank. NULL when the mapping cannot be established (classic
        // projects, or an API that is unavailable): we then never claim
        // 'missing', which fails open to pre-1.6.0 behaviour rather than
        // deferring rules wrongly.
        $eventForms = $this->formsForEvent($project_id, $event_id);
        if ($eventForms !== null) {
            foreach ($fields as $f) {
                if (!isset($formOf[$f])) continue;
                if (!isset($eventForms[$formOf[$f]])) $resolution[$f] = 'missing';
            }
        }

        $inst = (int) ($repeat_instance ?: 1);
        $byEvent = null;
        if (isset($rec['repeat_instances']) && is_array($rec['repeat_instances'])) {
            $ri = $rec['repeat_instances'];
            if ($event_id && isset($ri[$event_id])) $byEvent = $ri[$event_id];
            elseif (!$event_id && count($ri)) $byEvent = reset($ri);
            if (!is_array($byEvent)) $byEvent = null;
        }
        $repeating = $this->repeatingFormsForEvent($project_id, $event_id, array_values($formOf));

        $out = [];
        foreach ($fields as $f) {
            if ($resolution[$f] === 'missing') continue;   // not collected here at all
            $r = self::resolveOne($f, $rec, $byEvent, $formOf, $repeating, $event_id, $instrument, $inst);
            $resolution[$f] = $r['state'];
            if ($r['state'] !== 'ok') continue;
            $val = $r['value'];
            if ($val !== null && $val !== '') {
                if (is_array($val)) {
                    // Checkbox fields arrive as code => '0'/'1' maps. Kept only
                    // when the caller asked for them ("when" refs); validated
                    // fields are Text/Notes, so an array can never reach the
                    // per-field audit loop.
                    if ($keepArrays) $out[$f] = $val;
                } else {
                    $out[$f] = is_string($val) ? $val : (string) $val;
                }
            }
        }
        return $out;
    }

    /**
     * THE resolver. One field, one context => ['state' => ok|ambiguous, 'value' => mixed].
     *
     * This is deliberately the ONLY place that decides where a referenced value
     * lives. Before it existed, the form hooks, the save audit and the
     * Validation scan each worked it out separately and disagreed: the scan
     * reported a hard violation for data the save path called unconfigurable,
     * and neither noticed a value on a different repeating instrument when that
     * value happened to be blank.
     *
     * Ownership comes from METADATA, never from whether a value happens to be
     * present. REDCap omits blank fields from getData output entirely, so
     * "the field's key is in this repeat row" answers "does it have a value",
     * not "does it live here" — reading ownership off that made a blank field
     * on another repeating instrument look like a resolved blank and produced a
     * false violation (H-02). Ownership is taken from the data dictionary
     * (which form owns the field) plus whether that form repeats in this event;
     * the repeat BUCKET's existence is the fallback signal when the repeat
     * metadata API is unavailable, because a bucket exists as soon as the form
     * has any instance, whatever the field values are.
     *
     * $byEvent is the repeat_instances node for this event: keys are instrument
     * names, plus "" for a repeating EVENT, where every form shares the
     * instance and nothing is ambiguous.
     */
    private static function resolveOne($f, array $rec, $byEvent, array $formOf, $repeating, $event_id, $instrument, $inst)
    {
        $own = isset($formOf[$f]) ? $formOf[$f] : null;

        // Repeating EVENT bucket: shared by every form in the event.
        if (is_array($byEvent) && isset($byEvent[''][$inst]) && is_array($byEvent[''][$inst])
            && array_key_exists($f, $byEvent[''][$inst])) {
            return ['state' => 'ok', 'value' => $byEvent[''][$inst][$f]];
        }

        // Does the field's own form repeat here? Metadata first; bucket
        // presence as the fallback (a bucket exists per FORM, independent of
        // whether any particular field in it has a value).
        // The two signals are OR-ed, not ranked. Metadata sees a repeating form
        // that has no instances yet, which bucket presence cannot; an existing
        // bucket is direct evidence of repeating even if the metadata call is
        // stale, unavailable, or answers for the wrong event. Either one saying
        // "repeats" is enough to refuse the pairing, which is the safe
        // direction: the cost of a false "repeats" is a deferred rule with a
        // stated reason, the cost of a false "does not" is a wrong verdict.
        $ownRepeats = null;
        if ($own !== null) {
            $byMeta   = is_array($repeating) ? isset($repeating[$own]) : null;
            $byBucket = is_array($byEvent) ? array_key_exists($own, $byEvent) : null;
            if ($byMeta === true || $byBucket === true) $ownRepeats = true;
            elseif ($byMeta === false || $byBucket === false) $ownRepeats = false;
        }
        // A repeating EVENT makes every form in it instance-scoped and aligned.
        $eventRepeats = is_array($byEvent) && array_key_exists('', $byEvent);

        if ($own !== null && $ownRepeats === true && !$eventRepeats) {
            if ($own !== $instrument) {
                // Instance N of one repeating form has no defined counterpart in
                // another. REDCap itself needs [instrument][instance] smart
                // variables to cross that boundary, so refuse rather than guess
                // — whether or not the field happens to hold a value.
                return ['state' => 'ambiguous', 'value' => null];
            }
            if (is_array($byEvent) && isset($byEvent[$own][$inst]) && is_array($byEvent[$own][$inst])
                && array_key_exists($f, $byEvent[$own][$inst])) {
                return ['state' => 'ok', 'value' => $byEvent[$own][$inst][$f]];
            }
            return ['state' => 'ok', 'value' => null];   // this instance, genuinely blank
        }

        // Non-repeating owner (or owner unknown): the event's base row.
        if ($event_id && isset($rec[$event_id]) && is_array($rec[$event_id])
            && array_key_exists($f, $rec[$event_id])) {
            return ['state' => 'ok', 'value' => $rec[$event_id][$f]];
        }

        // No event context at all (some import/API paths): scan the record's
        // non-repeating nodes. With an event id present a miss means "no value
        // on this event" — reading another event's value here logged the wrong
        // event's data (COR-001).
        if (!$event_id) {
            foreach ($rec as $k => $node) {
                if ($k === 'repeat_instances') continue;
                if (is_array($node) && array_key_exists($f, $node)) {
                    return ['state' => 'ok', 'value' => $node[$f]];
                }
            }
        }

        // Owner unknown AND the record has repeat buckets we did not match:
        // we cannot tell a blank from a value on another instrument, so refuse.
        if ($own === null && is_array($byEvent) && $byEvent) {
            foreach ($byEvent as $ik => $_) {
                if ($ik !== '' && $ik !== $instrument) return ['state' => 'ambiguous', 'value' => null];
            }
        }

        return ['state' => 'ok', 'value' => null];       // genuinely blank
    }

    /**
     * The set (form_name => true) of instruments that REPEAT in $event_id, or
     * NULL when that cannot be established. NULL makes resolveOne() fall back
     * to repeat-bucket presence, which is weaker but still ownership-based.
     */
    /**
     * TWO caches, because the two sources below do not answer the same question.
     * Source 1 reads the whole event's map and is independent of $forms, so its
     * answer may be served to any caller. Source 2 probes ONE FORM AT A TIME and
     * its answer describes only the forms it was given — caching that under the
     * bare (pid|event) key silently reports every form the first caller did not
     * ask about as non-repeating. That is reachable in the scan today:
     * hostContextsFor() asks about a single host form and runs BEFORE
     * contextResolution() asks about the whole read set, so on any build without
     * getRepeatingFormsEvents the one-form answer was served to the all-forms
     * call and a genuinely repeating form read as a resolved blank — H-02 again,
     * by way of the cache. Neither source caches a NULL: a failed or unavailable
     * read must not harden into a permanent verdict (H-06), and the old code's
     * "write null, then refuse to serve it" achieved the same thing by a longer
     * route.
     */
    private $repeatFormsCache = [];   // pid|event         => set, from the whole-event map
    private $repeatProbeCache = [];   // pid|event|forms    => set, from the per-form probe
    private function repeatingFormsForEvent($project_id, $event_id, array $forms = [])
    {
        $key = $project_id . '|' . $event_id;
        // Source 1's answer — INCLUDING its null — is cached, because it is a
        // property of the event and not of $forms: null here means "this build
        // does not expose the whole-event map", which cannot change within a
        // request. Caching it is what stops the map being re-queried once per
        // context on such a build; it does not harden a verdict, because a null
        // still falls through to source 2 and then to the caller's own
        // bucket-presence fallback exactly as before.
        if (array_key_exists($key, $this->repeatFormsCache)) {
            $out = $this->repeatFormsCache[$key];
            if ($out !== null) return $out;
        } else {
            $out = $this->repeatingFormsFromMap($project_id, $event_id);
            $this->repeatFormsCache[$key] = $out;
            if ($out !== null) return $out;
        }
        // Second source. getRepeatingFormsEvents is not exposed on every build;
        // isRepeatingForm answers the same question one form at a time. Without
        // one of them the only signal left is whether a repeat BUCKET exists,
        // which cannot see a repeating form that has no instances yet - exactly
        // the case where a blank reference looks like a resolved blank (H-02).
        if (!$forms) return null;
        $probe = [];
        foreach ($forms as $form) if (is_string($form) && $form !== '') $probe[$form] = true;
        if (!$probe) return null;
        $probe = array_keys($probe);
        // Canonical order so ['a','b'] and ['b','a'] share one entry. The probe
        // result does not depend on the order: any NULL answer abandons the whole
        // set, whichever form produced it. \x1F separates, because a form name
        // may legitimately contain any other punctuation - the same reason the
        // unique group key avoids a printable delimiter (L-01).
        sort($probe);
        $pkey = $key . '|' . implode("\x1F", $probe);
        if (array_key_exists($pkey, $this->repeatProbeCache)) return $this->repeatProbeCache[$pkey];
        $out = null;
        try {
            if (is_callable(['\REDCap', 'isRepeatingForm'])) {
                $set = [];
                $any = false;
                foreach ($probe as $form) {
                    $r = \REDCap::isRepeatingForm($event_id, (string) $form);
                    if ($r === null) { $any = false; break; }
                    $any = true;
                    if ($r) $set[$form] = true;
                }
                if ($any) $out = $set;
            }
        } catch (\Throwable $e) {
            $out = null;
        }
        if ($out !== null) $this->repeatProbeCache[$pkey] = $out;
        return $out;
    }

    /** Source 1 alone: the whole-event repeating-form map, or null. */
    private function repeatingFormsFromMap($project_id, $event_id)
    {
        $out = null;
        $map = $this->repeatingMap($project_id);
        if (is_array($map)) {
            // [event_id => [form_name => custom_label|null]] and, for a
            // repeating EVENT, [event_id => ['' => ...]] or a bare list.
            $node = null;
            if ($event_id && array_key_exists($event_id, $map)) $node = $map[$event_id];
            elseif (!$event_id && count($map)) $node = reset($map);
            if (is_array($node)) {
                $set = [];
                foreach ($node as $form => $_) if (is_string($form) && $form !== '') $set[$form] = true;
                $out = $set;    // may legitimately be empty: nothing repeats here
            }
        }
        return $out;
    }

    /**
     * The set (form_name => true) of instruments designated for $event_id, or
     * NULL when that cannot be established — a classic (non-longitudinal)
     * project, or a REDCap build that does not expose the mapping.
     *
     * NULL means "do not claim a field is off-event", which fails OPEN to
     * pre-1.6.0 behaviour. That is the right direction: wrongly claiming a
     * field is off-event would defer a rule that works today, whereas failing
     * to claim it leaves exactly the M-01 gap the docs now describe.
     *
     * Cached per (pid, event) for the request — the save audit and every scan
     * context ask repeatedly.
     */
    private $eventFormsCache = [];
    private function formsForEvent($project_id, $event_id)
    {
        if (!$event_id) return null;                 // classic / no event context
        $key = $project_id . '|' . $event_id;
        if (array_key_exists($key, $this->eventFormsCache)) return $this->eventFormsCache[$key];
        $out = null;
        try {
            // REDCap keys the mapping by unique_event_name ("event_1_arm_1"),
            // NOT by the numeric event_id the hooks hand us, so the numeric id
            // must be translated first or nothing ever matches and this whole
            // check silently becomes dead code.
            $unique = null;
            if (is_callable(['\REDCap', 'getEventNames'])) {
                $u = \REDCap::getEventNames(true, false, $event_id);
                if (is_string($u) && $u !== '') $unique = $u;
                elseif (is_array($u) && isset($u[$event_id]) && is_string($u[$event_id])) $unique = $u[$event_id];
            }
            if (is_callable(['\REDCap', 'getInstrumentEventMappings'])) {
                $map = \REDCap::getInstrumentEventMappings($project_id);
                if (is_array($map)) {
                    // Rows may be flat, or nested one level per arm. Accept both,
                    // and match on EITHER key so a build that exposes event_id
                    // directly also works.
                    $rows = [];
                    foreach ($map as $entry) {
                        if (!is_array($entry)) continue;
                        if (isset($entry['form']) || isset($entry['form_name'])) $rows[] = $entry;
                        else foreach ($entry as $sub) if (is_array($sub)) $rows[] = $sub;
                    }
                    $sawThisEvent = false;
                    $acc = [];
                    foreach ($rows as $row) {
                        $fm = isset($row['form']) ? $row['form']
                            : (isset($row['form_name']) ? $row['form_name'] : null);
                        if ($fm === null) continue;
                        $match = false;
                        if (isset($row['event_id']) && (string) $row['event_id'] === (string) $event_id) $match = true;
                        if (!$match && $unique !== null && isset($row['unique_event_name'])
                            && (string) $row['unique_event_name'] === (string) $unique) $match = true;
                        if ($match) { $sawThisEvent = true; $acc[$fm] = true; }
                    }
                    // Only trust a mapping that actually mentions THIS event. A
                    // mapping we could not locate ourselves in stays NULL, which
                    // fails open rather than declaring every field off-event.
                    if ($sawThisEvent && $acc) $out = $acc;
                }
            }
        } catch (\Throwable $e) {
            $out = null;
        }
        $this->eventFormsCache[$key] = $out;
        return $out;
    }

    /**
     * The set (form_name => true) of instruments designated to AT LEAST ONE
     * event, or NULL when that cannot be established.
     *
     * formsForEvent() answers the per-event question and needs a numeric event
     * id; this answers "is this instrument collected anywhere at all", which is
     * what decides whether a rule on it can ever run. Reading the mapping ONCE
     * rather than once per event matters on a project with thirty events, where
     * the per-event route would rebuild the same row list thirty times for an
     * answer that does not depend on the event.
     *
     * NULL, not an empty set, when the mapping is unusable or names nothing: an
     * empty result is exactly what a classic project returns, and treating that
     * as "no instrument is collected" would declare every rule in the project
     * dead. Only a mapping that names something is evidence.
     */
    private $mappedFormsCache = [];
    private function mappedInstruments($project_id)
    {
        if (array_key_exists($project_id, $this->mappedFormsCache)) {
            return $this->mappedFormsCache[$project_id];
        }
        $out = null;
        try {
            if (is_callable(['\REDCap', 'getInstrumentEventMappings'])) {
                $map = \REDCap::getInstrumentEventMappings($project_id);
                if (is_array($map)) {
                    // Rows may be flat, or nested one level per arm - the same
                    // two shapes formsForEvent() accepts, for the same reason.
                    $acc = [];
                    foreach ($map as $entry) {
                        if (!is_array($entry)) continue;
                        $rows = (isset($entry['form']) || isset($entry['form_name']))
                              ? [$entry] : $entry;
                        foreach ($rows as $row) {
                            if (!is_array($row)) continue;
                            $fm = isset($row['form']) ? $row['form']
                                : (isset($row['form_name']) ? $row['form_name'] : null);
                            if (is_string($fm) && $fm !== '') $acc[$fm] = true;
                        }
                    }
                    if ($acc) $out = $acc;
                }
            }
        } catch (\Throwable $e) {
            $out = null;
        }
        $this->mappedFormsCache[$project_id] = $out;
        return $out;
    }

    /**
     * form_name => [event => true] from the instrument-event mapping, or NULL
     * when it cannot be read, names nothing (a classic project), or keys its
     * rows in more than one way (event id on some, unique name on others), so
     * that two forms cannot be compared reliably.
     */
    private $formEventsCache = [];
    private function formEventSets($project_id)
    {
        $ck = (string) $project_id;
        if (array_key_exists($ck, $this->formEventsCache)) return $this->formEventsCache[$ck];
        $out = null;
        try {
            if (is_callable(['\REDCap', 'getInstrumentEventMappings'])) {
                $map = \REDCap::getInstrumentEventMappings($project_id);
                if (is_array($map)) {
                    // the same two row shapes formsForEvent() accepts
                    $acc = [];
                    $kinds = [];
                    foreach ($map as $entry) {
                        if (!is_array($entry)) continue;
                        $rows = (isset($entry['form']) || isset($entry['form_name'])) ? [$entry] : $entry;
                        foreach ($rows as $row) {
                            if (!is_array($row)) continue;
                            $fm = isset($row['form']) ? $row['form']
                                : (isset($row['form_name']) ? $row['form_name'] : null);
                            if (!is_string($fm) || $fm === '') continue;
                            if (isset($row['unique_event_name'])) { $ev = 'n:' . $row['unique_event_name']; $kinds['n'] = true; }
                            elseif (isset($row['event_id'])) { $ev = 'i:' . $row['event_id']; $kinds['i'] = true; }
                            else continue;
                            $acc[$fm][$ev] = true;
                        }
                    }
                    if ($acc && count($kinds) === 1) $out = $acc;
                }
            }
        } catch (\Throwable $e) {
            $out = null;
        }
        $this->formEventsCache[$ck] = $out;
        return $out;
    }

    /**
     * The project's events as the @UVUNIQUE "also" placement check needs them:
     * list of ['forms' => form => true, or null for every form,
     *          'repeat' => form => true for the forms that repeat there, or
     *                      null when that cannot be read,
     *          'repeatEvent' => whether the event itself repeats].
     * NULL when the events cannot be established, so nothing is claimed.
     */
    private $eventLayoutCache = [];
    private function eventLayout($project_id)
    {
        $ck = (string) $project_id;
        if (array_key_exists($ck, $this->eventLayoutCache)) return $this->eventLayoutCache[$ck];
        $rep = null;
        $names = null;
        $longitudinal = null;
        try {
            $r = $this->repeatingMap($project_id);
            if (is_array($r)) $rep = $r;
            if (is_callable(['\REDCap', 'getEventNames'])) {
                $n = \REDCap::getEventNames(true, false);
                if (is_array($n)) $names = $n;
            }
            if (is_callable(['\REDCap', 'isLongitudinal'])) $longitudinal = (bool) \REDCap::isLongitudinal();
        } catch (\Throwable $e) {
            $rep = null;
        }
        $repeatOf = function ($eventId) use ($rep) {
            if ($rep === null || $eventId === null) return [null, false];
            if (!isset($rep[$eventId])) return [[], false];
            $node = $rep[$eventId];
            if (!is_array($node)) return [[], true];
            $set = [];
            foreach ($node as $form => $_) {
                // '' or a bare list: the event itself repeats.
                if (!is_string($form) || $form === '') return [[], true];
                $set[$form] = true;
            }
            return [$set, false];
        };
        $out = null;
        $byForm = $this->formEventSets($project_id);
        if ($byForm !== null) {
            $events = [];
            foreach ($byForm as $form => $evs) {
                foreach ($evs as $ev => $_) $events[$ev][$form] = true;
            }
            $out = [];
            foreach ($events as $ev => $forms) {
                $id = null;
                if (strpos($ev, 'i:') === 0) $id = substr($ev, 2);
                elseif ($names !== null) {
                    $hit = array_search(substr($ev, 2), $names, true);
                    if ($hit !== false) $id = (string) $hit;
                }
                list($repeat, $repeatEvent) = $repeatOf($id);
                $out[] = ['forms' => $forms, 'repeat' => $repeat, 'repeatEvent' => $repeatEvent];
            }
        } elseif ($longitudinal === false && $rep !== null && count($rep) <= 1) {
            // A classic project: one event holding every form.
            list($repeat, $repeatEvent) = $repeatOf($rep ? (string) key($rep) : null);
            if (!$rep) $repeat = [];
            $out = [['forms' => null, 'repeat' => $repeat, 'repeatEvent' => $repeatEvent]];
        }
        $this->eventLayoutCache[$ck] = $out;
        return $out;
    }

    /**
     * Why a @UVUNIQUE "with" field can never be read beside the tagged field,
     * or null (UNQ-2). The composite key is read in the context the tagged
     * field is saved in, so some event must hold both fields' instruments,
     * and in that event the "with" field must not sit on a repeating
     * instrument of its own: no instance of it belongs to the tagged field's
     * entry. A rule placed so is refused when it is read; before, the live
     * check and the audit compared the part as a blank and the scan refused
     * the rule at run time. $layout is eventLayout(); null claims nothing.
     */
    private static function withPlacementProblem(array $with, $field, $dd, $layout)
    {
        if (!is_array($layout) || !is_array($dd)) return null;
        $formOf = function ($f) use ($dd) {
            return isset($dd[$f]['form_name']) ? (string) $dd[$f]['form_name'] : null;
        };
        $ft = $formOf($field);
        if ($ft === null) return null;
        foreach ($with as $w) {
            $fw = $formOf($w);
            if ($fw === null || $fw === $ft) continue;
            $held = false;
            $paired = false;
            foreach ($layout as $ev) {
                if ($ev['forms'] !== null && (!isset($ev['forms'][$ft]) || !isset($ev['forms'][$fw]))) continue;
                $held = true;
                // In an event that repeats as a whole, its forms share an
                // instance. Otherwise a repeating form of the "with" field has
                // no instance that belongs to the tagged field's entry.
                if ($ev['repeatEvent'] || $ev['repeat'] === null || !isset($ev['repeat'][$fw])) { $paired = true; break; }
            }
            if (!$held) {
                return '"with" field "' . $w . '" is collected in no event with "' . $field . '", so the composite '
                    . 'key could never be read beside it and the rule would never be checked. Keep both fields '
                    . 'in the same event.';
            }
            if (!$paired) {
                return '"with" field "' . $w . '" is on the repeating instrument "' . $fw . '" in every event that holds "'
                    . $field . '", and no instance of it belongs to the entry of "' . $field . '", so the rule would '
                    . 'never be checked. Put both fields on the same instrument, or use a "with" field that does not repeat.';
            }
        }
        return null;
    }

    /**
     * Why a @UVUNIQUE "also" field can never hold a value the rule finds, or
     * null.
     *
     * findCollision reads another record context by context
     * (recordContexts): an event's base row, or one repeat instance merged
     * over it. A value in "also" field A is found only beside the rule's
     * "with" values in one context, and with "scope":"event" only in the
     * event the checked field is saved in. So some event must hold A, every
     * "with" field and, under event scope, the checked field; and in that
     * event A and the "with" fields may sit on at most one repeating
     * instrument, because two repeating instruments never share a context.
     * $layout is eventLayout(); null claims nothing.
     */
    private static function alsoPlacementProblem(array $also, $field, array $with, $scope, $dd, $layout)
    {
        if (!is_array($layout) || !is_array($dd)) return null;
        $formOf = function ($f) use ($dd) {
            return isset($dd[$f]['form_name']) ? (string) $dd[$f]['form_name'] : null;
        };
        foreach ($also as $a) {
            $fa = $formOf($a);
            if ($fa === null) continue;
            $need = [$a => $fa];
            foreach ($with as $w) if ($formOf($w) !== null) $need[$w] = $formOf($w);
            if ($scope === 'event' && $formOf($field) !== null) $need[$field] = $formOf($field);
            $held = false;
            $clash = null;      // a "with" field on another repeating instrument, in every event that holds them all
            foreach ($layout as $ev) {
                foreach ($need as $form) {
                    if ($ev['forms'] !== null && !isset($ev['forms'][$form])) continue 2;
                }
                $held = true;
                $hit = null;
                if (!$ev['repeatEvent'] && $ev['repeat'] !== null && isset($ev['repeat'][$fa])) {
                    foreach ($with as $w) {
                        $fw = $formOf($w);
                        if ($fw !== null && $fw !== $fa && isset($ev['repeat'][$fw])) { $hit = $w; break; }
                    }
                }
                $clash = $hit;
                if ($hit === null) break;
            }
            if (!$held) {
                $others = array_keys($need);
                array_shift($others);
                if (!$others) {
                    return '"also" field "' . $a . '" is on instrument "' . $fa . '", which no event collects, '
                        . 'so it would never be searched.';
                }
                $where = [];
                if ($with) $where[] = 'beside the "with" values';
                if ($scope === 'event') $where[] = 'in the event "' . $field . '" is saved in';
                return '"also" field "' . $a . '" is in no event together with "' . implode('", "', $others)
                    . '" — the value is looked for only ' . implode(' and ', $where)
                    . ', so "' . $a . '" would never be searched.';
            }
            if ($clash !== null) {
                return '"also" field "' . $a . '" and "with" field "' . $clash
                    . '" are on different repeating instruments, so no record holds them side by side and "'
                    . $a . '" would never be searched.';
            }
        }
        return null;
    }

    /**
     * Human wording for a non-'ok' resolution state, used both in the visible
     * config-error notice and in the scan's "unconfigurable" list so a designer
     * is told WHY a rule stopped checking instead of silently getting no
     * verdict (the module's M-05 "nothing fails silently" rule).
     */
    private static function resolutionProblem($state, $field)
    {
        switch ($state) {
            case 'ambiguous':
                return 'references "[' . $field . ']", which is on a different repeating instrument — '
                     . 'there is no defined pairing between instances of two repeating forms, so this '
                     . 'value is not checked. Put both fields on the same instrument, or reference a '
                     . 'field that does not repeat.';
            case 'missing':
                return 'references "[' . $field . ']", which is not collected in this event — the value '
                     . 'cannot be read here, so this rule is not checked. Keep both fields in the same event.';
            case 'unreadable':
                return 'references "[' . $field . ']", but reading its saved value failed — the rule is '
                     . 'not checked rather than checked against a blank.';
        }
        return 'references "[' . $field . ']", which could not be resolved.';
    }
}
