"""Save Data Collectors through pollers.php as an administrator and as a device manager.

The duplicate host check looks up every name and address it is given; the values
must reach MariaDB as bound values.  The remote database connection, its test
and Full Sync take the Settings permission, not only the one that opens the page.
"""

import re

from disposable_http import Browser, installation

MARK = 'COLLECTOR_ZONE_MARK'
# an address, a zone separator and a zone that is not an interface name
ZONED = "192.0.2.77%z'" + MARK


failures = []


def check(condition, message):
    if not condition:
        failures.append(message)
        print('FAIL: ' + message)


def token(page):
    found = re.search(r'''csrfMagicToken\s*=\s*['"]([^'"]+)''', page)
    assert found, 'Page is missing the session token'
    return found[1]


def save(browser, **fields):
    form = {'id': '0', 'name': 'Collector', 'hostname': '', 'timezone': 'UTC', 'notes': '',
            'processes': '1', 'threads': '1', 'sync_interval': '7200', 'dbdefault': 'cacti',
            'dbuser': 'cactiuser', 'dbpass': '', 'dbport': '3306', 'dbretries': '1',
            'dbsslkey': '', 'dbsslcert': '', 'dbsslca': ''}
    form.update(fields)
    if 'dbhost' not in fields:
        # a database host of its own, so only the hostname can be a duplicate
        form['dbhost'] = 'db-' + re.sub('[^a-z0-9]+', '-', form['name'].lower()) + '.example.test'
    page = browser.request('/pollers.php?action=edit&id=' + form['id'])
    form.update({'action': 'save', 'save_component_poller': '1', '__csrf_magic': token(page)})
    return browser.request('/pollers.php', form)


def full_sync(browser, poller_id):
    page = browser.request('/pollers.php')
    return browser.request('/pollers.php', {
        'action': 'actions', 'drp_action': '4', '__csrf_magic': token(page),
        'selected_items': 'a:1:{i:0;s:%d:"%s";}' % (len(str(poller_id)), poller_id)})


def connection_test(browser):
    page = browser.request('/pollers.php?action=edit&id=2')
    return browser.request('/pollers.php?action=ping', {
        '__csrf_magic': token(page), 'dbhost': '127.0.0.1', 'dbuser': 'nobody', 'dbpass': 'nobody',
        'dbdefault': 'cacti', 'dbport': '9', 'dbretries': '1', 'dbsslkey': '', 'dbsslcert': '',
        'dbsslca': ''})


