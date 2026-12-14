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
 * The request sequences of the Conjur, Azure Key Vault, Secret Manager and
 * AWS drivers: what each sends, and how each maps a transport failure, an
 * HTTP error or an unusable answer to a diagnostic.  A queue of canned
 * responses stands in for the network; every request is recorded.
 */

use Cacti\Credentials\Providers\AbstractProvider;
use Cacti\Credentials\Providers\AwsSecretsManagerProvider;
use Cacti\Credentials\Providers\AzureKeyVaultProvider;
use Cacti\Credentials\Providers\ConjurProvider;
use Cacti\Credentials\Providers\GcpSecretManagerProvider;
use Cacti\Credentials\Providers\VaultProvider;

require_once dirname(__DIR__, 3) . '/lib/credentials.php';

trait CredentialsQueuedHttp {
	/** @var list<array{0: ?int, 1: string, 2: string}> */
	public array $responses = [];

	/** @var list<array{method: string, url: string, headers: array, body: ?string}> */
	public array $requests = [];

	protected function http(array $config, string $method, string $url, array $headers = [], ?string $body = null) : array {
		$this->requests[] = ['method' => $method, 'url' => $url, 'headers' => $headers, 'body' => $body];

		return array_shift($this->responses) ?? [500, '', 'no response queued'];
	}
}

class CredentialsQueuedConjur extends ConjurProvider {
	use CredentialsQueuedHttp;
}

class CredentialsQueuedAzureVault extends AzureKeyVaultProvider {
	use CredentialsQueuedHttp;
}

class CredentialsQueuedSecretManager extends GcpSecretManagerProvider {
	use CredentialsQueuedHttp;
}

class CredentialsQueuedAws extends AwsSecretsManagerProvider {
	use CredentialsQueuedHttp;
}

class CredentialsQueuedVault extends VaultProvider {
	use CredentialsQueuedHttp;
}

/** Exposes the real cURL wrapper to the transport tests. */
class CredentialsHttpProbe extends AbstractProvider {
	public function type() : string {
		return 'probe';
	}

	public function label() : string {
		return 'Probe';
	}

	public function description() : string {
		return '';
	}

	public function referenceHint() : string {
		return '';
	}

	public function configFields() : array {
		return [];
	}

	public function test(array $config) : array {
		return [true, ''];
	}

	public function resolve(array $config, string $reference) : array {
		return [true, $reference, ''];
	}

	public function request(array $config, string $method, string $url, array $headers = [], ?string $body = null) : array {
		return $this->http($config, $method, $url, $headers, $body);
	}
}

/**
 * @param list<array{0: ?int, 1: string, 2: string}> $responses
 */
function credentials_queue(object $driver, array $responses) : object {
	$driver->responses = $responses;

	return $driver;
}

function credentials_conjur_config() : array {
	return ['appliance_url' => 'https://conjur.example/', 'account' => 'acme', 'login' => 'host/cacti', 'api_key' => 'k3y'];
}

it('refuses requests the cURL wrapper must never send', function () {
	$probe = new CredentialsHttpProbe();

	expect($probe->request([], '', 'https://vault.example')[0])->toBeNull()
		->and($probe->request([], 'GET', '')[2])->toContain('no URL or method')
		->and($probe->request([], 'GET', 'file:///etc/passwd')[2])->toContain('only be reached over HTTP or HTTPS')
		->and($probe->referenceLabel())->toBe('Secret Reference');
});

it('reports a refused loopback connection as a transport failure', function () {
	$probe  = new CredentialsHttpProbe();
	$bundle = dirname(__DIR__, 2) . '/fixtures/Credentials/ecs-token.txt';

	foreach ([['timeout' => '1', 'ca_bundle_path' => $bundle], ['timeout' => '0', 'tls_verify' => '']] as $config) {
		[$status, $body, $error] = $probe->request($config, 'post', 'http://127.0.0.1:1/', ['Accept: application/json'], '{}');

		expect($status)->toBeNull()
			->and($body)->toBe('')
			->and($error)->not->toBe('');
	}
});

it('requires every Conjur setting before authenticating', function () {
	$conjur = new CredentialsQueuedConjur();

	expect($conjur->test(['appliance_url' => 'https://conjur.example'])[0])->toBeFalse()
		->and($conjur->requests)->toBe([])
		->and($conjur->resolve(credentials_conjur_config(), ' ')[2])->toContain('variable id is required')
		->and($conjur->resolve(['appliance_url' => 'https://conjur.example'], 'db/pw')[2])->toContain('requires an account, login and API key');
});

