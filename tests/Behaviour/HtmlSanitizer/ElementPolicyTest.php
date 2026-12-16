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
use Cacti\HtmlSanitizer\MarkupFilter;
use Cacti\HtmlSanitizer\SanitizerPolicy;

test('An element the policy does not keep is removed together with its content', function (): void {
	// Given a policy that keeps paragraphs only
	$filter = new MarkupFilter((new SanitizerPolicy())->keepElement('p'));

	// When markup with an unknown widget is cleaned
	$output = $filter->clean('<p>Kept</p><widget>Secret <b>bold</b></widget>');

	// Then the widget and everything inside it is gone
	expect($output)->toBe('<p>Kept</p>');
});

test('An unwrapped element loses its tag but keeps its content', function (): void {
	// Given a policy that unwraps div and keeps emphasis
	$filter = new MarkupFilter((new SanitizerPolicy())->keepElement('em')->unwrapElement('div'));

	// When markup inside a div is cleaned
	$output = $filter->clean('<div class="box">Hello <em>there</em></div>');

	// Then the text and the emphasis remain without the div
	expect($output)->toBe('Hello <em>there</em>');
});

test('A removed element is removed even inside kept markup', function (): void {
	// Given the safe defaults with tables removed
	$filter = new MarkupFilter(SanitizerPolicy::safeDefaults()->removeElement('table'));

	// When a paragraph and a table are cleaned
	$output = $filter->clean('<p>Intro</p><table><tr><td>cell</td></tr></table>');

	// Then only the paragraph remains
	expect($output)->toBe('<p>Intro</p>');
});

test('The safe set keeps formatting but not styles, classes or identifiers', function (): void {
	// Given the safe defaults
	$filter = new MarkupFilter(SanitizerPolicy::safeDefaults());

	// When formatted markup with presentation hooks is cleaned
	$output = $filter->clean('<h2 id="x" class="y" style="color:red" title="T">Head</h2><ol start="3"><li>three</li></ol>');

	// Then the structure and semantic attributes remain and the hooks are gone
	expect($output)->toBe('<h2 title="T">Head</h2><ol start="3"><li>three</li></ol>');
});

test('An attribute can be kept on every element and removed again on one', function (): void {
	// Given paragraphs and spans with class kept everywhere except on spans
	$policy = (new SanitizerPolicy())->keepElement('p')->keepElement('span')->keepAttribute('class')->removeAttribute('class', 'span');

	// When both carry a class
	$output = (new MarkupFilter($policy))->clean('<p class="a"><span class="b">x</span></p>');

	// Then only the paragraph keeps it
	expect($output)->toBe('<p class="a"><span>x</span></p>');
});

test('A set attribute replaces whatever the input supplied', function (): void {
	// Given links whose target is always a new window
	$policy = (new SanitizerPolicy())->keepElement('a', 'href', 'target')->setAttribute('a', 'target', '_blank');

	// When a link asks for another target
	$output = (new MarkupFilter($policy))->clean('<a href="https://example.org/" target="_self">x</a>');

	// Then the set value is used
	expect($output)->toBe('<a href="https://example.org/" target="_blank">x</a>');
});

test('Event handler attributes are never kept even when a policy names them', function (): void {
	// Given a policy that explicitly keeps onclick on buttons
	$policy = (new SanitizerPolicy())->keepElement('button', 'onclick', 'type');

	// When a button with a handler is cleaned
	$output = (new MarkupFilter($policy))->clean('<button type="button" onclick="run()">Go</button>');

	// Then the handler is removed
	expect($output)->toBe('<button type="button">Go</button>');
});

test('Scripts are always removed even when a policy keeps them', function (): void {
	// Given a policy that tries to keep script
	$policy = (new SanitizerPolicy())->keepElement('script')->keepElement('p');

	// When markup with a script is cleaned
	$output = (new MarkupFilter($policy))->clean('<p>a</p><script>run()</script>');

	// Then the script is gone
	expect($output)->toBe('<p>a</p>');
});

test('Unknown elements can be configured to keep their content', function (): void {
	// Given a policy that unwraps unlisted elements
	$policy = (new SanitizerPolicy())->forUnlistedElements(ElementRule::Unwrap);

	// When markup made of unknown elements is cleaned
	$output = (new MarkupFilter($policy))->clean('<x-card><x-title>Hello</x-title></x-card>');

	// Then their text survives
	expect($output)->toBe('Hello');
});

test('Configuring a policy never changes the policy it came from', function (): void {
	// Given a base policy
	$base = (new SanitizerPolicy())->keepElement('p');

	// When a derived policy keeps more
	$derived = $base->keepElement('b');

	// Then the base policy still removes what only the derived one keeps
	expect((new MarkupFilter($base))->clean('<p><b>x</b></p>'))->toBe('<p></p>')
		->and((new MarkupFilter($derived))->clean('<p><b>x</b></p>'))->toBe('<p><b>x</b></p>');
});
