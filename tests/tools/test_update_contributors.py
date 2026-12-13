"""Keep contributor badge refreshes from leaking or dropping badges.

Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.
"""
import importlib.util
import json
from pathlib import Path
import unittest
from unittest import mock

SCRIPT = Path(__file__).resolve().parents[2] / '.github/scripts/update-contributors.py'
SPEC = importlib.util.spec_from_file_location('update_contributors', SCRIPT)
TOOL = importlib.util.module_from_spec(SPEC)
SPEC.loader.exec_module(TOOL)


def bucket(*paths):
    return {'emails': set(), 'paths': set(paths), 'messages': ['change']}


class AliasMergeTest(unittest.TestCase):
    def test_alias_merge_does_not_leak_into_shared_author_buckets(self):
        alice = bucket('lib/functions.php')
        by_author = {'alice': alice, 'alice@example.com': alice,
                     'alice smith': bucket('tests/Unit/FooTest.php')}
        config = {'contributors': [
            {'login': 'alice', 'name': 'alice', 'contributions': ['code']},
            {'login': 'bob', 'name': 'bob', 'contributions': ['code']},
        ]}
        aliases = {'alice': ['Alice Smith'], 'bob': ['alice@example.com']}
        with mock.patch.object(TOOL, 'git_log_by_author', return_value=by_author), \
                mock.patch.object(TOOL, 'FOUNDER_ALIASES', aliases):
            self.assertTrue(TOOL.refresh_path_badges(config))
        self.assertEqual(config['contributors'][0]['contributions'], ['code', 'test'])
        self.assertEqual(config['contributors'][1]['contributions'], ['code'])
        self.assertEqual(alice['paths'], {'lib/functions.php'})


class EmailAliasTest(unittest.TestCase):
    LOG = (
        '@@Dmitry|other@example.com|first\n'
        'docs/other.md\n'
        '\n'
        '@@Dmitry|dmitry@example.com|second\n'
        'tests/Unit/OwnTest.php\n'
    )

    def test_email_buckets_hold_only_that_address(self):
        with mock.patch.object(TOOL, 'run', return_value=self.LOG):
            by_author = TOOL.git_log_by_author()
        self.assertEqual(by_author['dmitry@example.com']['paths'], {'tests/Unit/OwnTest.php'})
        self.assertEqual(by_author['other@example.com']['paths'], {'docs/other.md'})
        self.assertEqual(by_author['dmitry']['paths'], {'docs/other.md', 'tests/Unit/OwnTest.php'})

    def test_email_alias_skips_the_shared_first_name(self):
        with mock.patch.object(TOOL, 'run', return_value=self.LOG):
            by_author = TOOL.git_log_by_author()
        contributor = {'login': 'dmitry-login', 'name': 'Dmitry'}
        with mock.patch.object(TOOL, 'FOUNDER_ALIASES', {'dmitry-login': ['dmitry@example.com']}):
            activity = TOOL.contributor_activity(contributor, by_author)
        self.assertEqual(activity['paths'], {'tests/Unit/OwnTest.php'})

    def test_bare_first_name_aliases_are_gone(self):
        for login, aliases in TOOL.FOUNDER_ALIASES.items():
            for alias in aliases:
                with self.subTest(login=login, alias=alias):
                    self.assertNotIn(alias, {'Javier', 'Dmitry', 'Сергей'})

    def test_repository_comes_from_the_environment(self):
        with mock.patch.dict('os.environ', {'GITHUB_REPOSITORY': 'Example/fork'}):
            spec = importlib.util.spec_from_file_location('update_contributors_env', SCRIPT)
            module = importlib.util.module_from_spec(spec)
            spec.loader.exec_module(module)
        self.assertEqual(module.REPO, 'Example/fork')
        with mock.patch.dict('os.environ', {}, clear=True):
            spec = importlib.util.spec_from_file_location('update_contributors_default', SCRIPT)
            module = importlib.util.module_from_spec(spec)
            spec.loader.exec_module(module)
        self.assertEqual(module.REPO, 'Cacti/cacti')


class BadgeOrderTest(unittest.TestCase):
    def test_badge_types_outside_badge_order_are_kept(self):
        self.assertEqual(TOOL.ordered_badges(['video', 'code'], {'video', 'code', 'review'}),
                         ['code', 'review', 'video'])

    def test_review_refresh_keeps_curated_badges(self):
        config = {'contributors': [{'login': 'carol', 'contributions': ['code', 'video']}]}
        page = {'data': {'repository': {'pullRequests': {
            'pageInfo': {'hasNextPage': False, 'endCursor': None},
            'nodes': [{'reviews': {'nodes': [{'author': {'login': 'Carol'}}]}}],
        }}}}
        with mock.patch.object(TOOL, 'run', return_value=json.dumps(page)):
            self.assertTrue(TOOL.refresh_review_badges(config))
        self.assertEqual(config['contributors'][0]['contributions'], ['code', 'review', 'video'])


if __name__ == '__main__':
    unittest.main()