it('authenticates to Conjur with the API key and reports each failure', function () {
	$conjur = credentials_queue(new CredentialsQueuedConjur(), [[200, 'dG9rZW4=', '']]);

	expect($conjur->test(credentials_conjur_config()))->toBe([true, 'Successfully authenticated to CyberArk Conjur.'])
		->and($conjur->requests[0]['method'])->toBe('POST')
		->and($conjur->requests[0]['url'])->toBe('https://conjur.example/authn/acme/host%2Fcacti/authenticate')
		->and($conjur->requests[0]['body'])->toBe('k3y')
		->and($conjur->requests[0]['headers'])->toContain('Accept-Encoding: base64');

	expect(credentials_queue(new CredentialsQueuedConjur(), [[null, '', 'refused']])->test(credentials_conjur_config()))->toBe([false, 'refused'])
		->and(credentials_queue(new CredentialsQueuedConjur(), [[401, '', '']])->test(credentials_conjur_config())[1])->toContain('HTTP 401')
		->and(credentials_queue(new CredentialsQueuedConjur(), [[200, "  \n", '']])->test(credentials_conjur_config())[1])->toContain('empty token');
});

it('reads a Conjur variable with the session token', function () {
	$raw    = '{"protected":"p","payload":"x"}';
	$conjur = credentials_queue(new CredentialsQueuedConjur(), [[200, $raw, ''], [200, '{"user":"svc","pass":"s3cret"}', '']]);

	expect($conjur->resolve(credentials_conjur_config(), '/prod/db#pass'))->toBe([true, 's3cret', ''])
		->and($conjur->requests[1]['method'])->toBe('GET')
		->and($conjur->requests[1]['url'])->toBe('https://conjur.example/secrets/acme/variable/prod%2Fdb')
		->and($conjur->requests[1]['headers'])->toBe(['Authorization: Token token="' . base64_encode($raw) . '"']);

	foreach ([[[null, '', 'timed out'], 'timed out'], [[404, '', ''], 'was not found'], [[503, '', ''], 'HTTP 503']] as [$answer, $message]) {
		$conjur = credentials_queue(new CredentialsQueuedConjur(), [[200, 'dG9rZW4=', ''], $answer]);

		[$ok, $value, $error] = $conjur->resolve(credentials_conjur_config(), 'prod/db');

		expect($ok)->toBeFalse()
			->and($value)->toBeNull()
			->and($error)->toContain($message);
	}

	expect(credentials_queue(new CredentialsQueuedConjur(), [[403, '', '']])->resolve(credentials_conjur_config(), 'prod/db')[2])->toContain('HTTP 403');
});

it('tests Azure Key Vault access through a managed identity', function () {
	$azure = credentials_queue(new CredentialsQueuedAzureVault(), [[200, '{"access_token":"mi"}', ''], [200, '{"value":[]}', '']]);

	expect($azure->test(['vault_url' => 'https://kv.example/', 'auth_method' => 'managed_identity', 'client_id' => 'uami']))->toBe([true, 'Successfully authenticated to Azure Key Vault.'])
		->and($azure->requests[0]['url'])->toStartWith('http://169.254.169.254/metadata/identity/oauth2/token?')->toEndWith('&client_id=uami')
		->and($azure->requests[0]['headers'])->toContain('Metadata: true')
		->and($azure->requests[1]['url'])->toBe('https://kv.example/secrets?maxresults=1&api-version=7.4')
		->and($azure->requests[1]['headers'])->toContain('Authorization: Bearer mi');

	$identity = ['vault_url' => 'https://kv.example', 'auth_method' => 'managed_identity'];

	expect(credentials_queue(new CredentialsQueuedAzureVault(), [[null, '', 'down']])->test($identity)[1])->toContain('Managed Identity token')
		->and(credentials_queue(new CredentialsQueuedAzureVault(), [[200, '{}', '']])->test($identity)[1])->toContain('returned no access token')
		->and(credentials_queue(new CredentialsQueuedAzureVault(), [[200, '{"access_token":"mi"}', ''], [null, '', 'reset']])->test($identity))->toBe([false, 'reset'])
		->and(credentials_queue(new CredentialsQueuedAzureVault(), [[200, '{"access_token":"mi"}', ''], [403, '{"error":{"message":"Forbidden"}}', '']])->test($identity)[1])->toBe('Azure Key Vault error: Forbidden (HTTP 403).')
		->and(credentials_queue(new CredentialsQueuedAzureVault(), [[200, '{"access_token":"mi"}', ''], [500, 'oops', '']])->test($identity)[1])->toBe('Azure Key Vault returned HTTP 500.')
		->and((new CredentialsQueuedAzureVault())->test([])[1])->toContain('Key Vault URL is required');
});

it('reports each Azure service principal token failure', function () {
	$principal = ['vault_url' => 'https://kv.example', 'tenant_id' => 't', 'client_id' => 'c', 'client_secret' => 's'];

	expect((new CredentialsQueuedAzureVault())->test(['vault_url' => 'https://kv.example'])[1])->toContain('requires a tenant id')
		->and(credentials_queue(new CredentialsQueuedAzureVault(), [[null, '', 'dns']])->test($principal))->toBe([false, 'dns'])
		->and(credentials_queue(new CredentialsQueuedAzureVault(), [[401, '', '']])->test($principal)[1])->toContain('HTTP 401');
});

