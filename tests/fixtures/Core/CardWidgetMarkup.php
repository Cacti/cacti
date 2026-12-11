<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.
namespace Cacti\Test\CardWidgetMarkup;

if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}

require_once dirname(__DIR__, 2) . '/Helpers/FixtureCoverage.php';
require_once dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';

/*
 * Changed-line coverage probe for the shared card-widget render helpers in
 * lib/html.php.  Every card_*() helper is a pure string builder reached only
 * from a loaded page or poller, so the unit/e2e suites do not drive them.  Each
 * helper is loaded in isolation with its lone dependency (html_escape) stubbed,
 * then called across the inputs that reach every branch so the production
 * markup - not handwritten HTML - is exercised and asserted.
 */

function html_escape($value): string {
	return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}

function __($text) {
	return $text;
}

$source = dirname(__DIR__, 3) . '/lib/html.php';

foreach (['html_escape_attr', 'card_finite', 'card_severity', 'card_position', 'card_samples', 'card_polyline', 'card_bounds', 'card_fit', 'card_gauge', 'card_bar',
	'card_stat', 'card_stackbar', 'card_bullet', 'card_sparkline', 'card_distribution', 'card_tiles', 'card_minibar',
	'card_pill', 'card_donut', 'card_ring', 'card_boxplot', 'card_columns', 'card_multiline', 'card_waffle'] as $function) {
	\cacti_fixture_source_function($source, $function, __NAMESPACE__);
}

if (($argv[1] ?? '') === 'browser') {
	print json_encode([
		'gaugeZero'      => card_gauge(0, 'Idle', '', 'none'),
		'gaugeNan'       => card_gauge(NAN, 'Unknown', '', 'warn'),
		'gaugeUnknown'   => card_gauge('U', 'RRD U', '', 'none'),
		'gaugeSmall'     => card_gauge(0.5, 'Low', '', 'up'),
		'gaugeClamped'   => card_gauge(150, 'Full', 'clamped', 'down'),
		'barNan'         => card_bar(NAN, 'No sample', 'none'),
		'barUnknown'     => card_bar('U', 'Unknown', 'warn'),
		'barNormal'      => card_bar(75, 'Load', 'up'),
		'barOver'        => card_bar(200, 'Over', 'down'),
		'stackMixed'     => card_stackbar([
			['percent' => 40, 'severity' => 'up', 'label' => 'Up'],
			['percent' => NAN, 'severity' => 'warn', 'label' => 'Invalid'],
			['percent' => 'U', 'severity' => 'down', 'label' => 'Unknown'],
		], true),
		'bulletNormal'   => card_bullet(10, 50, 90, 'Latency', '10/50/90', 'warn', 0, 100),
		'bulletNanBound' => card_bullet(NAN, 50, 90, 'No range', '', 'warn', 0, 100),
		'bulletInfAvg'   => card_bullet(10, INF, 90, 'No marker', '', 'up', 0, 100),
		'bulletUnknown'  => card_bullet('U', 'U', 'U', 'Unknown', '', 'none', 0, 100),
		'bulletInfScale' => card_bullet(10, 50, 90, 'Bad scale', '', 'none', -INF, INF),
		'gaugeTicks'     => card_gauge(60, 'Ticks', '', 'warn', [25, 75]),
		'statDelta'      => card_stat('12 ms', 'Latency', 8, false),
		'distribution'   => card_distribution([['label' => 'eth0', 'value' => 80, 'severity' => 'down'], ['label' => 'eth1', 'value' => 20]]),
		'tiles'          => card_tiles([['value' => 3, 'label' => 'Down', 'severity' => 'down'], ['value' => 40, 'label' => 'Up', 'severity' => 'up']]),
		'minibar'        => card_minibar(40, '40% used', 'warn'),
		'pill'           => card_pill('Up', 'up'),
		'donut'          => card_donut([['percent' => 60, 'severity' => 'up', 'label' => 'Up'], ['percent' => 25, 'label' => 'Other']], '85%', 'used', true),
		'ring'           => card_ring(42, '42%', 'CPU', 'up'),
		'boxplot'        => card_boxplot(10, 20, 35, 60, 90, 'Latency', '10/35/90', 'warn', 0, 100),
		'columns'        => card_columns([-10, 10, 20], 'Delta', 'up'),
		'multiline'      => card_multiline([['values' => [0, 10, 20], 'label' => 'In'], ['values' => ['U', 20, 0], 'label' => 'Out']], 'Traffic'),
		'waffle'         => card_waffle(42, '42% up', 'up'),
	], JSON_THROW_ON_ERROR) . "\n";
	exit;
}

