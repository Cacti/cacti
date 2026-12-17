# dispatch: script_server.php lib/script_server.php
script_server_loop_files='^(script_server\.php|lib/script_server\.php|tests/Fixtures/Core/ScriptServerRequestLoop\.php)$'
run_php_probe tests/Fixtures/Core/ScriptServerRequestLoop.php "$script_server_loop_files" work
run_php_probe tests/Fixtures/Core/ScriptServerRequestLoop.php "$script_server_loop_files" standalone
