# Credentials

Cacti keeps an **encrypted** store of the credentials used by polling, APIs and
device management. Manage it from **Console > Configuration > Credentials**,
and configure external secret stores from **Console > Configuration > Secret
Providers**.

Credentials were the Credentials plugin (`plugin_credentials`) before they
became part of Cacti. See [Upgrading from the plugin](#upgrading-from-the-plugin).

> **What uses credentials today.** Devices, device templates, automation and
> the other core polling settings do **not** use stored credentials yet: they
> keep their own SNMP and login fields. A credential is used only by code that
> calls `credentials_get()`, such as a plugin or a data input script (see
> [Programmatic use](#programmatic-use)). Letting devices use credentials is
> planned separately.

## Credential types

### Tier 1: core polling

- **SNMP v1/v2c Community**: version and read/write community strings
- **SNMP v3 (USM)**: security name, auth protocol/passphrase, privacy
  protocol/passphrase, context, engine id
- **Username / Password**: a reusable generic user and password
- **SSH**: username with a password *or* a private key (and passphrase), and a
  port

### Tier 2: modern API and cloud

- **Bearer / API Token**
- **API Key** (header or query parameter)
- **GitHub Personal Access Token**
- **OAuth 2.0 Client Credentials**
- **HTTP Basic Auth**

### Tier 3: extended device coverage

- **WMI (Windows)**
- **IPMI / Redfish (BMC)**
- **Database** (MySQL/MariaDB, PostgreSQL, MS SQL, Oracle)
- **VMware / vCenter**
- **TLS Client Certificate**

The types and their fields are defined in `$credential_types` in
[include/global_arrays.php](../include/global_arrays.php).

## How it works

- Each credential is a row in the `credentials` table. Its type-specific
  attributes are stored as JSON in the `properties` column. `provider_id` is `0`
  for the local encrypted store, or the id of a `credential_providers` row for
  an external provider.
- **Every secret field is encrypted** with the core secret functions
  (`cacti_encrypt_secret()`, AES-256-GCM with the per-installation
  `secret_encryption_key`). Secrets are never sent back to the browser. When a
  secret is already stored, the form says so, and leaving the field blank keeps
  the stored value.
- To remove a stored optional secret, such as an SSH key passphrase or an AWS
  session token, tick **Clear the stored value** under its field. A required
  secret cannot be cleared.
- Changing the **Credential Type** of an existing credential asks for
  confirmation, because saving discards the values stored for the old type.
- A disabled credential is never resolved: `credentials_get()` returns `false`
  for it, as it does for a missing one.

## External secret providers

A credential's secret fields can be read at poll time from an external secret
store instead of the local encrypted database:

- **HashiCorp Vault**: KV v1/v2 engines, Token or AppRole authentication
- **OpenBao**: the open-source Vault fork, with the same engines and
  authentication
- **AWS Secrets Manager**: IAM access keys or an EC2/ECS instance role, with
  requests signed by AWS Signature Version 4
- **Azure Key Vault**: an Entra ID service principal or a Managed Identity
- **Google Cloud Secret Manager**: a service account key (signed JWT) or the
  instance service account
- **CyberArk Conjur**: a host or user identity with an API key

How provider-backed credentials work:

- Provider instances are stored in the `credential_providers` table. Their own
  connection secrets (tokens, keys, client secrets) are encrypted like local
  credentials.
- A provider address must be an `https://` URL with a valid host and no user
  name, password, query or fragment. Values sent in request headers may not hold
  control characters, and paths may not hold `.` or `..` segments. A configured
  CA bundle must be readable.
- A stored provider secret only works for the destination it was entered for.
  When the address, endpoint, region, account, tenant, project, namespace, auth
  method, instance identity or TLS settings change, every stored secret has to
  be entered again.
- You can configure any number of providers, including several of the same
  type, and choose a provider per credential.
- With a provider selected, each secret field stores a non-sensitive
  **reference** instead of the secret. An optional `#key` selector picks one
  field out of a JSON secret, for example `network/snmp#community`, and accepts
  dotted paths into nested JSON.
- `credentials_get()` resolves references through the provider. A fetched
  secret is cached per provider and path for the process, so several fields of
  one secret cost one request; long-lived consumers call
  `credentials_provider_flush_cache()` once per polling cycle.
- A provider failure **fails closed**: the secret resolves to `false`, and the
  failure is logged without the secret. Connections time out after at most 5
  seconds, responses are limited to 1 MiB, and an unreachable provider is not
  asked again for 60 seconds, so one outage does not stall every lookup.
- Each provider offers a **Test Connection** check on its edit form.

### Adding another provider

Implement `Cacti\Credentials\Providers\CredentialProvider` (see
[lib/Credentials/Providers](../lib/Credentials/Providers/)) and add the driver
to `credentials_provider_registry()` in
[lib/credential_providers.php](../lib/credential_providers.php). The new type
appears in the provider type selector, and its configuration fields render from
the driver's `configFields()`.

## Remote data collectors

Collectors resolve credentials themselves, so they need the `credentials` and
`credential_providers` tables. Both are copied to each collector by a full
synchronization, and every save or bulk action on either page pushes them to
each collector that is online. Only the encrypted values are copied, and the
collector decrypts them with the same `secret_encryption_key` it already
receives in its settings. A collector that uses an external provider must be
able to reach that provider itself.

## Encryption key: backup and rotation

Every stored secret, and every provider's own connection secret, is encrypted
with the `secret_encryption_key` setting.

- **Back it up.** The key is stored in the `settings` table, so a database
  backup includes it. If you back up selected tables only, include `settings`
  with `credentials` and `credential_providers`. Without the key the stored
  secrets cannot be recovered.
- **Restoring.** Restore the key together with the tables it encrypted. A
  secret that cannot be decrypted, for example after the key was lost or
  replaced, is logged with the credential or provider it belongs to (never the
  value) and resolves to `false`. Enter that secret again to store it with the
  current key.
- **Rotation.** Cacti has no tool that re-encrypts stored secrets with a new
  key. To rotate, keep the old key, replace it with a new one, and enter every
  stored secret again. Secrets held in an external provider are rotated in that
  provider instead; only the provider's own connection secret is stored in
  Cacti.

## Access control

`credentials.php` and `credential_providers.php` are gated by the **Manage
Credentials** permission (realm 30), part of the System Administration role.

## Programmatic use

Cacti code and plugins read a stored credential with `credentials_get($id)` from
[lib/credentials.php](../lib/credentials.php). It returns the credential's
metadata and a `fields` map keyed by the type's field names, with every secret
usable: decrypted for a local credential, or resolved through the provider for
a provider-backed one.

```php
require_once(CACTI_PATH_LIBRARY . '/credentials.php');

$credential = credentials_get($credential_id);

// false when the credential does not exist or is disabled
if ($credential === false) {
	cacti_log('Credential not found or disabled');

	return;
}

switch ($credential['type']) {
	case 'snmp_community':
		$community = $credential['fields']['community'];
		$version   = $credential['fields']['snmp_version'];

		break;
	case 'userpass':
		$user = $credential['fields']['username'];
		$pass = $credential['fields']['password'];

		// a provider-backed secret is false when it could not be resolved
		if ($pass === false) {
			return;
		}

		break;
	case 'bearer_token':
		$header = 'Authorization: Bearer ' . $credential['fields']['token'];

		break;
}
```

The returned array also includes `id`, `name`, `description`, `type`,
`provider_id`, `user_id`, `enabled`, `create_date` and `last_updated`.

## Upgrading from the plugin

The Credentials plugin is listed in `$plugins_integrated`, so the upgrade to
Cacti 1.3:

- keeps the `credentials` and `credential_providers` tables and their data
  unchanged. The plugin already used core's secret encryption, so nothing is
  re-encrypted;
- gives the **Manage Credentials** permission to every user and group that had
  **Users/Groups**, which gated the plugin pages. This happens once; running the
  upgrade again does not give it back to anyone it was later removed from;
- removes the plugin's hooks and registration without running its uninstall
  function, for both the web installer and `cli/upgrade_database.php`.
  `cli/plugin_manage.php` refuses to install or uninstall an integrated plugin.

Remove the old `plugins/credentials` directory after upgrading. Code that
loaded `plugins/credentials/includes/functions.php` should load
`CACTI_PATH_LIBRARY . '/credentials.php'` instead; the function names are
unchanged.
