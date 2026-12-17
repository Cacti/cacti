# dispatch: oauth2.php lib/CactiOAuth.php
oauth_callback_files='^(oauth2|lib/CactiOAuth|tests/fixtures/Core/OAuthCallbackProbe)\.php$'
for scenario in start accepted rejected declined forged construct authorize unknown; do
	run_php_probe tests/fixtures/Core/OAuthCallbackProbe.php "$oauth_callback_files" "$scenario"
done
