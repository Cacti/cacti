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

namespace Cacti\Auth;

use Firebase\JWT\JWK;
use Firebase\JWT\JWT;

/**
 * OpenID Connect Login Provider (Authorization Code + PKCE).
 *
 * Every outbound call (discovery document, JWKS, token exchange, userinfo)
 * goes through cacti_http(), Cacti's SSRF-hardened fetch helper, rather than
 * a bundled client library that would make its own raw HTTP calls.
 * firebase/php-jwt is used only for what it is good at: verifying the ID
 * token's signature and decoding its claims.
 *
 * An account is linked to the ID token's issuer and subject the first time it
 * signs in (see the user_auth_identity table). Later sign-ins resolve the
 * account from that link, not from the username claim, so a changed or
 * colliding username claim cannot move a person onto someone else's account.
 */
class OpenIdLoginProvider extends AbstractLoginProvider implements RedirectLoginProviderInterface {
	/** The path OpenID Connect Discovery appends to an issuer URL. */
	public const WELL_KNOWN_PATH = '/.well-known/openid-configuration';

	/** Seconds of clock difference tolerated on exp, nbf and iat. */
	public const CLOCK_SKEW = 60;

	/** The account is already linked to this issuer and subject. */
	public const LINK_KEPT = 'kept';

	/** No account of the claimed name exists; one is provisioned. */
	public const LINK_NEW = 'new';

	/** A never-linked account is linked by Link Accounts Created Before Identity Linking. */
	public const LINK_LEGACY = 'legacy';

	/** An existing account is adopted by Link Existing Accounts. */
	public const LINK_EXISTING = 'existing';

	/** Days after Link Accounts Created Before Identity Linking is turned on that it stops linking. */
	public const LEGACY_LINK_DAYS = 90;

	/**
	 * The only realms an automatically linked account may hold: View Graphs (7),
	 * Update Profile (20), External Links (24), Realtime Graphs (25), Show
	 * Graph Action Icons (27) and Show User Help Links (28), as numbered in
	 * include/global_arrays.php. Any other core realm, and every plugin realm,
	 * means the account needs Link Existing Accounts.
	 */
	private const VIEWER_REALMS = [7, 20, 24, 25, 27, 28];

	/**
	 * Asymmetric ID token signature algorithms and the JWK key types that can
	 * carry them. HMAC algorithms are absent on purpose: a JWKS is public, so a
	 * token "signed" with a published key as an HMAC secret proves nothing.
	 */
	private const SIGNING_ALGORITHMS = [
		'RS256' => 'RSA',
		'RS384' => 'RSA',
		'RS512' => 'RSA',
		'PS256' => 'RSA',
		'ES256' => 'EC',
		'ES384' => 'EC',
		'EdDSA' => 'OKP',
	];

	public static function collectParameters(): array {
		// A provider saved for the first time has created no account, so the
		// setting stays off until it exists. Any account already in its realm
		// belongs to a deleted provider whose id the database handed out again.
		return self::legacyLinkWindow(isrv('oidc_link_legacy') && (int) gnrv('id') > 0, self::storedParameters((int) gnrv('id'))) + [
			// no-validation: OAuth2 client identifier issued by the IdP, free text
			'client_id'       => form_input_validate(gnrv('client_id'), 'client_id', '', true, 3),
			// The form never renders the stored secret: blank keeps it, '_clear' blanks it.
			'client_secret'   => form_secret_value('client_secret', self::existingParameter((int) gnrv('id'), 'client_secret')),
			// no-validation: space-delimited OAuth2 scope list, free text
			'scopes'          => form_input_validate(gnrv('scopes'), 'scopes', '', true, 3),
			// no-validation: scheme is enforced separately in discover() (HTTPS required)
			'discovery_url'   => form_input_validate(gnrv('discovery_url'), 'discovery_url', '', true, 3),
			'claim_username'  => gnrv('oidc_claim_username'),
			'claim_full_name' => gnrv('oidc_claim_full_name'),
			'claim_email'     => gnrv('oidc_claim_email'),
			'group_claim'     => gnrv('oidc_group_claim'),
			'group_name'      => gnrv('oidc_group_name'),
			'link_existing'   => isrv('oidc_link_existing') ? 'on' : '',
			'private_network' => isrv('oidc_private_network') ? 'on' : '',
		];
	}

	/**
	 * The Link Accounts Created Before Identity Linking setting and its window.
	 *
	 * Turning the setting on records when, and recordLegacyAccounts() then
	 * records which accounts exist. Only those accounts can be linked
	 * automatically, and only for LEGACY_LINK_DAYS. Saving with the setting
	 * still on keeps the original window, so re-saving a provider cannot extend
	 * it; turning it off clears it. The 1.3.0 upgrade does the same for
	 * providers that already existed.
	 *
	 * @param bool  $on     Whether the setting is on after the save.
	 * @param array $stored The provider's parameters before the save.
	 *
	 * @return array{link_legacy: string, link_legacy_since: int}
	 */
	public static function legacyLinkWindow(bool $on, array $stored): array {
		if (!$on) {
			return ['link_legacy' => '', 'link_legacy_since' => 0];
		}

		if (($stored['link_legacy'] ?? '') === 'on' && (int) ($stored['link_legacy_since'] ?? 0) > 0) {
			return ['link_legacy' => 'on', 'link_legacy_since' => (int) $stored['link_legacy_since']];
		}

		return ['link_legacy' => 'on', 'link_legacy_since' => time()];
	}

