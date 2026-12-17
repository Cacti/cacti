# dispatch: include/global_languages.php graph_realtime.php
run_php_probe tests/Fixtures/Unit/document_direction_probe.php '^(include/global_languages\.php|include/top_general_header\.php|lib/auth\.php|tests/Fixtures/Unit/(document_direction_probe|i18n_probe_bootstrap)\.php)'
run_php_probe tests/Fixtures/Core/RealtimeDocumentShell.php '^(graph_realtime\.php|tests/Fixtures/Core/RealtimeDocumentShell\.php)$' disabled
