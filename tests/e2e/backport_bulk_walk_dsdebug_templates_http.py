"""Verify bulk_walk_size mass-change, dsdebug RRD path/owner guards, and template orphan XSS escaping end to end."""

import json
from pathlib import Path
import re
import secrets
import shutil
import subprocess
import time
import urllib.request

from disposable_http import Browser, installation


def extract_csrf(html):
    match = re.search(r'''csrfMagicToken\s*=\s*['"]([^'"]+)''', html)
    if match:
        return match.group(1)
    match = re.search(r'''name=['"]__csrf_magic['"][^>]*value=['"]([^'"]+)''', html)
    assert match, 'Missing CSRF token in HTML response'
    return match.group(1)


def multipart_post(browser, path, fields, file_field, filename, file_bytes):
    boundary = '----CactiE2EBoundary' + secrets.token_hex(12)
    parts = []
    for name, value in fields.items():
        parts.append(
            (f'--{boundary}\r\n'
             f'Content-Disposition: form-data; name="{name}"\r\n\r\n'
             f'{value}\r\n').encode('utf-8')
        )
    parts.append(
        (f'--{boundary}\r\n'
         f'Content-Disposition: form-data; name="{file_field}"; filename="{filename}"\r\n'
         f'Content-Type: application/xml\r\n\r\n').encode('utf-8')
        + file_bytes
        + b'\r\n'
    )
    parts.append(f'--{boundary}--\r\n'.encode('utf-8'))
    body = b''.join(parts)

    req = urllib.request.Request(
        browser.origin + path,
        data=body,
        headers={'Content-Type': f'multipart/form-data; boundary={boundary}'},
        method='POST',
    )
    with browser.opener.open(req, timeout=20) as response:
        return response.read().decode('utf-8', errors='replace')


