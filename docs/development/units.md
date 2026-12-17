# Display measurements in Cacti 2.0

Use `CactiUnits` after Cacti bootstrap and after checking access to the
underlying data. It accepts a single measurement and returns plain text.
For example, a plugin can label a rate without changing the value it sends
to an API or RRDtool.

```php
require_once CACTI_PATH_LIBRARY . '/CactiUnits.php';

$sample = ['inbound' => '2500000000', 'capacity' => 1073741824];
$rate   = CactiUnits::format($sample['inbound'], 'bit/s', 2, 'SI');
$size   = CactiUnits::format($sample['capacity'], 'B', 2, 'IEC');

print html_escape($rate) . ' / ' . html_escape($size);
```

The English result is `2.5 Gbit/s / 1 GiB`. The decimal marks follow
`number_format_i18n()` and the active Cacti locale. Escape the returned
label for the output context. Use the original sample for sorting and
calculation.

## Format a sample

`CactiUnits::format(mixed $value, string $unit, int $precision, string $scale): string`
requires all four arguments. Unit symbols and scale names are case sensitive.

| Input unit | Measurement | Scaling |
| --- | --- | --- |
| `B` | Bytes | SI or IEC |
| `B/s` | Bytes per second | SI or IEC |
| `bit/s` | Bits per second | SI or IEC |
| `s`, `ms`, `us` | Seconds, milliseconds, microseconds (µs) | SI, fixed input unit |
| `%` | Percentage points, e.g. 75 means 75 % | SI, fixed input unit |

SI advances at powers of 1000 from k through Y. IEC advances at powers
of 1024 from Ki through Yi. Values beyond the last prefix stay in that
unit. The precision is 0 through 9 decimal places. Halfway cases round
away from zero. If rounding would reach the next prefix, the formatter
rescales the original reading before rounding. ICU omits insignificant
trailing zeros. The standard Cacti fallback uses fixed decimal places.

The helper accepts integers, floats and numeric strings, including zero.
It uses floating point for display. Non-numeric or non-finite samples
(including null, false, U and NaN) return the localized Unknown label.
Invalid units, scales, combinations or precision throw
`InvalidArgumentException` even for an unknown sample.

The helper reads no device or collector data, makes no authorization
decisions and performs at most eight prefix conversions per sample.
It changes no settings or stored data. Device Template Archives now
labels the byte length with SI units. Existing callers of
`boost_file_size_display()` and `utility_get_formatted_bytes()` retain
their original behavior. Migrate only at a display boundary where the
input units and desired labels are known.
