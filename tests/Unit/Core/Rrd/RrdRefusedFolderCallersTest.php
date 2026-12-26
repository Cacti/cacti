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

require_once dirname(__DIR__, 3) . '/Helpers/IsolatedProbe.php';

test('Boost does not create an RRDfile in a folder that is not listed', function (): void {
	$result = cacti_test_isolated_probe(dirname(__DIR__, 3) . '/Fixtures/Core/Rrd/RefusedCreate.php');

	expect($result['refused']['result'])->toBeFalse()
		->and($result['refused']['commands'])->toBe([])
		->and($result['refused']['log'])->toHaveCount(1)
		->and($result['refused']['log'][0])->toContain("Refusing to write RRDfiles in '/elsewhere'")
		->and($result['allowed']['result'])->toContain('create')
		->and($result['allowed']['log'])->toBe([])
		->and($result['created'])->toBeFalse();
});

test('Spike Kill skips an RRDfile in a folder that is not listed and goes on with the next', function (): void {
	$result = cacti_test_isolated_probe(dirname(__DIR__, 3) . '/Fixtures/Core/Rrd/SpikekillFolders.php');

	expect($result['page'])->toBe(['local_graph_id' => 5, 'results' => 'processed ds_2.rrd'])
		->and($result['log'])->toHaveCount(1)
		->and($result['log'][0])->toStartWith("SPIKEKILL ERROR: Refusing to write RRDfiles in '/elsewhere'");
});
