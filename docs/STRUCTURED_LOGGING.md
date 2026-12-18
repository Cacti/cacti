# Structured logging

Cacti can mirror file-log events to a local UTF-8 JSON Lines stream for a log
collector. This implements the local output part of [#5852](https://github.com/Cacti/cacti/issues/5852).
The mirror is off by default. Cacti keeps its existing text file, log viewer,
syslog settings and CLI output. There are no new database settings or outbound
connections.

## Enable on one poller

1. Run the normal Composer install from the lock file to refresh autoloading.
2. Create a dedicated directory on a local filesystem outside the application,
   document root and text log directory. Use its canonical absolute path without
   a trailing slash. Keep its parents protected from untrusted writers.
   On Unix, use mode 0700 and the effective account of the Cacti process.
   Unix ownership checks require the PHP POSIX extension. New files use 0600.
   Windows administrators must restrict access using filesystem ACLs.
3. Add the following line to `include/config.php` on the emitting server.

   ```php
   $config['log_json_dir'] = '/var/log/cacti-json';
   ```

4. Select file logging or file plus syslog. Restart long-running workers.
   Trigger a poll and check for `cacti.jsonl`. Syslog-only, disabled and
   verbosity-filtered events do not produce copies. Logging before Composer
   loads continues through the legacy path.

When the web server and poller run as different Unix accounts, use separate
private directories per account. Each needs its own rotation policy. The
maintenance process rotates only the directory it can access and is configured
to use. The mirror rejects links, shared hard links, group-writable paths
and permissions granted to other users outside the owning group.

Processes take turns to write. An event is left out of the mirror, but not out of
the text log, when the file stays locked for a tenth of a second. For the next ten
seconds, the process waits only a thousandth of a second for each event. PHP's
error log reports how many writes failed in that process.

## Read and forward events

For a smoke test, run this as an account with read access.

```sh
tail -n 0 -F /var/log/cacti-json/cacti.jsonl | jq -c 'select(.schema_version == 1)'
```

For continuous collection, configure a local file collector to read one JSON
object per line, follow renames and persist offsets outside the log directory.
For example, a Fluent Bit input using its JSON parser can be set up as follows.
Create a writable state directory for the collector and use your existing
output configuration. Verify restart and rotation behavior before rollout.

```ini
[INPUT]
    Name            tail
    Tag             cacti.events
    Path            /var/log/cacti-json/cacti.jsonl
    Parser          json
    DB              /var/lib/fluent-bit/cacti-offsets.db
    Read_from_Head  On
    Buffer_Max_Size 128k
```

### Schema version 1

```json
{"schema_version":1,"timestamp":"2026-12-13T21:04:15.234Z","severity":"warning","app":"POLLER","hostname":"collector-02","message":"Device[42] missed its polling window","poller_id":2,"device_ids":[42],"metadata":{"duration_ms":3150}}
```

Every record has a schema version, UTC timestamp, severity, application and
message. The hostname and poller ID identify the emitter when available.
Legacy ERROR, WARNING, STATS and NOTICE markers follow syslog precedence.
STATS also sets `category` to `stats`. Other messages default to info.
The PSR-3 adapter preserves all eight levels. Debug uses Cacti's debug
verbosity threshold and other levels use the low threshold.

```php
$logger = new \Cacti\Logging\Logger('POLLER');
$logger->warning('Device[{device_id}] missed its polling window', [
    'device_id' => 42,
    'duration_ms' => 3150,
]);
```

Explicit IDs take precedence over Device, DS, DQ, Graph and Poller tags.
Lists are limited to 32 entries each. Messages are capped at 8192 bytes
before JSON escaping and application names at 128. Clipped records carry
`truncated: true`. Invalid UTF-8 becomes the replacement character.

Only numeric IDs and the numeric metrics `duration_ms`, `count`, `attempt`,
`exit_code`, `status_code`, `rows` and `bytes` support placeholder expansion.
Legacy arrays may supply `message`, `severity` or `level`, IDs and metrics.
Arrays without a string message use a generic label. Arbitrary context and
exception traces are omitted. Recognized sensitive text is replaced with
`[redacted]`. Never put credentials, SQL arguments or request bodies in
log messages. Free text can evade pattern matching, and legacy text logging
still receives the original legacy input.

## Rotation, troubleshooting and rollback

Cacti's built-in rotation renames the stream to `cacti.jsonl-YYYYMMDD` with
a numeric suffix on collisions. Retention follows the maintenance setting.
Zero disables expiry. External rotation sites should leave built-in rotation
disabled, coordinate renames using the exclusive `cacti.jsonl.lock` lock,
and let the next event recreate the file. Leave the lock file in place.

The mirror is best effort. A busy lock, missing directory, unsafe file or
failed write can cost an event. Check the PHP error log for a generic warning
limited to one per minute per running PHP context. The in-memory
`Cacti\Logging\Dispatcher::dropped()` counter includes failed rotations and
resets with the process or request. Monitor disk space and poll durations.
Do not rely on this stream for guaranteed audit delivery.

To roll back, remove the setting, restart workers, confirm that the normal log
continues and stop the collector. Existing JSON files remain on disk for the
operator to retain or purge.
