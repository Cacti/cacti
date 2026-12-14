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
 * The card widget helpers are loaded unchanged from lib/html.php into a
 * fixture namespace; only html_escape() is replaced.
 */

namespace CactiCardWidgetsFixture;

require_once dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';

function html_escape($value) {
	return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}

// a German catalog proves the stat verdicts go through gettext
function __($text) {
	return ['Better' => 'Besser', 'Worse' => 'Schlechter'][$text] ?? $text;
}

if (!function_exists(__NAMESPACE__ . '\\card_waffle')) {
	foreach (['html_escape_attr', 'card_severity', 'card_finite', 'card_position', 'card_samples', 'card_polyline', 'card_bounds', 'card_fit', 'card_gauge', 'card_stat',
		'card_distribution', 'card_tiles', 'card_minibar', 'card_pill', 'card_donut', 'card_ring', 'card_boxplot', 'card_bullet',
		'card_columns', 'card_multiline', 'card_waffle'] as $function) {
		\cacti_fixture_source_function(dirname(__DIR__, 3) . '/lib/html.php', $function, __NAMESPACE__);
	}
}

function attr_values(string $html, string $tag, string $attr) : array {
	preg_match_all('/<' . $tag . '[^>]* ' . $attr . '="([^"]*)"/', $html, $match);

	return $match[1];
}

test('gauge ticks cross the arc at their percentage and skip unknown values', function (): void {
	$html = card_gauge(50, 'Load', '', 'up', [0, 50, 100, 'U', 150]);

	expect(attr_values($html, 'line', 'x1'))->toBe(['17.00', '60.00', '103.00', '103.00'])
		->and(attr_values($html, 'line', 'y2'))->toBe(['60.00', '3.00', '60.00', '60.00'])
		->and(card_gauge(50, 'Load'))->not->toContain('ccGaugeTick');
});

test('a stat without a change renders the original markup', function (): void {
	expect(card_stat('42', 'Up'))->toBe('<div class="ccStat"><span class="ccStatValue">42</span><span class="ccStatLabel">Up</span></div>');
	expect(card_stat('42', 'Up', 'U'))->not->toContain('ccStatDelta');
	expect(card_stat('42', 'Up', NAN))->not->toContain('ccStatDelta');
});

test('a stat change says whether its direction is good by colour, tooltip and text', function ($delta, $higher_is_better, $class, $text, $verdict): void {
	$html = card_stat('42', 'Up', $delta, $higher_is_better);

	expect($html)->toContain('ccStatDelta--' . $class)
		->and($html)->toContain($text . '%');

	if ($verdict === '') {
		expect($html)->not->toContain('title=')
			->and($html)->toContain($text . '%</span>');
	} else {
		expect($html)->toContain('title="' . $verdict . '"')
			->and($html)->toMatch('/' . preg_quote($text, '/') . '%<span style="[^"]*clip:rect\(0,0,0,0\)[^"]*"> ' . $verdict . '<\/span><\/span>/');
	}
})->with([
	'rise, higher is better'  => [12.345, true, 'up', '+12.3', 'Besser'],
	'rise, lower is better'   => [5, false, 'down', '+5.0', 'Schlechter'],
	'fall, higher is better'  => [-3, true, 'down', '-3.0', 'Schlechter'],
	'fall, lower is better'   => ['-3', false, 'up', '-3.0', 'Besser'],
	'rounds to no change'     => [0.04, true, 'none', '0.0', ''],
]);

test('distribution bars scale to the largest value or the given maximum', function (): void {
	$rows = [
		['label' => 'eth0', 'value' => 50],
		['label' => '<eth1>', 'value' => 25, 'display' => '25 Mb/s', 'severity' => 'bad'],
	];

	expect(attr_values(card_distribution($rows), 'span', 'style'))->toBe(['width:100.00%', 'width:50.00%']);
	expect(attr_values(card_distribution($rows, 200), 'span', 'style'))->toBe(['width:25.00%', 'width:12.50%']);
	expect(card_distribution($rows))->toContain('ccDistFill--down')
		->and(card_distribution($rows))->toContain('>25 Mb/s<')
		->and(card_distribution($rows))->toContain('title="&lt;eth1&gt;"');
	expect(attr_values(card_distribution([['label' => 'x', 'value' => 'U'], ['label' => 'y', 'value' => 0]]), 'span', 'style'))
		->toBe(['width:0.00%', 'width:0.00%']);
	expect(card_distribution([]))->toBe('');
});

