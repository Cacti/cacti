<?php

require_once dirname(__DIR__, 3) . '/Helpers/UnitStubs.php';
require_once dirname(__DIR__, 4) . '/include/vendor/autoload.php';
require_once dirname(__DIR__, 4) . '/lib/CactiOAuth.php';

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use IpwSystems\OAuth2\Client\Provider\EntraID;
use League\OAuth2\Client\Provider\Google;

it('returns null for unknown provider', function () {
    expect(CactiOAuth::getProvider('unknown', []))->toBeNull();
});

it('returns a Google provider correctly', function () {
    $params = [
        'clientId'     => 'id',
        'clientSecret' => 'secret',
        'redirectUri'  => 'uri'
    ];
    $provider = CactiOAuth::getProvider('google', $params);
    expect($provider)->toBeInstanceOf(Google::class);
});

it('returns a Keycloak provider correctly', function () {
    $params = [
        'clientId'     => 'id',
        'clientSecret' => 'secret',
        'redirectUri'  => 'uri',
        'authServerUrl' => 'http://localhost:8080/auth',
        'realm'         => 'master'
    ];
    $provider = CactiOAuth::getProvider('keycloak', $params);
    expect($provider)->toBeInstanceOf(\Stevenmaguire\OAuth2\Client\Provider\Keycloak::class);
});

it('returns default options for known providers', function () {
    $options = CactiOAuth::getDefaultOptions('google');
    expect($options)->toHaveKey('scope');
    expect($options['scope'])->toContain('https://mail.google.com/');
});

it('returns empty options for unknown providers', function () {
    expect(CactiOAuth::getDefaultOptions('unknown'))->toBeEmpty();
});

it('returns Microsoft, Azure, Yahoo providers', function () {
    $params = ['clientId' => 'id', 'clientSecret' => 'secret', 'redirectUri' => 'uri'];
    expect(CactiOAuth::getProvider('microsoft', $params))
        ->toBeInstanceOf(\Stevenmaguire\OAuth2\Client\Provider\Microsoft::class);
    expect(CactiOAuth::getProvider('azure', $params + ['tenantId' => 't']))
        ->toBeInstanceOf(EntraID::class);
    expect(CactiOAuth::getProvider('yahoo', $params))
        ->toBeInstanceOf(\Hayageek\OAuth2\Client\Provider\Yahoo::class);
});

it('returns expected default scopes per provider', function () {
    expect(CactiOAuth::getDefaultOptions('microsoft')['scope'])->toContain('wl.imap');
    expect(CactiOAuth::getDefaultOptions('azure')['scope'])->toContain('offline_access');
    expect(CactiOAuth::getDefaultOptions('keycloak'))->toBe([]);
});

it('returns null when provider name has wrong case', function () {
    $params = ['clientId' => 'id', 'clientSecret' => 'secret', 'redirectUri' => 'uri'];
    expect(CactiOAuth::getProvider('GOOGLE', $params))->toBeNull();
});

it('returns null for an empty provider name', function () {
    expect(CactiOAuth::getProvider('', []))->toBeNull();
});

it('returns the full Google scope set in defaults', function () {
    expect(CactiOAuth::getDefaultOptions('google')['scope'])->toContain('https://mail.google.com/');
});

it('returns both Microsoft scope entries in defaults', function () {
    $scope = CactiOAuth::getDefaultOptions('microsoft')['scope'];
    expect($scope)->toContain('wl.imap');
    expect($scope)->toContain('wl.offline_access');
});

it('returns both Azure scope entries in defaults', function () {
    $scope = CactiOAuth::getDefaultOptions('azure')['scope'];
    expect($scope)->toContain('https://outlook.office.com/SMTP.Send');
    expect($scope)->toContain('offline_access');
});

it('returns empty defaults for yahoo', function () {
    expect(CactiOAuth::getDefaultOptions('yahoo'))->toBe([]);
});

it('returns empty defaults for keycloak', function () {
    expect(CactiOAuth::getDefaultOptions('keycloak'))->toBe([]);
});

