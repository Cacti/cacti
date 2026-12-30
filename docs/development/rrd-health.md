# Read-only RRD diagnostics

Cacti 2.0 plugins can check one local data source with `CactiRRDHealth`.
Install the CactiRRD and CactiHealth changes first. Plugins supporting older
versions should test for all three files before requiring this one. Existing
inspection and repair tools continue to use `rrdtool_cacti_compare()`.

## Read directly

```php
require_once CACTI_PATH_LIBRARY . '/CactiRRDHealth.php';

$report = CactiRRDHealth::inspect($localDataId, $userId, ['in', 'out'], 4);
foreach ($report['series'] as $name => $sample) {
    $lastKnown[$name] = $sample['last_known'];
    $coverage[$name] = $sample['coverage'];
}
```

Pass a positive local data source ID and the authenticated viewer's ID.
A scheduled report supplies its owner's ID. Only a CLI collector job
without a user session may pass `null`. A mismatched or invalid session
returns `access_denied`. Device permissions and collector boundaries
follow CactiRRD. Remote collectors can read only their own sources.

Select up to 32 RRDtool names (empty selects all) and 2–120 intervals
(default 12). Repeated names share one result. File paths are never inputs.

All times are integer Unix seconds. `observed_at` is the observation time.
`last_update` is the file's last update even if every value was unknown.
The report compares it with the larger of the configured data source step
and poller interval. At twice this interval the file is stale. A future
timestamp gives `clock_skew`. `update_status` describes the on-disk file only.

The window is `(start, end]`. The read requests AVERAGE at the file's base
step. `step` is the observed spacing, which may differ after consolidation.
`expected` counts aligned endpoints and `observed` counts returned rows.
Both the step and expected count can be null if there are too few rows.
Each series has a reason, the time and value of its last known sample in
the window, a known count and coverage (known / expected, or null without
a denominator). No interpolation or fill occurs. A numeric zero counts.
Coverage includes a row that the next update has yet to fill.
A null last known time means no known sample in this window. It cannot
establish that the source has never reported data.

## Interpret a result

| Reason | Meaning |
|---|---|
| observed, zero | Current known data. A mixed set of known and zero readings is observed. |
| unknown | No known value, or the latest row is unknown. Check last_known for an earlier observation. A row after `last_update` counts only once the file is a full interval old. |
| stale | File update or last known endpoint at least two expected intervals old. |
| missing_series | Selected name absent from the fetch. |
| pending_writes, pending_unknown | Active Boost table has a queued row, or deferred writes are enabled and the full queue state cannot be established. |
| structure_mismatch | Review findings by component (file, ds, rra), key (name or index) and field. |
| clock_skew | File update in the future. |
| invalid_request, limit_exceeded | Invalid selection or bounded read refused. |
| definition_unavailable | Missing Cacti step, data source or archive definition. |
| missing_file, not_found, read_failed | Missing file, absent local ID or unavailable read. |
| access_denied, wrong_collector | Visibility or collector scope refused the operation. |
| non_flushing_unavailable | Storage proxy or RRDCached environment cannot guarantee a non-flushing read. |

When the next write comes more than one interval after the last update, even
a healthy source is `unknown` from the end of that interval until the write,
or `stale` once two intervals have passed.

Check the overall reason before interpreting the series. After a successful
fetch, structural mismatches take precedence over clock skew, pending
writes, stale file and per-series status. Per-series data still describes
the file as observed. `pending` is true only for a confirmed queued row,
false with deferred writes disabled and null when uncertain. Rotated
tables and in-flight batches can contain additional writes. The check
never flushes a queue, invokes tune or resize, or propagates a heartbeat.
Legacy advice and private filenames are excluded from results.

## Register a plugin check

Register this callback through the existing health_checks hook of an enabled
plugin named `sample`. The plugin supplies one configured source. The owner
and source ID form a stable check name, such as `sample.rrd_12`.

```php
function sample_health_checks(CactiHealth $health): CactiHealth {
    require_once CACTI_PATH_LIBRARY . '/CactiRRDHealth.php';
    $id = (int) read_config_option('sample_local_data_id');
    CactiRRDHealth::register($health, 'sample', $id);

    return $health;
}
```

Register the hook at plugin installation with
`api_plugin_register_hook('sample', 'health_checks', 'sample_health_checks', 'setup.php')`.
Registration checks scope before a viewer can read a cached result and
returns false for an inaccessible, invalid, duplicate or excess registration.
Keep registration small. No RRD is opened on the page. Schedule the local
`php cli/health.php --refresh` as described in [collector health](health.md).
Technical Support and the JSON command expose the same overall reason.
The worker's inactivity timeout and batch deadline may instead produce a
runner failure or skip. Only the detailed API reports individual values.

The API reads one file with at most 32 series and 128 archives. The reader
also enforces its 100,000 sample and 8 MiB reply limits. Direct calls use
Cacti's database and RRDtool timeouts (up to 60 seconds per local command).
Do not use direct calls on the page or iterate the entire installation.
The scheduled worker has a two-second inactivity limit and a ten-second
total probe budget. An absent observation or stale snapshot is separate
from the age of a series.

Run `bash tests/e2e/rrd-health/run.sh` in a disposable checkout with the
locked dependencies installed. `php tests/performance/rrd_health.php`
compares warm reads on a temporary two-series archive with Boost disabled.
