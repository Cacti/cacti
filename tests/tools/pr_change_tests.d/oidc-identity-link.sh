if [[ -f tests/Fixtures/Core/Auth/OidcIdentityLink.php ]]; then
	for mode in all conflict unlinkable disabled locked local provision provision-unlinkable provision-copy-failed provision-linked-race; do
		run_probe Auth/OidcIdentityLink.php "OidcIdentityLink-$mode" "$mode"
	done
fi
if [[ -f tests/Fixtures/Core/Auth/OidcProviderSave.php ]]; then
	run_probe Auth/OidcProviderSave.php OidcProviderSave
fi