it('returns empty defaults for an unknown provider', function () {
    expect(CactiOAuth::getDefaultOptions('unknown'))->toBe([]);
});

it('returns empty defaults for an empty provider name', function () {
    expect(CactiOAuth::getDefaultOptions(''))->toBe([]);
});

it('runtime OAuth entrypoints load the flat CactiOAuth helper before use', function () {
    $oauth2 = file_get_contents(dirname(__DIR__, 4) . '/oauth2.php');
    $functions = file_get_contents(dirname(__DIR__, 4) . '/lib/functions.php');

    expect($oauth2)->toContain("require_once(CACTI_PATH_LIBRARY . '/CactiOAuth.php')")
        ->and($oauth2)->toContain('CactiOAuth::getProvider')
        ->and($functions)->toContain("require_once(CACTI_PATH_LIBRARY . '/CactiOAuth.php')")
        ->and($functions)->toContain('CactiOAuth::getProvider');
});

it('OAuth callbacks fail closed when the session state is absent or mismatched', function () {
    $oauth2 = file_get_contents(dirname(__DIR__, 4) . '/oauth2.php');

    expect($oauth2)->toContain("empty(\$_SESSION['oauth2state'])")
        ->and($oauth2)->toContain('hash_equals((string) $_SESSION[\'oauth2state\'], (string) grv(\'state\'))')
        ->and($oauth2)->toContain("unset(\$_SESSION['oauth2state']);");
});

/**
 * Build the stored Azure provider with an HTTP client that records token requests.
 *
 * @param array $history Receives each request sent by the provider.
 */
function cactiOAuthRecordingEntraProvider(array &$history): EntraID {
    $provider = CactiOAuth::getProvider('azure', [
        'clientId'     => 'client-id',
        'clientSecret' => 'client-secret',
        'redirectUri'  => 'https://cacti.example/oauth2.php',
        'tenantId'     => 'tenant-id',
    ]);
    $handler = HandlerStack::create(new MockHandler([
        new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'access_token'  => 'access-token',
            'refresh_token' => 'refresh-token',
            'expires_in'    => 3600,
            'token_type'    => 'Bearer',
        ])),
    ]));
    $handler->push(Middleware::history($history));
    $provider->setHttpClient(new Client(['handler' => $handler]));

    return $provider;
}

beforeEach(function () {
    $this->savedSession = $_SESSION ?? null;
    $_SESSION           = [];
});

afterEach(function () {
    if ($this->savedSession === null) {
        unset($_SESSION);
    } else {
        $_SESSION = $this->savedSession;
    }
});

it('sends stored Azure settings to the Entra ID tenant endpoints with PKCE', function () {
    $provider = CactiOAuth::getProvider('azure', [
        'clientId'     => 'client-id',
        'clientSecret' => 'client-secret',
        'redirectUri'  => 'https://cacti.example/oauth2.php',
        'tenantId'     => 'tenant-id',
    ]);
    $url = $provider->getAuthorizationUrl(CactiOAuth::getDefaultOptions('azure'));
    parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

    expect($url)->toStartWith('https://login.microsoftonline.com/tenant-id/oauth2/v2.0/authorize?')
        ->and($provider->getBaseAccessTokenUrl([]))->toBe('https://login.microsoftonline.com/tenant-id/oauth2/v2.0/token')
        ->and($query['client_id'])->toBe('client-id')
        ->and($query['redirect_uri'])->toBe('https://cacti.example/oauth2.php')
        ->and($query['scope'])->toBe('https://outlook.office.com/SMTP.Send offline_access')
        ->and($query['response_mode'])->toBe('query')
        ->and($query['code_challenge_method'])->toBe('S256')
        ->and($query['code_challenge'])->not->toBe('')
        ->and($provider->getPkceCode())->toBeString();
});

