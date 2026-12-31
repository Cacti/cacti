# dispatch: lib/auth.php lib/template.php lib/utility.php
# The role augmentation function is loaded into its test from a slice of the
# source, and the Data Input whitelist verdicts are computed in a child process
# per whitelist state, so each runs where the request coverage helper can
# credit it to the production file.
run_pest_probe tests/Unit/Security/Auth/AuthAugmentRolesTest.php '^(lib/auth\.php|tests/Unit/Security/Auth/AuthAugmentRolesTest\.php)$' -d "auto_prepend_file=$PWD/tests/Helpers/RequestCoverage.php"
for whitelist_state in unset valid mismatch missing empty garbage scalar; do
	run_php_probe tests/fixtures/Core/DataInputWhitelistProbe.php '^(lib/(template|utility)\.php|tests/fixtures/Core/DataInputWhitelistProbe\.php|tests/Unit/Core/Templates/(DataInputWhitelistTest|TemplateExchangeFixture)\.php)$' "$whitelist_state"
done
