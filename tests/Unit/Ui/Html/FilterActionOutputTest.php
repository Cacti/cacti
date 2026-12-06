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
 * CactiTableFilter writes its form action into an inline script that builds the
 * apply and clear filter URLs. It is encoded as JavaScript string contents, so
 * a value can neither close the string nor the script block.
 */

namespace {
	// The class and the filter need only these two helpers; the page shell is not loaded.
	if (!class_exists('CactiSecureHeaders')) {
		class CactiSecureHeaders {
			public static function getNonceAttribute() : string {
				return '';
			}
		}
	}

	if (!function_exists('__')) {
		function __(string $text, ...$args) : string {
			return $text;
		}
	}

	require_once dirname(__DIR__, 4) . '/lib/html_filter.php';
}

namespace CactiFilterActionOutputTest {
	const MARKUP = '"+alert(1)+"</script><b id=injected>';

	function script_for(string $action, string $field) : string {
		$filter = new \CactiTableFilter('Header', $action, 'form_filter');
		$filter->set_filter_array([
			'rows' => [
				['filter' => ['method' => 'textbox', 'friendly_name' => 'Filter', 'filter' => FILTER_DEFAULT, 'default' => '', 'max_length' => 20]],
				[$field   => ['method' => 'drop_array', 'friendly_name' => 'Field', 'filter' => FILTER_DEFAULT, 'default' => '', 'array' => []]],
			],
		]);

		$method = new \ReflectionMethod($filter, 'create_javascript');

		ob_start();
		$method->invoke($filter);

		return (string) ob_get_clean();
	}

	test('the form action is written as JavaScript string contents', function () {
		$html = script_for('graphs.php' . MARKUP, 'host_id');

		expect($html)->not->toContain('"+alert(1)+"')
			->and($html)->not->toContain('</script><b')
			->and($html)->toContain('graphs.php\\u0022+alert(1)+\\u0022\\u003C\\/script\\u003E\\u003Cb id=injected\\u003E');
	});

	test('an ordinary action and field build the same URL as before', function () {
		$html = script_for('graphs.php', 'host_id');

		expect($html)->toContain('strURL = "graphs.php?header=false"+"&filter="+"$(\\\'#filter\').val()"+"&host_id="+"$(\\\'#host_id\').val()";')
			->and($html)->toContain('loadPageNoHeader("graphs.php?header=false&clear=true")');
	});
}
