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
 * Regression tests for two bugs in lib/plugins.php that corrupt plugin_config:
 *
 * BUG 1 (moveup/movedown NULL->0 corruption):
 *   api_plugin_moveup() and api_plugin_movedown() swap plugin order by
 *   renaming rows via a three-step id rotation (current->temp, prior->current,
 *   temp->prior). When called at the boundary (first plugin moved up, last
 *   plugin moved down), the subquery MAX/MIN returns NULL. Cacti strips
 *   STRICT_TRANS_TABLES from the session SQL mode on every connection; under
 *   non-strict mode, UPDATE SET id = NULL on a NOT NULL column silently stores
 *   0, leaving the plugin with a corrupted primary key.
 *
 * BUG 2 (plugins_load_temp_table 1062 on id=0 row):
 *   plugin_config.id is AUTO_INCREMENT. Cacti also strips NO_AUTO_VALUE_ON_ZERO
 *   on connect. When an id=0 row exists in plugin_config (caused by bug 1 or a
 *   plugin upgrade script), the bulk INSERT INTO temp SELECT * FROM plugin_config
 *   reassigns the 0 to the next AUTO_INCREMENT sequence value, colliding with
 *   whatever row already holds that id and producing ERROR 1062.
 */

namespace PluginMoveorderBugTest;

require_once dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';

function db_fetch_cell($sql) {
	return $GLOBALS['moveorder_mode'];
}

function db_execute($sql) {
	$GLOBALS['moveorder_calls'][] = array(trim($sql));
}

function db_execute_prepared($sql, $params = array()) {
	$GLOBALS['moveorder_calls'][] = array(trim($sql), $params);
}

/**
 * Run the statements that copy plugin_config into the temporary table.
 *
 * @param string $file     Path of plugins.php
 * @param string $sql_mode The mode the session has
 *
 * @return array The statements in order
 */
function plugin_temp_table_copy($file, $sql_mode) {
	$GLOBALS['moveorder_calls'] = array();
	$GLOBALS['moveorder_mode']  = $sql_mode;

	\cacti_fixture_source_block($file, __NAMESPACE__, '/(\$orig_sql_mode = db_fetch_cell.*?)\n\t+break;/s', array('table' => 'plugin_temp'));

	return $GLOBALS['moveorder_calls'];
}

$libPluginsPath = __DIR__ . '/../../../lib/plugins.php';
$pluginsPath    = __DIR__ . '/../../../plugins.php';

// ---------------------------------------------------------------------------
// api_plugin_moveup
// ---------------------------------------------------------------------------

test('api_plugin_moveup has $prior_id !== null guard around the three-step swap', function () use ($libPluginsPath) {
	$source = file_get_contents($libPluginsPath);

	$fn_pos    = strpos($source, 'function api_plugin_moveup(');
	$guard_pos = strpos($source, 'if ($prior_id !== null)', $fn_pos);

	expect($fn_pos)->not->toBeFalse('api_plugin_moveup not found');
	expect($guard_pos)->not->toBeFalse('$prior_id !== null guard missing from api_plugin_moveup');
});

test('api_plugin_moveup swap executes only after the prior_id guard, not before', function () use ($libPluginsPath) {
	$source = file_get_contents($libPluginsPath);

	$fn_pos    = strpos($source, 'function api_plugin_moveup(');
	$guard_pos = strpos($source, 'if ($prior_id !== null)', $fn_pos);
	$swap_pos  = strpos($source, 'UPDATE plugin_config SET id = ? WHERE id = ?', $fn_pos);

	expect($guard_pos)->not->toBeFalse();
	expect($swap_pos)->not->toBeFalse();
	// The first UPDATE must come after the null guard.
	expect($swap_pos)->toBeGreaterThan($guard_pos);
});

test('api_plugin_moveup temp_id computation is inside the prior_id guard', function () use ($libPluginsPath) {
	$source = file_get_contents($libPluginsPath);

	$fn_pos      = strpos($source, 'function api_plugin_moveup(');
	$guard_pos   = strpos($source, 'if ($prior_id !== null)', $fn_pos);
	$temp_id_pos = strpos($source, '$temp_id = db_fetch_cell(\'SELECT MAX(id) FROM plugin_config\')', $fn_pos);

	expect($guard_pos)->not->toBeFalse();
	expect($temp_id_pos)->not->toBeFalse('$temp_id not found in moveup');
	// temp_id must be computed after the guard, not before the NULL check.
	expect($temp_id_pos)->toBeGreaterThan($guard_pos);
});

test('api_plugin_moveup does not assign $prior_id to any id column before the null guard', function () use ($libPluginsPath) {
	$source = file_get_contents($libPluginsPath);

	$fn_pos    = strpos($source, 'function api_plugin_moveup(');
	$guard_pos = strpos($source, 'if ($prior_id !== null)', $fn_pos);

	// Extract the slice between function start and the guard; it must contain
	// no UPDATE statement, because any UPDATE before the guard would set id
	// to a potentially NULL $prior_id value.
	$pre_guard = substr($source, $fn_pos, $guard_pos - $fn_pos);
	expect($pre_guard)->not->toContain('UPDATE plugin_config SET id');
});

