# dispatch: lib/boost.php lib/poller.php lib/rrd.php poller_boost.php
boost_rrd_paths='^(lib/(boost|poller|rrd)\.php|poller_boost\.php|tests/fixtures/(ProbeLoader|PollerOutputProbe|Core/RrdCreation/(root_)?probe)\.php)$'
for scenario in first middle ok-substring archive-copy temp-create tail ack-create ack-insert ack-delete archive-ok ack-empty no-path scalar named-pair multi manual orphan fanout mapping-failure unused-failure unused-all; do
	run_php_probe tests/fixtures/BoostOnDemandFailureProbe.php "$boost_rrd_paths" "$scenario" > /dev/null
done
for scenario in coercion fanout fanout-orphan manual-query-failure orphan-query-failure; do
	run_php_probe tests/fixtures/PollerOutputProbe.php "$boost_rrd_paths" "$scenario" > /dev/null
done
for caller in poller boost; do
	run_php_probe tests/fixtures/Core/RrdCreation/probe.php "$boost_rrd_paths" "$caller" > /dev/null
done
run_php_probe tests/fixtures/Core/RrdCreation/root_probe.php "$boost_rrd_paths" > /dev/null
