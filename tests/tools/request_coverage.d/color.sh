# dispatch: color.php color_templates.php graphs.php
run_php_probe tests/fixtures/Core/ColorMarkup.php '^((color|color_templates)\.php|lib/(api_aggregate|html|html_form)\.php|tests/fixtures/Core/ColorMarkup\.php)$'
run_php_probe tests/fixtures/Core/ColorPage.php '^(color\.php|lib/functions\.php|tests/fixtures/Core/ColorPage\.php)$'
run_php_probe tests/fixtures/Core/ColorTemplatePage.php '^(color_templates\.php|tests/fixtures/Core/ColorTemplatePage\.php)$'
run_php_probe tests/fixtures/Core/ColorQueries.php '^(graphs\.php|lib/utility\.php|tests/fixtures/Core/ColorQueries\.php)$'
