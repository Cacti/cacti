<?php

// Copyright (C) 2026 The Cacti Group. GPL-2.0-or-later.

/* A graph item whose data source is None has no DEF. Its CURRENT_DATA_SOURCE must be unknown,
 * not the first data source on the graph (issue 9774). */

namespace RrdCdefNoDataSourceTest;

/** Run the real rrdtool_function_graph() in its own process and return the command it builds. */
function command() : string {
	static $command = null;

	if ($command === null) {
		$fixture = dirname(__DIR__, 3) . '/fixtures/Core/Rrd/CdefNoDataSource.php';
		exec(escapeshellarg(PHP_BINARY) . ' -d display_errors=stderr ' . escapeshellarg($fixture), $output, $status);
		expect($status)->toBe(0);
		$command = json_decode(implode("\n", $output), false, 512, JSON_THROW_ON_ERROR);
	}

	return $command;
}

test('a CDEF of an item without a data source is unknown instead of the first data source', function (): void {
	expect(command())->toContain("CDEF:cdefa='a,1000,/'")
		->toContain("CDEF:cdefb='b,1000,/'")
		->toContain("CDEF:cdefc='a,POP,UNKN,1000,/'")
		->toContain("XPORT:'cdefc':col3");
});

test('trend values of an item without a data source are unknown', function (): void {
	expect(command())->toContain("CDEF:cdefd='a,POP,UNKN,a,POP,UNKN,+,a,POP,UNKN,+,a,POP,UNKN,+'")
		->not->toContain('LSL');
});

test('a VDEF of an item without a data source reads an unknown series', function (): void {
	expect(command())->toContain('CDEF:nodatae=a,POP,UNKN')
		->toContain("VDEF:vdefe='nodatae,AVERAGE'")
		->toContain("VDEF:vdeff='b,AVERAGE'");
});
