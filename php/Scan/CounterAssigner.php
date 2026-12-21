<?php
namespace INSPIRE\UniversalValidator\Scan;

/**
 * Settles one record, event or instance of a @UVCOUNTER: the number it holds,
 * the number it gets now, or why it gets none.
 *
 * The caller (UniversalValidator::assignCounters) has judged the counter's
 * "when" on the saved values, worked out the stratum and the key values, and
 * read the field; this class talks to the ledger (CounterStore), in this
 * order:
 *
 *   1. the counter must be one this secret made, under the settings it gave
 *      numbers with (paused otherwise);
 *   2. an entry already there ends it: the number it holds is the answer.
 *      When the field is blank and REDCap's log says the record was deleted,
 *      or its id made again, since the number was given ($at['ended']), the
 *      entry is retired and the record is settled as new;
 *   3. an entry that is not counted ("when" false, a blank "key") ends here;
 *   4. a field that already holds text is never numbered over: the text is
 *      the number of a renamed record (the entry moves to it), or a number
 *      the field held before the counter was made (adopted), or neither, and
 *      the audit reports it;
 *   5. the entry is claimed, so no other request numbers it;
 *   6. with "key", the person is claimed: one counted before makes this
 *      entry a repeat of their number;
 *   7. the next number is taken and written to the entry.
 *
 * A failure after step 5 gives the claim back when no number was taken, so
 * the next save tries again. A number taken and not written stays given to
 * nobody: a gap, never a second holder. A claim older than STALE_CLAIM_SECONDS
 * (its request died between steps 5 and 7) is taken over by the next save.
 *
 * Outcomes ('outcome' key):
 *   numbered       this call gave the number 'seq'
 *   held           the entry already had number 'seq' (or, for a repeat,
 *                  'repeatOf' with 'seq' null)
 *   repeat         this call found the person counted before, as 'repeatOf'
 *   moved          the entry of a renamed record came to this one ('seq' or 'repeatOf')
 *   adopted        the number the field held, 'seq' (or 'repeatOf'), is now this entry's
 *   foreign        the field holds text the counter did not give: no number
 *   not-counted    the entry is not counted, and holds no number
 *   unsure         the field is blank, and the log cannot say whether the
 *                  record was deleted since it was numbered: nothing written
 *   void           the entry was voided: it is not counted again
 *   blank-key      a "key" value is blank
 *   busy           another request holds the entry or the person right now
 *   paused         the counter's keys were made with another secret
 *   paused-config  the counter's settings changed after it gave numbers
 *   unresolved     the stratum could not be read (the record's group)
 * 'retired' is true when this call retired the entry of a deleted record.
 * 'stratumKey' is the stratum the entry holds its number in, for every
 * outcome that leaves the entry holding one (numbered, held, repeat, moved,
 * adopted).
 * 'rekeyed' is true when a held entry's "key" was corrected since it was
 * numbered, and this call moved the person to the corrected value (rekey);
 * 'keyConflict' then says that value names a person who holds another
 * number ("one person, two numbers": reported, never merged).
 */
final class CounterAssigner
{
    /** A claim older than this belongs to a request that died; the next save takes it over. */
    const STALE_CLAIM_SECONDS = 300;
    /** The widest number a field text is made with before a number is taken (12 digits, the widest {seq:N} pad). */
    const WIDEST_SEQ = 999999999999;

    /** @var CounterStore */
    private $store;
    /** @var string */
    private $secret;
    /** @var callable(): int */
    private $clock;
    /** @var callable(): string */
    private $tokens;
    /** "pid|counter" => what def() said, once per assigner (one per request) */
    private $defs = [];

    /**
     * @param callable|null $clock  seconds since 1970; time() when null
     * @param callable|null $tokens 8 random bytes; random_bytes(8) when null
     */
    public function __construct(CounterStore $store, $secret, $clock = null, $tokens = null)
    {
        $this->store = $store;
        $this->secret = (string) $secret;
        $this->clock = $clock ?: function () { return time(); };
        $this->tokens = $tokens ?: function () { return random_bytes(8); };
    }

