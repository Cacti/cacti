# Read a time series from a Cacti plugin

On Cacti 2.0 `develop`, load `CactiRRD` after the normal Cacti bootstrap.
Pass the local data source ID and the user who will see the result. Cacti
resolves the file, checks that user's access and uses its configured RRDtool
transport.

## Count usable inbound samples

A plugin can call this function after checking access to its own page.
Supply an ID from `data_local` and the end of the reporting period in Unix
seconds. The data source in this example has an item named `in`.

```php
require_once CACTI_PATH_LIBRARY . '/CactiRRD.php';

function traffic_report(int $id, int $user_id, int $end): array {
    $data = CactiRRD::fetch($id, $user_id, $end - 3600, $end, resolution: 60, cf: 'AVERAGE');

    if ($data->error !== null) {
        return ['error' => $data->error];
    }

    if (!isset($data->series['in'])) {
        return ['error' => 'no_inbound_item'];
    }

    $known = array_filter($data->series['in'], static fn ($v) => $v !== null);

    return ['step' => $data->step, 'known' => count($known), 'observed' => $data->observed];
}
```

A complete hour of one-minute data with a single unknown sample returns
`['step' => 60, 'known' => 59, 'observed' => 60]`. Zero counts as known.

## Window and result

`CactiRRD::fetch(int $local_data_id, ?int $user_id, int $start_time,
int $end_time, int $resolution = 0, string $cf = 'AVERAGE', bool $flush = true,
mixed $rrdtool_pipe = null): CactiRRDFetchResult` accepts positive, absolute
Unix timestamps in seconds. The start is exclusive and the end inclusive.
Each timestamp ends an archive interval. Use `AVERAGE`, `MIN`, `MAX` or
`LAST`. Request a resolution in seconds or use zero to consult the Cacti
profile. RRDtool can select a different archive.

The readonly result records `local_data_id`, `requested_start`,
`requested_end`, `cf` and the requested `resolution`. When `error` is null,
`series` maps each data source name to timestamped floats. Null represents
an unknown value. A missing timestamp has no entry. A successful window
without any endpoints has the series names, empty arrays and zero observed
rows. RRDtool may also return a full window of unknowns.

`start_time` and `end_time` are the first and last returned timestamps, or
null for an empty window. `observed` counts rows, including unknowns.
`step` is the shortest observed interval in seconds. `expected` counts
aligned interval endpoints in the requested window. Both are null with
fewer than two returned timestamps. Gaps can hide a finer underlying step.

## Metadata and raw values

`CactiRRD::info(int $local_data_id, ?int $user_id, bool $flush = false,
mixed $rrdtool_pipe = null): CactiRRDInfoResult` returns the base `step` in seconds,
`last_update` in Unix seconds, `ds` keyed by data source name and `rra`
keyed by archive index. The nested fields follow `rrdtool_function_info()`,
including `type`, `minimal_heartbeat`, `cf`, `rows` and `pdp_per_row`.
The base step multiplied by an archive's `pdp_per_row` gives its interval.

`CactiRRD::lastUpdate(int $local_data_id, ?int $user_id, bool $flush = false,
mixed $rrdtool_pipe = null): CactiRRDLastUpdateResult` returns `timestamp` and `values`
by name from the same metadata. Raw inputs are numeric strings to preserve
large counters, or null if unknown. For a COUNTER, the last input is a
counter reading. A fetch returns rates after conversion and consolidation.
The latest input need not correspond to a completed archive interval.
Both results include `local_data_id` and `error`.

## Permissions, side effects and limits

Pass the ID of the user who will see the result. A page passes
`$_SESSION[SESS_USER_ID]`. A scheduled report passes its owner. Device-bound
sources use `is_device_allowed()` with that user. The methods do not read the
signed-in user from the session, so a page that passes none gets
`access_denied`. Zero is refused as well. A command line job that acts for
nobody passes `null` and reads as the collector.
A remote collector can read only devices assigned to it. The main collector
can read centrally accessible devices and host-independent sources. Callers
remain responsible for the plugin realm and any graph-specific permissions.

With `flush: true`, Boost can write completed pending samples to disk before
the read. The default for metadata and latest updates is `false`. A non-flushing
read skips Boost and refuses a proxy or an inherited `RRDCACHED_ADDRESS`,
where a read could trigger writes. The file may be behind the poller.
Use a normal Cacti handle opened in the same environment if reusing an
RRDtool pipe. The caller still owns it and closes it with `rrd_close()`.

The fetch budget is 100,000 values across all series, including RRDtool's
trailing row. For a window that might exceed this at one-second intervals
with the configured item count, Cacti first checks the file's base step
and source count. It reserves room for alignment and the trailing row.
Large requests can therefore be rejected even when the desired archive
is coarser. Cacti also checks the actual response size before parsing,
with an 8 MiB limit. Split long requests into adjacent windows.

## Errors and compatibility

Check `error` on every result. The API returns codes and leaves diagnostic
details to the underlying Cacti helpers. PHP parameter type errors still apply.

| Code | Meaning |
| --- | --- |
| `invalid_request` | Invalid ID, time window, resolution or function |
| `not_found` | No matching source |
| `access_denied` | Missing user or unauthorized or missing device |
| `wrong_collector` | Source outside this collector's scope |
| `missing_file` | No stored path or local file |
| `non_flushing_unavailable` | Cannot guarantee a diagnostic read |
| `read_failed` | Lookup, path, transport or response failed, including a cached metadata path that no longer matches |
| `limit_exceeded` | Request or response over budget |

Legacy `rrdtool_function_*()` signatures, named arguments and return shapes
are unchanged. When migrating from `rrdtool_function_fetch()`, choose a name
instead of a positional column and compare unknowns to null explicitly.

## Verification

Use `include/vendor/bin/pest --configuration=tests/phpunit.xml
tests/Unit/Core/Rrd/CactiRRDTest.php tests/Integration/CactiRRDReadTest.php`.
Native tests use `/usr/bin/rrdtool`. The Boost and permission test also needs
a disposable MySQL or MariaDB database named `rrd_read`, initialized with
`cacti.sql`. Set `CACTI_RRD_TEST_HOST` to its host and supply the `rrd`
test user's password via `MYSQL_PASSWORD`. The fixture rolls back its changes.

Run `php tests/performance/rrd_read.php` for a repeated-read comparison.
It uses SQLite, a temporary two-series file, 120 timestamps, Boost off and
one warm local pipe. The legacy loop reuses a cached path. Each API call
checks the current source and collector assignment. These timings exclude
network latency and backlog processing.
