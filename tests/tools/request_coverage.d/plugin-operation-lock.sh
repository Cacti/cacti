# dispatch: lib/plugins.php
for test in tests/Unit/Plugin/PluginInstallerTest.php tests/Integration/PluginOperationLockConnectionMariaDbTest.php; do
	run_pest_probe "$test" '^lib/plugins\.php$' -d "auto_prepend_file=$PWD/tests/Helpers/RequestCoverage.php"
done
