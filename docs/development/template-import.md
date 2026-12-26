# Template import API

`CactiTemplate` (`lib/CactiTemplate.php`) previews and imports Cacti template XML. The Import Templates page and `cli/import_template.php` use it, and plugins that ship templates can use it instead of calling `import_xml_data()` with global variables.

It requires Cacti develop and PHP 8.3 or later. Cacti does not load the file on every page: require it where it is used.

```php
require_once(CACTI_PATH_LIBRARY . '/CactiTemplate.php');

$result = CactiTemplate::import(file_get_contents($file));

if ($result->error !== null) {
	cacti_log('ERROR: Template import: ' . $result->error . ' ' . implode(' ', $result->messages), false, 'MYPLUGIN');
}
```

`previewImport()` takes the same arguments as `import()` and saves none of the objects in the file.

## The result

Both methods return a `CactiTemplateImportResult`:

| Property | Meaning |
|---|---|
| `preview` | Whether this was a preview. |
| `error` | `null`, or one of the codes below. |
| `objects` | One entry per object: `type`, `hash`, `name`, `status` (`new`, `updated`, `unchanged`, or `damaged` for a CDEF with an item that cannot be read), `failed`, and `unmet`, the hashes it needs that are not in the database and were not read before it. With `$hashes`, that includes objects in the file that were not selected. |
| `files` | Script and resource files the objects name, with whether each was found. |
| `messages` | Translated reasons for a refusal, ready to show. |

| Error | Meaning |
|---|---|
| `empty_document` | There is no XML to read. |
| `no_profile` | The Data Source Profile does not exist. |
| `rejected` | The importer refused the file. `messages` says why when the importer gave a reason. |
| `object_failed` | At least one object could not be saved; its `failed` is `true`. |

## What the caller must do

- Check that the user may import templates. The class does not check permissions.
- Treat a failed import as partly done. The importer saves one object after another, so objects saved before the failure stay. Objects are matched by hash, so running the import again updates them. The exception is `$import_as_new`, which adds the Data Source Profiles again on every run.
