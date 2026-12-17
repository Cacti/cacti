# Collector health checks

Technical Support → Health Stats and `php bin/cacti system:health` read
the same local snapshot. A read never starts a check, repairs a system,
claims queue work or scans RRD files. This API is for Cacti 2.0.

## Schedule collection

Use the existing system scheduler on each collector. Run as the same
account as the web process, with the same PHP configuration, plugin files
and writable Cacti cache directory. For a five-minute cron schedule use

```cron
*/5 * * * * cd /var/www/html/cacti && php cli/health.php --refresh >/dev/null
```

Run it once by hand to populate the first snapshot. Omit `--refresh`
to read JSON only. Exit code 0 means the report was produced, including
reports with failed checks. Code 1 indicates unavailable observations or
a concurrent writer. Code 2 indicates an invalid option.

The collector ID comes from Cacti bootstrap. No parameter selects another
collector. A web caller or a CLI caller with a user session must have the
Technical Support realm (15). A sessionless CLI task runs as the local
operator. Keep that OS account restricted. Do not expose the worker
command through a web route.

One scheduler invocation runs up to 16 checks serially. A file lock admits
one writer per collector. A worker normally boots Cacti once. Two seconds
of worker inactivity, including startup, terminates that worker. The next
worker continues with the remaining checks. A ten-second batch budget
marks remaining checks skipped. Allow time for process startup, teardown
and writing the snapshot. The collector uses Symfony Process and Lock
already shipped with Cacti. Queue failure cannot prevent scheduling.

## Contribute a check

Install a normal hook in the plugin installation callback. Only register
local, read-only collector checks. Put slow work in the probe itself.
Definitions run when the registry is built, including on page requests.
Keep the definition deterministic and independent of the viewer.
Use fixed localized labels with no passwords, paths, raw configuration or
exception text. Return a declared reason code. The worker discards
unexpected codes and exceptions. Avoid writing to logs or starting child
processes in a probe.

```php
api_plugin_register_hook('healthsample', 'health_checks', 'healthsample_register', 'setup.php');

function healthsample_register(CactiHealth $health): CactiHealth {
    $health->register('healthsample.daily', static function (int $collector): string {
        $due = (int) read_config_option('healthsample_next_' . $collector);

        return $due > 0 && time() >= $due ? 'missed' : 'complete';
    }, [
        'complete' => ['healthy', __('Complete')],
        'missed'   => ['warning', __('Warning'), __('Scheduler')],
    ]);

    return $health;
}
```

This example treats a missing deadline as no task due. The plugin's normal
scheduler maintains the next deadline as a Unix second. The example reuses
existing core labels. For plugin-specific text, use the plugin's gettext
domain. Return the registry so other plugins can contribute. Keep registration
free of exceptions. The existing hook dispatcher stops on a registration
exception. Core and earlier registrations survive, but later contributors
may be absent. Exceptions from the probes themselves remain isolated.

`register($id, $probe, $labels, $ttl = 600)` returns false on collision
(first registration wins), invalid input or capacity exhaustion. Use the
plugin directory and a local name separated by a dot. Each starts with
a lowercase letter and continues with lowercase letters, digits or
underscores. The directory is limited to 32 characters and the name and
reason codes to 48. The core namespace is reserved. Each catalog has
1–32 entries with status, summary and optional next step. Each label is
valid UTF-8 limited to 512 bytes. The built-in reasons `not_observed`, `timeout`,
`unavailable` and `budget` are reserved.

## Consume a snapshot

```php
require_once CACTI_PATH_LIBRARY . '/CactiHealth.php';

$attention = [];
foreach (CactiHealth::registry()->results() as $result) {
    if ($result['stale'] || $result['status'] !== 'healthy') {
        $attention[$result['id']] = $result['reason'];
    }
}
```

Build a fresh registry on each request or poller cycle so a disabled
plugin disappears. Use `class_exists()` after a guarded include when
supporting earlier releases. Existing hooks are unchanged.

| Field | Meaning |
| --- | --- |
| `id`, `owner` | Stable namespaced name and owner, such as `core.poller` and `core` |
| `scope`, `poller_id` | `collector` and the current collector's numeric ID |
| `status` | `healthy`, `warning`, `critical`, `unknown` or `skipped` |
| `reason` | Machine-readable code within the check |
| `observed_at` | Unix second of observation or null if absent |
| `duration_ms` | Elapsed milliseconds, including worker overhead on failure, or null if absent |
| `stale` | True for future observations or age at least the TTL (1–86400 seconds). The original status is retained. |
| `summary`, `next_step` | Localized plain text and optional advice, escaped by the renderer |

The poller uses the last **start** on this collector. At two intervals
it reports `late`, at three `missed`. A missing start gives `no_run`, a
future start `clock_skew`. The queue reports dead letters on the configured
default transport. A transport without administration support is skipped.
Queue counts describe the queue visible from the collector, which may be
shared. No payloads or queue error descriptions are returned.

`registry()` and `results()` throw `RuntimeException('FORBIDDEN')` on
denied access. The scheduler alone calls `refresh()`. It returns false on
a busy lock or unavailable shared cache. It can throw on denied access
or a lock or storage error. The file cache retains only the latest
observations. A failed refresh can leave a previous snapshot in place.
Always check freshness before acting on the status.

Run `tests/e2e/health/run.sh` in a disposable checkout with installed
dependencies to exercise the plugin hook, SQL-backed checks, overlapping
refreshes, recovery and timeout behavior.