	/**
	 * Record the accounts Link Accounts Created Before Identity Linking covers.
	 *
	 * login_providers.php calls this after a successful save. A window that
	 * just started records the ids of the provider's accounts that exist at
	 * that moment, so an account created later is never linked automatically,
	 * even one that reuses a deleted id. Turning the setting off forgets them.
	 * A window kept from before the save keeps its accounts.
	 *
	 * The window is stored before the accounts are recorded, so a sign-in in
	 * between finds no recorded account and is refused rather than allowed.
	 *
	 * @param int   $id     The saved login_providers.id.
	 * @param array $before The parameters stored before the save.
	 * @param array $saved  The parameters just saved.
	 *
	 * @return bool False when the accounts could not be recorded.
	 */
	public static function recordLegacyAccounts(int $id, array $before, array $saved): bool {
		$wasOn = ($before['link_legacy'] ?? '') === 'on';
		$isOn  = ($saved['link_legacy'] ?? '')  === 'on';

		if ($isOn === $wasOn && (!$isOn || (int) ($saved['link_legacy_since'] ?? 0) === (int) ($before['link_legacy_since'] ?? 0))) {
			return true;
		}

		$recorded = db_execute_prepared('DELETE FROM user_auth_identity_legacy WHERE provider_id = ?', [$id]) !== false;

		if ($isOn && $recorded) {
			$recorded = db_execute_prepared('INSERT INTO user_auth_identity_legacy (provider_id, user_id)
				SELECT ?, id
				FROM user_auth
				WHERE realm = ?',
				[$id, 1000 + $id]) !== false;
		}

		if (!$recorded) {
			cacti_log(sprintf("SECURITY: the accounts covered by 'Link Accounts Created Before Identity Linking' for Login Provider id %d could not be recorded, so none will be linked automatically. Turning the setting off and on again retries, but starts a new 90-day window over the accounts that exist then", $id), false, 'AUTH');
		}

		return $recorded;
	}

	/**
	 * Describe the automatic linking window for the provider's settings help.
	 *
	 * @param array $parameters The provider's stored parameters.
	 *
	 * @return string The window, or '' when the setting is off.
	 */
	public static function legacyLinkStatus(array $parameters): string {
		$since = (int) ($parameters['link_legacy_since'] ?? 0);

		if (($parameters['link_legacy'] ?? '') !== 'on' || $since <= 0) {
			return '';
		}

		$until = $since + self::LEGACY_LINK_DAYS * 86400;

		if (time() >= $until) {
			return __('Automatic linking ended on %s. Use Link Existing Accounts for any account still unlinked.', date('Y-m-d', $until));
		}

		return __('Automatic linking covers accounts that existed on %s and stops on %s.', date('Y-m-d', $since), date('Y-m-d', $until));
	}

	/**
	 * Log changes to a provider's security-relevant settings.
	 *
	 * login_providers.php calls this after a successful save, so the Cacti log
	 * records who let a provider reach private addresses or link existing
	 * accounts, and when.
	 *
	 * @param int    $id     The saved login_providers.id.
	 * @param string $name   The provider's name.
	 * @param array  $before The parameters stored before the save.
	 * @param array  $saved  The parameters just saved.
	 */
	public static function logSettingChanges(int $id, string $name, array $before, array $saved): void {
		$settings = [
			'private_network' => 'Allow a Private Network Address',
			'link_legacy'     => 'Link Accounts Created Before Identity Linking',
			'link_existing'   => 'Link Existing Accounts',
		];

		$user = db_fetch_cell_prepared('SELECT username FROM user_auth WHERE id = ?', [(int) ($_SESSION[SESS_USER_ID] ?? 0)]);

		foreach ($settings as $key => $label) {
			$after = (string) ($saved[$key] ?? '');

			if ($after === (string) ($before[$key] ?? '')) {
				continue;
			}

			cacti_log(sprintf("SECURITY: User '%s' turned %s '%s' for Login Provider '%s' (id %d)",
				(string) $user, $after === 'on' ? 'on' : 'off', $label, $name, $id), false, 'AUTH');
		}
	}

	public function getButtonLabel(): string {
		return $this->buttonLabel !== '' ? $this->buttonLabel : $this->getName();
	}

	/**
	 * Automatic User Group assignment needs a configured group claim; without
	 * one complete() reports no groups, so a saved rule could only ever
	 * evaluate to non-membership and strip the user from the group.
	 */
	public function supportsAutoAssignment(): bool {
		return (string) $this->param('group_claim') !== '';
	}

	public function initiate(): never {
		$this->startAuthorization('');
	}

	public function challenge(string $challengeId): never {
		$this->startAuthorization($challengeId);
	}

	private function startAuthorization(string $challengeId): never {
		$discovery = $this->discover();

		$verifier  = rtrim(strtr(base64_encode(random_bytes(64)), '+/', '-_'), '=');
		$challenge = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
		$state     = bin2hex(random_bytes(16));
		$nonce     = bin2hex(random_bytes(16));

		$_SESSION['sess_oidc_' . $this->getId()] = [
			'challenge' => $challengeId,
			'state'     => $state,
			'nonce'     => $nonce,
			'verifier'  => $verifier,
			// Carried across the IdP redirect since the login form's checkbox
			// state cannot otherwise survive the round trip.
			'remember' => isrv('remember_me'),
		];

		$parameters = [
			'response_type'         => 'code',
			'client_id'             => $this->param('client_id'),
			'redirect_uri'          => $this->redirectUri(),
			'scope'                 => $this->param('scopes', 'openid profile email'),
			'state'                 => $state,
			'nonce'                 => $nonce,
			'code_challenge'        => $challenge,
			'code_challenge_method' => 'S256',
		];

		if ($challengeId !== '') {
			$parameters['prompt']  = 'login';
			$parameters['max_age'] = 0;
		}

		$query = http_build_query($parameters);

		header('Location: ' . $discovery['authorization_endpoint'] . '?' . $query);

		exit;
	}

