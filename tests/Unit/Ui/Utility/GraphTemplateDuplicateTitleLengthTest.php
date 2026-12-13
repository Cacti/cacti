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
 * Issue #9249: the Title Format field of the Duplicate Graph Template dialog
 * took its 'width' of 45 as the input's maxlength, so a title longer than 45
 * characters was cut off although a template name may hold 255. form_actions()
 * is loaded unchanged from graph_templates.php into a fixture namespace and
 * its confirmation data is rendered by the real form helpers.
 */

namespace CactiGraphTemplateDuplicateTitleFixture;

require_once dirname(__DIR__, 3) . '/Helpers/CactiStubs.php';
require_once dirname(__DIR__, 4) . '/include/global.php';
require_once dirname(__DIR__, 3) . '/Helpers/SourceSlice.php';

// page chrome around the confirmation form is not under test
function top_header() : void {
}

function bottom_footer() : void {
}

function form_start(string $action, string $id = '') : void {
}

function form_end() : void {
}

function html_start_box(mixed ...$args) : void {
}

function html_end_box(mixed ...$args) : void {
}

if (!function_exists(__NAMESPACE__ . '\form_actions')) {
	\cacti_fixture_source_function(dirname(__DIR__, 4) . '/graph_templates.php', 'form_actions', __NAMESPACE__);
	\cacti_fixture_source_function(dirname(__DIR__, 4) . '/lib/html_form.php', 'form_continue_confirmation', __NAMESPACE__);
}

function duplicate_title_field_html() : string {
	global $actions, $image_types, $graph_template_classes;

	$actions                = [2 => 'Duplicate'];
	$image_types            = [];
	$graph_template_classes = [];
	$_POST                  = ['drp_action' => '2', 'chk_1' => 'on'];
	$_REQUEST               = $_POST;

	ob_start();
	form_actions();

	return (string) ob_get_clean();
}

test('the duplicate Title Format field accepts a full 255 character template name (#9249)', function () {
	$html = duplicate_title_field_html();

	expect($html)->toContain("name='title_format'")
		->and($html)->toContain("maxlength='255'")
		->and($html)->not->toContain("maxlength='45'");
});

test('the visible width of the Title Format field is unchanged (#9249)', function () {
	expect(duplicate_title_field_html())->toContain("size='40'");
});
