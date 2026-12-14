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
 * Any page whose address contained "link.php?id=N" took the title and breadcrumb of
 * External Link N, also for a user without the realm of that link, and a missing link
 * raised a PHP warning. The link title was also printed in the page title unescaped.
 */

require_once dirname(__DIR__, 3) . '/Helpers/IsolatedProbe.php';

/* returns the page title or breadcrumb of the page at the address, with the link queries and warnings */
function external_link_title(string $page, string $uri, string $type = 'title') : array {
	return cacti_test_isolated_probe(dirname(__DIR__, 3) . '/fixtures/Core/ExternalLinkTitleProbe.php', array(json_encode(array($page, $uri, $type))));
}

test('another page is not named after an External Link in its address', function () {
	$title = external_link_title('about.php', '/cacti/about.php?x=link.php?id=2');

	expect($title['text'])->toBe('About Cacti ')
		->and($title['queries'])->toBe(0);
});

test('the External Link page is named after its link, escaped', function () {
	expect(external_link_title('link.php', '/cacti/link.php?id=2')['text'])->toBe('External Link Ops &lt;Board&gt;');
});

test('the breadcrumb of an External Link names its link, escaped', function () {
	expect(external_link_title('link.php', '/cacti/link.php?id=2', 'url')['text'])->toContain("<a id='nav_0'>Ops &lt;Board&gt;</a>")
		->and(external_link_title('link.php', '/cacti/link.php?id=3', 'url')['text'])->toContain("<a id='nav_1' href='#'>Link Ops &lt;Console&gt;</a>");
});

test('a missing External Link raises no warning', function () {
	$title = external_link_title('link.php', '/cacti/link.php?id=99');

	expect($title['warnings'])->toBe(0)
		->and($title['text'])->toBe('External Link ');
});

test('the title names the link that link.php shows, not one written earlier in the address', function () {
	expect(external_link_title('link.php', '/cacti/link.php?id=2&id=3')['text'])->toBe('External Link Ops &lt;Console&gt;');
});

test('an id inside another parameter does not name the External Link page', function () {
	$title = external_link_title('link.php', '/cacti/link.php?x=link.php?id=2');

	expect($title['text'])->toBe('External Link ')
		->and($title['queries'])->toBe(0);
});
