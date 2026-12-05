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
use Cacti\HtmlSanitizer\HtmlElementRegistry;
use Cacti\HtmlSanitizer\InvalidRuleException;
use Cacti\HtmlSanitizer\MarkupFilterException;
use Cacti\HtmlSanitizer\SanitizerPolicy;
use Cacti\HtmlSanitizer\UrlRule;

covers(SanitizerPolicy::class, InvalidRuleException::class);
mutates(SanitizerPolicy::class, InvalidRuleException::class);

it('starts with a policy that keeps nothing', function (): void {
	$policy = new SanitizerPolicy();

	expect($policy->elementRules)->toBe([])
		->and($policy->attributes)->toBe([])
		->and($policy->setAttributes)->toBe([])
		->and($policy->navigationUrls)->toEqual(new UrlRule(['http', 'https', 'mailto']))
		->and($policy->resourceUrls)->toEqual(new UrlRule(['http', 'https']))
		->and($policy->upgradeInsecure)->toBeFalse()
		->and($policy->inputBytes)->toBe(SanitizerPolicy::DEFAULT_INPUT_BYTES)
		->and($policy->unlistedElements)->toBe(ElementRule::Remove)
		->and($policy->ruleFor('p'))->toBe(ElementRule::Remove);
});

it('returns a new instance from every modifier and leaves the original untouched', function (): void {
	$original = new SanitizerPolicy();
	$changed  = $original->keepElement('p');

	expect($changed)->not->toBe($original)
		->and($original->elementRules)->toBe([])
		->and($changed->elementRules)->toBe(['p' => ElementRule::Keep]);
});

it('keeps an element with normalised attribute names', function (): void {
	$policy = (new SanitizerPolicy())->keepElement('IMG', 'SRC', 'Alt');

	expect($policy->ruleFor('img'))->toBe(ElementRule::Keep)
		->and($policy->attributes)->toBe(['img' => ['src' => true, 'alt' => true]]);
});

it('keeps an element without attributes', function (): void {
	expect((new SanitizerPolicy())->keepElement('p')->attributes)->toBe(['p' => []]);
});

it('adds attributes to an element that is already kept', function (): void {
	$policy = (new SanitizerPolicy())->keepElement('a', 'href')->keepElement('a', 'title');

	expect($policy->attributes)->toBe(['a' => ['href' => true, 'title' => true]]);
});

it('lets the last of keep, unwrap and remove win for an element', function (): void {
	$policy = new SanitizerPolicy();

	expect($policy->keepElement('b')->unwrapElement('B')->ruleFor('b'))->toBe(ElementRule::Unwrap)
		->and($policy->unwrapElement('b')->removeElement('B')->ruleFor('b'))->toBe(ElementRule::Remove)
		->and($policy->removeElement('b')->keepElement('B')->ruleFor('b'))->toBe(ElementRule::Keep)
		->and($policy->keepElement('i')->unwrapElement('b')->elementRules)->toBe(['i' => ElementRule::Keep, 'b' => ElementRule::Unwrap]);
});

it('uses the unlisted rule for elements without their own rule', function (): void {
	$policy = (new SanitizerPolicy())->forUnlistedElements(ElementRule::Unwrap)->removeElement('x');

	expect($policy->unlistedElements)->toBe(ElementRule::Unwrap)
		->and($policy->ruleFor('unknown'))->toBe(ElementRule::Unwrap)
		->and($policy->ruleFor('x'))->toBe(ElementRule::Remove);
});

it('keeps an attribute on the named elements', function (): void {
	$policy = (new SanitizerPolicy())->keepElement('p', 'lang')->keepAttribute('TITLE', 'P', 'div');

	expect($policy->attributes)->toBe(['p' => ['lang' => true, 'title' => true], 'div' => ['title' => true]])
		->and((new SanitizerPolicy())->keepAttribute('dir', 'span')->attributes)->toBe(['span' => ['dir' => true]]);
});

it('keeps an attribute on every element kept so far when no element is named', function (): void {
	$policy = (new SanitizerPolicy())
		->keepElement('p')
		->keepElement('i')
		->unwrapElement('b')
		->removeElement('s')
		->keepAttribute('title');

	expect($policy->attributes)->toBe(['p' => ['title' => true], 'i' => ['title' => true]]);
});

it('removes an attribute from the named elements', function (): void {
	$policy = (new SanitizerPolicy())
		->keepElement('p', 'title', 'lang')
		->keepElement('i', 'title')
		->removeAttribute('Title', 'P');

	expect($policy->attributes)->toBe(['p' => ['lang' => true], 'i' => ['title' => true]])
		->and($policy->removeAttribute('lang', 'p')->attributes)->toBe(['p' => [], 'i' => ['title' => true]]);
});

it('removes an attribute from every element when no element is named', function (): void {
	$policy = (new SanitizerPolicy())
		->keepElement('p', 'title', 'lang')
		->keepElement('i', 'title')
		->removeAttribute('title');

	expect($policy->attributes)->toBe(['p' => ['lang' => true], 'i' => []]);
});

it('sets an attribute value on an element', function (): void {
	$policy = (new SanitizerPolicy())
		->setAttribute('A', 'REL', 'noopener noreferrer')
		->setAttribute('a', 'target', '_blank')
		->setAttribute('img', 'loading', 'lazy');

	expect($policy->setAttributes)->toBe([
		'a'   => ['rel' => 'noopener noreferrer', 'target' => '_blank'],
		'img' => ['loading' => 'lazy'],
	]);
});