it('reads a versioned Azure secret and reports each failure', function () {
	$principal = ['vault_url' => 'https://kv.example/', 'tenant_id' => 't', 'client_id' => 'c', 'client_secret' => 's', 'api_version' => '7.5'];
	$azure     = credentials_queue(new CredentialsQueuedAzureVault(), [[200, '{"access_token":"sp"}', ''], [200, '{"value":"v"}', '']]);

	expect($azure->resolve($principal, 'db-pass/abc'))->toBe([true, 'v', ''])
		->and($azure->requests[1]['url'])->toBe('https://kv.example/secrets/db-pass/abc?api-version=7.5');

	expect((new CredentialsQueuedAzureVault())->resolve($principal, '#key')[2])->toContain('secret name is required')
		->and(credentials_queue(new CredentialsQueuedAzureVault(), [[401, '', '']])->resolve($principal, 'db')[2])->toContain('HTTP 401');

	foreach ([[[null, '', 'reset'], 'reset'], [[404, '', ''], 'was not found'], [[429, '{"error":{"message":"Throttled"}}', ''], 'Throttled']] as [$answer, $message]) {
		expect(credentials_queue(new CredentialsQueuedAzureVault(), [[200, '{"access_token":"sp"}', ''], $answer])->resolve($principal, 'db')[2])->toContain($message);
	}
});

it('tests Secret Manager access with the instance service account', function () {
	$config = ['project_id' => 'demo', 'use_instance_sa' => 'on'];
	$gcp    = credentials_queue(new CredentialsQueuedSecretManager(), [[200, '{"access_token":"ya29"}', ''], [200, '{}', '']]);

	expect($gcp->test($config))->toBe([true, 'Successfully authenticated to Google Cloud Secret Manager.'])
		->and($gcp->requests[0]['headers'])->toContain('Metadata-Flavor: Google')
		->and($gcp->requests[1]['url'])->toBe('https://secretmanager.googleapis.com/v1/projects/demo/secrets?pageSize=1');

	expect((new CredentialsQueuedSecretManager())->test([])[1])->toContain('project id is required')
		->and(credentials_queue(new CredentialsQueuedSecretManager(), [[null, '', 'down']])->test($config)[1])->toContain('GCE metadata server')
		->and(credentials_queue(new CredentialsQueuedSecretManager(), [[200, '{"access_token":"ya29"}', ''], [null, '', 'reset']])->test($config))->toBe([false, 'reset'])
		->and(credentials_queue(new CredentialsQueuedSecretManager(), [[200, '{"access_token":"ya29"}', ''], [403, '{"error":{"message":"Denied"}}', '']])->test($config)[1])->toBe('Google Cloud Secret Manager error: Denied (HTTP 403).')
		->and(credentials_queue(new CredentialsQueuedSecretManager(), [[200, '{"access_token":"ya29"}', ''], [500, '', '']])->test($config)[1])->toBe('Google Cloud Secret Manager returned HTTP 500.');
});

it('reads a Secret Manager version and reports each failure', function () {
	$config = ['project_id' => 'demo', 'use_instance_sa' => 'on'];
	$gcp    = credentials_queue(new CredentialsQueuedSecretManager(), [[200, '{"access_token":"ya29"}', ''], [200, json_encode(['payload' => ['data' => base64_encode('{"a":{"b":"deep"}}')]]), '']]);

	expect($gcp->resolve($config, 'app/7#a.b'))->toBe([true, 'deep', ''])
		->and($gcp->requests[1]['url'])->toBe('https://secretmanager.googleapis.com/v1/projects/demo/secrets/app/versions/7:access');

	expect((new CredentialsQueuedSecretManager())->resolve($config, '')[2])->toContain('secret name is required')
		->and((new CredentialsQueuedSecretManager())->resolve(['project_id' => 'demo'], 'app')[2])->toContain('service account key JSON is required')
		->and((new CredentialsQueuedSecretManager())->resolve(['project_id' => 'demo', 'service_account_json' => '{"client_email":"x"}'], 'app')[2])->toContain('invalid or incomplete')
		->and((new CredentialsQueuedSecretManager())->resolve(['project_id' => 'demo', 'service_account_json' => '{"client_email":"x","private_key":"not a key"}'], 'app')[2])->toContain('could not be read');

	foreach ([[[null, '', 'reset'], 'reset'], [[404, '', ''], 'was not found'], [[500, '', ''], 'HTTP 500'], [[200, '{"payload":{"data":"%%%"}}', ''], 'could not be decoded']] as [$answer, $message]) {
		expect(credentials_queue(new CredentialsQueuedSecretManager(), [[200, '{"access_token":"ya29"}', ''], $answer])->resolve($config, 'app')[2])->toContain($message);
	}

	expect(credentials_queue(new CredentialsQueuedSecretManager(), [[200, '{}', '']])->resolve($config, 'app')[2])->toContain('returned no access token');
});

