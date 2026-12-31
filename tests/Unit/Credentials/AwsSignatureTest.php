<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
 | http://www.cacti.net/                                                   |
 +-------------------------------------------------------------------------+
*/

use Cacti\Credentials\Providers\AwsSecretsManagerProvider;

/*
 * Unit coverage for the AWS Signature Version 4 implementation used by the
 * AWS Secrets Manager driver. The expected values are the published vectors
 * from AWS: the "Deriving the signing key" example (service iam) and the
 * aws4_testsuite "get-vanilla" request (service service).
 *
 * See https://docs.aws.amazon.com/ and the aws-sig-v4-test-suite.
 */

beforeAll(function () {
	require_once dirname(__DIR__, 3) . '/lib/credentials.php';
});

it('derives the documented AWS example signing key', function () {
	$key = AwsSecretsManagerProvider::signingKey(
		'wJalrXUtnFEMI/K7MDENG+bPxRfiCYEXAMPLEKEY',
		'20150830',
		'us-east-1',
		'iam'
	);

	expect(bin2hex($key))->toBe('c4afb1cc5771d871763a393e44b703571b55cc28424d1a5e86da6ed3c154a4b9');
});

it('produces the aws4_testsuite get-vanilla signature', function () {
	$authorization = AwsSecretsManagerProvider::sign(
		'service',
		'us-east-1',
		'GET',
		'/',
		'',
		array(
			'host'       => 'example.amazonaws.com',
			'x-amz-date' => '20150830T123600Z',
		),
		'',
		'AKIDEXAMPLE',
		'wJalrXUtnFEMI/K7MDENG+bPxRfiCYEXAMPLEKEY',
		'20150830T123600Z',
		'20150830'
	);

	expect($authorization)
		->toContain('Credential=AKIDEXAMPLE/20150830/us-east-1/service/aws4_request')
		->and($authorization)->toContain('SignedHeaders=host;x-amz-date')
		->and($authorization)->toContain('Signature=5fa00fa31553b73ebf1942676e86291e8372ff2a2260956d9b8aae1d763fbf31');
});

it('sorts signed headers and includes a security token when present', function () {
	$authorization = AwsSecretsManagerProvider::sign(
		'secretsmanager',
		'us-west-2',
		'POST',
		'/',
		'',
		array(
			'x-amz-target'         => 'secretsmanager.GetSecretValue',
			'host'                 => 'secretsmanager.us-west-2.amazonaws.com',
			'content-type'         => 'application/x-amz-json-1.1',
			'x-amz-date'           => '20200101T000000Z',
			'x-amz-security-token' => 'session-token',
		),
		'{"SecretId":"x"}',
		'AKID',
		'secret',
		'20200101T000000Z',
		'20200101'
	);

	expect($authorization)->toContain('SignedHeaders=content-type;host;x-amz-date;x-amz-security-token;x-amz-target');
});

it('selects the correct Secrets Manager endpoint per AWS partition', function () {
	$host = new ReflectionMethod(AwsSecretsManagerProvider::class, 'host');

	$driver = new AwsSecretsManagerProvider();

	expect($host->invoke($driver, array(), 'us-east-1'))->toBe('secretsmanager.us-east-1.amazonaws.com')
		->and($host->invoke($driver, array(), 'cn-north-1'))->toBe('secretsmanager.cn-north-1.amazonaws.com.cn')
		->and($host->invoke($driver, array(), 'cn-northwest-1'))->toBe('secretsmanager.cn-northwest-1.amazonaws.com.cn')
		->and($host->invoke($driver, array('endpoint' => 'https://vpce-abc.secretsmanager.us-east-1.vpce.amazonaws.com'), 'us-east-1'))
			->toBe('vpce-abc.secretsmanager.us-east-1.vpce.amazonaws.com');
});

it('names an AWS API error with or without a qualified exception type', function () {
	$error = new ReflectionMethod(AwsSecretsManagerProvider::class, 'apiError');
	$aws   = new AwsSecretsManagerProvider();

	expect($error->invoke($aws, 400, json_encode(['__type' => 'com.amazonaws.secretsmanager#ResourceNotFoundException'])))->toContain('ResourceNotFoundException (HTTP 400)')
		->and($error->invoke($aws, 400, json_encode(['__type' => 'AccessDeniedException'])))->toContain(': AccessDeniedException (HTTP 400)');
});
/** An AWS driver whose HTTP calls return a canned GetSecretValue response. */
class CredentialsCannedAwsProvider extends AwsSecretsManagerProvider {
	public string $response = '';

	protected function http(array $config, string $method, string $url, array $headers = [], ?string $body = null): array {
		return [200, $this->response, ''];
	}
}

it('fails a malformed AWS secret instead of resolving it to an empty value', function () {
	$aws    = new CredentialsCannedAwsProvider();
	$config = ['region' => 'us-east-1', 'access_key_id' => 'AKIDEXAMPLE', 'secret_access_key' => 'secret'];

	$aws->response = json_encode(['SecretBinary' => base64_encode('bin-secret')]);
	expect($aws->resolve($config, 'app/bin'))->toBe([true, 'bin-secret', '']);

	foreach ([['SecretBinary' => '%%% not base64 %%%'], ['SecretBinary' => ['x']], ['SecretString' => ['nested' => 'x']]] as $payload) {
		$aws->response = json_encode($payload);

		[$ok, $value] = $aws->resolve($config, 'app/bad');

		expect($ok)->toBeFalse()
			->and($value)->toBeNull();
	}
});