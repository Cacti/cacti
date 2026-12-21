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

namespace Cacti\Http;

use React\Dns\Config\Config;
use React\Dns\Config\HostsFile;
use React\Dns\Model\Message;
use React\Dns\RecordNotFoundException;
use React\Dns\Resolver\Factory;
use React\Dns\Resolver\ResolverInterface;
use React\EventLoop\LoopInterface;
use React\EventLoop\StreamSelectLoop;

/**
 * Decides which addresses an outbound request may connect to.
 *
 * A host is accepted only when every address it resolves to is publicly
 * routable, or is in private or loopback space and the caller allowed that for
 * the request's origin. The accepted addresses are then pinned for the connection, so a
 * second DNS answer at connect time cannot point the request at an internal
 * service (DNS rebinding).
 */
final class AddressGuard {
	/**
	 * Resolve a hostname, or validate an IP literal, once.
	 *
	 * @param string                                                           $host   The hostname or IP literal from the target
	 *                                                                                 URL. An IPv6 literal may be wrapped in brackets.
	 * @param (callable(string, int): (list<array<string, mixed>>|false))|null $lookup Returns DNS records. Defaults to
	 *                                                                                 the hosts file, DNS and the system
	 *                                                                                 resolver, see lookup().
	 *
	 * @param bool       $allowPrivate Also accept private and loopback addresses, see
	 *                                 isPrivateNetworkAddress().
	 * @param float|null $timeout      Seconds the default lookup may take, see
	 *                                 lookupWithin(), or null for no limit.
	 *
	 * @return list<string> The addresses, or [] when there are none or any of
	 *                      them is loopback, private, link-local or reserved.
	 */
	public static function safeAddresses(string $host, ?callable $lookup = null, bool $allowPrivate = false, ?float $timeout = null) : array {
		$bareHost = trim($host, '[]');
		$lookup ??= $timeout === null ? self::lookup(...) : static fn (string $name) : array => self::lookupWithin($name, $timeout);

		if (filter_var($bareHost, FILTER_VALIDATE_IP)) {
			$ips = [$bareHost];
		} else {
			$records = @$lookup($bareHost, DNS_A + DNS_AAAA);

			if (!is_array($records)) {
				return [];
			}

			$ips = array_filter(array_map(static function ($record) {
				return $record['ip'] ?? ($record['ipv6'] ?? null);
			}, $records));
		}

		if (empty($ips)) {
			return [];
		}

		$ips    = array_values($ips);
		$others = $allowPrivate ? array_values(array_filter($ips, static fn (string $ip) : bool => !self::isPrivateNetworkAddress($ip))) : $ips;

		return self::allPublic($others) === $others ? $ips : [];
	}

	/**
	 * Look a name up as the rest of the server does.
	 *
	 * dns_get_record() alone knows nothing of the hosts file, where a private
	 * identity provider is often named. An entry there replaces DNS. The system
	 * resolver covers names that only it can answer.
	 *
	 * @param string $host A hostname without brackets.
	 * @param int    $type The DNS_* record types to ask for.
	 *
	 * @return list<array<string, mixed>>
	 */
	private static function lookup(string $host, int $type) : array {
		$local = self::hostsFileIps($host);

		if ($local !== []) {
			return self::records($local);
		}

		$records = @dns_get_record($host, $type) ?: [];
		$system  = array_diff(@gethostbynamel($host) ?: [], array_column($records, 'ip'));

		return array_merge($records, array_map(static fn (string $ip) : array => ['ip' => $ip], array_values($system)));
	}

