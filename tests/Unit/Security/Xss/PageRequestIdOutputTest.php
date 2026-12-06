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
 * Request ids are printed into hidden inputs, links and inline scripts. Each
 * print site reads the id through get_filter_request_var(), which returns an int
 * for the default integer filter, so a missing id prints 0 rather than an empty
 * script value and every output is safe on its own.
 *
 * The page scripts need a session, a database and the page shell to render, so
 * this checks the checked-in sources for the filtered read at each site.
 */

$sites = [
	'automation_snmp.php' => ['item_id: <?php print get_filter_request_var(\'item_id\');?>', 'id: <?php print get_filter_request_var(\'id\');?>', 'header=false&id=<?php print get_filter_request_var(\'id\');?>'],
	'data_input.php' => ['data_input_id: <?php print get_filter_request_var(\'data_input_id\');?>', 'id: <?php print get_filter_request_var(\'id\');?>', 'header=false&id=<?php print get_filter_request_var(\'data_input_id\');?>'],
	'data_queries.php' => ['id=\'snmp_query_graph_id\' value=\'<?php print get_filter_request_var(\'id\');?>\''],
	'data_source_profiles.php' => ['id=\'rra_id\' value=\'<?php print get_filter_request_var(\'id\');?>\'', 'var profile_id=<?php print get_filter_request_var(\'profile_id\');?>;', 'var profile_id=<?php print get_filter_request_var(\'id\');?>;'],
	'data_sources.php' => ['== get_filter_request_var(\'view_rrd\')', 'action=ds_edit&id=\' . get_filter_request_var(\'id\') . \'&view_rrd=\'', '&local_data_id=\' . get_filter_request_var(\'id\')'],
	'data_templates.php' => ['== get_filter_request_var(\'view_rrd\')', 'action=template_edit&id=\' . get_filter_request_var(\'id\') . \'&view_rrd=\'', '&data_template_id=\' . get_filter_request_var(\'id\')'],
	'graph_realtime.php' => ['name=\'local_graph_id\' value=\'<?php echo get_filter_request_var(\'local_graph_id\'); ?>\''],
	'graph_templates.php' => ['\'&graph_template_id=\' . get_filter_request_var(\'id\'));?>\'><?php print html_escape($item[\'name\'])'],
	'host_templates.php' => ['host_template_id: <?php print get_filter_request_var(\'host_template_id\');?>', 'id: <?php print get_filter_request_var(\'id\');?>', 'item_remove_gt_confirm&id=\' . $item[\'id\'] . \'&host_template_id=\' . get_filter_request_var(\'id\')', 'item_remove_dq_confirm&id=\' . $item[\'id\'] . \'&host_template_id=\' . get_filter_request_var(\'id\')'],
	'managers.php' => ['\'managers.php?action=edit&id=\' . get_filter_request_var(\'id\')', 'name=\'id\' value=\'<?php print get_filter_request_var(\'id\'); ?>\''],
	'tree.php' => ['\'key\': \'tree_<?php print get_filter_request_var(\'id\');?>\''],
	'user_admin.php' => ['name=\'id\' value=\'<?php print get_filter_request_var(\'id\');?>\'', '\'user_admin.php?action=user_edit&id=\' . get_filter_request_var(\'id\')'],
	'user_group_admin.php' => ['name=\'id\' value=\'<?php print get_filter_request_var(\'id\');?>\'', '\'user_group_admin.php?action=edit&id=\' . get_filter_request_var(\'id\')'],
];

test('request ids printed by page scripts are read through get_filter_request_var()', function (string $page, array $needles) {
	$source = file_get_contents(dirname(__DIR__, 4) . '/' . $page);

	foreach ($needles as $needle) {
		expect($source)->toContain($needle);
	}
})->with(array_map(null, array_keys($sites), array_values($sites)));

/*
 * The checks above confirm the known sites. This one reads every token of the
 * touched pages and fails on any print or echo that still writes a request
 * variable straight into the page, so a missed or newly added raw print of a
 * request id fails even when no needle names it. A request variable compared
 * or passed through a function before printing is not raw output. Only direct
 * calls are seen: a request variable copied to a local first, such as the
 * user page $tab that a switch on constant labels selects, is not checked.
 */

/**
 * @return list<string> "line: source" for each raw print of a request variable
 */
