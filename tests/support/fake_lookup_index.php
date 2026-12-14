<?php
/**
 * tests/support/fake_lookup_index.php - Scan\LookupIndex for the mock suites.
 *
 * The real index needs MySQL (tests/mysql/cases/lookup_index.php). The mock
 * suites run their lookups a second time with this one in its place, to show
 * that the module answers the same through the index as through the read of
 * the whole field. It names every record whose row of a searched field has
 * the value's key, as the real index does, plus one record that holds no such
 * value: the index is a superset, and the module must drop that record when
 * it confirms the candidates against the data table.
 *
 * Both suites' REDCap stand-ins offer tableRows($sql, $params) for a read of
 * one field, which is what this reads, and uv_among_rows() answers the
 * module's read of the named records (FieldValues::recordsAmong) from it.
 *
 * A @UVUNIQUE "max" count reads the index a page at a time
 * (fieldCandidates, compositeCandidates): the records in byte order, those
 * after $after only, at most $limit of them. Those two record every call in
 * $calls, so a suite can see how many pages were read and how large each
 * one was asked to be. $mode makes the index misbehave: 'null' answers
 * nothing (the module reads the data table instead), 'strangers' fills every
 * page with records that hold nothing and never runs out. $pad adds that many
 * records that hold nothing ahead of every real one. $extra names records
 * on every page as well, keys the index has not dropped yet: of records that
 * no longer hold the value, or are no longer there.
 */

if (PHP_SAPI !== 'cli') {
    // A test or a tool, never a page: answer a web request with 404 and stop.
    http_response_code(404);
    exit;
}

final class FakeLookupIndex
{
    /** @var array each [pid, fieldMarks, value] asked */
    public $asked = [];

    /** @var array each paged call: kind ('field' or 'composite'), its arguments and the page it gave */
    public $calls = [];

    /** @var string 'normal', 'null' or 'strangers' (the class docblock) */
    public $mode = 'normal';

    /** @var int records that hold nothing, named ahead of the real ones */
    public $pad = 0;

    /** @var string[] records named on every page whatever they hold (stale keys) */
    public $extra = [];

    /** @var bool the combined entries cannot answer yet: they are being built */
    public $noComposite = false;

    /** @var int the last stranger named */
    private $strangers = 0;

    /**
     * The records whose row of $field has $value's key under $mark, plus one
     * record that does not, a page at a time in byte order.
     */
    public function fieldCandidates($pid, $field, $mark, $value, $after = '', $limit = 0)
    {
        $call = ['kind' => 'field', 'pid' => (int) $pid, 'field' => (string) $field, 'mark' => $mark,
                 'value' => (string) $value, 'after' => (string) $after, 'limit' => (int) $limit];
        $page = null;
        if ($this->mode === 'strangers') {
            $page = $this->strangerPage($limit);
        } elseif ($this->mode !== 'null') {
            $key = \INSPIRE\UniversalValidator\Logic::lookupKey((string) $value, true, $mark);
            $hit = [];
            $all = [];
            $rows = \REDCap::tableRows('SELECT record, field_name, `value` FROM redcap_data WHERE project_id = ? AND field_name = ?',
                [(int) $pid, (string) $field]);
            foreach ($rows as $r) {
                $all[(string) $r[0]] = true;
                if (\INSPIRE\UniversalValidator\Logic::lookupKey((string) $r[2], true, $mark) === $key) $hit[(string) $r[0]] = true;
            }
            $page = $this->page($hit, array_keys($all), $after, $limit);
        }
        $this->calls[] = $call + ['page' => $page];
        return $page;
    }

