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
 * MutationEndpointPostGuardTest proves every map entry has a server guard.
 * This covers the other direction: an action the dispatcher guard refuses on
 * GET must not be requested by GET from the UI. loadUrl() only switches to
 * POST for actions listed in cactiIsPostActionUrl(), so a guarded action that
 * a page reaches through loadUrl() or a plain link, and that the map omits,
 * answers 405 in the browser.
 */

/**
 * Return the POST-only action map from include/layout.js.
 *
 * @param string $root The Cacti root directory
 *
 * @return array<string, list<string>>
 */
function post_action_transport_map(string $root) : array {
	preg_match('/var actions = (\{.*?\});/s', file_get_contents($root . '/include/layout.js'), $match);

	return json_decode($match[1], true, 512, JSON_THROW_ON_ERROR);
}

/**
 * Return the actions each page's dispatcher guard sends to csrf_require_post(),
 * either in a top-level in_array() guard or as the first statement of its case.
 *
 * @param string $root The Cacti root directory
 *
 * @return array<string, list<string>>
 */
function post_action_dispatcher_guards(string $root) : array {
	$guards = [];

	foreach (glob($root . '/*.php') as $file) {
		$source = file_get_contents($file);
		$found  = [];

		if (preg_match_all('/^if \(in_array\(grv\(\'action\'\), \[(.*?)\], true\)\) \{\s*csrf_require_post\(\);/ms', $source, $matches)) {
			foreach ($matches[1] as $list) {
				preg_match_all("/'([^']+)'/", $list, $names);

				$found = array_merge($found, $names[1]);
			}
		}

		if (preg_match_all('/^\t\tcase \'([a-z_]+)\':\s*csrf_require_post\(\);/m', $source, $cases)) {
			$found = array_merge($found, $cases[1]);
		}

		if ($found !== []) {
			$guards[basename($file)] = $found;
		}
	}

	return $guards;
}

/**
 * Return each UI reference to a guarded action that is not sent by POST.
 *
 * A reference is a GET request when the first request call in the 12 lines
 * starting at it is loadUrl(), $.get(), $.ajax() or a link href, unless its
 * element carries cactiPostAction. A 'url' entry is a GET request too: a
 * CactiTableFilter link renders it as an a.pic href, which the page opens
 * with loadUrl(). A URL that is never sent within the window, such as the
 * unused options object in vdef_item_remove_confirm(), is not a request.
 *
 * An action name the source builds by concatenation, such as
 * 'action=ds_' . ($active ? 'dis' : 'en') . 'able', stands for each branch
 * literal of the ternary placed between the literal before it and the
 * literal after its closing parenthesis.
 *
 * @param string                      $root   The Cacti root directory
 * @param array<string, list<string>> $guards The guarded actions by page
 * @param array<string, list<string>> $map    The layout.js POST action map
 *
 * @return list<string>
 */
function post_action_get_references(string $root, array $guards, array $map) : array {
	$sources = array_merge(glob($root . '/*.php'), glob($root . '/lib/*.php'), glob($root . '/include/*.php'), glob($root . '/include/*.js'));
	$found   = [];

	foreach ($sources as $source) {
		$lines = file($source);

		foreach ($lines as $number => $line) {
			if (!preg_match_all('/([a-z_]+\.php)\?(?:[^\'"\s]*&)?action=([a-z_]*)(\'\s*\.\s*\(([^)]*)\)\s*\.\s*\'([a-z_]*))?/', $line, $references, PREG_SET_ORDER)) {
				continue;
			}

			foreach ($references as $reference) {
				[, $page, $action] = $reference;

				if (isset($reference[3])) {
					preg_match_all("/[?:]\s*'([a-z_]+)'/", $reference[4], $choices);

					$actions = array_map(fn ($choice) => $action . $choice . $reference[5], $choices[1]);
				} else {
					$actions = [$action];
				}

				foreach ($actions as $action) {
					if (!in_array($action, $guards[$page] ?? [], true) || in_array($action, $map[$page] ?? [], true) || str_contains($line, 'cactiPostAction')) {
						continue;
					}

					if (preg_match('/^\s*\'url\'\s*=>/', $line)) {
						$call = [1 => 'href='];
					} else {
						preg_match('/(loadUrl|postUrl|\$\.post|\$\.get|\$\.ajax|href=)/', implode('', array_slice($lines, $number, 12)), $call);
					}

					if (in_array($call[1] ?? '', ['loadUrl', '$.get', '$.ajax', 'href='], true)) {
						$found[] = $page . ' ' . $action . ' <- ' . basename($source) . ':' . ($number + 1);
					}
				}
			}
		}
	}

	return $found;
}