it('replaces the navigation and resource URL rules', function (): void {
	$navigation = new UrlRule(['https'], ['example.com'], true);
	$resource   = new UrlRule(['data']);
	$policy     = (new SanitizerPolicy())->withNavigationUrls($navigation)->withResourceUrls($resource);

	expect($policy->navigationUrls)->toBe($navigation)
		->and($policy->resourceUrls)->toBe($resource);
});

it('switches the http to https upgrade on and off', function (): void {
	$policy = (new SanitizerPolicy())->upgradeInsecureUrls();

	expect($policy->upgradeInsecure)->toBeTrue()
		->and($policy->upgradeInsecureUrls(false)->upgradeInsecure)->toBeFalse();
});

it('accepts zero and positive byte limits', function (): void {
	expect((new SanitizerPolicy())->limitInputBytes(0)->inputBytes)->toBe(0)
		->and((new SanitizerPolicy())->limitInputBytes(5)->inputBytes)->toBe(5);
});

it('refuses a negative byte limit', function (): void {
	expect(fn () => (new SanitizerPolicy())->limitInputBytes(-1))
		->toThrow(InvalidRuleException::class, 'An input limit cannot be negative; -1 bytes was requested.');
});

it('refuses a negative byte limit when constructed directly', function (): void {
	expect(fn () => new SanitizerPolicy(inputBytes: -5))->toThrow(InvalidRuleException::class, '-5 bytes');
});

it('refuses malformed element and attribute names', function (Closure $modify, string $name): void {
	expect(fn () => $modify(new SanitizerPolicy()))
		->toThrow(InvalidRuleException::class, '"' . $name . '" cannot be used as an element or attribute name: start with a letter and use only letters, digits, "-", "_" and ":".');
})->with([
	'element with a space'      => [fn (SanitizerPolicy $p) => $p->keepElement('a b'), 'a b'],
	'element starting with dot' => [fn (SanitizerPolicy $p) => $p->unwrapElement('.x'), '.x'],
	'empty element'             => [fn (SanitizerPolicy $p) => $p->removeElement(''), ''],
	'attribute with a quote'    => [fn (SanitizerPolicy $p) => $p->keepElement('p', 'x"y'), 'x"y'],
	'kept attribute'            => [fn (SanitizerPolicy $p) => $p->keepAttribute('*', 'p'), '*'],
	'kept attribute target'     => [fn (SanitizerPolicy $p) => $p->keepAttribute('title', 'p q'), 'p q'],
	'removed attribute'         => [fn (SanitizerPolicy $p) => $p->removeAttribute('a=b', 'p'), 'a=b'],
	'removed attribute target'  => [fn (SanitizerPolicy $p) => $p->removeAttribute('title', '-p'), '-p'],
	'set element'               => [fn (SanitizerPolicy $p) => $p->setAttribute('1a', 'rel', 'x'), '1a'],
	'set attribute'             => [fn (SanitizerPolicy $p) => $p->setAttribute('a', 'r el', 'x'), 'r el'],
]);

it('accepts names with digits, hyphens, colons and underscores', function (): void {
	$policy = (new SanitizerPolicy())->keepElement('x-h1', 'xlink:href', 'aria-label', 'x_y');

	expect($policy->attributes)->toBe(['x-h1' => ['xlink:href' => true, 'aria-label' => true, 'x_y' => true]]);
});

it('marks rule exceptions with the library exception interface', function (): void {
	$exception = new InvalidRuleException('x');

	expect($exception)->toBeInstanceOf(MarkupFilterException::class)
		->and($exception)->toBeInstanceOf(InvalidArgumentException::class);
});

it('builds the safe defaults from the safe registry set and unwraps the document wrappers', function (): void {
	$policy = SanitizerPolicy::safeDefaults();

	foreach (HtmlElementRegistry::SAFE_ELEMENTS as $element => $attributes) {
		expect($policy->ruleFor($element))->toBe(ElementRule::Keep)
			->and(array_keys($policy->attributes[$element]))->toBe([...HtmlElementRegistry::SAFE_GLOBAL_ATTRIBUTES, ...$attributes]);
	}

	expect($policy->ruleFor('html'))->toBe(ElementRule::Unwrap)
		->and($policy->ruleFor('body'))->toBe(ElementRule::Unwrap)
		->and($policy->ruleFor('script'))->toBe(ElementRule::Remove)
		->and($policy->ruleFor('form'))->toBe(ElementRule::Remove)
		->and(count($policy->elementRules))->toBe(count(HtmlElementRegistry::SAFE_ELEMENTS) + 2)
		->and($policy->navigationUrls)->toEqual(new UrlRule(['http', 'https', 'mailto']))
		->and($policy->inputBytes)->toBe(SanitizerPolicy::DEFAULT_INPUT_BYTES);
});

it('builds the trusted markup policy with every registry attribute', function (): void {
	$policy = SanitizerPolicy::trustedMarkup();

	foreach (HtmlElementRegistry::ELEMENTS as $element => $attributes) {
		if (in_array($element, ['html', 'body'], true)) {
			expect($policy->ruleFor($element))->toBe(ElementRule::Unwrap);
		} elseif (in_array($element, HtmlElementRegistry::TRUSTED_EXCLUDED, true)) {
			expect($policy->ruleFor($element))->toBe(ElementRule::Remove);
		} else {
			expect($policy->ruleFor($element))->toBe(ElementRule::Keep)
				->and(array_keys($policy->attributes[$element]))->toBe(HtmlElementRegistry::attributesFor($element));
		}
	}

	expect($policy->attributes)->not->toHaveKey('script');
});