    /**
     * The records with an entry whose $def['slot'] value has the key of
     * $parts['value'] and whose "with" values have the keys of
     * $parts['with'], in the event $parts['event'] (scope event) or the
     * group $parts['dag'] ('' for none, scope dag), plus one record that does
     * not, a page at a time in byte order.
     *
     * The keys are made by the real index's own code (LookupIndex::
     * compositeMaterials and compositeMaterial), from the rows the data
     * table holds for each record: the event's row with no instance, each
     * repeat instance with its number (instance 1 with none, as REDCap
     * stores it), and the group's id as a __GROUPID__ row. So the repeat map
     * the module hands over in $def['rep'] decides which entries exist, as it
     * does in the real index: a wrong map loses the holders of later
     * instances here too.
     */
    public function compositeCandidates($pid, array $def, array $parts, $after = '', $limit = 0)
    {
        $call = ['kind' => 'composite', 'pid' => (int) $pid, 'def' => $def, 'parts' => $parts,
                 'after' => (string) $after, 'limit' => (int) $limit];
        $page = null;
        if ($this->mode === 'strangers') {
            $page = $this->strangerPage($limit);
        } elseif ($this->mode !== 'null' && !$this->noComposite) {
            $norm = self::real('compositeDef', $def);
            if ($norm !== null) {
                $want = self::real('compositeMaterial', $norm, isset($parts['value']) ? (string) $parts['value'] : '',
                    isset($parts['with']) && is_array($parts['with']) ? $parts['with'] : [],
                    isset($parts['event']) ? (string) $parts['event'] : '', isset($parts['dag']) ? (string) $parts['dag'] : '');
                $fields = self::real('compositeFields', $norm);
                $hit = [];
                foreach (\REDCap::$data as $rec => $node) {
                    if (isset(self::real('compositeMaterials', self::tableRowsOf($node, $fields), $norm)[$want])) $hit[(string) $rec] = true;
                }
                $page = $this->page($hit, array_map('strval', array_keys(\REDCap::$data)), $after, $limit);
            }
        }
        $this->calls[] = $call + ['page' => $page];
        return $page;
    }

    /** A private static method of the real LookupIndex, called with $args. */
    private static function real($name, ...$args)
    {
        $m = new \ReflectionMethod(\INSPIRE\UniversalValidator\Scan\LookupIndex::class, $name);
        $m->setAccessible(true);
        return $m->invoke(null, ...$args);
    }

    /**
     * A record node's rows of $fields as the data table holds them:
     * [field, value, event id, instance], non-blank values only, instance
     * null for an event's row and for instance 1 of a repeat; a group as
     * ['__GROUPID__', its id, event, null].
     */
    private static function tableRowsOf(array $node, array $fields)
    {
        $want = array_flip($fields);
        $idOf = array_flip(array_map('strval', \REDCap::$groups));
        $out = [];
        $group = '';
        $groupEvent = null;
        foreach ($node as $ek => $row) {
            if ($ek === 'repeat_instances' || !is_array($row)) continue;
            foreach ($row as $f => $v) {
                if (isset($want[$f]) && !is_array($v) && (string) $v !== '') $out[] = [(string) $f, (string) $v, (string) $ek, null];
            }
            if (!empty($row['redcap_data_access_group']) && $group === '') {
                $group = (string) $row['redcap_data_access_group'];
                $groupEvent = (string) $ek;
            }
        }
        if (isset($node['repeat_instances']) && is_array($node['repeat_instances'])) {
            foreach ($node['repeat_instances'] as $evt => $byForm) {
                foreach ((array) $byForm as $byInst) {
                    foreach ((array) $byInst as $inst => $row) {
                        if (!is_array($row)) continue;
                        foreach ($row as $f => $v) {
                            if (isset($want[$f]) && !is_array($v) && (string) $v !== '') {
                                $out[] = [(string) $f, (string) $v, (string) $evt, (int) $inst === 1 ? null : (int) $inst];
                            }
                        }
                    }
                }
            }
        }
        if (isset($want['__GROUPID__']) && $group !== '' && isset($idOf[$group])) {
            $out[] = ['__GROUPID__', (string) $idOf[$group], $groupEvent, null];
        }
        return $out;
    }

    /** The paged calls of one kind ('field' or 'composite'), or all of them. */
    public function callsOf($kind = null)
    {
        return array_values(array_filter($this->calls, function ($c) use ($kind) { return $kind === null || $c['kind'] === $kind; }));
    }

    /**
     * $hit's records, one of $others that is not among them, and $pad records
     * that hold nothing, in byte order, after $after, at most $limit (0: all).
     */
    private function page(array $hit, array $others, $after, $limit)
    {
        $names = array_map('strval', array_keys($hit));
        $rest = array_values(array_filter(array_map('strval', $others), function ($r) use ($hit) { return !isset($hit[$r]); }));
        usort($rest, 'strcmp');
        if ($rest) $names[] = $rest[0];
        for ($i = 1; $i <= $this->pad; $i++) $names[] = sprintf('!pad-%04d', $i);
        $names = array_values(array_unique(array_merge($names, array_map('strval', $this->extra))));
        usort($names, 'strcmp');
        $after = (string) $after;
        if ($after !== '') {
            $names = array_values(array_filter($names, function ($r) use ($after) { return strcmp($r, $after) > 0; }));
        }
        return (int) $limit > 0 ? array_slice($names, 0, (int) $limit) : $names;
    }