// ---------------------------------------------------------------------------
// api_plugin_movedown
// ---------------------------------------------------------------------------

test('api_plugin_movedown has outer $id !== false guard', function () use ($libPluginsPath) {
	$source = file_get_contents($libPluginsPath);

	$fn_pos   = strpos($source, 'function api_plugin_movedown(');
	$id_guard = strpos($source, 'if ($id !== false)', $fn_pos);

	expect($fn_pos)->not->toBeFalse();
	expect($id_guard)->not->toBeFalse('$id !== false guard missing from api_plugin_movedown');
});

test('api_plugin_movedown has $next_id !== null guard around the three-step swap', function () use ($libPluginsPath) {
	$source = file_get_contents($libPluginsPath);

	$fn_pos    = strpos($source, 'function api_plugin_movedown(');
	$guard_pos = strpos($source, 'if ($next_id !== null)', $fn_pos);

	expect($fn_pos)->not->toBeFalse();
	expect($guard_pos)->not->toBeFalse('$next_id !== null guard missing from api_plugin_movedown');
});

test('api_plugin_movedown swap executes only after the next_id guard, not before', function () use ($libPluginsPath) {
	$source = file_get_contents($libPluginsPath);

	$fn_pos    = strpos($source, 'function api_plugin_movedown(');
	$guard_pos = strpos($source, 'if ($next_id !== null)', $fn_pos);
	$swap_pos  = strpos($source, 'UPDATE plugin_config SET id = ? WHERE id = ?', $fn_pos);

	expect($guard_pos)->not->toBeFalse();
	expect($swap_pos)->not->toBeFalse();
	expect($swap_pos)->toBeGreaterThan($guard_pos);
});

test('api_plugin_movedown does not assign $next_id to any id column before the null guard', function () use ($libPluginsPath) {
	$source = file_get_contents($libPluginsPath);

	$fn_pos    = strpos($source, 'function api_plugin_movedown(');
	$guard_pos = strpos($source, 'if ($next_id !== null)', $fn_pos);

	$pre_guard = substr($source, $fn_pos, $guard_pos - $fn_pos);
	expect($pre_guard)->not->toContain('UPDATE plugin_config SET id');
});

// ---------------------------------------------------------------------------
// plugins_load_temp_table sql_mode save/restore
// ---------------------------------------------------------------------------

test('plugins_load_temp_table saves @@SESSION.sql_mode before adding NO_AUTO_VALUE_ON_ZERO', function () use ($pluginsPath) {
	$source = file_get_contents($pluginsPath);

	$fn_pos   = strpos($source, 'function plugins_load_temp_table()');
	$save_pos = strpos($source, '$orig_sql_mode = db_fetch_cell(\'SELECT @@SESSION.sql_mode\')', $fn_pos);
	// Anchor on the PHP-side mode append, not the SET SESSION statement, so
	// the order check is not confused by the restore call that also contains
	// 'SET SESSION sql_mode'.
	$set_pos  = strpos($source, "\$modes[] = 'NO_AUTO_VALUE_ON_ZERO'", $fn_pos);

	expect($fn_pos)->not->toBeFalse();
	expect($save_pos)->not->toBeFalse('$orig_sql_mode save not found in plugins_load_temp_table');
	expect($set_pos)->not->toBeFalse('NO_AUTO_VALUE_ON_ZERO mode append not found in plugins_load_temp_table');
	// Save must come before the mode append.
	expect($save_pos)->toBeLessThan($set_pos);
});

test('plugins_load_temp_table inserts into temp table while NO_AUTO_VALUE_ON_ZERO is active', function () use ($pluginsPath) {
	$source = file_get_contents($pluginsPath);

	$fn_pos      = strpos($source, 'function plugins_load_temp_table()');
	$nav_pos     = strpos($source, 'NO_AUTO_VALUE_ON_ZERO', $fn_pos);
	$insert_pos  = strpos($source, 'INSERT INTO $table SELECT * FROM plugin_config', $fn_pos);

	expect($nav_pos)->not->toBeFalse();
	expect($insert_pos)->not->toBeFalse('bulk INSERT not found in plugins_load_temp_table');
	// INSERT must come after the mode is set.
	expect($insert_pos)->toBeGreaterThan($nav_pos);
});

test('plugins_load_temp_table copies with NO_AUTO_VALUE_ON_ZERO and restores the original sql_mode', function ($before, $during) use ($pluginsPath) {
	expect(plugin_temp_table_copy($pluginsPath, $before))->toBe(array(
		array('SET SESSION sql_mode = ?', array($during)),
		array('INSERT INTO plugin_temp SELECT * FROM plugin_config'),
		array('SET SESSION sql_mode = ?', array($before)),
	));
})->with(array(
	'the mode is added'   => array('NO_ENGINE_SUBSTITUTION', 'NO_ENGINE_SUBSTITUTION,NO_AUTO_VALUE_ON_ZERO'),
	'the mode is there'   => array('NO_AUTO_VALUE_ON_ZERO,ANSI', 'NO_AUTO_VALUE_ON_ZERO,ANSI'),
	'no mode is set'      => array('', 'NO_AUTO_VALUE_ON_ZERO'),
));
