<?php
declare(strict_types = 1);
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

namespace Cacti\Console\Command;

// Only the isolated child loads these boundaries. Parsing, filesystem writes,
// XML decoding, certificates and console output still use the real runtime.
final class PackageFixture {
	public static array $inputs       = [];
	public static array $pushes       = [];
	public static array $plugins      = [];
	public static array $actions      = [];
	public static array $grants       = [];
	public static array $realms       = [];
	public static array $imports      = [];
	public static array $display      = [];
	public static bool $lock          = true;
	public static bool $userExists    = true;
	public static bool $writable      = true;
	public static bool $importSuccess = true;
	public static string $failure     = '';
	public static string $version     = 'runtime';
}

function defined(string $name): bool {
	if ($name === 'CACTI_PATH_PKI' || (PackageFixture::$version !== 'runtime' && $name === 'CACTI_VERSION')) {
		return false;
	}

	return \defined($name);
}

function function_exists(string $name): bool {
	if ($name === 'get_cacti_version') {
		return PackageFixture::$version === 'function';
	}

	return \function_exists($name);
}

function get_cacti_version(): string {
	return '8.7.6';
}

function is_writable(string $path): bool {
	return PackageFixture::$writable && \is_writable($path);
}

function is_readable(string $path): bool {
	return basename($path) !== 'unreadable.xml.gz' && \is_readable($path);
}

function db_fetch_assoc(string $sql): array {
	if (!str_contains($sql, 'FROM data_input')) {
		throw new \LogicException($sql);
	}

	return PackageFixture::$inputs;
}

function verify_data_input(string $hash, string $input): array {
	foreach (PackageFixture::$inputs as $record) {
		if ($record['hash'] === $hash) {
			return $record + ['status' => $record['input_string'] === $input];
		}
	}

	throw new \LogicException("Unexpected hash $hash");
}

function push_out_data_input_method(int $id): void {
	PackageFixture::$pushes[] = $id;
}

function api_plugin_installed(string $name): bool {
	return isset(PackageFixture::$plugins[$name]);
}

function api_plugin_can_install(string $name, string &$message): bool {
	$message = 'dependency missing';

	return $name !== 'blocked';
}

function plugin_awaiting_upgrade(string $name): bool {
	return $name === 'pending';
}

function plugin_installer(): object {
	return new class {
		public function install(string $name): object {
			return (object) ['ok' => api_plugin_install($name), 'message' => 'installation failed'];
		}

		public function upgrade(string $name): object {
			PackageFixture::$actions[] = ['upgrade', $name];

			return (object) ['ok' => $name === 'pending', 'message' => 'upgrade requested'];
		}

		public function uninstall(string $name): object {
			if ($name === 'locked') {
				return (object) ['ok' => false, 'message' => 'uninstall failed'];
			}

			api_plugin_uninstall($name);

			return (object) ['ok' => true, 'message' => 'removed'];
		}
	};
}

function api_plugin_install(string $name): bool {
	PackageFixture::$actions[]      = ['install', $name];
	PackageFixture::$plugins[$name] = match ($name) {
		'configure' => 2,
		'broken'    => 0,
		default     => 4,
	};

	return $name !== 'broken';
}

function api_plugin_enable(string $name): bool {
	PackageFixture::$actions[] = ['enable', $name];

	if ($name !== 'disabled') {
		PackageFixture::$plugins[$name] = 1;
	}

	return $name !== 'disabled';
}

function api_plugin_disable(string $name): bool {
	if ($name === 'locked') {
		return false;
	}

	PackageFixture::$actions[]      = ['disable', $name];
	PackageFixture::$plugins[$name] = 4;

	return true;
}

function api_plugin_uninstall(string $name): void {
	PackageFixture::$actions[] = ['uninstall', $name];
	unset(PackageFixture::$plugins[$name]);
}

function db_fetch_cell_prepared(string $sql, array $params): mixed {
	return match (true) {
		str_contains($sql, 'FROM plugin_config')        => PackageFixture::$plugins[$params[0]],
		str_contains($sql, 'FROM user_auth')            => PackageFixture::$userExists ? $params[0] : false,
		str_contains($sql, 'FROM data_source_profiles') => $params[0] === '3' ? 3 : false,
		default                                         => throw new \LogicException($sql),
	};
}