	/**
	 * Look a name up through DNS, giving up after a number of seconds.
	 *
	 * The hosts file is read first, as in lookup(). DNS then follows the
	 * resolver's search domains, as cacti_http_multi() does. A name that only
	 * the system resolver knows (through NSS, for one) is not found, as in
	 * cacti_http_multi(). Without a usable resolver configuration only the
	 * system resolver is left, and that one cannot be cut short.
	 *
	 * @param string                                                               $host     A hostname without brackets. A trailing dot
	 *                                                                                       marks it as absolute.
	 * @param float                                                                $timeout  Seconds the whole lookup may take.
	 * @param ResolverInterface|null                                               $resolver The DNS resolver. Defaults to the system configuration.
	 * @param LoopInterface|null                                                   $loop     The loop $resolver runs on.
	 * @param array{domains: list<string>, ndots: int, hosts: HostsFile|null}|null $search   The search rules, see cacti_http_dns_search_config().
	 *                                                                                       Defaults to the resolver configuration.
	 *
	 * @return list<array<string, mixed>> The records, or [] when the name is unknown,
	 *                                    the lookup failed or time ran out.
	 */
	public static function lookupWithin(string $host, float $timeout, ?ResolverInterface $resolver = null, ?LoopInterface $loop = null, ?array $search = null) : array {
		$absolute = str_ends_with($host, '.');
		$name     = $absolute ? substr($host, 0, -1) : $host;
		$local    = self::hostsFileIps($name);

		if ($local !== []) {
			return self::records($local);
		}

		$deadline = microtime(true) + $timeout;
		$loop ??= new StreamSelectLoop();

		if ($resolver === null) {
			try {
				$resolver = (new Factory())->create(Config::loadSystemConfigBlocking(), $loop);
			} catch (\Throwable) {
				return self::lookup($host, DNS_A + DNS_AAAA);
			}
		}

		$candidates = $absolute || !function_exists('cacti_http_dns_candidates') ? [$name] : \cacti_http_dns_candidates($name, $search ?? \cacti_http_dns_search_config());

		foreach ($candidates as $candidate) {
			$local = self::hostsFileIps($candidate);

			if ($local !== []) {
				return self::records($local);
			}

			$ips = self::resolveBoth($resolver, $loop, $candidate, $deadline - microtime(true));

			// A failed or timed out query refuses the name rather than moving on
			// to a search domain the administrator did not mean.
			if ($ips === null) {
				return [];
			}

			if ($ips !== []) {
				return self::records($ips);
			}
		}

		return [];
	}

	/**
	 * Ask for the A and AAAA records of a name at the same time.
	 *
	 * @return list<string>|null The addresses, [] when the name has none, or null
	 *                           when a query failed or did not finish in time.
	 */
	private static function resolveBoth(ResolverInterface $resolver, LoopInterface $loop, string $name, float $timeout) : ?array {
		if ($timeout <= 0) {
			return null;
		}

		$ips     = [];
		$pending = 2;
		$failed  = false;
		$queries = [];

		foreach ([Message::TYPE_A, Message::TYPE_AAAA] as $type) {
			$queries[] = $query = $resolver->resolveAll($name, $type);

			$query->then(static function (array $found) use (&$ips, &$pending, $loop) : void {
				$ips = array_merge($ips, $found);

				if (--$pending === 0) {
					$loop->stop();
				}
			}, static function (\Throwable $error) use (&$failed, &$pending, $loop) : void {
				// React reports every error response as RecordNotFoundException,
				// with the response code as its code. Only NXDOMAIN (3) and an
				// answer without records (0) mean the name has no addresses.
				$failed = $failed || !($error instanceof RecordNotFoundException && in_array($error->getCode(), [Message::RCODE_OK, Message::RCODE_NAME_ERROR], true));

				if (--$pending === 0) {
					$loop->stop();
				}
			});
		}

		if ($pending > 0) {
			$timer = $loop->addTimer($timeout, static fn () => $loop->stop());
			$loop->run();
			$loop->cancelTimer($timer);
		}

		if ($pending > 0) {
			foreach ($queries as $query) {
				$query->cancel();
			}

			return null;
		}

		return $failed ? null : array_values(array_unique($ips));
	}

	/**
	 * The addresses the hosts file gives a name, without a trailing dot.
	 *
	 * @return list<string>
	 */
	private static function hostsFileIps(string $host) : array {
		try {
			return array_values(HostsFile::loadFromPathBlocking()->getIpsForHost(rtrim($host, '.')));
		} catch (\RuntimeException) {
			return [];
		}
	}

