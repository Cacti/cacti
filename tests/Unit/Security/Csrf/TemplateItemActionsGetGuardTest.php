<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * The graph template item, graph item input, data template item, color
 * template item and data source profile item handlers add, save, remove or
 * reorder rows by action name. include/global.php refuses each of these
 * actions on every web request that carries no POSTed csrf-magic token, and
 * csrf-magic validates the token of every POST, so a GET cannot reach the
 * handlers. The probe runs the unchanged guard for each request.
 */

require_once dirname(__DIR__, 3) . '/Helpers/IsolatedProbe.php';

$root = dirname(__DIR__, 4);

/**
 * Run the include/global.php GET guard for one request.
 *
 * @param string $method The request method
 * @param string $script The page requested
 * @param array  $get    The query string values
 * @param array  $post   The POSTed values
 * @param string $global The global.php to read, the real one by default
 *
 * @return array The response status and whether the page dispatch was reached
 */
function template_item_guard(string $method, string $script, array $get, array $post = array(), string $global = ''): array {
	$args = array(json_encode(array('method' => $method, 'script' => $script, 'get' => $get, 'post' => $post)));

	if ($global !== '') {
		$args[] = $global;
	}

	return cacti_test_isolated_probe(dirname(__DIR__, 3) . '/fixtures/Core/GetActionGuardProbe.php', $args);
}

/**
 * Return the first lines of the handler that starts at a marker.
 *
 * @param string $source The file contents
 * @param string $marker The text that starts the handler
 *
 * @return string The handler opening, or an empty string when not found
 */
function templateItemHandler($source, $marker) {
	$start = strpos($source, $marker);

	if ($start === false) {
		return '';
	}

	return substr($source, $start, 160);
}

/**
 * The guard answer for a GET that is refused before the page dispatches.
 *
 * @return array The response status and the dispatch flag
 */
function template_item_refused(): array {
	return array('status' => 405, 'dispatched' => false);
}

/**
 * The guard answer for a request that reaches the page.
 *
 * @return array The response status and the dispatch flag
 */
function template_item_reached(): array {
	return array('status' => false, 'dispatched' => true);
}

dataset('template item actions', array(
	'graph template item save'       => array('graph_templates_items.php', 'save'),
	'graph template item remove'     => array('graph_templates_items.php', 'item_remove'),
	'graph template item move down'  => array('graph_templates_items.php', 'item_movedown'),
	'graph template item move up'    => array('graph_templates_items.php', 'item_moveup'),
	'graph item input save'          => array('graph_templates_inputs.php', 'save'),
	'data template save'             => array('data_templates.php', 'save'),
	'data template item add'         => array('data_templates.php', 'rrd_add'),
	'data template item remove'      => array('data_templates.php', 'rrd_remove'),
	'color template item save'       => array('color_templates_items.php', 'save'),
	'color template item remove'     => array('color_templates_items.php', 'item_remove'),
	'color template item move down'  => array('color_templates_items.php', 'item_movedown'),
	'color template item move up'    => array('color_templates_items.php', 'item_moveup'),
	'data source profile save'       => array('data_source_profiles.php', 'save'),
	'data source profile rra remove' => array('data_source_profiles.php', 'item_remove'),
));

test('a GET of a template item action is refused before the page dispatches', function ($file, $action) use ($root) {
	expect(file_get_contents($root . '/' . $file))->toContain("case '$action':");

	expect(template_item_guard('GET', $file, array('action' => $action, 'id' => '1')))
		->toBe(template_item_refused());
})->with('template item actions');

test('a token in the query string does not let a GET through', function ($file, $action) {
	expect(template_item_guard('GET', $file, array('action' => $action, 'id' => '1', '__csrf_magic' => 'sid:x,1')))
		->toBe(template_item_refused());
})->with('template item actions');

test('a POST with a token reaches the page, where csrf-magic checks the token', function ($file, $action) {
	expect(template_item_guard('POST', $file, array('action' => $action), array('__csrf_magic' => 'sid:x,1', 'id' => '1')))
		->toBe(template_item_reached());
})->with('template item actions');

test('a GET of a read-only template item page is not refused', function () {
	foreach (array('graph_templates_items.php', 'color_templates_items.php', 'data_source_profiles.php') as $file) {
		expect(template_item_guard('GET', $file, array('action' => 'item_edit', 'id' => '1')))
			->toBe(template_item_reached());
	}
});

test('the probe notices a guard that no longer refuses item_remove', function () use ($root) {
	/* a mutated copy outside the tree, the real include/global.php is unchanged */
	$global  = file_get_contents($root . '/include/global.php');
	$mutated = str_replace("'item_remove', 'item_moveup', 'item_movedown',", "'item_moveup', 'item_movedown',", $global);

	expect($mutated)->not->toBe($global);

	$copy = tempnam(sys_get_temp_dir(), 'cacti-global-mutant-');
	file_put_contents($copy, $mutated);

	try {
		expect(template_item_guard('GET', 'graph_templates_items.php', array('action' => 'item_remove', 'id' => '1'), array(), $copy))
			->toBe(template_item_reached());
	} finally {
		unlink($copy);
	}
});

test('the graph item input remove handler still refuses a GET', function () use ($root) {
	$source = file_get_contents($root . '/graph_templates_inputs.php');

	expect(templateItemHandler($source, 'function input_remove() {'))
		->toContain("\$_SERVER['REQUEST_METHOD'] !== 'POST'");
});

test('the template pages send these actions as a POST', function () use ($root) {
	$html     = file_get_contents($root . '/lib/html.php');
	$colors   = file_get_contents($root . '/color_templates.php');
	$items    = file_get_contents($root . '/color_templates_items.php');
	$data     = file_get_contents($root . '/data_templates.php');
	$profiles = file_get_contents($root . '/data_source_profiles.php');

	foreach (array('item_movedown', 'item_moveup', 'item_remove') as $action) {
		expect(preg_match("/class='[^']*cactiPostAction[^']*'[^\n]*\\\$filename\?action=$action&/", $html))->toBe(1, "lib/html.php: $action");
	}

	foreach (array('item_movedown', 'item_moveup') as $action) {
		expect(preg_match("/cactiPostAction[^\n]*color_templates_items\.php\?action=$action&/", $colors))->toBe(1, "color_templates.php: $action");
	}

	expect($items)->toContain("\$.post('color_templates_items.php?action=item_remove', {")
		->and($data)->toContain("array(array('post_url' => 'data_templates.php?action=rrd_add&id='")
		->and($profiles)->toContain("\$.post('data_source_profiles.php?action=item_remove', {");
});
