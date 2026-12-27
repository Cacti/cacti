# dispatch: sites.php lib/api_device.php
management_save_files='^((sites)\.php|lib/(api_device|variables)\.php|tests/fixtures/Core/ManagementSave\.php)$'
for scenario in device-invalid device-hostname-option device-save-failure device-disable device-migrate device-unchanged device-hash-directory device-stream device-v3-priv-short device-v3-priv-valid limited-titles site-rename site-notes site-save-failure site-delete site-delete-failure site-rename-lookup-failure site-delete-lookup-failure; do
	run_php_probe tests/fixtures/Core/ManagementSave.php "$management_save_files" "$scenario" > /dev/null
done
