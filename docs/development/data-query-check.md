# Data Query check and SNMP reads

## Checking a Data Query

`CactiDataQuery::validate()` (`lib/CactiDataQuery.php`) looks for missing or wrong elements of a Data Query XML file that discovery and the poller need. It sends no SNMP request and runs no script. The Data Query edit page shows what it finds.

Cacti does not load the file on every page: require it where it is used.

```php
require_once(CACTI_PATH_LIBRARY . '/CactiDataQuery.php');

$result = CactiDataQuery::validate(get_data_query_array($snmp_query_id));

foreach ($result->messages as $message) {
	print html_escape($message);
}
```

For a file that is not installed, pass `xml2array(file_get_contents($file))`.

| Error | Meaning |
|---|---|
| `null` | The check found nothing. |
| `not_a_data_query` | The file could not be read as a Data Query with fields. |
| `invalid` | At least one element is missing or wrong. |

`messages` gives each reason, translated and not escaped for HTML.

The check does not compare the Data Query with its Graph Templates, and it cannot tell whether a Device answers an OID. It does not know whether a script is run by the script server, so it does not ask for `script_function`.

## Reading one SNMP value

`cacti_snmp_get_from_host()` (`lib/snmp.php`) reads one value with the settings of a device row:

```php
$value = cacti_snmp_get_from_host($host, '.1.3.6.1.2.1.1.3.0');
```

It returns `U` when the request fails, as `cacti_snmp_get()` does. Select `hostname` and all `snmp_*` columns. Without the hostname, community or version the request fails; any other missing column falls back to the default of `cacti_snmp_get()`. For several reads from one Device, open a session with `cacti_snmp_session_from_host()` instead.