function page_request_id_raw_prints(string $source) : array {
	$tokens = array_values(array_filter(
		token_get_all($source),
		fn ($token) => !is_array($token) || !in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)
	));

	$id   = fn (int $i) => is_array($tokens[$i] ?? null) ? $tokens[$i][0] : ($tokens[$i] ?? null);
	$text = fn (int $i) => is_array($tokens[$i] ?? null) ? $tokens[$i][1] : ($tokens[$i] ?? '');
	$raw  = [];
	$out  = false;
	$nest = 0;

	foreach ($tokens as $i => $token) {
		$kind = $id($i);

		if ($kind === T_PRINT || $kind === T_ECHO || $kind === T_OPEN_TAG_WITH_ECHO) {
			$out  = true;
			$nest = 0;

			continue;
		}

		if ($kind === ';' || $kind === T_CLOSE_TAG) {
			$out = false;

			continue;
		}

		// A call inside parentheses is an argument whose result the enclosing
		// call decides how to print.
		if ($kind === '(') {
			$nest++;
		} elseif ($kind === ')') {
			$nest--;
		}

		if (!$out || $nest > 0 || $kind !== T_STRING || !in_array(strtolower($text($i)), ['get_request_var', 'get_filter_request_var', 'get_nfilter_request_var'], true)) {
			continue;
		}

		// Find the closing parenthesis of the call.
		$depth = 0;
		$end   = $i + 1;

		for (; $end < count($tokens); $end++) {
			if ($id($end) === '(') {
				$depth++;
			} elseif ($id($end) === ')' && --$depth === 0) {
				break;
			}
		}

		// get_filter_request_var() with only a name returns an int.
		if (strtolower($text($i)) === 'get_filter_request_var') {
			$args  = 0;
			$level = 0;

			for ($k = $i + 1; $k <= $end; $k++) {
				if ($id($k) === '(' || $id($k) === '[') {
					$level++;
				} elseif ($id($k) === ')' || $id($k) === ']') {
					$level--;
				} elseif ($id($k) === ',' && $level === 1) {
					$args++;
				}
			}

			if ($args === 0) {
				continue;
			}
		}

		$before = $id($i - 1);
		$after  = $id($end + 1);

		// Written into the output as is: printed alone or concatenated, not
		// cast, escaped, compared or used as a function argument.
		if (in_array($before, [T_PRINT, T_ECHO, T_OPEN_TAG_WITH_ECHO, '.', ',', '?', ':'], true)
			&& in_array($after, [';', T_CLOSE_TAG, '.', ',', ':'], true)) {
			$raw[] = $token[2] . ': ' . trim(implode('', array_map($text, range($i, $end))));
		}
	}

	return $raw;
}

// Their permission tabs still print get_request_var() ids that were filtered earlier.
$raw_scan_exempt = ['user_admin.php', 'user_group_admin.php'];

test('the touched pages print no request variable without a cast or escape', function (string $page) {
	$source = file_get_contents(dirname(__DIR__, 4) . '/' . $page);

	expect(page_request_id_raw_prints($source))->toBe([]);
})->with(array_values(array_diff(array_keys($sites), $raw_scan_exempt)));

test('the raw print scan finds a raw print and ignores cast, escaped, compared and int filtered ones', function () {
	$source = <<<'PHP'
	<input value='<?php print get_request_var('id');?>'>
	<?php print (int) get_request_var('id');?>
	<?php print html_escape(get_request_var('filter'));?>
	<?php print get_request_var('graph_nolegend') == 'true' ? 'checked':'';?>
	<?php print html_escape('x.php?id=' . get_request_var('id') . '&y=1');?>
	<?php print "<a href='x.php?id=" . get_filter_request_var('id', FILTER_DEFAULT) . "'>";
	$url = 'x.php?id=' . get_request_var('id');
	<?php print $edit ? get_request_var('id') : 0;?>
	<?= 'id=', get_request_var('id') ?>
	<?php print 'x.php?id=' . get_filter_request_var('id');?>
	PHP;

	expect(page_request_id_raw_prints($source))->toBe([
		"1: get_request_var('id')",
		"6: get_filter_request_var('id',FILTER_DEFAULT)",
		"8: get_request_var('id')",
		"9: get_request_var('id')",
	]);
});

require_once dirname(__DIR__, 3) . '/Helpers/IsolatedProbe.php';

function page_request_id_manager_selected_items(array $items) : array {
	return cacti_test_isolated_probe(dirname(__DIR__, 3) . '/fixtures/Core/ManagerSelectedItemsProbe.php', [json_encode($items)]);
}

test('the notification receiver selection stays inside its hidden input', function () {
	$item  = "a'b\"<c>";
	$probe = page_request_id_manager_selected_items([$item]);

	preg_match_all('/<input [^>]*>/', $probe['html'], $inputs);

	expect($inputs[0])->toHaveCount(4)
		->and($probe['html'])->not->toContain('<c>')
		->and($probe['submitted'])->toBe(serialize([$item]));
});

test('the notification receiver selection round trips to the action handler', function () {
	$probe = page_request_id_manager_selected_items(['3', '12']);

	expect($probe['received'])->toBe(['3', '12']);
});
