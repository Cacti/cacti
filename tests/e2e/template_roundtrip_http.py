"""Export a graph template from one installation, import it into another, and export it again unchanged."""

from pathlib import Path
import re
import tempfile

from disposable_http import Browser, installation

TEMPLATE = 'Unix - Processes'


def export(origin, password, template_id):
    browser = Browser(origin)
    browser.login('admin', password)
    page = browser.request('/templates_export.php')
    token = re.search(r'''csrfMagicToken\s*=\s*['"]([^'"]+)''', page)[1]
    return browser.request('/templates_export.php', {
        '__csrf_magic': token, 'action': 'save', 'save_component_export': '1',
        'export_type': 'graph_template', 'export_item_id': str(template_id),
        'include_deps': 'on', 'output_format': '2'})


with installation() as (sql, origin, password, cli):
    cli('cli/import_package.php', '--filename=install/templates/Local_Linux_Machine.xml.gz')
    source_id = sql(f"SELECT id FROM graph_templates WHERE name='{TEMPLATE}'")
    template_hash = sql(f'SELECT hash FROM graph_templates WHERE id={source_id}')
    original = export(origin, password, source_id)
    assert original.lstrip().startswith('<cacti>') and template_hash in original, 'The export is not template XML'
    # The dependencies come along, including the data template.
    data_template = sql('SELECT DISTINCT dt.hash FROM graph_templates_item gti '
                        'JOIN data_template_rrd dtr ON dtr.id=gti.task_item_id '
                        'JOIN data_template dt ON dt.id=dtr.data_template_id '
                        f'WHERE gti.graph_template_id={source_id} AND gti.local_graph_id=0')
    assert data_template in original, 'The export left out the data template'

with installation() as (sql, origin, password, cli), tempfile.TemporaryDirectory() as tmp:
    assert sql(f"SELECT COUNT(*) FROM graph_templates WHERE hash='{template_hash}'") == '0'
    path = Path(tmp) / 'template.xml'
    path.write_text(original)
    cli('cli/import_template.php', f'--filename={path}')
    target_id = sql(f"SELECT id FROM graph_templates WHERE hash='{template_hash}'")
    assert target_id and sql(f'SELECT name FROM graph_templates WHERE id={target_id}') == TEMPLATE, \
        'The import did not create the graph template'
    assert sql(f"SELECT COUNT(*) FROM data_template WHERE hash='{data_template}'") == '1', \
        'The import did not create the data template'
    again = export(origin, password, target_id)

assert again == original, 'Exporting the imported template gave different XML'
print('Exported, imported and re-exported a graph template with identical XML')
