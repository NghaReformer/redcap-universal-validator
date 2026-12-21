R="D:/SCRIPTS_PATH/redcap-universal-validator/reports/tag-tests-2026-12-12"; W="D:/SCRIPTS_PATH/redcap-universal-validator/.claude/worktrees/test-tag-counter-0b2706"
bash $R/slot.sh acquire db counter
docker exec uvtag-my80 mysql -uroot -puvtest -e "drop database if exists uv_counter_fib_1_104" 2>/dev/null
for e in ma1011 ma105 my80 my57; do echo "=== $e"; bash $R/slot.sh beat db counter; bash $R/dbtest.sh $e counter "$W" tests/rights_counter_db_php.php 10 12 first 2>&1 | tail -40; done
bash $R/slot.sh beat db counter
echo "=== ma1011 lock"; bash $R/dbtest.sh ma1011 counter "$W" tests/rights_counter_db_php.php 2 1 lock 2>&1 | tail -20
echo "=== load"; bash $R/dbtest.sh my80 counter "$W" tests/rights_counter_perf.php load 10000,100000 2>&1 | tail; bash $R/slot.sh beat db counter
bash $R/dbtest.sh my80 counter "$W" tests/rights_counter_perf.php load 400000 2>&1 | tail
bash $R/slot.sh release db counter
