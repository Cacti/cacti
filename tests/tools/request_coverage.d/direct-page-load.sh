# dispatch: graph_xport.php
direct_page_load_files='^((graph_image|graph_json|graph_xport|package)\.php|lib/package\.php|tests/fixtures/Core/DirectPageLoad\.php)$'
for mode in pages pageless; do
	run_php_probe tests/fixtures/Core/DirectPageLoad.php "$direct_page_load_files" "$mode"
done