    /**
     * Settle one entry.
     *
     * @param array $spec ['counter' => field name, 'from' => int, 'distinct' => 'counter'|'stratum'|null,
     *                     'caseSensitive' => bool, 'configPrint' => string (CounterStore::configPrintOf),
     *                     'adoptBelow' => callable(): int, run once when the counter is made,
     *                     'parse' => callable(string): ?int, the number a field text stands for]
     * @param array $at   ['pid' => int, 'record' => string, 'event' => int, 'instance' => int,
     *                     'counted' => bool, 'value' => the field's text (trimmed),
     *                     'stratum' => array (CounterStore::stratumKey parts), or a Closure that gives
     *                                  them when a number is taken (null: they cannot be read),
     *                     'key' => ?string[] (null: no key),
     *                     'marks' => string|null per key field, 'username' => string, 'source' => string,
     *                     'label' => callable(int $seq, bool $repeat): ?string, the text the field gets,
     *                     'ended' => callable(array $entry): 'yes'|'no'|'unknown', whether the entry's record
     *                                was deleted or its id made again since it was numbered,
     *                     'gone' => callable(string $record): ?bool, whether a record is no longer there,
     *                     'deleted' => callable(string $record, int $since): 'yes'|'no'|'unknown', whether a
     *                                record that is gone was deleted (not renamed) since $since; only 'no'
     *                                lets its number follow a field that shows it (takeOver),
     *                     'deletedOnly' => callable(string $record, int $since): 'yes'|'no'|'unknown', whether
     *                                the record was deleted (a new start of its id is no delete) since $since;
     *                                only 'no' brings a retired entry back to the record that shows its text,
     *                     'madeSince' => callable(string $record, int $since): 'yes'|'no'|'unknown', whether
     *                                the record was made, or made again, since $since (the counter's
     *                                creation); 'yes' adopts nothing (takeOver)]
     * @return array ['outcome' => string, 'seq' => ?int, 'repeatOf' => ?int, 'label' => ?string, 'retired' => bool]
     */
    public function settle(array $spec, array $at)
    {
        $now = (int) call_user_func($this->clock);
        $pid = (int) $at['pid'];
        $counter = (string) $spec['counter'];
        $record = (string) $at['record'];
        $event = (int) $at['event'];
        $instance = (int) $at['instance'];
        $value = isset($at['value']) ? (string) $at['value'] : '';
        if (strlen($this->secret) < CounterStore::SECRET_MIN) {
            // Never a definition made under no key: it would pause the counter for good.
            throw new \RuntimeException('no key is available, so a counter cannot number anything');
        }

        $def = $this->def($pid, $counter, $spec, $now);
        if ($def['state'] === 'paused-key') return self::out('paused');
        if ($def['state'] === 'paused-config') return self::out('paused-config');

        $retired = false;
        $entry = $this->store->entry($pid, $counter, $record, $event, $instance);
        if ($entry !== null && $entry['status'] !== CounterStore::STATUS_CLAIMING) {
            if ($value === '') {
                $ended = isset($at['ended']) && is_callable($at['ended']) ? (string) call_user_func($at['ended'], $entry) : 'no';
                if ($ended === 'unknown') return self::out('unsure');
                if ($ended === 'yes') {
                    // The number stays given; the record that has this id now is new.
                    if (!$this->store->retire($pid, $counter, $record, $event, $instance, $now, $entry['claim_token'])) return self::out('busy');
                    $retired = true;
                    $entry = null;
                }
            }
            if ($entry !== null) return $this->held($spec, $at, $entry);
        }
        if ($entry !== null) {
            // A claim: another request is numbering this entry, or died doing it
            // (timed by the database's clock, which every web server shares).
            if ($entry['seq'] !== null || $entry['db_now'] - $entry['claimed_at'] < self::STALE_CLAIM_SECONDS) return self::out('busy', null, null, null, $retired);
            if (!$this->store->releaseClaim($pid, $counter, $record, $event, $instance, $entry['claim_token'])) {
                return self::out('busy', null, null, null, $retired);
            }
        }
        if (empty($at['counted'])) return self::out('not-counted', null, null, null, $retired);

        $parts = isset($at['stratum']) ? $at['stratum'] : [];
        if ($parts instanceof \Closure) $parts = call_user_func($parts);
        if (!is_array($parts)) return self::out('unresolved', null, null, null, $retired);
        $stratum = CounterStore::stratumKey($this->secret, $pid, $counter, $parts);
        $unit = null;
        if (isset($at['key']) && is_array($at['key'])) {
            $unit = CounterStore::unitKey($this->secret, $pid, $counter, $at['key'], !empty($spec['caseSensitive']),
                isset($at['marks']) && is_array($at['marks']) ? $at['marks'] : []);
            if ($unit === null) return self::out('blank-key', null, null, null, $retired);
        }
        $part = $unit === null ? null
            : ((isset($spec['distinct']) && $spec['distinct'] === 'stratum') ? $stratum : CounterStore::NO_PART);

        if ($value !== '') {
            $r = $this->takeOver($spec, $at, $def, $stratum, $unit, $part, $now);
            $r['retired'] = $retired;
            return $r;
        }

        $labelOf = isset($at['label']) && is_callable($at['label']) ? $at['label']
            : function ($seq, $repeat) { return (string) (int) $seq; };
        $token = (string) call_user_func($this->tokens);
        $username = isset($at['username']) ? (string) $at['username'] : '';
        $source = isset($at['source']) ? (string) $at['source'] : CounterStore::SOURCE_SAVE;
        if (!$this->store->claimEntry($pid, $counter, $record, $event, $instance, $stratum, $username, $source, $token, $now)) {
            $again = $this->store->entry($pid, $counter, $record, $event, $instance);
            $held = $again === null || $again['status'] === CounterStore::STATUS_CLAIMING ? null : self::heldOutcome($again);
            return $held !== null ? $held : self::out('busy', null, null, null, $retired);
        }

        $ownUnit = false;
        if ($unit !== null) {
            try {
                $ownUnit = $this->store->claimUnit($pid, $counter, $part, $unit, $record, $event, $instance);
                if (!$ownUnit) {
                    $owner = $this->store->unitOwner($pid, $counter, $part, $unit);
                    if ($owner !== null && $owner['seq'] === null && $this->ownerDied($pid, $counter, $owner)) {
                        // The person was claimed by a request that died before it
                        // gave them a number: its claim is given back once, and
                        // this entry claims them instead. ownerDied took the dead
                        // claim away, so that request cannot number them later.
                        $this->store->releaseUnit($pid, $counter, $part, $unit, $owner['record'], $owner['event_id'], $owner['instance']);
                        $ownUnit = $this->store->claimUnit($pid, $counter, $part, $unit, $record, $event, $instance);
                        $owner = $ownUnit ? null : $this->store->unitOwner($pid, $counter, $part, $unit);
                    }
                }
                if (!$ownUnit && $owner !== null && $owner['seq'] === null && $owner['retired'] === 0) {
                    // The person's owner holds a number the unit never got (a
                    // request that died between the two writes of an older
                    // build): the unit gets it, and this entry repeats it.
                    $oe = $this->store->entry($pid, $counter, $owner['record'], $owner['event_id'], $owner['instance']);
                    if ($oe !== null && $oe['status'] === CounterStore::STATUS_ASSIGNED && $oe['seq'] !== null
                            && !($owner['record'] === $record && $owner['event_id'] === $event && $owner['instance'] === $instance)) {
                        $this->store->setUnitSeq($pid, $counter, $part, $unit, $oe['seq']);
                        $owner = $this->store->unitOwner($pid, $counter, $part, $unit);
                    }
                }
                if (!$ownUnit) {
                    $mine = $owner !== null && $owner['retired'] === 0 && $owner['record'] === $record
                        && $owner['event_id'] === $event && $owner['instance'] === $instance;
                    if (!$mine) {
                        if ($owner !== null && $owner['seq'] !== null) {
                            $label = call_user_func($labelOf, $owner['seq'], true);
                            if ($this->store->markRepeat($pid, $counter, $record, $event, $instance, $token, $owner['seq'], $unit, $label, $now)) {
                                return self::in(self::out('repeat', null, $owner['seq'], $label, $retired), $stratum);
                            }
                            return self::out('busy', null, null, null, $retired);
                        }
                        // The person's own entry is still being numbered: try again on the next save.
                        $this->store->releaseClaim($pid, $counter, $record, $event, $instance, $token);
                        return self::out('busy', null, null, null, $retired);
                    }
                    // This entry claimed the person before and died: it goes on.
                    $ownUnit = true;
                }
            } catch (\Throwable $e) {
                $this->store->releaseClaim($pid, $counter, $record, $event, $instance, $token);
                throw $e;
            }
        }

        try {
            // The text the field gets is made once before a number is taken, with
            // the widest number: what it reads (the record's group) and its
            // length fail here, not after a number is given to nobody.
            $probe = call_user_func($labelOf, self::WIDEST_SEQ, false);
            if ($probe !== null) CounterStore::fitsLabel($probe);
            $seq = $this->store->allocate($pid, $counter, $stratum, self::startOf($spec, $def), $now);
        } catch (\Throwable $e) {
            // No number was taken: give both claims back, so the next save tries again.
            $this->store->releaseClaim($pid, $counter, $record, $event, $instance, $token);
            if ($ownUnit) $this->store->releaseUnit($pid, $counter, $part, $unit, $record, $event, $instance);
            throw $e;
        }
        try {
            $label = call_user_func($labelOf, $seq, false);
            $ok = $ownUnit
                ? $this->store->assignWithUnit($pid, $counter, $record, $event, $instance, $token, $seq, $part, $unit, $label, $now)
                : $this->store->assign($pid, $counter, $record, $event, $instance, $token, $seq, $unit, $label, $now);
        } catch (\Throwable $e) {
            // $seq stays a gap; the claims go back, so the next save numbers the entry.
            $this->store->releaseClaim($pid, $counter, $record, $event, $instance, $token);
            if ($ownUnit) $this->store->releaseUnit($pid, $counter, $part, $unit, $record, $event, $instance);
            throw $e;
        }
        if (!$ok) {
            // The claim, or the person, was taken over: $seq stays a gap.
            return self::out('busy', null, null, null, $retired);
        }
        return self::in(self::out('numbered', $seq, null, $label, $retired), $stratum);
    }

