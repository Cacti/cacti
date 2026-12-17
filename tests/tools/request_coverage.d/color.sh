# dispatch: color.php color_templates.php graphs.php
run_php_probe tests/Fixtures/Core/ColorMarkup.php '^((color|color_templates)\.php|lib/(api_aggregate|html|html_form)\.php|tests/Fixtures/Core/ColorMarkup\.php)$'
run_php_probe tests/Fixtures/Core/ColorPage.php '^(color\.php|lib/functions\.php|tests/Fixtures/Core/ColorPage\.php)$'
run_php_probe tests/Fixtures/Core/ColorTemplatePage.php '^(color_templates\.php|tests/Fixtures/Core/ColorTemplatePage\.php)$'
run_php_probe tests/Fixtures/Core/ColorQueries.php '^(graphs\.php|lib/utility\.php|tests/Fixtures/Core/ColorQueries\.php)$'
