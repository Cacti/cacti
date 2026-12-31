"""Keep contributor badge refreshes from leaking or dropping badges.

Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.
"""
import contextlib
import importlib.util
import io
import json
import os
from datetime import date
from pathlib import Path
import subprocess
import tempfile
import unittest
from unittest import mock

SCRIPT = Path(__file__).resolve().parents[2] / '.github/scripts/update-contributors.py'
SPEC = importlib.util.spec_from_file_location('update_contributors', SCRIPT)
TOOL = importlib.util.module_from_spec(SPEC)
SPEC.loader.exec_module(TOOL)


def commit(sha, *paths, subject='change', month='2026-01'):
    return {'sha': sha, 'month': month, 'paths': set(paths), 'messages': [subject]}


def record(sha, name, email, subject, *paths):
    """One commit as git log prints it for the script."""
    return ''.join('\0' + field for field in [sha, '2026-01', name, email, subject + '\n' + ''.join(p + '\n' for p in paths) + '\n'])


def activity_for(log, logins):
    """Load author activity from a git log, with GitHub's email to login answers faked."""
    with mock.patch.object(TOOL, 'run', return_value=log), \
            mock.patch.object(TOOL, 'resolve_logins', return_value=logins):
        return TOOL.load_author_activity()


class LoginMatchTest(unittest.TestCase):
    def test_real_name_commits_match_through_the_github_login(self):
        authors = activity_for(
            record('a1', 'Tomas Votruba', 'Tomas@example.com', 'Add types', 'tests/Unit/FooTest.php'),
            {'tomas@example.com': 'TomasVotruba'})
        config = {'contributors': [{'login': 'TomasVotruba', 'name': 'TomasVotruba', 'contributions': ['code']}]}
        with mock.patch.object(TOOL, 'load_author_activity', return_value=authors):
            self.assertTrue(TOOL.refresh_path_badges(config))
        self.assertEqual(config['contributors'][0]['contributions'], ['code', 'test'])

    def test_a_resolved_commit_is_not_credited_by_name(self):
        authors = activity_for(
            record('a1', 'Dmitry', 'other@example.com', 'first', 'tests/Unit/FooTest.php'),
            {'other@example.com': 'other-login'})
        self.assertEqual(TOOL.contributor_commits({'login': 'dmitry-login', 'name': 'Dmitry'}, authors), [])

    def test_unresolved_commits_fall_back_to_name_and_alias_once_each(self):
        authors = activity_for(
            record('a1', 'Ian Berry', 'ian@example.com', 'first', 'lib/a.php')
            + record('a2', 'rax', 'rax@example.com', 'second', 'lib/b.php'), {})
        with mock.patch.object(TOOL, 'FOUNDER_ALIASES', {'Rax': ['Ian Berry', 'ian@example.com', 'rax']}):
            commits = TOOL.contributor_commits({'login': 'Rax', 'name': 'Rax'}, authors)
        self.assertEqual(sorted(c['sha'] for c in commits), ['a1', 'a2'])

    def test_email_alias_skips_the_shared_first_name(self):
        authors = activity_for(
            record('a1', 'Dmitry', 'other@example.com', 'first', 'docs/other.md')
            + record('a2', 'Dmitry', 'dmitry@example.com', 'second', 'tests/Unit/OwnTest.php'), {})
        with mock.patch.object(TOOL, 'FOUNDER_ALIASES', {'dmitry-login': ['dmitry@example.com']}):
            commits = TOOL.contributor_commits({'login': 'dmitry-login', 'name': 'Dmitry'}, authors)
        self.assertEqual([c['sha'] for c in commits], ['a2'])

    def test_control_characters_in_a_subject_do_not_break_the_log(self):
        log = record('a1', 'Al', 'al@example.com', 'odd \x1e \x1f \u2028 subject', 'lib/a.php')
        with mock.patch.object(TOOL, 'run', return_value=log):
            commits = TOOL.git_commits()
        self.assertEqual([c['paths'] for c in commits], [{'lib/a.php'}])

    def test_real_git_history_drops_merges_and_reads_subjects_and_paths(self):
        with tempfile.TemporaryDirectory() as scratch:
            env = {**os.environ, 'GIT_CONFIG_GLOBAL': os.devnull, 'GIT_CONFIG_SYSTEM': os.devnull,
                   'GIT_AUTHOR_NAME': 'Al Example', 'GIT_AUTHOR_EMAIL': 'Al@example.com',
                   'GIT_AUTHOR_DATE': '2026-03-15T12:00:00Z',
                   'GIT_COMMITTER_NAME': 'Al Example', 'GIT_COMMITTER_EMAIL': 'al@example.com'}

            def git(*args):
                subprocess.run(['git', *args], cwd=scratch, env=env, check=True, capture_output=True)

            def save(path, message):
                target = Path(scratch) / path
                target.parent.mkdir(parents=True, exist_ok=True)
                target.write_text('x', encoding='utf-8')
                git('add', '--', path)
                git('commit', '-m', message)

            git('init', '-b', 'develop')
            save('lib/a.php', 'first\n\nbody text')
            git('checkout', '-b', 'topic')
            save('locales/po/espa\u00f1ol.po', 'second')
            git('checkout', 'develop')
            git('merge', '--no-ff', '-m', 'Fix XSS by merging', 'topic')

            previous = Path.cwd()
            os.chdir(scratch)
            try:
                with mock.patch.dict('os.environ', env):
                    commits = TOOL.git_commits()
            finally:
                os.chdir(previous)
        self.assertEqual(
            sorted((c['messages'], sorted(c['paths']), c['name'], c['email'], c['month']) for c in commits),
            [(['first'], ['lib/a.php'], 'al example', 'al@example.com', '2026-03'),
             (['second'], ['locales/po/espa\u00f1ol.po'], 'al example', 'al@example.com', '2026-03')])

    def test_lookup_leaves_out_commits_github_does_not_have(self):
        answer = json.dumps({'data': {'repository': {'c0': None, 'c1': {'author': None}}}})
        commits = [{'sha': 'a1', 'email': 'a@example.com'}, {'sha': 'b2', 'email': 'b@example.com'}]
        with mock.patch.object(TOOL, 'run', return_value=answer):
            self.assertEqual(TOOL.resolve_logins(commits), {})

    def test_lookup_asks_once_per_email_in_batches(self):
        commits = [{'sha': f'{i:040x}', 'email': f'u{i}@example.com'} for i in range(TOOL.LOGIN_BATCH + 1)]
        commits.append({'sha': 'f' * 40, 'email': 'u0@example.com'})

        def answer(cmd):
            query = cmd[-1]
            self.assertNotIn('f' * 40, query)
            users = {}
            for alias, sha in TOOL.re.findall(r'(c\d+): object\(oid: "([0-9a-f]+)"\)', query):
                number = int(sha, 16)
                user = None if number == 1 else {'login': f'login{number}'}
                users[alias] = {'author': {'user': user}}
            return json.dumps({'data': {'repository': users}})

        with mock.patch.object(TOOL, 'run', side_effect=answer) as run:
            logins = TOOL.resolve_logins(commits)
        self.assertEqual(run.call_count, 2)
        self.assertEqual(logins['u0@example.com'], 'login0')
        self.assertEqual(logins[f'u{TOOL.LOGIN_BATCH}@example.com'], f'login{TOOL.LOGIN_BATCH}')
        self.assertNotIn('u1@example.com', logins)


