# Confirming identity for MFA settings

Enabling, disabling or confirming an authenticator requires a successful authentication within the preceding five minutes. The server binds the evidence to the signed-in Cacti account. When that window expires, a signed-in user can confirm identity from the 2FA tab. Restoring a remembered login permits ordinary navigation and prompts for confirmation on the 2FA tab.

Local and LDAP-backed accounts confirm with their password. OpenID Connect requests an interactive login with a maximum authentication age of zero and reads `auth_time` from the verified ID token. SAML requests `ForceAuthn` and reads `AuthnInstant` from the validated assertion. Both callbacks require the original session, account and realm. The provider's authentication time may differ from the Cacti server's clock by up to 60 seconds; keep both clocks synchronized. A provider that omits authentication-time evidence cannot complete the challenge.

Web Basic Authentication has no Cacti password to check, and the browser re-sends the cached web server credential by itself. Confirmation requires Basic authentication to be the active method and the web server to authenticate the confirming request as the signed-in account. Once an authenticator is enrolled, the user must also enter a current code from it, so an unattended browser cannot remove or replace it. Without an authenticator, the server identity is enough to enroll one.

Cancelling leaves existing MFA settings intact. After confirming, choose the desired change again. Each save checks the window independently.
