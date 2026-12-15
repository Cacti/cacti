<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

/*
 * Drives cacti_http()'s 'deny_private' option and its address helpers, and
 * the help.php and ss_weatherbug.php calls that turn it on. The unchanged
 * cacti_http() runs in a namespace whose cacti_http_open() records the
 * requests it is given; the call sites run in a namespace whose cacti_http()
 * records its arguments. cacti_http_open() itself runs against the PHP
 * built-in web server on a loopback port, and the default lookup resolves
 * localhost.
 */

namespace CactiHttpDestinationProbe {
	/**
	 * Records the requests cacti_http() would make instead of making them.
	 *
	 * @param array $targets Pairs of the URL to open and its stream context options.
	 * @param mixed &$headers By-ref response headers, left empty as no request is made.
	 *
	 * @return bool Always false, as no request is made.
	 */
	function cacti_http_open(array $targets, &$headers) {
		$headers = array();

		foreach ($targets as $target) {
			$GLOBALS['probe_requests'][] = $target;
		}

		return false;
	}

	/**
	 * Answers settings for the sliced cacti_http().
	 *
	 * @param string $name The setting.
	 *
	 * @return string An empty value.
	 */
	function read_config_option($name) {
		return '';
	}
}

namespace CactiHttpDestinationCallers {
	/**
	 * Records a call site's arguments.
	 *
	 * @param string $url The URL.
	 * @param int $timeout The timeout.
	 * @param array $allowlist The host allowlist.
	 * @param mixed &$status The status.
	 * @param array $options The options.
	 *
	 * @return bool Always false, as an unreachable destination.
	 */
	function cacti_http($url, $timeout = 10, array $allowlist = array(), &$status = 0, array $options = array()) {
		$GLOBALS['probe_calls'][] = array($url, $allowlist, $options);

		return false;
	}

	/**
	 * Answers settings for the help.php block.
	 *
	 * @param string $name The setting.
	 *
	 * @return string The fixture's Local Page Help Only value, empty by default.
	 */
	function read_config_option($name) {
		return $name == 'local_documentation' ? ($GLOBALS['probe_local_documentation'] ?? '') : '';
	}

	/**
	 * Answers the help.php block's page parameter.
	 *
	 * @param string $name The request variable.
	 *
	 * @return string The fixture's page value.
	 */
	function get_request_var($name) {
		return $GLOBALS['probe_help_page'];
	}

	/**
	 * Formats a help.php message without loading the translation layer.
	 *
	 * @param string $text The message.
	 * @param mixed ...$args The message arguments.
	 *
	 * @return string The formatted message.
	 */
	function __($text, ...$args) {
		return $args === array() ? $text : vsprintf($text, $args);
	}

	/**
	 * Escapes text as the help.php block expects.
	 *
	 * @param string $text The text.
	 *
	 * @return string The escaped text.
	 */
	function html_escape($text) {
		return htmlspecialchars($text, ENT_QUOTES, 'UTF-8');
	}

	/**
	 * Leaves response headers unset when the help.php block runs on the command line.
	 *
	 * @param string $header The header.
	 *
	 * @return void
	 */
	function header($header) {
	}
}

namespace {
	if (php_sapi_name() !== 'cli') {
		http_response_code(404);
		exit;
	}

	require_once dirname(__DIR__, 2) . '/Helpers/FixtureCoverage.php';
	require_once dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';
	require_once dirname(__DIR__, 2) . '/Helpers/DataInputHttpServer.php';
	require_once dirname(__DIR__, 3) . '/lib/functions.php';

	$root = dirname(__DIR__, 3);

	/**
	 * Throws when a probe result differs from the expected one.
	 *
	 * @param string $name The case name.
	 * @param mixed $actual The result.
	 * @param mixed $expected The expected result.
	 *
	 * @return void
	 */
	function probe_expect($name, $actual, $expected) {
		if ($actual !== $expected) {
			throw new RuntimeException($name . ': got ' . var_export($actual, true));
		}

		$GLOBALS['probe_passed']++;
	}

	$probe_passed = 0;
	$lookup       = static function ($name) {
		return array(
			array('type' => 'CNAME', 'target' => 'alias.example'),
			array('type' => 'A', 'ip' => '8.8.8.8'),
			array('type' => 'AAAA', 'ipv6' => '2606:4700:4700::1111'),
		);
	};

