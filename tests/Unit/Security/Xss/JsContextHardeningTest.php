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
 * Regression checks for JavaScript-context output hardening.
 *
 * These tests ensure request/session derived values are encoded or normalized
 * before being embedded in JavaScript.
 */

namespace JsContextHardeningTest;

require_once dirname(__DIR__, 3) . '/Helpers/SourceSlice.php';

if (!function_exists('__')) {
	function __($text) {
		return $text;
	}
}

const JS_MARKUP = '"+alert(1)+\'</script><b id=injected>';

$root = dirname(__DIR__, 4);

require_once $root . '/lib/dsdebug.php';
require_once $root . '/lib/html_utility.php';

/**
 * Run the PHP tag a page has at one place in its script.
 *
 * @param string $file    The page
 * @param string $before  The text in front of the tag
 * @param array  $request The request variables
 * @param array  $locals  The variables the tag uses
 *
 * @return string What the tag prints
 */
function js_context_output($file, $before, array $request, array $locals = array()) {
	$old      = $_REQUEST;
	$_REQUEST = $request;

	foreach ($request as $name => $value) {
		set_request_var($name, $value);
	}

	ob_start();

	try {
		\cacti_fixture_source_block($file, __NAMESPACE__, '/' . preg_quote($before, '/') . '<\?php (print .*?;)\s*\?>/', $locals);
	} finally {
		$output   = ob_get_clean();
		$_REQUEST = $old;

		foreach (array_keys($request) as $name) {
			unset_request_var($name);
		}
	}

	return $output;
}

test('auth_profile encodes tab for JavaScript and accepts only a tab name', function () use ($root) {
	$output = js_context_output($root . '/auth_profile.php', 'var currentTab   = ', array('tab' => JS_MARKUP));

	expect(json_decode($output))->toBe(JS_MARKUP)
		->and($output)->not->toContain('</script')
		->and(file_get_contents($root . '/auth_profile.php'))->toContain("get_filter_request_var('tab', FILTER_VALIDATE_REGEXP, array('options' => array('regexp' => '/^([a-z_A-Z]+)$/')));");
});

test('plugins page accepts only a number as state and keeps request values out of its scripts', function () use ($root) {
	$contents = file_get_contents($root . '/plugins.php');

	expect($contents)->toMatch("/'state' => array\(\s*'filter' => FILTER_VALIDATE_INT,/")
		->and(preg_match_all('#<script\b.*?</script>#s', $contents, $scripts))->toBeGreaterThanOrEqual(2);

	foreach ($scripts[0] as $script) {
		expect($script)->not->toMatch('/request_var\(/');
	}
});

test('graph list view uses JSON and a list of numbers for graph list', function () use ($root) {
	$contents = file_get_contents($root . '/graph_view.php');
	$output   = js_context_output($root . '/graph_view.php', 'var graph_list_array = ', array('graph_list' => '4,,7];' . JS_MARKUP . ',x,9'));

	expect($output)->toBe('[4,7,9]')
		->and($contents)->toMatch("/'graph_list' => array\(\s*'filter' => FILTER_VALIDATE_IS_NUMERIC_LIST,/")
		->and($contents)->toContain("graph_list=<?php print get_request_var('graph_list');?>&graph_add=");
});

test('graph pages encode JS-bound PHP strings safely', function ($before, $name) use ($root) {
	$output = js_context_output($root . '/lib/html_graph.php', $before, array(), array($name => JS_MARKUP));

	expect(json_decode($output))->toBe(JS_MARKUP)
		->and($output)->not->toContain('</script');
})->with(array(
	'action' => array('var pageAction      = ', 'action'),
	'page'   => array('var graphPage       = ', 'page'),
));

test('data debug escapes tooltip title values before rendering', function () use ($root) {
	expect(file_get_contents($root . '/data_debug.php'))->toMatch('/\[\$value, \$value_title\] = dsdebug_format_value\(\$value\);\s+form_selectable_cell\(\$value, \$i, \'\', \'\', \$value_title\);/');

	[$value, $title] = dsdebug_format_value(JS_MARKUP . str_repeat('x', 100));

	ob_start();
	form_selectable_cell($value, 1, '', '', $title);
	$cell = ob_get_clean();

	expect($cell)->not->toContain('<b id')
		->and($cell)->not->toContain('</script')
		->and($cell)->toContain('&lt;b id=injected&gt;');

	$document = new \DOMDocument();
	$document->loadHTML('<?xml encoding="UTF-8"><table><tr>' . $cell . '</tr></table>');

	foreach ((new \DOMXPath($document))->query('//@*') as $attribute) {
		expect($attribute->name)->toBeIn(array('class', 'title', 'style', 'id'));
	}
});

test('auth change password keeps the return location inside its attribute', function ($referer, $return) use ($root) {
	$server  = $_SERVER;
	$session = $_SESSION ?? array();

	$_SERVER['SERVER_NAME']  = 'cacti.example.com';
	$_SERVER['HTTP_REFERER'] = $referer;
	$_SESSION                = array();

	try {
		$result = \cacti_fixture_source_block(
			$root . '/auth_changepassword.php',
			__NAMESPACE__,
			'/(\$return = validate_redirect_url\(.*?\n\}\n)\n\$user = /s',
			array('config' => array('url_path' => '/cacti/'))
		);
	} finally {
		$_SERVER  = $server;
		$_SESSION = $session;
	}

	// the address is printed into data-location='...', which the page script opens
	expect($result['return'])->toBe($return)
		->and(strpbrk($result['return'], "'\"<>"))->toBeFalse()
		->and(file_get_contents($root . '/auth_changepassword.php'))->toContain("data-location='<?php print \$return;?>'");
})->with(array(
	'page of Cacti'     => array('https://cacti.example.com/cacti/host.php?id=1', '/cacti/host.php?id=1'),
	'plugin page'       => array('https://cacti.example.com/cacti/plugins/demo/demo.php', '/cacti/plugins/demo/demo.php'),
	'other host'        => array('https://example.net/host.php', '/cacti/index.php'),
	'quote'             => array("/cacti/host.php?x=' onclick='alert(1)", '/cacti/host.php?x= onclick=alert(1)'),
	'encoded quote'     => array('/cacti/host.php?x=%27%20onclick=%27a', '/cacti/host.php?x= onclick=a'),
	'markup'            => array('/cacti/host.php?x="><b id=injected>', '/cacti/host.php?x='),
	'script address'    => array('javascript:alert(1)', '/cacti/index.php'),
	'no page at all'    => array('', '/cacti/index.php'),
));
