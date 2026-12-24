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
*/

const TEMPLATE_PACKAGE_DIR = __DIR__ . '/../../../../install/templates';

it('lists exactly the shipped template archives in package.manifest', function () {
	$manifest = json_decode((string) file_get_contents(TEMPLATE_PACKAGE_DIR . '/package.manifest'), true, 512, JSON_THROW_ON_ERROR);

	expect($manifest)->toBeArray()->toHaveKey('manifest');

	$manifestFiles = array_column($manifest['manifest'], 'filename');
	$archives      = glob(TEMPLATE_PACKAGE_DIR . '/*.xml.gz') ?: [];

	expect($archives)->not->toBeEmpty();

	$archiveNames = array_map(static fn (string $path): string => basename($path), $archives);
	sort($manifestFiles);
	sort($archiveNames);

	expect($archiveNames)->toBe($manifestFiles);
});

it('ships a well-formed template package whose data source names fit the RRD limit', function (string $archive) {
	$raw = gzdecode((string) file_get_contents(TEMPLATE_PACKAGE_DIR . '/' . $archive));
	expect($raw)->toBeString();

	$pkg = simplexml_load_string($raw);
	expect($pkg)->toBeInstanceOf(SimpleXMLElement::class);
	expect((string) $pkg->info->name)->not->toBe('');

	// Collect every offender so a failure names the file, hash and data source.
	$tooLong = [];

	foreach ($pkg->files->file as $file) {
		$name = (string) $file->name;
		$data = base64_decode((string) $file->data, true);
		expect($data)->toBeString("$archive: $name is not valid base64");

		if (!str_contains($name, '/') && str_ends_with($name, '.xml')) {
			$cacti = simplexml_load_string($data);
			expect($cacti)->toBeInstanceOf(SimpleXMLElement::class, "$archive: $name is not valid XML");

			foreach ($cacti->children() as $node) {
				if (str_starts_with($node->getName(), 'hash_01')) {
					foreach ($node->items->children() as $dsItem) {
						$dsName = (string) $dsItem->data_source_name;

						if (strlen($dsName) > 19) {
							$tooLong[] = "$name {$node->getName()}: '$dsName' is " . strlen($dsName) . ' characters, RRDtool allows 19';
						}
					}
				}
			}
		}
	}

	expect($tooLong)->toBe([]);
})->with(function () {
	foreach (glob(TEMPLATE_PACKAGE_DIR . '/*.xml.gz') ?: [] as $path) {
		yield basename($path) => [basename($path)];
	}
});