	foreach (array(
		'not an address' => array('bogus', false),
		'mapped private' => array('::ffff:10.0.0.1', false),
		'mapped public'  => array('::ffff:8.8.8.8', true),
		'v6 special'     => array('2001:db8::1', false),
		'v6 outside'     => array('fd00::1', false),
		'v6 public'      => array('2606:4700:4700::1111', true),
		'v4 special'     => array('100.64.0.1', false),
		'v4 public'      => array('8.8.8.8', true),
	) as $name => [$ip, $public]) {
		probe_expect($name, cacti_http_is_public_address($ip), $public);
	}

	foreach (array(
		'bracketed' => array('[::1]', true),
		'ipv4'      => array('127.0.0.1', true),
		'percent'   => array('a%2eb', false),
		'numeric'   => array('0x7f.1', false),
		'name'      => array('docs.cacti.net', true),
	) as $name => [$host, $canonical]) {
		probe_expect('host ' . $name, cacti_http_is_canonical_host($host), $canonical);
	}

	probe_expect('literal', cacti_http_public_addresses('[2606:4700:4700::1111]'), array('2606:4700:4700::1111'));
	probe_expect('lookup', cacti_http_public_addresses('docs.example', $lookup), array('8.8.8.8', '2606:4700:4700::1111'));
	probe_expect('private literal', cacti_http_public_addresses('10.0.0.1'), array());
	probe_expect('failed lookup', cacti_http_public_addresses('docs.example', static fn () => false), array());

	cacti_fixture_source_function($root . '/lib/functions.php', 'cacti_http', 'CactiHttpDestinationProbe');

	$probe_requests = array();
	$status         = 0;

	probe_expect('user info', CactiHttpDestinationProbe\cacti_http('http://u:p@docs.example/', 1, array(), $status, array('deny_private' => true)), false);
	probe_expect('shorthand', CactiHttpDestinationProbe\cacti_http('http://2130706433/', 1, array(), $status, array('deny_private' => true)), false); // NOSONAR plain-HTTP test URL, no request leaves the host
	probe_expect('loopback', CactiHttpDestinationProbe\cacti_http('http://127.0.0.1/', 1, array(), $status, array('deny_private' => true)), false);
	probe_expect('nothing requested', $probe_requests, array());

	CactiHttpDestinationProbe\cacti_http('https://docs.example:8443/a?b=1', 1, array(), $status, array('deny_private' => true, 'lookup' => $lookup));
	CactiHttpDestinationProbe\cacti_http('http://docs.example/', 1, array(), $status, array('deny_private' => true, 'lookup' => $lookup));
	CactiHttpDestinationProbe\cacti_http('http://192.168.100.1/cgibin/opcfg', 1); // NOSONAR plain-HTTP test URL, no request leaves the host

	probe_expect('pinned https url', $probe_requests[0][0], 'https://8.8.8.8:8443/a?b=1');
	probe_expect('pinned https host', $probe_requests[0][1]['http']['header'], "Accept: */*\r\nConnection: close\r\nHost: docs.example:8443\r\n");
	probe_expect('pinned https peer', $probe_requests[0][1]['ssl']['peer_name'], 'docs.example');
	probe_expect('pinned http url', $probe_requests[2][0], 'http://8.8.8.8:80/'); // NOSONAR plain-HTTP test URL, no request leaves the host
	probe_expect('pinned http host', $probe_requests[2][1]['http']['header'], "Accept: */*\r\nConnection: close\r\nHost: docs.example\r\n");
	probe_expect('pinned ipv6', cacti_http_pin_request(parse_url('http://h'), '::2', array('http' => array('header' => '')))[0], 'http://[::2]:80/'); // NOSONAR plain-HTTP test URL, no request leaves the host
	probe_expect('pinned second address', $probe_requests[1][0], 'https://[2606:4700:4700::1111]:8443/a?b=1');
	probe_expect('option off', $probe_requests[4][0], 'http://192.168.100.1/cgibin/opcfg'); // NOSONAR plain-HTTP test URL, no request leaves the host

	probe_expect('default lookup', cacti_http_public_addresses('localhost'), array());

