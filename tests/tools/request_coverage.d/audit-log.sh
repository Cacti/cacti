# dispatch: lib/audit.php lib/audit_syslog.php lib/audit_database.php audit.php install/upgrades/1_3_0.php tests/integration/AuditAdoptionMariaDbTest.php lib/poller.php
# The Audit Log behaviour suite and the upgrade probes run in child processes,
# which write their own request coverage when CACTI_PR_RAW_COVERAGE is set.
run_pest_probe tests/Unit/Audit/AuditBehaviourSuiteTest.php '^(lib/audit(_syslog|_database)?\.php|audit\.php|tests/fixtures/Audit/|tests/Unit/Audit/AuditBehaviourSuiteTest\.php)'
run_pest_probe tests/Unit/Installer/Upgrade130AuditTest.php '^(install/upgrades/1_3_0\.php|tests/fixtures/Installer/Upgrade130AuditProbe\.php|tests/Unit/Installer/Upgrade130AuditTest\.php)$'
# The adoption against MariaDB needs the CACTI_DQ_DB_* server of the changed-code workflow
run_pest_probe tests/integration/AuditAdoptionMariaDbTest.php '^(install/upgrades/1_3_0\.php|tests/integration/AuditAdoptionMariaDbTest\.php)$' -d "auto_prepend_file=$PWD/tests/Helpers/RequestCoverage.php"
# The settings a Remote Data Collector receives leave out the state each collector keeps
run_php_probe tests/fixtures/AuditReplicateSettingsProbe.php '^(lib/poller\.php|tests/fixtures/AuditReplicateSettingsProbe\.php)$' audit_last_check audit_enabled
