"""Sign in as a user with device permissions and check what the graph, console and report filters name."""
# Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.
import html
import re

from disposable_http import Browser, installation


failures = []


def check(condition, message):
    if not condition:
        failures.append(message)
        print('FAIL: ' + message)


def options(page, name):
    select = re.search(r"<select[^>]*\bid=['\"]" + re.escape(name) + r"['\"][^>]*>(.*?)</select>", page, re.S)
    assert select, f'The {name} dropdown is missing'
    return {value: html.unescape(text).strip()
            for value, text in re.findall(r"""<option value=['"]([^'"]*)['"][^>]*>([^<]*)""", select[1])}


with installation() as (sql, origin, password, cli):
    hashed = cli('-r', "print password_hash(getenv('CACTI_TEST_PASSWORD'), PASSWORD_DEFAULT);")

    # Site 3, its device 2 and its location are hidden from the viewer, whose
    # Deny device policy has one exception, device 3 at site 4. The viewer may
    # also manage graphs and data sources and write reports. The disabled
    # device 4 is hidden from the viewer, and from the administrator's own
    # device lists by the administrator's "hide disabled devices" setting.
    sql("DELETE FROM sites; "
        "INSERT INTO sites (id, name) VALUES (3, 'SECRET-SITE-PROD'), (4, 'ALLOWED-SITE'); "
        "INSERT INTO host (id, poller_id, site_id, host_template_id, description, hostname, location, disabled, status) VALUES "
        "(2, 1, 3, 0, 'SECRET-DEVICE-TWO', '192.0.2.2', 'SECRET-LOC-DC1', '', 3), "
        "(3, 1, 4, 0, 'ALLOWED-DEVICE', '192.0.2.3', 'ALLOWED-LOC', '', 3), "
        "(4, 1, 4, 0, 'DISABLED-DEVICE', '192.0.2.4', '', 'on', 0); "
        "INSERT INTO settings_user (user_id, name, value) VALUES (1, 'hide_disabled', 'on'); "
        "INSERT INTO user_auth (id, username, password, realm, full_name, enabled, must_change_password, show_tree, show_list, "
        "show_preview, graph_settings, login_opts, policy_graphs, policy_trees, policy_hosts, policy_graph_templates) VALUES "
        f"(5, 'viewer', '{hashed}', 0, 'Viewer', 'on', '', 'on', 'on', 'on', 'on', 1, 2, 2, 2, 2); "
        "INSERT INTO user_auth_realm (user_id, realm_id) VALUES (5, 7), (5, 8), (5, 3), (5, 5), (5, 15), (5, 22); "
        "INSERT INTO user_auth_perms (user_id, item_id, type) VALUES (5, 3, 3); "
        "INSERT INTO reports (id, user_id, name, from_name, from_email, email, bcc) VALUES (1, 5, 'Viewer report', '', '', '', ''); "
        "INSERT INTO reports_items (id, report_id, item_type, site_id, host_id, sequence, item_text) VALUES (1, 1, 1, 3, -1, 1, ''); "
        "UPDATE automation_networks SET enabled = ''")

    viewer = Browser(origin)
    viewer.login('viewer', password)

    page = viewer.request('/graph_view.php?action=list&host_id=-1&site_id=-1&location=-1')
    sites = options(page, 'site_id')
    check('SECRET-SITE-PROD' not in sites.values(), 'The Site filter names a hidden site')
    check('ALLOWED-SITE' in sites.values(), 'The Site filter misses an allowed site')
    locations = options(page, 'location')
    check('SECRET-LOC-DC1' not in locations, 'The Location filter names the location of a hidden device')
    check('ALLOWED-LOC' in locations, 'The Location filter misses the location of an allowed device')

    for mode in ('list', 'preview'):
        page = viewer.request(f'/graph_view.php?action={mode}&host_id=2')
        check('SECRET-DEVICE-TWO' not in ' '.join(options(page, 'host_id').values()), f'The {mode} Device filter names a hidden device')

    page = viewer.request('/graph_view.php?action=list&host_id=-1&site_id=3&location=-1')
    check('SECRET-LOC-DC1' not in options(page, 'location'), 'The Location filter of a hidden site names its locations')

    page = viewer.request('/reports_user.php?action=item_edit&id=1&item_id=1')
    sites = options(page, 'site_id')
    check('SECRET-SITE-PROD' not in sites.values(), 'A report item names a hidden site')
    check(sites.get('3') == 'Restricted', 'A report item does not keep its saved hidden site')
    check(sites.get('4') == 'ALLOWED-SITE', 'A report item misses an allowed site')

    for path in ('/graphs.php?host_id=2&site_id=-1', '/data_sources.php?host_id=2&site_id=-1', '/data_debug.php?host_id=2&site_id=-1',
                 '/utilities.php?action=view_poller_cache&host_id=2', '/graphs.php?action=graph_edit&host_id=2',
                 '/data_sources.php?action=ds_edit&host_id=2'):
        page = viewer.request(path)
        check('SECRET-DEVICE-TWO' not in page, f'{path} names a hidden device')

    page = viewer.request('/graphs.php?host_id=3&site_id=-1')
    check('ALLOWED-DEVICE' in page, 'Graph Management does not name an allowed device')
    page = viewer.request('/graphs.php?host_id=4&site_id=-1')
    check('DISABLED-DEVICE' not in page and 'Graph Management [ Restricted ]' in page, 'Graph Management names a hidden disabled device')

    admin = Browser(origin)
    admin.login('admin', password)
    page = admin.request('/graph_view.php?action=list&host_id=-1&site_id=-1&location=-1')
    check('SECRET-LOC-DC1' in options(page, 'location'), 'The administrator misses a location')
    check('SECRET-SITE-PROD' in options(page, 'site_id').values(), 'The administrator misses a site')
    page = admin.request('/graphs.php?host_id=2&site_id=-1')
    check('SECRET-DEVICE-TWO' in page, 'Graph Management does not name the device to the administrator')
    for path in ('/graphs.php?host_id=4&site_id=-1', '/data_sources.php?host_id=4&site_id=-1',
                 '/graphs.php?action=graph_edit&host_id=4', '/data_sources.php?action=ds_edit&host_id=4'):
        page = admin.request(path)
        check('DISABLED-DEVICE' in page, f'{path} does not name a disabled device to the administrator')
    page = admin.request('/data_debug.php?host_id=4&site_id=-1')
    check('DISABLED-DEVICE ( 192.0.2.4 )' in page, 'The Data Source Troubleshooter does not name a disabled device and its hostname to the administrator')

if failures:
    raise SystemExit(f'{len(failures)} graph filter check(s) failed')

print('graph filter permissions: all checks passed')
