# Validating Cacti edit forms

On the 2.0 development branch, a field with `'validate' => []` opts into
submission handling. Other fields keep their existing renderer and save path.
Load `lib/CactiForm.php` after the Cacti bootstrap. Use the same definitions
when displaying and saving the form. The builder is immutable.

## Reuse a group and extend a named form

A plugin can expose a filter with the existing hook API. For example, the
`probe` plugin shares an enabled checkbox between editors and passes the
editor name to extensions.

```php
require_once CACTI_PATH_LIBRARY . '/CactiForm.php';

$group = [
    'enabled' => [
        'method'        => 'checkbox',
        'friendly_name' => __('Enabled', 'probe'),
        'value'         => '|arg1:enabled|',
        'validate'      => [],
    ],
];

$definition = api_plugin_hook_function('probe_form_fields', [
    'name'   => 'probe',
    'fields' => $group,
]);
$form = (new CactiForm($definition['fields']))->named('probe');
```

During installation the extension calls
`api_plugin_register_hook('example', 'probe_form_fields', 'example_form_fields', 'setup.php')`.
In its setup.php it defines the callback shown below. The integration suite
runs the [example callback](../../tests/Fixtures/Core/CactiFormPlugin.php)
through Cacti's hook dispatcher with two editor names.

```php
function example_form_fields(array $form) : array {
    if ($form['name'] === 'probe') {
        $form['fields']['retries'] = [
            'method'        => 'textbox',
            'friendly_name' => __('Retries', 'example'),
            'description'   => __('Retry count for active probes.', 'example'),
            'value'         => '|arg1:retries|',
            'max_length'    => 2,
            'validate'      => [
                'type'     => 'integer',
                'min'      => 0,
                'max'      => 10,
                'required' => true,
                'when'     => ['enabled' => ['on']],
            ],
        ];
    }

    return $form;
}
```

The owner renders with `$form->withValues($row)->withoutFormTag()->render()`
inside its normal `form_start()` and `form_save_button()` calls. On the save
route, check permissions for the record, collector and fields, then use the
following pattern.

```php
csrf_require_post();
$result = $form->submit();

if ($result->error !== null) {
    raise_message(3);
    header('Location: probe.php?action=edit');
    exit;
}

$enabled = $result->values['enabled'];
if (isset($result->values['retries'])) {
    $retries = (int) $result->values['retries'];
}
```

An absent extension leaves the original group intact. The caller owns the
list of writable columns, persistence, redirects and any further domain
checks. An inactive field is absent from the result, so the caller can leave
its stored value alone. Never treat an ID, a hidden field or a control's
visibility as authorization. The class makes no database calls to validate
values. Rendering a callback still uses the existing lookup helper.

## Submission contract

`submit(?array $input = null)` returns a `CactiFormResult`.

| Property | Meaning |
|---|---|
| `error` | `null` when every active field is valid, otherwise `invalid_request`. |
| `messages` | The first reason each invalid active field was refused, keyed by field name. Translated and not escaped. |
| `values` | The valid values as strings, keyed by field name, including numeric text and zero. |

Check `error` before saving; `values` is incomplete when it is set. Explicit arrays make no changes to the request or
session. For example, the extended form accepts
`$form->submit(['enabled' => 'on', 'retries' => '0'])` and rejects 11 retries.

With no argument, Cacti reads its request through `gnrv()`. A named form
retains the submitted fields and errors after validation fails, including
those without `validate` rules, so that a correction does not lose other
edits. Passwords, private keys and secrets are never retained. The next
matching render consumes that state from the existing field-values session
area. Use a stable name per record, such as `site-17`. The regular footer
clears the area. The renderer links labels, help and keyboard-focusable
errors to the corresponding control and preserves deliberate blank values.
Keep credentials and other sensitive fields outside this API. Password,
masked and secret controls cannot opt in.

| Definition | Meaning |
|---|---|
| `method` | Supported controls are `textbox`, `textarea`, `checkbox`, `drop_array` and `drop_callback`. Array selectors check their option keys. The owner validates callback IDs and access. |
| `required` | Boolean, default false. A missing, empty or whitespace-only value fails when required. An optional empty field returns the empty string. |
| `type` | `string` by default, `integer` for signed digits or `number` for signed digits with an optional decimal fraction. Use a period as the decimal separator. Arrays, objects and booleans are invalid. Integer inputs become strings. Null is treated as absent. |
| `min`, `max` | Optional inclusive PHP numeric comparisons. |
| `scale` | Optional maximum number of decimal places for `number`. Sites accepts ten, the precision stored for coordinates. |
| `when` | Map each unconditional validated selector to a nonempty list of matching strings. All selectors must match. Inactive fields are ignored even if posted. An active unchecked checkbox returns the empty string, a checked one returns `on`. |
| `max_length` | Existing field key outside `validate`. Limits submitted text and redisplayed invalid text in characters. The fallback limit is 65,535. Choose a limit appropriate to the storage column. |

Invalid definitions throw `InvalidArgumentException` during construction.
With JavaScript, the existing skin initializer updates visibility on selector
changes. Without it all controls remain available and the server applies the
same rules. Sites shows a full migration. Devices opts in selected fields,
including the SNMP port, timeout, v3 username and context. Unmigrated controls such as the site selector keep their legacy behavior. With SNMP disabled the editor reads the two stored values on an existing Device or uses configured defaults for a new Device. The page still calls `api_device_save()`.

## Verification

Run `include/vendor/bin/pest --configuration=tests/phpunit-form-coverage.xml --coverage --min=100`
with a coverage driver. For browser verification use a fresh, disposable
Cacti installation and the Playwright setup in tests/e2e. Supply the local
fixture's `CACTI_BASE_URL` and `ADMIN_PASS` through the environment. Run
`CACTI_FORM_TEST_DISPOSABLE=1 node tests/e2e/cacti-form-browser.mjs`.
The script creates Sites, Devices and legacy CDEFs, checks rejected edits,
corrects them and reloads records with JavaScript enabled and disabled for
each bundled theme. Pass theme names as arguments for a targeted run.
Discard the fixture database after the run.