$passed = 0;

// --- card_severity: every token family normalises to its modifier suffix ----
foreach (['up' => 'up', 'good' => 'up', 'warn' => 'warn', 'warning' => 'warn', 'recovering' => 'warn',
	'down'        => 'down', 'bad' => 'down', 'error' => 'down', 'disabled' => 'none', '' => 'none'] as $token => $expected) {
	if (card_severity($token) !== $expected) {
		throw new \RuntimeException("card_severity('$token') did not normalise to '$expected'");
	}
}
$passed++;

// --- card_gauge: value clamps and the severity arc modifier are emitted ------
$gauge = card_gauge(150, 'Load', 'last hour', 'up');

if (!str_contains($gauge, 'ccGaugeValue--up') || !str_contains($gauge, 'ccGaugeSub')) {
	throw new \RuntimeException('card_gauge did not render the value arc and sub label');
}

// The empty sub-label branch must drop the ccGaugeSub element.
if (str_contains(card_gauge(-5, 'Load', '', 'warn'), 'ccGaugeSub')) {
	throw new \RuntimeException('card_gauge emitted an empty sub label');
}
$passed++;

// --- card_bar: optional caption branch ---------------------------------------
if (!str_contains(card_bar(50, 'Caption', 'down'), 'ccBarLabel')) {
	throw new \RuntimeException('card_bar dropped its caption');
}

if (str_contains(card_bar(200, '', 'none'), 'ccBarLabel')) {
	throw new \RuntimeException('card_bar emitted an empty caption');
}
$passed++;

// --- card_stat ---------------------------------------------------------------
if (!str_contains(card_stat('42', 'Devices up'), 'ccStatValue')) {
	throw new \RuntimeException('card_stat did not render the value');
}
$passed++;

// --- card_stackbar: labelled segments produce a chip legend ------------------
$stack = card_stackbar([
	['percent' => 40, 'severity' => 'up', 'label' => 'Up'],
	['severity' => 'down'],
], true);

if (!str_contains($stack, 'ccStackLegend') || !str_contains($stack, 'ccStackChip--up')) {
	throw new \RuntimeException('card_stackbar did not render the labelled legend');
}
$passed++;

// --- card_bullet: zero-span scale and the summary branch ---------------------
if (!str_contains(card_bullet(10, 50, 90, 'Latency', '10/50/90', 'warn', 0, 100), 'ccBulletAvg')) {
	throw new \RuntimeException('card_bullet dropped its summary');
}
$flat = card_bullet(5, 5, 5, 'Flat', '', 'none', 5, 5);

if (str_contains($flat, 'ccBulletAvg') || !str_contains($flat, 'ccBulletMarker')) {
	throw new \RuntimeException('card_bullet mishandled a zero-span scale');
}
$passed++;

// --- Unknown and non-finite samples: RRD 'U', '', NULL, NAN and INF ---------
// None may throw, and none may leak 'nan' or 'inf' into the emitted CSS/SVG.
$unknowns = ['U', '', null, NAN, INF, -INF];
$outputs  = [];

foreach ($unknowns as $unknown) {
	$outputs[] = card_gauge($unknown, 'Load');
	$outputs[] = card_bar($unknown);
	$outputs[] = card_stackbar([['percent' => $unknown]]);
	$outputs[] = card_bullet($unknown, $unknown, $unknown, 'L');
	$outputs[] = card_bullet(10, 50, 90, 'L', '', 'none', $unknown, $unknown);
	$outputs[] = card_bullet($unknown, 50, 90, 'L');
}

