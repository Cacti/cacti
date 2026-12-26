# dispatch: lib/Psr/EventDispatcher.php tests/Fixtures/Psr/LegacyEventHook.php
# The plugin hook bridge needs a global api_plugin_hook_function(), so its
# contract runs in its own process and reports its coverage from there.
run_php_probe tests/Fixtures/Psr/LegacyEventHook.php '^(lib/Psr/EventDispatcher\.php|tests/Fixtures/Psr/LegacyEventHook\.php)$'
