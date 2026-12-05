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
 * Which URLs one class of URL-valued attributes may hold.
 *
 * A URL with a scheme must use one of $schemes. When $hosts is a list, a URL
 * with a host must name one of them or a subdomain of one; null accepts any
 * host. URLs whose scheme has no host (mailto:, data:, ...) are not checked
 * against $hosts, so listing data: lets data URLs past any host list. A
 * reference without a scheme (a path, query, fragment or //host reference) is
 * accepted only when $relative is true, because it resolves against
 * whatever base the reader has, which is Cacti only on a Cacti page.
 *
 * A data: URL (RFC 2397) carries its own content instead of naming a
 * place, so when $dataTypes is a list its media type must be one of them,
 * and when $dataBytes is set the whole URL may be at most that many bytes.
 *
 * Schemes, hosts and media types are stored in ASCII lower case.
 */
final readonly class UrlRule {
	/** RFC 3986 section 3.1: scheme = ALPHA *( ALPHA / DIGIT / "+" / "-" / "." ). */
	private const string SCHEME_PATTERN = '/^[a-z][a-z0-9+.-]*$/';

	/** A host name of dot-separated labels, or an IP literal in brackets (RFC 3986 section 3.2.2). */
	private const string HOST_PATTERN = '/^(?:[a-z0-9_-]+(?:\.[a-z0-9_-]+)*|\[[0-9a-f:.]+\])$/';

	/** RFC 6838 section 4.2: type "/" subtype, each a restricted-name; no parameters or wildcards. */
	private const string MEDIA_TYPE_PATTERN = '~^[a-z0-9][a-z0-9!#$&^_.+-]*/[a-z0-9][a-z0-9!#$&^_.+-]*$~';

	/** @var list<string> */
	public array $schemes;

	/** @var list<string>|null */
	public ?array $hosts;

	/** @var list<string>|null */
	public ?array $dataTypes;

	/**
	 * @param array<string>      $schemes   Accepted schemes, without the colon.
	 * @param array<string>|null $hosts     Accepted hosts, or null for any host.
	 * @param bool               $relative  Whether references without a scheme are accepted.
	 * @param array<string>|null $dataTypes Media types a data: URL may carry, or null for any.
	 * @param int|null           $dataBytes Largest data: URL in bytes, or null for no bound
	 *                                      beyond the policy's input limit.
	 *
	 * @throws InvalidRuleException When a scheme, host or media type is malformed or $dataBytes is negative.
	 */
	public function __construct(array $schemes, ?array $hosts = null, public bool $relative = false, ?array $dataTypes = null, public ?int $dataBytes = null) {
		$this->schemes   = array_values(array_map(static fn (string $scheme): string => self::checked($scheme, self::SCHEME_PATTERN, 'URL scheme'), $schemes));
		$this->hosts     = $hosts     === null ? null : array_values(array_map(static fn (string $host): string => self::checked($host, self::HOST_PATTERN, 'URL host'), $hosts));
		$this->dataTypes = $dataTypes === null ? null : array_values(array_map(static fn (string $type): string => self::checked($type, self::MEDIA_TYPE_PATTERN, 'data URL media type'), $dataTypes));

		if ($dataBytes < 0) {
			throw new InvalidRuleException(sprintf('A data URL size bound cannot be negative; %d bytes was requested.', $dataBytes));
		}
	}

	/**
	 * Lower-cases a scheme or host and checks it against its pattern.
	 *
	 * @throws InvalidRuleException
	 */
	private static function checked(string $value, string $pattern, string $what): string {
		$value = strtolower($value);

		if (preg_match($pattern, $value) !== 1) {
			throw new InvalidRuleException(sprintf('"%s" cannot be used as a %s.', $value, $what));
		}

		return $value;
	}
}
