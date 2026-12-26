"""Keep CI image digests in step with the compose and Dockerfile pins.

Dependabot moves the digests in compose files and Dockerfiles, but not those in
.github/ci-images.txt or in workflow files. This test fails when the same image
and tag is pinned to different digests, so a Dependabot bump cannot leave CI on
a stale image unnoticed.

Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.
"""
from pathlib import Path
import re
import unittest

ROOT = Path(__file__).resolve().parents[2]
CI_IMAGES = ROOT / '.github/ci-images.txt'
MIRROR = 'ghcr.io/cacti/ci-images/'

# A reference with both a tag and a digest: [registry/][namespace/]name:tag@sha256:digest
REFERENCE = re.compile(r'(?P<repo>[A-Za-z0-9][A-Za-z0-9._/-]*):(?P<tag>[A-Za-z0-9._-]+)@sha256:(?P<digest>[0-9a-f]{64})')


def key(repo, tag):
    """Name an image by its last path component and tag, as ci-images.txt does."""
    return f'{repo.rsplit("/", 1)[-1]}:{tag}'


def references(path):
    for number, line in enumerate(path.read_text(encoding='utf-8').splitlines(), 1):
        if line.lstrip().startswith('#'):
            continue
        for match in REFERENCE.finditer(line):
            yield key(match['repo'], match['tag']), match['digest'], f'{path.relative_to(ROOT)}:{number}', match['repo']


def pinned_sources():
    """Compose files and Dockerfiles, the pins Dependabot keeps current."""
    patterns = ('**/docker-compose*.yml', '**/compose*.yml', '**/Dockerfile*', '**/*.Dockerfile')
    for pattern in patterns:
        for path in sorted(ROOT.glob(pattern)):
            if 'vendor' in path.parts or 'node_modules' in path.parts:
                continue
            yield path


def ci_images():
    images = {}
    for number, line in enumerate(CI_IMAGES.read_text(encoding='utf-8').splitlines(), 1):
        line = line.strip()
        if not line or line.startswith('#'):
            continue
        source, destination = line.split()
        digest = source.split('@sha256:', 1)[1]
        images[destination] = (digest, f'.github/ci-images.txt:{number}')
    return images


class CiImageDigestTest(unittest.TestCase):
    def setUp(self):
        self.pinned = {}
        for path in pinned_sources():
            for name, digest, where, _ in references(path):
                self.pinned.setdefault(name, []).append((digest, where))
        self.mirror = ci_images()
        self.workflows = [ref for path in sorted((ROOT / '.github/workflows').glob('*.yml')) for ref in references(path)]

    def test_compose_and_dockerfile_pins_agree(self):
        for name, uses in self.pinned.items():
            with self.subTest(image=name):
                self.assertEqual(len({digest for digest, _ in uses}), 1, uses)

    def test_suffixed_dockerfiles_are_checked(self):
        self.assertIn(ROOT / 'tests/e2e/queue/Database.Dockerfile', set(pinned_sources()))

    def test_ci_images_match_compose_pins(self):
        for name, (digest, where) in self.mirror.items():
            if name in self.pinned:
                with self.subTest(image=name):
                    expected, source = self.pinned[name][0]
                    self.assertEqual(digest, expected, f'{where} differs from {source}')

    def test_workflow_digests_match_compose_and_ci_images(self):
        for name, digest, where, _ in self.workflows:
            with self.subTest(reference=where):
                if name in self.pinned:
                    expected, source = self.pinned[name][0]
                    self.assertEqual(digest, expected, f'{where} differs from {source}')
                if name in self.mirror:
                    expected, source = self.mirror[name]
                    self.assertEqual(digest, expected, f'{where} differs from {source}')

    def test_mirror_references_are_copied(self):
        for name, _, where, repo in self.workflows:
            if repo.startswith(MIRROR):
                with self.subTest(reference=where):
                    self.assertIn(name, self.mirror, f'{where} pulls an image ci-images.yml does not copy')

    def test_reference_parser(self):
        line = 'image: ghcr.io/cacti/ci-images/mariadb:12.3@sha256:' + 'a' * 64
        path = ROOT / '.github/ci-images.txt'
        match = REFERENCE.search(line)
        assert match is not None, 'a tag@digest reference must parse'
        self.assertEqual(match['tag'], '12.3')
        self.assertEqual(key('docker.io/osixia/openldap', '1.5.0'), 'openldap:1.5.0')
        self.assertTrue(path.is_file())


if __name__ == '__main__':
    unittest.main()
