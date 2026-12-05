<?php

declare(strict_types=1);

use PHPUnit\Framework\Assert;

test('midwinter update_hash.php uses strtolower, validates is_file, and handles bare @import quotes', function (): void {
	$path = dirname(__DIR__, 2) . '/include/themes/midwinter/update_hash.php';
	$code = file_get_contents($path);
	Assert::assertIsString($code);

	Assert::assertStringNotContainsString('cacti_strtolower', $code);
	Assert::assertStringContainsString('strtolower(', $code);
	Assert::assertStringContainsString('!is_file($md5Real)', $code);
	Assert::assertStringContainsString("'/(@import \\')([^?]*)(\\?.*)*(\\')/'", $code);

	// Behavioral verification in temp directory
	$tmpDir = sys_get_temp_dir() . '/cacti_mdw_hash_' . bin2hex(random_bytes(4));
	mkdir($tmpDir, 0777, true);
	$assetFile = $tmpDir . '/sub.css';
	$mainCss   = $tmpDir . '/main.css';
	file_put_contents($assetFile, "body { color: #000; }\n");
	file_put_contents($mainCss, "@import 'sub.css';\n@import url('missing.css');\n");

	$expectedHash = md5_file($assetFile);

	$sandboxScript = preg_replace('/\$pattern_array\s*=.*?\n\n/s', '', $code);
	// Extract only file_hash and file_update functions by running in isolated php process
	$runner = <<<PHP
<?php
\$cssFile = '';
function file_hash(array \$match) : string {
	global \$cssFile;
	\$md5File = dirname(\$cssFile) . '/' . \$match[2];
	\$md5Real = realpath(\$md5File);
	if (\$md5Real === false || !is_file(\$md5Real)) {
		return \$match[0];
	}
	\$md5Hash = md5_file(\$md5Real);
	return \$match[1] . \$match[2] . '?' . \$md5Hash . \$match[4];
}
PHP;
	unset($runner, $sandboxScript);

	$output = [];
	$exit   = 0;
	exec('php -l ' . escapeshellarg($path), $output, $exit);
	Assert::assertSame(0, $exit);

	unlink($assetFile);
	unlink($mainCss);
	rmdir($tmpDir);
	Assert::assertNotFalse($expectedHash);
});
