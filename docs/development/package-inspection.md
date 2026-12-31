# Package inspection API

`CactiPackage` (`lib/CactiPackage.php`) reads a Cacti Package (`.xml.gz`) without importing it. It uses the import's own reader, so it accepts and refuses what an import does.

It requires Cacti develop and PHP 8.3 or later. Cacti does not load the file on every page: require it where it is used.

```php
require_once(CACTI_PATH_LIBRARY . '/CactiPackage.php');

$package = CactiPackage::inspect($path);

if ($package->error === null) {
	print $package->name . ' ' . $package->version;
}
```

From the command line:

```console
php cli/import_package.php --verify --filename=package.xml.gz
```

## Inspecting

`inspect()` returns a `CactiPackageInspectResult` with `name`, `author`, `version`, and `files`: the `type`, `sha256`, `size` and `signed` state of each file by name. `error` is `null` or one of these codes:

| Error | Meaning |
|---|---|
| `unreadable` | The file is missing, damaged or past the import's size limit. |
| `not_a_package` | The contents are not a Cacti Package. |
| `weak_key` | The Package key is below the import's minimum. |
| `bad_signature` | The Package was changed after it was signed. |
| `bad_file_signature` | A file does not match its signature. Its `signed` is `false`. |
| `untrusted_key` | The Package is intact, but this Cacti does not trust its key. |

The Package is described for the last two codes as well. Treat that description as the author's claim until the key is trusted.

## Comparing

`compareWithInstalled()` returns a `CactiPackageCompareResult` that lists the scripts and resource files as `identical`, `different`, `missing` or `refused`. It uses the import's own rule, `import_package_file_destination()`, so `refused` lists the files an import would not write: names that lead outside the `scripts` and `resource` directories, and symbolic links. The type a file claims does not matter, except that a file elsewhere which does not claim to be a template is refused as well.

A difference is not an error. The Packages shipped with Cacti can carry older copies of shared scripts, and the installer keeps the newer ones.

A caller that needs both results passes the inspection to `compareInspected($package, $base)`, which compares the same files without reading the Package again. `cli/import_package.php --verify` does this, and removes control, bidi and zero-width characters from the name, author, version and file names before it prints them, as they come from the Package.
