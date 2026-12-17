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
declare(strict_types = 1);

// ->not passes whenever the expectation throws ExpectationFailedException, so a
// type check written as an assertion would let a negated call pass on any
// non-string. The custom expectations refuse such values with another error.
test('a custom expectation refuses a value that is not a string', function (string $name, array $arguments, bool $negated) {
	expect(function () use ($name, $arguments, $negated) {
		$expectation = expect(null);

		if ($negated) {
			$expectation = $expectation->not;
		}

		$expectation->{$name}(...$arguments);
	})->toThrow(InvalidArgumentException::class, $name . '() needs a string');
})->with([
	'toContainInOrder'   => ['toContainInOrder', ['guard();', 'write();']],
	'toBeEscapedHtml'    => ['toBeEscapedHtml', []],
	'toPassRrdPathCheck' => ['toPassRrdPathCheck', []],
])->with([
	'as is'   => false,
	'negated' => true,
]);
