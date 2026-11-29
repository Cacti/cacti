#!/usr/bin/env bash
# Run on an isolated CI installation with only the empty cacti fixture database.
set -euo pipefail

stock=${1:?Pass the extracted stock 1.2.31 directory}
[[ $(cat "$stock/include/cacti_version") == 1.2.31 ]]
[[ ! -e "$stock/include/config.php" ]]
sql() { mysql --batch --skip-column-names cacti "$@"; }
[[ $(sql -e 'SHOW TABLES') == '' ]] || { echo 'Expected an empty fixture database' >&2; exit 1; }

cp include/config.php "$stock/include/config.php"
sql < "$stock/cacti.sql"
php "$stock/cli/install_cacti.php" --accept-eula --install --force
[[ $(sql -e 'SELECT cacti FROM version') == 1.2.31 ]]

# Configure the stock installation to use the persistent runtime directory.
# shellcheck disable=SC2016
php -r '
    require $argv[1] . "/include/cli_check.php";
    set_config_option("path_cactilog", $argv[2] . "/cacti.log");
    set_config_option("path_stderrlog", $argv[2] . "/cacti.stderr.log");
' "$stock" "$PWD/log"
sql -e "INSERT INTO settings (name,value) VALUES ('ci_upgrade_marker','preserved')"
php cli/upgrade_database.php
[[ $(sql -e 'SELECT cacti FROM version') == "$(cat include/cacti_version)" ]]
[[ $(sql -e "SELECT value FROM settings WHERE name='ci_upgrade_marker'") == preserved ]]
[[ $(sql -e "SELECT value FROM settings WHERE name='path_cactilog'") == "$PWD/log/cacti.log" ]]
