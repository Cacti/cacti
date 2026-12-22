for mode in requests denied reorder oauth oauth-tenant profile; do
	run_probe AuthorizedActions.php "authorized-actions-$mode" "$mode"
done
if [[ -f tests/Fixtures/Core/BulkActionPostOnly.php ]]; then
	run_probe BulkActionPostOnly.php bulk-action-post-only
fi
add_browser_spec authorized-post-actions
