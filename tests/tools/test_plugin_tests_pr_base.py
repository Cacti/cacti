"""Check the pull request base step inlined in the reusable plugin test workflow.

The workflow runs in plugin repositories, which cannot call
.github/scripts/pr-base.sh, so it carries a copy of the pull_request logic.
These tests run that copy against merge and head checkouts and, when the
script exists, require both to choose the same commit.

Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.
"""
import os
from pathlib import Path
import shutil
import subprocess
import tempfile
import unittest

import yaml

ROOT = Path(__file__).resolve().parents[2]
WORKFLOW = ROOT / '.github/workflows/reusable-plugin-tests.yml'
REFERENCE = ROOT / '.github/scripts/pr-base.sh'
STEP_NAME = 'Resolve the pull request base'


def workflow_steps():
    return yaml.safe_load(WORKFLOW.read_text(encoding='utf-8'))['jobs']['plugin-tests']['steps']


def base_step():
    matches = [step for step in workflow_steps() if step.get('name') == STEP_NAME]
    assert len(matches) == 1, f'expected one {STEP_NAME!r} step'
    return matches[0]


class WorkflowShapeTest(unittest.TestCase):
    def test_step_points_at_the_reference_script(self):
        self.assertIn('.github/scripts/pr-base.sh', WORKFLOW.read_text(encoding='utf-8'))

    def test_step_runs_in_the_plugin_checkout(self):
        self.assertEqual(base_step()['working-directory'], 'cacti/plugins/${{ inputs.plugin_dir }}')

    def test_only_the_resolver_reads_the_recorded_base_sha(self):
        readers = [step['name'] for step in workflow_steps()
                   if 'github.event.pull_request.base.sha' in str(step.get('env', {}))]
        self.assertEqual(readers, [STEP_NAME])

    def test_resolver_runs_after_the_plugin_checkout_and_before_its_consumers(self):
        names = [step.get('name', '') for step in workflow_steps()]
        resolver = names.index(STEP_NAME)
        self.assertLess(names.index('Checkout the plugin'), resolver)
        for consumer in ('Run the plugin checks', 'Enforce coverage of changed lines'):
            self.assertLess(resolver, names.index(consumer))

    def test_consumers_use_the_resolved_base(self):
        text = WORKFLOW.read_text(encoding='utf-8')
        self.assertNotIn('BASE_REF: ${{', text)
        self.assertIn('"$BASE_REF"', text)


@unittest.skipUnless(shutil.which('bash') and shutil.which('git'), 'bash and git required')
class InlineBaseTest(unittest.TestCase):
    def setUp(self):
        temp = tempfile.TemporaryDirectory(prefix='cacti-plugin-base-')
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
        self.commit('root')
        self.stale_base = self.commit('a')
        self.git('checkout', '--quiet', '-b', 'feature', cwd=self.origin)
        self.head = self.commit('c')
        self.git('checkout', '--quiet', 'develop', cwd=self.origin)
        self.moved_base = self.commit('b')
        self.git('merge', '--quiet', '--no-ff', '-m', 'merge', 'feature', cwd=self.origin)
        self.merge = self.rev('HEAD')
        self.git('update-ref', 'refs/pull/1/merge', self.merge, cwd=self.origin)
        script = tempfile.NamedTemporaryFile('w', suffix='.sh', dir=self.tmp, delete=False)
        script.write(base_step()['run'])
        script.close()
        self.script = script.name

    def git(self, *args, cwd):
        return subprocess.run(['git', *args], cwd=cwd, env=self.env, check=True,
                              capture_output=True, text=True).stdout.strip()

    def rev(self, ref):
        return self.git('rev-parse', ref, cwd=self.origin)

    def commit(self, name):
        (self.origin / name).write_text(name + '\n')
        self.git('add', name, cwd=self.origin)
        self.git('commit', '--quiet', '-m', name, cwd=self.origin)
        return self.rev('HEAD')

    def checkout(self, ref):
        self.git('checkout', '--quiet', '--detach', ref, cwd=self.origin)
        return self.origin

    def shallow_merge_checkout(self):
        shallow = self.tmp / 'shallow'
        self.git('init', '--quiet', str(shallow), cwd=self.tmp)
        self.git('remote', 'add', 'origin', f'file://{self.origin}', cwd=shallow)
        self.git('fetch', '--quiet', '--depth=1', 'origin', 'refs/pull/1/merge', cwd=shallow)
        self.git('checkout', '--quiet', '--detach', 'FETCH_HEAD', cwd=shallow)
        return shallow

    def inline_base(self, cwd, base_sha, event='pull_request'):
        github_env = self.tmp / 'github_env'
        github_env.write_text('')
        result = subprocess.run(['bash', self.script], cwd=cwd, capture_output=True, text=True,
                                env=dict(self.env, PR_BASE_SHA=base_sha, GITHUB_ENV=str(github_env),
                                         EVENT_NAME=event))
        values = dict(line.split('=', 1) for line in github_env.read_text().splitlines())
        return result, values.get('BASE_REF')

    def reference_base(self, cwd, base_sha):
        result = subprocess.run(['bash', str(REFERENCE)], cwd=cwd, capture_output=True, text=True,
                                env=dict(self.env, GITHUB_EVENT_NAME='pull_request', PR_BASE_SHA=base_sha))
        return result.stdout.strip()

    def test_merge_checkout_uses_first_parent_not_stale_base(self):
        result, base = self.inline_base(self.checkout(self.merge), self.stale_base)
        self.assertEqual(result.returncode, 0, result.stderr)
        self.assertEqual(base, self.moved_base)

    def test_head_checkout_uses_recorded_base(self):
        # Pass a recorded base unlike the head's own parent, so taking HEAD^1
        # unconditionally would be caught.
        result, base = self.inline_base(self.checkout(self.head), self.moved_base)
        self.assertEqual(result.returncode, 0, result.stderr)
        self.assertEqual(base, self.moved_base)

    def test_pull_request_target_ignores_a_merge_commit_checkout(self):
        result, base = self.inline_base(self.checkout(self.merge), self.stale_base, 'pull_request_target')
        self.assertEqual(result.returncode, 0, result.stderr)
        self.assertEqual(base, self.stale_base)

    def test_shallow_merge_checkout_resolves_the_first_parent(self):
        result, base = self.inline_base(self.shallow_merge_checkout(), self.stale_base)
        self.assertEqual(result.returncode, 0, result.stderr)
        self.assertEqual(base, self.moved_base)

    def test_event_without_a_recorded_base_leaves_it_empty(self):
        result, base = self.inline_base(self.checkout(self.merge), '')
        self.assertEqual(result.returncode, 0, result.stderr)
        self.assertEqual(base, '')

    def test_unavailable_base_fails(self):
        result, _ = self.inline_base(self.checkout(self.head), 'f' * 40)
        self.assertNotEqual(result.returncode, 0)
        self.assertIn('Could not fetch', result.stderr)

    @unittest.skipUnless(REFERENCE.exists(), 'pr-base.sh is not on this base yet')
    def test_inline_copy_matches_the_reference_script(self):
        for name, cwd, base_sha in (
            ('merge', self.checkout(self.merge), self.stale_base),
            ('head', self.checkout(self.head), self.stale_base),
            ('shallow merge', self.shallow_merge_checkout(), self.stale_base),
        ):
            with self.subTest(name):
                _, inline = self.inline_base(cwd, base_sha)
                self.assertEqual(inline, self.reference_base(cwd, base_sha))


if __name__ == '__main__':
    unittest.main()