    /** A full page of records that hold nothing, each after the last one named. */
    private function strangerPage($limit)
    {
        $out = [];
        $n = (int) $limit > 0 ? (int) $limit : 25;
        for ($i = 0; $i < $n; $i++) $out[] = sprintf('~stranger-%06d', ++$this->strangers);
        return $out;
    }

    /** @var array each [pid, fieldMarks, defs] the cron asked for ahead (want) */
    public $wants = [];

    /** @var bool want() throws, as a table that cannot be written does */
    public $wantThrows = false;

    /** LookupIndex::want(): records what was asked for; returns how many entries. */
    public function want($pid, array $fieldMarks, array $defs = [], $now = null)
    {
        if ($this->wantThrows) throw new \RuntimeException('want failed');
        $this->wants[] = [(int) $pid, $fieldMarks, $defs];
        return count($fieldMarks) + count($defs);
    }

    /** LookupIndex::candidatesOfEach(): candidates() for each value. */
    public function candidatesOfEach($pid, $field, $mark, array $values, $most)
    {
        $out = [];
        foreach ($values as $i => $v) {
            $recs = $this->candidates($pid, [$field => $mark], $v);
            $out[$i] = count($recs) > $most ? null : $recs;
        }
        return $out;
    }

    public function candidates($pid, array $fieldMarks, $value)
    {
        $this->asked[] = [(int) $pid, $fieldMarks, (string) $value];
        $hit = [];
        $all = [];
        foreach ($fieldMarks as $f => $mark) {
            $key = \INSPIRE\UniversalValidator\Logic::lookupKey((string) $value, true, $mark);
            $rows = \REDCap::tableRows('SELECT record, field_name, `value` FROM redcap_data WHERE project_id = ? AND field_name = ?',
                [(int) $pid, (string) $f]);
            foreach ($rows as $r) {
                $all[(string) $r[0]] = true;
                if (\INSPIRE\UniversalValidator\Logic::lookupKey((string) $r[2], true, $mark) === $key) $hit[(string) $r[0]] = true;
            }
        }
        foreach ($all as $rec => $_) {
            if (!isset($hit[$rec])) { $hit[$rec] = true; break; }
        }
        foreach ($this->extra as $rec) $hit[(string) $rec] = true;
        return array_map('strval', array_keys($hit));
    }
}

/** Put a FakeLookupIndex in $m in place of the real one; returns it. */
function uv_use_fake_index($m)
{
    $fake = new FakeLookupIndex();
    (function () use ($fake) { $this->lookupIndexer = $fake; })->call($m);
    return $fake;
}

/**
 * The rows FieldValues::recordsAmong reads: the named records' rows of the
 * named fields (of one event when the statement names one), from tableRows.
 * Record names match whatever their letter case, as REDCap's data table
 * matches them by its collation, so a record named in another case comes
 * back under its own name.
 */
function uv_among_rows($sql, array $params)
{
    if (!preg_match('/record IN \(([?, ]*)\) AND field_name IN \(([?, ]*)\)/', $sql, $m)) return [];
    $nr = substr_count($m[1], '?');
    $nf = substr_count($m[2], '?');
    $pid = $params[0];
    $want = array_flip(array_map('strtolower', array_map('strval', array_slice($params, 1, $nr))));
    $fields = array_slice($params, 1 + $nr, $nf);
    $event = strpos($sql, 'AND event_id = ?') !== false ? $params[count($params) - 1] : null;
    $out = [];
    foreach ($fields as $f) {
        $q = 'SELECT record, field_name, `value` FROM redcap_data WHERE project_id = ? AND field_name = ?';
        $p = [$pid, $f];
        if ($event !== null) {
            $q .= ' AND event_id = ?';
            $p[] = $event;
        }
        foreach (\REDCap::tableRows($q, $p) as $r) {
            if (isset($want[strtolower((string) $r[0])])) $out[] = [(string) $r[0], (string) $f, (string) $r[2]];
        }
    }
    return $out;
}
