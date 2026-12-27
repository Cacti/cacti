# dispatch: settings.php
message_pages='automation_devices|automation_networks|color_templates|data_source_profiles|data_templates|graph_templates|graphs|graphs_new|host|host_templates|package|package_import|package_repos|plugins|pollers|settings|support'
message_libraries='api_automation|api_data_source|api_device|api_scheduler|clog_webapi|data_query|functions|html_reports|html_utility|package|package_import|plugins|reports|template|timespan_settings|utility'
run_php_probe tests/fixtures/Core/MessageFormatting.php "^((${message_pages}|lib/(${message_libraries}))\.php|tests/fixtures/Core/(MessageFormatting\.php|message-formatting-expected\.json))$"
