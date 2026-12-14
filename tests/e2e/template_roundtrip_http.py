"""Export a named device template over HTTP, import its XML via CLI, and reload it."""
# Copyright (C) 2026 The Cacti Group. GPL-2.0-or-later.
from pathlib import Path
import re
import tempfile
import xml.etree.ElementTree as ET

from disposable_http import Browser, installation


with installation() as (sql, origin, password, cli):
    template_hash = '5e42579ef57d4f9fab0908c739179577'
    sql(f"INSERT INTO host_template (hash,name) VALUES ('{template_hash}','Lab & Bench')")
    template = int(sql(f"SELECT id FROM host_template WHERE hash='{template_hash}'"))
    browser = Browser(origin)
    browser.login('admin', password)
    form = browser.request('/templates_export.php')
    token = re.search(r'''csrfMagicToken\s*=\s*['"]([^'"]+)''', form)
    assert token and 'save_component_export' in form
    fields = {'action': 'save', 'save_component_export': '1', 'export_type': 'host_template',
              'export_item_id': template, 'output_format': '2', '__csrf_magic': token[1]}
    exported = browser.request('/templates_export.php', fields)
    assert ET.fromstring(exported).findtext('.//name') == 'Lab & Bench'
    sql(f"UPDATE host_template SET name='Temporary change' WHERE id={template}")
    with tempfile.TemporaryDirectory() as directory:
        file = Path(directory) / 'device.xml'
        file.write_text(exported)
        cli('cli/import_template.php', '--filename=' + str(file))
    assert sql(f"SELECT id,name FROM host_template WHERE hash='{template_hash}'") == f'{template}\tLab & Bench'
    assert 'Lab &amp; Bench' in browser.request(f'/host_templates.php?action=edit&id={template}')
