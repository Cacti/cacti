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
if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}

require dirname(__DIR__) . '/Helpers/FixtureCoverage.php';
$root = dirname(__DIR__,2);
require $root . '/include/global_constants.php';
require $root . '/lib/Auth/LoginProviderInterface.php';
require dirname(__DIR__) . '/Helpers/SourceSlice.php';

foreach (['cacti_password_algorithm', 'cacti_password_decoy_for', 'cacti_password_decoy_hash'] as $name) {
	cacti_fixture_source_function($root . '/lib/auth.php', $name, '');
}
$mode          = $argv[1];
$verifications = 0;
function read_config_option($name) {
	if ($name === 'secpass_forceold' && str_starts_with($GLOBALS['mode'], 'rules')) {
		return 'on';
	}

	return $name === 'base_url' ? 'https://cacti.fixture' : '';
}
function auth_checkclear_lockout(string $username,int $realm):void {
}
function auth_process_lockout_check(string $username,int $realm):bool {
	return false;
}
function db_column_exists($table,$column) {
	return false;
}
function auth_process_lockout(string $username,int $realm):void {
}
function secpass_login_expiry_check(int $user_id,int $now):bool {
	return true;
}
function secpass_check_pass($password) {
	return 'not ok';
}
function db_execute_prepared($sql,$params = []) {
	$GLOBALS['writes'][] = strtok(trim($sql), ' ') . ' ' . implode(',', $params);

	return true;
}
function raise_message($name,$message = '',$level = 0) {
	$GLOBALS['raised'][] = $name;
}
function db_fetch_row_prepared($sql,$params = []) {
	if (str_starts_with($GLOBALS['mode'], 'rules')) {
		return ['id'=>1, 'username'=>'fixture', 'password'=>password_hash('ordinary fixture password', PASSWORD_DEFAULT), 'enabled'=>'on', 'password_change'=>$GLOBALS['mode'] === 'rules-change' ? 'on' : ($GLOBALS['mode'] === 'rules-null' ? null : '')];
	}

	if ($GLOBALS['mode'] === 'disabled') {
		return ['id'=>1, 'username'=>'fixture', 'password'=>'', 'enabled'=>''];
	}

	if ($GLOBALS['mode'] === 'wrong' || $GLOBALS['mode'] === 'empty') {
		// stored the way Cacti writes a local password
		[$algo, $options] = cacti_password_algorithm();

		return ['id'=>1, 'username'=>'fixture', 'password'=>password_hash('another password', $algo, $options), 'enabled'=>'on'];
	}

	return [];
}
function cacti_sizeof($value) {
	return is_array($value) ? count($value) : false;
}
function cacti_password_verify_login($password,$hash) {
	$GLOBALS['verifications']++;
	$GLOBALS['costs'][] = password_get_info($hash)['options']['cost'] ?? null;

	return password_verify($password,$hash);
}
function cacti_password_matching_form($password,$hash) {
	return cacti_password_verify_login($password,$hash) ? $password : null;
}
function cacti_log($message,$output = false,$environ = '',$level = 0) {
}
function cacti_decrypt_secret($value) {
	return false;
}
function get_client_addr() {
	return '127.0.0.1';
}
function __($text) {
	return $text;
}

if (str_starts_with($mode,'saml')) {
	require $root . '/lib/Auth/RedirectLoginProviderInterface.php';
	require $root . '/lib/Auth/AbstractLoginProvider.php';
	require $root . '/lib/Auth/SamlLoginProvider.php';
	$parameters = [];

	if ($mode === 'saml-message') {
		$parameters = ['want_assertions_signed'=>''];
	} elseif ($mode === 'saml-assertion') {
		$parameters = ['want_assertions_signed'=>'on'];
	}
	$provider = new Cacti\Auth\SamlLoginProvider(['id'=>1, 'parameters'=>json_encode($parameters)]);
	$settings = (new ReflectionMethod($provider,'buildSettings'))->invoke($provider);
	print json_encode($settings['security'],JSON_THROW_ON_ERROR) . "\n";
} else {
	require $root . '/lib/Auth/CredentialLoginProviderInterface.php';
	require $root . '/lib/Auth/LocalAuthLoginProvider.php';
	$provider = new Cacti\Auth\LocalAuthLoginProvider();
	$password = str_starts_with($mode,'empty') ? '' : 'ordinary fixture password';
	$result   = (new ReflectionMethod($provider,'verifyCredential'))->invokeArgs($provider,['fixture', &$password]);

	if (str_starts_with($mode, 'rules')) {
		print json_encode(['signed_in'=>$result !== [], 'message'=>$error_msg, 'writes'=>$GLOBALS['writes'] ?? [], 'raised'=>$GLOBALS['raised'] ?? []],JSON_THROW_ON_ERROR) . "\n";

		exit;
	}
	print json_encode(['result'=>$result, 'message'=>$error_msg, 'verifications'=>$verifications, 'costs'=>$GLOBALS['costs'] ?? []],JSON_THROW_ON_ERROR) . "\n";
}
