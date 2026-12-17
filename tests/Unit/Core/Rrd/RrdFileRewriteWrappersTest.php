<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 |                                                                         |
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 | as published by the Free Software Foundation; either version 2          |
 | of the License, or (at your option) any later version.                  |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

declare(strict_types = 1);

/*
 * The RRDfile rewrite utilities dump each file, edit the XML and restore it.
 * They must report a failure per file, never restore in debug mode, and
 * always close the RRDtool process they opened.
 */

namespace RrdFileRewriteWrappersFixture;

use DOMDocument;

require_once dirname(__DIR__, 3) . '/Helpers/SourceSlice.php';

// RRDtool, the dump and the restore are the process boundary; the XML edits are real.
function rrd_init() : string {
	$GLOBALS['rrd_rewrite']['opened']++;

	return 'pipe';
}

function rrd_close(mixed $pipe) : void {
	$GLOBALS['rrd_rewrite']['closed']++;
}

function rrdtool_dump_document(string $file, mixed $pipe = null) : DOMDocument|false {
	$xml = $GLOBALS['rrd_rewrite']['dumps'][$file] ?? false;

	if ($xml === false) {
		return false;
	}

	$dom = new DOMDocument();
	$dom->loadXML($xml);

	return $dom;
}

function rrdtool_restore_document(DOMDocument $dom, string $file, mixed $pipe = null) : bool {
	$GLOBALS['rrd_rewrite']['restored'][] = $file;

	return !in_array($file, $GLOBALS['rrd_rewrite']['restore_fails'], true);
}

function cacti_log(string $message, bool $output = false, string $environ = '') : void {
	$GLOBALS['rrd_rewrite']['log'][] = $message;
}

beforeAll(function () : void {
	foreach (['rrd_rra_delete', 'rrd_rra_clone', 'rrd_datasource_add', 'rrd_delete_rra', 'rrd_copy_rra', 'rrd_append_ds', 'rrd_append_compute_ds', 'rrd_insert_ds', 'rrd_append_cdp_prep_ds', 'rrd_append_value'] as $function) {
		\cacti_fixture_source_function(dirname(__DIR__, 4) . '/lib/rrd.php', $function, __NAMESPACE__);
	}
});

beforeEach(function () : void {
	$this->hadTypes = array_key_exists('data_source_types', $GLOBALS);
	$this->types    = $GLOBALS['data_source_types'] ?? null;

	$GLOBALS['data_source_types'] = [1 => 'GAUGE', 2 => 'COUNTER', 3 => 'DERIVE', 4 => 'ABSOLUTE', 5 => 'COMPUTE'];
	$GLOBALS['rrd_rewrite']       = ['opened' => 0, 'closed' => 0, 'dumps' => [], 'restored' => [], 'restore_fails' => [], 'log' => []];
});

afterEach(function () : void {
	unset($GLOBALS['rrd_rewrite']);

	if ($this->hadTypes) {
		$GLOBALS['data_source_types'] = $this->types;
	} else {
		unset($GLOBALS['data_source_types']);
	}
});

/** A one-DS, one-RRA dump with the elements the edits read. */
function dump_xml(string $cf = 'AVERAGE') : string {
	return '<rrd><version>0003</version>'
		. '<ds><name>a</name><type>GAUGE</type></ds>'
		. "<rra><cf>$cf</cf><pdp_per_row>1</pdp_per_row><params><xff>0.5</xff></params>"
		. '<cdp_prep><ds><primary_value>1</primary_value><secondary_value>1</secondary_value><value>1</value><unknown_datapoints>0</unknown_datapoints></ds></cdp_prep>'
		. '<database><row><v>1</v></row><row><v>2</v></row></database></rra></rrd>';
}

function gauge(string $name = 'b') : array {
	return ['name' => $name, 'type' => 'GAUGE', 'heartbeat' => 600, 'min' => 'U', 'max' => '100', 'cdef' => ''];
}

