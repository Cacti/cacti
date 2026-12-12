if [[ -f tests/fixtures/Core/ValidationErrorPage.php ]]; then
	for mode in array scalar; do
		run_probe ValidationErrorPage.php "validation-error-$mode" "$mode"
	done
fi
