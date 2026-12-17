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
 * handlers. The pages send these actions as a POST.
 */

$root = dirname(__DIR__, 4);

/**
 * Return the actions include/global.php refuses without a POSTed token.
 *
 * @param string $root The Cacti source root
 *
 * @return string[] The refused action names
 */
function templateItemRefusedActions($root) {
	$global = file_get_contents($root . '/include/global.php');
	$start  = strpos($global, '$bad_actions = array(');

	expect($start)->not->toBeFalse();

	$list = substr($global, $start, strpos($global, ');', $start) - $start);

	preg_match_all("/'([a-z_]+)'/", $list, $matches);

	return $matches[1];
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

dataset('template item actions', array(
	'graph template item save'       => array('graph_templates_items.php', 'save'),
	'graph template item remove'     => array('graph_templates_items.php', 'item_remove'),
	'graph template item move down'  => array('graph_templates_items.php', 'item_movedown'),
	'graph template item move up'    => array('graph_templates_items.php', 'item_moveup'),
	'graph item input save'          => array('graph_templates_inputs.php', 'save'),
	'data template item add'         => array('data_templates.php', 'rrd_add'),
	'color template item save'       => array('color_templates_items.php', 'save'),
	'color template item remove'     => array('color_templates_items.php', 'item_remove'),
	'color template item move down'  => array('color_templates_items.php', 'item_movedown'),
	'color template item move up'    => array('color_templates_items.php', 'item_moveup'),
	'data source profile rra remove' => array('data_source_profiles.php', 'item_remove'),
));

test('a template item action is refused without a POSTed token', function ($file, $action) use ($root) {
	$source = file_get_contents($root . '/' . $file);

	expect($source)->toContain("case '$action':")
		->and(templateItemRefusedActions($root))->toContain($action);
})->with('template item actions');

test('the GET guard runs on every web request before the page dispatches', function () use ($root) {
	$global = file_get_contents($root . '/include/global.php');
	$web    = strpos($global, "if (\$config['is_web']) {");
	$guard  = strpos($global, "if (\$action == \$bad && !isset(\$_POST['__csrf_magic'])) {");

	expect($web)->not->toBeFalse()
		->and($guard)->not->toBeFalse()
		->and($web)->toBeLessThan($guard)
		->and(substr($global, $guard, 900))->toContain('exit;');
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
