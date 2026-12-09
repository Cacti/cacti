"""Collect a device's data through the poller into RRD files, then delete the device from the console."""

from pathlib import Path
import re
import shutil
import subprocess
import time

from disposable_http import Browser, installation


def rrd_last_values(rrdtool, path):
    # lastupdate prints the data source names, a blank line, then "<time>: <values>"
    lines = subprocess.run([rrdtool, 'lastupdate', str(path)], check=True, text=True,
                           stdout=subprocess.PIPE).stdout.split('\n')
    stamp, values = [line for line in lines if ':' in line][-1].split(':', 1)
    return int(stamp), values.split()


with installation() as (sql, origin, password, cli):
    rrdtool = shutil.which('rrdtool')
    perl = shutil.which('perl')
    assert rrdtool and perl, 'RRDtool and Perl are required for the collection test'
    sql("REPLACE INTO settings (name,value) VALUES "
        "('path_rrdtool',UNHEX('" + rrdtool.encode().hex() + "')),"
        "('rrdtool_version','rrd-1.7.x'),('poller_enabled','on'),('poller_type','1'),"
        "('poller_interval','300'),('cron_interval','300'),('concurrent_processes','1'),"
        "('boost_rrd_update_enable','')")
    # The PHP binary, not Python: poller.php launches cmd.php with it.
    php = cli('-r', 'print PHP_BINARY;').strip()
    sql("REPLACE INTO settings (name,value) VALUES ('path_php_binary',UNHEX('" + php.encode().hex() + "'))")

    cli('cli/import_package.php', '--filename=install/templates/Local_Linux_Machine.xml.gz')
    assert sql("SELECT COUNT(*) FROM automation_networks WHERE enabled='on'") == '0', \
        'A discovery network is enabled; the poller would scan it'
    host_template = sql("SELECT id FROM host_template WHERE name='Local Linux Machine'")
    output = cli('cli/add_device.php', '--description=Collection fixture', '--ip=127.0.0.1',
                 f'--template={host_template}', '--avail=none', '--version=0')
    host = int(re.search(r'device-id: \((\d+)\)', output)[1])

    # A device added with a template gets that template's graphs.
    expected = sql(f'SELECT GROUP_CONCAT(graph_template_id ORDER BY graph_template_id) FROM host_template_graph '
                   f'WHERE host_template_id={host_template}')
    created = sql(f'SELECT GROUP_CONCAT(graph_template_id ORDER BY graph_template_id) FROM graph_local '
                  f'WHERE host_id={host}')
    assert expected and created == expected, f'Expected graphs for templates {expected}, got {created}'

    graph_template = int(sql("SELECT id FROM graph_templates WHERE name='Unix - Processes'"))
    graph = int(sql(f'SELECT id FROM graph_local WHERE host_id={host} AND graph_template_id={graph_template}'))
    data_source = int(sql('SELECT DISTINCT dtr.local_data_id FROM graph_templates_item gi '
                          'JOIN data_template_rrd dtr ON dtr.id=gi.task_item_id '
                          f'WHERE gi.local_graph_id={graph}'))
    assert int(sql(f'SELECT COUNT(*) FROM poller_item WHERE local_data_id={data_source}')) == 1, \
        'Adding the graph did not schedule its data source'

    rrd = Path(cli('-r', "require 'include/global.php'; print get_data_source_path((int) $argv[1], true);",
                   str(data_source)).strip())
    assert not rrd.exists(), 'Expected the data source to have no RRD file before polling'

    # The first run creates the RRD file; a later run must add a sample to it.
    cli('poller.php', '--force')
    assert rrd.is_file(), 'The poller did not create the data source RRD file'
    first, _ = rrd_last_values(rrdtool, rrd)
    time.sleep(2)
    cli('poller.php', '--force')
    second, values = rrd_last_values(rrdtool, rrd)
    assert second > first, 'The second poller run did not update the RRD file'
    assert len(values) == 1 and float(values[0]) > 0, f'Unexpected process count sample {values!r}'
    assert sql('SELECT COUNT(*) FROM poller_output') == '0', 'The poller left values unprocessed'
    assert sql("SELECT value FROM settings WHERE name='stats_poller'").startswith('Time:'), \
        'The poller did not record its run statistics'

    # With boost on, the poller queues samples and leaves the RRD file alone
    # until the boost process writes them. The poller still starts boost in
    # the background, but with the next run time an hour away that run exits
    # without work, so only the forced run below writes the RRD file.
    now = int(time.time())
    sql("REPLACE INTO settings (name,value) VALUES ('boost_rrd_update_enable','on'),"
        f"('boost_last_run_time','{now}'),('boost_next_run_time','{now + 3600}')")
    time.sleep(2)
    cli('poller.php', '--force')
    assert rrd_last_values(rrdtool, rrd)[0] == second, 'The poller wrote to the RRD file while boost was on'
    queued = int(sql(f'SELECT COUNT(*) FROM poller_output_boost WHERE local_data_id={data_source}'))
    assert queued == 1, f'Expected one queued boost sample, found {queued}'
    cli('poller_boost.php', '--force')
    boosted, values = rrd_last_values(rrdtool, rrd)
    assert boosted > second and float(values[0]) > 0, 'Boost did not write the queued sample to the RRD file'
    assert sql('SELECT COUNT(*) FROM poller_output_boost') == '0', 'Boost left samples queued'
    archives = sql("SHOW TABLES LIKE 'poller\\_output\\_boost\\_arch\\_%'")
    assert archives == '', f'Boost left archive tables behind: {archives}'

    # Delete the device the way the console does: choose the action, then confirm it.
    browser = Browser(origin)
    browser.login('admin', password)
    page = browser.request('/host.php')
    token = re.search(r'''csrfMagicToken\s*=\s*['"]([^'"]+)''', page)[1]
    confirm = browser.request('/host.php', {'__csrf_magic': token, 'action': 'actions',
                                            'drp_action': '1', f'chk_{host}': 'on'})
    # The serialized list holds double quotes, so the page quotes the value with single ones.
    selected = re.search(r"name='selected_items' value='([^']+)'", confirm)
    assert selected, 'The delete confirmation did not list the device'
    browser.request('/host.php', {'__csrf_magic': token, 'action': 'actions', 'drp_action': '1',
                                  'delete_type': '2', 'selected_items': selected[1]})

    for table, column, value in [('host', 'id', host), ('graph_local', 'host_id', host),
                                 ('data_local', 'host_id', host), ('poller_item', 'host_id', host),
                                 ('graph_templates_graph', 'local_graph_id', graph),
                                 ('data_template_data', 'local_data_id', data_source)]:
        left = sql(f'SELECT COUNT(*) FROM {table} WHERE {column}={value}')
        assert left == '0', f'Deleting the device left {left} row(s) in {table}'

print('Polled a device into its RRD file and removed the device with its graphs and data sources')
