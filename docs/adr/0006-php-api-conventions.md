<!-- SPDX-License-Identifier: GPL-2.0-or-later -->

# 0006 - Conventions for Cacti's PHP classes and functions

- Status: Proposed
- Date: 2026-12-16
- Deciders: Cacti maintainers
- Related: [0004](0004-reduce-runtime-dependencies.md) (runtime dependencies), [0005](0005-psr-http-and-clock-interfaces.md) (clock)

## Context

Cacti replaces several Composer packages with its own code (ADR 0004), and new
work adds classes that plugins can call. Those classes were written one at a
time and did not agree with each other. Recent pull requests proposed names such
as `TemplateImportApi`, `PackageVerifyApi`, `Process` and
`DataQueryValidationApi`. Some reported a failure by throwing, others through
a return value. One read the signed-in user from the
session, so the command line could not use it. Two had no caller, so nothing
showed whether their shape was useful.

A public name or return value is expensive to change once a plugin relies on
it. This record settles the conventions before these classes are released.

## Decision

These rules apply to new PHP code in `lib/` that plugins or other parts of core
call. Existing functions keep their names and behaviour.

### Function or class

1. **Extend what is there.** Where core has a family of functions for the
   subject, add a function to it. `cacti_snmp_get_from_host()` belongs next to
   `cacti_snmp_session_from_host()`. A class that only wraps one existing call
   is not added.
2. **Add a class when there is a result to describe**, or state to hold between
   calls.
3. **Have a caller.** The pull request that adds a class or function also uses
   it in core or in a plugin. An API without a caller is left out.

### Names

| Part | Rule | Example |
|---|---|---|
| Class | `Cacti` and the noun, without `Api`, `Manager` or `Helper` | `CactiPackage` |
| Method | A verb; `is` or `has` for a yes or no answer | `CactiPackage::inspect()` |
| Result | The class, the action where there is more than one, and `Result` | `CactiProcessResult` |
| Exception | Ends in `Exception` | `CactiFilesystemException` |
| Function | `cacti_` and the family | `cacti_snmp_get_from_host()` |
| Acronym | In capitals | `CactiRRD` |

A component with several classes of its own uses a namespace and a directory,
such as `Cacti\Console` in `lib/Console`. Its class names do not repeat
`Cacti`. All its classes live in that directory.

A plugin starts its classes with the plugin's name instead of `Cacti`.

### Results and errors

4. **A failure the caller can meet at run time is a value.** The method returns a
   `final readonly` result with `public ?string $error`. It is `null` on success
   and otherwise a stable `snake_case` code that callers can compare.
5. **Reuse codes** that mean the same: `access_denied`, `invalid_request`,
   `not_found`, `read_failed`.
6. **Words are separate from codes.** Reasons for a person go into `messages`,
   translated as whole sentences and not escaped. The page that prints them
   escapes them.
7. **An exception is for a mistake in the calling code**, such as a negative time
   limit, and for a part that has no result to return, such as a lock.

### Input

8. **Pass the user.** A method that depends on a user takes the user ID as an
   argument and does not read `$_SESSION`. The class comment says whether the
   method checks permissions or the caller must.
9. **No callbacks for core's own work**, such as a database query supplied by the
   caller. Tests use a real database or replace the external boundary.

### Files and documentation

10. One class and its result share `lib/<Class>.php`. The class is `final`. Core
    loads the file where it is used, not on every page.
11. The class comment lists every error code. A page in `docs/development/` shows
    one complete example and the same list.

## Exceptions

- `Cacti\Csrf` has its own small clock instead of `Cacti\Clock`. The CSRF
  guard loads its classes itself and does not depend on `include/vendor`, where
  the PSR interface is installed.
- Names that were already released stay as they are.

## Considered options

- **Written conventions, applied in review** (chosen). No code to maintain.
- **A base class or interface for results.** It would enforce `error`, but each
  result has other fields, and callers would gain only a type that says nothing
  about them.
- **Exceptions for every failure.** Common in PHP libraries. Cacti's pages and
  scripts would need a `try` around each call, and one that is forgotten ends
  a poller run.
- **Only functions.** This matches most of Cacti. A function that has to report a
  code, reasons and data returns an untyped array, which static analysis cannot
  check.

## Consequences

- Positive: a plugin author who knows one class can use the next one, and an
  error code can be tested without comparing translated text.
- Negative: a caller that does not look at `error` misses a failure that an
  exception would have shown.
- Neutral: older functions return `false` as before, so both styles exist.