it('exchanges a signed service account assertion for a Secret Manager token', function () {
	$key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
	openssl_pkey_export($key, $pem);
	$config = ['project_id' => 'demo', 'service_account_json' => json_encode(['client_email' => 'svc@demo.iam', 'private_key' => $pem])];

	$gcp = credentials_queue(new CredentialsQueuedSecretManager(), [[200, '{"access_token":"jwt-token"}', ''], [200, '{}', '']]);

	expect($gcp->test($config)[0])->toBeTrue()
		->and($gcp->requests[0]['url'])->toBe('https://oauth2.googleapis.com/token')
		->and($gcp->requests[0]['body'])->toContain('grant_type=urn%3Aietf%3Aparams%3Aoauth%3Agrant-type%3Ajwt-bearer')
		->and($gcp->requests[1]['headers'])->toContain('Authorization: Bearer jwt-token');

	expect(credentials_queue(new CredentialsQueuedSecretManager(), [[null, '', 'dns']])->test($config))->toBe([false, 'dns'])
		->and(credentials_queue(new CredentialsQueuedSecretManager(), [[400, '', '']])->test($config)[1])->toContain('HTTP 400')
		->and(credentials_queue(new CredentialsQueuedSecretManager(), [[200, '[]', '']])->test($config)[1])->toContain('returned no access token');
});

describe('AWS instance and container roles', function () {
	beforeEach(function () {
		foreach (['AWS_CONTAINER_CREDENTIALS_RELATIVE_URI', 'AWS_CONTAINER_CREDENTIALS_FULL_URI', 'AWS_CONTAINER_AUTHORIZATION_TOKEN', 'AWS_CONTAINER_AUTHORIZATION_TOKEN_FILE'] as $name) {
			putenv($name);
		}
	});

	afterEach(function () {
		foreach (['AWS_CONTAINER_CREDENTIALS_RELATIVE_URI', 'AWS_CONTAINER_CREDENTIALS_FULL_URI', 'AWS_CONTAINER_AUTHORIZATION_TOKEN', 'AWS_CONTAINER_AUTHORIZATION_TOKEN_FILE'] as $name) {
			putenv($name);
		}
	});

	it('signs with EC2 instance role credentials read through IMDSv2', function () {
		$aws = credentials_queue(new CredentialsQueuedAws(), [
			[200, 'imds-token', ''],
			[200, "cacti-role\nother", ''],
			[200, '{"AccessKeyId":"AKIA","SecretAccessKey":"s","Token":"session"}', ''],
			[200, '{"SecretList":[]}', ''],
		]);

		expect($aws->test(['region' => 'cn-north-1', 'use_instance_role' => 'on']))->toBe([true, 'Successfully authenticated to AWS Secrets Manager.'])
			->and(array_column($aws->requests, 'method'))->toBe(['PUT', 'GET', 'GET', 'POST'])
			->and($aws->requests[1]['headers'])->toBe(['X-aws-ec2-metadata-token: imds-token'])
			->and($aws->requests[2]['url'])->toBe('http://169.254.169.254/latest/meta-data/iam/security-credentials/cacti-role')
			->and($aws->requests[3]['url'])->toBe('https://secretsmanager.cn-north-1.amazonaws.com.cn/')
			->and($aws->requests[3]['headers'])->toContain('X-Amz-Security-Token: session')
			->and($aws->requests[3]['headers'])->toContain('X-Amz-Target: secretsmanager.ListSecrets');
	});

	it('reports each failed step of the EC2 instance role lookup', function () {
		$role  = ['region' => 'us-east-1', 'use_instance_role' => 'on'];
		$steps = [
			[[[200, ' ', '']], 'instance metadata token'],
			[[[200, 't', ''], [404, '', '']], 'No IAM role'],
			[[[200, 't', ''], [200, 'r', ''], [null, '', 'x']], 'Unable to read instance role credentials'],
			[[[200, 't', ''], [200, 'r', ''], [200, '{"AccessKeyId":"A"}', '']], 'no usable credentials'],
		];

		foreach ($steps as [$answers, $message]) {
			expect(credentials_queue(new CredentialsQueuedAws(), $answers)->test($role)[1])->toContain($message);
		}
	});

	it('prefers the ECS relative credentials endpoint and sends its token', function () {
		putenv('AWS_CONTAINER_CREDENTIALS_RELATIVE_URI=/v2/credentials/abc');
		putenv('AWS_CONTAINER_AUTHORIZATION_TOKEN= ecs-token ');

		$aws = credentials_queue(new CredentialsQueuedAws(), [
			[200, '{"AccessKeyId":"AKIA","SecretAccessKey":"s"}', ''],
			[200, '{"SecretString":"pw"}', ''],
		]);

		expect($aws->resolve(['region' => 'us-east-1', 'use_instance_role' => 'on'], 'app'))->toBe([true, 'pw', ''])
			->and($aws->requests[0]['url'])->toBe('http://169.254.170.2/v2/credentials/abc')
			->and($aws->requests[0]['headers'])->toBe(['Accept: application/json', 'Authorization: ecs-token'])
			->and(implode("\n", $aws->requests[1]['headers']))->not->toContain('X-Amz-Security-Token');

		putenv('AWS_CONTAINER_CREDENTIALS_RELATIVE_URI=@attacker.example/credentials');

		expect((new CredentialsQueuedAws())->test(['region' => 'us-east-1', 'use_instance_role' => 'on'])[1])->toContain('relative credentials URI is not valid');
	});

	it('uses an allowed full container credentials URI with a token file', function () {
		putenv('AWS_CONTAINER_CREDENTIALS_FULL_URI=http://127.0.0.1:9000/creds');
		putenv('AWS_CONTAINER_AUTHORIZATION_TOKEN_FILE=' . dirname(__DIR__, 2) . '/fixtures/Credentials/ecs-token.txt');

		$role = ['region' => 'us-east-1', 'use_instance_role' => 'on'];
		$aws  = credentials_queue(new CredentialsQueuedAws(), [[200, '{"AccessKeyId":"AKIA","SecretAccessKey":"s","Token":"t"}', ''], [200, '{}', '']]);

		expect($aws->test($role)[0])->toBeTrue()
			->and($aws->requests[0]['url'])->toBe('http://127.0.0.1:9000/creds')
			->and($aws->requests[0]['headers'])->toContain('Authorization: file-token')
			->and(credentials_queue(new CredentialsQueuedAws(), [[500, '', '']])->test($role)[1])->toContain('Unable to read ECS task role credentials')
			->and(credentials_queue(new CredentialsQueuedAws(), [[200, '{"AccessKeyId":1}', '']])->test($role)[1])->toContain('ECS credentials endpoint returned no usable credentials');

		putenv('AWS_CONTAINER_CREDENTIALS_FULL_URI=http://evil.example/creds');

		expect((new CredentialsQueuedAws())->test($role)[1])->toContain('not an allowed address');
	});
});

