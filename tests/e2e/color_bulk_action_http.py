"""Confirm a real bulk color deletion and check the unselected row survives."""
# Copyright (C) 2026 The Cacti Group. GPL-2.0-or-later.
from html.parser import HTMLParser

from disposable_http import Browser, installation


class Confirmation(HTMLParser):
    def __init__(self):
        super().__init__()
        self.fields = {}

    def handle_starttag(self, tag, attributes):
        field = dict(attributes)
        if tag == 'input' and field.get('type') == 'hidden' and 'name' in field:
            self.fields[field['name']] = field.get('value', '')


with installation() as (sql, origin, password, _):
    browser = Browser(origin)
    browser.login('admin', password)
    sql("INSERT INTO colors (name,hex) VALUES ('Selected fixture','21B4D8'),('Keep fixture','21B4D9')")
    selected = int(sql("SELECT id FROM colors WHERE hex='21B4D8'"))
    page = Confirmation()
    page.feed(browser.request('/color.php?filter=21B4D8'))
    confirmation = Confirmation()
    confirmation.feed(browser.request('/color.php', {
        'action': 'actions', 'drp_action': '1', f'chk_{selected}': 'on',
        '__csrf_magic': page.fields['__csrf_magic']}))
    assert confirmation.fields['selected_items'] and confirmation.fields['drp_action'] == '1'
    assert sql("SELECT COUNT(*) FROM colors WHERE hex IN ('21B4D8','21B4D9')") == '2'
    browser.request('/color.php', confirmation.fields)
    assert sql("SELECT name FROM colors WHERE hex IN ('21B4D8','21B4D9')") == 'Keep fixture'
