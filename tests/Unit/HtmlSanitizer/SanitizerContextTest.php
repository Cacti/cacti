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
use Cacti\HtmlSanitizer\ElementRule;
use Cacti\HtmlSanitizer\SanitizerContext;

covers(SanitizerContext::class, ElementRule::class);
mutates(SanitizerContext::class, ElementRule::class);

it('exposes stable backing values for contexts and element rules', function (): void {
	expect(array_map(static fn (SanitizerContext $c): string => $c->value, SanitizerContext::cases()))
		->toBe(['body', 'head', 'text'])
		->and(array_map(static fn (ElementRule $r): string => $r->value, ElementRule::cases()))
		->toBe(['keep', 'unwrap', 'remove']);
});