    /**
     * What an entry that holds a number, or repeats one, answers: held. With
     * "key", when the person it names now (the "key" values as saved) is not
     * the one it was numbered for, the "key" was corrected: rekey().
     */
    private function held(array $spec, array $at, array $entry)
    {
        $out = self::heldOutcome($entry);
        if (!isset($at['key']) || !is_array($at['key'])
                || !in_array($entry['status'], [CounterStore::STATUS_ASSIGNED, CounterStore::STATUS_REPEAT], true)) return $out;
        $pid = (int) $at['pid'];
        $counter = (string) $spec['counter'];
        $unit = CounterStore::unitKey($this->secret, $pid, $counter, $at['key'], !empty($spec['caseSensitive']),
            isset($at['marks']) && is_array($at['marks']) ? $at['marks'] : []);
        $was = isset($entry['unit_key']) ? $entry['unit_key'] : null;
        // A "key" made blank since keeps the person it had.
        if ($unit === null || $unit === $was) return $out;
        $part = (isset($spec['distinct']) && $spec['distinct'] === 'stratum') ? (string) $entry['stratum_key'] : CounterStore::NO_PART;
        return $this->rekey($pid, $counter, $at, $entry, $was, $unit, $part, $out);
    }

    /**
     * A numbered entry whose "key" was corrected (plan 5.5): the number stays
     * with the entry, and the person row follows the correction, so the next
     * record of the corrected value repeats this number and the next record
     * of the old value is counted as someone new:
     *   - the corrected person is free: this entry claims them, with its
     *     number;
     *   - the corrected person holds another number (or, for a repeat, holds
     *     another number than the one repeated): "one person, two numbers",
     *     reported (keyConflict) and never merged;
     *   - the old value is let go when this entry owned it and no other
     *     entry names it; while one does (a repeat saved before the
     *     correction), it keeps the number (CounterStore::dropUnit).
     * The entry then names the corrected person (setEntryUnit), so the audit
     * reads the conflict back. Each step is one statement; a save that dies
     * between them is finished by the next save, which finds the entry still
     * naming the old value or the corrected person already its own.
     */
    private function rekey($pid, $counter, array $at, array $entry, $was, $unit, $part, array $out)
    {
        $record = (string) $at['record'];
        $event = (int) $at['event'];
        $instance = (int) $at['instance'];
        $mine = function ($o) use ($record, $event, $instance) {
            return $o !== null && $o['retired'] === 0 && $o['record'] === $record && $o['event_id'] === $event && $o['instance'] === $instance;
        };
        $owner = $this->store->unitOwner($pid, $counter, $part, $unit);
        if ($entry['status'] === CounterStore::STATUS_ASSIGNED) {
            if ($owner === null && !$this->store->claimUnit($pid, $counter, $part, $unit, $record, $event, $instance)) {
                $owner = $this->store->unitOwner($pid, $counter, $part, $unit);
            } elseif ($owner === null) {
                $owner = ['record' => $record, 'event_id' => $event, 'instance' => $instance, 'seq' => null, 'retired' => 0];
            }
            if ($mine($owner) && $owner['seq'] === null) $this->store->setUnitSeq($pid, $counter, $part, $unit, (int) $entry['seq']);
            $conflict = !$mine($owner);
        } else {
            $conflict = $owner === null || $owner['seq'] === null || $owner['seq'] !== $entry['repeat_of'];
        }
        if ($was !== null) $this->store->dropUnit($pid, $counter, $part, $was, $record, $event, $instance);
        $this->store->setEntryUnit($pid, $counter, $record, $event, $instance, $unit, (string) $entry['claim_token']);
        $out['rekeyed'] = true;
        $out['keyConflict'] = $conflict;
        return $out;
    }

