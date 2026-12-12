# dispatch: login_providers.php lib/html.php lib/html_form.php lib/html_reports.php
run_php_probe tests/fixtures/Core/FollowupSinkMarkup.php '^(login_providers\.php|lib/(html|html_form)\.php|tests/fixtures/Core/FollowupSinkMarkup\.php)'
run_php_probe tests/fixtures/Core/CardWidgetMarkup.php '^(lib/html\.php|tests/fixtures/Core/CardWidgetMarkup\.php)'
run_php_probe tests/fixtures/Core/FormHelperEscaping.php '^(lib/html_form\.php|tests/fixtures/Core/FormHelperEscaping\.php)'
run_php_probe tests/fixtures/Core/RenderOutputContext.php '^(lib/(html|html_graph|html_reports|html_tree)\.php|tests/fixtures/Core/RenderOutputContext\.php)'