with installation() as (sql, origin, password, cli):
    def count(where):
        return int(sql('SELECT COUNT(*) FROM poller WHERE ' + where))

    sql("INSERT INTO poller (id, name, hostname, dbhost, dbport, dbretries) VALUES "
        "(2, 'Remote A', '192.0.2.10', '127.0.0.1', 9, 1), "
        "(3, 'Remote B', 'fe80::1%eth0', '', 3306, 1), "
        "(4, 'Remote C', '2001:db8::5', 'dbx1.example.test', 3306, 1), "
        "(5, 'Remote D', 'collector-d', '', 3306, 1), "
        "(6, 'Remote E', 'remote-e.example.test', 'db-e.example.test', 3306, 1)")
    sql("INSERT INTO user_auth (username, password, realm, full_name, must_change_password, show_tree, "
        "show_list, show_preview, graph_settings, login_opts, policy_graphs, policy_trees, policy_hosts, "
        "policy_graph_templates, enabled) SELECT 'devices', password, 0, 'Device manager', '', 'on', 'on', "
        "'on', 'on', 2, 1, 1, 1, 1, 'on' FROM user_auth WHERE id = 1")
    sql("INSERT INTO user_auth_realm (realm_id, user_id) SELECT realms.realm_id, user_auth.id FROM user_auth "
        "JOIN (SELECT 3 AS realm_id UNION SELECT 7 UNION SELECT 8) AS realms WHERE username = 'devices'")

    admin = Browser(origin)
    admin.login('admin', password)
    devices = Browser(origin)
    devices.login('devices', password)

    # The administrator sees the connection and Full Sync, the device manager does not.
    def has_connection(page):
        return re.search(r"""name=['"]dbhost['"]""", page) is not None

    def has_full_sync(page):
        return re.search(r"<option value=['\"]4['\"][^>]*>Full Sync<", page) is not None

    check(has_connection(admin.request('/pollers.php?action=edit&id=2')),
          'The administrator does not see the remote database connection')
    check(not has_connection(devices.request('/pollers.php?action=edit&id=2')),
          'The device manager sees the remote database connection')
    check(has_full_sync(admin.request('/pollers.php')), 'The administrator is not offered Full Sync')
    check(not has_full_sync(devices.request('/pollers.php')), 'The device manager is offered Full Sync')

    # A device manager saving a collector keeps its remote database connection.
    save(devices, id='6', name='Remote E2', hostname='remote-e.example.test',
         dbhost='other-db.example.test', dbuser='other', dbpass='other')
    check(sql("SELECT CONCAT_WS('|', name, dbhost, dbuser, dbpass) FROM poller WHERE id = 6")
          == 'Remote E2|db-e.example.test||', 'The device manager changed the remote database connection')

    # Only the administrator runs the connection test.
    check(connection_test(devices).strip() == '', 'The device manager ran the connection test')
    check('Connection Failed' in connection_test(admin), 'The administrator could not run the connection test')

    # Only the administrator runs Full Sync; the collector points at a closed local port.
    def sync_log():
        return cli('-r', "print @file_get_contents('log/cacti.log');")

    full_sync(devices, 2)
    check('synchroniz' not in sync_log().lower(), 'Full Sync ran for the device manager')
    full_sync(admin, 2)
    check('failed synchronization by user admin' in sync_log(), 'Full Sync did not run for the administrator')

    # A zone that holds a quote is bound like any other value.
    sql("SET GLOBAL log_output = 'TABLE'")
    sql('TRUNCATE TABLE mysql.general_log')
    sql("SET GLOBAL general_log = 'ON'")
    save(devices, name='Zoned', hostname=ZONED)
    sql("SET GLOBAL general_log = 'OFF'")
    # the batch client escapes backslashes in what it prints
    logged = sql("SELECT CONVERT(argument USING utf8mb4) FROM mysql.general_log "
                 "WHERE argument LIKE '%FROM poller%' AND argument LIKE '%" + MARK + "%'").replace('\\\\', '\\')
    check(logged != '', 'The duplicate check did not look up the zoned value')
    check(ZONED not in logged, 'The zoned value reached the SQL text unescaped: ' + logged)
    check(ZONED.replace("'", "\\'") in logged, 'The zoned value was not sent as a quoted value: ' + logged)
    check(count("name = 'Zoned'") == 1, 'The collector with the zoned value was not saved')

    # Every existing collector is still found as a duplicate.
    for name, hostname in [('Dup v4', '192.0.2.10'), ('Dup zoned', 'fe80::1%eth0'),
                           ('Dup v6', '2001:db8::5'), ('Dup short', 'collector-d'),
                           ('Dup dns', 'remote-e.example.test')]:
        save(admin, name=name, hostname=hostname)
        check(count("name = '%s'" % name) == 0, hostname + ' was not found as a duplicate')

    # A new short name or zoned address is not a duplicate of an unrelated collector.
    save(admin, name='New short', hostname='collector-f')
    check(count("name = 'New short'") == 1, 'A new short hostname was taken as a duplicate')
    save(admin, name='New zoned', hostname='fe80::2%eth1', dbhost='fe80::9%eth1')
    check(count("name = 'New zoned'") == 1, 'A new zoned address was taken as a duplicate')

    # The database host check compares the name as text, not as a LIKE pattern.
    save(admin, id='6', name='Remote E3', hostname='remote-e.example.test', dbhost='db_1.example.test')
    check(sql('SELECT dbhost FROM poller WHERE id = 6') == 'db_1.example.test',
          'db_1.example.test was taken as a duplicate of dbx1.example.test')

    # The duplicate database host message names the database host.
    page = save(admin, id='2', name='Remote A2', hostname='192.0.2.10', dbhost='dbx1.example.test')
    check(sql('SELECT name FROM poller WHERE id = 2') == 'Remote A', 'A duplicate database host was saved')
    named = re.search(r'already used this database hostname(?:&#0?39;|&apos;|\\u0027|\W)+([A-Za-z0-9_.:-]+)', page)
    check(named is not None and named[1] == 'dbx1.example.test',
          'The duplicate database host message names ' + (named[1] if named else 'nothing'))

if failures:
    raise SystemExit('%d check(s) failed' % len(failures))

print('Verified bound duplicate checks, duplicate detection and the Settings permission for collector connections.')
