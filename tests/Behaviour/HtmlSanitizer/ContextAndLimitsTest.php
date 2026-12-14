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
use Cacti\HtmlSanitizer\SanitizerContext;
use Cacti\HtmlSanitizer\SanitizerPolicy;

test('Content for a title or textarea is returned as text', function (string $element): void {
	// Given the safe defaults
	$filter = new MarkupFilter(SanitizerPolicy::safeDefaults());

	// When markup is cleaned for an element that only holds text
	$output = $filter->clean('<b>Bold</b> & </' . $element . '><script>x()</script>', SanitizerContext::Text);

	// Then nothing in it can become markup
	expect($output)->toBe('&lt;b&gt;Bold&lt;/b&gt; &amp; &lt;/' . $element . '&gt;&lt;script&gt;x()&lt;/script&gt;');
})->with(['title', 'textarea']);

test('Content for the document head keeps only head elements', function (): void {
	// Given a policy that keeps the title element and paragraphs
	$filter = new MarkupFilter((new SanitizerPolicy())->keepElement('title')->keepElement('p'));

	// When head content mixed with body content is cleaned for head
	$output = $filter->clean('<title>Dashboard</title><p>Body text</p>', SanitizerContext::Head);

	// Then only the title remains
	expect($output)->toBe('<title>Dashboard</title>');
});

test('Over-long input is cut to the configured limit without breaking a character', function (): void {
	// Given a 10 byte limit
	$filter = new MarkupFilter((new SanitizerPolicy())->limitInputBytes(10));

	// When a longer text with multi-byte characters is cleaned
	$output = $filter->clean('ééééééééé');

	// Then the result is valid UTF-8 within the limit
	expect($output)->toBe('ééééé')
		->and(mb_check_encoding($output, 'UTF-8'))->toBeTrue();
});

test('Input that is not valid UTF-8 produces no output', function (): void {
	// Given the safe defaults
	$filter = new MarkupFilter(SanitizerPolicy::safeDefaults());

	// When bytes that are not UTF-8 are cleaned
	$output = $filter->clean("<p>caf\xE9</p>");

	// Then nothing is returned
	expect($output)->toBe('');
});

test('Cleaning the output again changes nothing', function (string $input): void {
	// Given the safe defaults
	$filter = new MarkupFilter(SanitizerPolicy::safeDefaults());

	// When the output is cleaned a second time
	$once  = $filter->clean($input);
	$twice = $filter->clean($once);

	// Then it is unchanged
	expect($twice)->toBe($once);
})->with([
	'unclosed tags'             => ['<p><b>bold<i>both</p>text'],
	'comment around markup'     => ['<!-- <img src=x onerror=run()> -->after'],
	'unwrapped block in inline' => ['<span><div>x</div></span>'],
	'entities'                  => ['&amp;lt;&#60;&lt;'],
]);
