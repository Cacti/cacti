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

/*
 * The credential store in lib/credentials.php: secret encryption through the
 * core secret key, the cross-field rules for SSH and SNMP v3, property
 * decoding and credentials_get() against a real (sqlite) credentials table.
 */

require_once dirname(__DIR__, 2) . '/Helpers/CredentialsTestStore.php';

beforeEach(function () {
	$this->store = credentials_test_open_store();
});

afterEach(function () {
	credentials_test_close_store();
});

it('encrypts a secret to a non-clear-text value and round-trips it', function () {
	$encrypted = credentials_encrypt('s3cr3t');

	expect(credentials_encryption_available())->toBeTrue()
		->and($encrypted)->not->toBe('s3cr3t')
		->and($encrypted)->not->toBe('')
		->and(credentials_decrypt($encrypted))->toBe('s3cr3t');
});

it('treats an empty secret as empty on both encrypt and decrypt', function () {
	expect(credentials_encrypt(''))->toBe('')
		->and(credentials_decrypt(''))->toBe('');
});

it('returns a failure pair instead of throwing when the secret key is corrupt', function () {
	global $config;

	$config[OPTIONS_CLI]['secret_encryption_key'] = 'not-a-valid-32-byte-key';

	[$ok, $value] = credentials_try_encrypt('secret');

	expect($ok)->toBeFalse()
		->and($value)->toBe('');
});

it('requires the SSH secret matching the chosen auth method', function () {
	expect(credentials_cross_field_error('ssh', ['auth_method' => 'password']))->toContain('password is required')
		->and(credentials_cross_field_error('ssh', ['auth_method' => 'key']))->toContain('private key is required')
		->and(credentials_cross_field_error('ssh', ['auth_method' => 'password', 'password' => 'enc']))->toBe('')
		->and(credentials_cross_field_error('ssh', ['auth_method' => 'key', 'private_key' => 'enc']))->toBe('');
});

it('enforces a valid SNMP v3 security level and its passphrases', function () {
	expect(credentials_cross_field_error('snmpv3', ['auth_protocol' => 'none', 'priv_protocol' => 'AES-128']))->toContain('noAuthPriv')
		->and(credentials_cross_field_error('snmpv3', ['auth_protocol' => 'SHA']))->toContain('authentication passphrase is required')
		->and(credentials_cross_field_error('snmpv3', ['auth_protocol' => 'SHA', 'auth_passphrase' => 'enc', 'priv_protocol' => 'AES-128']))->toContain('privacy passphrase is required')
		->and(credentials_cross_field_error('snmpv3', [
			'auth_protocol'   => 'SHA',
			'auth_passphrase' => 'enc',
			'priv_protocol'   => 'AES-128',
			'priv_passphrase' => 'enc',
		]))->toBe('')
		->and(credentials_cross_field_error('userpass', []))->toBe('');
});

it('decodes the JSON properties blob, tolerating missing and invalid JSON', function () {
	expect(credentials_properties(['properties' => '']))->toBe([])
		->and(credentials_properties(['id' => 1]))->toBe([])
		->and(credentials_properties(['properties' => 'not-json']))->toBe([])
		->and(credentials_properties(['properties' => '{"a":"b"}']))->toBe(['a' => 'b']);
});

it('detects whether a secret field currently holds a value', function () {
	$props = ['password' => 'x', 'blank' => ''];

	expect(credentials_secret_is_set($props, 'password'))->toBeTrue()
		->and(credentials_secret_is_set($props, 'blank'))->toBeFalse()
		->and(credentials_secret_is_set($props, 'absent'))->toBeFalse();
});

it('returns false from credentials_get for a missing credential', function () {
	expect(credentials_get(999))->toBeFalse();
});

it('never resolves a disabled credential', function () {
	credentials_test_insert($this->store, 'credentials', [
		'id'         => 9,
		'name'       => 'retired',
		'type'       => 'userpass',
		'enabled'    => '',
		'properties' => json_encode(['username' => 'old', 'password' => credentials_encrypt('pw')]),
	]);

	expect(credentials_get(9))->toBeFalse();
});

it('returns a stored credential with its secret fields decrypted', function () {
	credentials_test_insert($this->store, 'credentials', [
		'id'         => 7,
		'name'       => 'api',
		'type'       => 'userpass',
		'user_id'    => 2,
		'properties' => json_encode(['username' => 'bob', 'password' => credentials_encrypt('pw')]),
	]);

	$credential = credentials_get(7);

	expect($credential)->toBeArray()
		->and($credential['name'])->toBe('api')
		->and($credential['provider_id'])->toBe(0)
		->and($credential['fields']['username'])->toBe('bob')
		->and($credential['fields']['password'])->toBe('pw');
});

it('returns empty fields for a credential whose type is unknown', function () {
	credentials_test_insert($this->store, 'credentials', [
		'id'         => 8,
		'name'       => 'orphan',
		'type'       => 'gone',
		'properties' => '{"foo":"bar"}',
	]);

	expect(credentials_get(8)['fields'])->toBe([]);
});
