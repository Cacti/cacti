<?php
declare(strict_types = 1);
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

namespace Cacti\Test\PackageInspectionRejects;

if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}

$root = dirname(__DIR__, 3);
require $root . '/tests/Helpers/FixtureCoverage.php';
require $root . '/include/global_constants.php';
require $root . '/lib/CactiPackage.php';

/**
 * Make a structurally complete Package document with the supplied file fields.
 */
function package_xml(string $public_key, string $name, string $data, string $file_signature) : string {
	return '<xml><info><name>Sample</name></info><files><file><name>' . $name . '</name><data>' . $data
		. '</data><filesignature>' . $file_signature . '</filesignature></file></files><publickey>' . $public_key
		. '</publickey><signature>' . base64_encode('signature') . '</signature></xml>';
}

function inspect_xml(string $xml) : string {
	$path = tempnam(sys_get_temp_dir(), 'cacti-package-inspect-');

	if ($path === false) {
		throw new \RuntimeException('Unable to create a temporary Package');
	}

	try {
		$compressed = gzencode($xml);

		if ($compressed === false || file_put_contents($path, $compressed) !== strlen($compressed)) {
			throw new \RuntimeException('Unable to write a temporary Package');
		}

		return \CactiPackage::inspect($path)->error ?? '';
	} finally {
		unlink($path);
	}
}

function check(bool $condition, string $message) : void {
	if (!$condition) {
		throw new \RuntimeException($message);
	}
}

$private_key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
$valid_key   = openssl_pkey_get_details($private_key)['key'];
$valid_data  = base64_encode('sample');
$valid_sig   = base64_encode('signature');

$cases = [
	'invalid public key'     => package_xml(base64_encode('not a PEM key'), 'scripts/sample.php', $valid_data, $valid_sig),
	'nested file data'       => package_xml(base64_encode($valid_key), 'scripts/sample.php', '<nested>sample</nested>', $valid_sig),
	'invalid file data'      => package_xml(base64_encode($valid_key), 'scripts/sample.php', '%%%not-base64%%%', $valid_sig),
	'invalid file signature' => package_xml(base64_encode($valid_key), 'scripts/sample.php', $valid_data, '%%%not-base64%%%'),
	'empty file name'        => package_xml(base64_encode($valid_key), '', $valid_data, $valid_sig),
];

foreach ($cases as $case => $xml) {
	check(inspect_xml($xml) === 'not_a_package', "The inspector did not refuse a Package with $case");
}

print "PASS: malformed Package keys and files are refused\n";