    /**
     * Number one counted entry whose field is blank: settle() with
     * 'counted' true and 'value' '' unless $at says otherwise.
     */
    public function number(array $spec, array $at)
    {
        return $this->settle($spec, $at + ['counted' => true, 'value' => '']);
    }

    /**
     * What a counter's definition says (CounterStore::def), once per counter
     * and assigner: one request settles many entries of one counter in an
     * import, and the definition changes only with the data dictionary.
     */
    private function def($pid, $counter, array $spec, $now)
    {
        $k = $pid . '|' . $counter;
        if (!isset($this->defs[$k])) {
            $below = isset($spec['adoptBelow']) && is_callable($spec['adoptBelow']) ? $spec['adoptBelow'] : function () { return 0; };
            $this->defs[$k] = $this->store->def($pid, $counter, CounterStore::keyPrintOf($this->secret),
                isset($spec['configPrint']) ? (string) $spec['configPrint'] : '', $below, $now);
        }
        return $this->defs[$k];
    }

    /** The first number a stratum gives: "from", and never one the field held before the counter. */
    private static function startOf(array $spec, array $def)
    {
        return max(isset($spec['from']) ? (int) $spec['from'] : 1, (int) $def['adoptBelow']);
    }

    /**
     * Step 4: the field of a counted entry with no number already holds text.
     * It is never written over. The text is, in this order:
     *   - the number of a record that was renamed to this one: an entry of
     *     this stratum and place holds that text, and its record is gone;
     *     the entry moves here;
     *   - a number the field held before the counter was made (below
     *     adoptBelow, so never given): it becomes this entry's number, the
     *     person's with "key" (or this entry a repeat, when the person holds
     *     that number already);
     *   - neither: no number ("foreign"), and the audit reports the text.
     */
    private function takeOver(array $spec, array $at, array $def, $stratum, $unit, $part, $now)
    {
        $pid = (int) $at['pid'];
        $counter = (string) $spec['counter'];
        $record = (string) $at['record'];
        $event = (int) $at['event'];
        $instance = (int) $at['instance'];
        $value = (string) $at['value'];

        $gone = isset($at['gone']) && is_callable($at['gone']) ? $at['gone'] : null;
        $deleted = isset($at['deleted']) && is_callable($at['deleted']) ? $at['deleted'] : null;
        if ($gone !== null) {
            $from = null;
            foreach ($this->store->findByLabel($pid, $counter, $stratum, $value) as $c) {
                if ($c['record'] === $record || $c['event_id'] !== $event || $c['instance'] !== $instance) continue;
                if (call_user_func($gone, $c['record']) !== true) continue;
                // A record that is gone because it was deleted, not renamed: its
                // number stays with it, whoever's field shows that text now (an
                // import, a copy). Only a log that says "not deleted" moves it.
                if ($deleted !== null && (string) call_user_func($deleted, $c['record'], (int) $c['assigned_at']) !== 'no') continue;
                if ($from !== null) { $from = null; break; }   // two gone records hold it: no answer
                $from = $c;
            }
            if ($from !== null && $this->store->moveEntry($pid, $counter, $from['record'], $record, $event, $instance, $from['claim_token'])) {
                $moved = $this->store->entry($pid, $counter, $record, $event, $instance);
                if ($moved !== null) {
                    $h = self::heldOutcome($moved);
                    $h['outcome'] = 'moved';
                    return $h;
                }
            }
            // Renamed, and its old id used for a new record that was saved
            // first: that save retired the entry as a record made again. The
            // log shows no delete of the old id, so the number follows the field
            // that shows it (COUNTER-11). Only one such entry is an answer.
            $deletedOnly = isset($at['deletedOnly']) && is_callable($at['deletedOnly']) ? $at['deletedOnly'] : null;
            if ($from === null && $deletedOnly !== null && $instance === 0) {
                $back = null;
                foreach ($this->store->findRetiredByLabel($pid, $counter, $stratum, $value) as $c) {
                    if ($c['record'] === $record || $c['event_id'] !== $event) continue;
                    if ((string) call_user_func($deletedOnly, $c['record'], (int) $c['assigned_at']) !== 'no') continue;
                    if ($back !== null) { $back = null; break; }
                    $back = $c;
                }
                if ($back !== null && $this->store->reviveEntry($pid, $counter, $back['record'], $record, $event, $instance, $back['retired'], $back['claim_token'])) {
                    $moved = $this->store->entry($pid, $counter, $record, $event, $instance);
                    if ($moved !== null) {
                        $h = self::heldOutcome($moved);
                        $h['outcome'] = 'moved';
                        return $h;
                    }
                }
            }
        }

        $parse = isset($spec['parse']) && is_callable($spec['parse']) ? $spec['parse'] : null;
        $n = $parse === null ? null : call_user_func($parse, $value);
        if (!is_int($n) || $n < 0 || $n >= (int) $def['adoptBelow']) return self::out('foreign');
        // Only a record that held the number before the counter was made adopts
        // it: one made (or made again) since then typed or copied it, and took a
        // number nobody was given, or another record's (COUNTER-6). A log that
        // cannot say adopts, as before.
        $made = isset($at['madeSince']) && is_callable($at['madeSince']) && !empty($def['createdAt'])
            ? (string) call_user_func($at['madeSince'], $record, (int) $def['createdAt']) : 'no';
        if ($made === 'yes') return self::out('foreign');

        $token = (string) call_user_func($this->tokens);
        if (!$this->store->claimEntry($pid, $counter, $record, $event, $instance, $stratum,
                isset($at['username']) ? (string) $at['username'] : '', CounterStore::SOURCE_ADOPTED, $token, $now)) {
            return self::out('busy');
        }
        $ownUnit = false;
        try {
            if ($unit !== null) {
                $ownUnit = $this->store->claimUnit($pid, $counter, $part, $unit, $record, $event, $instance);
                if (!$ownUnit) {
                    $owner = $this->store->unitOwner($pid, $counter, $part, $unit);
                    if ($owner !== null && $owner['seq'] === $n
                            && $this->store->markRepeat($pid, $counter, $record, $event, $instance, $token, $n, $unit, $value, $now)) {
                        return self::in(self::out('adopted', null, $n, $value), $stratum);
                    }
                    // The person holds another number, or is being numbered now.
                    $this->store->releaseClaim($pid, $counter, $record, $event, $instance, $token);
                    return self::out('foreign');
                }
            }
            $ok = $ownUnit
                ? $this->store->assignWithUnit($pid, $counter, $record, $event, $instance, $token, $n, $part, $unit, $value, $now)
                : $this->store->assign($pid, $counter, $record, $event, $instance, $token, $n, $unit, $value, $now);
        } catch (\Throwable $e) {
            $this->store->releaseClaim($pid, $counter, $record, $event, $instance, $token);
            if ($ownUnit) $this->store->releaseUnit($pid, $counter, $part, $unit, $record, $event, $instance);
            // Another entry of the stratum holds that number: the text is a second copy of it.
            if (DbError::isDuplicateKey($e)) return self::out('foreign');
            throw $e;
        }
        if (!$ok) return self::out('busy');
        return self::in(self::out('adopted', $n, null, $value), $stratum);
    }