foreach ($outputs as $output) {
	if (preg_match('/\b(nan|inf)\b/i', $output)) {
		throw new \RuntimeException('card widget emitted a non-finite value: ' . $output);
	}
}

// A non-finite min/max drops the range; a non-finite avg drops the marker.
$no_range = card_bullet(NAN, 50, 90, 'L');

if (str_contains($no_range, 'ccBulletRange') || !str_contains($no_range, 'ccBulletMarker')) {
	throw new \RuntimeException('card_bullet did not omit the range for a non-finite bound');
}
$no_mark = card_bullet(10, INF, 90, 'L');

if (str_contains($no_mark, 'ccBulletMarker') || !str_contains($no_mark, 'ccBulletRange')) {
	throw new \RuntimeException('card_bullet did not omit the marker for a non-finite average');
}

// Non-numeric strings cast to 0 rather than throwing a TypeError.
if (!str_contains(card_bullet('U', 'U', 'U', 'L'), 'left:0.00%')) {
	throw new \RuntimeException('card_bullet did not cast an unknown sample to 0');
}
$passed++;

// --- card_gauge: 0% draws no value arc (a round cap would paint a dot) -------
if (str_contains(card_gauge(0, 'Idle'), 'ccGaugeValue ') || str_contains(card_gauge(NAN, 'Idle'), 'ccGaugeValue ')) {
	throw new \RuntimeException('card_gauge drew a value arc at 0%');
}

if (!str_contains(card_gauge(0.5, 'Low'), 'stroke-dasharray="0.50 100"')) {
	throw new \RuntimeException('card_gauge dropped a small non-zero value arc');
}
$passed++;

// --- card_sparkline: scaled series, flat series and the empty placeholder ----
$spark = card_sparkline([3, 'x', 9, 6], 'Latency', 'up');

if (!str_contains($spark, 'ccSparkLine--up') || !str_contains($spark, 'points="0.00,26.00 50.00,2.00 100.00,14.00"')) {
	throw new \RuntimeException('card_sparkline did not scale the numeric samples');
}

if (!str_contains(card_sparkline([4, 4], 'Flat'), '0.00,14.00 100.00,14.00')) {
	throw new \RuntimeException('card_sparkline did not centre a flat series');
}

if (!str_contains(card_sparkline([1], 'One'), 'ccSpark--empty')) {
	throw new \RuntimeException('card_sparkline drew a line from a single sample');
}
$passed++;

// --- card_gauge: ticks cross the arc; unknown ticks are skipped --------------
$ticked = card_gauge(50, 'Load', '', 'up', [0, 'U', 100]);

if (substr_count($ticked, 'ccGaugeTick') !== 2 || !str_contains($ticked, 'x1="17.00" y1="60.00" x2="3.00" y2="60.00"')) {
	throw new \RuntimeException('card_gauge did not draw its threshold ticks');
}
$passed++;

// --- card_stat: optional change, coloured by whether its direction is good ---
if (card_stat('42', 'Up') !== '<div class="ccStat"><span class="ccStatValue">42</span><span class="ccStatLabel">Up</span></div>') {
	throw new \RuntimeException('card_stat changed its markup without a change value');
}

if (!str_contains(card_stat('9', 'Latency', 5, false), 'ccStatDelta--down" title="Worse"><span aria-hidden="true">&#9650;</span> +5.0%')
	|| !str_contains(card_stat('9', 'Up', -2, true), 'ccStatDelta--down" title="Worse"><span aria-hidden="true">&#9660;</span> -2.0%')
	|| !str_contains(card_stat('9', 'Up', 4, true), 'title="Better"') || !str_contains(card_stat('9', 'Up', 4, true), '> Better</span></span>')
	|| !str_contains(card_stat('9', 'Up', 0.01), 'ccStatDelta--none">0.0%')
	|| str_contains(card_stat('9', 'Up', NAN), 'ccStatDelta')) {
	throw new \RuntimeException('card_stat mis-rendered its change');
}
$passed++;

