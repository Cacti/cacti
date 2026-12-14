"""Read known RRD samples back through Cacti's authenticated image and CSV handlers."""
import csv
import io
from pathlib import Path
import shutil
import struct
import subprocess
import time
import urllib.parse

from disposable_http import Browser, installation


with installation() as (sql, origin, password, cli):
    rrdtool = shutil.which('rrdtool')
    if rrdtool is None:
        raise RuntimeError('RRDtool is required for the graph export test')
    sql("REPLACE INTO settings (name,value) VALUES ('path_rrdtool',UNHEX('" +
        rrdtool.encode().hex() + "')),('rrdtool_version','rrd-1.8.x')")
    cli('cli/import_package.php', '--filename=install/templates/Local_Linux_Machine.xml.gz')
    sql("INSERT INTO host (id,description,hostname,snmp_version) VALUES (9101,'Graph fixture','127.0.0.1',0)")
    template = int(sql("SELECT id FROM graph_templates WHERE name='Unix - Processes'"))
    cli('cli/add_graphs.php', '--graph-type=cg', '--host-id=9101', f'--graph-template-id={template}')
    graph = int(sql(f'SELECT id FROM graph_local WHERE host_id=9101 AND graph_template_id={template}'))
    ds_id, ds_name = sql('SELECT DISTINCT dtr.local_data_id,dtr.data_source_name FROM graph_templates_item gi '
                         'JOIN data_template_rrd dtr ON dtr.id=gi.task_item_id '
                         f'WHERE gi.local_graph_id={graph}').split('\t')
    path = Path(cli('-r', "require 'include/global.php'; print get_data_source_path((int) $argv[1], true);",
                    ds_id).strip())
    rra = Path(cli('-r', 'print realpath("rra");'))
    assert path.is_absolute() and path.resolve().is_relative_to(rra) and not path.exists(), 'Expected an unused fixture RRD'
    path.parent.mkdir(parents=True, exist_ok=True)
    start = int(time.time()) // 300 * 300 - 3600
    subprocess.run([rrdtool, 'create', str(path), '--start', str(start), '--step', '300',
                    f'DS:{ds_name}:GAUGE:600:0:U', 'RRA:AVERAGE:0.5:1:100',
                    'RRA:MAX:0.5:1:100', 'RRA:MIN:0.5:1:100', 'RRA:LAST:0.5:1:100'], check=True)
    subprocess.run([rrdtool, 'update', str(path), *[f'{start + i * 300}:37' for i in range(1, 12)]], check=True)
    browser = Browser(origin)
    browser.login('admin', password)
    params = urllib.parse.urlencode({'local_graph_id': graph, 'graph_start': start + 600,
                                     'graph_end': start + 2700, 'rra_id': 0, 'image_format': 'png'})
    with browser.opener.open(origin + '/graph_image.php?' + params, timeout=20) as response:
        png = response.read()
        assert png.startswith(b'\x89PNG\r\n\x1a\n') and struct.unpack('>I', png[16:20])[0] > 100, 'Missing graph image'
    def exported_samples(label):
        rows = list(csv.reader(io.StringIO(browser.request('/graph_xport.php?' + params))))
        assert ['Graph ID', str(graph)] in rows, 'Missing graph metadata'
        headings = next(row for row in rows if row and row[0] == 'Date')
        column = headings.index(label)
        values = [float(row[column]) for row in rows if row and row[0][:4].isdigit()]
        assert values and all(value == 37 for value in values), 'Missing or incorrect RRD samples'
        return values

    label = sql(f"SELECT text_format FROM graph_templates_item WHERE local_graph_id={graph} "
                "AND text_format LIKE 'Running Processes%'")
    assert '<' in label, 'Expected the shipped Processes legend'
    item = int(sql(f"SELECT id FROM graph_templates_item WHERE local_graph_id={graph} "
                   "AND text_format LIKE 'Running Processes%'"))
    stock = exported_samples(label)
    for customized in ('Ops & QA: <37>', 'Ops &amp; QA'):
        sql(f"UPDATE graph_templates_item SET text_format='{customized}' WHERE id={item}")
        assert exported_samples(customized) == stock
print('Shipped and customized CSV legends retain headings and numeric samples')
