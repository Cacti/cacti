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

use PHPUnit\Framework\Assert;

/*
 * A custom expectation checks its value's type with this rather than an
 * assertion: ->not treats a failed assertion as success, so a negated call on
 * the wrong type would otherwise pass without checking anything.
 */
function cacti_expectation_string(mixed $value, string $name) : string {
	if (!is_string($value)) {
		throw new InvalidArgumentException($name . '() needs a string, not ' . get_debug_type($value) . '.');
	}

	return $value;
}

/*
 * The first occurrence of each fragment must precede the first occurrence of
 * the next. Comparing strpos() results directly does not check that: a missing
 * fragment gives false, and PHP orders false before every non-zero offset, so a
 * test that a guard runs before a write still passes once the guard is deleted.
 */
expect()->extend('toContainInOrder', function (string ...$fragments) {
	cacti_expectation_string($this->value, 'toContainInOrder');

	if (count($fragments) < 2) {
		throw new InvalidArgumentException('An order needs at least two fragments.');
	}

	$previous = null;

	foreach ($fragments as $fragment) {
		$position = strpos($this->value, $fragment);

		Assert::assertNotFalse($position, 'Expected fragment is missing: ' . $fragment);

		if ($previous !== null) {
			Assert::assertGreaterThan($previous[0], $position, "Expected this fragment first: {$previous[1]}\nbefore: $fragment");
		}

		$previous = [$position, $fragment];
	}

	return $this;
});

/*
 * Text that is safe in an element or a quoted attribute: no character that can
 * open a tag or end an attribute, and every ampersand starts an entity.
 */
expect()->extend('toBeEscapedHtml', function () {
	cacti_expectation_string($this->value, 'toBeEscapedHtml');
	Assert::assertDoesNotMatchRegularExpression('/[<>"\'`]|&(?!(?:#\d+|#x[0-9a-f]+|[a-z][a-z0-9]*);)/i', $this->value);

	return $this;
});

/*
 * The path passes the folder check in lib/rrd.php that every RRDfile write
 * goes through: inside the RRA folder or a listed additional folder.
 */
expect()->extend('toPassRrdPathCheck', function () {
	cacti_expectation_string($this->value, 'toPassRrdPathCheck');
	Assert::assertTrue(rrd_path_is_writable_location($this->value), 'The RRDfile folder check refused ' . $this->value);

	return $this;
});
