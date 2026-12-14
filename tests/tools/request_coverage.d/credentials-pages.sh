# dispatch: credentials.php credential_providers.php lib/credentials.php lib/credential_providers.php tests/fixtures/Credentials/CredentialPagesStubs.php
run_php_probe tests/fixtures/Credentials/CredentialPagesProbe.php '^(credentials\.php|lib/credentials\.php|lib/credential_providers\.php|tests/fixtures/Credentials/CredentialPages(Probe|Stubs)\.php)$'
run_php_probe tests/fixtures/Credentials/CredentialProviderPagesProbe.php '^(credential_providers\.php|lib/credentials\.php|lib/credential_providers\.php|tests/fixtures/Credentials/(CredentialProviderPagesProbe|CredentialPagesStubs)\.php)$'
