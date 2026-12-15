# Display dates and times in Cacti 2.0

Use the helpers after Cacti bootstrap. Pass Unix seconds, including zero for the
epoch. Keep the original timestamp for sorting, scheduling and storage. Database
columns, logs, API fields and RRDtool expressions keep their existing formats.

## Plugin example

A table can show the viewer's preferred date and time while keeping the raw
value for sorting. Escape the display value at the HTML boundary.

```php
$lastRun = (int) $row['last_run'];
print '<td data-order="' . $lastRun . '">' . html_escape(cacti_datetime($lastRun)) . '</td>';
```

Test for a missing value before casting it if the field can also mean “never”.
If a plugin supports older Cacti releases, use `function_exists('cacti_datetime')`
and fall back to `date(CACTI_DATE_TIME_FORMAT, $lastRun)`.

## Choosing a display

| Call | Result |
| --- | --- |
| `cacti_date($timestamp)` | Configured date only |
| `cacti_time($timestamp)` | 24-hour time with seconds |
| `cacti_datetime($timestamp)` | Date and time |
| `cacti_date_format($timestamp, 'long')` | Weekday, configured field order with full month name, and time |
| `cacti_date_format($timestamp, 'Y-m-d H:i P', 'Asia/Kathmandu')` | Custom PHP pattern in an explicit zone |
| `cacti_timezone()` | Resolved PHP DateTimeZone |
| `cacti_now()` | Current Unix second from the Cacti clock |
| `cacti_duration(61)` | Compact uptime, e.g. `1m:1s`. Nonpositive durations display as `0s` |
| `cacti_time_ago($timestamp, now: $now)` | Translated past or future label. Omit `now` to use the clock |

The format names `short` and `medium` mean date only and date with time.
Other than those names and `long`, pass a PHP date pattern. The four name
tokens `D`, `l`, `M` and `F` follow the active Cacti locale. For example,
`cacti_date_format(0, 'l F', 'UTC', 'fr-FR')` returns `jeudi janvier`.
Escape literal letters as in PHP. Existing `__date()` callers keep gettext
pattern and domain translations.

## Preferences and timezones

Interactive views use the signed-in user's date settings, then site defaults.
CLI jobs and pollers use the site. Pass `user: false` for site dates and times
in a web request, for example `cacti_datetime($timestamp, user: false)`.
To fix the language as well, pass a locale to `cacti_date_format()`.

An explicit IANA identifier or DateTimeZone takes precedence. Invalid explicit
names raise PHP's DateInvalidTimeZoneException. When both client timezone
settings are enabled, the browser cookie supplies a fixed offset in minutes
east of UTC. It cannot identify daylight-saving transitions. Pass a named zone
such as `America/New_York` when historical or future offsets matter.
Formatting leaves PHP and process timezone settings alone.

`date_time_format()` and `reports_date_time_format()` still return PHP patterns
for the site. Graph legends use viewer preferences with native PHP names.
All six field orders accept hyphen, slash or dot. Missing site settings default
to `Y-m-d H:i:s`. Unknown format IDs use year, numeric month and day. Unknown
separator IDs use slash. Zero is a valid ID for both fields.

The resolver uses Cacti's existing settings caches. It retains one timezone
and at most one locale's weekday and month labels. For a table that needs the
same native pattern on every row, resolve `CactiDate::pattern(user: true)`
and `cacti_timezone()` once and pass them to `CactiDate::display()` in the loop.