	public function complete(): LoginResult {
		$saved = $_SESSION['sess_oidc_' . $this->getId()] ?? null;

		unset($_SESSION['sess_oidc_' . $this->getId()]);

		if (!is_array($saved) || !self::nonEmptyStrings($saved, ['state', 'nonce', 'verifier'])) {
			return LoginResult::failure(__('Access Denied!  Login Failed.'));
		}

		if (!hash_equals($saved['state'], (string) gnrv('state'))) {
			if ($this->debugEnabled) {
				cacti_log('OIDC: state mismatch on callback for provider \'' . $this->getName() . '\'', false, 'AUTH');
			}

			return LoginResult::failure(__('Access Denied!  Login Failed.'));
		}

		$code = (string) gnrv('code');

		if ($code === '') {
			return LoginResult::failure(__('Access Denied!  Login Failed.'));
		}

		$discovery = $this->discover();

		$token = cacti_http('POST', $discovery['token_endpoint'], $this->httpOptions() + [
			'headers' => ['Content-Type: application/x-www-form-urlencoded'],
			'body'    => http_build_query([
				'grant_type'    => 'authorization_code',
				'code'          => $code,
				'redirect_uri'  => $this->redirectUri(),
				'client_id'     => $this->param('client_id'),
				'client_secret' => $this->param('client_secret'),
				'code_verifier' => $saved['verifier'],
			]),
		]);

		if (!$token['success']) {
			if ($this->debugEnabled) {
				cacti_log('OIDC: token exchange failed for provider \'' . $this->getName() . '\': ' . $token['error'], false, 'AUTH');
			}

			return LoginResult::failure(__('Access Denied!  Login Failed.'));
		}

		$tokens = json_decode($token['body'], true);

		if (!is_array($tokens) || empty($tokens['id_token'])) {
			return LoginResult::failure(__('Access Denied!  Login Failed.'));
		}

		$claims = $this->verifyIdToken((string) $tokens['id_token'], $discovery, $saved['nonce']);

		if ($claims === null) {
			if ($this->debugEnabled) {
				cacti_log('OIDC: ID token verification failed for provider \'' . $this->getName() . '\'', false, 'AUTH');
			}

			return LoginResult::failure(__('Access Denied!  Login Failed.'));
		}

		// Only the signed ID token supplies authentication-time evidence, and
		// only its issuer and subject identify the person: the UserInfo merge
		// below must not be able to replace either.
		$authenticatedAt = is_int($claims['auth_time'] ?? null) ? $claims['auth_time'] : 0;
		$issuer          = (string) $claims['iss'];
		$subject         = (string) $claims['sub'];

		if (!empty($tokens['access_token']) && !empty($discovery['userinfo_endpoint'])) {
			$userinfo = cacti_http('GET', $discovery['userinfo_endpoint'], $this->httpOptions() + [
				'headers' => ['Authorization: Bearer ' . $tokens['access_token']],
			]);

			if ($userinfo['success']) {
				$decoded = json_decode($userinfo['body'], true);

				// The UserInfo response is a second, separate credential-bearing
				// fetch; only trust it when its subject matches the already-verified
				// ID token, or a substituted/inconsistent response could overwrite
				// identity claims such as sub/preferred_username.
				if (is_array($decoded) && isset($decoded['sub']) && hash_equals($subject, (string) $decoded['sub'])) {
					$claims = array_merge($claims, $decoded);
				}
			}
		}

		$linked   = $this->findLinkedUsername($issuer, $subject);
		$username = $linked ?? $this->resolveUsername($claims);

		// user_auth.username is varchar(50) and compares without trailing
		// spaces, so a longer or padded claim could create a second row that
		// matches an existing account.
		if ($username === '' || ($linked === null && !self::storableUsername($username))) {
			return LoginResult::failure(__('Access Denied!  Login Failed.'));
		}

		// An account already linked to another subject at this issuer belongs to
		// someone else, whatever the username claim says.
		if ($linked === null && $this->usernameLinkedToOtherSubject($issuer, $subject, $username)) {
			if ($this->debugEnabled) {
				cacti_log('OIDC: username claim for provider \'' . $this->getName() . '\' names an account linked to a different subject', false, 'AUTH');
			}

			return LoginResult::failure(__('Access Denied!  Login Failed.'));
		}

		$link = $linked === null ? $this->existingAccountLink($issuer, $username) : self::LINK_KEPT;

		if ($link === null) {
			return LoginResult::failure(__('Access Denied!  Login Failed.'));
		}

		$groupClaim   = (string) $this->param('group_claim');
		$memberships  = $groupClaim !== '' ? self::scalarList($claims[$groupClaim] ?? []) : [];

		if (!$this->groupMembershipAllows($memberships, (string) $this->param('group_name'))) {
			return LoginResult::failure(__('Access Denied!  You are not a member of the required group.'));
		}

		return LoginResult::fromVerifiedAssertion($username, [
			'full_name' => self::scalarClaim($claims, (string) $this->param('claim_full_name', 'name')),
			'email'     => self::scalarClaim($claims, (string) $this->param('claim_email', 'email')),
			// The OpenID group claim values feed automatic User Group
			// assignment at login time (see AbstractLoginProvider::applyAutoAssignments()).
			'groups'    => $memberships,
			// login_sso_complete() links the account to these once it has
			// passed the enabled and access checks.
			'issuer'    => $issuer,
			'subject'   => $subject,
			// How the account came to this identity, for the link audit log.
			'link'      => $link,
		], (bool) ($saved['remember'] ?? false),
			$authenticatedAt, $saved['challenge'] ?? '');
	}

