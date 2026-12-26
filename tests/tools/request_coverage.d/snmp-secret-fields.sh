# dispatch: host.php automation_snmp.php managers.php cli/add_device.php lib/html_form.php
run_pest_probe tests/Unit/Ui/Html/SnmpSecretFieldsTest.php '^((host|automation_snmp|managers|cli/add_device|lib/html_form)\.php|tests/Unit/Ui/Html/SnmpSecretFieldsTest\.php)$' -d "auto_prepend_file=$PWD/tests/Helpers/RequestCoverage.php"
