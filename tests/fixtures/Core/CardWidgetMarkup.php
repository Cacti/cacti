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
 * lib/html.php.  card_gauge(), card_bar(), card_bullet(), card_stackbar(),
 * card_stat(), card_sparkline(), card_severity() and card_finite() are pure string builders reached only from a
 * loaded page or poller, so the unit/e2e suites do not drive them.  Each helper
 * is loaded in isolation with its lone dependency (html_escape) stubbed, then
 * called across the inputs that reach every branch so the production markup -
 * not handwritten HTML - is exercised and asserted.
 */

function html_escape($value) {
	return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}

$source = dirname(__DIR__, 3) . '/lib/html.php';

foreach (['card_finite', 'card_severity', 'card_gauge', 'card_bar', 'card_stat', 'card_stackbar', 'card_bullet', 'card_sparkline'] as $function) {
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
	], JSON_THROW_ON_ERROR) . "\n";
	exit;
}

$passed = 0;

// --- card_severity: every token family normalises to its modifier suffix ----
foreach (['up' => 'up', 'good' => 'up', 'warn' => 'warn', 'warning' => 'warn', 'recovering' => 'warn',
	'down' => 'down', 'bad' => 'down', 'error' => 'down', 'disabled' => 'none', '' => 'none'] as $token => $expected) {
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

print json_encode(['passed' => $passed], JSON_THROW_ON_ERROR) . "\n";