test('guarded actions are reached only by POST from the UI', function () {
	$root   = dirname(__DIR__, 4);
	$guards = post_action_dispatcher_guards($root);

	expect($guards)->toHaveKeys(['automation_graph_rules.php', 'automation_templates.php', 'cdef.php', 'tree.php'])
		->and(post_action_get_references($root, $guards, post_action_transport_map($root)))->toBe([]);
});

test('a guarded action dropped from the transport map is reported', function () {
	$root = dirname(__DIR__, 4);
	$map  = post_action_transport_map($root);

	$map['automation_graph_rules.php'] = array_values(array_diff($map['automation_graph_rules.php'], ['qedit']));
	$map['automation_templates.php']   = array_values(array_diff($map['automation_templates.php'], ['graph_dnd']));

	$actions = array_map(fn ($reference) => strstr($reference, ' <- ', true), post_action_get_references($root, post_action_dispatcher_guards($root), $map));

	expect(array_unique($actions))->toEqualCanonicalizing(['automation_graph_rules.php qedit', 'automation_templates.php graph_dnd']);
});

test('a filter link with a concatenated action is reported when the map omits it', function () {
	$root = dirname(__DIR__, 4);
	$map  = post_action_transport_map($root);

	// data_sources.php builds 'ds_' . (...) . 'able' and host.php builds
	// '' . (... ? 'disable_debug' : 'enable_debug'); both are filter links.
	$map['data_sources.php'] = array_values(array_diff($map['data_sources.php'] ?? [], ['ds_enable', 'ds_disable']));
	$map['host.php']         = array_values(array_diff($map['host.php'], ['enable_debug', 'disable_debug']));

	$actions = array_map(fn ($reference) => strstr($reference, ' <- ', true), post_action_get_references($root, post_action_dispatcher_guards($root), $map));

	expect(array_unique($actions))->toEqualCanonicalizing(['data_sources.php ds_disable', 'data_sources.php ds_enable', 'host.php disable_debug', 'host.php enable_debug']);
});

test('direct state-changing actions outside the global denylist are guarded', function () {
	$guards = post_action_dispatcher_guards(dirname(__DIR__, 4));

	// Each action writes on a GET request and is not in global.php's
	// $bad_actions list, so the page guard is the only POST requirement.
	$mutations = [
		'auth_profile.php'        => ['logout_everywhere', 'clear_user_settings', 'reset_default'],
		'automation_snmp.php'     => ['ajax_dnd'],
		'cdef.php'                => ['ajax_dnd'],
		'color_templates.php'     => ['ajax_dnd'],
		'data_input.php'          => ['field_remove'],
		'data_sources.php'        => ['ds_disable', 'ds_enable'],
		'graph_templates.php'     => ['ajax_dnd', 'input_remove'],
		'graphs.php'              => ['ajax_dnd'],
		'host_templates.php'      => ['item_add_dq', 'item_add_gt', 'item_remove_dq', 'item_remove_gt'],
		'user_admin.php'          => ['perm_remove'],
		'user_group_admin.php'    => ['perm_remove'],
		'vdef.php'                => ['ajax_dnd'],
	];

	foreach ($mutations as $file => $actions) {
		expect(array_diff($actions, $guards[$file] ?? []))->toBe([], $file);
	}
});

test('the transport map and the dispatcher guards list each page action once', function () {
	$root = dirname(__DIR__, 4);

	// json_decode() keeps the last of two equal keys, as the browser does, so
	// a repeated page would silently replace the earlier action list.
	preg_match('/var actions = (\{.*?\});/s', file_get_contents($root . '/include/layout.js'), $match);
	preg_match_all('/^\t"([a-z_]+\.php)": \[/m', $match[1], $pages);

	expect($pages[1])->not->toBe([])
		->and(array_keys(array_filter(array_count_values($pages[1]), fn ($count) => $count > 1)))->toBe([]);

	foreach (post_action_dispatcher_guards($root) as $file => $actions) {
		expect(array_keys(array_filter(array_count_values($actions), fn ($count) => $count > 1)))->toBe([], $file);
	}
});
