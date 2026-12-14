# Plugin request helpers

Core functions for code that plugins otherwise write themselves. A plugin that
also supports releases without them keeps a `function_exists()` fallback until
it raises its minimum Cacti version.

## Page authorization

`include/auth.php` authorizes a request by the file name of the page against
the realm that file is registered in. A file that is in no realm is refused,
even to an administrator, so a check inside the page cannot replace the
registration. Register every page the plugin serves from its install function,
and again from its upgrade function so that existing installs gain new pages:

```php
function plugin_example_install() {
	api_plugin_register_realm('example', 'example.php,example_ajax.php', __('View Example', 'example'), true);
	api_plugin_register_realm('example', 'example_admin.php', __('Manage Example', 'example'), true);
}
```

The file list is comma separated and matched on the bare file name. The last
argument grants the new realm to the administrator account and the installing
user.

When a page needs another of the plugin's realms than the one its file is in,
for example before the management actions of a page that viewers may open,
require it after including `include/auth.php`:

```php
api_plugin_require_realm('example_admin.php', 'example');
```

The realm is named by a registered file name or by its realm id. A user without
it is denied the way `include/auth.php` denies a page: an Ajax request receives
401 and a message, and any other request is redirected to
`permission_denied.php`. A realm the plugin has not registered, or one of a
disabled plugin, is refused to everyone and logged.

## Request method

Plugin hooks run for every request method. `is_post_request()` reports whether
the request is a POST. To accept only POST, call `csrf_require_post()`, which
answers any other method with 405 and an `Allow: POST` header like the core
pages that change state.

## Sort columns

`validate_store_request_vars()` and `get_order_string()` accept the page's
sortable columns, either the header array passed to `html_header_sort()` or a
list of column names:

```php
validate_store_request_vars($filters, 'sess_example', $display_text);
$sql_order = get_order_string();
```

The columns are accepted from the first request, before the table header is
drawn. A sort column that the page did not list falls back to the filter's
default, and columns whose names mark them as credentials are refused even when
listed. Without the argument, only the default and the columns of a header the
page has drawn are accepted.

## Running a program

`exec_background()` accepts an array of arguments and quotes each element with
`cacti_escapeshellarg()`. A string of arguments keeps its existing handling.

`cacti_exec_argv()` runs a program from an argument list without a shell and
waits for it:

```php
$result = cacti_exec_argv(array($rrdtool, 'info', $path), 30);

if ($result['exit_code'] === 0) {
	$lines = explode("\n", $result['stdout']);
}
```

It returns `exit_code`, `stdout`, `stderr`, `timed_out` and `truncated`.
`exit_code` is -1 when the program could not be started, was killed at the
timeout or ended on a signal. Each output stream keeps at most 1 MiB unless the
fourth argument sets another limit; the rest is read and discarded. On Linux
with `setsid` installed a timeout kills the program and every process it
started. On Windows no `cmd.exe` is involved, except that a `.bat` or `.cmd`
program is always run by `cmd.exe` and must not be given untrusted arguments.
