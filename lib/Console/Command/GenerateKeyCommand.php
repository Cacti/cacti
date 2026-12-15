<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 |                                                                         |
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 | as published by the Free Software Foundation; either version 2          |
 | of the License, or (at your option) any later version.                  |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

declare(strict_types = 1);

namespace Cacti\Console\Command;

use Cacti\Console\CactiBootstrap;
use Cacti\Console\Input\Invocation;
use Cacti\Console\Output\Console;
use Cacti\Console\Spec\CommandSpec;
use Cacti\Console\Spec\Flag;
use Cacti\Console\Spec\Setting;
use Cacti\Console\Text;

/**
 * Native replacement for cli/genkey.php (security:generate-key).
 */
final class GenerateKeyCommand implements Command {
	public function __construct(
		private readonly string $root = '',
		private readonly ?string $keypair_path = null,
	) {
	}

	#[\Override]
	public function spec(): CommandSpec {
		return new CommandSpec(
			'security:generate-key',
			Text::__('Generate a Package Author certificate and key pair.'),
			aliases: ['genkey'],
			parameters: [
				new Flag('generate', Text::__('Generate a new key pair.')),
				new Flag('replace', Text::__('Replace the existing key pair.')),
				new Setting('author', Text::__('Registered Author Name.'), 'AUTHOR'),
				new Setting('homepage', Text::__('Registered Author Homepage.'), 'HOMEPAGE'),
				new Setting('email', Text::__('Registered Author Email.'), 'EMAIL'),
				new Setting('country', Text::__('Registered Author Country.'), 'COUNTRY', 'US'),
				new Setting('state', Text::__('Registered Author State or Province.'), 'STATE', 'Zion'),
				new Setting('org', Text::__('Registered Author Organization.'), 'ORG', '.'),
				new Setting('unit', Text::__('Registered Author Organizational Unit.'), 'UNIT', '.'),
				new Setting('days', Text::__('Certificate validity in days.'), 'DAYS', '2048'),
				new Setting('privkey', Text::__('Path to an existing private key.'), 'PATH', ''),
				new Setting('pubkey', Text::__('Path to an existing public key.'), 'PATH', ''),
				new Flag('version', Text::__('Show the command version.'), ['V', 'v']),
			]
		);
	}

