# dispatch: cli/import_package.php lib/import.php lib/package.php lib/Console/Command/ImportTemplateCommand.php
import_export_files='^((data_source_profiles|templates_import|templates_export|package_import|automation_snmp|automation_tree_rules)\.php|cli/import_(template|package)\.php|tests/fixtures/Core/ImportExportPages\.php)'
for mode in profile-messages public-key-details template-import-result template-import-preview template-import-preview-damaged template-dependencies import-column-headers package-preview-failure package-details-failure repository-import-selection export-type export-browser snmp-option-results template-temp-directory package-temp-directory package-diff-link tree-rule-import-form import-flags; do
	run_php_probe tests/fixtures/Core/ImportExportPages.php "$import_export_files" "$mode"
done
run_php_probe tests/fixtures/Core/PackageTemplateResults.php '^(lib/import\.php|tests/fixtures/Core/PackageTemplateResults\.php)'
run_php_probe tests/fixtures/Core/PackageMissingFile.php '^(lib/package\.php|tests/fixtures/Core/PackageMissingFile\.php)'
run_php_probe tests/fixtures/Core/PackageBuildIntegrity.php '^(lib/package(_key_writer)?\.php|tests/fixtures/Core/PackageBuildIntegrity\.php)'
run_php_probe tests/fixtures/Core/ImportRobustness.php '^(lib/(graph_template_input|import)\.php|tests/fixtures/Core/ImportRobustness\.php)'
for mode in template-profile package-info template-import-library template-import-result template-import-failure; do
	run_php_probe tests/fixtures/Core/CliImportArguments.php '^(cli/import_(template|package)\.php|templates_import\.php|lib/Console/Command/Import(Template|Package)Command\.php|tests/fixtures/Core/CliImportArguments\.php)' "$mode"
done
run_php_probe tests/fixtures/Core/ImportExportLibraries.php '^(lib/(api_automation|export|import|package)\.php|tests/fixtures/Core/ImportExportLibraries\.php)'