    /**
     * Whether the entry that owns a person with no number is gone, or is a
     * claim older than STALE_CLAIM_SECONDS, so its request died. That claim
     * is taken away here (fenced by its token), so its request, should it
     * still be running, writes nothing (assignWithUnit fails).
     */
    private function ownerDied($pid, $counter, array $owner)
    {
        if ($owner['retired'] !== 0) return true;   // its record was deleted before it was numbered
        $e = $this->store->entry($pid, $counter, $owner['record'], $owner['event_id'], $owner['instance']);
        if ($e === null) return true;
        if ($e['status'] !== CounterStore::STATUS_CLAIMING || $e['seq'] !== null
                || $e['db_now'] - $e['claimed_at'] < self::STALE_CLAIM_SECONDS) return false;
        return $this->store->releaseClaim($pid, $counter, $owner['record'], $owner['event_id'], $owner['instance'], $e['claim_token']);
    }

    /** What an entry that is no claim answers, or null for a claim. */
    private static function heldOutcome(array $entry)
    {
        switch ($entry['status']) {
            case CounterStore::STATUS_ASSIGNED: return self::in(self::out('held', $entry['seq'], null, $entry['label']), $entry);
            case CounterStore::STATUS_REPEAT:   return self::in(self::out('held', null, $entry['repeat_of'], $entry['label']), $entry);
            case CounterStore::STATUS_VOID:
            case CounterStore::STATUS_DELETED:  return self::out('void');
        }
        return null;
    }

    private static function out($outcome, $seq = null, $repeatOf = null, $label = null, $retired = false)
    {
        return ['outcome' => $outcome, 'seq' => $seq, 'repeatOf' => $repeatOf, 'label' => $label, 'retired' => (bool) $retired];
    }

    /** $r with the stratum its entry holds a number in ('stratumKey', raw bytes), from that entry or the key itself. */
    private static function in(array $r, $entryOrKey)
    {
        $k = is_array($entryOrKey) ? (isset($entryOrKey['stratum_key']) ? $entryOrKey['stratum_key'] : null) : $entryOrKey;
        if ($k !== null) $r['stratumKey'] = (string) $k;
        return $r;
    }
}