	/**
	 * @param list<string> $ips
	 *
	 * @return list<array<string, string>>
	 */
	private static function records(array $ips) : array {
		return array_map(static fn (string $ip) : array => ['ip' => $ip], $ips);
	}

	/**
	 * Accept a set of addresses only when every one of them is public.
	 *
	 * One unsafe address refuses the whole set: a host that answers with both
	 * a public and an internal address must not be reachable at all.
	 *
	 * @param list<string> $ips Address literals.
	 *
	 * @return list<string> The same addresses, or [] when any is not public.
	 */
	public static function allPublic(array $ips) : array {
		foreach ($ips as $ip) {
			if (!self::isPublicAddress($ip)) {
				return [];
			}
		}

		return $ips;
	}

	/**
	 * Whether a host is a plain DNS name or an address literal.
	 *
	 * Anything else (percent-encoding, non-ASCII bytes, numeric shorthand such
	 * as 2130706433 or 0177.0.0.1, a zone id) can be read one way here and
	 * another way by the transport, which would leave the validated name and
	 * the connected name different. Internationalized names must be given in
	 * their ASCII (xn--) form.
	 *
	 * @param string $host The host from the target URL. An IPv6 literal may be
	 *                     wrapped in brackets.
	 */
	public static function isCanonicalHost(string $host) : bool {
		if (str_starts_with($host, '[') || str_ends_with($host, ']')) {
			return strlen($host) > 2 && $host[0] === '[' && $host[-1] === ']'
				&& filter_var(substr($host, 1, -1), FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false;
		}

		if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
			return true;
		}

		// One trailing dot marks an absolute name.
		$name = str_ends_with($host, '.') ? substr($host, 0, -1) : $host;

		if (strlen($name) > 253 || preg_match('/^[a-z0-9_]([a-z0-9_-]{0,61}[a-z0-9_])?(\.[a-z0-9_]([a-z0-9_-]{0,61}[a-z0-9_])?)*$/iD', $name) !== 1) {
			return false;
		}

		// A final label that is a number in any base is an address to cURL,
		// not a name.
		$last = substr($name, (int) strrpos('.' . $name, '.'));

		return preg_match('/^(0x[0-9a-f]*|[0-9]+)$/iD', $last) !== 1;
	}

	/**
	 * Whether an address is publicly routable.
	 *
	 * PHP's range flags leave out multicast, the deprecated 6to4 relay prefix,
	 * unallocated IPv6 space and the IPv6 forms that carry an IPv4 address, so
	 * those are handled here.
	 *
	 * @param string $ip An IPv4 or IPv6 literal.
	 */
	public static function isPublicAddress(string $ip) : bool {
		$binary = @inet_pton($ip);

		if ($binary === false) {
			return false;
		}

		if (strlen($binary) === 16) {
			// An IPv4-mapped literal (::ffff:x.x.x.x) connects to the embedded
			// IPv4 address, and so does a NAT64 address through its gateway.
			$embedded = self::ipv4MappedAddress($ip);

			// NAT64 (64:ff9b::/96) and IPv4-translated (::ffff:0:0:0/96) addresses
			// carry the IPv4 destination in their last four bytes too.
			if ($embedded === null && (str_starts_with($binary, "\x00\x64\xff\x9b" . str_repeat("\x00", 8))
				|| str_starts_with($binary, str_repeat("\x00", 8) . "\xff\xff\x00\x00"))) {
				$embedded = (string) inet_ntop(substr($binary, 12, 4));
			}

			if ($embedded !== null) {
				return self::isPublicAddress($embedded);
			}

			// Global unicast addresses are allocated from 2000::/3 only. Within
			// it, documentation (3fff::/20) is newer than PHP's list.
			if ((ord($binary[0]) & 0xe0) !== 0x20 || (str_starts_with($binary, "\x3f\xff") && (ord($binary[2]) & 0xf0) === 0)) {
				return false;
			}
		} else {
			$first = ord($binary[0]);

			// Multicast (224.0.0.0/4) and the 6to4 relay anycast prefix
			// (192.88.99.0/24).
			if (($first >= 224 && $first <= 239) || str_starts_with($binary, "\xc0\x58\x63")) {
				return false;
			}
		}

		return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE | FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false;
	}

