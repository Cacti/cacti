if [[ -f tests/Fixtures/Core/ValidationErrorPage.php ]]; then
	for mode in array scalar secret json; do
		run_probe ValidationErrorPage.php "validation-error-$mode" "$mode"
	done
fi
