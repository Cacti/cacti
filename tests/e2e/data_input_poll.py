"""Read a stored data-input method and execute its normal poller command."""
# Copyright (C) 2026 The Cacti Group. GPL-2.0-or-later.
from pathlib import Path

from disposable_http import installation


with installation() as (sql, _, _, cli):
    root = Path(cli('-r', 'print getcwd();'))
    script = root / 'scripts' / 'fixture_length.php'
    script.write_text('<?php print strlen($argv[1]) . PHP_EOL;')
    method = sql("INSERT INTO data_input (name,type_id,input_string) VALUES "
                 "('Fixture length',1,'<path_php_binary> <path_cacti>/scripts/fixture_length.php <label>'); "
                 "SELECT LAST_INSERT_ID()")
    field = sql(f"INSERT INTO data_input_fields (data_input_id,name,data_name,input_output) "
                f"VALUES ({method},'Label','label','in'); SELECT LAST_INSERT_ID()")
    local = sql("INSERT INTO data_local (host_id) VALUES (0); SELECT LAST_INSERT_ID()")
    data = sql(f"INSERT INTO data_template_data (local_data_id,data_input_id) VALUES ({local},{method}); SELECT LAST_INSERT_ID()")
    sql(f"INSERT INTO data_input_data (data_input_field_id,data_template_data_id,value) VALUES ({field},{data},'Lab Router')")
    binary = cli('-r', 'print PHP_BINARY;')
    sql("REPLACE INTO settings (name,value) VALUES ('path_php_binary',UNHEX('" + binary.encode().hex() + "'))")
    result = cli('-r', "require 'include/global.php'; require_once 'lib/poller.php'; "
                 "print trim(exec_poll(get_full_script_path((int) $argv[1])));", local)
    assert result == '10', 'Expected the polled script to receive the complete stored label'
