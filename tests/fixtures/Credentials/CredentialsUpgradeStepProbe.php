<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.
namespace Cacti\Test\CredentialsUpgradeStep;

/*
 * Request coverage probe for the 1.3.0 upgrade step that adopts the
 * Credentials plugin tables.  upgrade_to_1_3_0() is loaded unchanged; every
 * schema helper and sub-step it calls is a recorder, so the probe shows the
 * adoption runs exactly once, after the report upgrade and before the steps
 * that follow it.  The adoption itself runs against MariaDB in
 * CredentialsAdoptionMariaDbTest.
 */

if (PHP_SAPI !== 'cli') {
	http_response_code(404);

	exit;
}

require_once dirname(__DIR__, 2) . '/Helpers/FixtureCoverage.php';
require_once dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';

$GLOBALS['cus_calls'] = [];

const CACTI_VERSION = '1.3.0';

function cacti_sizeof($value) {
	return is_countable($value) ? count($value) : 0;
}

function db_fetch_assoc(...$args) {
	return [];
}

function generate_hash(...$args) {
	return 'fixture-hash';
}

function cus_record(string $helper) : string {
	$GLOBALS['cus_calls'][] = substr($helper, strlen(__NAMESPACE__) + 1);

	return '';
}

// The remaining helpers only record that they ran; reads find nothing.
function db_install_execute(...$args) {
	return cus_record(__FUNCTION__);
}
function upgrade_rate_limiter_state_table(...$args) {
	return cus_record(__FUNCTION__);
}
function upgrade_aggregate_item_overrides(...$args) {
	return cus_record(__FUNCTION__);
}
function db_install_change_column(...$args) {
	return cus_record(__FUNCTION__);
}
function db_install_add_column(...$args) {
	return cus_record(__FUNCTION__);
}
function db_install_add_key(...$args) {
	return cus_record(__FUNCTION__);
}
function read_config_option(...$args) {
	return cus_record(__FUNCTION__);
}
function db_table_exists(...$args) {
	return cus_record(__FUNCTION__);
}
function upgrade_rrdcheck_user_log_keys(...$args) {
	return cus_record(__FUNCTION__);
}
function upgrade_boost_process_table(...$args) {
	return cus_record(__FUNCTION__);
}
function upgrade_processes_table(...$args) {
	return cus_record(__FUNCTION__);
}
function db_fetch_cell(...$args) {
	return cus_record(__FUNCTION__);
}
function db_install_update_table(...$args) {
	return cus_record(__FUNCTION__);
}
function ldap_convert_1_3_0(...$args) {
	return cus_record(__FUNCTION__);
}
function upgrade_dsstats(...$args) {
	return cus_record(__FUNCTION__);
}
function install_unlink(...$args) {
	return cus_record(__FUNCTION__);
}
function db_column_exists(...$args) {
	return cus_record(__FUNCTION__);
}
function object_cache_update_device_totals(...$args) {
	return cus_record(__FUNCTION__);
}
function object_cache_update_data_source_totals(...$args) {
	return cus_record(__FUNCTION__);
}
function object_cache_update_graph_totals(...$args) {
	return cus_record(__FUNCTION__);
}
function object_cache_update_aggregate_totals(...$args) {
	return cus_record(__FUNCTION__);
}
function prune_deprecated_files(...$args) {
	return cus_record(__FUNCTION__);
}
function upgrade_retired_themes_1_3_0(...$args) {
	return cus_record(__FUNCTION__);
}
function upgrade_input_data_1_3_0(...$args) {
	return cus_record(__FUNCTION__);
}
function db_fetch_cell_prepared(...$args) {
	return cus_record(__FUNCTION__);
}
function upgrade_reports(...$args) {
	return cus_record(__FUNCTION__);
}
function upgrade_credentials_1_3_0(...$args) {
	return cus_record(__FUNCTION__);
}
function login_providers_convert_1_3_0(...$args) {
	return cus_record(__FUNCTION__);
}
function upgrade_user_auth_disabled_reason_1_3_0(...$args) {
	return cus_record(__FUNCTION__);
}
function upgrade_aggregate_automation_schema(...$args) {
	return cus_record(__FUNCTION__);
}
function upgrade_oidc_link_legacy_1_3_0(...$args) {
	return cus_record(__FUNCTION__);
}

\cacti_fixture_source_function(dirname(__DIR__, 3) . '/install/upgrades/1_3_0.php', 'upgrade_to_1_3_0', __NAMESPACE__);

upgrade_to_1_3_0();

$calls = $GLOBALS['cus_calls'];
$steps = array_values(array_filter($calls, fn ($call) => in_array($call, ['upgrade_reports', 'upgrade_credentials_1_3_0', 'login_providers_convert_1_3_0'], true)));

if ($steps !== ['upgrade_reports', 'upgrade_credentials_1_3_0', 'login_providers_convert_1_3_0']) {
	throw new \RuntimeException('The credentials adoption did not run once after the report upgrade: ' . json_encode($steps));
}

if (end($calls) === 'upgrade_credentials_1_3_0') {
	throw new \RuntimeException('The upgrade stopped at the credentials adoption');
}

print json_encode(['passed' => 2], JSON_THROW_ON_ERROR) . "\n";
