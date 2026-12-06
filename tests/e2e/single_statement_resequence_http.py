"""Exercise the maintenance branch's PDO connection and tree sorting through Cacti."""

import re

from disposable_http import Browser, installation


def post_action(browser, path):
    # tree.php refuses a state change that is not a POST, so send the action
    # the way the page's cactiPostAction links do, with the session token
    token = re.search(r'''csrfMagicToken\s*=\s*['"]([^'"]+)''', browser.request('/tree.php'))
    assert token, 'Tree page is missing the session token'
    return browser.request(path, {'__csrf_magic': token[1]})


with installation() as (sql, origin, password, cli):
    driver_check = """
require 'include/global.php';
if (db_fetch_cell_prepared('SELECT ?', array(7)) != 7) {
    exit(1);
}
$db = db_connect_real($database_hostname, $database_username, $database_password,
    $database_default, $database_type, $database_port);
if ($db->query('SELECT 1; SELECT 2') === false && $db->errorInfo()[1] == 1064) {
    print 'single statement';
}
"""
    assert cli('-r', driver_check).strip().endswith('single statement'), 'Unexpected MySQL connection policy'

    browser = Browser(origin)
    browser.login('admin', password)
    sql("INSERT INTO graph_tree (name, sequence) VALUES ('Sort A', 0), ('Sort B', 0)")
    for action, expected in [('sortdesc', 'Sort B,Sort A'), ('sortasc', 'Sort A,Sort B')]:
        post_action(browser, '/tree.php?action=' + action)
        order = sql("SELECT GROUP_CONCAT(name ORDER BY sequence) FROM graph_tree WHERE name IN ('Sort A','Sort B')")
        assert order == expected, (action, order)

    tree_id = int(sql("SELECT id FROM graph_tree WHERE name='Sort A'"))
    sql("UPDATE graph_tree SET sequence=0 WHERE name IN ('Sort A','Sort B')")
    post_action(browser, '/tree.php?action=tree_down&id=' + str(tree_id))
    assert int(sql('SELECT COUNT(DISTINCT sequence) FROM graph_tree')) == int(sql('SELECT COUNT(*) FROM graph_tree'))
    assert int(sql('SELECT MIN(sequence) FROM graph_tree')) == 1

    sql("INSERT INTO snmp_query (id,name) VALUES (97,'Fixture query')")
    sql("INSERT INTO snmp_query_graph (id,snmp_query_id,name) VALUES (97,97,'Fixture graph')")
    sql("INSERT INTO snmp_query_graph_sv (snmp_query_graph_id,field_name,sequence,text) VALUES "
        "(97,'title',0,'First'),(97,'title',0,'Second'),(97,'other',8,'Other field'),"
        "(98,'title',6,'Other group')")
    browser.request('/data_queries.php?action=item_edit&id=97&snmp_query_id=97')
    assert sql("SELECT GROUP_CONCAT(sequence ORDER BY id) FROM snmp_query_graph_sv "
               "WHERE snmp_query_graph_id=97 AND field_name='title'") == '1,2'
    assert sql("SELECT sequence FROM snmp_query_graph_sv WHERE text='Other field'") == '8'
    assert sql("SELECT sequence FROM snmp_query_graph_sv WHERE text='Other group'") == '6'

print('Verified the PDO policy, prepared reads, tree sorting, and scoped data-query resequencing.')
