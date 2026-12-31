"""Exercise jsTree requests, the CLI and sort changes against the same MariaDB tree."""
# Copyright (C) 2026 The Cacti Group. GPL-2.0-or-later.
import json
import re
from subprocess import CalledProcessError
from urllib.error import HTTPError

from disposable_http import Browser, installation


with installation() as (sql, origin, password, cli):
    browser = Browser(origin)
    browser.login('admin', password)
    tree = sql("INSERT INTO graph_tree (name, enabled, user_id, sort_type) "
               "VALUES ('Editor fixture', 'on', 1, 1); SELECT LAST_INSERT_ID()")
    page = browser.request(f'/tree.php?action=edit&id={tree}')
    token = re.search(r'''csrfMagicToken\s*=\s*['"]([^'"]+)''', page)
    assert token and 'save_component_tree' in page

    def post(action, **fields):
        return browser.request('/tree.php?action=' + action, {
            'tree_id': tree, '__csrf_magic': token[1], **fields})

    def roots():
        return sql(f"SELECT GROUP_CONCAT(title ORDER BY position) FROM graph_tree_items "
                   f"WHERE graph_tree_id={tree} AND parent=0")

    device = sql("INSERT INTO host (description, hostname) VALUES ('Editor device', 'localhost'); "
                 "SELECT LAST_INSERT_ID()")
    west = json.loads(post('create_node', id='#', position=0, text='West'))['id']
    east = json.loads(post('create_node', id='#', position=1, text='East'))['id']
    assert roots() == 'West,East'
    assert json.loads(post('rename_node', id=east, text='West'))['text'] == 'East'
    first = json.loads(post('create_node', id='#', position=0, text='First'))['id']
    post('delete_node', id=first)
    copied = json.loads(post('copy_node', id='thost:' + device, parent='#', position=1))['id']
    assert roots() == 'West,,East'
    post('delete_node', id=copied + '_thost:' + device)
    assert sql(f"SELECT GROUP_CONCAT(position ORDER BY position) FROM graph_tree_items "
               f"WHERE graph_tree_id={tree} AND parent=0") == '1,2'
    leaf = json.loads(post('copy_node', id='thost:' + device, parent=west, position=0))['id']
    for command in [('cli/add_tree.php',), ('bin/cacti', 'tree:add')]:
        try:
            cli(*command, '--type=node', '--node-type=header', '--name=Rejected',
                '--tree-id=' + tree, '--parent-node=' + leaf.split(':')[1])
        except CalledProcessError as exc:
            assert exc.returncode == 1 and 'Failed to add tree node.' in exc.stderr
            assert 'Added Node' not in exc.stdout
        else:
            raise AssertionError(f'{command} accepted a device as a parent')

    post('save', id=tree, name='Editor fixture', enabled='on', sort_type=2,
         sequence=1, save_component_tree=1)
    assert roots() == 'East,West'
    assert json.loads(post('rename_node', id=west, text='Central'))['result'] == 'true'
    assert roots() == 'Central,East'
    post('move_node', id=east, parent=west, position=0)
    assert roots() == 'Central'
    try:
        post('move_node', id=west, parent=east, position=0)
    except HTTPError as exc:
        assert exc.code == 409
    else:
        raise AssertionError('Editor accepted a cycle')
    assert roots() == 'Central'
    sql(f"INSERT INTO reports_items (item_type, tree_id, host_id, item_text, branch_id) VALUES (3,{tree},0,'',{leaf.split(':')[1]})")
    post('delete_node', id=west)
    assert sql(f'SELECT COUNT(*) FROM graph_tree_items WHERE graph_tree_id={tree}') == '0'
    assert sql(f'SELECT COUNT(*) FROM reports_items WHERE tree_id={tree}') == '0'

    for action, fields in [('create_node', dict(id=west, text='Stale')),
                           ('copy_node', dict(id='thost:' + device, parent=west))]:
        try:
            post(action, position=0, **fields)
        except HTTPError as exc:
            assert exc.code == 404
        else:
            raise AssertionError('Editor accepted a deleted parent')
    assert sql(f'SELECT COUNT(*) FROM graph_tree_items WHERE graph_tree_id={tree}') == '0'
    print('PASS: Cacti tree editor and CLI')
