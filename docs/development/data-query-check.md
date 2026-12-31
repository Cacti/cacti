# Data Query check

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
