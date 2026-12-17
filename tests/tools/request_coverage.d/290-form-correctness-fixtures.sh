# dispatch: user_admin.php lib/timespan_settings.php
# These tests also run under Pest; the request coverage helper they load
# credits the lines they run from a source slice or a child process to the real files.
for mode in missing present; do
	run_php_probe tests/Fixtures/UserCopyMissingTemplateProbe.php '^(user_admin\.php|tests/Fixtures/UserCopyMissingTemplateProbe\.php)$' "$mode"
done
run_pest_probe tests/Unit/Core/TimespanPresetValidationTest.php '^(lib/timespan_settings\.php|tests/Unit/Core/TimespanPresetValidationTest\.php)$'
