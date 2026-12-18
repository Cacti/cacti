<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

require_once dirname(__DIR__, 3) . '/Helpers/IsolatedProbe.php';

/* Create Aggregate Graph refuses, before anything is saved, an aggregate that would draw no item. */
function aggregate_create_skip_all(array $posted, array $items = array(3926, 3927, 3930)): array {
	return cacti_test_isolated_probe(dirname(__DIR__, 3) . '/fixtures/Core/AggregateCreateSkipAllProbe.php',
		array(json_encode($posted, JSON_FORCE_OBJECT), json_encode($items)));
}

test('an aggregate that skips every item is refused', function (array $posted): void {
	$result = aggregate_create_skip_all($posted);

	expect($result['messages'])->toBe(array(5, 'redirect:graphs.php'))
		->and(array_keys($result['items']))->toBe(array(3926, 3927, 3930));
})->with(array(
	'every item skipped'               => array(array('agg_skip_3926' => 'on', 'agg_skip_3927' => 'on', 'agg_skip_3930' => 'on')),
	/* a skipped item is left out of the totals as well */
	'every item skipped, one totalled' => array(array('agg_skip_3926' => 'on', 'agg_skip_3927' => 'on', 'agg_skip_3930' => 'on', 'agg_total_3926' => 'on')),
));

test('a graph template without items is refused', function (): void {
	expect(aggregate_create_skip_all(array(), array())['messages'])->toBe(array(5, 'redirect:graphs.php'));
});

test('an aggregate that draws or totals an item is accepted', function (array $posted): void {
	$result = aggregate_create_skip_all($posted);

	expect($result['messages'])->toBe(array());
})->with(array(
	'one item not skipped' => array(array('agg_skip_3926' => 'on', 'agg_skip_3930' => 'on')),
	'one item totalled'    => array(array('agg_skip_3926' => 'on', 'agg_skip_3930' => 'on', 'agg_total_3927' => 'on')),
));
