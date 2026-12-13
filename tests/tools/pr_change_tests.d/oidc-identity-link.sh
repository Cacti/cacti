if [[ -f tests/fixtures/Core/Auth/OidcIdentityLink.php ]]; then
	for mode in all conflict unlinkable; do
		run_probe Auth/OidcIdentityLink.php "OidcIdentityLink-$mode" "$mode"
	done
fi