class SecondAccountTest(unittest.TestCase):
    def setUp(self):
        patcher = mock.patch.object(TOOL, 'SECOND_ACCOUNTS', {'al-work': 'Al'})
        patcher.start()
        self.addCleanup(patcher.stop)

    def test_a_second_account_is_not_listed_again(self):
        config = {'contributors': [{'login': 'Al', 'name': 'Al', 'contributions': ['code']}]}
        with mock.patch.object(TOOL, 'fetch_current_contributors', return_value=[{'login': 'Al-Work'}]):
            self.assertFalse(TOOL.merge_new_contributors(config))
        self.assertEqual(len(config['contributors']), 1)

    def test_its_commits_and_reviews_go_to_the_listed_account(self):
        authors = activity_for(
            record('a1', 'Al', 'al@work.example', 'first', 'tests/a.php'), {'al@work.example': 'Al-Work'})
        self.assertEqual([c['sha'] for c in TOOL.contributor_commits({'login': 'Al', 'name': 'Al'}, authors)], ['a1'])
        config = {'contributors': [{'login': 'Al', 'contributions': ['code']}]}
        with mock.patch.object(TOOL, 'fetch_reviewers', return_value={'al-work': [7]}):
            self.assertTrue(TOOL.refresh_review_badges(config))
        self.assertEqual(config['contributors'][0]['contributions'], ['code', 'review'])


