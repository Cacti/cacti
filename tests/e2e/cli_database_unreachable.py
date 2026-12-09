"""Command line scripts must report failure when they cannot reach the database.

Cron, systemd and installers read the exit status, so a script that prints a
fatal error and exits 0 hides an outage from them.
"""

import os
import socket
import subprocess

from disposable_http import installation

# Scripts that still exit 0 without a database, with the defect they
# reproduce. Each listed script must still reproduce it, so a fix cannot go
# unnoticed; remove a script with its fix.
KNOWN_EXIT_ZERO = {
    'poller.php': 'issue #9381 (CLI exits 0 when the database is unreachable)',
    'cli/upgrade_database.php': 'issue #9381 (CLI exits 0 when the database is unreachable)',
    'cli/audit_database.php': 'issue #9381 (CLI exits 0 when the database is unreachable)',
}

SCRIPTS = [
    ['poller.php', '--force'],
    ['cli/upgrade_database.php'],
    ['cli/audit_database.php', '--report'],
]

with installation() as (sql, origin, password, cli):
    app = cli('-r', 'print getcwd();')
    with socket.socket() as closed:
        closed.bind(('127.0.0.1', 0))
        port = closed.getsockname()[1]
    # The fixture's config.php reads its connection from these variables; the
    # port is free and nothing listens on it.
    env = dict(os.environ, CACTI_TEST_DB_PORT=str(port), CACTI_TEST_SCHEMA='cacti', MYSQL_PWD='unused')

    statuses = {}
    for script in SCRIPTS:
        run = subprocess.run(['php', '-d', 'display_errors=0', *script], cwd=app, env=env, text=True,
                             stdout=subprocess.PIPE, stderr=subprocess.STDOUT, timeout=120)
        assert 'Connection to Cacti database failed' in run.stdout, f'{script[0]} did not report the failure'
        statuses[script[0]] = run.returncode

    for name, status in statuses.items():
        if name in KNOWN_EXIT_ZERO:
            assert status == 0, f'{KNOWN_EXIT_ZERO[name]} no longer reproduces for {name}; remove it'
            print(f'Known defect {KNOWN_EXIT_ZERO[name]}: {name} exits 0')
        else:
            assert status != 0, f'{name} exits 0 without a database'
