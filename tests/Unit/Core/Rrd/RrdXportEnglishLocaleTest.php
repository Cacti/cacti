<?php
declare(strict_types = 1);
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/**
 * Regression test for the forced-English locale gate in __rrd_execute()
 * (lib/rrd.php ~381).
 *
 * rrdtool prints xport XML <v> values with printf %e, which is
 * LC_NUMERIC-sensitive. Under comma-decimal locales (de_DE, fr_FR) that
 * yields "1,23e+04", and rrdxport2array()/floatval() truncates at the
 * comma. fetch and info already force LANG=en for this reason; xport
 * must take the same path.
 *
 * @group regression
 */

test('xport is forced to the English locale alongside fetch and info', function (): void {
	require_once CACTI_PATH_LIBRARY . '/rrd.php';

	foreach (['fetch', 'info', 'xport'] as $operation) {
		expect(rrdtool_command_language($operation . ' /rra/x.rrd'))->toBe('en', $operation)
			->and(rrdtool_command_language('  ' . strtoupper($operation) . "\t/rra/x.rrd"))->toBe('en', $operation);
	}

	// graph output carries no locale-sensitive printf %e values, and update must stay untouched
	foreach (['graph', 'update', 'create', 'xportx', ''] as $operation) {
		expect(rrdtool_command_language($operation . ' /rra/x.rrd'))->toBeFalse($operation);
	}

	/* The process launcher must still take its locale from the function above.
	   Seeing that run would need a real RRDtool process, so this stays a text check. */
	expect(file_get_contents(CACTI_PATH_LIBRARY . '/rrd.php'))->toContain('$language = rrdtool_command_language($command_line);');
});