class OrderTest(unittest.TestCase):
    def test_each_month_counts_and_extra_commits_in_it_count_less(self):
        steady = [commit(f'a{i}', month=f'2026-0{i}') for i in range(1, 4)]
        burst = [commit(f'b{i}') for i in range(3)]
        self.assertEqual(TOOL.activity_score(steady), 3)
        self.assertEqual(TOOL.activity_score(burst), 2)
        self.assertEqual(TOOL.activity_score([]), 0)

    def test_about_groups_come_first_then_score_then_the_old_order(self):
        people = [('tie-a', 'A'), ('mention', 'Cy'), ('tie-b', 'B'), ('busy', 'C'),
                  ('dev-low', 'Bo'), ('emeritus', 'Al'), ('dev-high', 'Di')]
        config = {'contributors': [{'login': login, 'name': name} for login, name in people]}
        with mock.patch.object(TOOL, 'about_groups', return_value=[{'Al'}, {'Bo', 'Di'}, {'Cy'}]):
            TOOL.order_contributors(config, {'busy': 99.0, 'dev-low': 1.0, 'dev-high': 2.0, 'tie-a': 1.0, 'tie-b': 1.0})
        self.assertEqual([c['login'] for c in config['contributors']],
                         ['emeritus', 'dev-high', 'dev-low', 'mention', 'busy', 'tie-a', 'tie-b'])

    def test_a_missing_about_group_stops_the_job(self):
        with tempfile.TemporaryDirectory() as scratch:
            about = Path(scratch) / 'about.php'
            about.write_text("__('Active Developers') <ul><li>Al <i>(al)</i></li></ul>", encoding='utf-8')
            with mock.patch.object(TOOL, 'ABOUT', about), self.assertRaisesRegex(RuntimeError, 'Emeritus Members'):
                TOOL.about_groups()


    def test_about_names_do_not_depend_on_the_nickname_markup(self):
        page = ''.join(f"__('{heading}') <ul>{{}}</ul>" for heading in TOOL.ABOUT_GROUPS)
        with tempfile.TemporaryDirectory() as scratch, \
                mock.patch.object(TOOL, 'ABOUT', Path(scratch) / 'about.php'):
            TOOL.ABOUT.write_text(page.format('<li>Al <em>(al)</em></li>', "<li class='x'>Bo</li>",
                                              '<li>Cy (Fedora) <i>(cy)</i></li>'), encoding='utf-8')
            self.assertEqual(TOOL.about_groups(), [{'Al'}, {'Bo'}, {'Cy'}])
            TOOL.ABOUT.write_text(page.format('<li>Al</li>', '', '<li>Cy</li>'), encoding='utf-8')
            with self.assertRaisesRegex(RuntimeError, 'Active Developers'):
                TOOL.about_groups()