describe('rrd_rra_delete', function () : void {
	it('restores each file after removing the RRA and logs it', function () : void {
		$GLOBALS['rrd_rewrite']['dumps'] = ['/rra/a.rrd' => dump_xml(), '/rra/b.rrd' => dump_xml()];

		ob_start();
		$result = rrd_rra_delete(['/rra/a.rrd', '/rra/b.rrd'], [['cf' => 'AVERAGE', 'pdp_per_row' => '1', 'xff' => '0.5', 'rows' => 2]], false);
		ob_end_clean();

		expect($result)->toBeTrue()
			->and($GLOBALS['rrd_rewrite']['restored'])->toBe(['/rra/a.rrd', '/rra/b.rrd'])
			->and($GLOBALS['rrd_rewrite']['log'])->toHaveCount(2)
			->and($GLOBALS['rrd_rewrite']['opened'])->toBe(1)
			->and($GLOBALS['rrd_rewrite']['closed'])->toBe(1);
	});

	it('prints the edited XML and restores nothing in debug mode', function () : void {
		$GLOBALS['rrd_rewrite']['dumps'] = ['/rra/a.rrd' => dump_xml()];

		ob_start();
		$result = rrd_rra_delete(['/rra/a.rrd'], [['cf' => 'AVERAGE', 'pdp_per_row' => '1', 'xff' => '0.5', 'rows' => 2]], true);
		$output = ob_get_clean();

		expect($result)->toBeTrue()
			->and($output)->toContain('<rrd>')->not->toContain('<cf>')
			->and($GLOBALS['rrd_rewrite']['restored'])->toBe([]);
	});

	it('stops at the first file that cannot be dumped and still closes RRDtool', function () : void {
		$GLOBALS['rrd_rewrite']['dumps'] = ['/rra/b.rrd' => dump_xml()];

		ob_start();
		$result = rrd_rra_delete(['/rra/missing.rrd', '/rra/b.rrd'], [], false);
		ob_end_clean();

		expect($result)->toBeArray()->toHaveKey('err_msg')
			->and($GLOBALS['rrd_rewrite']['restored'])->toBe([])
			->and($GLOBALS['rrd_rewrite']['closed'])->toBe(1);
	});

	it('reports a failed restore, names the file and stops', function () : void {
		$GLOBALS['rrd_rewrite']['dumps']         = ['/rra/a.rrd' => dump_xml(), '/rra/b.rrd' => dump_xml()];
		$GLOBALS['rrd_rewrite']['restore_fails'] = ['/rra/a.rrd'];

		ob_start();
		$result = rrd_rra_delete(['/rra/a.rrd', '/rra/b.rrd'], [], false);
		ob_end_clean();

		expect($result['err_msg'])->toContain('/rra/a.rrd')
			->and($GLOBALS['rrd_rewrite']['restored'])->toBe(['/rra/a.rrd'])
			->and($GLOBALS['rrd_rewrite']['log'])->toBe([])
			->and($GLOBALS['rrd_rewrite']['closed'])->toBe(1);
	});
});

describe('rrd_rra_clone', function () : void {
	it('restores a file that gained an RRA with the new function', function () : void {
		$GLOBALS['rrd_rewrite']['dumps'] = ['/rra/a.rrd' => dump_xml()];

		ob_start();
		$result = rrd_rra_clone(['/rra/a.rrd'], 'MAX', [['cf' => 'AVERAGE', 'pdp_per_row' => '1', 'xff' => '0.5', 'rows' => 2]], true);
		$output = ob_get_clean();

		expect($result)->toBeTrue()
			->and(substr_count($output, '<cf>'))->toBe(2)
			->and($output)->toContain('<cf>MAX</cf>');
	});

	it('reports an unreadable dump and closes RRDtool', function () : void {
		ob_start();
		$result = rrd_rra_clone(['/rra/missing.rrd'], 'MAX', [], false);
		ob_end_clean();

		expect($result)->toHaveKey('err_msg')
			->and($GLOBALS['rrd_rewrite']['closed'])->toBe(1);
	});

	it('reports a failed restore', function () : void {
		$GLOBALS['rrd_rewrite']['dumps']         = ['/rra/a.rrd' => dump_xml()];
		$GLOBALS['rrd_rewrite']['restore_fails'] = ['/rra/a.rrd'];

		ob_start();
		$result = rrd_rra_clone(['/rra/a.rrd'], 'MAX', [], false);
		ob_end_clean();

		expect($result['err_msg'])->toContain('/rra/a.rrd');
	});
});

