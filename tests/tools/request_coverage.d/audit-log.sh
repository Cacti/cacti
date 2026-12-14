# dispatch: lib/audit.php lib/audit_syslog.php lib/audit_database.php audit.php install/upgrades/1_3_0.php
# The Audit Log behaviour suite and the upgrade probes run in child processes,
# which write their own request coverage when CACTI_PR_RAW_COVERAGE is set.
run_pest_probe tests/Unit/Audit/AuditBehaviourSuiteTest.php '^(lib/audit(_syslog|_database)?\.php|audit\.php|tests/fixtures/Audit/|tests/Unit/Audit/AuditBehaviourSuiteTest\.php)'
run_pest_probe tests/Unit/Installer/Upgrade130AuditTest.php '^(install/upgrades/1_3_0\.php|tests/fixtures/Installer/Upgrade130AuditProbe\.php|tests/Unit/Installer/Upgrade130AuditTest\.php)$'
