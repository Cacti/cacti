# dispatch: login_providers.php lib/html.php lib/html_form.php lib/html_reports.php
run_php_probe tests/Fixtures/Core/FollowupSinkMarkup.php '^(login_providers\.php|lib/(html|html_form)\.php|tests/Fixtures/Core/FollowupSinkMarkup\.php)'
run_php_probe tests/Fixtures/Core/CardWidgetMarkup.php '^(lib/html\.php|tests/Fixtures/Core/CardWidgetMarkup\.php)'
run_php_probe tests/Fixtures/Core/FormHelperEscaping.php '^(lib/html_form\.php|tests/Fixtures/Core/FormHelperEscaping\.php)'
run_php_probe tests/Fixtures/Core/RenderOutputContext.php '^(lib/(html|html_graph|html_reports|html_tree)\.php|tests/Fixtures/Core/RenderOutputContext\.php)'
