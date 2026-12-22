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
 * Every Timeout value the HTTP data input field accepts on save must also be
 * accepted by the poller; otherwise the Data Source saves cleanly and then
 * records U on every poll.  Both the fresh-install schema and the 1.3.0
 * upgrade store the field's regexp_match.
 */

require_once dirname(__DIR__, 4) . '/lib/CactiHttpPollItem.php';

const HTTP_TIMEOUT_FIELD_HASH = 'c0375ea5153e802f09700bb54cce49b5';

/**
 * Return the regexp_match a source stores for the Timeout field.
 *
 * @param string $source cacti.sql or 1_3_0.php
 *
 * @return string
 */
function http_timeout_field_regex(string $source) : string {
	$root = dirname(__DIR__, 4);

	if ($source === 'cacti.sql') {
		preg_match("/^INSERT INTO `data_input_fields` VALUES \\(\\d+,'" . HTTP_TIMEOUT_FIELD_HASH . "',(?:[^,]*,){7}'((?:[^'\\\\]|\\\\.)*)'/m", (string) file_get_contents($root . '/cacti.sql'), $match);

		expect($match)->not->toBeEmpty('Timeout field row not found in cacti.sql');

		return stripslashes($match[1]);
	}

	preg_match("/'" . HTTP_TIMEOUT_FIELD_HASH . "' => \\['[^']*', '[^']*', \\d+, '[^']*', '([^']*)'/", (string) file_get_contents($root . '/install/upgrades/1_3_0.php'), $match);

	expect($match)->not->toBeEmpty('Timeout field not found in the 1.3.0 upgrade');

	return $match[1];
}

/**
 * Report whether the poller accepts a saved Timeout value.
 *
 * @param string $timeout the value as entered
 *
 * @return bool
 */
function http_timeout_poller_accepts(string $timeout) : bool {
	try {
		CactiHttpPollItem::fromPollerItem([
			'host_id'       => 1,
			'local_data_id' => 1,
			'rrd_name'      => 'value',
			'arg1'          => 'https://device.example/api',
			'arg2'          => '/value',
			'arg3'          => CactiHttpPollItem::encodeOptions('', $timeout),
		]);

		return true;
	} catch (InvalidArgumentException) {
		return false;
	}
}

// Plain decimals only: the poller also takes ' 5' and '1e1', which the field may refuse.
test('the Timeout field accepts on save exactly the decimals the poller accepts', function (string $source, string $value) : void {
	$regex = http_timeout_field_regex($source);

	// data_sources.php and data_templates.php wrap regexp_match the same way
	$saved = preg_match('/' . $regex . '/', $value) === 1;

	expect($saved)->toBe(http_timeout_poller_accepts($value), "$source regexp '$regex' on '$value'");
})->with(['cacti.sql', '1_3_0.php'])->with([
	'', '5', '05', '1.', '.5', '0.5', '000.5', '.05', '0.001', '9', '10', '59', '59.999', '60', '060', '60.', '60.000',
	'0', '00', '0.', '0.0', '.0', '000.000', '60.5', '60.001', '61', '99', '100', '120', '600', '-5', 'abc', '.',
]);

test('the fresh-install schema and the upgrade store the same Timeout regexp', function () : void {
	expect(http_timeout_field_regex('1_3_0.php'))->toBe(http_timeout_field_regex('cacti.sql'));
});
