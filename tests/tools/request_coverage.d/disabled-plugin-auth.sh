# dispatch: include/auth.php
disabled_plugin_auth_files='^(include/auth\.php|lib/plugins\.php|tests/fixtures/Core/DisabledPluginAuthProbe\.php)$'
for mode in html json text ajax allowed denied plugins; do
	run_php_probe tests/fixtures/Core/DisabledPluginAuthProbe.php "$disabled_plugin_auth_files" "$mode"
done
