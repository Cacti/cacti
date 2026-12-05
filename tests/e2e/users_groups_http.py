"""Drive the user, group, domain, profile and password-change pages through an authenticated session."""
# Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.
import html
import re
import urllib.error
import urllib.parse

from disposable_http import Browser, installation


failures = []


def check(condition, message):
    if not condition:
        failures.append(message)
        print('FAIL: ' + message)


def token(page):
    found = re.search(r'''csrfMagicToken\s*=\s*['"]([^'"]+)''', page)
    assert found, 'The page is missing the session token'
    return found[1]


def checkbox_checked(page, name):
    field = re.search(r"<input[^>]*\bid='" + re.escape(name) + r"'[^>]*>", page)
    assert field, f'The {name} checkbox is missing'
    return re.search(r'\schecked[\s>]', field[0]) is not None


def options(page, name):
    select = re.search(r"<select[^>]*\bid='" + re.escape(name) + r"'[^>]*>(.*?)</select>", page, re.S)
    assert select, f'The {name} dropdown is missing'
    return {value: html.unescape(text).strip()
            for value, text in re.findall(r"""<option value=['"]([^'"]*)['"][^>]*>([^<]*)""", select[1])}


with installation() as (sql, origin, password, cli):
    browser = Browser(origin)
    browser.login('admin', password)
    errors = []

    def new_log_lines():
        log = cli('-r', 'print @file_get_contents("log/cacti.log");')
        lines = [line for line in log.splitlines() if re.search(r'ERROR|WARNING|NOTICE|DEPRECATED', line)]
        new = lines[len(errors):]
        errors.extend(new)
        return new

    # the domain list sorts by its own columns; a CN column, requested or stored, falls back to the name
    sql("INSERT INTO user_domains (domain_id, domain_name, type, enabled) VALUES "
        "(41, 'R&D one', 1, 'on'), (42, 'R&D two', 1, 'on'), (43, 'R&D three', 1, 'on')")
    # the first visit registers the header columns, which get_order_string() then accepts
    browser.request('/user_domains.php')
    page = browser.request('/user_domains.php?sort_column=cn_full_name&sort_direction=DESC&filter=&rows=-1')
    check('R&amp;D two' in page, 'A CN sort column emptied the domain list')
    page = browser.request('/user_domains.php')
    check('R&amp;D two' in page, 'A stored CN sort column emptied the domain list')
    check(not new_log_lines(), 'The domain list logged an error')

    # the domain pages link back to user_domains.php with the filter encoded
    page = browser.request('/user_domains.php?' + urllib.parse.urlencode({'filter': 'R&D', 'rows': 1, 'page': 1}))
    links = set(re.findall(r"data-url='([^']*)'", page))
    check('user_domains.php?filter=R%26D&amp;page=2' in links, f'Unexpected domain page links: {sorted(links)}')

    # a domain that no longer exists is edited as a new one
    page = browser.request('/user_domains.php?action=edit&domain_id=999')
    check('User Domain [new]' in page, 'A missing domain was not edited as new')
    check(not new_log_lines(), 'Editing a missing domain logged an error')

    # the group membership form posts back to the group membership tab
    page = browser.request('/user_admin.php?action=user_edit&tab=permsgr&id=1')
    forms = re.findall(r"<form[^>]*\bid='chk'[^>]*\baction='([^']*)'", page)
    check(forms == ['user_admin.php?tab=permsgr&amp;id=1'], f'Unexpected group membership form: {forms}')

    # a group's settings tab reads only the group's stored settings, never a user's with the same id
    sql("INSERT INTO user_auth_group (id, name, description, enabled) VALUES (1, 'Fixture group', '', 'on')")
    sql("REPLACE INTO settings_user (user_id, name, value) VALUES (1, 'hide_disabled', '')")
    sql("REPLACE INTO settings_user_group (group_id, name, value) VALUES (1, 'show_aggregates', '')")
    page = browser.request('/user_group_admin.php?action=edit&tab=settings&id=1')
    check(checkbox_checked(page, 'hide_disabled'), 'A user setting replaced the group default')
    check(not checkbox_checked(page, 'show_aggregates'), 'The group setting was replaced by its default')

    # a group that no longer exists is edited as a new one
    page = browser.request('/user_group_admin.php?action=edit&tab=general&id=999')
    check('User Group Management [new]' in page, 'A missing group was not edited as new')
    check(not new_log_lines(), 'Editing a missing group logged an error')

    # removing a group removes its settings
    page = browser.request('/user_group_admin.php')
    confirm = browser.request('/user_group_admin.php', {'action': 'actions', 'drp_action': '1', 'chk_1': 'on',
                                                        '__csrf_magic': token(page)})
    selected = re.search(r"name='selected_items' value='([^']*)'", confirm)
    assert selected, 'The group removal was not confirmed'
    browser.request('/user_group_admin.php', {'action': 'actions', 'drp_action': '1',
                                              'selected_items': html.unescape(selected[1]),
                                              '__csrf_magic': token(confirm)})
    assert sql('SELECT COUNT(*) FROM user_auth_group WHERE id = 1') == '0', 'The group was not removed'
    check(sql('SELECT COUNT(*) FROM settings_user_group WHERE group_id = 1') == '0', 'The group settings were left behind')

    # Preview View is offered next to List View as a default view
    page = browser.request('/auth_profile.php?action=edit')
    views = options(page, 'default_view_mode')
    check(views.get('2') == 'List View' and views.get('3') == 'Preview View', f'Unexpected default views: {views}')

    # a profile setting update or reset that names its setting with a list is refused, and nothing is stored
    sql("DELETE FROM settings_user WHERE user_id = 1")
    page = browser.request('/auth_profile.php?action=edit')
    for fields in ({'action': 'reset_default', 'tab': 'general', 'name[]': 'hide_disabled'},
                   {'action': 'update_data', 'tab': 'general', 'name[]': 'hide_disabled', 'value': 'on'}):
        try:
            browser.request('/auth_profile.php', {**fields, '__csrf_magic': token(page)})
            status = 200
        except urllib.error.HTTPError as error:
            status = error.code
        check(status == 400, f"A {fields['action']} with a list name answered HTTP {status}")
    check(sql('SELECT COUNT(*) FROM settings_user WHERE user_id = 1') == '0', 'A list name stored a setting')
    check(not new_log_lines(), 'A list name logged an error')
    # an update named by a string, including an empty value from an unchecked box, is still stored
    for value in ('on', ''):
        browser.request('/auth_profile.php', {'action': 'update_data', 'tab': 'general', 'name': 'hide_disabled',
                                              'value': value, '__csrf_magic': token(page)})
        stored = sql("SELECT value FROM settings_user WHERE user_id = 1 AND name = 'hide_disabled'")
        check(stored == value, f'A setting update stored {stored!r} instead of {value!r}')

    # an account without a password is asked only for a new one
    page = browser.request('/auth_changepassword.php')
    check('Please enter your current password' in page, 'An account with a password was not asked for it')
    sql("UPDATE user_auth SET password = '' WHERE id = 1")
    page = browser.request('/auth_changepassword.php')
    check('Please enter your new Cacti password.' in page, 'An account without a password was asked for it')
    check('Please enter your current password' not in page, 'An account without a password was asked for it')

    check(not new_log_lines(), 'A page logged an error')
    if failures:
        raise SystemExit(f'{len(failures)} check(s) failed')
    print('users and groups pages: all checks passed')