it('carries the Entra ID PKCE verifier from the redirect to the code exchange', function () {
    $history  = [];
    $redirect = cactiOAuthRecordingEntraProvider($history);
    $redirect->getAuthorizationUrl(CactiOAuth::getDefaultOptions('azure'));
    CactiOAuth::rememberPkceCode($redirect);

    expect($_SESSION['oauth2pkce'])->toBe($redirect->getPkceCode());

    $callback = cactiOAuthRecordingEntraProvider($history);
    CactiOAuth::restorePkceCode($callback);
    $token = $callback->getAccessToken('authorization_code', ['code' => 'auth-code']);
    parse_str((string) $history[0]['request']->getBody(), $body);

    expect($_SESSION)->not->toHaveKey('oauth2pkce')
        ->and($token->getRefreshToken())->toBe('refresh-token')
        ->and((string) $history[0]['request']->getUri())->toBe('https://login.microsoftonline.com/tenant-id/oauth2/v2.0/token')
        ->and($body['grant_type'])->toBe('authorization_code')
        ->and($body['code'])->toBe('auth-code')
        ->and($body['code_verifier'])->toBe($redirect->getPkceCode());
});

it('refreshes a stored Entra ID token without a PKCE verifier', function () {
    $history  = [];
    $provider = cactiOAuthRecordingEntraProvider($history);
    $provider->getAccessToken('refresh_token', ['refresh_token' => 'stored-refresh-token']);
    parse_str((string) $history[0]['request']->getBody(), $body);

    expect($body['grant_type'])->toBe('refresh_token')
        ->and($body['refresh_token'])->toBe('stored-refresh-token')
        ->and($body['client_secret'])->toBe('client-secret')
        ->and($body)->not->toHaveKey('code_verifier');
});

it('stores no PKCE verifier for providers that do not use PKCE and clears a stale one', function () {
    $_SESSION['oauth2pkce'] = 'stale-verifier';
    $provider               = CactiOAuth::getProvider('google', ['clientId' => 'id', 'clientSecret' => 'secret', 'redirectUri' => 'uri']);
    $provider->getAuthorizationUrl();
    CactiOAuth::rememberPkceCode($provider);

    expect($_SESSION)->not->toHaveKey('oauth2pkce');
});

it('ignores a missing or non-string saved PKCE verifier', function () {
    $provider = CactiOAuth::getProvider('azure', ['clientId' => 'id', 'clientSecret' => 'secret', 'tenantId' => 't']);
    CactiOAuth::restorePkceCode($provider);

    $_SESSION['oauth2pkce'] = ['not-a-string'];
    CactiOAuth::restorePkceCode($provider);

    expect($provider->getPkceCode())->toBeNull()
        ->and($_SESSION)->not->toHaveKey('oauth2pkce');
});

it('OAuth redirect and callback keep the PKCE verifier only for one exchange', function () {
    $oauth2 = file_get_contents(dirname(__DIR__, 4) . '/oauth2.php');

    expect($oauth2)->toContain('CactiOAuth::rememberPkceCode($provider);')
        ->and($oauth2)->toContain("unset(\$_SESSION['oauth2state'], \$_SESSION['oauth2pkce']);")
        ->and(strpos($oauth2, 'CactiOAuth::restorePkceCode($provider);'))
        ->toBeLessThan(strpos($oauth2, '$provider->getAccessToken('));
});

it('builds the Entra ID provider when the tenant ID setting was never saved', function () {
    $oauth2    = file_get_contents(dirname(__DIR__, 4) . '/oauth2.php');
    $functions = file_get_contents(dirname(__DIR__, 4) . '/lib/functions.php');
    $tenantId  = null;

    expect(CactiOAuth::getProvider('azure', ['clientId' => 'id', 'clientSecret' => 'secret', 'tenantId' => (string) $tenantId]))
        ->toBeInstanceOf(EntraID::class)
        ->and($oauth2)->toContain('$params[\'tenantId\'] = (string) $tenantId;')
        ->and($functions)->toContain('$params[\'tenantId\'] = (string) $tenantId;');
});
