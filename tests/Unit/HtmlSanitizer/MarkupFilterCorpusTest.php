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

use Cacti\HtmlSanitizer\MarkupFilter;

require_once dirname(__DIR__, 2) . '/fixtures/HtmlSanitizer/corpus.php';

covers(MarkupFilter::class);
mutates(MarkupFilter::class);

it('sanitises the regression corpus to the pinned output', function (string $input, string $expected): void {
	expect((new MarkupFilter(html_sanitizer_corpus_policy()))->clean($input))->toBe($expected);
})->with(html_sanitizer_corpus());

it('has a corpus of at least forty cases', function (): void {
	expect(count(html_sanitizer_corpus()))->toBeGreaterThanOrEqual(40);
});
