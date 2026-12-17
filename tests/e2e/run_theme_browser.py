"""Run a theme's browser regression against an authenticated disposable Cacti installation."""
# Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.
from pathlib import Path
import os
import subprocess
import sys

from disposable_http import installation


def main(theme):
    directory = Path(__file__).resolve().parent
    script = directory / f'live-{theme}.mjs'
    if not script.is_file() or not (directory.parents[1] / 'include/themes' / theme / 'main.css').is_file():
        raise ValueError('Expected an installed theme with a live browser test')
    with installation() as (sql, origin, password, _):
        sql("UPDATE settings SET value=UNHEX('" + theme.encode().hex() + "') WHERE name='selected_theme'")
        subprocess.run(['node', script], check=True, env=dict(os.environ, CACTI_TEST_URL=origin,
                                                              CACTI_TEST_PASSWORD=password))


if __name__ == '__main__':
    main(sys.argv[1])