it('reads AWS secrets with static keys and reports each failure', function () {
	$keys = ['region' => 'eu-west-1', 'access_key_id' => 'AKIA', 'secret_access_key' => 's', 'endpoint' => 'https://vpce.example/'];
	$aws  = credentials_queue(new CredentialsQueuedAws(), [[200, json_encode(['SecretBinary' => base64_encode('{"k":"bin"}')]), '']]);

	expect($aws->resolve($keys, 'app#k'))->toBe([true, 'bin', ''])
		->and($aws->requests[0]['url'])->toBe('https://vpce.example/')
		->and($aws->requests[0]['headers'])->toContain('Host: vpce.example');

	expect((new CredentialsQueuedAws())->test([])[1])->toContain('region is required')
		->and((new CredentialsQueuedAws())->test(['region' => 'eu-west-1'])[1])->toContain('access key id and secret access key are required')
		->and((new CredentialsQueuedAws())->resolve($keys, '')[2])->toContain('secret id is required')
		->and((new CredentialsQueuedAws())->resolve(['region' => 'eu-west-1'], 'app')[2])->toContain('access key id')
		->and(credentials_queue(new CredentialsQueuedAws(), [[null, '', 'reset']])->test($keys))->toBe([false, 'reset'])
		->and(credentials_queue(new CredentialsQueuedAws(), [[400, '{"__type":"com.amazonaws#AccessDeniedException"}', '']])->test($keys)[1])->toBe('AWS Secrets Manager error: AccessDeniedException (HTTP 400).');

	$answers = [
		[[null, '', 'reset'], 'reset'],
		[[400, '{"__type":"ResourceNotFoundException"}', ''], 'ResourceNotFoundException'],
		[[500, '', ''], 'returned HTTP 500'],
		[[200, 'not json', ''], 'unexpected response'],
		[[200, '{"SecretString":5}', ''], 'unexpected secret payload'],
		[[200, '{"SecretBinary":"%%%"}', ''], 'unexpected secret payload'],
		[[200, '{"Name":"app"}', ''], 'no retrievable value'],
	];

	foreach ($answers as [$answer, $message]) {
		[$ok, $value, $error] = credentials_queue(new CredentialsQueuedAws(), [$answer])->resolve($keys, 'app');

		expect($ok)->toBeFalse()
			->and($value)->toBeNull()
			->and($error)->toContain($message);
	}
});

