<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

/*
 * A validation error writes the request to the Cacti log beside its
 * backtrace. Fields that carry credentials or tokens are masked first.
 */

namespace {
	require_once dirname(__DIR__, 3) . '/Helpers/SourceSlice.php';

	cacti_fixture_source_function(dirname(__DIR__, 4) . '/lib/html_validate.php', 'html_validation_request_summary', 'CactiValidationSummaryFixture');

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

	test('the validation error backtrace logs the masked request', function () {
		$source = file_get_contents(dirname(__DIR__, 4) . '/lib/html_validate.php');
		$start  = strpos($source, 'function die_html_input_error(');
		$body   = substr($source, $start, strpos($source, "\nfunction ", $start + 1) ?: null);

		expect($start)->not->toBeFalse()
			->and($body)->not->toContain('json_encode($_REQUEST)')
			->and(substr_count($body, 'html_validation_request_summary()'))->toBe(2);
	});
}