	/**
	 * Whether an address is in private (RFC 1918 or IPv6 unique local) or
	 * loopback space.
	 *
	 * Link-local space, which holds cloud metadata services, and other reserved
	 * space are not included, nor is fd00:ec2::/32, the unique local range of
	 * the AWS instance metadata service.
	 *
	 * @param string $ip An IPv4 or IPv6 literal.
	 */
	public static function isPrivateNetworkAddress(string $ip) : bool {
		$binary = @inet_pton(self::ipv4MappedAddress($ip) ?? $ip);

		if ($binary === false) {
			return false;
		}

		$first = ord($binary[0]);

		if (strlen($binary) === 16) {
			return $binary === str_repeat("\x00", 15) . "\x01"
				|| (($first & 0xfe) === 0xfc && !str_starts_with($binary, "\xfd\x00\x0e\xc2"));
		}

		$second = ord($binary[1]);

		return $first === 10 || $first === 127
			|| ($first === 172 && ($second & 0xf0) === 16)
			|| ($first === 192 && $second === 168);
	}

	/**
	 * The origin of a URL: lowercase scheme and host, and an explicit port.
	 *
	 * @param string $url An absolute http(s) URL.
	 *
	 * @return string The origin, e.g. "https://idp.example.test:443", or '' when
	 *                $url has no http(s) scheme or no host.
	 */
	public static function origin(string $url) : string {
		$parts  = parse_url($url);
		$scheme = is_array($parts) ? strtolower($parts['scheme'] ?? '') : '';

		if (empty($parts['host']) || !in_array($scheme, ['https', 'http'], true)) {
			return '';
		}

		return $scheme . '://' . strtolower($parts['host']) . ':' . ($parts['port'] ?? ($scheme === 'https' ? 443 : 80));
	}

	/**
	 * The IPv4 address embedded in an IPv4-mapped IPv6 literal (::ffff:0:0/96).
	 *
	 * @param string $ip An IPv4 or IPv6 literal.
	 *
	 * @return string|null The embedded address, or null when $ip is not mapped.
	 */
	public static function ipv4MappedAddress(string $ip) : ?string {
		$binary = @inet_pton($ip);

		if ($binary === false || strlen($binary) !== 16 || substr($binary, 0, 10) !== str_repeat("\x00", 10) || substr($binary, 10, 2) !== "\xff\xff") {
			return null;
		}

		$embedded = inet_ntop(substr($binary, 12, 4));

		return $embedded !== false ? $embedded : null;
	}

	/**
	 * Wrap an IPv6 address in brackets; return anything else unchanged.
	 *
	 * @param string $host An address or hostname, optionally already bracketed.
	 */
	public static function bracketIpv6(string $host) : string {
		$bare = trim($host, '[]');

		return filter_var($bare, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) ? '[' . $bare . ']' : $host;
	}

	/**
	 * Build the CURLOPT_RESOLVE entry that pins a host and port to addresses.
	 *
	 * All addresses go in one entry. cURL keeps only the last entry given for
	 * a host and port, so one entry per address would pin a single address.
	 *
	 * @param string       $host The host from the target URL.
	 * @param int          $port The port the request connects to.
	 * @param list<string> $ips  The addresses to pin, from safeAddresses().
	 *
	 * @return list<string> One entry of the form host:port:address[,address], a
	 *                      second without the dot for an absolute name, or [].
	 */
	public static function pins(string $host, int $port, array $ips) : array {
		if ($ips === []) {
			return [];
		}

		$addresses = implode(',', array_map(self::bracketIpv6(...), $ips));
		$pins      = [self::bracketIpv6($host) . ':' . $port . ':' . $addresses];

		// An absolute name is pinned in both spellings, whichever one cURL looks up.
		if (str_ends_with($host, '.')) {
			$pins[] = substr($host, 0, -1) . ':' . $port . ':' . $addresses;
		}

		return $pins;
	}
}
