<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 |                                                                         |
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 | as published by the Free Software Foundation; either version 2          |
 | of the License, or (at your option) any later version.                  |
 |                                                                         |
 | This program is distributed in the hope that it will be useful,         |
 | but WITHOUT ANY WARRANTY; without even the implied warranty of          |
 | MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the           |
 | GNU General Public License for more details.                            |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
 | Cacti is designed, written and maintained by the Cacti Group.           |
 |                                                                         |
 | Please read the included docs/CONTRIBUTING.md file for more information.|
 +-------------------------------------------------------------------------+
 */

require_once __DIR__ . '/../../../../lib/functions.php';

/* filter_value() links its value only to http/https or relative targets, and
 * writes the target escaped. */

function filter_value_href_linked($href) {
	return strpos(filter_value('L', '', $href), '<a ') !== false;
}

test('http, https and relative link targets are kept', function () {
	foreach (array('https://example.test/x', 'HTTP://example.test/', 'host.php?action=edit&id=5', '/cacti/graph.php', '//example.test/x', 'graph.php#top', 'a.php?u=http://example.test') as $href) {
		expect(filter_value_href_linked($href))->toBeTrue($href);
	}
});

test('other schemes are dropped, however they are spelled', function () {
	foreach (array(
		'javascript:alert(1)',
		'JaVaScRiPt:alert(1)',
		'data:text/html,x',
		'vbscript:x',
		"  java\tscript:alert(1)",
		"java\nscript:alert(1)",
		'javascript&#58;alert(1)',
		'javascript&#x3A;alert(1)',
		'javascript&colon;alert(1)',
		'&#106;avascript:alert(1)',
		'&amp;#106;avascript:alert(1)',
		'java&#13;script:alert(1)',
		'java&#x0D;script:alert(1)',
		'java&#x0d;script:alert(1)',
		'java&#0013;script:alert(1)',
		'java&#9;script:alert(1)',
		'java&#x09;script:alert(1)',
		'java&#10;script:alert(1)',
		'java&#x0A;script:alert(1)',
		'java&#0;script:alert(1)',
		'java&Tab;script:alert(1)',
		'java&NewLine;script:alert(1)',
		'&#1;javascript:alert(1)',
		'&#x01;javascript:alert(1)',
		'&#32;javascript:alert(1)',
		'&#x1F;javascript:alert(1)',
		'java&#x10FFFF;script:alert(1)',
		'java&unknown;script:alert(1)',
	) as $href) {
		expect(filter_value_href_linked($href))->toBeFalse($href);
	}
});

test('the kept link target is escaped with double encoding', function () {
	$link = filter_value('L', '', 'https://example.test/?a=1&b="x"&c=&#13;');

	expect($link)->toContain('href="https://example.test/?a=1&amp;b=&quot;x&quot;&amp;c=&amp;#13;"');
});
