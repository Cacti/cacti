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
 * Item, tree, RRA, and ordering actions change state and were reachable by GET,
 * so a cross-origin request could delete or reorder objects using the victim's
 * authentication state.
 *
 * The guard and the links have to move together: adding the actions to
 * $bad_actions while a page still links them by GET breaks the delete it is
 * meant to protect. These two assertions fail in opposite directions, so
 * neither half can land alone.
 */

/**
 * Every GET reachable action whose handler mutates state. Read-only actions are
 * deliberately absent: item_edit, readme, changelog, latest, avail and the
 * *_confirm dialogs render a page and change nothing.
 *
 * @return array<int, string> Action names.
 */
function guarded_actions() {
    return array(
        'item_remove', 'item_moveup', 'item_movedown',
        'item_remove_gsv', 'item_remove_dssv',
        'item_moveup_gsv', 'item_moveup_dssv',
        'item_movedown_gsv', 'item_movedown_dssv',
        'delete_node', 'create_node', 'rename_node', 'move_node', 'copy_node',
        'gt_remove', 'query_remove', 'remove', 'change_leaf',
        'moveup', 'movedown',
        'tree_up', 'tree_down', 'move_page_up', 'move_page_down',
        'rrd_add', 'rrd_remove',
        'input_remove',
    );
}

/**
 * A pattern matching any guarded action, longest name first so that
 * item_remove_gsv is not matched as item_remove.
 *
 * @return string A regex alternation.
 */
function guarded_action_pattern() {
    $actions = guarded_actions();

    usort($actions, function ($a, $b) {
        return strlen($b) - strlen($a);
    });

    return 'action=(?:' . implode('|', array_map('preg_quote', $actions)) . ')(?![a-z_])';
}

function item_action_files() {
    $root  = dirname(__DIR__, 4);
    $found = array();

    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));

    foreach ($it as $file) {
        $path = $file->getPathname();

        if (substr($path, -4) !== '.php') {
            continue;
        }

        if (strpos($path, '/include/vendor/') !== false || strpos($path, '/tests/') !== false) {
            continue;
        }

        $src = file_get_contents($path);

        if ($src !== false && preg_match('/' . guarded_action_pattern() . '/', $src)) {
            $found[] = substr($path, strlen($root) + 1);
        }
    }

    sort($found);

    return $found;
}

test('every state changing action is refused without a POST token', function () {
    $src = file_get_contents(dirname(__DIR__, 4) . '/include/global.php');

    expect($src)->not->toBeFalse();

    $start = strpos($src, '$bad_actions = array(');

    expect($start)->not->toBeFalse();

    $list = substr($src, $start, strpos($src, ');', $start) - $start);

    $missing = array();

    foreach (guarded_actions() as $action) {
        if (strpos($list, "'" . $action . "'") === false) {
            $missing[] = $action;
        }
    }

	expect($missing)->toBe(array());
	expect($src)->toContain("header('Allow: POST')")
		->and($src)->toContain('http_response_code(405)');
});

test('no page still links a state changing action by GET', function () {
    $files = item_action_files();

    expect($files)->not->toBe(array());

    $unconverted = array();

    foreach ($files as $file) {
        $src = file_get_contents(dirname(__DIR__, 4) . '/' . $file);

        /* Anchors are emitted across two lines in places, so collapse the file
           before pairing an href with the class that posts it. An anchor
           written as template HTML holds PHP tags, whose closing ?> would end
           the match early, so drop those. */
        $flat = str_replace('?>', '', preg_replace('/\s+/', ' ', $src));

		if (preg_match_all('/<a\b[^>]*?' . guarded_action_pattern() . '[^>]*>/', $flat, $matches)) {
			foreach ($matches[0] as $anchor) {
				$has_safe_href = strpos($anchor, "href='#'") !== false
					|| strpos($anchor, 'href="#"') !== false;
				$uses_global_handler = strpos($anchor, 'cactiPostAction') !== false;
				$uses_page_handler   = strpos($anchor, 'remover') !== false
					&& strpos($src, "$('.remover').on('click'") !== false
					&& strpos($src, 'cactiPreparePostRequestFromUrl') !== false;

				if (!$has_safe_href || (!$uses_global_handler && !$uses_page_handler)) {
					$unconverted[] = $file;
                    break;
                }
            }
        }
    }

    expect($unconverted)->toBe(array());
});

test('the cactiPostAction handler posts the token and refuses another origin', function () {
    $js = file_get_contents(dirname(__DIR__, 4) . '/include/layout.js');

    expect($js)->not->toBeFalse();

    /* The class has to be bound on its own, not only through the ajaxAnchors
       selector, because several tagged anchors carry none of the classes that
       selector names. */
    expect($js)->toContain(".cactiPostAction')")
        ->and($js)->toContain('submitPageUsingPost')
        ->and($js)->toContain('cactiPreparePostRequestFromUrl')
		->and($js)->toContain('event.stopImmediatePropagation()');

    $start = strpos($js, 'function cactiPreparePostRequest(');

    expect($start)->not->toBeFalse();

    $body = substr($js, $start, 600);

    expect($body)->toContain('csrfMagicToken')
        ->and($body)->toContain('__csrf_magic')
        ->and($body)->toContain('Refusing to send a CSRF token to a different origin');
});

test('no start box add link follows a state changing action by GET', function () {
	/* html_start_box() prints a string add_text as a plain link, so a guarded
	   action passed that way is answered with a 405 instead of being posted. */
	$unconverted = array();

	foreach (item_action_files() as $file) {
		$flat = preg_replace('/\s+/', ' ', file_get_contents(dirname(__DIR__, 4) . '/' . $file));

		/* the add_text argument follows the alignment: 'center', 'url' or 'center', (cond ? 'url' : '') */
		if (preg_match('/html_start_box\([^;]*?\'(?:left|center|right)\', \(?(?:[^,;?]*\? )?\'[a-z_]+\.php\?' . guarded_action_pattern() . '/', $flat)) {
			$unconverted[] = $file;
		}
	}

	expect($unconverted)->toBe(array());

	$data_templates = file_get_contents(dirname(__DIR__, 4) . '/data_templates.php');
	$html           = file_get_contents(dirname(__DIR__, 4) . '/lib/html.php');

	expect($data_templates)->toContain("'post_url' => 'data_templates.php?action=rrd_add&id='")
		->and($html)->toContain("isset(\$icon['post_url'])")
		->and($html)->toContain('cactiPostAction');
});

test('a POST action link is shown in the running page instead of a bare form submit', function () {
	$js = file_get_contents(dirname(__DIR__, 4) . '/include/layout.js');

	expect($js)->not->toBeFalse();

	/* Both click handlers have to go through the page loader. Handlers redirect
	   to header=false URLs, which a browser form submit would show as the whole
	   document with no menu or styles. */
	expect($js)->toContain('function loadPageUsingPostAction(')
		->and($js)->toContain('function cactiPostActionClick(')
		->and($js)->not->toContain('submitPageUsingPost($(this).data(')
		->and(substr_count($js, 'cactiPostActionClick(this)'))->toBe(2);
});

test('plugin actions keep a full page navigation so the menu is rebuilt', function () {
	$plugins = file_get_contents(dirname(__DIR__, 4) . '/plugins.php');

	expect($plugins)->not->toBeFalse();

	preg_match_all('/<a\b[^>]*cactiPostAction[^>]*>/', $plugins, $matches);

	expect($matches[0])->not->toBe(array());

	foreach ($matches[0] as $anchor) {
		expect($anchor)->toContain("data-full-page='true'");
	}
});
