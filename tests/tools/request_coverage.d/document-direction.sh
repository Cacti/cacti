# dispatch: include/global_languages.php graph_realtime.php
run_php_probe tests/Unit/fixtures/document_direction_probe.php '^(include/global_languages\.php|include/top_general_header\.php|lib/auth\.php|tests/Unit/fixtures/(document_direction_probe|i18n_probe_bootstrap)\.php)'
run_php_probe tests/fixtures/Core/RealtimeDocumentShell.php '^(graph_realtime\.php|tests/fixtures/Core/RealtimeDocumentShell\.php)$' disabled