test('tiles, mini bars and pills carry severity and escape their text', function (): void {
	expect(card_tiles([['value' => 3, 'label' => '<Down>', 'severity' => 'error'], ['value' => 9]]))
		->toBe('<div class="ccTiles"><div class="ccTile ccTile--down"><span class="ccTileValue">3</span><span class="ccTileLabel">&lt;Down&gt;</span></div>'
			. '<div class="ccTile ccTile--none"><span class="ccTileValue">9</span><span class="ccTileLabel"></span></div></div>');
	expect(card_minibar(150, '', 'warn'))->toBe('<span class="ccMiniBar"><span class="ccMiniBarFill ccMiniBarFill--warn" style="width:100.00%"></span></span>');
	expect(card_minibar(NAN, '42% "used"'))->toContain('role="img" aria-label="42% &quot;used&quot;" title="42% &quot;used&quot;"')
		->and(card_minibar(NAN, 'x'))->toContain('width:0.00%');
	expect(card_pill('<b>Up</b>', 'good'))->toBe('<span class="ccPill ccPill--up">&lt;b&gt;Up&lt;/b&gt;</span>');
});

test('donut segments follow each other clockwise and stop at 100%', function (): void {
	$html = card_donut([
		['percent' => 40, 'severity' => 'up', 'label' => 'Up'],
		['percent' => 0, 'label' => 'Empty'],
		['percent' => 30, 'label' => 'B'],
		['percent' => 50],
	], '70%', 'used', true);

	expect(attr_values($html, 'circle class="ccDonutSeg', 'stroke-dasharray'))->toBe(['40.00 60.00', '30.00 70.00', '30.00 70.00'])
		->and($html)->toContain('ccDonutSeg--up" cx="50" cy="50" r="40" fill="none" pathLength="100" stroke-dasharray="40.00 60.00"><title>Up</title>')
		->and($html)->toContain('ccDonutSeg--s2" cx="50" cy="50" r="40" fill="none" pathLength="100" stroke-dasharray="30.00 70.00" stroke-dashoffset="-40.00">')
		->and($html)->toContain('ccDonutSeg--s3" cx="50" cy="50" r="40" fill="none" pathLength="100" stroke-dasharray="30.00 70.00" stroke-dashoffset="-70.00" />')
		->and($html)->toContain('ccStackChip--s1"></span>Empty')
		->and($html)->toContain('<span class="ccDonutValue">70%</span><span class="ccDonutSub">used</span>');
	expect(card_donut([['percent' => NAN]]))->not->toContain('ccDonutSeg')
		->and(card_donut([['percent' => 10]]))->not->toContain('ccDonutText')
		->and(card_donut([['percent' => 10, 'label' => 'A']]))->not->toContain('ccStackLegend');
});

test('the ring carries its clamped percentage for the stylesheet', function (): void {
	expect(card_ring(42.5, '42.5%', 'CPU', 'warning'))
		->toBe('<div class="ccRing ccRing--warn" style="--cc-pct:42.50"><span class="ccRingValue">42.5%</span><span class="ccRingSub">CPU</span></div>');
	expect(card_ring(250, 'Full'))->toContain('--cc-pct:100.00')
		->and(card_ring(NAN, '?'))->toContain('--cc-pct:0.00')
		->and(card_ring(10, '10%'))->not->toContain('ccRingSub');
});

test('the box plot places whisker, box and median on the scale', function (): void {
	$html = card_boxplot(10, 20, 35, 60, 90, 'Latency', '10/35/90', 'down', 0, 200);

	expect($html)->toContain('ccBoxWhisker" style="left:5.00%;width:40.00%"')
		->and($html)->toContain('ccBoxBody ccBoxBody--down" style="left:10.00%;width:20.00%"')
		->and($html)->toContain('ccBoxMedian" style="left:17.50%"')
		->and($html)->toContain('<span class="ccBulletAvg">10/35/90</span>')
		->and($html)->toContain('<span>0</span><span>200</span>');

	$partial = card_boxplot(INF, NAN, 50, 60, 90, 'L', '', 'none', 5, 5);

	expect($partial)->not->toContain('ccBoxWhisker')
		->and($partial)->not->toContain('ccBoxBody')
		->and($partial)->not->toContain('ccBulletAvg')
		->and($partial)->toContain('ccBoxMedian" style="left:100.00%"');
});

