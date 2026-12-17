# dispatch: host.php sites.php color.php cdef.php lib/functions.php
run_php_probe tests/Fixtures/Core/EditorUnknownIds.php '^((host|sites|color|cdef)\.php|tests/Fixtures/Core/EditorUnknownIds\.php)$'
run_php_probe tests/Fixtures/Core/HostExportCsv.php '^((host|lib/functions)\.php|tests/Fixtures/Core/HostExportCsv\.php)$'
