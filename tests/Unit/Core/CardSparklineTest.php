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

/*
 * card_sparkline() and the helpers it calls are loaded unchanged from
 * lib/html.php into a fixture namespace; only html_escape() is replaced.
 */

namespace CactiCardSparklineFixture;

require_once dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';

function html_escape($value) {
	return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}

if (!function_exists(__NAMESPACE__ . '\\card_sparkline')) {
	foreach (['html_escape_attr', 'card_severity', 'card_samples', 'card_polyline', 'card_bounds', 'card_fit', 'card_sparkline'] as $function) {
		\cacti_fixture_source_function(dirname(__DIR__, 3) . '/lib/html.php', $function, __NAMESPACE__);
	}
}

function spark_points(string $html) : string {
	preg_match('/<polyline[^>]* points="([^"]*)"/', $html, $match);

	return $match[1] ?? '';
}

test('scales the series to its own range, oldest sample on the left', function (): void {
	expect(spark_points(card_sparkline([10, 20, 30], 'Latency')))->toBe('0.00,26.00 50.00,14.00 100.00,2.00');
});

test('skips non-numeric and non-finite samples', function (): void {
	expect(spark_points(card_sparkline([5, null, 'n/a', INF, NAN, 15], 'Latency')))->toBe('0.00,26.00 100.00,2.00');
});

test('plots finite samples whose range overflows a float', function (): void {
	expect(spark_points(card_sparkline([-1e308, 0, 1e308], 'Latency')))->toBe('0.00,26.00 50.00,14.00 100.00,2.00');
});

test('draws a flat series through the middle', function (): void {
	expect(spark_points(card_sparkline([7, 7, 7], 'Flat')))->toBe('0.00,14.00 50.00,14.00 100.00,14.00');
});

test('renders a placeholder for fewer than two samples', function ($values): void {
	$html = card_sparkline($values, 'Latency');

	expect($html)->toContain('ccSpark--empty')
		->and($html)->not->toContain('<svg');
})->with([[[]], [[42]], [['x', 3]]]);

test('closes the area polygon on the baseline', function (): void {
	expect(card_sparkline([1, 2], 'Area'))->toContain('points="0,28 0.00,26.00 100.00,2.00 100,28"');
});

test('colours the line and area by the normalised severity', function (): void {
	$html = card_sparkline([1, 2], 'Avg', 'warning');

	expect($html)->toContain('ccSparkLine--warn')
		->and($html)->toContain('ccSparkArea--warn');
	expect(card_sparkline([1, 2], 'Avg', 'unknown'))->toContain('ccSparkLine--none');
});

test('escapes the accessible label', function (): void {
	expect(card_sparkline([1, 2], '<b>"x"</b>'))->toContain('aria-label="&lt;b&gt;&quot;x&quot;&lt;/b&gt;"');
	expect(card_sparkline([], '<i>'))->toContain('aria-label="&lt;i&gt;"');
});
