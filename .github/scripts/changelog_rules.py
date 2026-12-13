# Copyright (C) 2004-2026 The Cacti Group
# GPL-2.0-or-later
"""Patterns shared by check-changelog.py and fold-changelog.py.

Keeping them in one place stops the checker and the folder from drifting
apart on what a release heading, an entry or a fragment name looks like.
"""

from __future__ import annotations

import re

# A released version ("1.2.31", "1.3.0-beta1") or a series heading ("1.3.x").
RELEASE_HEADING = re.compile(r"^(?:\d+\.\d+\.\d+(?:-[\w.]+)?|\d+\.\d+\.x)$")
# One CHANGELOG entry line, numbered or not.
ENTRY = re.compile(r"^-(issue|feature|security)(?:#[0-9A-Za-z-]+)?:\s+\S.*$")
# Entries that carry an issue number, or a GHSA id for security entries.
NUMBERED_ENTRY = re.compile(r"^-(?:issue|feature)#\d+:|^-security#(?:\d+|GHSA-[0-9A-Za-z-]+):")
# changelog.d fragment file names: "<number or GHSA id>.<kind>".
FRAGMENT = re.compile(r"^(\d+|GHSA-[0-9A-Za-z-]+)\.(issue|feature|security)$")
# Section order within a release, by rank.
RANK_NAMES = {0: "security", 1: "issue", 2: "feature"}
