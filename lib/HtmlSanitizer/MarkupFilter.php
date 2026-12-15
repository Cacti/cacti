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

namespace Cacti\HtmlSanitizer;

use Closure;
use DOMDocument;
use DOMElement;
use DOMNode;
use DOMText;

/**
 * Cacti's allow-list HTML filter: parses untrusted markup with libxml and
 * writes new markup from what the policy keeps.
 *
 * Guarantees that hold under every policy:
 * - Text is always entity-encoded and attribute values are always encoded and
 *   double-quoted (HtmlEncoder), so '<', '>', '&', quotes and '`' never appear
 *   raw. A browser therefore cannot find a tag, end tag, comment or character
 *   reference inside text or a value that the filter did not write itself.
 *   This also covers elements whose content the WHATWG parser does not read
 *   as markup: raw text elements (xmp, iframe, noembed, noframes, and
 *   noscript with scripting on) and escapable raw text elements (textarea,
 *   title). Their content never holds a literal end tag, so it cannot leave
 *   the element.
 * - Comments, CDATA sections, processing instructions and doctypes are never
 *   emitted; script, plaintext, style, svg and math are always removed.
 * - Event handler attributes (on*) and srcdoc are never emitted, even when a
 *   policy keeps them by name; srcdoc is a whole document in this origin.
 * - Attribute and element names must match /^[a-z][a-z0-9_:-]*$/.
 * - Every URL-valued attribute is checked against the policy's navigation or
 *   resource UrlRule; a URL that fails is dropped, never repaired.
 * - In the Body and Head contexts the result is a fixed point:
 *   clean(clean($x)) === clean($x). The Text context encodes its input as
 *   text every time, so cleaning its output again encodes it again
 *   ('a&b', 'a&amp;b', 'a&amp;amp;b'); text output is meant to be inserted,
 *   not cleaned twice.
 */
