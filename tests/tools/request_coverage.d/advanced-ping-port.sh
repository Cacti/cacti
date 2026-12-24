# dispatch: scripts/ss_fping.php
run_pest_probe tests/Unit/Scripts/AdvancedPingPortTest.php '^(scripts/ss_fping\.php|tests/Unit/Scripts/AdvancedPingPortTest\.php)$' -d "auto_prepend_file=$PWD/tests/Helpers/RequestCoverage.php"