	/**
	 * Choose the Cacti username for a person who has no linked account yet.
	 *
	 * The configured claim (preferred_username by default) is used when the
	 * IdP sends it; a configured email claim counts only when the IdP marks it
	 * verified. Otherwise the email address is used, again only when verified,
	 * and finally the subject identifier.
	 *
	 * @param array $claims The verified ID token claims merged with UserInfo.
	 *
	 * @return string The username, or '' when none can be trusted.
	 */
	protected function resolveUsername(array $claims): string {
		$configured = trim((string) $this->param('claim_username', 'preferred_username'));
		$configured = $configured !== '' ? $configured : 'preferred_username';
		$verified   = $claims['email_verified'] ?? null;
		$value      = self::scalarClaim($claims, $configured);

		if ($value !== '') {
			// An address the IdP does not report as verified must not name an account.
			return ($configured === 'email' && $verified !== true && $verified !== 'true') ? '' : $value;
		}

		$email = self::scalarClaim($claims, 'email');

		if ($email !== '' && ($verified === true || $verified === 'true')) {
			return $email;
		}

		return self::scalarClaim($claims, 'sub');
	}

	/**
	 * Find the account already linked to an issuer and subject.
	 *
	 * @param string $issuer  The verified ID token issuer.
	 * @param string $subject The verified ID token subject.
	 *
	 * @return string|null The linked account's username, or null when none is linked.
	 */
	protected function findLinkedUsername(string $issuer, string $subject): ?string {
		$username = db_fetch_cell_prepared('SELECT ua.username
			FROM user_auth_identity AS uai
			INNER JOIN user_auth AS ua
			ON ua.id = uai.user_id
			WHERE uai.provider_id = ?
			AND uai.issuer = ?
			AND uai.subject = ?
			AND ua.realm = ?',
			[$this->getId(), $issuer, $subject, $this->realm()]);

		return is_string($username) && $username !== '' ? $username : null;
	}

	/**
	 * Tell whether an account in this provider's realm is linked to another subject.
	 *
	 * @param string $issuer   The verified ID token issuer.
	 * @param string $subject  The verified ID token subject.
	 * @param string $username The username the claims resolved to.
	 *
	 * @return bool True when the account exists and is linked to a different
	 *              subject at this issuer, or when the lookup failed.
	 */
	protected function usernameLinkedToOtherSubject(string $issuer, string $subject, string $username): bool {
		$linked = db_fetch_cell_prepared('SELECT COUNT(*)
			FROM user_auth_identity AS uai
			INNER JOIN user_auth AS ua
			ON ua.id = uai.user_id
			WHERE uai.provider_id = ?
			AND uai.issuer = ?
			AND uai.subject != ?
			AND ua.username = ?
			AND ua.realm = ?',
			[$this->getId(), $issuer, $subject, $username, $this->realm()]);

		// A query that failed must not read as "linked to nobody else".
		return $linked === false || (int) $linked > 0;
	}

	/**
	 * Decide whether a sign-in with no identity link may use an existing account.
	 *
	 * Only accounts in this provider's own realm are considered; a local, LDAP
	 * or other provider's account is never adopted. With no such account the
	 * sign-in provisions a new one, and more than one account of that name is
	 * ambiguous and refused.
	 *
	 * An account that has never had an identity link was created before links
	 * existed. With Link Accounts Created Before Identity Linking on, it is
	 * linked on this sign-in once login_sso_complete() has applied the enabled,
	 * locked and access checks. That trusts the username claim once, as Cacti
	 * did before identity links, so the setting is off for new providers. Any
	 * other existing account, or a never-linked one with that setting off, is
	 * adopted only when Link Existing Accounts is on.
	 *
	 * Callers have already refused an account linked to another subject at
	 * this issuer.
	 *
	 * @param string $issuer   The verified ID token issuer.
	 * @param string $username The username the claims resolved to.
	 *
	 * @return string|null A LINK_* reason when the sign-in may continue, or null to refuse it.
	 */
	protected function existingAccountLink(string $issuer, string $username): ?string {
		$accounts = db_fetch_assoc_prepared('SELECT ua.id, ua.username,
			CASE WHEN EXISTS (SELECT 1 FROM user_auth_identity AS uai WHERE uai.user_id = ua.id) THEN 1 ELSE 0 END AS linked
			FROM user_auth AS ua
			WHERE ua.username = ?
			AND ua.realm = ?',
			[$username, $this->realm()]);

		// This lookup is all that keeps an existing account from being adopted
		// or provisioned over, so a query that failed must refuse the sign-in
		// rather than read as "no such account".
		if (!is_array($accounts)) {
			cacti_log(sprintf("OIDC: the account lookup for provider '%s' failed, so the sign-in is refused", $this->getName()), false, 'AUTH');

			return null;
		}

		$total = cacti_sizeof($accounts);

		if ($total > 1) {
			cacti_log(sprintf("OIDC: username claim for provider '%s' matches %d accounts in its realm, so none is linked", $this->getName(), $total), false, 'AUTH');

			return null;
		}

		if ($total === 0) {
			return self::LINK_NEW;
		}

		// The column's collation equates names that differ in case, accents,
		// width or invisible characters, so a different name chosen at the IdP
		// could otherwise match. Only an exact match may adopt the account.
		if ((string) $accounts[0]['username'] !== $username) {
			cacti_log(sprintf("OIDC: username claim for provider '%s' only resembles the account '%s' in its realm, so it is not linked", $this->getName(), $accounts[0]['username']), false, 'AUTH');

			return null;
		}

		$linked = (int) $accounts[0]['linked'];

		if ($linked === 0 && $this->param('link_legacy') === 'on') {
			$refusal = $this->legacyLinkRefusal((int) $accounts[0]['id']);

			if ($refusal === '') {
				return self::LINK_LEGACY;
			}

			cacti_log(sprintf("OIDC: account '%s' of provider '%s' is not linked automatically because %s", $username, $this->getName(), $refusal), false, 'AUTH');
		}

		if ($this->param('link_existing') === 'on') {
			return self::LINK_EXISTING;
		}

		if ($linked === 0) {
			cacti_log(sprintf("OIDC: account '%s' of provider '%s' has never been linked to an identity at issuer '%s'. If the account was created by this provider, turn on Link Accounts Created Before Identity Linking; otherwise turn on Link Existing Accounts for a one-time adoption, but only if users cannot change the Username Claim", $username, $this->getName(), $issuer), false, 'AUTH');
		} elseif ($this->debugEnabled) {
			cacti_log('OIDC: username claim for provider \'' . $this->getName() . '\' names an account linked to another identity, and Link Existing Accounts is off', false, 'AUTH');
		}

		return null;
	}