class ContributorListTest(unittest.TestCase):
    def test_everyone_credited_in_about_is_listed_by_that_name(self):
        root = Path(__file__).resolve().parents[2]
        people = json.loads((root / '.all-contributorsrc').read_text(encoding='utf-8'))['contributors']
        with mock.patch.object(TOOL, 'ABOUT', root / 'about.php'):
            groups = TOOL.about_groups()
        self.assertTrue(all(groups), groups)
        self.assertEqual(set().union(*groups) - {person['name'] for person in people}, set())

    def test_nobody_is_listed_twice(self):
        root = Path(__file__).resolve().parents[2]
        people = json.loads((root / '.all-contributorsrc').read_text(encoding='utf-8'))['contributors']
        logins = [person['login'].lower() for person in people]
        self.assertEqual(len(logins), len(set(logins)))
        for second, listed in TOOL.SECOND_ACCOUNTS.items():
            self.assertNotIn(second.lower(), logins)
            self.assertIn(listed.lower(), logins)


class BadgeRuleTest(unittest.TestCase):
    def badges(self, path='lib/functions.php', subject='change'):
        return TOOL.badges_for({'paths': {path}, 'messages': [subject]})

    def test_only_language_catalogs_earn_the_translation_badge(self):
        self.assertIn('translation', self.badges('locales/po/fr-FR.po'))
        self.assertIn('translation', self.badges('locales/LC_MESSAGES/fr-FR.mo'))
        self.assertNotIn('translation', self.badges('locales/po/cacti.pot'))
        self.assertNotIn('translation', self.badges('locales/update-pot.sh'))

    def test_changelogs_and_schema_dumps_do_not_earn_the_doc_badge(self):
        for path in ['docs/CHANGELOG', 'CHANGELOG.md', 'docs/CHANGELOG.md', 'docs/audit_schema.sql']:
            with self.subTest(path=path):
                self.assertNotIn('doc', self.badges(path))

    def test_security_badge_needs_a_security_fix(self):
        for subject in ['security: escape the title', 'fix(security): check the realm', 'Fix XSS in graph titles',
                        'Fixing minor security issue', 'Merge pull request from GHSA-77rf-774j-6h3p',
                        'Fix SQL Injection in reports', 'Resolve CVE-2024-1234']:
            with self.subTest(subject=subject):
                self.assertIn('security', self.badges(subject=subject))
        for subject in ['More snmpv3 security level work', 'ci: refresh security/SQL-interpolation baselines',
                        'ci(deps): bump trufflesecurity/trufflehog', 'Create SECURITY.md',
                        'ci(security): upload SARIF results', 'docs(security): explain reporting']:
            with self.subTest(subject=subject):
                self.assertNotIn('security', self.badges(subject=subject))

    def test_branch_merges_are_not_credited(self):
        log = ''.join(record(f'a{i}', 'Al', 'al@example.com', subject, 'docs/guide.md') for i, subject in enumerate([
            "Merge branch '1.2.x' of https://github.com/Cacti/cacti into 1.2.x",
            'Merge release version 1.1.38 to develop branch',
            'Merge #5024 into develop',
            'Merge PIA into 0.8.7 branch',
            'Merge duplicated switch cases (#9446)',
            'Merge pull request from GHSA-77rf-774j-6h3p']))
        authors = activity_for(log, {'al@example.com': 'al'})
        commits = TOOL.contributor_commits({'login': 'al', 'name': 'al'}, authors)
        self.assertEqual([c['sha'] for c in commits], ['a4', 'a5'])


