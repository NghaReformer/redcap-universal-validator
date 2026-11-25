<?php
namespace INSPIRE\UniversalValidator\Scan;

/**
 * Gives one record, event or instance its @UVCOUNTER number, or says why not.
 *
 * The caller (UniversalValidator::assignCounters) has judged the counter's
 * "when" on the saved values and worked out the stratum and the key values;
 * this class only talks to the ledger (CounterStore), in this order:
 *
 *   1. the counter must be one this secret made (paused otherwise);
 *   2. an entry already there ends it: the number it holds is the answer;
 *   3. a blank "key" value ends it: the person is not counted yet;
 *   4. the entry is claimed, so no other request numbers it;
 *   5. with "key", the person is claimed: one counted before makes this
 *      entry a repeat of their number;
 *   6. the next number is taken and written to the entry.
 *
 * A failure after step 4 gives the claim back when no number was taken, so
 * the next save tries again. A number taken and not written stays given to
 * nobody: a gap, never a second holder. A claim older than STALE_CLAIM_SECONDS
 * (its request died between steps 4 and 6) is taken over by the next save.
 *
 * Outcomes ('outcome' key):
 *   numbered      this call gave the number 'seq'
 *   held          the entry already had number 'seq' (or, for a repeat,
 *                 'repeatOf' with 'seq' null)
 *   repeat        this call found the person counted before, as 'repeatOf'
 *   void          the entry was voided or its record deleted: it is not counted again
 *   blank-key     a "key" value is blank
 *   busy          another request holds the entry or the person right now
 *   paused        the counter's keys were made with another secret
 */
final class CounterAssigner
{
    /** A claim older than this belongs to a request that died; the next save takes it over. */
    const STALE_CLAIM_SECONDS = 300;