test('columns rise from zero and hang negative samples below it', function (): void {
	$html = card_columns([10, 'U', 20], 'Errors', 'down');

	expect(attr_values($html, 'rect', 'x'))->toBe(['7.50', '57.50'])
		->and(attr_values($html, 'rect', 'y'))->toBe(['14.50', '1.00'])
		->and(attr_values($html, 'rect', 'height'))->toBe(['13.50', '27.00'])
		->and(attr_values($html, 'rect', 'width'))->toBe(['35.00', '35.00'])
		->and($html)->toContain('ccColsBar--down');
	expect(attr_values(card_columns([-10, 10], 'Delta'), 'rect', 'y'))->toBe(['14.50', '1.00']);
	expect(attr_values(card_columns([0, 0], 'Idle'), 'rect', 'height'))->toBe(['0.00', '0.00']);
	expect(card_columns(['U', null], '<Errors>'))->toBe('<div class="ccCols ccCols--empty" role="img" aria-label="&lt;Errors&gt;"></div>');
});

test('columns draw the zero line so all-negative and all-positive series differ', function (): void {
	$up   = card_columns([10], 'Delta');
	$down = card_columns([-10], 'Delta');

	expect(attr_values($up, 'rect', 'y'))->toBe(attr_values($down, 'rect', 'y'))
		->and(attr_values($up, 'line', 'y1'))->toBe(['28.00'])
		->and(attr_values($down, 'line', 'y1'))->toBe(['1.00'])
		->and(attr_values(card_columns([-10, 10], 'Delta'), 'line', 'y2'))->toBe(['14.50'])
		->and($up)->toContain('<line class="ccColsBase" x1="0" y1="28.00" x2="100" y2="28.00" vector-effect="non-scaling-stroke" /></svg></div>');
});

test('widget attributes double-encode pre-encoded entities', function (): void {
	expect(card_columns([], 'R&amp;D'))->toContain('aria-label="R&amp;amp;D"')
		->and(card_minibar(5, 'R&amp;D'))->toContain('title="R&amp;amp;D"')
		->and(card_distribution([['label' => 'R&amp;D', 'value' => 1]]))->toContain('title="R&amp;amp;D"')
		->and(card_donut([], 'R&amp;D'))->toContain('aria-label="R&amp;amp;D"')
		->and(card_waffle(1, '`x`'))->toContain('aria-label="&#96;x&#96;"');
});

test('multiple series share one scale and keep their palette position', function (): void {
	$html = card_multiline([
		['values' => [0, 10], 'label' => 'In'],
		['values' => [5]],
		['values' => [5, 5], 'label' => '<Out>'],
	], 'Traffic');

	expect(attr_values($html, 'polyline', 'points'))->toBe(['0.00,26.00 100.00,2.00', '0.00,14.00 100.00,14.00'])
		->and($html)->toContain('ccSparkLine--s1')
		->and($html)->toContain('ccSparkLine--s3')
		->and($html)->not->toContain('ccSparkLine--s2')
		->and($html)->toContain('ccStackChip--s3"></span>&lt;Out&gt;');
	expect(card_multiline([['values' => [1, 2], 'label' => 'In']], 'T', false))->not->toContain('ccStackLegend');
	expect(card_multiline([['values' => [1]], []], 'None'))->toBe('<div class="ccSpark ccSpark--empty" role="img" aria-label="None"></div>');
});

test('multiple series keep sample positions across unknown samples', function (): void {
	$html = card_multiline([
		['values' => [0, 'U', 20, 30]],
		['values' => [0, 10, 20, 30]],
		['values' => ['U', 30, 0]],
	], 'Traffic');

	expect(attr_values($html, 'polyline', 'points'))->toBe([
		'0.00,26.00 66.67,10.00 100.00,2.00',
		'0.00,26.00 33.33,18.00 66.67,10.00 100.00,2.00',
		'33.33,2.00 66.67,26.00',
	]);
});

