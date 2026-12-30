# dispatch: lib/functions.php lib/plugins.php
run_pest_probe tests/Unit/Core/CurrentPageResolutionTest.php '^(lib/functions|tests/Unit/Core/CurrentPageResolutionTest)\.php$' -d "auto_prepend_file=$PWD/tests/Helpers/RequestCoverage.php"
run_pest_probe tests/Unit/Plugin/LinkedPluginDirectoryTest.php '^(lib/plugins|tests/Unit/Plugin/LinkedPluginDirectoryTest|tests/fixtures/Core/LinkedPluginLookup)\.php$' -d "auto_prepend_file=$PWD/tests/Helpers/RequestCoverage.php"