// --- card_distribution, card_tiles, card_minibar, card_pill ------------------
$dist = card_distribution([['label' => 'a', 'value' => 50], ['label' => 'b', 'value' => 25, 'display' => '25 ms', 'severity' => 'down']]);

if (!str_contains($dist, 'ccDistFill--none" style="width:100.00%"') || !str_contains($dist, 'ccDistFill--down" style="width:50.00%"')
	|| !str_contains($dist, '>25 ms<') || !str_contains(card_distribution([['value' => 10]], 40), 'width:25.00%')
	|| !str_contains(card_distribution([['value' => 'U']]), 'width:0.00%')) {
	throw new \RuntimeException('card_distribution did not scale its rows');
}

if (!str_contains(card_tiles([['value' => 3, 'label' => 'Down', 'severity' => 'down']]), 'ccTile ccTile--down')
	|| !str_contains(card_minibar(150, 'Full', 'up'), 'aria-label="Full"') || str_contains(card_minibar(NAN), 'role=')
	|| card_pill('<Up>', 'up') !== '<span class="ccPill ccPill--up">&lt;Up&gt;</span>') {
	throw new \RuntimeException('card_tiles, card_minibar or card_pill mis-rendered');
}
$passed++;

// --- card_donut: segments chain from the top and stop at 100% ---------------
$donut = card_donut([['percent' => 60, 'severity' => 'up', 'label' => 'Up'], ['percent' => 0, 'label' => 'None'], ['percent' => 70]], '60%', 'up', true);

if (!str_contains($donut, 'stroke-dasharray="60.00 40.00"><title>Up</title>') || !str_contains($donut, 'ccDonutSeg--s2" cx="50" cy="50" r="40" fill="none" pathLength="100" stroke-dasharray="40.00 60.00" stroke-dashoffset="-60.00" />')
	|| !str_contains($donut, 'ccStackChip--s1"></span>None') || !str_contains($donut, 'ccDonutSub')
	|| str_contains(card_donut([['percent' => 'U']]), 'ccDonutSeg') || str_contains(card_donut([]), 'ccDonutText')) {
	throw new \RuntimeException('card_donut mis-rendered its segments');
}
$passed++;

// --- card_ring and card_waffle ----------------------------------------------
if (!str_contains(card_ring(150, 'Full', 'CPU', 'down'), 'ccRing ccRing--down" style="--cc-pct:100.00"') || str_contains(card_ring(NAN, '?'), 'ccRingSub')
	|| substr_count(card_waffle(42.4, '42%', 'up'), 'ccWaffleCell--up') !== 42 || substr_count(card_waffle(INF, 'x'), 'ccWaffleCell--') !== 0) {
	throw new \RuntimeException('card_ring or card_waffle mis-rendered');
}
$passed++;

// --- card_boxplot: whisker, box and median; non-finite parts are dropped ----
$box = card_boxplot(10, 20, 35, 60, 90, 'Latency', '10/35/90', 'warn', 0, 200);

if (!str_contains($box, 'ccBoxWhisker" style="left:5.00%;width:40.00%"') || !str_contains($box, 'ccBoxBody--warn" style="left:10.00%;width:20.00%"')
	|| !str_contains($box, 'ccBoxMedian" style="left:17.50%"') || !str_contains($box, 'ccBulletAvg')) {
	throw new \RuntimeException('card_boxplot did not place its parts');
}
$partial = card_boxplot(NAN, INF, 'U', 5, 5, 'Flat', '', 'none', 5, 5);

if (str_contains($partial, 'ccBoxWhisker') || str_contains($partial, 'ccBoxBody') || !str_contains($partial, 'ccBoxMedian" style="left:0.00%"')) {
	throw new \RuntimeException('card_boxplot kept a part with a non-finite input');
}
$passed++;

// --- card_columns: bars rise from zero; empty and all-zero series -----------
if (!str_contains(card_columns([10, 20], 'Errors', 'down'), '<rect class="ccColsBar ccColsBar--down" x="7.50" y="14.50" width="35.00" height="13.50" />')
	|| !str_contains(card_columns([-10, 10], 'Delta'), 'x="7.50" y="14.50" width="35.00" height="13.50"')
	|| !str_contains(card_columns([0], 'Idle'), 'height="0.00"') || !str_contains(card_columns(['U'], 'None'), 'ccCols--empty')) {
	throw new \RuntimeException('card_columns mis-scaled its bars');
}
$passed++;

