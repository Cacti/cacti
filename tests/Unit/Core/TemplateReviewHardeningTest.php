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
 * lib/template.php against scripted database answers: reuse of an existing
 * data source, failed inserts while a graph is created, and PHP 8 errors on
 * empty templates and missing rows. The probe turns every warning and
 * deprecation into a failure.
 */

require_once dirname(__DIR__, 2) . '/Helpers/IsolatedProbe.php';

function template_review_probe(string $scenario): array {
	return cacti_test_isolated_probe(dirname(__DIR__, 2) . '/fixtures/Core/TemplateReviewProbe.php', array($scenario));
}

function template_review_writes_to(array $writes, string $needle): array {
	return array_values(array_filter($writes, function ($write) use ($needle) {
		return strpos($write['sql'], $needle) !== false;
	}));
}

/**
 * Run a scenario that must finish without an error and refuse the operation.
 *
 * @param string $scenario The probe scenario
 *
 * @return array The verdict
 */
function template_review_refused(string $scenario): array {
	$verdict = template_review_probe($scenario);

	expect($verdict)->not->toHaveKey('error')
		->and($verdict['result'])->toBeFalse();

	return $verdict;
}

test('a previous data source without the suggested value is not reused', function () {
	$verdict = template_review_probe('compat-missing-row');

	expect($verdict)->not->toHaveKey('error')
		->and($verdict['active_empty'])->toBeFalse()
		->and($verdict['custom_zero'])->toBeFalse()
		->and($verdict['item_empty'])->toBeFalse();
});

test('a previous data source with every suggested value is reused', function () {
	$verdict = template_review_probe('compat-matching-row');

	expect($verdict)->not->toHaveKey('error')
		->and($verdict['compatible'])->toBeTrue();
});

test('the reuse check only reads columns that graph creation may set', function () {
	$verdict = template_review_probe('compat-disallowed-field');

	expect($verdict)->not->toHaveKey('error')
		->and($verdict['calls'])->toBe(array())
		->and($verdict['compatible'])->toBeTrue();
});

test('the Data Source trace of the reuse check names custom inputs and their match, not their values', function () {
	$verdict = template_review_probe('compat-custom-trace');
	$trace   = implode("\n", $verdict['logs']);

	expect($verdict)->not->toHaveKey('error')
		->and($verdict['plain_same'])->toBeTrue()
		->and($verdict['plain_other'])->toBeFalse()
		->and($verdict['query_same'])->toBeTrue()
		->and($verdict['query_other'])->toBeFalse()
		->and($trace)->not->toContain('r7Same')
		->and($trace)->not->toContain('r7Other')
		->and($trace)->toContain('DSTRACE: Item Sub Element Key: "12"')
		->and($trace)->toContain('DSTRACE: Item Sub Element Key: "13"')
		->and(substr_count($trace, 'DSTRACE: Previous Sub Element Matches: "yes"'))->toBe(2)
		->and(substr_count($trace, 'DSTRACE: Previous Sub Element Matches: "no"'))->toBe(2);
});

test('a failed graph insert stops graph creation before the template is touched', function () {
	$verdict = template_review_refused('graph-local-save-fails');

	expect($verdict['writes'])->toHaveCount(1)
		->and($verdict['writes'][0]['sql'])->toBe('graph_local');
});

test('a failed data source insert stops graph creation before the template is touched', function () {
	$verdict = template_review_refused('data-local-save-fails');

	$last = end($verdict['writes']);

	expect($last['sql'])->toBe('data_local')
		->and(template_review_writes_to($verdict['writes'], 'data_template_data'))->toBe(array());
});

test('a failed data source data insert writes no input data', function () {
	$verdict = template_review_refused('data-template-data-save-fails');

	expect(template_review_writes_to($verdict['writes'], 'data_input_data'))->toBe(array())
		->and(template_review_writes_to($verdict['writes'], 'data_template_rrd'))->toBe(array());
});

