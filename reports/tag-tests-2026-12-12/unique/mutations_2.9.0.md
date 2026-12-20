# Database mutations of the value index and @UVCOUNTER on 2.9.0 (c8f329e), 2026-12-20

Run on MariaDB 10.11 alone, one PHP process at a time, in the container `uvtag-unique-run`, with the db slot. The
runner (`temporal_db_mutations.py` in this folder; `python temporal_db_mutations.py c8f329e ma1011` from the worktree root, at that commit) changes one line of `php/Scan/LookupIndex.php` or `php/Scan/CounterStore.php`,
runs the module's database cases (`lookup_index,lookup_walk` or `counter`) and puts the line back.

## Result

| | Count |
|---|---|
| Run on 2.9.0, killed | 43 |
| Survived | 0 |
| Not run on 2.9.0 | 17 |

The log below names the first failing check of each kill.

The run stopped at 13:07 because free memory fell to 1.8 GB (limit 3 GB). The timings and the load test were not
run for the same reason.

## Not run on 2.9.0

- The 3 mutations new in 2.9.0, of the batch question of `@UVEXISTS` (827f808): "a batch question names every
  record of a value many hold", "asks for one key a statement", "looks a text of several lines up by one key only".
  My selection left them out by mistake; it is fixed for the next run.
