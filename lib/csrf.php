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
 | This code is designed, written, and maintained by the Cacti Group. See  |
 | about.php and/or the AUTHORS file for specific developer information.   |
 +-------------------------------------------------------------------------+
 | http://www.cacti.net/                                                   |
 +-------------------------------------------------------------------------+
*/

use Cacti\Csrf\Clock;
use Cacti\Csrf\SystemClock;
use Cacti\Csrf\TokenFormat;
use Cacti\Csrf\TokenManager;

/* Loaded explicitly rather than through Composer: CSRF protection must not
   depend on include/vendor, which an interrupted update can leave incomplete. */
require_once __DIR__ . '/Csrf/Base64Url.php';
require_once __DIR__ . '/Csrf/Clock.php';
require_once __DIR__ . '/Csrf/SystemClock.php';
require_once __DIR__ . '/Csrf/CsrfException.php';
require_once __DIR__ . '/Csrf/InvalidTokenLifetime.php';
require_once __DIR__ . '/Csrf/SessionSecretStore.php';
require_once __DIR__ . '/Csrf/TokenFormat.php';
require_once __DIR__ . '/Csrf/TokenManager.php';

/**
 * CSRF token issuance and validation for Cacti.
 *
 * Tokens are signed with a random per-session secret held in $_SESSION by
 * Cacti\Csrf\TokenManager, and expire after the configured lifetime.  Every
 * token is minted under a single intention, reproducing csrf-magic's "one
 * token, valid anywhere" behaviour so existing forms and third-party plugins
 * keep working unchanged.
 */
final class CactiCsrfGuard {
	/**
	 * The single token scope.  Per-form intentions would need every form and
	 * plugin to say which one it posts, so every token is minted and checked
	 * under this id.
	 */
	public const string INTENTION_GLOBAL = 'cacti';

	/**
	 * The POST field name.  Third-party plugins read and write this name, so
	 * it is a compatibility contract and must not change.
	 */
	public const string INPUT_NAME = '__csrf_magic';

	/**
	 * csrf-magic's default hash.  It never set csrf_conf('hash'), so every
	 * token Cacti ever issued used sha1.
	 */
	private const string LEGACY_HASH = 'sha1';

	/** The token manager, or null while the guard is disabled. */
	private readonly ?TokenManager $manager;

	private string $scriptUrl = '';

	private string $nonce = '';

	private bool $isHtml = false;

	/**
	 * @param TokenManager|null $manager      Null leaves the guard disabled.
	 * @param bool              $enabled      False on the CLI, where there is no session
	 *                                        and no request to protect.
	 * @param string            $legacySecret The csrf-magic secret, used only to accept
	 *                                        tokens minted by csrf-magic.  Empty disables that fallback.
	 * @param int               $legacyExpiry Seconds a csrf-magic token stays acceptable,
	 *                                        matching csrf-magic's configured expiry.
	 * @param Clock             $clock        The time source for that expiry.
	 */
	public function __construct(
		?TokenManager $manager = null,
		bool $enabled = true,
		private readonly string $legacySecret = '',
		private readonly int $legacyExpiry = 7200,
		private readonly Clock $clock = new SystemClock()
	) {
		$this->manager = $enabled ? $manager : null;
	}

	/**
	 * @return bool True when tokens will actually be issued and checked.
	 */
	public function isEnabled() : bool {
		return $this->manager !== null;
	}

	/**
	 * Issue a token for the current session.
	 *
	 * Every call returns a freshly masked encoding, so successive calls return
	 * different strings that all validate.  That is deliberate BREACH
	 * mitigation.
	 *
	 * @return string The token, or an empty string when the guard is disabled.
	 */
	public function token() : string {
		return $this->manager?->issue(self::INTENTION_GLOBAL) ?? '';
	}

	/**
	 * @param string $value The submitted token.
	 *
	 * @return bool True only when the token is valid for this session.
	 */
	public function validate(string $value) : bool {
		if ($this->manager === null) {
			return false;
		}

		return match (TokenFormat::detect($value)) {
			TokenFormat::CsrfMagic => $this->validateLegacyHmac($value),
			default                => $this->manager->isValid(self::INTENTION_GLOBAL, $value),
		};
	}

	/**
	 * Replace the session secret so no token issued before this call
	 * validates.  Called when a session changes identity or privilege.
	 */
	public function rotate() : void {
		$this->manager?->rotate();
	}

	/**
	 * @param string $url URL of the XHR-patching script to inject.
	 */
	public function setScriptUrl(string $url) : void {
		$this->scriptUrl = $url;
	}

	/**
	 * Supply a CSP nonce for the scripts this class injects.
	 *
	 * develop currently sends 'unsafe-inline', so this is unused today.  1.2.x
	 * has already moved to nonce-based CSP; when develop follows, the injected
	 * scripts would silently stop running and take every AJAX call with them.
	 *
	 * @param string $nonce The per-request nonce, or an empty string for none.
	 */
	public function setNonce(string $nonce) : void {
		$this->nonce = $nonce;
	}

