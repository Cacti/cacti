<?php

declare(strict_types=1);

use PHPUnit\Framework\Assert;

test('all CSV exporters use cacti_csv_write_row rather than manual quote concatenation', function (): void {
	$root = dirname(__DIR__, 2);

	foreach (['automation_devices.php', 'graph_xport.php', 'color.php', 'host.php'] as $file) {
		$src = file_get_contents($root . '/' . $file);
		Assert::assertIsString($src);
		Assert::assertStringContainsString('cacti_csv_write_row(', $src, "$file must use cacti_csv_write_row()");
	}

	$gx = file_get_contents($root . '/graph_xport.php');
	Assert::assertIsString($gx);
	Assert::assertStringNotContainsString('graph_xport_csv_cell', $gx);
});
