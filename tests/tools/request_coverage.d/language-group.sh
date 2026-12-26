# dispatch: include/global_languages.php
# The language selector must not override the language of a User Group for a member who may not keep custom settings.
run_php_probe tests/Fixtures/Core/GroupUserSettings.php '^(include/global_languages\.php|tests/Fixtures/Core/GroupUserSettings\.php)$' language-request
