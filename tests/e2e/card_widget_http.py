"""Render dashboard widgets from a consumer page in an authenticated Cacti installation."""
# Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.
from html.parser import HTMLParser
from pathlib import Path

from disposable_http import Browser, installation


class Gauges(HTMLParser):
    def __init__(self):
        super().__init__()
        self.arcs = {}
        self.label = None

    def handle_starttag(self, tag, attrs):
        node = dict(attrs)
        if tag == 'svg' and 'ccGaugeSvg' in node.get('class', '').split():
            self.label = node['aria-label']
            self.arcs[self.label] = []
        if self.label and tag == 'path' and 'ccGaugeValue' in node.get('class', '').split():
            self.arcs[self.label].append(node['stroke-dasharray'])

    def handle_endtag(self, tag):
        if tag == 'svg':
            self.label = None


with installation() as (sql, origin, password, cli):
    root = Path(cli('-r', 'print getcwd();'))
    plugin = root / 'plugins/widgetfixture'
    plugin.mkdir()
    page_path = plugin / 'widgetfixture.php'
    sql("INSERT INTO plugin_realms (plugin,file,display) VALUES ('widgetfixture','widgetfixture.php','View fixture dashboard'); "
        "INSERT INTO user_auth_realm (realm_id,user_id) VALUES (LAST_INSERT_ID()+100,1)")
    page_path.write_text("""<?php
chdir(dirname(__DIR__, 2));
require 'include/auth.php';
top_header();
print card_gauge(0, 'Idle');
print card_gauge(37.5, 'Traffic');
bottom_footer();
""")
    browser = Browser(origin)
    browser.login('admin', password)
    page = browser.request('/plugins/widgetfixture/widgetfixture.php')
    assert '/include/js/cards.js' in page and '/include/css/card-widgets.css' in page
    rendered = Gauges()
    rendered.feed(page)
    assert rendered.arcs == {'Idle': [], 'Traffic': ['37.50 100']}, rendered.arcs