	/**
	 * Explain why a never-linked account may not be linked automatically.
	 *
	 * @param int $userId The account's user_auth.id.
	 *
	 * @return string The reason, or '' when the account may be linked.
	 */
	private function legacyLinkRefusal(int $userId): string {
		$since = (int) $this->param('link_legacy_since', 0);

		if ($since <= 0 || time() >= $since + self::LEGACY_LINK_DAYS * 86400) {
			return 'the automatic linking window has ended; use Link Existing Accounts';
		}

		// Only an account recorded when the setting was turned on qualifies.
		// A failed lookup counts as not recorded.
		$recorded = db_fetch_cell_prepared('SELECT COUNT(*)
			FROM user_auth_identity_legacy
			WHERE provider_id = ?
			AND user_id = ?',
			[$this->getId(), $userId]);

		if ((int) $recorded !== 1) {
			return 'it did not exist when automatic linking was turned on';
		}

		// Realms from a disabled group count too: re-enabling the group would
		// otherwise grant them to an account linked to someone else.
		$otherRealms = db_fetch_cell_prepared('SELECT COUNT(*) FROM (
			SELECT realm_id
			FROM user_auth_realm
			WHERE user_id = ?
			AND realm_id NOT IN (?, ?, ?, ?, ?, ?)
			UNION ALL
			SELECT uagr.realm_id
			FROM user_auth_group_realm AS uagr
			INNER JOIN user_auth_group_members AS uagm
			ON uagm.group_id = uagr.group_id
			WHERE uagm.user_id = ?
			AND uagr.realm_id NOT IN (?, ?, ?, ?, ?, ?)
		) AS other_realms',
			[$userId, ...self::VIEWER_REALMS, $userId, ...self::VIEWER_REALMS]);

		// A failed lookup counts as holding other realms.
		if ($otherRealms === false || (int) $otherRealms > 0) {
			return 'it holds permissions beyond viewing graphs; use Link Existing Accounts';
		}

