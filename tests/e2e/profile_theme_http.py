"""Persist an installed theme through the profile handler and load it in a fresh session."""
# Copyright (C) 2026 The Cacti Group. GPL-2.0-or-later.
import re

from disposable_http import Browser, installation


with installation() as (sql, origin, password, _):
    browser = Browser(origin)
    browser.login('admin', password)
    profile = browser.request('/auth_profile.php?action=edit&tab=general')
    token = re.search(r'''csrfMagicToken\s*=\s*['"]([^'"]+)''', profile)
    assert token and 'selected_theme' in profile, 'Expected the profile settings form'
    browser.request('/auth_profile.php?action=update_data&tab=general', {
        '__csrf_magic': token[1], 'name': 'selected_theme', 'value': 'dark'})
    assert sql("SELECT value FROM settings_user WHERE user_id=1 AND name='selected_theme'") == 'dark'
    for fresh_session in (False, True):
        if fresh_session:
            browser = Browser(origin)
            browser.login('admin', password)
        page = browser.request('/index.php?newtheme=1')
        assert re.search(r'''/themes/dark/main\.css[?'"]''', page), 'Expected the saved stylesheet'
