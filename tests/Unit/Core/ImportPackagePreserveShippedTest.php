<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 |                                                                         |
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 | as published by the Free Software Foundation; either version 2          |
 | of the License, or (at your option) any later version.                  |
 |                                                                         |
 | This program is distributed in the hope that it will be useful,         |
 | but WITHOUT ANY WARRANTY; without even the implied warranty of          |
 | MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the           |
 | GNU General Public License for more details.                            |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

test('import_package preserves existing shipped scripts/resources on bundled and installer imports (#8783)', function () : void {
	$importFile = var_export(dirname(__DIR__, 3) . '/lib/import.php', true);
	$runner     = sys_get_temp_dir() . '/cacti-import-preserve-' . getmypid() . '-' . bin2hex(random_bytes(4)) . '.php';

	file_put_contents($runner, <<<PHP
<?php
const POLLER_VERBOSITY_LOW    = 1;
const POLLER_VERBOSITY_MEDIUM = 2;

function cacti_sizeof(\$v) { return is_array(\$v) ? count(\$v) : 0; }
function cacti_log(\$m, \$o = false, \$f = '', \$l = 0) {}
function __(\$t, ...\$a) { return \$t; }

\$root = sys_get_temp_dir() . '/cacti-8783-tree-' . getmypid() . '-' . bin2hex(random_bytes(4));
mkdir(\$root . '/install/templates', 0700, true);
mkdir(\$root . '/install/templates-extra', 0700, true);
mkdir(\$root . '/resource/snmp_queries', 0700, true);
mkdir(\$root . '/scripts', 0700, true);

\$bundledPkg  = \$root . '/install/templates/Windows_Device.xml.gz';
\$siblingPkg  = \$root . '/install/templates-extra/External.xml.gz';
\$externalPkg = \$root . '/External.xml.gz';
file_put_contents(\$bundledPkg, 'stub');
file_put_contents(\$siblingPkg, 'stub');
file_put_contents(\$externalPkg, 'stub');

\$shippedInterface = \$root . '/resource/snmp_queries/interface.xml';
\$newScript        = \$root . '/scripts/new_helper.php';
file_put_contents(\$shippedInterface, '<shipped-new/>');

\$key = openssl_pkey_new(array('private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA));
\$pub = openssl_pkey_get_details(\$key)['key'];

\$sign = static function (string \$data) use (\$key) : string {
	openssl_sign(\$data, \$sig, \$key, OPENSSL_ALGO_SHA256);
	return base64_encode(\$sig);
};

\$GLOBALS['pkg_pub']  = \$pub;
\$GLOBALS['pkg_data'] = array(
	'info'  => array('name' => 'Test'),
	'files' => array(
		'file' => array(
			array('name' => 'resource/snmp_queries/interface.xml', 'data' => base64_encode('<stale-2025/>'), 'filesignature' => \$sign('<stale-2025/>')),
			array('name' => 'scripts/new_helper.php', 'data' => base64_encode('<?php // new'), 'filesignature' => \$sign('<?php // new')),
			array('name' => 'template.xml', 'data' => base64_encode('<cacti/>'), 'filesignature' => \$sign('<cacti/>')),
		),
	),
);

function import_read_package_data(\$xmlfile, &\$public_key) {
	\$public_key = \$GLOBALS['pkg_pub'];
	return \$GLOBALS['pkg_data'];
}
function import_xml_data(\$data, \$p, \$pid, \$ro, \$rs, \$h, \$c) {
	return array('imported' => true);
}

\$config = array('base_path' => \$root);
\$src    = file_get_contents($importFile);
preg_match('/^function import_package_preserve_existing_files\\(.*?^\\}\\R/ms', \$src, \$m1);
preg_match('/^function import_package\\(.*?^\\}\\R/ms', \$src, \$m2);
eval(\$m1[0] . "\n" . \$m2[0]);

\$decisions = array(
	'installer_override' => import_package_preserve_existing_files(\$externalPkg, false, array()),
	'bundled_default'    => import_package_preserve_existing_files(\$bundledPkg, true, array()),
	'bundled_explicit'   => import_package_preserve_existing_files(\$bundledPkg, true, array('resource/snmp_queries/interface.xml')),
	'sibling_prefix'     => import_package_preserve_existing_files(\$siblingPkg, true, array()),
	'external_default'   => import_package_preserve_existing_files(\$externalPkg, true, array()),
);

// 1. Bundled package import preserves shipped interface.xml while still writing missing new_helper.php
list(\$debug1, \$status1) = import_package(\$bundledPkg, 1, false, false, false, false, false);
\$afterBundledInterface   = file_get_contents(\$shippedInterface);
\$afterBundledNewScript   = file_get_contents(\$newScript);

// 2. External package import with overwrite_files=true updates existing file as before
list(\$debug2, \$status2) = import_package(\$externalPkg, 1, false, false, false, false, false, array(), array(), '', true);
\$afterExternalInterface  = file_get_contents(\$shippedInterface);

// Cleanup temp directory
\$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(\$root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
foreach (\$it as \$item) {
	\$item->isDir() ? rmdir(\$item->getPathname()) : unlink(\$item->getPathname());
}
rmdir(\$root);

echo json_encode(array(
	'decisions'              => \$decisions,
	'bundled_status_iface'   => \$status1[\$shippedInterface] ?? null,
	'bundled_status_new'     => \$status1[\$newScript] ?? null,
	'after_bundled_iface'    => \$afterBundledInterface,
	'after_bundled_new'      => \$afterBundledNewScript,
	'after_external_iface'   => \$afterExternalInterface,
	'external_status_iface'  => \$status2[\$shippedInterface] ?? null,
));
PHP);

	$output   = array();
	$exitCode = 0;
	exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($runner) . ' 2>&1', $output, $exitCode);
	unlink($runner);

	$raw = implode("\n", $output);
	expect($exitCode)->toBe(0, $raw);
	$res = json_decode($raw, true);

	expect($res['decisions'])->toBe([
		'installer_override' => true,
		'bundled_default'    => true,
		'bundled_explicit'   => false,
		'sibling_prefix'     => false,
		'external_default'   => false,
	])->and($res['bundled_status_iface'])->toBe('preserved')
		->and($res['bundled_status_new'])->toBe('written')
		->and($res['after_bundled_iface'])->toBe('<shipped-new/>')
		->and($res['after_bundled_new'])->toBe('<?php // new')
		->and($res['after_external_iface'])->toBe('<stale-2025/>')
		->and($res['external_status_iface'])->toBe('written');
});

test('Installer::installTemplate() passes overwrite_files=false to import_package() (#8783)', function () : void {
	$installer = file_get_contents(dirname(__DIR__, 3) . '/lib/installer.php');
	expect($installer)->not->toBeFalse()
		->and($installer)->toContain("import_package(\$path . \$package, \$this->profile, false, false, false, false, true, array(), array(), \$info['class'], false);");
});
