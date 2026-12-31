# dispatch: automation_devices.php include/global_languages.php
# These probes also run under Pest, in a child process whose lines are not counted there.
for arguments in '42' '0' '42 gone'; do
	# shellcheck disable=SC2086
	run_php_probe tests/fixtures/Core/DiscoveredDeviceAddProbe.php '^(automation_devices\.php|tests/fixtures/Core/DiscoveredDeviceAddProbe\.php)$' $arguments
done
# forced language, user id, guest account
run_php_probe tests/fixtures/Core/LanguageRequestProbe.php '^(include/global_languages\.php|tests/fixtures/Core/LanguageRequestProbe\.php)$' '' 5 3
run_php_probe tests/fixtures/Core/LanguageRequestProbe.php '^(include/global_languages\.php|tests/fixtures/Core/LanguageRequestProbe\.php)$' '' 3 3
run_php_probe tests/fixtures/Core/LanguageRequestProbe.php '^(include/global_languages\.php|tests/fixtures/Core/LanguageRequestProbe\.php)$' fr-FR 5 ''