	#[\Override]
	public function handle(Invocation $in, Console $out): int {
		$root = $this->root !== '' ? $this->root : dirname(__DIR__, 3);

		if (!function_exists('package_key_ensure_directory')) {
			require_once $root . '/lib/package_key_writer.php';
		}

		if ($in->flag('version')) {
			$out->result(sprintf('Cacti Package Genkey Tool, Version %s, %s', $this->readVersion($root), $this->readCopyright()));

			return 0;
		}

		$generate = $in->flag('generate');
		$replace  = $in->flag('replace');

		if (!$replace && !$generate) {
			$out->fail('You must specify either --replace or --generate options.');

			return 1;
		}

		$author   = $in->setting('author');
		$homepage = $in->setting('homepage');
		$email    = $in->setting('email');

		if ($author === null || $author === '') {
			$out->fail('The parameter --author is required.');

			return 1;
		}

		if ($homepage === null || $homepage === '') {
			$out->fail('The parameter --homepage is required.');

			return 1;
		}

		if ($email === null || $email === '') {
			$out->fail('The parameter --email is required.');

			return 1;
		}

		$privkey = (string) $in->setting('privkey');
		$pubkey  = (string) $in->setting('pubkey');

		if ($privkey !== '' && !file_exists($privkey)) {
			$out->fail("Private key '$privkey' does not exist");

			return 1;
		}

		if ($pubkey !== '' && !file_exists($pubkey)) {
			$out->fail("Public key '$pubkey' does not exist");

			return 1;
		}

		if (($pubkey !== '' && $privkey === '') || ($privkey !== '' && $pubkey === '')) {
			$out->fail('You must specify both public and private keys if you wish to use them');

			return 1;
		}

		$keypair_path = $this->resolveKeypairPath($root);

		if ((file_exists($keypair_path . '/package.pem') || file_exists($keypair_path . '/package.info')) && !$replace) {
			$out->fail('Package private key or info file exists. You must use the --replace option to replace it');

			return 1;
		}

		if (!package_key_ensure_directory($keypair_path)) {
			$out->fail("Unable to prepare package key directory '$keypair_path'.");

			return 1;
		}

		$package_info = package_key_info_file($author, $homepage, $email);

		if (file_put_contents("$keypair_path/package.info", $package_info) !== strlen($package_info)) {
			$out->fail("FATAL: Unable to write '$keypair_path/package.info'.");

			return 1;
		}

		$config = [
			'digest_alg'       => 'sha256',
			'private_key_type' => OPENSSL_KEYTYPE_RSA,
		];

		$subject = [
			'countryName'            => (string) $in->setting('country'),
			'stateOrProvinceName'    => (string) $in->setting('state'),
			'localityName'           => $homepage,
			'organizationName'       => (string) $in->setting('org'),
			'organizationalUnitName' => (string) $in->setting('unit'),
			'commonName'             => $author,
			'emailAddress'           => $email,
		];

		$days = max(1, (int) $in->setting('days'));

		if ($privkey !== '') {
			$out->line('NOTE: Using user provided public/private key pair.');
			$provided = true;
			$privKey  = openssl_pkey_get_private("file://$privkey");
			$pubKey   = openssl_pkey_get_public("file://$pubkey");

			if ($privKey === false) {
				$out->fail("Unable to open your private key $privkey");

				return 1;
			}

			if ($pubKey === false) {
				$out->fail("Unable to open your public key $pubkey");

				return 1;
			}
		} else {
			$out->line('NOTE: Generating custom public/private key pair.');
			$provided = false;
			$res      = openssl_pkey_new($config);

			if ($res === false) {
				$out->fail('Unable to generate private key.');

				return 1;
			}

			$out->line('NOTE: Generated private key');
			$privKey = '';

			if (!openssl_pkey_export($res, $privKey)) {
				$out->fail('Unable to export private key.');

				return 1;
			}

			$details = openssl_pkey_get_details($res);

			if ($details === false) {
				$out->fail('Unable to get key details.');

				return 1;
			}

			$out->line('NOTE: Gathered key details from private key');
			$pubKey = $details['key'];
		}

		$csr = openssl_csr_new($subject, $privKey, $config);

		if (!$csr instanceof \OpenSSLCertificateSigningRequest) {
			$out->fail('Unable to create CSR record.');

			return 1;
		}

		$out->line('NOTE: Gathered CSR records for certificate.');
		$x509 = openssl_csr_sign($csr, null, $privKey, $days, ['digest_alg' => 'sha256']);

		if ($x509 === false) {
			$out->fail('Unable to Sign CSR record.');

			return 1;
		}

		$out->line('NOTE: Signed CSR record.');

		if (!openssl_x509_export_to_file($x509, "$keypair_path/package.pem")) {
			$out->fail('Unable to generate certificate file package.pem.');

			return 1;
		}

		$out->line('NOTE: Generated certificate file package.pem.');
		$key_file = "$keypair_path/package.key";

		if ($provided && package_key_paths_match($privkey, $key_file)) {
			if (!package_key_tighten_permissions($key_file)) {
				$out->fail('Unable to set restrictive permissions on package.key.');

				return 1;
			}

			$out->line('NOTE: Provided private key is the existing packaging private key package.key.');
		} elseif (package_key_write_private($privKey, $key_file)) {
			$out->line('NOTE: Generated private key file package.key.');
		} else {
			$out->fail('Unable to generate private key file package.key.');

			return 1;
		}

		if (!$provided) {
			if (file_put_contents("$keypair_path/package.pub", $pubKey) === false) {
				$out->fail('Unable to generate public key file package.pub.');

				return 1;
			}

			$out->line('NOTE: Generated public key file package.pub.');
		}

		$out->result('SUCCESS!!');

		return 0;
	}

	private function resolveKeypairPath(string $root): string {
		if ($this->keypair_path !== null) {
			return $this->keypair_path;
		}

		if (!defined('CACTI_PATH_PKI')) {
			CactiBootstrap::bootCli($root);
		}

		return (string) CACTI_PATH_PKI;
	}

	private function readVersion(string $root): string {
		if (defined('CACTI_VERSION')) {
			return (string) CACTI_VERSION;
		}

		if (function_exists('get_cacti_version')) {
			return (string) get_cacti_version();
		}

		$version = @file_get_contents($root . '/include/cacti_version');

		return $version === false ? 'unknown' : trim($version);
	}

	private function readCopyright(): string {
		return defined('COPYRIGHT_YEARS') ? (string) COPYRIGHT_YEARS : 'Copyright (C) 2004-2026 The Cacti Group';
	}
}
