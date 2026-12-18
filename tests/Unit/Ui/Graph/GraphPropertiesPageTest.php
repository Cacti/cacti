<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

/* The Graph Properties action of graph.php prints well-formed tables and closes the page with
 * the footer, which defines the session variables the theme scripts read when the page is
 * opened on its own. */

namespace GraphPropertiesPageTest;

require_once dirname(__DIR__, 3) . '/Helpers/IsolatedProbe.php';

function html() : string {
	static $html = null;

	return $html ??= \cacti_test_isolated_probe(dirname(__DIR__, 3) . '/fixtures/Core/GraphPropertiesProbe.php')['html'];
}

test('the outer properties table tag is well formed', function () {
	expect(html())->toContain("<table class='center' width='100%'><tr><td>")
		->not->toContain("class='cactiTable'<tr>");
});

test('the properties action closes the page with the footer after its tables', function () {
	expect(html())->toEndWith("</table></td></tr></table>\n[footer]")
		->toContain('OK &lt;done&gt;');
});
