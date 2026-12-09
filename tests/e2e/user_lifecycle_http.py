"""Grant, revoke and delete a user from the console while that user is signed in."""

import re
import urllib.error

from disposable_http import Browser, installation

DEVICES_REALM = 3  # host.php


def fetch(browser, path, fields=None):
    """Return the status and body, including the 403 page a denied request gets."""
    try:
        return 200, browser.request(path, fields)
    except urllib.error.HTTPError as error:
        return error.code, error.read().decode()


def token(page):
    return re.search(r'''csrfMagicToken\s*=\s*['"]([^'"]+)''', page)[1]


def open_devices(browser):
    status, page = fetch(browser, '/host.php')
    if 'cactiRedirect' in page:
        # After a permission change the first request asks the browser to reload.
        status, page = fetch(browser, '/host.php')
    return status, page


def can_open_devices(browser):
    status, page = open_devices(browser)
    return status == 200 and "id='host_template_id'" in page


def denied_devices(browser):
    # The denial page is served with status 200 for a full page load, so read the page.
    status, page = open_devices(browser)
    return 'Permission Denied' in page and "id='host_template_id'" not in page


def signed_out(page):
    return re.search(r'''name=['"]login_password['"]''', page) or 'cactiLoginSuspend' in page


with installation() as (sql, origin, password, cli):
    admin = Browser(origin)
    admin.login('admin', password)

    cli('cli/copy_user.php', 'guest', 'operator')
    user = int(sql("SELECT id FROM user_auth WHERE username='operator'"))
    secret = password[::-1]
    hashed = cli('-r', 'print password_hash($argv[1], PASSWORD_DEFAULT);', '--', secret)
    sql(f"UPDATE user_auth SET password='{hashed}', enabled='on', must_change_password='', "
        f"password_change='', login_opts=1 WHERE id={user}")
    realms = sql(f'SELECT realm_id FROM user_auth_realm WHERE user_id={user}').split()
    assert str(DEVICES_REALM) not in realms, 'The guest template unexpectedly manages devices'

    operator = Browser(origin)
    operator.login('operator', secret)
    assert denied_devices(operator), 'Expected a denied device list'

    def save_realms(realm_ids):
        page = admin.request(f'/user_admin.php?action=user_edit&tab=realms&id={user}')
        fields = {'__csrf_magic': token(page), 'action': 'save', 'id': str(user),
                  'tab': 'realms', 'save_component_realm_perms': '1'}
        fields.update({f'section{realm}': 'on' for realm in realm_ids})
        admin.request('/user_admin.php', fields)

    # A grant and a revocation reach the operator's open session without a new sign-in.
    save_realms(realms + [str(DEVICES_REALM)])
    assert sql(f'SELECT COUNT(*) FROM user_auth_realm WHERE user_id={user} AND realm_id={DEVICES_REALM}') == '1'
    assert can_open_devices(operator), 'The granted realm did not reach the signed-in user'
    save_realms(realms)
    assert denied_devices(operator), 'The revoked realm still opens the device list'

    # Delete the user the way the console does: choose the action, then confirm it.
    page = admin.request('/user_admin.php')
    confirm = admin.request('/user_admin.php', {'__csrf_magic': token(page), 'action': 'actions',
                                                'drp_action': '1', f'chk_{user}': 'on'})
    selected = re.search(r"name='selected_items' value='([^']+)'", confirm)
    assert selected, 'The delete confirmation did not list the user'
    admin.request('/user_admin.php', {'__csrf_magic': token(page), 'action': 'actions',
                                      'drp_action': '1', 'selected_items': selected[1]})
    for table, column in [('user_auth', 'id'), ('user_auth_realm', 'user_id'), ('user_auth_perms', 'user_id'),
                          ('settings_user', 'user_id'), ('user_auth_group_members', 'user_id')]:
        left = sql(f'SELECT COUNT(*) FROM {table} WHERE {column}={user}')
        assert left == '0', f'Deleting the user left {left} row(s) in {table}'

    # The deleted user's session must not keep working.
    status, page = fetch(operator, '/graph_view.php')
    assert signed_out(page), f'A deleted user still reaches the graphs (status {status})'
    assert signed_out(open_devices(operator)[1]), 'A deleted user still reaches the console'

print('Granted, revoked and deleted a signed-in user, and the session followed each change')