it('returns the status and body of a loopback HTTP answer', function () {
	$socket = stream_socket_server('tcp://127.0.0.1:0');
	$port   = (int) substr(strrchr(stream_socket_get_name($socket, false), ':'), 1);
	fclose($socket);

	$router = dirname(__DIR__, 2) . '/fixtures/Credentials/http-echo.php';
	$server = proc_open([PHP_BINARY, '-n', '-S', '127.0.0.1:' . $port, $router], [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);

	try {
		for ($attempt = 0; $attempt < 250 && ($connection = @fsockopen('127.0.0.1', $port)) === false; $attempt++) {
			usleep(20000);
		}
		fclose($connection);

		[$status, $body, $error] = (new CredentialsHttpProbe())->request(['timeout' => '5'], 'put', 'http://127.0.0.1:' . $port . '/v1/x', ['X-Probe: yes'], 'payload');

		expect($status)->toBe(201)
			->and($error)->toBe('')
			->and(json_decode($body, true))->toBe(['method' => 'PUT', 'body' => 'payload', 'probe' => 'yes']);
	} finally {
		proc_terminate($server);
		proc_close($server);
	}
});

it('reports each failed step of a Vault token or AppRole request', function () {
	$token   = ['address' => 'https://vault.example/', 'token' => 's.token'];
	$approle = ['address' => 'https://vault.example', 'auth_method' => 'approle', 'role_id' => 'role', 'secret_id' => 'secret'];

	expect((new CredentialsQueuedVault())->test(['address' => 'https://vault.example'])[1])->toContain('token is required for Token authentication')
		->and(credentials_queue(new CredentialsQueuedVault(), [[null, '', 'refused']])->test($token))->toBe([false, 'refused'])
		->and(credentials_queue(new CredentialsQueuedVault(), [[null, '', 'reset']])->resolve($token, 'app#k'))->toBe([false, null, 'reset'])
		->and((new CredentialsQueuedVault())->test(['secret_id' => ''] + $approle)[1])->toContain('requires both a RoleID and a SecretID')
		->and((new CredentialsQueuedVault())->test(['role_id' => "bad\xff"] + $approle)[1])->toContain('could not be encoded')
		->and(credentials_queue(new CredentialsQueuedVault(), [[null, '', 'dns']])->resolve($approle, 'app#k'))->toBe([false, null, 'dns']);

	$vault = credentials_queue(new CredentialsQueuedVault(), [[200, '{"data":{"k":"v"}}', '']]);

	expect($vault->resolve($token + ['kv_version' => '1', 'mount' => '/'], 'app'))->toBe([true, 'v', ''])
		->and($vault->requests[0]['url'])->toBe('https://vault.example/v1//app');
});

it('fails an AWS secret id that cannot be encoded before signing', function () {
	$aws = new CredentialsQueuedAws();

	expect($aws->resolve(['region' => 'eu-west-1', 'access_key_id' => 'AKIA', 'secret_access_key' => 's'], "app\xff"))->toBe([false, null, 'Unable to encode the AWS request.'])
		->and($aws->requests)->toBe([]);
});

it('fails a Secret Manager assertion whose key cannot sign RS256', function () {
	$process = proc_open(['openssl', 'genpkey', '-algorithm', 'ed25519'], [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
	$pem     = stream_get_contents($pipes[1]);
	fclose($pipes[1]);

	expect(proc_close($process))->toBe(0);

	$gcp = new CredentialsQueuedSecretManager();

	expect($gcp->test(['project_id' => 'demo', 'service_account_json' => json_encode(['client_email' => 'svc@demo.iam', 'private_key' => $pem])]))->toBe([false, 'The service account JWT could not be signed.'])
		->and($gcp->requests)->toBe([]);
});

it('fails an Azure secret read that answers with an empty body', function () {
	$principal = ['vault_url' => 'https://kv.example', 'tenant_id' => 't', 'client_id' => 'c', 'client_secret' => 's'];

	expect(credentials_queue(new CredentialsQueuedAzureVault(), [[200, '{"access_token":"sp"}', ''], [200, '', '']])->resolve($principal, 'db')[2])->toContain('unexpected response reading the secret');
});

/** The cURL wrapper with a tiny response limit, for the size cap test. */
class CredentialsSmallLimitProbe extends CredentialsHttpProbe {
	protected const MAX_RESPONSE_BYTES = 8;
}

/**
 * Run a request against the loopback echo server.
 *
 * @return array{0: ?int, 1: string, 2: string}
 */
function credentials_echo_request(CredentialsHttpProbe $probe) : array {
	$socket = stream_socket_server('tcp://127.0.0.1:0');
	$port   = (int) substr(strrchr(stream_socket_get_name($socket, false), ':'), 1);
	fclose($socket);

	$router = dirname(__DIR__, 2) . '/fixtures/Credentials/http-echo.php';
	$server = proc_open([PHP_BINARY, '-n', '-S', '127.0.0.1:' . $port, $router], [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);

	try {
		for ($attempt = 0; $attempt < 250 && ($connection = @fsockopen('127.0.0.1', $port)) === false; $attempt++) {
			usleep(20000);
		}
		fclose($connection);

		return $probe->request(['timeout' => '5'], 'GET', 'http://127.0.0.1:' . $port . '/');
	} finally {
		proc_terminate($server);
		proc_close($server);
	}
}

it('accepts only https base URLs with a valid host and nothing hidden in them', function () {
	foreach (['https://vault.example', 'https://Vault.Example.com:8200/', 'https://10.0.0.5/base', 'https://[::1]:8443', 'https://vault.example.'] as $url) {
		expect(AbstractProvider::validBaseUrl($url))->toBeTrue($url);
	}

	$refused = [
		'http://vault.example', 'ftp://vault.example', 'vault.example', 'https://', 'https:///v1',
		'https://user:pw@vault.example', 'https://vault.example@evil.example', 'https://vault.example/?x=1',
		'https://vault.example/#frag', "https://vault.example/\r\nX: y", 'https://vault .example', "https://vault.example\\@evil.example",
		'https://-vault.example', 'https://vault_example', 'https://[zz::1]', 'https://vault.example:99999',
	];

	foreach ($refused as $url) {
		expect(AbstractProvider::validBaseUrl($url))->toBeFalse($url);
	}

	expect(AbstractProvider::hasControlCharacters("a\tb"))->toBeTrue()
		->and(AbstractProvider::hasControlCharacters("a\x7Fb"))->toBeTrue()
		->and(AbstractProvider::hasControlCharacters('plain-token.1'))->toBeFalse()
		->and(AbstractProvider::hasDotSegment('a/../b'))->toBeTrue()
		->and(AbstractProvider::hasDotSegment('.'))->toBeTrue()
		->and(AbstractProvider::hasDotSegment('a/.b/c..'))->toBeFalse()
		->and(AbstractProvider::hasDotSegment('/secret/'))->toBeFalse();
});

it('reports each unsafe setting of every driver by field', function () {
	$cases = [
		'vault'   => [['address' => 'http://vault.example', 'namespace' => "ns\r\nX-Evil: 1", 'token' => "s.\0tok", 'mount' => 'kv/..'], ['address', 'namespace', 'token', 'mount']],
		'openbao' => [['address' => 'https://u@bao.example', 'mount' => '.'], ['address', 'mount']],
		'conjur'  => [['appliance_url' => 'https://conjur.example/#x', 'account' => '..', 'login' => 'host/.'], ['appliance_url', 'account', 'login']],
		'azure'   => [['vault_url' => 'https://kv.example/?a=b', 'tenant_id' => '..'], ['vault_url', 'tenant_id']],
		'gcp'     => [['project_id' => '..'], ['project_id']],
		'aws'     => [['endpoint' => 'https://a:b@vpce.example', 'region' => 'us-east-1.evil.example', 'access_key_id' => "AK\nIA", 'session_token' => "tok\x01en"], ['endpoint', 'region', 'access_key_id', 'session_token']],
	];

	foreach ($cases as $type => [$config, $fields]) {
		$errors = credentials_provider_validate_config($type, $config);

		expect(array_keys($errors))->toEqualCanonicalizing($fields, $type);
	}

	$errors = credentials_provider_validate_config('vault', ['address' => 'http://vault.example', 'namespace' => "a\nb", 'mount' => '..']);

	expect($errors['address'])->toBe('The Vault Address must be an https:// URL with a valid host and no user name, password, query or fragment.')
		->and($errors['namespace'])->toBe('The Namespace must not contain control characters.')
		->and($errors['mount'])->toBe('The KV Mount Path must not contain \'.\' or \'..\' path segments.')
		->and(credentials_provider_validate_config('aws', ['region' => 'eu'])['region'])->toBe('The AWS region must be a region code such as us-east-1.')
		->and(credentials_provider_validate_config('aws', ['region' => 'us-gov-west-1', 'endpoint' => 'https://vpce.example:8443']))->toBe([])
		->and(credentials_provider_validate_config('vault', ['address' => 'https://vault.example:8200', 'namespace' => 'team/a', 'token' => 's.tok', 'mount' => 'kv/v2']))->toBe([])
		->and(credentials_provider_validate_config('no-such-driver', ['address' => 'http://x']))->toBe([]);
});

it('refuses an unsafe setting or reference before any request is sent', function () {
	$drivers = [
		[new CredentialsQueuedVault(), ['address' => 'http://vault.example', 'token' => 't'], 'app#k', 'Vault Address must be an https:// URL'],
		[new CredentialsQueuedVault(), ['address' => 'https://vault.example', 'token' => "t\r\nX: y"], 'app#k', 'Token must not contain control characters'],
		[new CredentialsQueuedConjur(), ['appliance_url' => 'https://u:p@conjur.example'] + credentials_conjur_config(), 'db', 'Appliance URL must be an https:// URL'],
		[new CredentialsQueuedAzureVault(), ['vault_url' => 'https://kv.example#x', 'tenant_id' => 't', 'client_id' => 'c', 'client_secret' => 's'], 'db', 'Vault URL must be an https:// URL'],
		[new CredentialsQueuedSecretManager(), ['project_id' => '..', 'use_instance_sa' => 'on'], 'app', 'Project Id must not contain'],
		[new CredentialsQueuedAws(), ['region' => 'us-east-1/evil', 'access_key_id' => 'AKIA', 'secret_access_key' => 's'], 'app', 'region must be a region code'],
	];

	foreach ($drivers as [$driver, $config, $reference, $message]) {
		expect($driver->test($config)[1])->toContain($message)
			->and($driver->resolve($config, $reference)[2])->toContain($message)
			->and($driver->requests)->toBe([]);
	}

	$references = [
		[new CredentialsQueuedVault(), ['address' => 'https://vault.example', 'token' => 't'], 'app/../other#k'],
		[new CredentialsQueuedConjur(), credentials_conjur_config(), 'prod/./db'],
		[new CredentialsQueuedAzureVault(), ['vault_url' => 'https://kv.example', 'tenant_id' => 't', 'client_id' => 'c', 'client_secret' => 's'], 'db/..'],
		[new CredentialsQueuedSecretManager(), ['project_id' => 'demo', 'use_instance_sa' => 'on'], '../app'],
	];

	foreach ($references as [$driver, $config, $reference]) {
		expect($driver->resolve($config, $reference))->toBe([false, null, 'The secret reference must not contain \'.\' or \'..\' path segments.'])
			->and($driver->requests)->toBe([]);
	}
});

it('signs a custom AWS endpoint on a non-default port with host and port', function () {
	$keys = ['region' => 'eu-west-1', 'access_key_id' => 'AKIA', 'secret_access_key' => 's', 'endpoint' => 'https://vpce.example:8443'];
	$aws  = credentials_queue(new CredentialsQueuedAws(), [[200, '{"SecretString":"pw"}', ''], [200, '{"SecretString":"pw"}', '']]);

	expect($aws->resolve($keys, 'app'))->toBe([true, 'pw', ''])
		->and($aws->requests[0]['url'])->toBe('https://vpce.example:8443/')
		->and($aws->requests[0]['headers'])->toContain('Host: vpce.example:8443');

	$headers = [];

	foreach (array_slice($aws->requests[0]['headers'], 1) as $line) {
		[$name, $value]             = explode(': ', $line, 2);
		$headers[strtolower($name)] = $value;
	}

	$amzdate  = $headers['x-amz-date'];
	$expected = AwsSecretsManagerProvider::sign('secretsmanager', 'eu-west-1', 'POST', '/', '', $headers, $aws->requests[0]['body'], 'AKIA', 's', $amzdate, substr($amzdate, 0, 8));

	expect($aws->requests[0]['headers'][0])->toBe('Authorization: ' . $expected)
		->and($expected)->toContain('SignedHeaders=content-type;host;x-amz-date;x-amz-target');

	expect($aws->resolve(['endpoint' => 'https://vpce.example:443/'] + $keys, 'app')[0])->toBeTrue()
		->and($aws->requests[1]['headers'])->toContain('Host: vpce.example');
});

it('refuses plain HTTP, control characters and an unreadable CA bundle before connecting', function () {
	$probe = new CredentialsHttpProbe();

	expect($probe->request([], 'GET', 'http://vault.example/v1/x'))->toBe([null, '', 'The secret provider URL is not allowed. Provider URLs must use HTTPS; plain HTTP is only used for the local instance metadata services.'])
		->and($probe->request([], 'GET', "https://vault.example/v1/x\r\nHost: evil")[2])->toContain('URL is not allowed')
		->and($probe->request([], 'GET', 'https://vault.example', ['X-Vault-Token: a', "X-Vault-Namespace: a\r\nX-Evil: 1"]))->toBe([null, '', 'A request header for the secret provider contains control characters.']);

	$missing = dirname(__DIR__, 2) . '/fixtures/Credentials/no-such-ca.pem';
	$folder  = dirname(__DIR__, 2) . '/fixtures/Credentials';

	expect($probe->request(['ca_bundle_path' => $missing], 'GET', 'https://vault.example'))->toBe([null, '', 'The CA bundle \'' . $missing . '\' does not exist or is not readable by the Cacti server.'])
		->and($probe->request(['ca_bundle_path' => $folder], 'GET', 'https://vault.example')[2])->toContain('does not exist or is not readable')
		->and($probe->transportFailures())->toBe(0);

	// with verification off the bundle is not used, so its absence does not matter
	[$status, , $error] = $probe->request(['ca_bundle_path' => $missing, 'tls_verify' => '', 'timeout' => '1'], 'GET', 'http://127.0.0.1:1/');

	expect($status)->toBeNull()
		->and($error)->not->toContain('CA bundle')
		->and($probe->transportFailures())->toBe(1);

	// the local metadata and container services are still reached over plain HTTP
	expect($probe->request(['timeout' => '1'], 'GET', 'http://localhost:1/')[2])->not->toContain('URL is not allowed')
		->and($probe->transportFailures())->toBe(2);
});

it('abandons a provider response larger than the size limit', function () {
	expect(credentials_echo_request(new CredentialsSmallLimitProbe()))->toBe([null, '', 'The secret provider response is larger than the 8 byte limit.']);

	[$status, $body] = credentials_echo_request(new CredentialsHttpProbe());

	expect($status)->toBe(201)
		->and(json_decode($body, true)['method'])->toBe('GET');
});