    /** @var CounterStore */
    private $store;
    /** @var string */
    private $secret;
    /** @var callable(): int */
    private $clock;
    /** @var callable(): string */
    private $tokens;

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
     * Number one entry.
     *
     * @param array $spec ['counter' => field name, 'from' => int, 'distinct' => 'counter'|'stratum'|null,
     *                     'caseSensitive' => bool]
     * @param array $at   ['pid' => int, 'record' => string, 'event' => int, 'instance' => int,
     *                     'stratum' => array (CounterStore::stratumKey parts), 'key' => ?string[] (null: no key),
     *                     'marks' => string|null per key field, 'username' => string, 'source' => string,
     *                     'label' => callable(int $seq, bool $repeat): ?string, the text the field gets]
     * @return array ['outcome' => string, 'seq' => ?int, 'repeatOf' => ?int, 'label' => ?string]
     */
    public function number(array $spec, array $at)
    {
        $now = (int) call_user_func($this->clock);
        $pid = (int) $at['pid'];
        $counter = (string) $spec['counter'];
        $record = (string) $at['record'];
        $event = (int) $at['event'];
        $instance = (int) $at['instance'];

        if ($this->store->defOf($pid, $counter, CounterStore::keyPrintOf($this->secret), $now) !== 'ok') {
            return self::out('paused');
        }

        $entry = $this->store->entry($pid, $counter, $record, $event, $instance);
        if ($entry !== null) {
            $held = self::heldOutcome($entry);
            if ($held !== null) return $held;
            // A claim: another request is numbering this entry, or died doing it.
            if ($entry['seq'] !== null || $now - $entry['claimed_at'] < self::STALE_CLAIM_SECONDS) return self::out('busy');
            if (!$this->store->releaseClaim($pid, $counter, $record, $event, $instance, $entry['claim_token'])) {
                return self::out('busy');
            }
        }

        $stratum = CounterStore::stratumKey($this->secret, $pid, $counter, isset($at['stratum']) ? $at['stratum'] : []);
        $unit = null;
        if (isset($at['key']) && is_array($at['key'])) {
            $unit = CounterStore::unitKey($this->secret, $pid, $counter, $at['key'], !empty($spec['caseSensitive']),
                isset($at['marks']) && is_array($at['marks']) ? $at['marks'] : []);
            if ($unit === null) return self::out('blank-key');
        }

        $labelOf = isset($at['label']) && is_callable($at['label']) ? $at['label']
            : function ($seq, $repeat) { return (string) (int) $seq; };
        $token = (string) call_user_func($this->tokens);
        $username = isset($at['username']) ? (string) $at['username'] : '';
        $source = isset($at['source']) ? (string) $at['source'] : CounterStore::SOURCE_SAVE;
        if (!$this->store->claimEntry($pid, $counter, $record, $event, $instance, $stratum, $username, $source, $token, $now)) {
            $again = $this->store->entry($pid, $counter, $record, $event, $instance);
            $held = $again === null ? null : self::heldOutcome($again);
            return $held !== null ? $held : self::out('busy');
        }

        $part = null;
        $ownUnit = false;
        if ($unit !== null) {
            $part = (isset($spec['distinct']) && $spec['distinct'] === 'stratum') ? $stratum : CounterStore::NO_PART;
            try {
                $ownUnit = $this->store->claimUnit($pid, $counter, $part, $unit, $record, $event, $instance);
                if (!$ownUnit) {
                    $owner = $this->store->unitOwner($pid, $counter, $part, $unit);
                    if ($owner !== null && $owner['seq'] === null && $this->ownerDied($pid, $counter, $owner, $now)) {
                        // The person was claimed by a request that died before it
                        // gave them a number: the claim is given back once, and
                        // this entry claims them instead.
                        $this->store->releaseUnit($pid, $counter, $part, $unit, $owner['record'], $owner['event_id'], $owner['instance']);
                        $ownUnit = $this->store->claimUnit($pid, $counter, $part, $unit, $record, $event, $instance);
                        $owner = $ownUnit ? null : $this->store->unitOwner($pid, $counter, $part, $unit);
                    }
                }
                if (!$ownUnit) {
                    $mine = $owner !== null && $owner['record'] === $record && $owner['event_id'] === $event && $owner['instance'] === $instance;
                    if (!$mine) {
                        if ($owner !== null && $owner['seq'] !== null) {
                            $label = call_user_func($labelOf, $owner['seq'], true);
                            if ($this->store->markRepeat($pid, $counter, $record, $event, $instance, $token, $owner['seq'], $unit, $label, $now)) {
                                return self::out('repeat', null, $owner['seq'], $label);
                            }
                            return self::out('busy');
                        }
                        // The person's own entry is still being numbered: try again on the next save.
                        $this->store->releaseClaim($pid, $counter, $record, $event, $instance, $token);
                        return self::out('busy');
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
            $seq = $this->store->allocate($pid, $counter, $stratum, isset($spec['from']) ? (int) $spec['from'] : 1, $now);
        } catch (\Throwable $e) {
            // No number was taken: give both claims back, so the next save tries again.
            $this->store->releaseClaim($pid, $counter, $record, $event, $instance, $token);
            if ($ownUnit) $this->store->releaseUnit($pid, $counter, $part, $unit, $record, $event, $instance);
            throw $e;
        }
        $label = call_user_func($labelOf, $seq, false);
        if (!$this->store->assign($pid, $counter, $record, $event, $instance, $token, $seq, $unit, $label, $now)) {
            // The claim was taken over: $seq stays a gap.
            return self::out('busy');
        }
        if ($ownUnit) $this->store->setUnitSeq($pid, $counter, $part, $unit, $seq);
        return self::out('numbered', $seq, null, $label);
    }

    /**
     * Whether the entry that owns a person with no number is gone or is a
     * claim older than STALE_CLAIM_SECONDS, so its request died.
     */
    private function ownerDied($pid, $counter, array $owner, $now)
    {
        $e = $this->store->entry($pid, $counter, $owner['record'], $owner['event_id'], $owner['instance']);
        if ($e === null) return true;
        return $e['status'] === CounterStore::STATUS_CLAIMING && $e['seq'] === null
            && $now - $e['claimed_at'] >= self::STALE_CLAIM_SECONDS;
    }

    /** What an entry that is no claim answers, or null for a claim. */
    private static function heldOutcome(array $entry)
    {
        switch ($entry['status']) {
            case CounterStore::STATUS_ASSIGNED: return self::out('held', $entry['seq'], null, $entry['label']);
            case CounterStore::STATUS_REPEAT:   return self::out('held', null, $entry['repeat_of'], $entry['label']);
            case CounterStore::STATUS_VOID:
            case CounterStore::STATUS_DELETED:  return self::out('void');
        }
        return null;
    }

    private static function out($outcome, $seq = null, $repeatOf = null, $label = null)
    {
        return ['outcome' => $outcome, 'seq' => $seq, 'repeatOf' => $repeatOf, 'label' => $label];
    }
}
