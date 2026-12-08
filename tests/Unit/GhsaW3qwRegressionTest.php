<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

require_once dirname(__DIR__, 2) . '/lib/html_utility.php';

test('the request guard requires a single action', function () {
	$post_actions = array('save');

	expect(cacti_request_action_rejected(array(), false, $post_actions))->toBeTrue()
		->and(cacti_request_action_rejected(array(array('view')), true, $post_actions))->toBeTrue();
});

test('the request guard requires a token for listed actions', function () {
	$post_actions = array('save');

	expect(cacti_request_action_rejected('save', false, $post_actions))->toBeTrue()
		->and(cacti_request_action_rejected('save', true, $post_actions))->toBeFalse()
		->and(cacti_request_action_rejected('view', false, $post_actions))->toBeFalse();
});
