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
 * An action that changes state is sent as a POST by a cactiPostAction link.
 * The add link of a start box has to be able to do the same, and the plugin
 * links, whose result changes the menu, have to keep a full page navigation.
 * The probe renders the unchanged production code.
 */

require_once dirname(__DIR__, 2) . '/Helpers/IsolatedProbe.php';

function post_action_links_probe(string $scenario): array {
	return cacti_test_isolated_probe(dirname(__DIR__, 2) . '/fixtures/Core/PostActionLinksProbe.php', array($scenario));
}

test('a start box add link can post its action instead of following it', function () {
	$html = post_action_links_probe('start-box')['html'];

	expect($html)->toContain("<a class='cactiPostAction' href='#' data-url='data_templates.php?action=rrd_add&amp;id=7'>")
		->and($html)->toContain("title='New'");
});

test('a start box post_url with quotes and angle brackets stays inside its attribute', function () {
	$html = post_action_links_probe('start-box')['html'];

	expect($html)->toContain("data-url='graphs.php?action=x&amp;note=&apos;a&apos; &quot;b&quot; &lt;c&gt;'>");
});

test('a start box add link without post_url is still a followed link, escaped', function () {
	$html = post_action_links_probe('start-box')['html'];

	expect($html)->toContain("<a id='add_device' class='linkOverDark' href='device.php?action=edit'>")
		->and($html)->toContain("title='Add &lt;it&gt;'")
		->and($html)->not->toContain("add_device' class='linkOverDark cactiPostAction");
});

test('the data template item box adds an item with a POST only when the template is editable', function () {
	$boxes = post_action_links_probe('data-template')['boxes'];

	expect($boxes)->toHaveCount(2)
		->and($boxes[0]['add_text'])->toBe(array(array('post_url' => 'data_templates.php?action=rrd_add&id=7')))
		->and($boxes[1]['add_text'])->toBe('');
});

test('plugin enable, disable and install links keep a full page navigation', function () {
	$html = post_action_links_probe('plugin-actions')['html'];

	preg_match_all('/<a [^>]*cactiPostAction[^>]*>/', $html, $matches);

	expect($matches[0])->toHaveCount(4);

	foreach ($matches[0] as $anchor) {
		expect($anchor)->toContain("data-full-page='true'");
	}
});

test('plugin ordering links keep a full page navigation', function () {
	$html = post_action_links_probe('plugin-order')['html'];

	expect($html)->toContain("data-full-page='true' class='pic fa fa-caret-up moveArrow cactiPostAction'")
		->and($html)->toContain("data-full-page='true' class='pic fa fa-caret-down moveArrow cactiPostAction'")
		->and(substr_count($html, 'moveArrowNone'))->toBe(2);
});

test('a translated start box icon title with an apostrophe renders as the translation', function () {
	// The probe translates the tree page button titles to text with an
	// apostrophe. Decoding each printed title once must give the translation
	// back, so the browser shows the apostrophe and no entity text. This is a
	// rendering check: html_escape() never encodes an entity twice, so titles
	// escaped before html_start_box() also pass it.
	$html = post_action_links_probe('tree-buttons')['html'];

	preg_match_all("/<span class='cactiFilterAdd' title='([^']*)'>/", $html, $matches);

	expect(array_map(fn ($title) => html_entity_decode($title, ENT_QUOTES | ENT_HTML5, 'UTF-8'), $matches[1]))
		->toBe(array("Ajouter l'arbre", "Trier l'ordre croissant", "Trier l'ordre décroissant"))
		->and($html)->not->toContain('&amp;');
});

test('the graph item delete icon of a graph template does not also remove an input', function () {
	$root = dirname(__DIR__, 3);
	$page = file_get_contents($root . '/graph_templates.php');

	/* the page lists items and inputs, so the input handler must select the input icons only */
	expect(preg_match("/\\$\('\.([a-zA-Z]+)'\)\.on\('click', function\(event\) \{\s+event\.preventDefault\(\);\s+loadPageUsingPost\('graph_templates_inputs\.php'/", $page, $handler))->toBe(1)
		->and(preg_match("/<a class='([^']*)'[^\n]*data-id=/", $page, $input))->toBe(1)
		->and(preg_match("/<a class='(deleteMarker[^']*)'[^\n]*action=item_remove/", file_get_contents($root . '/lib/html.php'), $item))->toBe(1);

	expect(explode(' ', $input[1]))->toContain($handler[1])
		->and(explode(' ', $item[1]))->not->toContain($handler[1]);
});
