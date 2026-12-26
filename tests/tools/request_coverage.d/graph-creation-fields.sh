# dispatch: lib/graph_creation_fields.php graphs_new.php
# The validators are loaded into the test from slices of the source, and the save
# handler ends the request with exit, so each runs where the request coverage
# helper can credit it to the production file.
run_pest_probe tests/Unit/Core/Templates/GraphCreationOverrideTest.php '^(lib/graph_creation_fields\.php|tests/Unit/Core/Templates/GraphCreationOverrideTest\.php)$' -d "auto_prepend_file=$PWD/tests/Helpers/RequestCoverage.php"
run_php_probe tests/fixtures/Core/GraphsNewSave.php '^(graphs_new\.php|lib/graph_creation_fields\.php|tests/fixtures/Core/GraphsNewSave\.php)$'
run_php_probe tests/fixtures/Core/GraphsNewSave.php '^(graphs_new\.php|lib/graph_creation_fields\.php|tests/fixtures/Core/GraphsNewSave\.php)$' resend
