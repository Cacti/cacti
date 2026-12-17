if [[ -f tests/fixtures/Core/CactiFormSubmission.php ]]; then
	for editor in device site; do
		run_probe CactiFormSubmission.php "cacti-form-$editor" "$editor"
	done
fi
