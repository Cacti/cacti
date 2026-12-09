#!/usr/bin/env bash
# +-------------------------------------------------------------------------+
# | Copyright (C) 2004-2026 The Cacti Group                                 |
# |                                                                         |
# | This program is free software; you can redistribute it and/or           |
# | modify it under the terms of the GNU General Public License             |
# | as published by the Free Software Foundation; either version 2          |
# | of the License, or (at your option) any later version.                  |
# |                                                                         |
# | This program is distributed in the hope that it will be useful,         |
# | but WITHOUT ANY WARRANTY; without even the implied warranty of          |
# | MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the           |
# | GNU General Public License for more details.                            |
# +-------------------------------------------------------------------------+
# | Cacti: The Complete RRDtool-based Graphing Solution                     |
# +-------------------------------------------------------------------------+
# | This code is designed, written, and maintained by the Cacti Group. See  |
# | about.php and/or the AUTHORS file for specific developer information.   |
# +-------------------------------------------------------------------------+
# | http://www.cacti.net/                                                   |
# +-------------------------------------------------------------------------+
set -uo pipefail

# Run Pest test files one at a time and fail if any of them fails.
#
#   pest.sh FILE...    the named files, relative to tests/
#   pest.sh --all      every *Test.php file under tests/
#
# PHP 8.1 resolves Pest 1, which runs only the first path it is given, so
# each file gets a run of its own. A file that reports no test is a failure:
# a run that collected nothing must not read as a pass.

cd "$(dirname "$0")/../.."

if [ "${1:-}" = "--all" ]; then
	mapfile -t files < <(find Unit integration HandOff mutation -name '*Test.php' | LC_ALL=C sort)
else
	files=("$@")
fi

if [ "${#files[@]}" -eq 0 ]; then
	echo "[pest] no test files given" >&2
	exit 2
fi

report="$(mktemp "${TMPDIR:-/tmp}/cacti-gate-pest.XXXXXX")"
trap 'rm -f "$report"' EXIT

failed=()
for file in "${files[@]}"; do
	echo "[pest] $file"
	rm -f "$report"
	if ! vendor/bin/pest --bootstrap bootstrap-unit.php --colors=never --log-junit="$report" "$file"; then
		failed+=("$file")
	elif ! grep -q '<testcase' "$report" 2>/dev/null; then
		echo "[pest] $file ran no test" >&2
		failed+=("$file")
	fi
done

echo "[pest] ${#files[@]} files, ${#failed[@]} failed"
if [ "${#failed[@]}" -gt 0 ]; then
	printf '[pest] failed: %s\n' "${failed[@]}" >&2
	exit 1
fi
