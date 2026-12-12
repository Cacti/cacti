# dispatch: scripts/query_host_partitions.php
query_host_partitions_files='^(scripts/query_host_partitions\.php|tests/fixtures/Core/QueryHostPartitions\.php)$'
run_php_probe tests/fixtures/Core/QueryHostPartitions.php "$query_host_partitions_files" total 4096 100 > /dev/null
run_php_probe tests/fixtures/Core/QueryHostPartitions.php "$query_host_partitions_files" used 4096 U > /dev/null
run_php_probe tests/fixtures/Core/QueryHostPartitions.php "$query_host_partitions_files" total '' 100 > /dev/null
run_php_probe tests/fixtures/Core/QueryHostPartitions.php "$query_host_partitions_files" description '' /var > /dev/null