class SummaryTest(unittest.TestCase):
    def run_main(self, config, authors, reviews=None):
        with tempfile.TemporaryDirectory() as scratch:
            summary = Path(scratch) / 'body.md'
            with mock.patch.object(TOOL, 'CONTRIBUTORSRC', Path(scratch) / 'rc.json'), \
                    mock.patch.object(TOOL, 'load_contributors', return_value=config), \
                    mock.patch.object(TOOL, 'fetch_current_contributors', return_value=[{'login': 'newbie'}]), \
                    mock.patch.object(TOOL, 'load_author_activity', return_value=authors), \
                    mock.patch.object(TOOL, 'fetch_reviewers', return_value=reviews or {}), \
                    mock.patch.object(TOOL, 'ABOUT', SCRIPT.parents[2] / 'about.php'), \
                    mock.patch.object(TOOL, 'update_readme', return_value=False), \
                    mock.patch.object(TOOL, 'update_history'), \
                    mock.patch.object(TOOL, 'update_growth'), \
                    mock.patch.dict('os.environ', {'CONTRIBUTOR_SUMMARY': str(summary)}), \
                    contextlib.redirect_stdout(io.StringIO()):
                TOOL.main()
            return summary.read_text(encoding='utf-8')

    def test_body_lists_new_people_new_badges_and_their_commits(self):
        config = {'contributors': [{'login': 'alice', 'name': 'Alice', 'contributions': ['code']}]}
        authors = {'login': {
            'alice': [commit(str(i) * 40, 'tests/a.php') for i in range(1, 6)],
            'newbie': [commit('b' * 40, 'lib/a.php', subject='Fixes #1 @someone')],
        }, 'name': {}}
        body = self.run_main(config, authors, {'alice': [12, 15]})
        self.assertIn('- [newbie](https://github.com/newbie): code (bbbbbbbbbb)', body)
        self.assertIn('- [alice](https://github.com/alice): '
                      'test (1111111111, 2222222222, 3333333333 and 2 more), review (`#12`, `#15`)', body)
        # A commit subject could close an issue or notify someone from the body.
        self.assertNotIn('Fixes', body)
        self.assertNotIn('@', body)

    def test_body_is_written_when_nothing_changed(self):
        config = {'contributors': [{'login': 'newbie', 'name': 'newbie', 'contributions': ['code']}]}
        self.assertIn('No contributor changes', self.run_main(config, {'login': {}, 'name': {}}))


class HistoryTest(unittest.TestCase):
    def test_length_counts_whole_years_months_and_days(self):
        for today, length in [((2026, 12, 16), '24 years, 6 months, and 28 days'),
                              ((2026, 12, 17), '24 years, 6 months, and 29 days'),
                              ((2026, 12, 18), '24 years and 7 months'),
                              ((2027, 3, 17), '24 years, 9 months, and 27 days'),
                              ((2027, 5, 18), '25 years'),
                              ((2027, 6, 19), '25 years, 1 month, and 1 day')]:
            with self.subTest(today=today):
                self.assertEqual(TOOL.history_length(date(*today)), length)

    def test_a_pending_pull_request_keeps_its_date(self):
        page = f'intro {{}}\n{TOOL.HISTORY_START}\n{{}}\n{TOOL.HISTORY_END}\nend\n'
        with tempfile.TemporaryDirectory() as scratch, \
                mock.patch.object(TOOL, 'README', Path(scratch) / 'README.md'):
            old = 'As of December 10, 2026, this repository holds 24 years, 6 months, and 22 days of history and 16,700 commits.'
            for pending, kept in [(page.format('same', old), True), (page.format('other', old), False),
                                  ('', False), ('no markers', False),
                                  # Only a sentence this script wrote is kept, not any text between the markers.
                                  (page.format('same', 'old date'), False),
                                  (page.format('same', f'{old}\n[more](https://example.com)'), False),
                                  (page.format('same', old.replace('22 days', '[22 days](https://example.com)')), False),
                                  (page.format('same', old.replace('December 10', 'December 42')), False),
                                  (page.format('same', old.replace('2026', '2027')), False),
                                  (page.format('same', old.replace('16,700', '99,999')), False)]:
                with self.subTest(pending=pending):
                    TOOL.README.write_text(page.format('same', 'x'), encoding='utf-8')
                    TOOL.update_history(date(2026, 12, 16), 16821, pending)
                    text = TOOL.README.read_text(encoding='utf-8')
                    self.assertEqual(old in text, kept)
                    self.assertEqual('28 days of history and 16,821 commits' in text, not kept)
                    self.assertTrue(text.startswith('intro same\n') and text.endswith('\nend\n'))


