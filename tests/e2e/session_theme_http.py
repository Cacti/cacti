"""Select an installed theme and verify its scope across authenticated HTTP sessions."""
# Copyright (C) 2026 The Cacti Group. GPL-2.0-or-later.
import re

from disposable_http import Browser, installation


def stylesheet(page):
    matches = set(re.findall(r'/themes/([a-z-]+)/main\.css[?"\']', page))
    assert len(matches) == 1, f'Expected one active theme, got {matches}'
    return matches.pop()


with installation() as (sql, origin, password, _):
    default = sql("SELECT value FROM settings WHERE name='selected_theme'")
    theme = 'dark' if default != 'dark' else 'modern'
    session = Browser(origin)
    session.login('admin', password)
    assert stylesheet(session.request('/index.php?newtheme=' + theme)) == theme
    assert stylesheet(session.request('/auth_profile.php')) == theme
    other = Browser(origin)
    other.login('admin', password)
    assert stylesheet(other.request('/auth_profile.php')) == default
