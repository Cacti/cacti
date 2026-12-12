"""Exercise .github/scripts/pr-base.sh against merge, head, push and shallow checkouts.

Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.
"""
import os
from pathlib import Path
import shutil
import subprocess
import tempfile
import unittest

ROOT = Path(__file__).resolve().parents[2]
SCRIPT = ROOT / '.github/scripts/pr-base.sh'
ZERO = '0' * 40


@unittest.skipUnless(shutil.which('bash') and shutil.which('git'), 'bash and git required')
class PrBaseTest(unittest.TestCase):
    def setUp(self):
        temp = tempfile.TemporaryDirectory(prefix='cacti-pr-base-')
        self.addCleanup(temp.cleanup)
        self.tmp = Path(temp.name)
        self.env = {
            'PATH': os.environ['PATH'], 'HOME': str(self.tmp), 'GIT_CONFIG_NOSYSTEM': '1',
            'GIT_AUTHOR_NAME': 'Fixture', 'GIT_AUTHOR_EMAIL': 'fixture@example.invalid',
            'GIT_COMMITTER_NAME': 'Fixture', 'GIT_COMMITTER_EMAIL': 'fixture@example.invalid',
        }
        self.origin = self.tmp / 'origin'
        self.origin.mkdir()
        self.git('init', '--quiet', '--initial-branch=develop', cwd=self.origin)
        self.root = self.commit('root')
        self.stale_base = self.commit('a')
        self.git('checkout', '--quiet', '-b', 'feature', cwd=self.origin)
        self.head = self.commit('c')
        self.git('checkout', '--quiet', 'develop', cwd=self.origin)
        self.moved_base = self.commit('b')
        self.git('merge', '--quiet', '--no-ff', '-m', 'merge', 'feature', cwd=self.origin)
        self.merge = self.rev('HEAD', self.origin)
        self.git('update-ref', 'refs/pull/1/merge', self.merge, cwd=self.origin)

    def git(self, *args, cwd):
        return subprocess.run(['git', *args], cwd=cwd, env=self.env, check=True,
                              capture_output=True, text=True).stdout.strip()

    def rev(self, ref, cwd):
        return self.git('rev-parse', ref, cwd=cwd)

    def commit(self, name):
        (self.origin / name).write_text(name + '\n')
        self.git('add', name, cwd=self.origin)
        self.git('commit', '--quiet', '-m', name, cwd=self.origin)
        return self.rev('HEAD', self.origin)

    def run_script(self, cwd, **env):
        return subprocess.run(['bash', str(SCRIPT)], cwd=cwd, env=dict(self.env, **env),
                              capture_output=True, text=True)

    def checkout(self, ref):
        self.git('checkout', '--quiet', '--detach', ref, cwd=self.origin)
        return self.origin

    def test_merge_checkout_uses_first_parent_not_stale_base(self):
        result = self.run_script(self.checkout(self.merge), GITHUB_EVENT_NAME='pull_request', PR_BASE_SHA=self.stale_base)
        self.assertEqual(result.returncode, 0, result.stderr)
        self.assertEqual(result.stdout.strip(), self.moved_base)

    def test_pull_request_target_uses_recorded_base_even_on_a_merge_tip(self):
        # pull_request_target checks out the base branch tip, which here is a
        # merge commit; its first parent has nothing to do with the PR.
        result = self.run_script(self.checkout(self.merge), GITHUB_EVENT_NAME='pull_request_target', PR_BASE_SHA=self.stale_base)
        self.assertEqual(0, result.returncode, result.stderr)
        self.assertEqual(self.stale_base, result.stdout.strip())
        self.assertNotEqual(self.moved_base, result.stdout.strip())

    def test_pull_request_target_without_base_fails(self):
        result = self.run_script(self.checkout(self.merge), GITHUB_EVENT_NAME='pull_request_target', PR_BASE_SHA='')
        self.assertNotEqual(0, result.returncode)
        self.assertIn('PR_BASE_SHA is not a commit SHA', result.stderr)

    def test_head_checkout_uses_recorded_base(self):
        result = self.run_script(self.checkout(self.head), GITHUB_EVENT_NAME='pull_request', PR_BASE_SHA=self.stale_base)
        self.assertEqual(result.stdout.strip(), self.stale_base)

    def test_head_checkout_without_base_fails(self):
        result = self.run_script(self.checkout(self.head), GITHUB_EVENT_NAME='pull_request', PR_BASE_SHA='')
        self.assertEqual(result.returncode, 1)

    def test_shallow_merge_checkout_fetches_the_first_parent(self):
        shallow = self.tmp / 'shallow'
        self.git('init', '--quiet', str(shallow), cwd=self.tmp)
        self.git('remote', 'add', 'origin', f'file://{self.origin}', cwd=shallow)
        self.git('fetch', '--quiet', '--depth=1', 'origin', 'refs/pull/1/merge', cwd=shallow)
        self.git('checkout', '--quiet', '--detach', 'FETCH_HEAD', cwd=shallow)
        result = self.run_script(shallow, GITHUB_EVENT_NAME='pull_request', PR_BASE_SHA=self.stale_base)
        self.assertEqual(result.returncode, 0, result.stderr)
        self.assertEqual(result.stdout.strip(), self.moved_base)

    def test_push_uses_before(self):
        result = self.run_script(self.checkout(self.merge), GITHUB_EVENT_NAME='push', PUSH_BEFORE=self.stale_base)
        self.assertEqual(result.stdout.strip(), self.stale_base)

    def test_push_with_zero_before_uses_parent(self):
        result = self.run_script(self.checkout(self.moved_base), GITHUB_EVENT_NAME='push', PUSH_BEFORE=ZERO)
        self.assertEqual(result.stdout.strip(), self.stale_base)

    def test_root_commit_with_zero_before_is_itself(self):
        result = self.run_script(self.checkout(self.root), GITHUB_EVENT_NAME='push', PUSH_BEFORE=ZERO)
        self.assertEqual(result.stdout.strip(), self.root)

    def test_merge_group_uses_its_base(self):
        result = self.run_script(self.checkout(self.merge), GITHUB_EVENT_NAME='merge_group',
                                 MERGE_GROUP_BASE_SHA=self.root)
        self.assertEqual(result.stdout.strip(), self.root)

    def test_merge_group_rejects_a_non_sha(self):
        result = self.run_script(self.checkout(self.merge), GITHUB_EVENT_NAME='merge_group',
                                 MERGE_GROUP_BASE_SHA='HEAD~1')
        self.assertEqual(result.returncode, 1)

    def test_unknown_commit_fails(self):
        result = self.run_script(self.checkout(self.merge), GITHUB_EVENT_NAME='push', PUSH_BEFORE='1' * 40)
        self.assertEqual(result.returncode, 1)
        self.assertIn('not available', result.stderr)


if __name__ == '__main__':
    unittest.main()