// --- card_multiline: shared scale, palette order and the empty placeholder --
$multi = card_multiline([['values' => [0, 10], 'label' => 'In'], ['values' => [1]], ['values' => [5, 5]]], 'Traffic');

if (!str_contains($multi, 'ccSparkLine--s1" points="0.00,26.00 100.00,2.00"') || !str_contains($multi, 'ccSparkLine--s3" points="0.00,14.00 100.00,14.00"')
	|| !str_contains($multi, 'ccStackChip--s1"></span>In') || str_contains(card_multiline([['values' => [1, 2], 'label' => 'In']], 'T', false), 'ccStackLegend')
	|| !str_contains(card_multiline([], 'None'), 'ccSpark--empty')) {
	throw new \RuntimeException('card_multiline mis-rendered its series');
}
$passed++;

// --- card_multiline: an unknown sample keeps the later samples in place -----
$aligned = card_multiline([['values' => [0, 'U', 20, 30]], ['values' => [0, 10, 20, 30]]], 'Aligned');

if (!str_contains($aligned, 'points="0.00,26.00 66.67,10.00 100.00,2.00"') || !str_contains($aligned, 'points="0.00,26.00 33.33,18.00 66.67,10.00 100.00,2.00"')) {
	throw new \RuntimeException('card_multiline moved samples across an unknown one');
}
$passed++;

// --- card_columns: the zero line sits where the bars start -------------------
if (!str_contains(card_columns([-10], 'Down'), 'class="ccColsBase" x1="0" y1="1.00" x2="100" y2="1.00"')
	|| !str_contains(card_columns([10], 'Up'), 'class="ccColsBase" x1="0" y1="28.00" x2="100" y2="28.00"')) {
	throw new \RuntimeException('card_columns did not draw its zero line');
}
$passed++;

// --- finite samples whose range overflows a float still plot ----------------
$overflow = card_sparkline([-1e308, 1e308], 'S') . card_columns([-1e308, 1e308], 'C') . card_multiline([['values' => [-1e308, 1e308]]], 'M');

if (preg_match('/nan|inf/i', $overflow) || substr_count($overflow, 'points="0.00,26.00 100.00,2.00"') !== 2 || !str_contains($overflow, 'y1="14.50"')) {
	throw new \RuntimeException('a card plot emitted nan for an overflowing range');
}
$passed++;

// --- the donut is named after its centre label and labelled segments --------
if (!str_contains(card_donut([['percent' => 60, 'label' => 'Up'], ['percent' => 12.5, 'label' => 'Down'], ['percent' => 5]], '72.5%'), 'aria-label="72.5%: Up 60%, Down 12.5%"')) {
	throw new \RuntimeException('card_donut did not describe its breakdown');
}
$passed++;

// --- attributes double-encode pre-encoded entities ---------------------------
if (!str_contains(card_waffle(5, 'R&amp;D'), 'aria-label="R&amp;amp;D"') || !str_contains(card_stackbar([['percent' => 5, 'label' => 'R&amp;D']]), 'title="R&amp;amp;D"')) {
	throw new \RuntimeException('a card widget attribute was not escaped for its context');
}
$passed++;

// --- card_position: extreme finite scales stay finite and clamp -------------
if (card_position(0, -1e308, 1e308) !== 50.0 || card_position(1e308, -1e308, 1e308) !== 100.0 || card_position(1e308, 0, 1e-300) !== 100.0
	|| card_position(-1e308, 0, 1e-300) !== 0.0 || card_position(NAN, 0, 100) !== null || card_position(150, 0, 100) !== 100.0) {
	throw new \RuntimeException('card_position did not place, clamp or drop its value');
}
$passed++;

print json_encode(['passed' => $passed], JSON_THROW_ON_ERROR) . "\n";
