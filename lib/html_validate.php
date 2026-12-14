<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 |                                                                         |
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 | as published by the Free Software Foundation; either version 2          |
 | of the License, or (at your option) any later version.                  |
 |                                                                         |
 | This program is distributed in the hope that it will be useful,         |
 | but WITHOUT ANY WARRANTY; without even the implied warranty of          |
 | MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the           |
 | GNU General Public License for more details.                            |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
 | This code is designed, written, and maintained by the Cacti Group. See  |
 | about.php and/or the AUTHORS file for specific developer information.   |
 +-------------------------------------------------------------------------+
 | http://www.cacti.net/                                                   |
 +-------------------------------------------------------------------------+
*/

/**
 * Validates if the given value is equal to the comparison value.
 *
 * @param mixed  $value    The value to be validated.
 * @param mixed  $c_value  The value to compare against.
 * @param string $variable The name of the variable being validated.
 */
function input_validate_input_equals(mixed $value, mixed $c_value, string $variable = '') : void {
	if ($value != $c_value) {
		die_html_input_error($variable, $value);
	}
}

/**
 * Validates if the given value is a number.
 *
 * @param mixed  $value    The value to be validated.
 * @param string $variable The name of the variable being validated. This is used in the error message.
 */
function input_validate_input_number(mixed $value, string $variable = '') : void {
	if ((!is_numeric($value)) && ($value != '')) {
		die_html_input_error($variable, $value);
	}
}

/**
 * Validates the input value against a given regular expression.
 *
 * @param string $value    The input value to be validated.
 * @param string $regex    The regular expression to validate the input value against.
 * @param string $variable The name of the variable being validated, used for error reporting.
 */
function input_validate_input_regex(string $value, string $regex, string $variable = '') : void {
	if ($value != null && $value != '' && (!preg_match('/' . $regex . '/', $value))) {
		die_html_input_error($variable, $value);
	}
}

/**
 * Logs an input validation error for a given variable.
 *
 * This function logs a debug backtrace message indicating that input validation
 * was not performed for the specified variable.
 *
 * @param string $variable The name of the variable for which input validation was not performed.
 */
function html_log_input_error(string $variable) : void {
	cacti_debug_backtrace("Input Validation Not Performed for '$variable'");
}

/**
 * Whether a request field carries a credential or token by its name.
 *
 * @param int|string $name The field name.
 *
 * @return bool True when the field's value must not be written to the log.
 */
function html_validation_secret_field(int|string $name) : bool {
	return preg_match('/pass|secret|community|token|csrf|key/i', (string) $name) === 1;
}

/**
 * Masks the values of credential and token fields in request data, at any
 * depth, since a form can post them inside an array.
 *
 * @param array $request The request data.
 *
 * @return array The request data with those values replaced.
 */
function html_validation_mask_request(array $request) : array {
	foreach ($request as $key => $value) {
		if (html_validation_secret_field($key)) {
			$request[$key] = '********';
		} elseif (is_array($value)) {
			$request[$key] = html_validation_mask_request($value);
		}
	}

	return $request;
}

/**
 * Encodes the current request for a validation error backtrace with the
 * values of credential and token fields masked, so passwords and SNMP secrets
 * submitted alongside the rejected variable are not copied into the Cacti log.
 *
 * @return string The JSON-encoded request.
 */
function html_validation_request_summary() : string {
	return (string) json_encode(html_validation_mask_request($_REQUEST), JSON_INVALID_UTF8_SUBSTITUTE);
}

/**
 * Writes a structured security event for an input validation failure.
 *
 * Rejected values and request payloads are deliberately excluded to avoid
 * copying credentials or other sensitive input into the security log.
 *
 * @param mixed $variable Name of the rejected input variable.
 *
 * @return string Correlation identifier for related diagnostic log entries.
 */
function security_log_input_validation_failure(mixed $variable) : string {
	$event_id       = bin2hex(random_bytes(16));
	$source_address = CACTI_CLI ? '' : get_client_addr();
	$event          = [
		'event'          => 'input_validation_failure',
		'event_id'       => $event_id,
		'variable'       => is_scalar($variable) ? (string) $variable : gettype($variable),
		'source_address' => $source_address === false ? '' : (string) $source_address,
		'request_method' => isset($_SERVER['REQUEST_METHOD']) ? (string) $_SERVER['REQUEST_METHOD'] : PHP_SAPI,
		'script'         => isset($_SERVER['SCRIPT_NAME']) ? basename((string) $_SERVER['SCRIPT_NAME']) : ''
	];

	cacti_log(json_encode($event, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE), false, 'SECURITY');

	return $event_id;
}

/**
 * Terminates the script execution and outputs an error message for HTML input validation errors.
 *
 * @param mixed  $variable - The name of the variable that caused the validation error.
 * @param mixed  $value    - The value of the variable that caused the validation error.
 * @param string $message  - An optional custom error message.
 */
function die_html_input_error(mixed $variable = null, mixed $value = null, string $message = '') : void {
	$event_id = security_log_input_validation_failure($variable);
	$func     = CACTI_CLI ? 'trim' : 'htmle';

	// A request can carry an array where a scalar is expected (?id[]=1); name its
	// type, as the security log does, since the escapers accept only strings.
	// The rejected value is shown and logged; a credential field's value is not.
	if ($value !== null && is_scalar($variable) && html_validation_secret_field((string) $variable)) {
		$value = '********';
	}

	$variable = ($variable !== null ? ', Variable:' . $func(is_scalar($variable) ? (string) $variable : gettype($variable)) : '');
	$value    = ($value !== null ? ', Value:' . $func(is_scalar($value) ? (string) $value : gettype($value)) : '');

	if ($message == '') {
		$message = __esc('Validation error for variable %s with a value of %s.  See backtrace below for more details.', $variable, $value);
	} elseif (!CACTI_CLI) {
		$message = htmle($message);
	}

	$isWeb = CACTI_WEB || isrv('json');
	cacti_debug_backtrace('Validation Error, Event: ' . $event_id . $variable . $value, $isWeb);

	if (!$isWeb) {
		print $message . PHP_EOL;

		exit(1);
	}

	if (isrv('json')) {
		cacti_debug_backtrace('Validation Error, Event: ' . $event_id . $variable . $value . ', Source: ' . get_client_addr() . ', Request: ' . html_validation_request_summary(), false);

		print json_encode(
			[
				'status'       => '500',
				'statusText'   => __('Validation Error'),
				'responseText' => $message
			]
		);
	} else {
		cacti_debug_backtrace('Validation Error, Event: ' . $event_id . $variable . $value . ', Source: ' . get_client_addr() . ', Request: ' . html_validation_request_summary(), true);

		print "<table style='width:100%;text-align:center;'><tr><td>$message</td></tr></table>";

		bottom_footer();
	}

	exit;
}