final readonly class MarkupFilter {
	/**
	 * Maximum element nesting depth; deeper elements are removed with their
	 * content. libxml stops building the tree at 256 levels and loses the rest
	 * of the input, so 128 keeps the walk well inside the parser's limit and
	 * the PHP stack, and far above any formatting a message needs.
	 */
	private const int MAX_DEPTH = 128;

	/**
	 * Upper bound on parse-and-rebuild passes while waiting for a fixed point,
	 * so a tree libxml kept restructuring could not loop forever. Pass 1 parses
	 * the input; later passes re-parse markup this class wrote, which libxml
	 * repairs again only where an unwrapped element leaves content that its
	 * HTML rules move (a cell outside a table, a block inside p). Over the
	 * corpus, the property inputs and about 150,000 generated inputs under
	 * seven policies, no input needed more than three passes, the third only
	 * confirming the second, so 4 leaves one spare pass.
	 */
	private const int MAX_PASSES = 4;

	/** A full UTF-8 document, so libxml does not guess Latin-1. */
	private const string DOCUMENT_START = '<!DOCTYPE html><html><head><meta http-equiv="Content-Type" content="text/html; charset=utf-8">';

	/**
	 * A decimal or hexadecimal numeric character reference. libxml drops a
	 * reference to a character XML cannot hold (NUL, most C0 controls,
	 * surrogates, U+FFFE/U+FFFF, beyond U+10FFFF) and cuts an attribute value
	 * short at it, so such references become U+FFFD before parsing.
	 */
	private const string CHARACTER_REFERENCE = '/&#(?:[xX]([0-9a-fA-F]+)|([0-9]+));?/';

	/**
	 * A '<' that cannot start a tag, end tag, comment, doctype or processing
	 * instruction. The WHATWG parser reads it as text, but some libxml 2.9
	 * builds drop it and everything after it up to the next '<', and libxml
	 * before 2.14 reads '<_x' or '<:x' as an element; such a '<' becomes
	 * '&lt;' before parsing (see escapeBareLessThan()). The reference is
	 * always text, so the '<' itself never becomes markup. Markup after it
	 * that libxml used to drop is then parsed as a browser parses it, and the
	 * policy filters it like any other markup.
	 */
	private const string BARE_LESS_THAN = '/<(?![A-Za-z\/!?])/';

	/**
	 * libxml 2.14 tokenizes HTML as the WHATWG parser does: it keeps such a
	 * '<' as text by itself and does not decode references in raw text
	 * elements (xmp, iframe, noembed, noframes), where '&lt;' would be shown
	 * literally. The rewrite is applied only before this version.
	 */
	private const int LIBXML_HTML5_TOKENIZER = 21400;

	/** Attribute and element names the filter is prepared to emit. */
	private const string NAME_PATTERN = '/^[a-z][a-z0-9_:-]*$/';

	/**
	 * Attributes whose URL a reader follows or a form submits to, on any
	 * element (WHATWG HTML):
	 * - action and formaction are form submission targets;
	 * - cite on blockquote, q, del and ins names the quoted or changed source;
	 *   "User agents may allow users to follow such citation links", and the
	 *   standard has nothing fetch it, so it is a navigation, not a resource;
	 * - longdesc (obsolete on img and iframe) links to a description; the
	 *   standard's replacement for it is an a element.
	 */
	private const array NAVIGATION_ATTRIBUTES = ['action', 'cite', 'formaction', 'longdesc'];

	/** Elements whose href is a hyperlink (WHATWG "links"); on any other element href is fetched. */
	private const array HYPERLINK_ELEMENTS = ['a', 'area'];

	/**
	 * URL attributes that are not a link the reader follows: URLs the browser
	 * fetches by itself (src, poster, data on object, href on link,
	 * xlink:href in SVG, and the obsolete fetching attributes of WHATWG
	 * section 16: background, lowsrc, archive, classid, codebase, manifest),
	 * ping (requests the browser sends to other URLs when a link is
	 * followed) and href on base (it changes how every relative URL in the
	 * document resolves). They get the stricter of the two rules.
	 */
	private const array RESOURCE_ATTRIBUTES = ['archive', 'background', 'classid', 'codebase', 'data', 'href', 'lowsrc', 'manifest', 'ping', 'poster', 'src', 'xlink:href'];

	/** Attributes holding a srcset candidate list; every candidate is a resource URL. */
	private const array SRCSET_ATTRIBUTES = ['imagesrcset', 'srcset'];

	private UrlValidator $navigationUrls;

	private UrlValidator $resourceUrls;

	/**
	 * @param SanitizerPolicy $policy What to keep.
	 */
	public function __construct(private SanitizerPolicy $policy) {
		$this->navigationUrls = new UrlValidator($policy->navigationUrls, $policy->upgradeInsecure);
		$this->resourceUrls   = new UrlValidator($policy->resourceUrls, $policy->upgradeInsecure);
	}

	/**
	 * Cleans untrusted markup for the given context.
	 *
	 * Steps, in this order:
	 * 1. Cut the input at the policy's byte limit, on a UTF-8 character
	 *    boundary. This comes first so that every later step, including the
	 *    encoding check, works on bounded input (step 4 can at most quadruple
	 *    it, replacing a 1 byte '<' with the 4 byte '&lt;').
	 * 2. Return '' for input that is not valid UTF-8, in every context. Cacti
	 *    stores text as UTF-8, so invalid bytes mean the value is not what was
	 *    written; guessing what was meant could change what the browser parses.
	 * 3. Text context: encode the whole input as text; nothing is parsed.
	 * 4. Body and head: replace NUL and numeric references libxml cannot hold
	 *    with U+FFFD (the WHATWG parser does the same for NUL, surrogates and
	 *    code points beyond U+10FFFF), so libxml does not cut a value short at
	 *    them; then parse and rebuild until the output is a fixed point. Before
	 *    libxml 2.14, each '<' that cannot open markup is written as '&lt;'
	 *    first, per prefix in step 5, so libxml keeps it as text (see
	 *    BARE_LESS_THAN).
	 * 5. Output longer than the limit (encoding lengthens it) is replaced by the
	 *    output of a shorter input prefix that fits (see fittingPrefix() for
	 *    its cost; fragments within the setting forms' caps of 512 and 1024
	 *    characters never reach it and clean in about 1 ms). In the Body and Head
	 *    contexts cleaning that result again therefore never cuts it, so it
	 *    stays a fixed point; in the Text context the output is bounded by the
	 *    limit, but encoding it again lengthens it.
	 *
	 * @param string           $html    Untrusted UTF-8 markup.
	 * @param SanitizerContext $context Where the result will be inserted.
	 */
	public function clean(string $html, SanitizerContext $context = SanitizerContext::Body): string {
		$limit = $this->policy->inputBytes;
		$html  = mb_strcut($html, 0, $limit, 'UTF-8');

		if (!mb_check_encoding($html, 'UTF-8')) {
			return '';
		}

		if ($context !== SanitizerContext::Text) {
			// preg_replace_callback() returns null only on a PCRE failure, impossible
			// for this constant non-UTF-8-mode pattern; the coalesce satisfies the type.
			$html = preg_replace_callback(self::CHARACTER_REFERENCE, self::characterReference(...), str_replace("\0", "\u{FFFD}", $html)) ?? ''; // @pest-mutate-ignore: EmptyStringToNotEmpty
		}

		$output = $this->render($html, $context);

		return strlen($output) > $limit ? self::fittingPrefix($html, $limit, fn (string $prefix): string => $this->render($prefix, $context)) : $output;
	}

	/**
	 * Returns the output of an input prefix that fits the limit, found by a
	 * binary search over the prefix length in at most ceil(log2(strlen($html)))
	 * calls to $render; for markup each call is one settle(), which parses
	 * up to MAX_PASSES times (usually twice).
	 *
	 * The output grows with the prefix except where a prefix ends inside
	 * markup that a longer prefix completes and removes (an unclosed comment
	 * or script), so the search finds the longest fitting prefix for text and
	 * a fitting, not always the longest, prefix otherwise. The empty prefix
	 * always fits (its output is ''), so the search starts from length 0 with
	 * '' as the fallback output.
	 *
	 * Measured worst cases, output of repeated short elements that overflows
	 * the limit: about 0.07 s at 16 KB and 0.3 s at 64 KB without Xdebug,
	 * 0.45 s and 1.2 s with Xdebug loaded.
	 *
	 * @param Closure(string): string $render Produces the output of one prefix.
	 */
	private static function fittingPrefix(string $html, int $limit, Closure $render): string {
		$fits    = 0;
		$tooLong = strlen($html);
		$output  = '';

		while ($tooLong - $fits > 1) {
			$middle    = intdiv($fits + $tooLong, 2);
			$candidate = $render(mb_strcut($html, 0, $middle, 'UTF-8'));

			if (strlen($candidate) > $limit) {
				$tooLong = $middle;
			} else {
				$fits   = $middle;
				$output = $candidate;
			}
		}

		return $output;
	}

	/**
	 * Produces the output for one (already normalised) input.
	 */
	private function render(string $html, SanitizerContext $context): string {
		return $context === SanitizerContext::Text ? HtmlEncoder::encode($html) : $this->settle(self::escapeBareLessThan($html), $context);
	}

	/**
	 * Writes each '<' that cannot open markup as '&lt;' on libxml before 2.14
	 * (see BARE_LESS_THAN). It runs on each prefix that fittingPrefix() tries,
	 * so a prefix never ends inside an inserted '&lt;'.
	 *
	 * @param string $html          Normalised markup.
	 * @param int    $libxmlVersion Version of the tokenizer that will read the markup.
	 */
	private static function escapeBareLessThan(string $html, int $libxmlVersion = LIBXML_VERSION): string {
		if ($libxmlVersion >= self::LIBXML_HTML5_TOKENIZER) {
			return $html;
		}

		// preg_replace() returns null only on a PCRE failure, impossible for this
		// constant non-UTF-8-mode pattern; the coalesce satisfies the type.
		return preg_replace(self::BARE_LESS_THAN, '&lt;', $html) ?? ''; // @pest-mutate-ignore: EmptyStringToNotEmpty
	}

	/**
	 * Keeps a numeric character reference to a character XML can hold and
	 * replaces anything else with U+FFFD. Oversized numbers stay out of range:
	 * intval() and the int cast saturate at PHP_INT_MAX.
	 *
	 * @param array<int, string> $match Group 1: hex digits ('' for decimal); group 2: decimal digits.
	 */
	private static function characterReference(array $match): string {
		$value = $match[1] !== '' ? intval($match[1], 16) : (int) $match[2];
		// The ignored mutants on the 0xFFFD bound (< 0xFFFD, <= 0xFFFC) only make
		// a reference to U+FFFD itself invalid, and its replacement is U+FFFD.
		$valid = in_array($value, [0x9, 0xA, 0xD], true)
			|| ($value >= 0x20 && $value <= 0xD7FF)
			|| ($value >= 0xE000
				&& $value <= 0xFFFD) // @pest-mutate-ignore: SmallerOrEqualToSmaller,DecrementInteger
			|| ($value >= 0x10000 && $value <= 0x10FFFF);

		return $valid ? $match[0] : "\u{FFFD}";
	}

	/**
	 * Parses and rebuilds until the output no longer changes.
	 */
	private function settle(string $html, SanitizerContext $context): string {
		// The mutants ignored on these lines only move the pass cap (3, 5 or no
		// cap) or add passes after the fixed point, which return the same output
		// because pass() is deterministic; no known input reaches the cap (see
		// MAX_PASSES), so none of them changes a result.
		$passes = 0; // @pest-mutate-ignore: IncrementInteger,DecrementInteger
		$output = $html;

		do {
			$previous = $output;
			$output   = $this->pass($previous, $context);
		} while ($output !== $previous && ++$passes < self::MAX_PASSES); // @pest-mutate-ignore: PreIncrementToPreDecrement,SmallerToSmallerOrEqual,BooleanAndToBooleanOr

		// Whitespace-only input or output becomes '', which keeps the result stable.
		return trim($output) === '' ? '' : $output;
	}

	/**
	 * Parses markup once and rebuilds it from the policy.
	 */
	private function pass(string $html, SanitizerContext $context): string {
		$document = new DOMDocument();

		// With LIBXML_NOERROR and LIBXML_NOWARNING libxml raises no PHP warnings, but
		// it still records errors in the internal buffer when that is enabled. The
		// buffer is enabled, cleared and restored so nothing leaks to the caller.
		// Ignored mutants: with the buffer off nothing is recorded either, and
		// without the flags libxml's messages go to the buffer that is cleared;
		// the HTML parser loads no external entities, so NONET changes nothing.
		$previous = libxml_use_internal_errors(true); // @pest-mutate-ignore: TrueToFalse

		try {
			// The parser closes head, body and html at the end of input by itself.
			$document->loadHTML(
				self::DOCUMENT_START . ($context === SanitizerContext::Head ? $html : '</head><body>' . $html),
				LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING // @pest-mutate-ignore: BitwiseOrToBitwiseAnd
			);
		} finally {
			libxml_clear_errors();
			libxml_use_internal_errors($previous);
		}

		if ($context === SanitizerContext::Body) {
			/** @var DOMElement $body */
			$body = $document->getElementsByTagName('body')->item(0);

			return $this->renderChildren($body, 0);
		}

		/** @var DOMElement $head */
		$head = $document->getElementsByTagName('head')->item(0);
		$out  = '';

		// The first child is the charset meta added above; libxml keeps unknown and
		// legacy elements (object, custom elements) in head, so filter by name.
		// A text node's name is '#text', so the name test alone excludes it and
		// the ignored InstanceOfToTrue mutant returns the same output.
		foreach ($head->childNodes as $index => $child) {
			if ($index > 0 && $child instanceof DOMElement && in_array($child->nodeName, HtmlElementRegistry::HEAD_ELEMENTS, true)) { // @pest-mutate-ignore: InstanceOfToTrue
				$out .= $this->renderElement($child, 0);
			}
		}

		return $out;
	}

	/**
	 * Renders the children of a node; only element and text nodes produce output.
	 * libxml's CDATA sections are text nodes (DOMCdataSection extends DOMText).
	 */
	private function renderChildren(DOMNode $parent, int $depth): string {
		$out = '';

		foreach ($parent->childNodes as $child) {
			if ($child instanceof DOMElement) {
				$out .= $this->renderElement($child, $depth);
			} elseif ($child instanceof DOMText) {
				$out .= HtmlEncoder::encode($child->data);
			}
		}

		return $out;
	}

	/**
	 * Renders one element according to its rule. libxml reports HTML element
	 * and attribute names in lower case.
	 *
	 * libxml's HTML 4 parser does not know the void elements embed, source,
	 * track and wbr, so it puts the content that follows them inside them,
	 * where a browser has them as siblings. A void element's children are
	 * therefore always rendered after it, also when the element itself is
	 * removed; for the void elements libxml knows there are none.
	 */
	private function renderElement(DOMElement $element, int $depth): string {
		if ($depth >= self::MAX_DEPTH) {
			return '';
		}

		$name = $element->nodeName;
		$void = in_array($name, HtmlElementRegistry::VOID_ELEMENTS, true);
		$rule = in_array($name, HtmlElementRegistry::ALWAYS_REMOVED, true) ? ElementRule::Remove : $this->policy->ruleFor($name);

		if ($rule === ElementRule::Keep && preg_match(self::NAME_PATTERN, $name) !== 1) {
			$rule = ElementRule::Unwrap;
		}

		if ($rule === ElementRule::Keep) {
			return '<' . $name . $this->renderAttributes($element, $name) . '>'
				. $this->renderChildren($element, $depth + 1) . ($void ? '' : '</' . $name . '>');
		}

		return $rule === ElementRule::Unwrap || $void ? $this->renderChildren($element, $depth + 1) : '';
	}

	/**
	 * Renders the kept attributes of a kept element followed by the policy's
	 * set attributes. libxml already keeps only the first of duplicate attributes.
	 */
	private function renderAttributes(DOMElement $element, string $name): string {
		$kept   = $this->policy->attributes[$name] ?? [];
		$values = [];

		foreach ($element->attributes as $attribute) {
			if (isset($kept[$attribute->nodeName])) {
				$values[$attribute->nodeName] = $attribute->value;
			}
		}

		foreach ($this->policy->setAttributes[$name] ?? [] as $attribute => $value) {
			$values[$attribute] = $value;
		}

		// Decide from the http-equiv that will be emitted (set or kept), else the input's.
		$refresh = $name === 'meta' && strtolower(trim($values['http-equiv'] ?? $element->getAttribute('http-equiv'))) === 'refresh';
		$out     = '';

		foreach ($values as $attribute => $value) {
			if (preg_match(self::NAME_PATTERN, $attribute) !== 1 || str_starts_with($attribute, 'on') || $attribute === 'srcdoc') {
				continue;
			}

			$value = $this->filterValue($name, $attribute, $value, $refresh);

			if ($value !== null) {
				$out .= ' ' . $attribute . '="' . HtmlEncoder::encode($value) . '"';
			}
		}

		return $out;
	}

	/**
	 * Applies the URL and special attribute rules; null drops the attribute.
	 */
	private function filterValue(string $element, string $attribute, string $value, bool $refresh): ?string {
		$isHyperlink = in_array($element, self::HYPERLINK_ELEMENTS, true);

		if (in_array($attribute, self::NAVIGATION_ATTRIBUTES, true) || ($attribute === 'href' && $isHyperlink)) {
			return $this->navigationUrls->validate($value);
		}

		if (in_array($attribute, self::RESOURCE_ATTRIBUTES, true)) {
			return $this->resourceUrls->validate($value);
		}

		if (in_array($attribute, self::SRCSET_ATTRIBUTES, true)) {
			return $this->filterSrcset($value);
		}

		if ($attribute === 'target' && $isHyperlink) {
			return $this->filterTarget($value);
		}

		if ($attribute === 'rel') {
			return $this->filterRel($value);
		}

		if ($attribute === 'content' && $refresh) {
			return $this->filterRefresh($value);
		}

		return $value;
	}

	/**
	 * Validates each srcset candidate with the resource rule, dropping bad ones.
	 * Candidates follow the WHATWG srcset parsing outline: a URL runs to the next
	 * whitespace (trailing commas end the candidate), descriptors to the next comma.
	 */
	private function filterSrcset(string $value): ?string {
		$candidates = [];
		$offset     = 0;

		while (preg_match('/\G[\s,]*(\S+)/', $value, $match, 0, $offset) === 1) {
			$offset += strlen($match[0]);
			$url        = rtrim($match[1], ',');
			$descriptor = '';

			if ($url === $match[1]) {
				$length     = strcspn($value, ',', $offset);
				$descriptor = trim(substr($value, $offset, $length));
				$offset += $length;
			}

			$url = $this->resourceUrls->validate($url);

			if ($url !== null && preg_match('/^(?:[0-9]+w|[0-9]*\.?[0-9]+x)?$/', $descriptor) === 1) {
				$candidates[] = trim($url . ' ' . $descriptor);
			}
		}

		return $candidates === [] ? null : implode(', ', $candidates);
	}

	/**
	 * Keeps a browsing context keyword or a valid navigable name: not starting
	 * with '_', no control characters and no '<' (dangling markup).
	 */
	private function filterTarget(string $value): ?string {
		return preg_match('/^(?:_(?:blank|self|parent|top)|[^_\x00-\x1F\x7F<][^\x00-\x1F\x7F<]*)$/i', $value) === 1 ? $value : null;
	}

	/**
	 * Removes the opener link type, which would give the opened page a handle
	 * on this window.
	 */
	private function filterRel(string $value): ?string {
		preg_match_all('/[^\t\n\f\r ]+/', $value, $tokens);
		$kept = array_filter($tokens[0], static fn (string $token): bool => strtolower($token) !== 'opener');

		return $kept === [] ? null : implode(' ', $kept);
	}

	/**
	 * Validates the URL of a meta refresh with the navigation rule; rebuilds the
	 * value as "delay;url=URL", or keeps a bare delay.
	 */
	private function filterRefresh(string $value): ?string {
		if (preg_match('/^\s*([0-9]+)\s*(?:[;,]\s*(?:url\s*=\s*)?(["\']?)(.*?)\2\s*)?$/i', $value, $match) !== 1) {
			return null;
		}

		$url = $match[3] ?? '';

		if ($url === '') {
			return $match[1];
		}

		// An unmatched quote: a browser strips it and reads the rest as the URL.
		if (str_starts_with($url, '"') || str_starts_with($url, "'")) {
			return null;
		}

		$url = $this->navigationUrls->validate($url);

		return $url === null ? null : $match[1] . ';url=' . $url;
	}
}