class GrowthTest(unittest.TestCase):
    PAGE = f'intro\n{TOOL.GROWTH_START}\n{{}}\n{TOOL.GROWTH_END}\nend\n'
    REPOS = [{'name': 'plugin_old', 'created_at': '2015-08-10T00:00:00Z', 'size': 9},
             {'name': 'plugin_new', 'created_at': '2026-10-13T00:00:00Z', 'size': 9},
             {'name': 'plugin_empty', 'created_at': '2026-10-12T00:00:00Z', 'size': 0},
             {'name': 'spine', 'created_at': '2015-01-19T00:00:00Z', 'size': 9}]

    def refresh(self, text, today, failure=None, pending=''):
        calls = []

        def run(cmd):
            calls.append(' '.join(cmd))
            if failure:
                raise failure
            if cmd[0] == 'git':
                return '1413\n'
            if 'search/issues' in cmd:
                return '7\n' if 'author:app/' in calls[-1] else '5611\n'
            return '\n'.join(json.dumps(repo) for repo in self.REPOS)

        with tempfile.TemporaryDirectory() as scratch, \
                mock.patch.object(TOOL, 'README', Path(scratch) / 'README.md'), \
                mock.patch.object(TOOL, 'run', side_effect=run), \
                contextlib.redirect_stdout(io.StringIO()):
            TOOL.README.write_text(text, encoding='utf-8')
            TOOL.update_growth(today, pending)
            return TOOL.README.read_text(encoding='utf-8'), calls

    def test_the_table_covers_whole_months_of_the_last_three_years(self):
        text, calls = self.refresh(self.PAGE.format('Counted through December 26, 2026.'), date(2027, 1, 1))
        self.assertIn('| Activity | 2024 | 2025 | 2026 |', text)
        self.assertIn('| Commits to `develop` | 1,413 | 1,413 | 1,413 |', text)
        self.assertIn('| 5,611 | 5,611 | 5,611 |', text)
        # An empty repository and one that is not a plugin do not count.
        self.assertIn('| 1 | 1 | 2 |', text)
        self.assertIn('Counted through December 31, 2026. The 2026 pull requests include 14 opened by bots.', text)
        self.assertTrue(text.startswith('intro\n') and text.endswith('\nend\n'))
        self.assertTrue(any('is:public merged:2026-01-01..2026-12-31' in call for call in calls))

    def test_the_current_year_stops_at_the_last_whole_month(self):
        text, calls = self.refresh(self.PAGE.format('stale'), date(2027, 3, 9))
        self.assertIn('| Activity | 2025 | 2026 | 2027 |', text)
        self.assertIn('Counted through February 28, 2027.', text)
        self.assertTrue(any('merged:2027-01-01..2027-02-28' in call for call in calls))

    def test_a_table_that_is_recent_enough_is_left_alone(self):
        page = self.PAGE.format('Counted through December 26, 2026.')
        self.assertEqual(self.refresh(page, date(2026, 12, 27)), (page, []))

    def test_a_table_in_the_open_pull_request_is_kept_for_the_month(self):
        page = self.PAGE.format('Counted through November 30, 2026.')
        pending = self.PAGE.format(TOOL.growth_text(date(2026, 12, 31), [[958, 1572, 1400]] * 3, 435))
        self.assertEqual(self.refresh(page, date(2027, 1, 9), pending=pending), (pending, []))
        text, calls = self.refresh(page, date(2027, 2, 1), pending=pending)
        self.assertIn('Counted through January 31, 2027.', text)
        self.assertTrue(calls)
        # Text that this script did not write is counted again.
        for old, new in [('958', '[958](https://example.com)'), ('</sub>', '</sub>\nmore')]:
            with self.subTest(new=new):
                text, calls = self.refresh(page, date(2027, 1, 9), pending=pending.replace(old, new))
                self.assertNotIn(new, text)
                self.assertTrue(calls)

    def test_a_malformed_table_in_the_open_pull_request_is_counted_again(self):
        page = self.PAGE.format('Counted through November 30, 2026.')
        good = self.PAGE.format(TOOL.growth_text(date(2026, 12, 31), [[958, 1572, 1400]] * 3, 435))
        clean = self.refresh(page, date(2027, 1, 1))[0]
        for wrong in ['December 31, 2026', '1,572', '958', '435']:
            for text in {'December 31, 2026': ['Foo 1, 2026']}.get(wrong, [',,,', '1572', '0958', '\u0661\u0662']):
                with self.subTest(wrong=wrong, text=text):
                    pending = good.replace(wrong, text)
                    self.assertNotEqual(pending, good)
                    self.assertEqual(self.refresh(page, date(2027, 1, 1), pending=pending)[0], clean)

    def test_a_readme_without_the_markers_is_left_alone(self):
        self.assertEqual(self.refresh('intro\n', date(2027, 1, 1)), ('intro\n', []))

    def test_a_failed_request_keeps_the_old_table(self):
        page = self.PAGE.format('Counted through November 30, 2026.')
        for failure in [subprocess.CalledProcessError(1, 'gh'), ValueError('not a number')]:
            with self.subTest(failure=failure):
                self.assertEqual(self.refresh(page, date(2027, 1, 1), failure)[0], page)


