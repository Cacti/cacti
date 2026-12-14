<?php
// Standalone on Windows or Unix; no live router, shell, or Cacti database required.
require_once __DIR__ . '/CiscoFixture.php';
$root = sys_get_temp_dir() . '/cisco process ' . bin2hex(random_bytes(6));
mkdir($root);
mkdir($root . '/scripts');
mkdir($root . '/lib');
file_put_contents($root . '/lib/snmp.php', '<?php');
cisco_fixture_copy($root, 'scripts/ss_cisco_health.php');
try {
	require $root . '/scripts/ss_cisco_health.php';
	foreach (['cisco_health_binary_get', 'cisco_health_binary_get_files'] as $run) {
		$script = $root . '/numeric get.php';
		file_put_contents($script, '<?php echo 42;');
		if ($run([PHP_BINARY, $script], 2, '2', true) !== '42') {
			throw new RuntimeException('Numeric process result failed');
		}
		file_put_contents($script, '<?php sleep(10);');
		$start = hrtime(true);
		if ($run([PHP_BINARY, $script], 1, '2', true) !== 'U' || hrtime(true) - $start > 5000000000) {
			throw new RuntimeException('Process timeout failed');
		}
	}
	echo 'PASS: direct numeric process and bounded timeout on ' . PHP_OS_FAMILY . PHP_EOL;
} finally {
	foreach ([$root . '/numeric get.php', $root . '/scripts/ss_cisco_health.php', $root . '/lib/snmp.php'] as $file) {
		if (is_file($file)) {
			unlink($file);
		}
	}
	rmdir($root . '/scripts');
	rmdir($root . '/lib');
	rmdir($root);
}