		return '';
	}

	/**
	 * Tell whether a username fits user_auth.username exactly.
	 *
	 * @param string $username The username the claims resolved to.
	 *
	 * @return bool True when it has at most 50 characters, no surrounding
	 *              whitespace and no control characters.
	 */
	private static function storableUsername(string $username): bool {
		return mb_strlen($username) <= 50 && trim($username) === $username && !preg_match('/[\x00-\x1F\x7F]/', $username);
	}

	/**
	 * Tell whether linking an account to the asserted identity would fail.
	 *
	 * login_sso_complete() asks this before it changes the account's groups,
	 * so a sign-in that cannot be linked leaves the account untouched.
	 *
	 * @param int   $userId The user_auth.id about to sign in.
	 * @param array $claims The LoginResult claims, carrying issuer and subject.
	 *
	 * @return bool True when the subject belongs to another account or the
	 *              account to another subject at this issuer, or when the
	 *              lookup failed.
	 */
	public function identityConflicts(int $userId, array $claims): bool {
		$conflicts = db_fetch_cell_prepared('SELECT COUNT(*)
			FROM user_auth_identity AS uai
			INNER JOIN user_auth AS ua
			ON ua.id = uai.user_id
			WHERE uai.provider_id = ?
			AND uai.issuer = ?
			AND ua.realm = ?
			AND ((uai.subject = ? AND uai.user_id != ?) OR (uai.subject != ? AND uai.user_id = ?))',
			[$this->getId(), (string) ($claims['issuer'] ?? ''), $this->realm(),
				(string) ($claims['subject'] ?? ''), $userId, (string) ($claims['subject'] ?? ''), $userId]);

		// A query that failed must not let the account's groups change before
		// linkIdentity() refuses the sign-in.
		return $conflicts === false || (int) $conflicts > 0;
	}

	/**
	 * Link an account to the issuer and subject it just signed in with.
	 *
	 * A link left behind by an account that no longer exists in this realm is
	 * dropped first. The insert is ignored when the subject or the account is
	 * already linked, so the result is read back: two first sign-ins racing for
	 * the same account cannot both succeed.
	 *
	 * @param int   $userId The user_auth.id that signed in.
	 * @param array $claims The LoginResult claims, carrying issuer and subject.
	 *
	 * @return bool True when the account is linked to exactly this issuer and subject.
	 */
	public function linkIdentity(int $userId, array $claims): bool {
		$issuer  = (string) ($claims['issuer'] ?? '');
		$subject = (string) ($claims['subject'] ?? '');

		// The columns are varbinary(255); a longer value cannot be stored exactly.
		if ($userId <= 0 || $issuer === '' || $subject === '' || strlen($issuer) > 255 || strlen($subject) > 255) {
			return false;
		}

		$key = [$this->getId(), $issuer, $subject];

		if ((int) db_fetch_cell_prepared('SELECT COUNT(*)
			FROM user_auth_identity
			WHERE provider_id = ?
			AND issuer = ?
			AND subject = ?
			AND user_id = ?',
			[...$key, $userId]) === 1) {
			return true;
		}

		db_execute_prepared('DELETE FROM user_auth_identity
			WHERE provider_id = ?
			AND issuer = ?
			AND subject = ?
			AND user_id NOT IN (SELECT id FROM user_auth WHERE realm = ?)',
			[...$key, $this->realm()]);

		// The link is written only while the account exists, under a shared
		// lock on its row, so removeUnlinkedAccount() cannot delete the account
		// between this insert and its own check.
		db_execute_prepared('INSERT IGNORE INTO user_auth_identity
			(provider_id, issuer, subject, user_id)
			SELECT ?, ?, ?, id
			FROM user_auth
			WHERE id = ?
			AND realm = ?
			LOCK IN SHARE MODE',
			[...$key, $userId, $this->realm()]);

		$linked = (int) db_fetch_cell_prepared('SELECT COUNT(*)
			FROM user_auth_identity
			WHERE provider_id = ?
			AND issuer = ?
			AND subject = ?
			AND user_id = ?',
			[...$key, $userId]) === 1;

		if ($linked) {
			$reasons = [
				self::LINK_LEGACY   => ' because Link Accounts Created Before Identity Linking is on',
				self::LINK_EXISTING => ' because Link Existing Accounts is on',
			];

			cacti_log(sprintf("SECURITY: OIDC provider '%s' linked account '%s' (id %d) to issuer '%s' and subject '%s'%s",
				$this->getName(),
				(string) db_fetch_cell_prepared('SELECT username FROM user_auth WHERE id = ?', [$userId]),
				$userId, self::logSafe($issuer), self::logSafe($subject), $reasons[$claims['link'] ?? ''] ?? ''), false, 'AUTH');
		}

		return $linked;
	}

	/**
	 * Remove an account this sign-in just created when it could not be linked.
	 *
	 * The account is removed only while no identity is linked to it. Its
	 * user_auth row is locked first, and the check and the delete are one
	 * statement in the same transaction; linkIdentity() links only under a
	 * shared lock on that row, so a concurrent link either waits and finds no
	 * account or is seen by the check. The rows the template copy created are
	 * deleted in the same transaction, so none outlives the account under an id
	 * the database may hand out again; plugins are told after the commit, so a
	 * plugin statement cannot end the transaction early.
	 *
	 * @param int $userId The user_auth.id that user_copy() returned.
	 *
	 * @return bool True when the account was removed.
	 */
	public static function removeUnlinkedAccount(int $userId): bool {
		if ($userId <= 0 || !db_begin_transaction()) {
			return false;
		}

		// Without the row lock, for example after a lock wait timeout, nothing is removed.
		if ((int) db_fetch_cell_prepared('SELECT id FROM user_auth WHERE id = ? FOR UPDATE', [$userId]) !== $userId) {
			self::rollbackQuietly();

			return false;
		}

		$deleted = db_execute_prepared('DELETE FROM user_auth
			WHERE id = ?
			AND NOT EXISTS (SELECT 1 FROM user_auth_identity WHERE user_id = ?)',
			[$userId, $userId]) !== false && (int) db_affected_rows() === 1;

		if (!$deleted) {
			self::rollbackQuietly();

			return false;
		}

		user_remove_rows($userId);

		try {
			$committed = db_commit_transaction();
		} catch (\PDOException) {
			$committed = false;
		}

		if (!$committed) {
			self::rollbackQuietly();

			return false;
		}

		api_plugin_hook_function('user_remove', $userId);

		return true;
	}

	/**
	 * Roll back the open transaction, if the database still has one.
	 *
	 * A lock wait timeout can already have rolled it back, and PDO then throws
	 * on a second rollback.
	 */
	private static function rollbackQuietly(): void {
		try {
			db_rollback_transaction();
		} catch (\PDOException) {
		}
	}

	/**
	 * Make an IdP-supplied value safe for one Cacti log line.
	 *
	 * @param string $value The value.
	 *
	 * @return string The value with control characters replaced by '?'.
	 */
	private static function logSafe(string $value): string {
		return (string) preg_replace('/[\x00-\x1F\x7F]/', '?', $value);
	}

	/**
	 * The login realm of this provider's accounts.
	 *
	 * @return int 1000 plus the provider id.
	 */
	protected function realm(): int {
		return 1000 + $this->getId();
	}

	/**
	 * Read one claim as a string.
	 *
	 * @param array  $claims The claim set.
	 * @param string $name   The claim name.
	 *
	 * @return string The claim when it is a string or an integer, otherwise ''.
	 */
	private static function scalarClaim(array $claims, string $name): string {
		$value = $name !== '' ? ($claims[$name] ?? null) : null;

		return is_string($value) || is_int($value) ? (string) $value : '';
	}

	/**
	 * Read a group claim as a list of strings.
	 *
	 * @param mixed $value A single group name or a list of them.
	 *
	 * @return array<int, string> The string and integer entries, in order.
	 */
	private static function scalarList(mixed $value): array {
		$list = [];

		foreach ((array) $value as $entry) {
			if (is_string($entry) || is_int($entry)) {
				$list[] = (string) $entry;
			}
		}

		return $list;
	}

	/**
	 * Tell whether every named entry of an array is a non-empty string.
	 *
	 * @param array              $values The array to check.
	 * @param array<int, string> $keys   The entries that must be present.
	 *
	 * @return bool True when all of them are non-empty strings.
	 */
	private static function nonEmptyStrings(array $values, array $keys): bool {
		foreach ($keys as $key) {
			if (!is_string($values[$key] ?? null) || $values[$key] === '') {
				return false;
			}
		}

		return true;
	}

	/**
	 * Verify the ID token's signature (via the IdP's published JWKS) and
	 * standard claims (issuer, audience, nonce, expiry), returning its
	 * payload as an array on success or null on any validation failure.
	 *
	 * The JWKS is fetched on every sign-in rather than cached, so a key the
	 * IdP has rotated in is found and a key it has withdrawn stops working at
	 * once. Only asymmetric algorithms are accepted, and exp, iat, nbf are
	 * checked with CLOCK_SKEW seconds of tolerance.
	 *
	 * @param string $idToken       The compact-serialized ID token.
	 * @param array  $discovery     The validated discovery document.
	 * @param string $expectedNonce The nonce saved before the redirect.
	 *
	 * @return array|null The verified claims, or null when the token must be rejected.
	 */
	protected function verifyIdToken(string $idToken, array $discovery, string $expectedNonce): ?array {
		if ($expectedNonce === '') {
			return null;
		}

		$algorithm = self::headerAlgorithm($idToken);

		if ($algorithm === null) {
			return null;
		}

		$jwks = cacti_http('GET', $discovery['jwks_uri'], $this->httpOptions());

		if (!$jwks['success']) {
			return null;
		}

		$keySet = json_decode($jwks['body'], true);

		if (!is_array($keySet) || !is_array($keySet['keys'] ?? null)) {
			return null;
		}

		$usable      = self::signingKeys($keySet['keys'], $algorithm);
		$leeway      = JWT::$leeway;
		JWT::$leeway = self::CLOCK_SKEW;

		try {
			// A token without a kid can only name its key by being the sole
			// candidate; with several candidates it is ambiguous and rejected.
			$keys = self::headerKeyId($idToken) === null && count($usable) === 1
				? JWK::parseKey($usable[0]) ?? throw new \UnexpectedValueException('Unsupported JWK')
				: JWK::parseKeySet(['keys' => $usable]);

			$decoded = (array) JWT::decode($idToken, $keys);
		} catch (\Throwable) {
			return null;
		} finally {
			JWT::$leeway = $leeway;
		}

		// php-jwt checks exp/iat only when present; OpenID Connect requires both.
		if (!is_numeric($decoded['exp'] ?? null) || !is_numeric($decoded['iat'] ?? null)) {
			return null;
		}

		if (!is_string($decoded['sub'] ?? null) || $decoded['sub'] === '' || strlen($decoded['sub']) > 255) {
			return null;
		}

		// The issuer is stored in a varbinary(255) column, like the subject.
		if (!is_string($decoded['iss'] ?? null) || $discovery['issuer'] === '' || $decoded['iss'] !== $discovery['issuer'] || strlen($decoded['iss']) > 255) {
			return null;
		}

		$audience        = (array) ($decoded['aud'] ?? []);
		$clientId        = (string) $this->param('client_id');
		$audienceMatches = $clientId !== '' && in_array($clientId, $audience, true);

		if (!$audienceMatches) {
			return null;
		}

		// A multi-audience token MUST carry an azp identifying this client, and
		// an azp that is present but wrong is rejected even for a single audience.
		$azp = $decoded['azp'] ?? null;

		if ($azp !== null && (string) $azp !== $clientId) {
			return null;
		}

		if (count($audience) > 1 && $azp === null) {
			return null;
		}

		if (!hash_equals($expectedNonce, (string) ($decoded['nonce'] ?? ''))) {
			return null;
		}

		return $decoded;
	}

	/**
	 * Read the signature algorithm from an ID token header.
	 *
	 * @param string $idToken The compact-serialized ID token.
	 *
	 * @return string|null The algorithm when it is one this provider accepts, otherwise null.
	 */
	private static function headerAlgorithm(string $idToken): ?string {
		$alg = self::header($idToken)['alg'] ?? null;

		return is_string($alg) && isset(self::SIGNING_ALGORITHMS[$alg]) ? $alg : null;
	}

	/**
	 * Read the key identifier from an ID token header.
	 *
	 * @param string $idToken The compact-serialized ID token.
	 *
	 * @return string|null The kid when the header carries a non-empty string, otherwise null.
	 */
	private static function headerKeyId(string $idToken): ?string {
		$kid = self::header($idToken)['kid'] ?? null;

		return is_string($kid) && $kid !== '' ? $kid : null;
	}

	/**
	 * Decode the JOSE header of a compact-serialized token.
	 *
	 * @param string $idToken The compact-serialized ID token.
	 *
	 * @return array The header members, or [] when the header is not a JSON object.
	 */
	private static function header(string $idToken): array {
		$header = json_decode((string) base64_decode(strtr(explode('.', $idToken)[0], '-_', '+/'), true), true);

		return is_array($header) ? $header : [];
	}

	/**
	 * Select the JWKS entries that may verify a token signed with $algorithm.
	 *
	 * Encryption keys and symmetric (oct) keys are dropped. A key that names
	 * its own algorithm is kept only when that is $algorithm. Some IdPs, Entra
	 * ID among them, publish RSA keys with no alg member; such a key is given
	 * $algorithm when its key type and curve can carry it.
	 *
	 * @param array  $keys      The JWKS "keys" array.
	 * @param string $algorithm An entry of SIGNING_ALGORITHMS.
	 *
	 * @return array<int, array> The usable JWKs, each with an alg member.
	 */
	private static function signingKeys(array $keys, string $algorithm): array {
		$curves = ['ES256' => 'P-256', 'ES384' => 'P-384', 'EdDSA' => 'Ed25519'];
		$usable = [];

		foreach ($keys as $key) {
			if (!is_array($key) || ($key['use'] ?? 'sig') !== 'sig' || ($key['kty'] ?? '') !== self::SIGNING_ALGORITHMS[$algorithm]) {
				continue;
			}

			if (isset($curves[$algorithm]) && ($key['crv'] ?? '') !== $curves[$algorithm]) {
				continue;
			}

			if (($key['alg'] ?? $algorithm) !== $algorithm) {
				continue;
			}

			$key['alg'] = $algorithm;
			$usable[]   = $key;
		}

		return $usable;
	}

	/**
	 * The discovery document URL for the configured issuer.
	 *
	 * The setting accepts either the issuer URL or the full discovery URL.
	 *
	 * @return string The URL ending in WELL_KNOWN_PATH.
	 */
	protected function discoveryUrl(): string {
		$url = trim((string) $this->param('discovery_url'));

		return str_ends_with($url, self::WELL_KNOWN_PATH) ? $url : rtrim($url, '/') . self::WELL_KNOWN_PATH;
	}

	/**
	 * The cacti_http() options for every request to the IdP.
	 *
	 * With Private Network on, the configured issuer's origin (scheme, host and
	 * port) may resolve to a private or loopback address. No other origin may:
	 * an endpoint the discovery document places on another host still has to
	 * be public, and cacti_http() never follows a redirect.
	 *
	 * @return array The private_network_origins option, or [] when the setting is off.
	 */
	protected function httpOptions(): array {
		if ($this->param('private_network') !== 'on') {
			return [];
		}

		return ['private_network_origins' => [cacti_http_origin($this->discoveryUrl())]];
	}

	/**
	 * Fetch and validate the IdP's discovery document.
	 *
	 * The document's issuer must be the URL it was fetched from, less the
	 * well-known path, as OpenID Connect Discovery 1.0 section 4.3 requires.
	 * A trailing slash is ignored in that comparison only; the ID token's iss
	 * must still match the document's issuer exactly.
	 *
	 * @return array{authorization_endpoint: string, token_endpoint: string,
	 *               jwks_uri: string, issuer: string, userinfo_endpoint?: string}
	 */
	protected function discover(): array {
		$discoveryUrl = $this->discoveryUrl();

		if (!str_starts_with($discoveryUrl, 'https://')) {
			throw new \RuntimeException('OpenID discovery URL must use HTTPS');
		}

		$response = cacti_http('GET', $discoveryUrl, $this->httpOptions());

		if (!$response['success']) {
			throw new \RuntimeException('Unable to fetch OpenID discovery document');
		}

		$discovery = json_decode($response['body'], true);

		if (!is_array($discovery) || empty($discovery['authorization_endpoint']) || empty($discovery['token_endpoint']) || empty($discovery['jwks_uri'])) {
			throw new \RuntimeException('Invalid OpenID discovery document');
		}

		$issuer   = is_string($discovery['issuer'] ?? null) ? $discovery['issuer'] : '';
		$expected = substr($discoveryUrl, 0, -strlen(self::WELL_KNOWN_PATH));

		if ($issuer === '' || rtrim($issuer, '/') !== rtrim($expected, '/')) {
			throw new \RuntimeException('OpenID discovery issuer does not match the configured issuer URL');
		}

		// A discovery document served from a plain-HTTP issuer could point every
		// downstream endpoint at HTTP too, exposing the client secret,
		// authorization code, and tokens in transit and allowing key substitution.
		foreach (['authorization_endpoint', 'token_endpoint', 'jwks_uri', 'userinfo_endpoint'] as $endpoint) {
			if (!empty($discovery[$endpoint]) && !str_starts_with((string) $discovery[$endpoint], 'https://')) {
				throw new \RuntimeException('OpenID endpoint must use HTTPS: ' . $endpoint);
			}
		}

		$result = [
			'authorization_endpoint' => (string) $discovery['authorization_endpoint'],
			'token_endpoint'         => (string) $discovery['token_endpoint'],
			'jwks_uri'               => (string) $discovery['jwks_uri'],
			'issuer'                 => $issuer,
		];

		if (!empty($discovery['userinfo_endpoint'])) {
			$result['userinfo_endpoint'] = (string) $discovery['userinfo_endpoint'];
		}

		return $result;
	}

	protected function redirectUri(): string {
		return rtrim((string) read_config_option('base_url'), '/') . '/login_sso.php?action=callback&realm=' . (1000 + $this->getId());
	}
}
