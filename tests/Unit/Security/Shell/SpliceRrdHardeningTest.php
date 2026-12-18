<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * Regression test for cli/splice_rrd.php display_errors hardening.
 *
 * Fix: removed unconditional ini_set('display_errors', 'On') which leaked
 * PHP error output to stdout/stderr in all run modes, not just debug.
 */

$src = file_get_contents(__DIR__ . '/../../../../cli/splice_rrd.php');

test('splice_rrd does not unconditionally set display_errors to On', function () use ($src) {
    // The removed line must not be present at all, or only inside a debug guard.
    // Simple check: the string must not appear outside a conditional.
    $pos = strpos($src, "ini_set('display_errors', 'On')");
    if ($pos === false) {
        expect(true)->toBeTrue();
        return;
    }
    // If it still exists, it must be inside an if($debug) block.
    $context = substr($src, max(0, $pos - 200), 200);
    expect($context)->toContain('$debug');
});

test('splice_rrd does not expose display_errors On to non-debug runs', function () use ($src) {
    // Confirm the raw unconditional form is absent.
    expect($src)->not->toContain("\nini_set('display_errors', 'On');\n");
});

require_once dirname(__DIR__, 3) . '/Helpers/IsolatedProbe.php';

test('a Data Source missing from the old RRDfile keeps its new values', function (bool $use_db) {
    $verdict = cacti_test_isolated_probe(dirname(__DIR__, 3) . '/fixtures/Core/SpliceRrdDsMismatchProbe.php', array(json_encode(array('use_db' => $use_db))));

    expect($verdict['error'])->toBeNull()
        ->and($verdict['database'][0])->toBe(array(100 => 'NaN', 200 => '3'))
        ->and((float) $verdict['database'][1][100])->toBe(7.0)
        ->and($verdict['database'][1][200])->toBe('4');
})->with(array('SQLite' => array(true), 'array' => array(false)));