test('finite samples whose range overflows a float still plot without nan', function (): void {
	$columns = card_columns([-1e308, 0, 1e308], 'Delta');
	$lines   = card_multiline([['values' => [-1e308, 0, 1e308]], ['values' => [0, 1e308, 'U']]], 'Trend');

	expect($columns)->not->toMatch('/nan|inf/i')
		->and(attr_values($columns, 'rect', 'height'))->toBe(['13.50', '0.00', '13.50'])
		->and(attr_values($columns, 'line', 'y1'))->toBe(['14.50'])
		->and($lines)->not->toMatch('/nan|inf/i')
		->and(attr_values($lines, 'polyline', 'points'))->toBe(['0.00,26.00 50.00,14.00 100.00,2.00', '0.00,14.00 50.00,2.00']);
});

test('the donut is named after its centre label and labelled segments', function (): void {
	$segments = [['percent' => 60, 'label' => 'Up'], ['percent' => 12.5, 'label' => 'Down'], ['percent' => 10], ['percent' => 0, 'label' => 'None']];

	expect(attr_values(card_donut($segments), 'svg', 'aria-label'))->toBe(['Up 60%, Down 12.5%'])
		->and(attr_values(card_donut($segments, '82.5%'), 'svg', 'aria-label'))->toBe(['82.5%: Up 60%, Down 12.5%'])
		->and(attr_values(card_donut([['percent' => 10]], 'Idle'), 'svg', 'aria-label'))->toBe(['Idle']);
});

test('the box plot and bullet keep their layout on an extreme finite scale', function (): void {
	$box    = card_boxplot(-1e308, -5e307, 0, 5e307, 1e308, 'Wide', '', 'none', -1e308, 1e308);
	$bullet = card_bullet(-5e307, 0, 5e307, 'Wide', '', 'none', -1e308, 1e308);

	expect($box)->toContain('ccBoxWhisker" style="left:0.00%;width:100.00%"')
		->and($box)->toContain('ccBoxBody--none" style="left:25.00%;width:50.00%"')
		->and($box)->toContain('ccBoxMedian" style="left:50.00%"')
		->and($bullet)->toContain('style="left:25.00%;width:50.00%"')
		->and($bullet)->toContain('ccBulletMarker" style="left:50.00%"');
});

test('the waffle fills one cell per whole percent', function (): void {
	$html = card_waffle(42.4, '42% up', 'up');

	expect(substr_count($html, 'ccWaffleCell ccWaffleCell--up'))->toBe(42)
		->and(substr_count($html, '<span class="ccWaffleCell"></span>'))->toBe(58);
	expect(substr_count(card_waffle(-5, 'none'), 'ccWaffleCell--'))->toBe(0)
		->and(substr_count(card_waffle(INF, 'none'), 'ccWaffleCell--'))->toBe(0)
		->and(substr_count(card_waffle(100, 'all'), 'ccWaffleCell--none'))->toBe(100);
});

test('series take the sixteen palette colours before starting again at s1', function () {
	$donut = card_donut(array_fill(0, 17, ['percent' => 5]));

	expect($donut)->toContain('ccDonutSeg--s16"')
		->and(substr_count($donut, 'ccDonutSeg--s1"'))->toBe(2);

	$lines = card_multiline(array_map(fn ($n) => ['values' => [1, $n], 'label' => 'S' . $n], range(1, 17)), 'T');

	expect($lines)->toContain('ccSparkLine--s16"')
		->and(substr_count($lines, 'ccSparkLine--s1"'))->toBe(2)
		->and($lines)->toContain('ccStackChip--s16"></span>S16');
});

