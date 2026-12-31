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

require_once dirname(__DIR__, 4) . '/lib/package_import.php';

it('groups shared templates and keeps changes and files separate by package', function () : void {
	$templates = [];
	$files     = [];
	$graph     = [
		'hash'   => 'shared',
		'title'  => 'Traffic',
		'result' => 'preview',
		'dep'    => ['interface' => 'met'],
	];

	$names = $GLOBALS['hash_type_names'] ?? null;

	try {
		$GLOBALS['hash_type_names'] = ['graph_template' => 'Graph Template'];

		foreach (['Router' => 'new', 'Switch' => 'updated'] as $package => $status) {
			$items = [
				'graph_template' => [$graph + ['type' => $status, 'new_items' => [$package . ' traffic']]],
				'files'          => ['scripts/traffic.php' => 'found'],
			];
			package_prepare_import_array($templates, $files, $package, $package . '.xml.gz', [$items, ['scripts/traffic.php' => $status]]);
		}
	} finally {
		if ($names === null) {
			unset($GLOBALS['hash_type_names']);
		} else {
			$GLOBALS['hash_type_names'] = $names;
		}
	}

	expect(array_keys($templates))->toBe(['shared'])
		->and($templates['shared'])->toBe([
			'package'      => 'Router<br>Switch',
			'package_file' => 'Router.xml.gz<br>Switch.xml.gz',
			'status'       => 'new<br>updated',
			'type'         => 'graph_template',
			'type_name'    => 'Graph Template',
			'name'         => 'Traffic',
			'vals'         => [
				'Router' => ['new_items' => ['Router traffic']],
				'Switch' => ['new_items' => ['Switch traffic']],
			],
		])
		->and($files)->toBe([
			'Router.xml.gz|Router' => ['scripts/traffic.php' => 'new'],
			'Switch.xml.gz|Switch' => ['scripts/traffic.php' => 'updated'],
		]);
});

it('binds each preview to its selections and consumes it exactly once', function () : void {
	$key     = 'sess_package_import_state';
	$session = $_SESSION ?? [];

	try {
		unset($_SESSION[$key]);

		$context = [
			'package_location'    => 'local',
			'data_source_profile' => 9,
			'remove_orphans'      => false,
			'replace_svalues'     => true,
		];

		for ($i = 0; $i <= 10; $i++) {
			$tokens[] = package_import_store_state([$i], ['hash-' . $i], ['file-' . $i], $context);
		}

		expect($_SESSION[$key])->toHaveCount(10)
			->and(package_import_take_state($tokens[0]))->toBeFalse()
			->and(package_import_take_state($tokens[1]))->toBe([
				'selected_items'  => [1],
				'selected_hashes' => ['hash-1'],
				'selected_files'  => ['file-1'],
			] + $context)
			->and(package_import_take_state($tokens[1]))->toBeFalse()
			->and(package_import_take_state($tokens[10])['selected_items'])->toBe([10]);

		unset($_SESSION[$key][$tokens[2]]['selected_files']);
		expect(package_import_take_state($tokens[2]))->toBeFalse()
			->and($_SESSION[$key])->not->toHaveKey($tokens[2]);
	} finally {
		$_SESSION = $session;
	}
});
