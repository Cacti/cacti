"""Verify the release and development branch dependency update policy."""

import unittest
from pathlib import Path

import yaml

ROOT = Path(__file__).resolve().parents[2]
CONFIG = ROOT / '.github/dependabot.yml'
MAJOR_UPDATE = 'version-update:semver-major'


class DependabotConfigTest(unittest.TestCase):
    def setUp(self) -> None:
        self.updates = yaml.safe_load(CONFIG.read_text())['updates']

    @staticmethod
    def update_directories(update: dict[str, object]) -> list[str]:
        directories = update.get('directories')
        if isinstance(directories, list) and directories:
            return [str(directory) for directory in directories]
        directory = update.get('directory')
        if isinstance(directory, str):
            return [directory]
        raise AssertionError('Dependabot update is missing directory or directories')

    @staticmethod
    def update_name(update: dict[str, object]) -> str:
        directories = ','.join(DependabotConfigTest.update_directories(update))
        return f"{update['package-ecosystem']}:{directories}"

    @staticmethod
    def ignores_all_major_updates(update: dict[str, object]) -> bool:
        return any(
            rule.get('dependency-name') == '*'
            and MAJOR_UPDATE in rule.get('update-types', [])
            for rule in update.get('ignore', [])
        )

    def test_1_2_x_accepts_only_minor_and_patch_version_updates(self) -> None:
        release_updates = [
            update
            for update in self.updates
            if update.get('target-branch') == '1.2.x'
        ]

        self.assertTrue(release_updates)
        for update in release_updates:
            with self.subTest(update=self.update_name(update)):
                self.assertTrue(self.ignores_all_major_updates(update))
                for group in update['groups'].values():
                    self.assertEqual(
                        set(group['update-types']),
                        {'minor', 'patch'},
                    )

    def test_develop_keeps_major_version_updates_enabled(self) -> None:
        develop_updates = [
            update for update in self.updates if 'target-branch' not in update
        ]

        self.assertTrue(develop_updates)
        for update in develop_updates:
            with self.subTest(update=self.update_name(update)):
                self.assertFalse(self.ignores_all_major_updates(update))

    def test_1_2_x_keeps_composer_updates_enabled(self) -> None:
        release_jobs = {
            (update['package-ecosystem'], directory)
            for update in self.updates
            if update.get('target-branch') == '1.2.x'
            for directory in self.update_directories(update)
        }

        self.assertIn(('composer', '/'), release_jobs)
        self.assertIn(('composer', '/tests'), release_jobs)

    def test_container_images_are_updated_on_both_branches(self) -> None:
        # Dockerfiles and compose files pin images by digest, which goes
        # stale without an update entry.
        jobs = {
            (update['package-ecosystem'], update.get('target-branch', 'develop'))
            for update in self.updates
        }

        for ecosystem in ('docker', 'docker-compose'):
            for branch in ('develop', '1.2.x'):
                with self.subTest(ecosystem=ecosystem, branch=branch):
                    self.assertIn((ecosystem, branch), jobs)

    def test_symfony_stays_on_7_x_on_develop(self) -> None:
        symfony_rules = [
            (update, rule)
            for update in self.updates
            for rule in update.get('ignore', [])
            if rule.get('dependency-name') == 'symfony/*'
        ]

        self.assertEqual(len(symfony_rules), 1)
        update, rule = symfony_rules[0]
        self.assertNotIn('target-branch', update)
        self.assertEqual(update['package-ecosystem'], 'composer')
        self.assertEqual(update['directory'], '/')
        self.assertEqual(rule.get('versions'), ['>= 8.0.0'])

    def test_develop_images_stay_on_their_chosen_lines(self) -> None:
        # Unattended jumps to PHP 8.6, Node 25 (EOL), a rolling MariaDB and
        # the openldap 2.x rewrite each broke or destabilised a test stack.
        expected = {
            ('docker', 'php'): set(),
            ('docker', 'node'): {MAJOR_UPDATE},
            ('docker-compose', 'mariadb'): {MAJOR_UPDATE},
        }
        rules = {
            (update['package-ecosystem'], rule['dependency-name']): set(
                rule.get('update-types', [])
            )
            for update in self.updates
            if 'target-branch' not in update
            for rule in update.get('ignore', [])
        }

        for key, update_types in expected.items():
            with self.subTest(rule=key):
                self.assertEqual(rules.get(key), update_types)

    def test_develop_tracks_every_e2e_dockerfile(self) -> None:
        # The e2e OpenLDAP server is built from tests/e2e/ldap/Dockerfile;
        # without a docker entry for that directory its Debian base digest
        # would never be refreshed.
        develop_dirs = {
            directory
            for update in self.updates
            if update['package-ecosystem'] == 'docker'
            and 'target-branch' not in update
            for directory in self.update_directories(update)
        }

        for dockerfile in sorted((ROOT / 'tests/e2e').glob('**/Dockerfile')):
            if 'node_modules' in dockerfile.parts:
                continue
            directory = '/' + dockerfile.parent.relative_to(ROOT).as_posix()
            with self.subTest(directory=directory):
                self.assertIn(directory, develop_dirs)

    def test_1_2_x_images_keep_their_php_line(self) -> None:
        php_rules = [
            rule
            for update in self.updates
            if update.get('target-branch') == '1.2.x'
            and update['package-ecosystem'] == 'docker'
            for rule in update.get('ignore', [])
            if rule.get('dependency-name') == 'php'
        ]

        self.assertEqual(
            [set(rule['update-types']) for rule in php_rules],
            [{'version-update:semver-minor'}],
        )

    def test_develop_php_stays_below_8_6(self) -> None:
        # PHP is held by version range rather than update type: the 8.6
        # images lack pecl and mbstring, and APCu and Xdebug do not build.
        php_versions = [
            rule.get('versions')
            for update in self.updates
            if 'target-branch' not in update
            and update['package-ecosystem'] == 'docker'
            for rule in update.get('ignore', [])
            if rule.get('dependency-name') == 'php'
        ]
        self.assertEqual(php_versions, [['>= 8.6']])

    def test_mariadb_stays_on_its_lts_line(self) -> None:
        # MariaDB numbers short-term rolling releases as minors after an LTS
        # (12.4 and 12.5 follow 12.3), so only patches may arrive unattended.
        compose_updates = [
            update
            for update in self.updates
            if update['package-ecosystem'] == 'docker-compose'
        ]

        self.assertTrue(compose_updates)
        for update in compose_updates:
            ignored = set()
            for rule in update.get('ignore', []):
                if rule.get('dependency-name') in ('mariadb', '*'):
                    ignored |= set(rule.get('update-types', []))
            with self.subTest(update=self.update_name(update)):
                self.assertTrue(
                    {'version-update:semver-minor', MAJOR_UPDATE} <= ignored
                )
                self.assertNotIn('version-update:semver-patch', ignored)

    def test_github_actions_cooldown_uses_supported_keys(self) -> None:
        # Dependabot rejects semver-*-days for github-actions and then
        # reports the whole configuration as invalid.
        action_updates = [
            update
            for update in self.updates
            if update['package-ecosystem'] == 'github-actions'
        ]

        self.assertTrue(action_updates)
        for update in action_updates:
            with self.subTest(update=self.update_name(update)):
                self.assertEqual(set(update.get('cooldown', {})), {'default-days'})


if __name__ == '__main__':
    unittest.main()
