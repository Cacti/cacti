if [[ -f tests/fixtures/Core/ManagementSave.php ]]; then
	for scenario in device-invalid device-save-failure device-disable device-migrate device-unchanged device-hash-directory device-stream limited-titles site-rename site-notes site-save-failure site-delete site-delete-failure site-rename-lookup-failure site-delete-lookup-failure; do
		run_probe ManagementSave.php "management-save-$scenario" "$scenario" > /dev/null
	done
fi