function db_fetch_assoc_prepared(string $sql, array $params): array {
	if (!str_contains($sql, 'FROM plugin_realms')) {
		throw new \LogicException($sql);
	}

	return PackageFixture::$realms[$params[0]] ?? [];
}

function read_config_option(string $key): string {
	return $key === 'admin_user' ? '5' : throw new \LogicException($key);
}

function db_execute_prepared(string $sql, array $params): bool {
	if (!str_contains($sql, 'REPLACE INTO user_auth_realm')) {
		throw new \LogicException($sql);
	}

	PackageFixture::$grants[] = $params;

	return PackageFixture::$failure !== 'grant';
}

function register_process_start(string $name, string $task, int $id, int $timeout): bool {
	PackageFixture::$actions[] = ['start', $name, $task, $id, $timeout];

	return PackageFixture::$lock;
}

function unregister_process(string $name, string $task, int $id): void {
	PackageFixture::$actions[] = ['stop', $name, $task, $id];
}

function plugin_fetch_latest_plugins(mixed $fetcher = null, ?callable $progress = null): void {
	PackageFixture::$actions[] = ['fetch'];

	if ($progress !== null) {
		$progress(' Queueing Plugin cacti/plugin_fixture ');
	}
}

function db_fetch_cell(string $sql): int {
	return str_contains($sql, 'FROM data_source_profiles') ? 9 : throw new \LogicException($sql);
}

function import_package(string $xmlfile, int $profile_id = 1, bool $remove_orphans = false, bool $replace_svalues = false, bool $preview = false, bool $info_only = false): array|false {
	PackageFixture::$imports[] = [$xmlfile, $profile_id, $remove_orphans, $replace_svalues, $preview, $info_only];

	if (!PackageFixture::$importSuccess) {
		return false;
	}

	return $info_only ? ['name' => 'Example'] : [['result'], ['files']];
}

function import_display_results(array $debug, array $files, bool $web, bool $preview): void {
	PackageFixture::$display[] = [$debug, $files, $web, $preview];
}

// Test each reported OpenSSL failure without changing the machine's crypto configuration.
function openssl_pkey_new(array $options): \OpenSSLAsymmetricKey|false {
	static $key;

	if (PackageFixture::$failure === 'create') {
		return false;
	}

	return $key ??= \openssl_pkey_new($options);
}

function openssl_pkey_export(\OpenSSLAsymmetricKey $key, string &$output): bool {
	return PackageFixture::$failure !== 'export' && \openssl_pkey_export($key, $output);
}

function openssl_pkey_get_details(\OpenSSLAsymmetricKey $key): array|false {
	return PackageFixture::$failure === 'details' ? false : \openssl_pkey_get_details($key);
}

function openssl_csr_new(array $subject, mixed &$key, array $options): \OpenSSLCertificateSigningRequest|bool {
	return PackageFixture::$failure === 'request' ? false : \openssl_csr_new($subject, $key, $options);
}

function openssl_csr_sign(\OpenSSLCertificateSigningRequest $request, mixed $ca, mixed $key, int $days, array $options): \OpenSSLCertificate|false {
	return PackageFixture::$failure === 'sign' ? false : \openssl_csr_sign($request, $ca, $key, $days, $options);
}

function openssl_x509_export_to_file(\OpenSSLCertificate $cert, string $path): bool {
	return PackageFixture::$failure !== 'certificate' && \openssl_x509_export_to_file($cert, $path);
}

function package_key_tighten_permissions(string $path): bool {
	return PackageFixture::$failure !== 'permissions' && \package_key_tighten_permissions($path);
}

function package_key_write_private(mixed $key, string $path): bool {
	return PackageFixture::$failure !== 'private' && \package_key_write_private($key, $path);
}

function file_put_contents(string $path, string $content): int|false {
	if (PackageFixture::$failure === 'metadata' && basename($path) === 'package.info') {
		return strlen($content) - 1;
	}

	if (PackageFixture::$failure === 'public' && basename($path) === 'package.pub') {
		return false;
	}

	return \file_put_contents($path, $content);
}
