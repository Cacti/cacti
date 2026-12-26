# dispatch: lib/spikekill.php cli/removespikes.php spikekill.php
run_php_probe tests/Fixtures/Core/SpikekillMutationMatrix.php '^(lib/spikekill\.php|tests/Fixtures/Core/SpikekillMutationMatrix\.php)'
run_php_probe tests/Fixtures/Core/RemoveSpikesHelp.php '^(cli/removespikes\.php|tests/Fixtures/Core/RemoveSpikesHelp\.php)$'
run_php_probe tests/Fixtures/Core/RemoveSpikesBackup.php '^(cli/removespikes\.php|lib/spikekill\.php|tests/Fixtures/Core/RemoveSpikesBackup\.php)$'
run_php_probe tests/Fixtures/Core/SpikekillRequestGate.php '^(spikekill\.php|tests/Fixtures/Core/SpikekillRequestGate\.php)'
