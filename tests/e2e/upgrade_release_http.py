"""Install an earlier release, upgrade it with this checkout and use the upgraded installation.

    python3 upgrade_release_http.py release/1.2.30
"""

from pathlib import Path
import io
import re
import subprocess
import sys
import tarfile
import tempfile

from disposable_http import Browser, installation

# Audit findings that reproduce a reported defect. Each must still appear, so
# a fix cannot go unnoticed; remove the entry with the fix.
KNOWN_FINDINGS = {
    # The 1.2.31 cacti.sql gained this key without an upgrade step.
    "ERROR Index: 'data_input_field_id', is missing from 'data_input_data'": 'issue #9380 (upgrade index drift)',
}


tag = sys.argv[1]
root = Path(__file__).resolve().parents[2]
archive = subprocess.run(['git', 'archive', '--format=tar', tag], cwd=root, check=True,
                         stdout=subprocess.PIPE).stdout

with installation() as (sql, origin, password, cli), tempfile.TemporaryDirectory(prefix='cacti-stock-') as tmp:
    stock = Path(tmp)
    with tarfile.open(fileobj=io.BytesIO(archive)) as tar:
        tar.extractall(stock, filter='data')
    released = (stock / 'include/cacti_version').read_text().strip()
    current = (root / 'include/cacti_version').read_text().strip()
    assert released != current, f'{tag} is this checkout\'s own version'

    # The released tree uses the fixture's database settings and installs from scratch.
    app = Path(cli('-r', 'print getcwd();'))
    (stock / 'include/config.php').write_text((app / 'include/config.php').read_text())
    for folder in ('log', 'rra', 'cache'):
        (stock / folder).mkdir(exist_ok=True)
    tables = sql('SHOW TABLES').split()
    sql('SET FOREIGN_KEY_CHECKS=0; ' + ''.join(f'DROP TABLE `{t}`; ' for t in tables))
    sql((stock / 'cacti.sql').read_text())
    cli('cli/install_cacti.php', '--accept-eula', '--install', '--force', cwd=stock)
    # As in the fixture: keep the released schema's discovery network from scanning the host's network.
    sql("UPDATE automation_networks SET enabled=''")
    assert sql('SELECT cacti FROM version') == released, 'The released installer did not finish'

    # Data an operator added before the upgrade must survive it.
    sql("INSERT INTO host (description,hostname,snmp_version) VALUES ('Upgrade fixture','192.0.2.10',0)")
    sql("REPLACE INTO settings (name,value) VALUES ('upgrade_fixture_marker','kept')")

    cli('cli/upgrade_database.php')
    assert sql('SELECT cacti FROM version') == current, 'The upgrade did not reach this version'
    assert sql("SELECT value FROM settings WHERE name='upgrade_fixture_marker'") == 'kept'
    assert sql("SELECT COUNT(*) FROM host WHERE description='Upgrade fixture'") == '1'

    # The first poller cycle finishes the upgrade: maintenance rebuilds the
    # process registry with its unique task key.
    cli('poller_maintenance.php')

    # The upgraded schema must match a fresh install's, so the audit finds nothing to repair.
    try:
        report = cli('cli/audit_database.php', '--report')
    except subprocess.CalledProcessError as failure:
        report = failure.stdout
    findings = {line.strip() for line in report.splitlines() if re.match(r'(ERROR|WARNING) (Col|Index):', line)}
    for finding, reference in KNOWN_FINDINGS.items():
        if finding in findings:
            print(f'Known defect {reference}: {finding}')
        else:
            raise AssertionError(f'{reference} no longer reproduces; remove it from KNOWN_FINDINGS')
    unexpected = sorted(findings - set(KNOWN_FINDINGS))
    assert not unexpected, 'The upgraded schema differs from a fresh install:\n' + '\n'.join(unexpected)
    # Read the report too: a CLI script that cannot reach the database still exits 0.
    assert 'Checking Table:' in report, f'The audit did not run:\n{report[-2000:]}'

    hashed = cli('-r', "print password_hash($argv[1], PASSWORD_DEFAULT);", '--', password)
    sql(f"UPDATE user_auth SET password='{hashed}', must_change_password='', password_change='' WHERE id=1")
    browser = Browser(origin)
    browser.login('admin', password)
    assert 'Upgrade fixture' in browser.request('/host.php'), 'The upgraded console does not list the device'

print(f'Upgraded {released} to {current} with the data kept and no unexpected schema differences')
