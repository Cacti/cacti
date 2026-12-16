"""Use the installer's session cookie on successive web requests and check PHP header diagnostics."""
# Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.
from pathlib import Path
import tempfile

from disposable_http import installation


with installation() as (sql, _, _, cli), tempfile.TemporaryDirectory() as directory:
    # StepJsonProbe logs in using the installer fixture's initial admin password.
    hashed = cli('-r', "print password_hash('admin', PASSWORD_DEFAULT);")
    sql(f"UPDATE user_auth SET password='{hashed}',must_change_password='' WHERE id=1; "
        "REPLACE INTO settings (name,value) VALUES ('install_step','5')")
    log = Path(directory) / 'php.log'
    log.touch()
    options = ['-d', 'log_errors=1', '-d', 'display_errors=0', '-d', 'error_reporting=-1',
               '-d', 'error_log=' + str(log)]
    flags = Path(directory) / 'server-flags'
    flags.write_text('\n'.join(options))
    reply = cli(*options, 'tests/fixtures/Installer/StepJsonProbe.php', str(flags))
    assert reply.strip() == 'step=98 html=yes', reply
    assert 'http_response_header' not in log.read_text(), 'PHP reported a response-header diagnostic'