- The 3 of `tests/counter_mutations.py` that need a database.
- 11 that were run and killed on 2026-12-14 on the code of `fix/unique-findings`, not on 2.9.0: the 7 of the keys
  and 4 of the daily look ("an entry a few saves behind", "a small field that lost every key", "a combined entry is
  never looked at", "the daily look does not say where to go on").

The code the batch mutations change is new in 2.9.0, so no mutation has yet run against it on a database.

## The counter race

The unchanged `counter` case of 2.9.0 failed 2 of 5 runs on MariaDB 10.11 and passed the one run on MySQL 8.0.
Both times the same two checks failed: "each deleted record retired exactly once" and "and each made again holds
one new number, 21 to 40" (`tests/mysql/cases/counter.php:358`). This is the race the `@UVCOUNTER` session
reported. For the counter mutations the runner retries up to 3 times and counts a kill only when another check fails
or the two fail 3 times in a row.

## Log

```
BASE lookup_index,lookup_walk: exit 0 scan_store_mysql: 259 checks, 0 failure(s)
BASE counter: exit 1 scan_store_mysql: 58 checks, 2 failure(s)
BASE lookup_index,lookup_walk: exit 0 scan_store_mysql: 259 checks, 0 failure(s) (runs: 1)
BASE counter: exit 0 scan_store_mysql: 58 checks, 0 failure(s) (runs: 1)
killed	event id 0 accepted in a repeat bucket	49s, 1 run(s)	FAIL: composite: nor is a repeat bucket that is not an event id and a form name or blank
killed	a letter-case twin's rows taken into a batch	45s, 1 run(s)	FAIL: composite: a record whose letter-case twin was indexed again keeps its keys (got [["CV"],4])
killed	a build paused under another secret goes on past the sync	52s, 1 run(s)	FAIL: composite: a build paused under one secret does not go on past a sync under another (got [])
killed	an entry the sync cannot keep goes on answering	49s, 1 run(s)	FAIL: keyed: after a sync under another secret, the first secret's field finds a value changed meanwhile (got [])
killed	another project's log row read	214s, 1 run(s)	FAIL: composite: a log row of another project costs no read of definitions or changes
killed	a build past BUILD_STALE not kept current	55s, 1 run(s)	FAIL: lookup index: a build past BUILD_STALE is kept current, so when it ends the field holds the change
killed	LKE-1: a log of recent rows only resets every field on each sync	58s, 1 run(s)	FAIL: LKE-1: on a log whose every row is newer than an hour, a lookup of two built fields answers from their keys (got [null,"building"])
killed	LKE-2: a late row skipped for a record indexed since	48s, 1 run(s)	FAIL: LKE-2: a late row of a record indexed since at a higher position is seen (got [[],null])
killed	LKE-3: a cron build of a field ends without the saves made meanwhile	53s, 1 run(s)	FAIL: LKE-3: ...and the key of the value the build had read is gone (got [["P1","P3"],null])
killed	LKE-3: a cron build of a composite ends without the saves made meanwhile	70s, 1 run(s)	FAIL: lookup index: an edit is seen by the next lookup
killed	a new spec leaves the old build able to finish	86s, 1 run(s)	FAIL: composite: a walk past its deadline pauses after its first page of 500 (got [{"built":1,"dropped":0,"waiting":0,"left":0,"synced":0,"why":[]},[""]])
killed	a field to wipe is written before its old keys go	71s, 1 run(s)	FAIL: wipe: a field to wipe the cron cannot clear in time writes no key and keeps wipe set (got [{"built":1,"dropped":0,"waiting":0,"left":0,"synced":0,"why":[]},["1","0"
killed	a field to wipe the cron ran out of time on is written anyway	86s, 1 run(s)	FAIL: wipe: a field to wipe the cron cannot clear in time writes no key and keeps wipe set (got [{"built":1,"dropped":0,"waiting":0,"left":0,"synced":0,"why":[]},["1",
killed	a plain build leaves an older generation's keys	120s, 1 run(s)	FAIL: lookup index: after the refresh the unlogged value is found, and its old key is gone
killed	a composite build leaves an older generation's keys	137s, 1 run(s)	FAIL: composite: a field that does not repeat there counts only on instance 1
killed	keys deleted before the field stops answering	116s, 1 run(s)	FAIL: wipe: a field to wipe the cron cannot clear in time writes no key and keeps wipe set (got [{"built":1,"dropped":0,"waiting":0,"left":0,"synced":0,"why":[]},["1","0"
killed	a composite counted by its first field's rows	87s, 1 run(s)	FAIL: wipe: a field to wipe the cron cannot clear in time writes no key and keeps wipe set (got [{"built":1,"dropped":0,"waiting":0,"left":0,"synced":0,"why":[]},["1","0"
killed	a large field is listed, never walked	93s, 1 run(s)	FAIL: composite: a walk build reads the record index and never lists the field (got [{"built":1,"dropped":0,"waiting":0,"left":0,"synced":3,"why":[]},0])
killed	the walk taken however few records hold the field	182s, 1 run(s)	FAIL: composite: a large field few records hold is listed, not walked, over a complete index (got ["W02","W04"])
killed	a cursor of no known way resumed as a listing	82s, 1 run(s)	FAIL: composite: a cursor of no known way starts the build again (got [{"built":1,"dropped":0,"waiting":0,"left":0,"synced":0,"why":[]},["W21","W23","W25","W27","W29","w0
killed	a resumed walk starts from the first record	89s, 1 run(s)	FAIL: lookup index: 305 values in one question give the records each gives alone
killed	a walk cursor resumed as a listing cursor	77s, 1 run(s)	FAIL: composite: a walk resumed over an index REDCap no longer calls complete lists the field from the start (got {"built":1,"dropped":0,"waiting":0,"left":0,"synced":0,"
killed	a walk page that failed ends the build as done	88s, 1 run(s)	FAIL: composite: a walk whose page cannot be read lists the field from the start instead (got [{"built":1,"dropped":0,"waiting":0,"left":0,"synced":0,"why":[]},[]])
killed	a walk page that failed fails the build on every run	89s, 1 run(s)	FAIL: composite: a walk whose page cannot be read lists the field from the start instead (got [{"built":0,"dropped":0,"waiting":1,"left":0,"synced":0,"why":{"building":1}
killed	a listing that failed ends the build as done	107s, 1 run(s)	FAIL: composite: a listing that cannot be read is not marked built (got [[],["1"]])
killed	one listing only	73s, 1 run(s)	FAIL: composite: a listing build reads 5 records a time in byte order, 3 reads for 12, and keys the 11 with a value once (got [1,["10","100","9","A1","Ab"],5])
killed	the listing asks for no extra id	80s, 1 run(s)	FAIL: composite: a listing build reads 5 records a time in byte order, 3 reads for 12, and keys the 11 with a value once (got [1,["10","100","9","A1","Ab"],5])
killed	maintain leaves the entries of another version	76s, 1 run(s)	FAIL: FRM-7: a field keyed under version 1 is dropped with its keys by the next cron pass (got {"built":0,"dropped":0,"waiting":0,"left":0,"synced":0,"why":[]})
killed	maintain drops entries without a secret	120s, 1 run(s)	FAIL: FRM-7: with no secret the index answers nothing and sends no statement
killed	deletes run past the deadline	262s, 1 run(s)	FAIL: wipe: a field to wipe the cron cannot clear in time writes no key and keeps wipe set (got [{"built":1,"dropped":0,"waiting":0,"left":0,"synced":0,"why":[]},["1","0"
killed	maintain drops a field past its deadline	76s, 1 run(s)	FAIL: drop: out of time inside an old entry's keys, it stops between pages and keeps the entry (got [{"built":0,"dropped":1,"waiting":0,"left":0,"synced":0,"why":[]},0])
killed	a field left part way is dropped anyway	125s, 1 run(s)	FAIL: drop: out of time inside an old entry's keys, it stops between pages and keeps the entry (got [{"built":0,"dropped":1,"waiting":0,"left":0,"synced":0,"why":[]},1])
killed	a dropped entry answers while its keys go	76s, 1 run(s)	FAIL: drop: out of time inside an old entry's keys, it stops between pages and keeps the entry (got [{"built":0,"dropped":0,"waiting":0,"left":1,"synced":0,"why":[]},1])
killed	want marks a field the cron's alone	94s, 1 run(s)	FAIL: want: a field not kept yet is written unbuilt under its spec, asked now, not wanted (got [2,{"spec":"2.8a6e57ce|text","ready":0,"wanted":1,"gen":0,"building":0,"ask
killed	the cron leaves a field not built to a lookup	79s, 1 run(s)	FAIL: lookup index: the cron builds the fields left reset, with no lookup asking (got {"built":0,"dropped":0,"waiting":0,"left":0,"synced":0,"why":[]})
killed	want replaces the spec of a field that answers	75s, 1 run(s)	FAIL: want: a field that answers keeps its spec, keys and build; only asked moves on (got [{"spec":"2.8a6e57ce|text","ready":1,"wanted":0,"gen":2,"building":0,"asked":179
killed	want keeps the spec of an older key version	78s, 1 run(s)	FAIL: want: a field keyed under an older key version takes this one, to be built again (got [{"spec":"1|text","ready":1,"wanted":0,"gen":2,"building":0,"asked":1797766660
BASE lookup_index,lookup_walk: exit 0 scan_store_mysql: 259 checks, 0 failure(s) (runs: 1)
BASE counter: exit 0 scan_store_mysql: 58 checks, 0 failure(s) (runs: 1)
killed	asked moves back	73s, 1 run(s)	FAIL: want: ...and asked never moves back
killed	want saves no composite definition	70s, 1 run(s)	FAIL: want: ...and the cron builds it from the saved definition, before any lookup asks (got [{"built":0,"dropped":1,"waiting":0,"left":0,"synced":0,"why":[]},null])
killed	want writes a name that is no field	76s, 1 run(s)	FAIL: want: a field not kept yet is written unbuilt under its spec, asked now, not wanted (got [4,{"spec":"2.8a6e57ce|text","ready":0,"wanted":0,"gen":0,"building":0,"ask
killed	a text of several lines is looked up by its new key only	84s, 1 run(s)	FAIL: wipe: a field to wipe the cron cannot clear in time writes no key and keeps wipe set (got [{"built":1,"dropped":0,"waiting":0,"left":0,"synced":0,"why":[]},["1","0"
killed	a combination with a text of several lines is looked up by its new key only	75s, 1 run(s)	FAIL: lines: the entries 2.6 built answer too, until they are built again (got [["L7"],["L7"],[]])
killed	an entry without its keys is left as it is	74s, 1 run(s)	FAIL: verify: ...until the daily look resets it (got [{"next":null,"looked":22,"lost":1},{"#":1,"addr":1}])
```