test('the stylesheet colours all sixteen series tokens, far enough apart to tell and visible on their card', function () {
	$root = dirname(__DIR__, 3);
	$css  = (string) file_get_contents($root . '/include/css/card-widgets.css');

	foreach (range(1, 16) as $n) {
		foreach (['ccSparkLine', 'ccDonutSeg', 'ccStackChip'] as $widget) {
			expect($css)->toContain('.' . $widget . '--s' . $n . ' { ')
				->and($css)->toContain('var(--cc-series-' . $n . ', #');
		}
	}

	preg_match_all('/\.ccSparkLine--s(\d+) \{ stroke: var\(--cc-series-\d+, (#[0-9a-f]{6})\); \}/i', $css, $fallback);

	expect(array_map('intval', $fallback[1]))->toBe(range(1, 16));

	// The card each theme with its own series colours draws them on: Emerald's panel, and
	// Sunrise's translucent black card over the #04335b stop of its page gradient.
	$cards = ['emerald' => '#15241c', 'sunrise' => '#0b2846'];

	$themes = [];

	foreach (glob($root . '/include/themes/*/main.css') as $file) {
		if (preg_match_all('/--cc-series-(\d+):\s*(#[0-9a-f]{6});/i', (string) file_get_contents($file), $match)) {
			$theme = basename(dirname($file));

			// A theme with only some series would draw the rest with the light-card fallbacks.
			expect(array_map('intval', $match[1]))->toBe(range(1, 16), $theme . ' sets all sixteen series')
				->and($cards)->toHaveKey($theme);

			preg_match_all('/--cc-sev-(?:up|warn|down):\s*(#[0-9a-f]{6});/i', (string) file_get_contents($file), $severity);

			expect($severity[1])->toHaveCount(3, $theme . ' sets its severity colours');

			$themes[$theme] = [$match[2], $severity[1]];
		}
	}

	expect($themes)->toHaveKey('emerald');

	// WCAG relative luminance, and the CIE76 distance between two sRGB colours
	$linear = function (string $hex): array {
		return array_map(function ($channel) {
			$channel = hexdec($channel) / 255;

			return $channel <= 0.04045 ? $channel / 12.92 : (($channel + 0.055) / 1.055) ** 2.4;
		}, str_split(ltrim($hex, '#'), 2));
	};

	$luminance = fn (string $hex): float => array_sum(array_map(fn ($c, $w) => $c * $w, $linear($hex), [0.2126, 0.7152, 0.0722]));
	$contrast  = fn (string $a, string $b): float => (max($luminance($a), $luminance($b)) + 0.05) / (min($luminance($a), $luminance($b)) + 0.05);

	$lab = function (string $hex) use ($linear): array {
		[$r, $g, $b] = $linear($hex);

		$f = fn ($t) => $t > 0.008856 ? $t ** (1 / 3) : 7.787 * $t + 16 / 116;
		$x = $f((0.4124 * $r + 0.3576 * $g + 0.1805 * $b) / 0.95047);
		$y = $f(0.2126 * $r + 0.7152 * $g + 0.0722 * $b);
		$z = $f((0.0193 * $r + 0.1192 * $g + 0.9505 * $b) / 1.08883);

		return [116 * $y - 16, 500 * ($x - $y), 200 * ($y - $z)];
	};

	// The closest pair of series, and of a series and a severity colour, as a donut can draw both.
	$closest = function (array $palette, array $severities = []) use ($lab): float {
		$min      = INF;
		$distance = fn ($a, $b) => sqrt(array_sum(array_map(fn ($p, $q) => ($p - $q) ** 2, $lab($a), $lab($b))));

		foreach ($palette as $i => $a) {
			foreach (array_merge(array_slice($palette, $i + 1), $severities) as $b) {
				$min = min($min, $distance($a, $b));
			}
		}

		return $min;
	};

	// Emerald's old series 1 and 3 were under 20 apart and could not be told apart in a donut.
	preg_match_all('/--cc-sev-(?:up|warn|down),\s*(#[0-9a-f]{6})\)/i', $css, $sev);

	// Series 1-6 keep core's original fallbacks; the added ones also stay clear of the severity colours.
	expect($closest($fallback[2]))->toBeGreaterThan(25)
		->and($closest(array_slice($fallback[2], 6), array_unique($sev[1])))->toBeGreaterThan(25)
		->and($themes['emerald'][0][2])->not->toBe('#b1e356');

	// The added fallbacks stay visible on the default light card and on Emerald's dark card,
	// where a plugin with its own copies of them draws them on an older core.
	foreach (array_slice($fallback[2], 6) as $colour) {
		expect($contrast($colour, '#f6f7f7'))->toBeGreaterThanOrEqual(3.0, $colour . ' on the light card')
			->and($contrast($colour, $cards['emerald']))->toBeGreaterThanOrEqual(3.0, $colour . ' on the Emerald card');
	}

	foreach ($themes as $theme => [$palette, $severities]) {
		expect($closest($palette, $severities))->toBeGreaterThan(25, $theme . ' series are far enough apart and from its severity colours');

		foreach (array_slice($palette, 6) as $colour) {
			expect($contrast($colour, $cards[$theme]))->toBeGreaterThanOrEqual(4.5, $colour . ' on the ' . $theme . ' card');
		}
	}
});