	/**
	 * Inject the CSRF token into POST forms and the XHR shim into the page.
	 *
	 * The form pattern is carried over from csrf-magic unchanged.  It is
	 * deliberately not widened: every POST is validated, decorated or not, so
	 * a form this pattern misses already fails visibly rather than silently.
	 *
	 * The handler may be called repeatedly for a chunked response, so the
	 * "have we seen <html yet" decision is remembered on the instance.
	 *
	 * Each form and the script global get their own token() call, so no
	 * token string is repeated within a response.
	 *
	 * @param string $buffer One chunk of output.
	 *
	 * @return string The chunk, rewritten when it is HTML.
	 */
	public function rewriteBuffer(string $buffer) : string {
		if ($this->manager === null) {
			return $buffer;
		}

		if (!$this->isHtml) {
			$this->isHtml = (stripos($buffer, '<html') !== false);
		}

		if (!$this->isHtml) {
			return $buffer;
		}

		$name = self::INPUT_NAME;

		$buffer = preg_replace_callback(
			'#<form[^>]*method\s*=\s*["\']post["\'][^>]*>#i',
			// The token alphabet has no character htmlspecialchars() changes; the
			// escaping keeps the attribute correct by construction regardless.
			fn (array $form) : string => $form[0] . "<input type='hidden' name='$name' value=\"" . htmlspecialchars($this->token(), ENT_QUOTES, 'UTF-8') . '" />', // @pest-mutate-ignore: UnwrapHtmlspecialchars
			$buffer
		) ?? $buffer;

		if ($this->scriptUrl === '') {
			return $buffer;
		}

		$attr = ($this->nonce !== '' ? ' nonce="' . htmlspecialchars($this->nonce, ENT_QUOTES, 'UTF-8') . '"' : '');
		$url  = htmlspecialchars($this->scriptUrl, ENT_QUOTES, 'UTF-8');

		/*
		 * The hidden field above is an HTML attribute, so htmlspecialchars() is
		 * correct there.  These two values land inside a <script> string
		 * literal instead, a different context that HTML-entity escaping does
		 * not protect; json_encode() with the HEX_* flags is what makes the
		 * token correct by construction rather than safe only because
		 * the token alphabet happens not to include quotes today.
		 */
		$jsToken = json_encode($this->token(), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); // @pest-mutate-ignore: BitwiseOrToBitwiseAnd
		$jsName  = json_encode($name, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); // @pest-mutate-ignore: BitwiseOrToBitwiseAnd

		$head = '<script type="text/javascript"' . $attr . '>' .
			'var csrfMagicToken = ' . $jsToken . ';' .
			'var csrfMagicName = ' . $jsName . ';</script>' .
			'<script src="' . $url . '" type="text/javascript"' . $attr . '></script></head>';

		$buffer = str_ireplace('</head>', $head, $buffer);

		$end = '<script type="text/javascript"' . $attr . '>CsrfMagic.end();</script>';

		$buffer = str_ireplace('</body>', $end . '</body>', $buffer, $count);

		if (!$count) {
			$buffer .= $end;
		}

		return $buffer;
	}

	/**
	 * Accept a csrf-magic token minted before the upgrade.
	 *
	 * Only the 'sid:' form reaches this method.  Cacti configured csrf-magic in session
	 * mode, so its cookie, key, user and ip branches were unreachable and are
	 * not ported.  The token carries its own issue time, so this path expires
	 * on its own arithmetic and needs no configuration flag.
	 *
	 * Remove this method, and the secret plumbing behind it, once the upgrade
	 * window has passed.  csrf-magic tokens expire $legacyExpiry seconds after
	 * they were issued, so this path only serves pages opened shortly before
	 * an upgrade from a csrf-magic release.
	 *
	 * @param string $value The submitted token.
	 *
	 * @return bool True when the token is a live pre-upgrade token.
	 */
	private function validateLegacyHmac(string $value) : bool {
		if ($this->legacySecret === '') {
			return false;
		}

		// csrf-magic wrote the outer HMAC as 40 lowercase hex digits.
		if (preg_match('/^sid:([0-9a-f]{40}),([0-9]+)$/D', $value, $parts) !== 1) {
			return false;
		}

		[, $hash, $time] = $parts;

		if ($this->clock->now() >= (int) $time + $this->legacyExpiry) { // @pest-mutate-ignore: RemoveIntegerCast
			return false;
		}

		$inner    = hash_hmac(self::LEGACY_HASH, $time . ':' . session_id(), $this->legacySecret);
		$expected = hash_hmac(self::LEGACY_HASH, $inner, $this->legacySecret);

		return hash_equals($expected, $hash);
	}
}
