if [[ -f tests/fixtures/Core/Auth/OidcIdentityLink.php ]]; then
	for mode in all conflict unlinkable disabled locked local provision; do
		run_probe Auth/OidcIdentityLink.php "OidcIdentityLink-$mode" "$mode"
	done
fi
if [[ -f tests/fixtures/Core/Auth/OidcProviderSave.php ]]; then
	run_probe Auth/OidcProviderSave.php OidcProviderSave
fi
