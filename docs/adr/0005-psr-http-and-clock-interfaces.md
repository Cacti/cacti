<!-- SPDX-License-Identifier: GPL-2.0-or-later -->

# 0005 - PSR interfaces for outbound HTTP and time

- Status: Proposed
- Date: 2026-12-13
- Deciders: Cacti maintainers
- Related: [0004](0004-reduce-runtime-dependencies.md) (runtime dependencies)

## Context

At develop revision `728c85b69228d0a6e4161501473b008afc025a09`, these
four cURL call sites fetch from other hosts, and only one of them is hardened.

| Site | Used for | Redirects | Timeout | Address check |
|---|---|---|---|---|
| `cacti_http()` in `lib/functions.php` | OpenID Connect discovery, token, userinfo and JWKS; package repositories | refused | 10 s | yes, with the connection pinned to the checked address |
| `plugin_make_github_request()` in `lib/plugins.php` | plugin list and archives from GitHub | followed for archives | none | no |
| password breach lookup in `lib/auth.php` | `api.pwnedpasswords.com` | up to 10 | 120 s | no |
| geocoding in `cli/add_site.php` | site coordinates | followed | 10 s | no |

Three more paths use PHP's stream wrapper and are outside this record:
`help.php` fetches a page from a fixed host, `poller_script_http_get()` reads
devices that are often on private addresses, and the remote agent calls talk to
Cacti's own data collectors.

`cacti_http()` already refuses any host that resolves to a loopback, private,
link-local or reserved address and verifies TLS. The other three each set their
own cURL options. None of the four can be replaced in a test without stubbing a
function, so the existing tests either scan source text or shadow
`cacti_http()` inside a namespace.

The interfaces for a common client are already installed. `composer.lock`
resolves `psr/http-client` 1.0.3 (PSR-18), `psr/http-factory` 1.1.0 (PSR-17)
and `psr/http-message` 2.0 (PSR-7), with `guzzlehttp/guzzle` 7.18.0 and
`guzzlehttp/psr7` 2.13.7 implementing them. They arrive through
`league/oauth2-client`, which ADR 0004 keeps, and its providers accept only
Guzzle's own client interface. Core does not require any of these packages
directly, so a change to an OAuth package could remove them.

Time has the same shape on a smaller scale. `Cacti\RateLimiter\Clock` is a
private interface with `now(): float` and `sleep()`, injected into each limiter.
Elsewhere core calls `time()` directly, 244 times, including
five calls in `Cacti\Auth` that decide whether a sign-in or an MFA confirmation
is recent enough. Those cannot be tested at a boundary without waiting or
shadowing `time()`. PSR-20 defines the interface for this
(`Psr\Clock\ClockInterface::now(): DateTimeImmutable`); `psr/clock` is not
installed.

ADR 0004 reduces runtime packages and sets conditions for adding one. This
record has to meet those conditions for anything it adds.

## Decision

Use Guzzle as Cacti's one outbound HTTP client, behind a Cacti factory, and
adopt PSR-20 for time in namespaced code with a clock Cacti owns.

1. **One client.** `Cacti\Http\ClientFactory` builds the only Guzzle client in
   core. It verifies TLS, refuses redirects, has finite timeouts, allows only
   `http` and `https`, and refuses targets that are not public addresses. The
   address check and pin run in a Guzzle middleware next to the handler, so
   they apply to every request and to every hop if a caller enables redirects.
   The factory uses the cURL handler only and fails if cURL is missing, because
   Guzzle's stream handler ignores the pin.
2. **`cacti_http()` stays.** Its name, signature and return shape do not
   change. It refuses more addresses and has messages for the new refusals. It becomes a thin wrapper over the factory's client.
   Plugins and procedural code keep calling it.
3. **PSR-18, PSR-7 and PSR-17 are the typed surface.** Namespaced code that
   needs HTTP takes `Psr\Http\Client\ClientInterface` and receives the
   factory's client. Messages and factories come from `guzzlehttp/psr7`. Core
   does not write its own PSR-7 implementation.
4. **The other three sites move onto the factory**, one pull request each, with
   the options each one needs stated at the call site (for example redirects
   for GitHub archives, which the middleware then checks hop by hop).
   The factory uses only the proxy set in Cacti's settings and ignores proxy
   environment variables. `cli/add_site.php` accepts a proxy on its command
   line, so the factory needs a way to take that one before the site moves. Its
   pull request also has to follow #9321, which changes the same command.
5. **PSR-20.** Add `psr/clock`. `Cacti\Clock\SystemClock` implements
   `Psr\Clock\ClockInterface`, and tests use a frozen clock. New namespaced code
   takes the interface. `Cacti\RateLimiter\Clock` keeps `sleep()`, which PSR-20
   does not have, and reads the time from the PSR clock. Existing procedural
   `time()` calls are not rewritten.
6. **OAuth traffic.** `league/oauth2-client` providers are given the factory's
   client through `setHttpClient()`, so identity provider requests follow the
   same rules. A mail or identity provider on a private address would then be
   refused, so this step waits for a setting that allows named hosts (#9614
   proposes one for OpenID Connect).

