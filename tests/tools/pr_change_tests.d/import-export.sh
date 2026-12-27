for mode in profile-messages public-key-details template-import-result template-import-preview template-import-preview-damaged template-dependencies package-preview-failure package-details-failure repository-import-selection export-type snmp-option-results template-temp-directory package-temp-directory package-diff-link tree-rule-import-form import-flags; do
	run_probe ImportExportPages.php "import-export-$mode" "$mode"
done
run_probe PackageTemplateResults.php package-template-results
run_probe PackageMissingFile.php package-missing-file
run_probe PackageBuildIntegrity.php package-build-integrity
run_probe ImportRobustness.php import-robustness
for mode in template-profile package-info template-import-library template-import-result template-import-failure; do
	run_probe CliImportArguments.php "cli-import-$mode" "$mode"
done
run_probe ImportExportLibraries.php import-export-libraries
