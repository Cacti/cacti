<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * Filter dropdowns of the device template list and the graph template item
 * form, run unchanged against SQLite tables. The device template list offers
 * the graph templates of the chosen device class, and the "Any" data template
 * filter of a graph template item offers the data source items of every data
 * template.
 */

require_once dirname(__DIR__, 2) . '/Helpers/IsolatedProbe.php';

/**
 * Run one dropdown block and return the ids it lists.
 *
 * @param string $scenario The block to run
 * @param array  $request  The request values
 * @param array  $locals   Variables the block reads
 *
 * @return array The listed ids, in order
 */
function template_filter_ids(string $scenario, array $request, array $locals = array()): array {
	return cacti_test_isolated_probe(
		dirname(__DIR__, 2) . '/fixtures/Core/TemplateFilterSqliteProbe.php',
		array($scenario, json_encode((object) $request), json_encode((object) $locals))
	);
}

test('the graph template filter of a device class lists that class\'s graph templates', function () {
	/* GT A through a device template, GT C dq through a data query of the other */
	expect(template_filter_ids('host-class', array('class' => 'linux')))->toBe(array(10, 12))
		->and(template_filter_ids('host-class', array('class' => 'windows')))->toBe(array(11))
		->and(template_filter_ids('host-class', array('class' => '-1')))->toBe(array(10, 11, 12));
});

test('the Any data template filter lists the data source items of every data template', function () {
	expect(template_filter_ids('item-edit', array('data_template_id' => '0')))->toBe(array(100, 101, 102))
		->and(template_filter_ids('item-edit', array('data_template_id' => '21')))->toBe(array(102));
});

test('a data template filter keeps the data source item the graph item uses', function () {
	expect(template_filter_ids('item-edit', array('data_template_id' => '21'), array('template_item' => array('task_item_id' => 100))))
		->toBe(array(100, 102));
});

test('the data source list refreshed for Any lists the data source items of every data template', function () {
	expect(template_filter_ids('ajax-data-sources', array('data_template_id' => '0', 'task_item_id' => '0', '_task_item_id' => '0')))
		->toBe(array(100, 101, 102))
		->and(template_filter_ids('ajax-data-sources', array('data_template_id' => '21', 'task_item_id' => '100', '_task_item_id' => '100')))
		->toBe(array(100, 102));
});
