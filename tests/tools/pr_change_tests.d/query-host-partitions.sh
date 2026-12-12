if [[ -f tests/fixtures/Core/QueryHostPartitions.php ]]; then
	run_probe QueryHostPartitions.php query-host-partitions-total total 4096 100 > /dev/null
	run_probe QueryHostPartitions.php query-host-partitions-failed used 4096 U > /dev/null
	run_probe QueryHostPartitions.php query-host-partitions-missing-unit total '' 100 > /dev/null
	run_probe QueryHostPartitions.php query-host-partitions-passthrough description '' /var > /dev/null
fi
