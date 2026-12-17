# Statistics from retrieved RRD samples

Use `CactiRRDStatistics` in Cacti 2.0 reports, plugins or CLI jobs after
retrieving data in the correct user and collector context. It only computes
on the samples you pass in. Authorization, collector selection, deferred
writes and the choice of archive belong to the caller's read operation.

## Summarize samples already in memory

The statistics API works independently of the RRD reader. For example,
a plugin with three one-minute samples can calculate the median and p95
without fetching the data again.

```php
require_once CACTI_PATH_LIBRARY . '/CactiRRDStatistics.php';

$stats = CactiRRDStatistics::summarize(
    [60 => 0.0, 120 => null, 180 => 6.0], 60, 0, 180, [50, 95]
);
// The median is 3.0, the p95 is 6.0 and coverage is 2/3.
```

## Report combined interface traffic

This example also requires the CactiRRD reader from [PR #9871](https://github.com/Cacti/cacti/pull/9871)
for #9855. Use it once both APIs are installed. After the usual Cacti
bootstrap and plugin realm check, pass the authenticated user's ID from
the trusted session and a local data source ID with items named `in` and
`out`. Both items must use the same units and consolidation function.
The reader checks device access for that user.

```php
require_once CACTI_PATH_LIBRARY . '/CactiRRD.php';
require_once CACTI_PATH_LIBRARY . '/CactiRRDStatistics.php';

function interface_statistics(int $id, int $user_id, int $end): array {
    $start = $end - 3600;
    $read = CactiRRD::fetch($id, $user_id, $start, $end, resolution: 60);

    if ($read->error !== null) {
        return ['error' => $read->error];
    }

    if ($read->step === null || !isset($read->series['in'], $read->series['out'])) {
        return ['error' => 'insufficient_data'];
    }

    $in = CactiRRDStatistics::summarize(
        $read->series['in'], $read->step, $start, $end, [50, 95]
    );
    $both = CactiRRDStatistics::summarizeSum([
        ['step' => $read->step, 'samples' => $read->series['in']],
        ['step' => $read->step, 'samples' => $read->series['out']],
    ], $start, $end);

    return [
        'inbound_median' => $in->median,
        'inbound_p95' => $in->percentiles[95],
        'combined_p95' => $both->percentiles[95],
        'combined_coverage' => $both->coverage,
    ];
}
```

The function makes one fetch. To reuse another authorized reader, supply the
same timestamp maps. Convert legacy numeric strings to numbers and unknowns
to null first. Existing graph variables and exports need no migration.

## Windows and gaps

`CactiRRDStatistics::summarize(array $samples, ?int $step, int $start_time,
int $end_time, array $percentiles = [95])` returns a readonly
`CactiRRDStatistics` object. Keys are nonnegative integer Unix seconds.
Values are finite floats, integers or null. A timestamp ends an interval.
Pass the actual step in seconds. Rows must align to multiples of that step
since the Unix epoch. When the interval is unknown, pass null for a series
with zero or one row.

`CactiRRDStatistics::summarizeSum(array $series, int $start_time, int $end_time,
array $percentiles = [95])` returns the same result type. Each series has
a `samples` map and a known positive integer `step`. All steps must match.
A timestamp is observed only if every contributor has an entry. An explicit
null in any entry makes the total unknown. This strict policy avoids counting
partial totals as complete traffic. Legacy graph totals can use available
contributors during gaps. Compare totals on matching complete series.

Both operations include endpoints in `(start_time, end_time]` and validate
all supplied samples, even outside that window. The start must be nonnegative
and the end strictly later. No resampling, interpolation or padding occurs.

| Field | Meaning |
| --- | --- |
| `expected` | Count of aligned endpoints, or null if the step is unknown |
| `observed` | Count of returned timestamps, including explicit unknowns |
| `known` | Count of numeric observations, including zero |
| `coverage` | Known divided by expected, or null when expected is zero or unknown |
| `minimum`, `maximum`, `mean` | Smallest, largest and arithmetic mean of known samples |
| `median` | Middle value or mean of the two middle values |
| `stddev` | Population standard deviation, using the number of known samples as divisor |
| `percentiles` | Values keyed by requested integer rank |

With no known samples all numeric statistics and requested percentile values
are null. An entirely zero series returns zeros. One known sample has zero
standard deviation. No display rounding or unit conversion is applied.
Calculations use ordinary floating-point arithmetic like the graph helpers.
Adding a small sample to a very large value can lose precision, particularly
when positive and negative values nearly cancel.

## Ranking and interpretation

Use up to 99 integer percentiles in the range 1 through 99. Repeated ranks
share a result. An empty list omits percentiles. The shared
`cacti_percentile_index()` helper selects the one-based ascending rank
`round(known * p / 100)`, clamped to the available samples, with halves
rounded up. There is no interpolation. For the values 1 through 20, p50 is
10 and the median is 10.5.

Sum before ranking. If two series each have 19 zeros and one spike in
different intervals, the two individual p95 values are both zero. With
spikes of 50 and 100, the combined p95 is 50.

These are statistics of consolidated archive values. Averages can hide raw
peaks. Coverage describes usable archive intervals and cannot determine how
many underlying polls succeeded.

## Limits and errors

The budget is 100,000 input samples in total, including unknowns and rows
outside the window. A sum takes 2 to 128 series. Memory depends on the
supplied rows, even for long sparse windows. The known values are sorted once.
Invalid data or incompatible intervals throw `InvalidArgumentException`.
Exceeding sample or series limits throws `LengthException`. Non-finite
arithmetic throws `OverflowException`. PHP argument type checks still apply.

Run `include/vendor/bin/pest --configuration=tests/phpunit.xml
tests/Unit/Core/Rrd/CactiRRDStatisticsTest.php
tests/Integration/CactiRRDStatisticsTest.php`. The integration test uses
`/usr/bin/rrdtool` and the percentile substitution shared by graph legends
and export metadata. Run `php tests/performance/rrd_statistics.php` for an
in-memory comparison. The legacy graph calculation also computes individual
and maximum series. The API sum computes only the requested total.
