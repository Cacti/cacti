# dispatch: lib/rrd.php lib/api_aggregate.php lib/html.php
run_php_probe tests/Fixtures/Core/RrdInfoHtmlEscape.php '^(lib/rrd\.php|tests/Fixtures/Core/RrdInfoHtmlEscape\.php)'
run_php_probe tests/Fixtures/Core/GraphItemsListMarkup.php '^(lib/html\.php|tests/Fixtures/Core/GraphItemsListMarkup\.php)'
run_php_probe tests/Fixtures/Unit/aggregate_label_render_probe.php '^(lib/(api_aggregate|html)\.php|tests/Fixtures/Unit/aggregate_label_render_probe\.php)'
run_php_probe tests/Fixtures/Unit/aggregate_label_render_probe.php '^(lib/(api_aggregate|html)\.php|tests/Fixtures/Unit/aggregate_label_render_probe\.php)' graph '<em>Literal label</em>'