	$server  = data_input_http_server_start();
	$probe   = stream_socket_server('tcp://127.0.0.1:0');
	$closed  = 'http://' . stream_socket_get_name($probe, false) . '/plain'; // NOSONAR closed loopback port
	$context = array('http' => array('timeout' => 2, 'ignore_errors' => true));

	fclose($probe);

	try {
		probe_expect('fall through', cacti_http_open(array(array($closed, $context), array('http://' . $server['address'] . '/plain', $context)), $headers), "line one\nline two\n"); // NOSONAR local plain-HTTP fixture server
		probe_expect('unreachable', cacti_http_open(array(array($closed, $context)), $headers), false);
	} finally {
		data_input_http_server_stop($server);
	}

	$probe_calls = array();

	cacti_fixture_source_function($root . '/scripts/ss_weatherbug.php', 'ss_weatherbug_collect', 'CactiHttpDestinationCallers');

	// loads the parse and format helpers without running the command line entry point
	$called_by_script_server = true;

	require_once $root . '/scripts/ss_weatherbug.php';

	// the modem scripts keep the option off and only gained comments; loading them gives the coverage report evidence for those files
	require_once $root . '/scripts/ss_3com_cable_modem.php';
	require_once $root . '/scripts/ss_motorola_surfboard_SB6141.php';

	CactiHttpDestinationCallers\ss_weatherbug_collect();

	probe_expect('weatherbug', $probe_calls[0][2], array('deny_private' => true));

	/**
	 * Runs the help.php page block and decodes the JSON it prints.
	 *
	 * @param string $page The page parameter.
	 * @param string $local The Local Page Help Only setting.
	 * @param array $config The base_path and url_path the block sees.
	 *
	 * @return array The decoded response.
	 */
	function probe_help($page, $local, array $config) {
		$GLOBALS['probe_help_page']           = $page;
		$GLOBALS['probe_local_documentation'] = $local;

		ob_start();
		cacti_fixture_source_block($GLOBALS['root'] . '/help.php', 'CactiHttpDestinationCallers', '/\n\t(\$page = preg_replace\(.*?\n\t\}\n)/s', array('config' => $config));

		return json_decode(ob_get_clean(), true);
	}

	$docs_root = sys_get_temp_dir() . '/cacti-help-docs-' . getmypid();
	$docs      = array('base_path' => $docs_root, 'url_path' => '/cacti/');

	mkdir($docs_root . '/docs', 0700, true);
	file_put_contents($docs_root . '/docs/Graphs.html', '');
	file_put_contents($docs_root . '/docs/Graphs.md', '');
	file_put_contents($docs_root . '/docs/Devices.md', '');

	try {
		probe_expect('help remote', probe_help('Graphs.html', '', $docs), array('status' => 'Success', 'location' => 'https://www.cacti.net/docs/Graphs.html'));
		probe_expect('help remote md', probe_help('Graphs.md', '', $docs)['location'], 'https://www.cacti.net/docs/Graphs.html');
		probe_expect('help remote traversal', probe_help('../../x/Gr<a>phs.html', '', $docs)['location'], 'https://www.cacti.net/docs/Graphs.html');
		probe_expect('help no page', probe_help('/', '', $docs), array('status' => 'Not Found', 'title' => 'Help Not Found', 'message' => 'This page has no Help page.'));
		probe_expect('help local html', probe_help('Graphs.md', 'on', $docs), array('status' => 'Success', 'location' => '/cacti/docs/Graphs.html'));
		probe_expect('help local md', probe_help('Devices.html', 'on', $docs), array('status' => 'Success', 'location' => '/cacti/docs/Devices.md'));
		probe_expect('help local missing', probe_help('Sites.html', 'on', $docs)['status'], 'Not Found');
		probe_expect('help local missing page', strpos(probe_help('Sites.html', 'on', $docs)['message'], "'Sites'") !== false, true);
	} finally {
		array_map('unlink', glob($docs_root . '/docs/*'));
		rmdir($docs_root . '/docs');
		rmdir($docs_root);
	}

	// help.php only links the documentation, it never requests it
	probe_expect('help no request', count($probe_calls), 1);

	print json_encode(array('passed' => $probe_passed), JSON_THROW_ON_ERROR) . "\n";
}
