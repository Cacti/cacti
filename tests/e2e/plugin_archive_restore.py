"""Restore two real plugin snapshots in sequence and verify their on-disk contents."""
# Copyright (C) 2026 The Cacti Group. GPL-2.0-or-later.
import base64
import io
from pathlib import Path
import tarfile

from disposable_http import installation


with installation() as (sql, _, _, cli):
    plugin = 'restorefixture'
    directory = Path(cli('-r', 'print getcwd();')) / 'plugins' / plugin
    assert not directory.exists(), 'Expected an unused disposable plugin directory'
    for revision in (1, 2):
        payload = f'Archived revision {revision}\n'.encode()
        archive = io.BytesIO()
        with tarfile.open(fileobj=archive, mode='w:gz') as snapshot:
            entry = tarfile.TarInfo('revision.txt')
            entry.size = len(payload)
            snapshot.addfile(entry, io.BytesIO(payload))
        encoded = base64.b64encode(archive.getvalue()).decode()
        archive_id = sql("INSERT INTO plugin_archive (plugin,archive) "
                         f"VALUES ('{plugin}','{encoded}'); SELECT LAST_INSERT_ID()")
        cli('-r', "require 'include/global.php'; require_once 'lib/plugins.php'; "
            "exit(api_plugin_archive_restore($argv[1], $argv[2]) ? 0 : 1);", plugin, archive_id)
        assert (directory / 'revision.txt').read_bytes() == payload
