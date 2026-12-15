<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

require_once dirname(__DIR__, 3) . '/Helpers/IsolatedProbe.php';

/* Scripts and the device, data source and maintenance pages load only lib/aggregate.php. */
test('a graph can leave an aggregate when only the library of every page is loaded', function ($aggregate, $rebuilds, $messages) {
	$result = cacti_test_isolated_probe(dirname(__DIR__, 3) . '/fixtures/Core/AggregateMemberRemoveProbe.php', array($aggregate, json_encode(array(11))));

	expect($result['rebuilds'])->toBe($rebuilds)
		->and($result['messages'])->toBe($messages)
		->and($result['returned'])->toBeFalse()
		->and(array_map('intval', $result['members']))->toBe(array(11, 12))
		->and($result['open'])->toBeFalse()
		->and($result['logged'])->toBe(array());
})->with(array(
	'the rebuild starts, and its failure restores the member' => array('10', array(5), array(2, 2)),
	'a graph that does not exist'                             => array('77', array(), array(2)),
));