with installation() as (sql, origin, password, cli):
    rrdtool = shutil.which('rrdtool')
    if rrdtool is None:
        raise RuntimeError('RRDtool is required for the E2E verification')

    sql("REPLACE INTO settings (name,value) VALUES ('path_rrdtool',UNHEX('" +
        rrdtool.encode().hex() + "')),('rrdtool_version','rrd-1.8.x'),('log_verbosity','5')")

    browser = Browser(origin)
    browser.login('admin', password)

    # ------------------------------------------------------------------
    # 1. include/global_arrays.php: bulk_walk_size mass change via host.php
    # ------------------------------------------------------------------
    sql("INSERT INTO host (id,description,hostname,snmp_community,snmp_version,bulk_walk_size,deleted) VALUES "
        "(9201,'BulkWalk Target 1','127.0.0.1','',0,-1,''),"
        "(9202,'BulkWalk Target 2','127.0.0.1','',0,-1,''),"
        "(9203,'BulkWalk Control','127.0.0.1','',0,-1,'')")

    host_page = browser.request('/host.php')
    token = extract_csrf(host_page)

    confirm_html = browser.request('/host.php', {
        'action': 'actions',
        'drp_action': '4',
        'chk_9201': 'on',
        'chk_9202': 'on',
        '__csrf_magic': token,
    })

    assert re.search(r'''name=['"]bulk_walk_size['"]''', confirm_html), \
        'Change Device Settings form is missing bulk_walk_size field'
    assert re.search(r'''name=['"]t_bulk_walk_size['"]''', confirm_html), \
        'Change Device Settings form is missing t_bulk_walk_size toggle'

    selected_match = re.search(r"""name='selected_items'\s+value='([^']+)'""", confirm_html)
    assert selected_match, 'Change Device Settings confirmation form is missing selected_items'
    confirm_token = extract_csrf(confirm_html)

    browser.request('/host.php', {
        'action': 'actions',
        'drp_action': '4',
        'selected_items': selected_match.group(1),
        't_bulk_walk_size': 'on',
        'bulk_walk_size': '30',
        '__csrf_magic': confirm_token,
    })

    host_rows = {}
    for line in sql('SELECT id, bulk_walk_size FROM host WHERE id IN (9201,9202,9203) ORDER BY id').splitlines():
        host_id, bulk_walk = line.split('\t')
        host_rows[int(host_id)] = int(bulk_walk)

    assert host_rows == {9201: 30, 9202: 30, 9203: -1}, f'Unexpected bulk_walk_size values: {host_rows}'
    print('E2E 1 PASS: host.php mass-change updated bulk_walk_size on selected devices only')

    # ------------------------------------------------------------------
    # 2. lib/dsdebug.php: get_data_source_path() and missing-file owner guard
    # ------------------------------------------------------------------
    cli('cli/import_package.php', '--filename=install/templates/Local_Linux_Machine.xml.gz')
    template = int(sql("SELECT id FROM graph_templates WHERE name='Unix - Processes'"))
    cli('cli/add_graphs.php', '--graph-type=cg', '--host-id=9201', f'--graph-template-id={template}')
    graph = int(sql(f'SELECT id FROM graph_local WHERE host_id=9201 AND graph_template_id={template}'))
    ds_id, ds_name = sql(
        'SELECT DISTINCT dtr.local_data_id, dtr.data_source_name '
        'FROM graph_templates_item gi '
        'JOIN data_template_rrd dtr ON dtr.id=gi.task_item_id '
        f'WHERE gi.local_graph_id={graph}'
    ).split('\t')

    # Use a bare filename (without <path_rra>/) so only get_data_source_path() normalizes it inside rra/.
    sql(f"UPDATE data_template_data SET data_source_path='dsdebug_e2e_{ds_id}.rrd' WHERE local_data_id={ds_id}")

    rrd_path = Path(cli('-r', "require 'include/global.php'; print get_data_source_path((int) $argv[1], true);", ds_id).strip())
    rra_dir = Path(cli('-r', 'print realpath("rra");').strip())
    assert rrd_path.is_absolute() and rrd_path.parent.resolve() == rra_dir, \
        f'Expected path inside {rra_dir}, got {rrd_path}'
    assert not rrd_path.exists(), f'Expected missing RRD file at {rrd_path}'

    init_info_hex = cli('-r', """
        $info = array(
            'rrd_folder_writable' => '',
            'rrd_exists'          => '',
            'rrd_writable'        => '',
            'active'              => '',
            'owner'               => '',
            'runas_poller'        => '',
            'runas_website'       => 'admin',
            'last_result'         => '',
            'valid_data'          => '',
            'rra_timestamp'       => '',
            'rra_timestamp2'      => '',
            'rrd_match'           => ''
        );
        print bin2hex(serialize($info));
    """).strip()

    now = int(time.time())
    sql(f"INSERT INTO data_debug (started, done, info, issue, user, datasource) "
        f"VALUES ({now}, 0, UNHEX('{init_info_hex}'), '', 1, {ds_id})")

    # Run real dsdebug_poller_bottom() while RRD file is still missing.
    cli('-r', "require 'include/global.php'; require_once 'lib/rrd.php'; require_once 'lib/dsdebug.php'; dsdebug_poller_bottom();")

    missing_state = json.loads(cli('-r', """
        require 'include/global.php';
        $row = db_fetch_row_prepared('SELECT done, info, issue FROM data_debug WHERE datasource = ?', array((int) $argv[1]));
        $log = file_exists('log/cacti.log') ? (string) file_get_contents('log/cacti.log') : '';
        print json_encode(array(
            'done'            => (int) $row['done'],
            'issue'           => (string) $row['issue'],
            'info'            => unserialize($row['info'], array('allowed_classes' => false)),
            'has_dsdebug_err' => strpos($log, 'lib/dsdebug.php') !== false || strpos($log, 'fileowner') !== false || strpos($log, 'filegroup') !== false,
            'log'             => $log
        ));
    """, ds_id))

    assert not missing_state['has_dsdebug_err'], f"Unexpected dsdebug error in cacti.log: {missing_state['log']}"
    assert missing_state['info']['rrd_folder_writable'] == 1, missing_state
    assert missing_state['info']['rrd_exists'] == 0, missing_state
    assert missing_state['info']['owner'] == '', missing_state

    # Now create the real RRD file at the resolved path and re-run dsdebug_poller_bottom().
    start = int(time.time()) // 300 * 300 - 3600
    subprocess.run(
        [rrdtool, 'create', str(rrd_path), '--start', str(start), '--step', '300',
         f'DS:{ds_name}:GAUGE:600:0:U', 'RRA:AVERAGE:0.5:1:100'],
        check=True,
    )
    sql(f"UPDATE data_debug SET done=0, issue='', info=UNHEX('{init_info_hex}') WHERE datasource={ds_id}")

    cli('-r', "require 'include/global.php'; require_once 'lib/rrd.php'; require_once 'lib/dsdebug.php'; dsdebug_poller_bottom();")

    present_state = json.loads(cli('-r', """
        require 'include/global.php';
        $row = db_fetch_row_prepared('SELECT done, info, issue FROM data_debug WHERE datasource = ?', array((int) $argv[1]));
        print json_encode(array(
            'done'  => (int) $row['done'],
            'issue' => (string) $row['issue'],
            'info'  => unserialize($row['info'], array('allowed_classes' => false))
        ));
    """, ds_id))

    assert present_state['info']['rrd_exists'] == 1, present_state
    assert present_state['info']['rrd_writable'] == 1, present_state
    assert ':' in str(present_state['info']['owner']) and len(str(present_state['info']['owner'])) > 1, present_state
    assert isinstance(present_state['info'].get('rrd_info'), dict) and len(present_state['info']['rrd_info']) > 0, present_state
    print('E2E 2 PASS: dsdebug_poller_bottom() normalized path and handled missing + existing RRD files cleanly')

    # ------------------------------------------------------------------
    # 3. templates_import.php: escape orphan item names in HTTP preview
    # ------------------------------------------------------------------
    exported_xml = cli(
        '-r',
        "require 'include/global.php'; require_once 'lib/export.php'; "
        "print get_item_xml('graph_template', (int) $argv[1], true);",
        str(template),
    )
    assert '<cacti>' in exported_xml, 'Failed to export graph template XML'

    orphan_hash = secrets.token_hex(16)
    xss_text_format = '<img src=x onerror=alert(9056)>'
    xss_value = '<script>alert(9056)</script>'
    sql(
        "INSERT INTO graph_templates_item "
        "(hash, local_graph_template_item_id, local_graph_id, graph_template_id, task_item_id, "
        "color_id, alpha, graph_type_id, cdef_id, consolidation_function_id, text_format, value, "
        "hard_return, gprint_id, sequence) VALUES ("
        f"'{orphan_hash}', 0, 0, {template}, 0, 0, 'FF', 1, 0, 1, "
        f"UNHEX('{xss_text_format.encode().hex()}'), UNHEX('{xss_value.encode().hex()}'), '', 2, 999)"
    )

    import_page = browser.request('/templates_import.php')
    import_token = extract_csrf(import_page)

    preview_html = multipart_post(
        browser,
        '/templates_import.php?preview_only=true',
        {
            'action': 'save',
            'save_component_import': '1',
            'preview_only': 'true',
            'import_data_source_profile': '0',
            '__csrf_magic': import_token,
        },
        'import_file',
        'unix_processes.xml',
        exported_xml.encode('utf-8'),
    )

    assert 'Orphans' in preview_html, f'Expected Orphans section in preview response: {preview_html[:500]}'
    assert xss_text_format not in preview_html, 'Unescaped <img> payload found in templates_import.php preview'
    assert xss_value not in preview_html, 'Unescaped <script> payload found in templates_import.php preview'
    assert '&lt;img src=x onerror=alert(9056)&gt;' in preview_html, \
        'Expected escaped <img> orphan text in templates_import.php preview'
    assert '&lt;script&gt;alert(9056)&lt;/script&gt;' in preview_html, \
        'Expected escaped <script> orphan value in templates_import.php preview'
    print('E2E 3 PASS: templates_import.php escaped orphan item names in HTTP preview response')

print('All #9056 E2E checks passed')
