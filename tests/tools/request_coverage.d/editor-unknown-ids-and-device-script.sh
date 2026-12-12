# dispatch: host.php sites.php color.php cdef.php lib/functions.php
run_php_probe tests/fixtures/Core/EditorUnknownIds.php '^((host|sites|color|cdef)\.php|tests/fixtures/Core/EditorUnknownIds\.php)$'
run_php_probe tests/fixtures/Core/HostExportCsv.php '^((host|lib/functions)\.php|tests/fixtures/Core/HostExportCsv\.php)$'
