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
 * Template export "Output to the browser" prints the XML inside a pre block.
 * Entities already in the XML, such as &lt;path_cacti&gt; in an xml_path,
 * are shown as written only when the text is encoded a second time, so the
 * copied text is the exact XML and can be imported again.
 */

namespace TemplateExportEncodingTest;

require_once dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';

function get_filter_request_var($name) {
}

function isset_request_var($name) {
	return $name == 'save_component_export';
}

function get_nfilter_request_var($name) {
	return $name == 'output_format' ? '1' : '1';
}

function get_item_xml($type, $id, $deps) {
	return $GLOBALS['xml'];
}

function top_header() {
}

function bottom_footer() {
}

\cacti_fixture_source_function(dirname(__DIR__, 3) . '/templates_export.php', 'form_save', __NAMESPACE__);

function shown(string $xml) : string {
	$GLOBALS['xml'] = $xml;

	ob_start();
	form_save();

	return (string) ob_get_clean();
}

test('the browser output shows the exact XML that was exported', function () {
	$xml = "<xml_path>&lt;path_cacti&gt;/resource</xml_path>";

	$html = shown($xml);

	// Entities already in the XML are encoded again, so the browser shows them as written.
	expect($html)->toContain('&lt;xml_path&gt;&amp;lt;path_cacti&amp;gt;/resource&lt;/xml_path&gt;');

	preg_match('#<pre>(.*)</pre>#s', $html, $match);

	expect(html_entity_decode($match[1], ENT_QUOTES | ENT_HTML5, 'UTF-8'))->toBe($xml);
});

test('quotes and angle brackets are encoded for the page', function () {
	expect(shown('<a b="c">\'</a>'))->toContain('&lt;a b=&quot;c&quot;&gt;&apos;&lt;/a&gt;');
});
