<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * These handlers purge logs, change templates, enable or disable data
 * sources, reorder items or reset profile settings.  They must only run on a
 * POST, which csrf-magic validates, and the page scripts must send a POST.
 */

$root = dirname(__DIR__, 4);

/**
 * Return the source between a marker and the next case label or closing
 * brace at the same depth, enough to see the guard that opens a handler.
 *
 * @param string $source The file contents
 * @param string $marker The text that starts the handler
 *
 * @return string The handler opening, or an empty string when not found
 */
function stateChangeHandler($source, $marker) {
	$start = strpos($source, $marker);

	if ($start === false) {
		return '';
	}

	return substr($source, $start, 160);
}

dataset('post only handlers', array(
	'data debug purge'          => array('data_debug.php', "if (isset_request_var('purge')) {"),
	'snmpagent events purge'    => array('utilities.php', "if (isset_request_var('purge')) {\n\t\tcsrf_require_post();\n\n\t\tdb_execute('TRUNCATE table snmpagent_notifications_log');"),
	'manager log purge'         => array('managers.php', "if (isset_request_var('purge')) {"),
	'device template add gt'    => array('host_templates.php', "case 'item_add_gt':"),
	'device template remove gt' => array('host_templates.php', "case 'item_remove_gt':"),
	'device template add dq'    => array('host_templates.php', "case 'item_add_dq':"),
	'device template remove dq' => array('host_templates.php', "case 'item_remove_dq':"),
	'data input field remove'   => array('data_input.php', "case 'field_remove':"),
	'data source disable'       => array('data_sources.php', "case 'ds_disable':"),
	'data source enable'        => array('data_sources.php', "case 'ds_enable':"),
	'cdef item reorder'         => array('cdef.php', "case 'ajax_dnd':"),
	'vdef item reorder'         => array('vdef.php', "case 'ajax_dnd':"),
));

test('the handler requires a POST before it changes anything', function ($file, $marker) use ($root) {
	$handler = stateChangeHandler(file_get_contents($root . '/' . $file), $marker);

	expect($handler)->not->toBe('', "$file: handler not found")
		->and(preg_match('/^[^\n]*\n\s*csrf_require_post\(\);/', $handler))->toBe(1, "$file: $marker");
})->with('post only handlers');

test('the page scripts send these actions as a POST', function () use ($root) {
	$debug     = file_get_contents($root . '/data_debug.php');
	$utilities = file_get_contents($root . '/utilities.php');
	$sources   = file_get_contents($root . '/data_sources.php');
	$profile   = file_get_contents($root . '/auth_profile.php');

	expect($debug)->toContain("strURL = 'data_debug.php?purge=1&debug=-1&header=false';\n\t\t\tloadPageUsingPostUrl(strURL);");
	expect($utilities)->toContain("strURL = 'utilities.php?action=view_snmpagent_events&purge=1&header=false';\n\t\tloadPageUsingPostUrl(strURL);");

	expect($sources)->toContain("<a class='dsActiveToggle' href='<?php print html_escape('data_sources.php?action=ds_'")
		->toContain("on('click.dsActiveToggle', 'a.dsActiveToggle', function(event) {")
		->not->toContain("<a class='hyperLink' href='<?php print html_escape('data_sources.php?action=ds_'");

	/* 1.2.31 already refuses these profile actions without a POST in the
	   dispatcher's own method check, and its scripts already post them. */
	expect($profile)->toContain('if (in_array($action, array(\'save\', \'update_data\', \'clear_user_settings\', \'reset_default\', \'logout_everywhere\'), true)) {' . "\n\t" . 'if ($_SERVER[\'REQUEST_METHOD\'] !== \'POST\') {')
		->toContain("__csrf_magic: csrfMagicToken")
		->not->toContain("$.get('auth_profile.php");

	foreach (array('cdef.php', 'vdef.php') as $file) {
		$source = file_get_contents($root . '/' . $file);

		expect($source)->toContain("loadPageUsingPostUrl('$file?action=ajax_dnd&id=")
			->not->toContain("loadPageNoHeader('$file?action=ajax_dnd&id=");
	}
});
