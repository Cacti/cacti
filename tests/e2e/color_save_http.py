"""Save two colors through the authenticated editor and check duplicate edits in MariaDB."""
# Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.
import re

from disposable_http import Browser, installation


with installation() as (sql, origin, password, _):
    browser = Browser(origin)
    browser.login('admin', password)

    def save(color_id, name, hex_value):
        page = browser.request(f'/color.php?action=edit&id={color_id}')
        token = re.search(r'''csrfMagicToken\s*=\s*['"]([^'"]+)''', page)
        assert token and 'save_component_color' in page, 'Expected the color editor'
        return browser.request('/color.php', {'action': 'save', 'id': color_id, 'name': name,
                               'hex': hex_value, 'save_component_color': '1', '__csrf_magic': token[1]})

    def rows():
        return sql("SELECT id, name, hex FROM colors WHERE hex IN ('21B4D8', '21B4D9') ORDER BY hex")

    assert not rows(), 'Fixture colors must be unused'
    save(0, 'First fixture color', '21B4D8')
    save(0, 'Second fixture color', '21B4D9')
    before = rows()
    first, second = [row.split('\t') for row in before.splitlines()]
    assert first[1:] == ['First fixture color', '21B4D8']
    assert second[1:] == ['Second fixture color', '21B4D9']
    save(second[0], 'Conflicting edit', first[2])
    assert rows() == before, 'An edit using an occupied hex changed a stored color'
    assert 'Second fixture color' in browser.request(f'/color.php?action=edit&id={second[0]}')
