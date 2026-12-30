# Read RRD samples for a report

`CactiRRDBulk` uses the Cacti 2.0 single-source reader from #9855. A batch
shares one time window, consolidation function and resolution. Iterate the
results so memory use stays independent of the total volume of samples.

## Plugin example

After Cacti bootstrap, check the plugin realm and any graph-specific
permissions. Supply local data source IDs for the current viewer. This
example returns one inbound mean per readable source and keeps errors
alongside the other results.

```php
require_once CACTI_PATH_LIBRARY . '/CactiRRDBulk.php';

function interface_means(array $ids, ?int $userId, int $end): array {
    $report = [];
    $batch = CactiRRDBulk::fetchMany($ids, $userId, $end - 360, $end,
        resolution: 60, flush: false, timeout_ms: 5000);

    foreach ($batch as $id => $read) {
        if ($read->error !== null) {
            $report[$id] = ['error' => $read->error];
            continue;
        }

        $known = array_filter($read->series['in'] ?? [], static fn ($v) => $v !== null);
        $report[$id] = ['mean' => $known ? array_sum($known) / count($known) : null];
    }

    return $report;
}
```

## Input and results

`CactiRRDBulk::fetchMany(array $local_data_ids, ?int $user_id, int $start_time, int $end_time,
int $resolution = 0, string $cf = 'AVERAGE', bool $flush = true,
int $timeout_ms = 30000, ?callable $cancelled = null): Generator` yields
`CactiRRDFetchResult` objects keyed by integer local ID. The first occurrence
sets the order. Later duplicates do no work. Empty input yields no results.

The [single-source contract](rrd-read-api.md) applies, including the
exclusive start and inclusive end in Unix seconds. Specify the desired
step in seconds or zero for profile selection. Check the returned step
for the actual resolution. The consolidation function can be `AVERAGE`,
`MIN`, `MAX` or `LAST`. Unknowns remain null, zeros remain numeric and
errors on one file leave other results available.

The caller supplies at most 10,000 IDs before deduplication. Extra entries
throw `LengthException`. Non-integer IDs or a budget outside 1 through
120,000 milliseconds throw `InvalidArgumentException`. Invalid windows,
consolidation functions, resolutions and nonpositive IDs return the
single reader's `invalid_request` result. PHP argument type checks apply.

## Caller scope and storage

Pass the authenticated viewer's ID or the owner ID of a scheduled report.
Only a CLI collector job without a user session may pass `null`. A batch
captures the session on creation and denies a mismatched or invalid user.
User-scoped requests use Cacti's device permission
query for the hosts in each chunk. Remote collectors remain restricted to
their own devices. Source identities and permissions are snapshots of up
to 64 IDs at a time. The next batch checks them again. A session change
stops the current batch. No sample cache survives a request or crosses
users, options or collectors.

By default the reader can process pending Boost writes per authorized ID.
This can add database work and a separate temporary process even when the
fetch pipe is reused. Pass `flush: false` for diagnostics. Such reads leave
pending writes alone and can see older samples. They decline storage where
a read could force writes, including an RRDproxy or inherited RRDCached
address. The existing poller write path and single-source API are unchanged.

## Time and resource limits

Reads are serial. A batch holds one reusable fetch connection and applies
the single-source limits of 100,000 values and 8 MiB per reply. A profile
lookup is shared within the time window. The consumer controls how many
results it keeps. Avoid collecting large responses into a single array.

The elapsed budget starts on first iteration. Time spent by the caller
between results counts toward it. The local fetch process gets the smaller
of 60 seconds and the remaining budget. Cacti's transport has a 100 ms
minimum and polls at 200 ms intervals. Database calls, file metadata,
Boost processing, proxy connection setup and cleanup retain their native
timeouts. The proxy uses a ten-second timeout per socket operation. The
budget limits scheduling and local fetch waits. It cannot interrupt an
in-progress database operation, synchronous Boost update or caller callback.

Pass a short callback returning true to cancel before the next source.
The batch releases its pipe before yielding stopped results. An exception
from the callback propagates after cleanup. Results already yielded remain
valid. Additional per-source errors are

| Code | Meaning |
| --- | --- |
| `timeout` | The current read failed after the budget ran out. A read that finishes late keeps its result |
| `deadline_exceeded` | The budget expired before this ID could start |
| `cancelled` | The caller cancelled the batch |
| `context_changed` | The session user changed |

A completed generator closes its connection. Breaking a loop over a
temporary generator releases it when the loop ends. When stopping early
with a named generator, use `unset($batch)` in a `finally` block to release
the last reference immediately. Use the callback to receive statuses for
the remaining IDs.

## Verify locally

Run `include/vendor/bin/pest --configuration=tests/phpunit.xml
tests/Unit/Core/Rrd/CactiRRDBulkTest.php
tests/integration/CactiRRDBulkTest.php`. Install RRDtool at
`/usr/bin/rrdtool` and use the disposable database setup in the
[single-source test guide](rrd-read-api.md#verification) for the policy
and Boost test.

Run `php tests/performance/rrd_bulk.php` in a Linux checkout with the test
dependencies. The harness creates and warms 10,000 independent copies of
the same two-series archive. It compares serialized result digests, opens
one pipe per traversal for each reader, counts actual process starts and
reports wall time, per-result latency, peak PHP memory, SQL statements,
stream counts and errors. Each local run uses the same SQLite source
metadata, a six-minute window, an explicit 60-second step and no Boost.
The single-ID case includes startup. The harness excludes remote storage,
production database latency and pending-write processing.
