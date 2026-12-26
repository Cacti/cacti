# Reading one SNMP value with a Device row

`cacti_snmp_get_from_host()` (`lib/snmp.php`) reads one value with the settings of a device row:

```php
$value = cacti_snmp_get_from_host($host, '.1.3.6.1.2.1.1.3.0');
```

It returns `U` when the request fails, as `cacti_snmp_get()` does. Select `hostname` and all `snmp_*` columns, including `snmp_retries`. Without the hostname, community or version the request fails; any other missing column falls back to the default of `cacti_snmp_get()`. For several reads from one Device, open a session with `cacti_snmp_session_from_host()` instead. Both use the Device's `snmp_retries`; a session falls back to `ping_retries` for a row that does not select `snmp_retries`.

`cacti_snmp_get()` takes these settings as separate arguments in a fixed order. Leaving one out gives every later argument the wrong value, which is how `query_snmp_host()` came to pass a field's `<output_format>` as the engine ID.
