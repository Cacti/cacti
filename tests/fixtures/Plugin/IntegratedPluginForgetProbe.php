<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.
namespace Cacti\Test\IntegratedPluginForget;

/*
 * Request coverage probe for api_plugin_uninstall_integrated().  The function
 * is loaded unchanged; the plugin registry helpers and the database are
 * recorders.  A plugin that core absorbed loses its hooks, realms, settings
 * and change log, its own uninstall is never called, and remote collectors
 * are told once.
 */

if (PHP_SAPI !== 'cli') {
	http_response_code(404);

	exit;
}

require_once dirname(__DIR__, 2) . '/Helpers/FixtureCoverage.php';
require_once dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';

$GLOBALS['ipf_calls']      = [];
$GLOBALS['ipf_registered'] = ['thold' => true, 'credentials' => false];

function ipf_record(string $call) : void {
	$GLOBALS['ipf_calls'][] = $call;
}

function cacti_sizeof($value) {
	return is_countable($value) ? count($value) : 0;
}

function api_plugin_hooks_found($plugin) {
	return $GLOBALS['ipf_registered'][$plugin];
}

function api_plugin_realms_found($plugin) {
	return $GLOBALS['ipf_registered'][$plugin];
}

function api_plugin_remove_hooks($plugin) {
	ipf_record("hooks $plugin");
}

function api_plugin_remove_realms($plugin) {
	ipf_record("realms $plugin");
}

function api_plugin_uninstall($plugin, $tables = true) {
	throw new \RuntimeException("the uninstall of $plugin was called");
}

function api_plugin_replicate_config() {
	ipf_record('replicate');
}

function db_execute_prepared($sql, $params = [], $log = true) {
	ipf_record(preg_replace('/\s+/', ' ', $sql) . ' [' . implode(',', $params) . ']');

	return true;
}

\cacti_fixture_source_function(dirname(__DIR__, 3) . '/lib/plugins.php', 'api_plugin_uninstall_integrated', __NAMESPACE__);

function ipf_assert(bool $ok, string $message) : void {
	if (!$ok) {
		throw new \RuntimeException('Assertion failed: ' . $message);
	}
}

$plugins_integrated = ['thold', 'credentials'];
api_plugin_uninstall_integrated();
ipf_assert($GLOBALS['ipf_calls'] === [
	'hooks thold',
	'realms thold',
	'DELETE FROM plugin_config WHERE directory = ? [thold]',
	'DELETE FROM plugin_db_changes WHERE plugin = ? [thold]',
	'DELETE FROM plugin_config WHERE directory = ? [credentials]',
	'DELETE FROM plugin_db_changes WHERE plugin = ? [credentials]',
	'replicate',
], 'each integrated plugin is forgotten and collectors are told once: ' . json_encode($GLOBALS['ipf_calls']));

$GLOBALS['ipf_calls'] = [];
$plugins_integrated   = [];
api_plugin_uninstall_integrated();
ipf_assert($GLOBALS['ipf_calls'] === [], 'nothing is replicated when no plugin is integrated');

print json_encode(['passed' => 2], JSON_THROW_ON_ERROR) . "\n";
