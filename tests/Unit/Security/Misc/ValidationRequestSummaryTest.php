<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

/*
 * A validation error writes the request to the Cacti log beside its
 * backtrace. Fields that carry credentials or tokens are masked first.
 */

namespace {
	require_once dirname(__DIR__, 3) . '/Helpers/SourceSlice.php';

	foreach (['html_validation_secret_field', 'html_validation_mask_request', 'html_validation_request_summary'] as $function) {
		cacti_fixture_source_function(dirname(__DIR__, 4) . '/lib/html_validate.php', $function, 'CactiValidationSummaryFixture');
	}

	/**
	 * Run die_html_input_error() from the real file in a separate process, as
	 * the command line does, and return what it wrote to the log.
	 *
	 * @param string $variable The rejected field
	 * @param string $value    Its value
	 * @param array  $request  The request
	 *
	 * @return string The log entries, one per line
	 */
	function validationSummaryRun(string $variable, string $value, array $request) : string {
		$file = tempnam(sys_get_temp_dir(), 'cacti_vrs_');

		file_put_contents($file, '<?php
			const CACTI_CLI = true;
			const CACTI_WEB = false;
			function cacti_log(string $entry) : void { print "LOG " . $entry . PHP_EOL; }
			function cacti_debug_backtrace(string $entry) : void { print "LOG " . $entry . PHP_EOL; }
			function get_client_addr() : string { return "192.0.2.1"; }
			function isrv(string $name) : bool { return false; }
			function __esc(string $text, ...$args) : string { return vsprintf($text, $args); }
			require ' . var_export(dirname(__DIR__, 4) . '/lib/html_validate.php', true) . ';
			$_REQUEST = ' . var_export($request, true) . ';
			print "LOG Request: " . html_validation_request_summary() . PHP_EOL;
			die_html_input_error(' . var_export($variable, true) . ', ' . var_export($value, true) . ');
		');

		$output = (string) shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($file) . ' 2>&1');

		unlink($file);

		return $output;
	}

	beforeEach(function () {
		$this->saved_request = $_REQUEST;
	});

	afterEach(function () {
		$_REQUEST = $this->saved_request;
	});

	test('the request summary masks credential and token fields', function () {
		$_REQUEST = [
			'id'                   => 'x',
			'login_password'       => 'secret-one',
			'password_confirm'     => 'secret-two',
			'snmp_community'       => 'secret-three',
			'snmp_priv_passphrase' => 'secret-four',
			'__csrf_magic'         => 'secret-five',
			'api_key'              => 'secret-six',
			'description'          => 'kept',
		];

		$output  = CactiValidationSummaryFixture\html_validation_request_summary();
		$request = json_decode($output, true);

		expect($request)->toBeArray($output)
			->and($request['id'])->toBe('x')
			->and($request['description'])->toBe('kept')
			->and($request['login_password'])->toBe('********')
			->and($output)->not->toContain('secret-');
	});

	test('the request summary masks an array submitted under a credential field', function () {
		$_REQUEST = ['password' => ['secret-one', 'secret-two'], 'id' => ['1']];

		$output = CactiValidationSummaryFixture\html_validation_request_summary();

		expect(json_decode($output, true))->toBe(['password' => '********', 'id' => ['1']])
			->and($output)->not->toContain('secret-');
	});

	test('the request summary masks a credential field posted inside an array', function () {
		$_REQUEST = ['settings' => ['smtp_password' => 'secret-one', 'smtp_host' => 'kept', 'ldap' => ['bind_secret' => 'secret-two']]];

		$output = CactiValidationSummaryFixture\html_validation_request_summary();

		expect(json_decode($output, true))->toBe(['settings' => ['smtp_password' => '********', 'smtp_host' => 'kept', 'ldap' => ['bind_secret' => '********']]])
			->and($output)->not->toContain('secret-');
	});

	test('a rejected credential field does not log its value', function () {
		$output = validationSummaryRun('snmp_community', 'secret-one', ['snmp_community' => 'secret-one', 'id' => '7']);

		expect($output)->toContain('Variable:snmp_community')
			->toContain('Value:********')
			->toContain('"id":"7"')
			->not->toContain('secret-');
	});

	test('a rejected ordinary field still logs its value', function () {
		$output = validationSummaryRun('id', 'abc', ['id' => 'abc']);

		expect($output)->toContain('Variable:id, Value:abc');
	});

	test('the validation error backtrace logs the masked request', function () {
		$source = file_get_contents(dirname(__DIR__, 4) . '/lib/html_validate.php');
		$start  = strpos($source, 'function die_html_input_error(');
		$body   = substr($source, $start, strpos($source, "\nfunction ", $start + 1) ?: null);

		expect($start)->not->toBeFalse()
			->and($body)->not->toContain('json_encode($_REQUEST)')
			->and(substr_count($body, 'html_validation_request_summary()'))->toBe(2);
	});
}
