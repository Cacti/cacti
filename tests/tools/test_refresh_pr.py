"""Exercise .github/scripts/refresh-pr.sh against a local origin and a fake gh.

Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.
"""
import os
from pathlib import Path
import shutil
import subprocess
import tempfile
import unittest

ROOT = Path(__file__).resolve().parents[2]
SCRIPT = ROOT / '.github/scripts/refresh-pr.sh'

FAKE_GH = """#!/usr/bin/env bash
printf '%s\\n' "$*" >> "$FAKE_GH_LOG"
case "$1 $2" in
    'auth setup-git') exit 0 ;;
    'pr list') [[ -n ${FAKE_GH_FAIL_LIST:-} ]] && exit 1; printf '%s\\n' "${FAKE_GH_EXISTING:-}" ;;
    'pr edit'|'pr create') exit 0 ;;
    *) exit 3 ;;
esac
"""


@unittest.skipUnless(shutil.which('bash') and shutil.which('git'), 'bash and git required')
class RefreshPrTest(unittest.TestCase):
    def setUp(self):
        temp = tempfile.TemporaryDirectory(prefix='cacti-refresh-pr-')
        self.addCleanup(temp.cleanup)
        self.tmp = Path(temp.name)
        self.home = self.tmp / 'home'
        self.home.mkdir()
        bin_dir = self.tmp / 'bin'
        bin_dir.mkdir()
        gh = bin_dir / 'gh'
        gh.write_text(FAKE_GH)
        gh.chmod(0o755)
        self.log = self.tmp / 'gh.log'
        self.env = {
            'PATH': f'{bin_dir}{os.pathsep}{os.environ["PATH"]}',
            'HOME': str(self.home),
            'GIT_CONFIG_NOSYSTEM': '1',
            'GIT_AUTHOR_NAME': 'Fixture', 'GIT_AUTHOR_EMAIL': 'fixture@example.invalid',
            'GIT_COMMITTER_NAME': 'Fixture', 'GIT_COMMITTER_EMAIL': 'fixture@example.invalid',
            'GH_TOKEN': 'fixture-token',
            'GITHUB_REPOSITORY': 'Cacti/cacti',
            'FAKE_GH_LOG': str(self.log),
        }
        self.origin = self.tmp / 'origin.git'
        self.git('init', '--quiet', '--bare', '--initial-branch=develop', str(self.origin), cwd=self.tmp)
        self.work = self.tmp / 'work'
        self.git('clone', '--quiet', str(self.origin), str(self.work), cwd=self.tmp)
        self.git('checkout', '--quiet', '-b', 'develop')
        (self.work / 'data.txt').write_text('one\n')
        self.git('add', 'data.txt')
        self.git('commit', '--quiet', '-m', 'base')
        self.git('push', '--quiet', 'origin', 'develop')
        self.body = self.tmp / 'body.md'
        self.body.write_text('Automated refresh.\n')

    def git(self, *args, cwd=None):
        return subprocess.run(['git', *args], cwd=cwd or self.work, env=self.env, check=True,
            capture_output=True, text=True).stdout

    def run_script(self, extra_env=None):
        env = dict(self.env, **(extra_env or {}))
        return subprocess.run(['bash', str(SCRIPT), '--branch', 'ci/refresh', '--message', 'ci: refresh data',
            '--title', 'ci: refresh data', '--body-file', str(self.body), '--', 'data.txt'],
            cwd=self.work, env=env, capture_output=True, text=True)

    def gh_calls(self):
        return self.log.read_text().splitlines() if self.log.exists() else []

    def remote_head(self):
        out = self.git('ls-remote', '--heads', 'origin', 'ci/refresh')
        return out.split()[0] if out else None

    def test_no_change_against_base_does_nothing(self):
        result = self.run_script()
        self.assertEqual(result.returncode, 0, result.stderr)
        self.assertIn('no changes', result.stdout)
        self.assertEqual(self.gh_calls(), [])
        self.assertIsNone(self.remote_head())

    def test_new_change_pushes_signed_commit_and_opens_pr(self):
        (self.work / 'data.txt').write_text('two\n')
        result = self.run_script()
        self.assertEqual(result.returncode, 0, result.stderr)
        head = self.remote_head()
        self.assertIsNotNone(head)
        message = self.git('log', '-1', '--format=%B', head)
        self.assertIn('Signed-off-by:', message)
        calls = self.gh_calls()
        self.assertTrue(any(call.startswith('pr create') for call in calls), calls)
        self.assertIn('--repo Cacti/cacti', calls[-1])

    def test_identical_refresh_branch_is_not_pushed_again(self):
        (self.work / 'data.txt').write_text('two\n')
        self.assertEqual(self.run_script().returncode, 0)
        first = self.remote_head()
        self.git('checkout', '--quiet', 'develop')
        (self.work / 'data.txt').write_text('two\n')
        result = self.run_script({'FAKE_GH_EXISTING': '42'})
        self.assertEqual(result.returncode, 0, result.stderr)
        self.assertIn('not pushing', result.stdout)
        self.assertEqual(self.remote_head(), first)
        self.assertTrue(self.gh_calls()[-1].startswith('pr edit 42'))

    def test_changed_refresh_branch_is_replaced_and_pr_updated(self):
        (self.work / 'data.txt').write_text('two\n')
        self.assertEqual(self.run_script().returncode, 0)
        first = self.remote_head()
        self.git('checkout', '--quiet', 'develop')
        (self.work / 'data.txt').write_text('three\n')
        result = self.run_script({'FAKE_GH_EXISTING': '42'})
        self.assertEqual(result.returncode, 0, result.stderr)
        self.assertNotEqual(self.remote_head(), first)
        self.assertTrue(self.gh_calls()[-1].startswith('pr edit 42'))

    def test_api_failure_exits_non_zero(self):
        (self.work / 'data.txt').write_text('two\n')
        result = self.run_script({'FAKE_GH_FAIL_LIST': '1'})
        self.assertNotEqual(result.returncode, 0)

    def test_missing_token_is_rejected(self):
        (self.work / 'data.txt').write_text('two\n')
        result = self.run_script({'GH_TOKEN': ''})
        self.assertEqual(result.returncode, 2)
        self.assertIn('GH_TOKEN', result.stderr)

    def test_missing_arguments_print_usage(self):
        result = subprocess.run(['bash', str(SCRIPT), '--branch', 'x'], cwd=self.work, env=self.env,
            capture_output=True, text=True)
        self.assertEqual(result.returncode, 2)
        self.assertIn('Usage', result.stderr)


if __name__ == '__main__':
    unittest.main()
