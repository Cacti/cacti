"""Run the branch updater's script against a fake gh.

Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.
"""
import json
import os
from pathlib import Path
import stat
import subprocess
import tempfile
import unittest

import yaml

ROOT = Path(__file__).resolve().parents[2]
WORKFLOW = ROOT / '.github/workflows/pr-branch-update.yml'
CONTRIBUTORS = ROOT / '.github/workflows/update-contributors.yml'

FAKE_GH = r'''#!/usr/bin/env bash
set -euo pipefail
case "$*" in
	*'/pulls?state=open'*) jq -c '[.[].number]' "$FAKE_PULLS" ;;
	*'update_method=rebase'*) printf '%s\n' "$*" | grep -oE 'pulls/[0-9]+' >> "$FAKE_UPDATES" ;;
	*'/compare/'*) echo 3 ;;
	'pr view '*) printf 'false\t0\n' ;;
	*'/pulls/'*)
		number=$(printf '%s\n' "$*" | grep -oE 'pulls/[0-9]+' | cut -d/ -f2)
		jq -r --argjson n "$number" '.[] | select(.number == $n) | ["develop", .head] | @tsv' "$FAKE_PULLS"
		;;
	*) echo "unexpected gh call: $*" >&2; exit 1 ;;
esac
'''


class BranchUpdateTest(unittest.TestCase):
    def update(self, pulls):
        steps = yaml.safe_load(WORKFLOW.read_text(encoding='utf-8'))['jobs']['update-branches']['steps']
        with tempfile.TemporaryDirectory(prefix='cacti-pr-update-') as scratch:
            root = Path(scratch)
            for name, source in [('gh', FAKE_GH), ('sleep', '#!/bin/sh\n')]:
                tool = root / name
                tool.write_text(source, encoding='utf-8')
                tool.chmod(tool.stat().st_mode | stat.S_IXUSR)
            (root / 'pulls.json').write_text(json.dumps(pulls), encoding='utf-8')
            (root / 'updates').touch()
            result = subprocess.run(
                ['bash', '-c', steps[0]['run']], capture_output=True, text=True, check=False,
                env={**os.environ, 'PATH': f'{root}{os.pathsep}{os.environ["PATH"]}',
                     **steps[0]['env'], 'GITHUB_REPOSITORY': 'Cacti/cacti', 'GITHUB_REPOSITORY_OWNER': 'Cacti',
                     'FAKE_PULLS': str(root / 'pulls.json'), 'FAKE_UPDATES': str(root / 'updates')})
            self.assertEqual(result.returncode, 0, result.stdout + result.stderr)
            return (root / 'updates').read_text(encoding='utf-8').split(), result.stdout

    def test_the_contributors_branch_is_left_to_its_own_workflow(self):
        branch = yaml.safe_load(CONTRIBUTORS.read_text(encoding='utf-8'))['env']['UPDATE_BRANCH']
        updates, output = self.update([
            {'number': 1, 'head': f'Cacti:{branch}'},
            {'number': 2, 'head': 'Cacti:fix/something'},
            {'number': 3, 'head': f'someone:{branch}'},
        ])
        self.assertEqual(updates, ['pulls/2', 'pulls/3'])
        self.assertIn('updated=2 skipped=1 failed=0 errored=0', output)


if __name__ == '__main__':
    unittest.main()