describe('rrd_datasource_add', function () : void {
	it('adds the Data Source to the header, the CDP state and every row', function () : void {
		$GLOBALS['rrd_rewrite']['dumps'] = ['/rra/a.rrd' => dump_xml()];

		ob_start();
		$result = rrd_datasource_add(['/rra/a.rrd'], [gauge('b')], true);
		$output = ob_get_clean();

		$dom = new DOMDocument();
		$dom->loadXML($output);

		expect($result)->toBeTrue()
			->and($dom->getElementsByTagName('ds'))->toHaveCount(4)
			->and($dom->getElementsByTagName('cdp_prep')->item(0)->getElementsByTagName('ds'))->toHaveCount(2)
			->and($dom->getElementsByTagName('row')->item(0)->getElementsByTagName('v'))->toHaveCount(2)
			->and($dom->getElementsByTagName('row')->item(1)->getElementsByTagName('v'))->toHaveCount(2);
	});

	it('writes an unknown bound as NaN and keeps a numeric one', function () : void {
		$GLOBALS['rrd_rewrite']['dumps'] = ['/rra/a.rrd' => dump_xml()];

		ob_start();
		rrd_datasource_add(['/rra/a.rrd'], [gauge('b')], true);
		$output = ob_get_clean();

		expect($output)->toContain('<min> NaN </min>')->toContain('<max> 100 </max>')
			->toContain('<minimal_heartbeat> 600 </minimal_heartbeat>');
	});

	it('writes a COMPUTE Data Source with its CDEF and no bounds', function () : void {
		$GLOBALS['rrd_rewrite']['dumps'] = ['/rra/a.rrd' => dump_xml()];

		ob_start();
		rrd_datasource_add(['/rra/a.rrd'], [['name' => 'c', 'type' => 'COMPUTE', 'cdef' => 'a,2,*', 'heartbeat' => 0, 'min' => 'U', 'max' => 'U']], true);
		$output = ob_get_clean();

		expect($output)->toContain('<cdef> a,2,* </cdef>')->not->toContain('<minimal_heartbeat>');
	});

	it('restores the file outside debug mode', function () : void {
		$GLOBALS['rrd_rewrite']['dumps'] = ['/rra/a.rrd' => dump_xml()];

		$result = rrd_datasource_add(['/rra/a.rrd'], [gauge()], false);

		expect($result)->toBeTrue()
			->and($GLOBALS['rrd_rewrite']['restored'])->toBe(['/rra/a.rrd'])
			->and($GLOBALS['rrd_rewrite']['log'][0])->toContain('/rra/a.rrd');
	});

	it('reports a failed restore and an unreadable dump', function (array $dumps, array $fails) : void {
		$GLOBALS['rrd_rewrite']['dumps']         = $dumps;
		$GLOBALS['rrd_rewrite']['restore_fails'] = $fails;

		$result = rrd_datasource_add(['/rra/a.rrd'], [gauge()], false);

		expect($result)->toHaveKey('err_msg')
			->and($GLOBALS['rrd_rewrite']['closed'])->toBe(1);
	})->with([
		'restore fails' => [['/rra/a.rrd' => '<rrd><version>0003</version></rrd>'], ['/rra/a.rrd']],
		'no dump'       => [[], []],
	]);
});
