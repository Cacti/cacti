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

use Cacti\HtmlSanitizer\HtmlElementRegistry;
use Cacti\HtmlSanitizer\MarkupFilter;
use Cacti\HtmlSanitizer\SanitizerPolicy;
use Cacti\HtmlSanitizer\UrlRule;

require_once dirname(__DIR__, 2) . '/Fixtures/HtmlSanitizer/corpus.php';

covers(MarkupFilter::class);
mutates(MarkupFilter::class);

/**
 * Builds a deterministic mix of tags, attributes, entities, quotes and
 * control characters from a fixed mt_rand seed.
 *
 * @return array<string, array{string}>
 */
function html_sanitizer_generated_inputs(int $count): array {
	$tags       = ['b', 'i', 'p', 'div', 'a', 'img', 'script', 'style', 'svg', 'math', 'table', 'td', 'tr', 'form', 'noscript', 'xmp', 'textarea', 'title', 'iframe', 'x-y', 'select', 'option', 'br', 'span', 'ul', 'li', 'plaintext'];
	$attributes = ['href', 'src', 'title', 'onclick', 'onerror', 'style', 'srcset', 'target', 'rel', 'id', 'alt', 'ONLOAD', 'xlink:href'];
	$values     = ['javascript:alert(1)', 'https://e.com/', '"', "'", '`', '<', '>', '&amp;', '&#0;', '&#x6A;avascript:x', "java\tscript:x", 'x y', ' javascript:x', 'JaVaScRiPt:x', "\u{200B}javascript:x", 'https://e.com/a.png 1x, javascript:x 2x', '_blank', 'opener'];
	$texts      = ['<', '>', '&', '&lt;', '<!--', '-->', '<![CDATA[', ']]>', '</', 'text', "\x01", "\u{200B}", '&#0;', ' ', "\n", '&nbsp;', '"', "'", '`', '</script>', '<?x', '<!x>'];
	$quotes     = ['"', "'", ''];

	mt_srand(20261204);

	$inputs = [];

	for ($i = 0; $i < $count; $i++) {
		$html = '';

		for ($t = mt_rand(1, 12); $t > 0; $t--) {
			$kind = mt_rand(0, 2);

			if ($kind === 0) {
				$html .= '<' . $tags[mt_rand(0, count($tags) - 1)];

				for ($a = mt_rand(0, 3); $a > 0; $a--) {
					$quote = $quotes[mt_rand(0, 2)];
					$html .= ' ' . $attributes[mt_rand(0, count($attributes) - 1)] . '=' . $quote . $values[mt_rand(0, count($values) - 1)] . $quote;
				}

				$html .= '>';
			} elseif ($kind === 1) {
				$html .= '</' . $tags[mt_rand(0, count($tags) - 1)] . '>';
			} else {
				$html .= $texts[mt_rand(0, count($texts) - 1)];
			}
		}

		$inputs['generated #' . $i] = [$html];
	}

	return $inputs;
}

/**
 * @return array<string, array{string}>
 */
function html_sanitizer_property_inputs(): array {
	$inputs = [];

	foreach (html_sanitizer_corpus() as $name => [$input]) {
		$inputs['corpus: ' . $name] = [$input];
	}

	// The broad policy keeps meta, so its refresh URL is checked like href.
	$inputs['meta refresh to a script URL'] = ['<meta http-equiv="refresh" content="0; url=JaVa&#x09;script:alert(1)"><meta http-equiv="refresh" content="0; url=https://example.com/">'];

	return $inputs + html_sanitizer_generated_inputs(200);
}

/**
 * A policy far looser than any Cacti uses: every registry element with every
 * registry attribute, relative URLs allowed, so the properties are checked
 * where the policy itself filters least.
 */
function html_sanitizer_broad_policy(): SanitizerPolicy {
	$policy = (new SanitizerPolicy())
		->withNavigationUrls(new UrlRule(['http', 'https', 'mailto'], relative: true))
		->withResourceUrls(new UrlRule(['http', 'https'], relative: true));

	foreach (array_keys(HtmlElementRegistry::ELEMENTS) as $element) {
		$policy = $policy->keepElement($element, ...HtmlElementRegistry::attributesFor($element));
	}

	return $policy->unwrapElement('html')->unwrapElement('body');
}

it('has at least two hundred property inputs', function (): void {
	expect(count(html_sanitizer_property_inputs()))->toBeGreaterThanOrEqual(200);
});

it('is idempotent and never emits script, event handlers or script URLs', function (string $input): void {
	foreach ([html_sanitizer_corpus_policy(), html_sanitizer_broad_policy()] as $policy) {
		$sanitizer = new MarkupFilter($policy);
		$once      = $sanitizer->clean($input);

		expect($sanitizer->clean($once))->toBe($once)
			->and(stripos($once, '<script'))->toBeFalse();

		// Text and attribute values are always encoded, so every '<' followed
		// by a letter starts a real tag and values cannot contain '"' or '>'.
		preg_match_all('/<[a-z][^>]*>/', $once, $tags);

		foreach ($tags[0] as $tag) {
			preg_match_all('/\s([a-z][a-z0-9_:-]*)="([^"]*)"/', $tag, $attributes, PREG_SET_ORDER);

			foreach ($attributes as [, $name, $value]) {
				expect(str_starts_with($name, 'on'))->toBeFalse();

				// Only URL-valued attributes are navigated; the broad policy
				// deliberately keeps text attributes such as id or style verbatim.
				if (in_array($name, ['href', 'src', 'srcset', 'imagesrcset', 'xlink:href', 'action', 'formaction', 'cite', 'poster', 'data', 'content'], true)) {
					$decoded = strtolower(preg_replace('/[\s\x00-\x1F\x7F]+/u', '', html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8')) ?? '');

					expect($decoded)->not->toContain('javascript:');
				}
			}
		}
	}
})->with(html_sanitizer_property_inputs());