### Dependencies, against ADR 0004

| Package | Change | Lockfile effect | PHP floor | License |
|---|---|---|---|---|
| `guzzlehttp/guzzle` `^7.18` | becomes a direct requirement | none; already resolved at 7.18.0 | `^7.2.5 \|\| ^8.0` | MIT |
| `guzzlehttp/psr7`, `guzzlehttp/promises`, `psr/http-client`, `psr/http-factory`, `psr/http-message` | become direct requirements when core first names their classes | none; already resolved | `^7.0` or later, `\|\| ^8.0` | MIT |
| `psr/clock` `^1.0` | new | one package, one interface, no dependencies | `^7.0 \|\| ^8.0` | MIT |

`^7.18` is the release already installed. Published advisories affect releases
before 7.15.2, including one about host checks. Nothing here replaces a package ADR 0004 removes. The runtime
package count goes from 62 to 63. The change applies to develop only. The
upgrade owner for these packages is named when this record is accepted.

## Considered options

**HTTP client**
- Guzzle behind one factory (chosen). No new package, a mock handler for tests,
  and the same client the OAuth providers already require. Its defaults (no
  timeout, redirects followed) are unsafe for Cacti, so the factory must be the
  only place a client is built.
- A native PSR-18 client on cURL. The policy would be the client itself and
  Cacti would own about two hundred lines of transport code, but OAuth traffic
  would stay on Guzzle and core would carry two HTTP stacks.
- Keep four separate cURL call sites. No migration, and three of them stay
  without an address check or a consistent timeout.

**PSR-7 and PSR-17**
- `guzzlehttp/psr7` (chosen). Already installed and required by the client.
- A native implementation. URI and stream handling are easy to get subtly
  wrong, and nothing is gained while Guzzle is installed.

**Time**
- `psr/clock` with a Cacti clock (chosen). One interface package, and code
  written against it works with any PSR-20 clock.
- Widen `Cacti\RateLimiter\Clock` to the rest of core. No new package, but a
  private interface with float seconds and `sleep()` is a poor fit for date
  arithmetic and is not what libraries accept.
- Leave `time()` in place. No change, and time-dependent security checks stay
  hard to test at their boundaries.

## Consequences

- Positive: one place decides how Cacti talks to other hosts; the three
  unhardened sites gain the address check and consistent timeouts;
  HTTP and time become replaceable in tests without shadowing functions.
- Negative: Guzzle becomes a package core depends on by name, with its release
  cadence; a mistake in the factory affects every outbound request; one new
  runtime package.
- Neutral: plugins call `cacti_http()` as before. Requests carry a `User-Agent`
  of `Cacti` and use HTTP/1.1, where cURL could negotiate HTTP/2. A transport
  failure reports status 0 where cURL sometimes reported a partial status.
- Proxy: `cacti_http()` uses the proxy in Cacti's settings and no longer
  honours `http_proxy`, `https_proxy` or `no_proxy`. A site that relies on
  those variables must enter its proxy under Settings > Mail/Reporting/DNS/Proxy.

## Delivery

Each step is one pull request and can be reverted on its own.

1. `cacti_http()` on the factory, with the guard as middleware.
2. `plugin_make_github_request()`, the password breach lookup and
   `cli/add_site.php`, one each.
3. OAuth providers receive the factory's client, once named private hosts can be
   allowed.
4. `psr/clock`, `Cacti\Clock\SystemClock` and the `Cacti\Auth` call sites.
5. An architecture test that fails when namespaced code calls `curl_*` outside
   `Cacti\Http` or `time()` outside `Cacti\Clock`.

## Testing strategy

- Before changing `cacti_http()`, tests pin down every refusal it makes today
  (scheme, allowed hosts, loopback, private, link-local, IPv4-mapped IPv6).
  They pass before and after the change.
- Transport tests use Guzzle's mock handler to assert the options that reach
  cURL: the pinned addresses, no redirects, TLS verification, timeouts, method,
  headers and body. Each is shown to fail when its rule is removed.
- One test runs the real cURL handler against a local fixture to show the pin
  is honoured, a loopback literal is refused and a redirect is not followed.
- Each migrated site keeps its existing tests and gains a mock-handler test of
  the request it sends.
- Clock call sites are tested at their boundaries with a frozen clock.

## References

- [PSR-7: HTTP message interfaces](https://www.php-fig.org/psr/psr-7/)
- [PSR-17: HTTP factories](https://www.php-fig.org/psr/psr-17/)
- [PSR-18: HTTP client](https://www.php-fig.org/psr/psr-18/)
- [PSR-20: Clock](https://www.php-fig.org/psr/psr-20/)
- [Guzzle request options](https://docs.guzzlephp.org/en/stable/request-options.html)
- [OWASP Server-Side Request Forgery prevention](https://cheatsheetseries.owasp.org/cheatsheets/Server_Side_Request_Forgery_Prevention_Cheat_Sheet.html)
