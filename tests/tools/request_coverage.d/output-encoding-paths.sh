# dispatch: templates_import.php
output_encoding_files='^((graphs_new|package_import|poller_automation|settings|templates_import)\.php|lib/(clog_webapi|dsdebug|html_filter)\.php|tests/fixtures/Core/OutputEncodingPaths\.php)$'
run_php_probe tests/fixtures/Core/OutputEncodingPaths.php "$output_encoding_files"
for mode in filter purge-get purge-token purge-post rotate-get rotate-post; do
	run_php_probe tests/fixtures/Core/OutputEncodingPaths.php "$output_encoding_files" "$mode"
done
