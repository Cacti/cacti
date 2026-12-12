if [[ -f tests/fixtures/Core/DirectPageLoad.php ]]; then
	for mode in pages pageless import import-pageless import-verify; do
		run_probe DirectPageLoad.php "direct-page-load-$mode" "$mode"
	done
fi
add_browser_spec direct-page-notice
