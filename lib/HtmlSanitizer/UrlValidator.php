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

use Normalizer;

/**
 * Applies a UrlRule to one attribute value.
 *
 * The WHATWG URL parser strips leading and trailing C0 controls and spaces,
 * removes ASCII tab, LF and CR anywhere, and treats '\' as '/' in special
 * schemes. Rather than reproduce that clean-up, any URL containing such a
 * character, or a Unicode control, format or space character that could
 * disguise the scheme or host, is refused outright. An accepted URL is
 * returned unchanged except for the optional http: to https: upgrade.
 *
 * @internal Used by MarkupFilter; configure URLs through UrlRule.
 */
final readonly class UrlValidator {
	/**
	 * Special schemes (WHATWG URL, "special scheme") whose parser finds a host
	 * even without '//': with no base URL, or a base with another scheme (a
	 * mail client, or an https page linking to http:), "http:evil.example"
	 * and "http:///evil.example" both parse with the host evil.example
	 * ("special authority ignore slashes state"); against a base with the same
	 * scheme the first is a relative path instead. A URL with one of these
	 * schemes must therefore spell exactly
	 * '//' before a non-empty host, so the host checked here is the host a
	 * browser connects to.
	 *
	 * file is special too but is not listed: its parser reads a host only after
	 * "file://" ("file slash state", "file host state"); after "file:" alone it
	 * goes straight to the path with the empty host. The empty host means this
	 * machine, which no host list names, so a file URL without a host is
	 * accepted only when the rule allows any host.
	 */
	private const array AUTHORITY_REQUIRED = ['ftp', 'http', 'https', 'ws', 'wss'];

	/**
	 * Characters that are never accepted: C0 controls, DEL, backslash, and
	 * Unicode controls (Cc, including C1), format characters (Cf: bidi
	 * controls, zero-width characters, BOM) and separators (Z: every space,
	 * including ASCII space, NBSP and the ideographic space), plus the
	 * default-ignorable and blank-looking characters outside those categories
	 * (combining grapheme joiner, Hangul fillers, Khmer inherent vowels,
	 * Mongolian and other variation selectors, braille blank).
	 */
	private const string FORBIDDEN = '/[\x00-\x1F\x7F\\\\\p{Cc}\p{Cf}\p{Z}\x{34F}\x{115F}\x{1160}\x{17B4}\x{17B5}\x{180B}-\x{180F}\x{2800}\x{3164}\x{FE00}-\x{FE0F}\x{FFA0}\x{E0100}-\x{E01EF}]/u';

	/**
	 * @param UrlRule $rule    The schemes, hosts and relative references to accept.
	 * @param bool    $upgrade Whether http: is rewritten to https:.
	 */
	public function __construct(private UrlRule $rule, private bool $upgrade) {
	}

	/**
	 * Returns the URL to emit, or null when the attribute must be dropped.
	 *
	 * @param string $url Attribute value as decoded by the HTML parser.
	 */
	public function validate(string $url): ?string {
		if (preg_match(self::FORBIDDEN, $url) !== 0) {
			return null;
		}

		// RFC 3986 section 3.1: scheme = ALPHA *( ALPHA / DIGIT / "+" / "-" / "." ) ":"
		if (preg_match('/^([a-z][a-z0-9+.-]*):/i', $url, $match) !== 1) {
			return $this->validateRelative($url);
		}

		$scheme = strtolower($match[1]);
		$rest   = substr($url, strlen($match[0]));

		if (!in_array($scheme, $this->rule->schemes, true)) {
			return null;
		}

		if (str_starts_with($rest, '//')) {
			$accepted = $this->hostAllowed(substr($rest, 2), $scheme === 'file');
		} else {
			$accepted = $scheme === 'file' ? $this->rule->hosts === null : !in_array($scheme, self::AUTHORITY_REQUIRED, true);
		}

		if (!$accepted || ($scheme === 'data' && !$this->dataAllowed($url, $rest))) {
			return null;
		}

		return $this->upgrade && $scheme === 'http' ? 'https:' . $rest : $url;
	}

	/**
	 * Checks a data: URL against the rule's media types and size bound.
	 *
	 * @param string $url  The whole URL, for the size bound.
	 * @param string $rest Everything after "data:": [media type][;parameters],data (RFC 2397).
	 */
	private function dataAllowed(string $url, string $rest): bool {
		if ($this->rule->dataBytes !== null && strlen($url) > $this->rule->dataBytes) {
			return false;
		}

		if ($this->rule->dataTypes === null) {
			return true;
		}

		// The media type runs to the first ';' or ','; a URL without the ',' has no data.
		return preg_match('/^([^;,]*)[^,]*,/', $rest, $match) === 1 && in_array(strtolower($match[1]), $this->rule->dataTypes, true);
	}

	/**
	 * Validates a reference without a scheme.
	 */
	private function validateRelative(string $url): ?string {
		if (!$this->rule->relative) {
			return null;
		}

		if (str_starts_with($url, '//')) {
			return $this->hostAllowed(substr($url, 2), false) ? $url : null;
		}

		// RFC 3986 section 4.2: a colon in the first segment would be read as a scheme.
		return preg_match('/^[^\/?#]*:/', $url) === 1 ? null : $url;
	}

	/**
	 * Checks the host of the authority that starts the given string.
	 *
	 * @param string $afterSlashes Everything after the '//' that introduces the authority.
	 * @param bool   $mayBeEmpty   Whether an empty host stands for this machine (file URLs).
	 */
	private function hostAllowed(string $afterSlashes, bool $mayBeEmpty): bool {
		$authority = substr($afterSlashes, 0, strcspn($afterSlashes, '/?#'));
		// Userinfo ends at the last '@'; a trailing ':port' is not part of the host.
		// preg_replace() returns null only on a PCRE failure, impossible for these
		// constant non-UTF-8-mode patterns; the coalesce only satisfies the type.
		$host = strtolower(preg_replace(['/^.*@/', '/:[0-9]*$/'], '', $authority) ?? ''); // @pest-mutate-ignore: EmptyStringToNotEmpty

		// A browser maps a non-ASCII host before resolving it (UTS #46), so a
		// full-width '／' or '＠' would turn into a delimiter after this check. NFKC
		// approximates that mapping for such characters; a host whose NFKC form
		// holds a delimiter is rejected, and the allow-list is matched against it.
		// UTS #46 maps more than NFKC (for example U+3002 to '.'), which can only
		// make a host-restricted policy reject a URL a browser would accept.
		// normalize() fails only on invalid UTF-8, which FORBIDDEN already rejected;
		// the cast only satisfies the type.
		$mapped = mb_strtolower((string) Normalizer::normalize($host, Normalizer::FORM_KC), 'UTF-8'); // @pest-mutate-ignore: RemoveStringCast

		if ($host === '') {
			return $mayBeEmpty && $this->rule->hosts === null;
		}

		if (str_contains($host, '%') || ($mapped !== $host && strpbrk($mapped, '/\\?#@:%[]') !== false)) {
			return false;
		}

		$host = $mapped;

		if ($this->rule->hosts === null) {
			return true;
		}

		foreach ($this->rule->hosts as $allowed) {
			if ($host === $allowed || str_ends_with($host, '.' . $allowed)) {
				return true;
			}
		}

		return false;
	}
}
