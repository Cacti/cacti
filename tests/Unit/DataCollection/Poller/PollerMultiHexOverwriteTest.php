<?php
declare(strict_types=1);
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

require_once dirname(__DIR__, 3) . '/Helpers/IsolatedProbe.php';

test('issue #6879 keeps converted multi-output values through the actual RRDtool update', function (): void {
	$r = cacti_test_isolated_probe(dirname(__DIR__, 3) . '/fixtures/PollerOutputProbe.php', ['coercion']);
	expect($r['remaining'])->toBe(0)
		->and($r['commands'])->toHaveCount(2)
		->and($r['commands'][0])->toContain('--template in:out 1700000000:255:U')
		->and($r['commands'][1])->toContain('--template in:out 1700000060:0:-42.5');
});
