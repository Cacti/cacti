<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 |                                                                         |
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 | as published by the Free Software Foundation; either version 2          |
 | of the License, or (at your option) any later version.                  |
 |                                                                         |
 | This program is distributed in the hope that it will be useful,         |
 | but WITHOUT ANY WARRANTY; without even the implied warranty of          |
 | MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the           |
 | GNU General Public License for more details.                            |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
 | This code is designed, written, and maintained by the Cacti Group. See  |
 | about.php and/or the AUTHORS file for specific developer information.   |
 +-------------------------------------------------------------------------+
 | http://www.cacti.net/                                                   |
 +-------------------------------------------------------------------------+
*/

declare(strict_types=1);

use PHPUnit\Framework\Assert;

test('midwinter update_hash.php hashes existing @import files and skips missing files at runtime', function (): void {
	$path = dirname(__DIR__, 2) . '/include/themes/midwinter/update_hash.php';
	$code = file_get_contents($path);
	Assert::assertIsString($code);

	$tmpDir = sys_get_temp_dir() . '/cacti_mdw_app_' . bin2hex(random_bytes(4));
	$cssDir = $tmpDir . '/css';
	mkdir($cssDir, 0777, true);
	$assetFile = $cssDir . '/sub.css';
	$mainCss   = $cssDir . '/main.css';
	file_put_contents($assetFile, "body { color: #000; }\n");
	file_put_contents($mainCss, "@import 'sub.css';\n@import url('missing.css');\n");

	$expectedHash = md5_file($assetFile);
	Assert::assertIsString($expectedHash);

	// Execute update_hash.php against the temporary CSS directory
	$scriptCopy = $tmpDir . '/update_hash.php';
	copy($path, $scriptCopy);

	$out  = [];
	$exit = 0;
	exec('cd ' . escapeshellarg($tmpDir) . ' && php ' . escapeshellarg($scriptCopy), $out, $exit);
	Assert::assertSame(0, $exit);

	$updated = file_get_contents($mainCss);
	Assert::assertIsString($updated);
	Assert::assertStringContainsString("@import 'sub.css?$expectedHash';", $updated);
	Assert::assertStringContainsString("@import url('missing.css');", $updated);

	unlink($scriptCopy);
	unlink($assetFile);
	unlink($mainCss);
	rmdir($cssDir);
	rmdir($tmpDir);
});
