# dispatch: scripts/ss_multicpu_avg.php
run_pest_probe tests/Unit/Scripts/MulticpuAvgMissingDataTest.php '^(scripts/ss_multicpu_avg\.php|tests/Unit/Scripts/MulticpuAvgMissingDataTest\.php)$' -d "auto_prepend_file=$PWD/tests/Helpers/RequestCoverage.php"
