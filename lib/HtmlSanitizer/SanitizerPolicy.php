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

/**
 * Immutable description of what MarkupFilter keeps.
 *
 * `new SanitizerPolicy()` keeps nothing: every element is removed with its
 * content and only top-level text survives. Start from safeDefaults() for
 * administrator-written fragments, or from trustedMarkup() for markup Cacti
 * itself produces. Every modifier returns a new instance; element, attribute,
 * scheme and host names are stored in ASCII lower case.
 *
 * Some rules hold whatever the policy says (see MarkupFilter): event handler
 * attributes and srcdoc are never emitted, script, plaintext, style, svg and
 * math are always removed, and every URL-valued attribute is checked against
 * its UrlRule.
 */
final readonly class SanitizerPolicy {
	/**
	 * Default input limit in bytes.
	 *
	 * Cacti stores the fragments this library serves in settings.value, a
	 * varchar(4096) column, so a stored fragment is at most 4096 characters,
	 * 16384 bytes in utf8mb4 (the setting forms cap them lower still: 512
	 * characters for the login message, 1024 for the e-mail templates).
	 * The same limit bounds the output, which is longer than the input:
	 * encoding makes ASCII text up to six times longer ('"' becomes '&quot;',
	 * so 4096 of them need 24576 bytes), and attributes a policy sets add
	 * their length to every element they are set on (4095 bytes of bare <a>
	 * tags give about 45000 bytes with rel="noopener noreferrer"). 64 KiB
	 * holds those cases, and the URLs and user name substituted into an
	 * e-mail template in normal use, while keeping a parse of the largest
	 * input, and the prefix search for output over the limit, to a few
	 * milliseconds. Output that would still exceed it is cut, never emitted
	 * whole.
	 */
	public const int DEFAULT_INPUT_BYTES = 65536;

	/** Element and attribute names: a letter, then letters, digits, '-', ':' or '_'. */
	private const string NAME_PATTERN = '/^[a-z][a-z0-9_:-]*$/';

	/**
	 * Prefer the static constructors and modifiers, which check and normalise
	 * names; the constructor stores its arguments as given.
	 *
	 * @param array<string, ElementRule>           $elementRules     Rule per element name.
	 * @param array<string, array<string, true>>   $attributes       Kept attribute names per element.
	 * @param array<string, array<string, string>> $setAttributes    Attribute values set on every kept instance of an element.
	 * @param UrlRule                              $navigationUrls   Rule for URLs a reader follows or a form submits to.
	 * @param UrlRule                              $resourceUrls     Rule for URLs the browser fetches to render the page.
	 * @param bool                                 $upgradeInsecure  Whether http: URLs are rewritten to https:.
	 * @param int                                  $inputBytes       Input and output limit in bytes.
	 * @param ElementRule                          $unlistedElements Rule for elements without their own rule.
	 *
	 * @throws InvalidRuleException When $inputBytes is negative.
	 */
	public function __construct(
		public array $elementRules = [],
		public array $attributes = [],
		public array $setAttributes = [],
		public UrlRule $navigationUrls = new UrlRule(['http', 'https', 'mailto']),
		public UrlRule $resourceUrls = new UrlRule(['http', 'https']),
		public bool $upgradeInsecure = false,
		public int $inputBytes = self::DEFAULT_INPUT_BYTES,
		public ElementRule $unlistedElements = ElementRule::Remove,
	) {
		if ($inputBytes < 0) {
			throw new InvalidRuleException(sprintf('An input limit cannot be negative; %d bytes was requested.', $inputBytes));
		}
	}

	/**
	 * A policy for markup written by an administrator: the elements and
	 * attributes of HtmlElementRegistry::SAFE_ELEMENTS with the global
	 * attributes of SAFE_GLOBAL_ATTRIBUTES; html and body are unwrapped.
	 *
	 * html and body are unwrapped, not removed: libxml merges any html or body
	 * tag in the input into the document wrapper MarkupFilter parses with, so
	 * the fragment's whole content sits inside them, and a fragment has no
	 * use for document-level wrappers of its own.
	 */
	public static function safeDefaults(): self {
		$policy = new self();

		foreach (HtmlElementRegistry::SAFE_ELEMENTS as $element => $attributes) {
			$policy = $policy->keepElement($element, ...HtmlElementRegistry::SAFE_GLOBAL_ATTRIBUTES, ...$attributes);
		}

		return $policy->unwrapElement('html')->unwrapElement('body');
	}

	/**
	 * A policy for markup Cacti produces itself: every registry element except
	 * HtmlElementRegistry::TRUSTED_EXCLUDED, each with every registry
	 * attribute it supports; html and body are unwrapped for the reason
	 * given at safeDefaults().
	 *
	 * It keeps style, id, class and forms, so it does not protect against CSS
	 * injection, DOM clobbering or a look-alike login form. Never use it for
	 * markup a user or administrator typed.
	 */
	public static function trustedMarkup(): self {
		$policy = new self();

		foreach (array_keys(HtmlElementRegistry::ELEMENTS) as $element) {
			if (!in_array($element, HtmlElementRegistry::TRUSTED_EXCLUDED, true)) {
				$policy = $policy->keepElement($element, ...HtmlElementRegistry::attributesFor($element));
			}
		}

		return $policy->unwrapElement('html')->unwrapElement('body');
	}

	/**
	 * Keeps an element and adds attributes to the ones it keeps.
	 *
	 * @throws InvalidRuleException On a malformed element or attribute name.
	 */
	public function keepElement(string $element, string ...$attributes): self {
		$element = self::name($element);
		$kept    = $this->attributes[$element] ?? [];

		foreach ($attributes as $attribute) {
			$kept[self::name($attribute)] = true;
		}

		return $this->with(
			elementRules: [...$this->elementRules, $element => ElementRule::Keep],
			attributes: [...$this->attributes, $element => $kept],
		);
	}

	/**
	 * Drops an element's tags but keeps its cleaned content.
	 *
	 * @throws InvalidRuleException On a malformed element name.
	 */
	public function unwrapElement(string $element): self {
		return $this->with(elementRules: [...$this->elementRules, self::name($element) => ElementRule::Unwrap]);
	}

	/**
	 * Removes an element together with its content.
	 *
	 * @throws InvalidRuleException On a malformed element name.
	 */
	public function removeElement(string $element): self {
		return $this->with(elementRules: [...$this->elementRules, self::name($element) => ElementRule::Remove]);
	}

	/**
	 * Sets the rule for every element the policy has no rule for.
	 */
	public function forUnlistedElements(ElementRule $rule): self {
		return $this->with(unlistedElements: $rule);
	}

	/**
	 * Keeps an attribute on the given elements, or, with no element named, on
	 * every element this policy keeps at this point. The attribute is emitted
	 * only where its element is kept.
	 *
	 * @throws InvalidRuleException On a malformed name.
	 */
	public function keepAttribute(string $attribute, string ...$elements): self {
		$attribute = self::name($attribute);
		$targets   = $elements === []
			? array_keys(array_filter($this->elementRules, static fn (ElementRule $rule): bool => $rule === ElementRule::Keep))
			: array_map(self::name(...), $elements);
		$kept = $this->attributes;

		foreach ($targets as $element) {
			$kept[$element][$attribute] = true;
		}

		return $this->with(attributes: $kept);
	}

	/**
	 * Stops keeping an attribute on the given elements, or, with no element
	 * named, on every element.
	 *
	 * @throws InvalidRuleException On a malformed name.
	 */
	public function removeAttribute(string $attribute, string ...$elements): self {
		$attribute = self::name($attribute);
		$targets   = $elements === [] ? array_keys($this->attributes) : array_map(self::name(...), $elements);
		$kept      = $this->attributes;

		foreach ($targets as $element) {
			unset($kept[$element][$attribute]);
		}

		return $this->with(attributes: $kept);
	}

	/**
	 * Gives an attribute a fixed value on every kept instance of an element,
	 * replacing any value in the input. The value is still subject to the
	 * attribute rules (URL rules, rel and target filtering, no event handlers).
	 *
	 * @throws InvalidRuleException On a malformed name.
	 */
	public function setAttribute(string $element, string $attribute, string $value): self {
		$set = $this->setAttributes;

		$set[self::name($element)][self::name($attribute)] = $value;

		return $this->with(setAttributes: $set);
	}

	/**
	 * Sets the rule for URLs a reader follows or a form submits to: href on a
	 * and area, action, formaction, cite, longdesc and the meta refresh URL.
	 */
	public function withNavigationUrls(UrlRule $rule): self {
		return $this->with(navigationUrls: $rule);
	}

	/**
	 * Sets the rule for URLs the browser fetches by itself to render or report:
	 * src, srcset, poster, data, href on other elements, ping and the obsolete
	 * fetching attributes.
	 */
	public function withResourceUrls(UrlRule $rule): self {
		return $this->with(resourceUrls: $rule);
	}

	/**
	 * Rewrites http: URLs to https: (both rules), or stops doing so.
	 */
	public function upgradeInsecureUrls(bool $upgrade = true): self {
		return $this->with(upgradeInsecure: $upgrade);
	}

	/**
	 * Sets the input and output limit in bytes. Longer input is cut on a UTF-8
	 * character boundary before parsing, and output over the limit is replaced
	 * by the output of a shorter input prefix that fits.
	 *
	 * @throws InvalidRuleException When $bytes is negative.
	 */
	public function limitInputBytes(int $bytes): self {
		return $this->with(inputBytes: $bytes);
	}

	/**
	 * Returns the rule for an element: its own rule or the unlisted rule.
	 *
	 * @param string $element Lower-case element name.
	 */
	public function ruleFor(string $element): ElementRule {
		return $this->elementRules[$element] ?? $this->unlistedElements;
	}

	/**
	 * Rebuilds the policy through the constructor with some arguments replaced.
	 *
	 * @param mixed ...$changes Named constructor arguments.
	 */
	private function with(mixed ...$changes): self {
		return new self(...[...get_object_vars($this), ...$changes]);
	}

	/**
	 * Lower-cases and checks an element or attribute name.
	 *
	 * @throws InvalidRuleException
	 */
	private static function name(string $name): string {
		$name = strtolower($name);

		if (preg_match(self::NAME_PATTERN, $name) !== 1) {
			throw new InvalidRuleException(sprintf('"%s" cannot be used as an element or attribute name: start with a letter and use only letters, digits, "-", "_" and ":".', $name));
		}

		return $name;
	}
}