test('graph creation stops when the data source data cannot be saved', function () {
	$verdict = template_review_refused('create-data-template-data-save-fails');

	expect(template_review_writes_to($verdict['writes'], 'data_input_data'))->toBe(array());
});

test('a data source is not attached to a data template that no longer exists', function () {
	$verdict = template_review_refused('data-template-missing');

	expect($verdict['writes'])->toBe(array());
});

test('a failed graph data insert writes no graph items', function () {
	$verdict = template_review_refused('graph-templates-graph-save-fails');

	expect(template_review_writes_to($verdict['writes'], 'graph_templates_item'))->toBe(array());
});

test('a forced resequence of a template without items removes the orphaned graph items', function () {
	$verdict = template_review_probe('resequence-empty-template');

	/* only a template sync counts repairs, a graph edit does not */
	expect($verdict)->not->toHaveKey('error')
		->and($verdict['result'])->toBeTrue()
		->and($verdict['repairs'])->toBe(0);

	$deletes = template_review_writes_to($verdict['writes'], 'DELETE FROM graph_templates_item');

	expect($deletes)->toHaveCount(1)
		->and($deletes[0]['sql'])->toContain('WHERE id IN (1,2)');
});

test('each template sync reports only its own repairs', function () {
	$verdict = template_review_probe('repairs-per-template');

	expect($verdict)->not->toHaveKey('error')
		->and($verdict['first'])->toBe(2)
		->and($verdict['second'])->toBe(0);
});

test('a data query graph without rrd mappings finds no previous data source', function () {
	$verdict = template_review_probe('data-source-exists-null-concat');

	expect($verdict)->not->toHaveKey('error')
		->and($verdict['result'])->toBe(array());
});

test('data source tracing survives a failed lookup of the previous data source', function () {
	$verdict = template_review_probe('trace-without-previous');

	expect($verdict)->not->toHaveKey('error')
		->and($verdict['local_data_id'])->toBe(array(3 => 200));
});

test('push out stops quietly when the template row is gone', function () {
	$verdict = template_review_probe('push-out-missing-rows');

	expect($verdict)->not->toHaveKey('error')
		->and($verdict['graph'])->toBe(0)
		->and($verdict['item'])->toBe(0)
		->and($verdict['writes'])->toBe(array());
});

test('the data source item saves whose ids are never used stay unchecked', function () {
	/* change_data_template() and change_graph_template() do not read these ids */
	$source = file_get_contents(dirname(__DIR__, 3) . '/lib/template.php');

	expect(preg_match_all("/^\\s*sql_save\\(\\\$save, '(data_template_rrd|graph_templates_item)'\\);\$/m", $source))->toBe(4);
});

test('a failed graph data insert stops graph creation before any data source is created', function () {
	$verdict = template_review_refused('create-graph-data-save-fails');

	expect(template_review_writes_to($verdict['writes'], 'data_local'))->toBe(array())
		->and(template_review_writes_to($verdict['writes'], 'data_template_data'))->toBe(array());
});

test('a graph template without a graph row still creates the graph and its data sources', function () {
	$verdict = template_review_probe('create-without-template-graph-row');

	expect($verdict)->not->toHaveKey('error')
		->and($verdict['local_graph_id'])->toBe(100)
		->and($verdict['local_data_id'])->toBe(array(3 => 200))
		->and($verdict['change'])->toBeNull();
});

test('a whitelist entry for a data input method that is not installed does not verify', function () {
	$verdict = template_review_probe('verify-data-input-missing');

	expect($verdict)->not->toHaveKey('error')
		->and($verdict['result'])->toBe(array('id' => 0, 'name' => '', 'input_string' => '', 'status' => false));
});

test('a data input method verifies only with its own input string', function () {
	$verdict = template_review_probe('verify-data-input-found');

	expect($verdict)->not->toHaveKey('error')
		->and($verdict['same']['status'])->toBeTrue()
		->and($verdict['same']['input_string'])->toBe('a.php')
		->and($verdict['changed']['status'])->toBeFalse();
});