class NightlyReadmeTest(unittest.TestCase):
    PEOPLE = [{'login': login, 'name': login, 'avatar_url': 'https://example.test/a', 'contributions': ['code'],
               'profile': f'https://github.com/{login}'} for login in ['quiet', 'busy']]

    def nightly(self, scratch, people):
        root = Path(scratch)
        authors = {'login': {'busy': [commit('a' * 40, 'lib/a.php')]}, 'name': {}}
        with mock.patch.object(TOOL, 'CONTRIBUTORSRC', root / 'rc.json'), \
                mock.patch.object(TOOL, 'README', root / 'README.md'), \
                mock.patch.object(TOOL, 'ABOUT', SCRIPT.parents[2] / 'about.php'), \
                mock.patch.object(TOOL, 'fetch_current_contributors', return_value=[]), \
                mock.patch.object(TOOL, 'load_author_activity', return_value=authors), \
                mock.patch.object(TOOL, 'fetch_reviewers', return_value={}), \
                mock.patch.object(TOOL, 'run', return_value='1234\n'), \
                mock.patch.object(TOOL, 'pending_readme', return_value=''), \
                mock.patch.dict('os.environ', {'CONTRIBUTOR_SUMMARY': str(root / 'body.md')}), \
                contextlib.redirect_stdout(io.StringIO()) as output:
            if people:
                TOOL.CONTRIBUTORSRC.write_text(json.dumps({'contributorsPerLine': 7, 'contributors': people}))
                TOOL.README.write_text('intro\n<!-- ALL-CONTRIBUTORS-LIST:START - Do not remove or modify this section'
                                       ' -->\nstale\n<!-- ALL-CONTRIBUTORS-LIST:END -->\n'
                                       f'{TOOL.HISTORY_START}\nstale\n{TOOL.HISTORY_END}\nend\n')
            TOOL.main()
        return output.getvalue(), (root / 'README.md').read_text(), (root / 'body.md').read_text()

    def test_a_new_order_alone_updates_the_readme_once(self):
        with tempfile.TemporaryDirectory() as scratch:
            output, readme, body = self.nightly(scratch, self.PEOPLE)
            self.assertIn('contributors updated', output)
            self.assertLess(readme.index('alt="busy"'), readme.index('alt="quiet"'))
            self.assertIn('order', body)
            self.assertIn('of history and 1,234 commits', readme)
            path = Path(scratch) / 'README.md'
            path.write_text(readme.replace('1,234', '1,000'))
            output, readme, _ = self.nightly(scratch, None)
            self.assertIn('no contributor changes', output)
            self.assertIn('1,000 commits', readme)

    def test_a_readme_that_differs_from_the_list_is_repaired(self):
        with tempfile.TemporaryDirectory() as scratch:
            output, readme, body = self.nightly(scratch, self.PEOPLE[::-1])
            self.assertIn('contributors updated', output)
            self.assertNotIn('stale', readme)
            self.assertTrue(readme.startswith('intro\n') and readme.endswith('end\n'))
            self.assertIn('README table', body)


class AliasListTest(unittest.TestCase):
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
