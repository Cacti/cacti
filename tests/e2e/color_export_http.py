"""Save a lowercase hex through the editor and read the stored color back as CSV."""
# Copyright (C) 2026 The Cacti Group. GPL-2.0-or-later.
import csv
import io
import re

from disposable_http import Browser, installation


with installation() as (sql, origin, password, _):
    browser = Browser(origin)
    browser.login('admin', password)
    name = 'Fixture, blue'
    assert not sql("SELECT id FROM colors WHERE hex='21B4D8'")
    form = browser.request('/color.php?action=edit&id=0')
    token = re.search(r'''csrfMagicToken\s*=\s*['"]([^'"]+)''', form)
    assert token and 'save_component_color' in form
    browser.request('/color.php', {'action': 'save', 'id': '0', 'hex': '21b4d8', 'name': name,
                                   'save_component_color': '1', '__csrf_magic': token[1]})
    assert sql("SELECT hex FROM colors WHERE name='Fixture, blue'") == '21B4D8'
    rows = list(csv.reader(io.StringIO(browser.request('/color.php?action=export&filter=21B4D8'))))
    assert rows == [['name', 'hex'], [name, '21B4D8']], rows
