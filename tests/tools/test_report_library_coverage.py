"""Checks for the combined library coverage report.

Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.
"""
import hashlib
import importlib.util
import json
from pathlib import Path
import shutil
import tempfile
import unittest

SPEC = importlib.util.spec_from_file_location(
    'report_library_coverage', Path(__file__).with_name('report_library_coverage.py'))
REPORT = importlib.util.module_from_spec(SPEC)
SPEC.loader.exec_module(REPORT)


class LibraryCoverageTest(unittest.TestCase):
    def setUp(self):
        directory = tempfile.TemporaryDirectory()
        self.addCleanup(directory.cleanup)
        self.root = Path(directory.name).resolve()

    def test_overlapping_hits_and_method_lines_count_once(self):
        source = 'lib/example.php'
        scope = {source: {1, 2, 3, 4, 5}}
        hits = {'unit_integration': {(source, 1), (source, 2)},
                'security': {(source, 2), (source, 3)}, 'clock': {(source, 3)}}
        result = REPORT.summarize(scope, hits, {source: (1, 1)})
        self.assertEqual(result['covered'], 4)
        self.assertEqual(result['statements'], 6)
        self.assertEqual(result['remaining'], 2)
        self.assertEqual(result['producers']['security'], {'hits': 2, 'unique': 0})
        self.assertEqual(result['files'][source]['covered'], 4)

    def test_only_the_broad_run_can_skip_optional_tests(self):
        path = self.root / 'sample.junit.xml'
        path.write_text('<testsuite><testcase/><testcase><skipped/></testcase></testsuite>')
        self.assertEqual(REPORT.executed(path, allow_skips=True), {'ran': 1, 'skipped': 1})
        with self.assertRaisesRegex(ValueError, 'skipped'):
            REPORT.executed(path)
        for status in ('failure', 'error', 'skipped'):
            path.write_text(f'<testsuite><testcase><{status}/></testcase></testsuite>')
            with self.assertRaises(ValueError):
                REPORT.executed(path, allow_skips=True)

    def test_database_job_must_run_all_required_files(self):
        path = self.root / 'database.junit.xml'
        path.write_text('<testsuite><testcase file="DbLockRetryMariaDbTest.php"/></testsuite>')
        with self.assertRaisesRegex(ValueError, 'Missing required'):
            REPORT.executed(path)

    def test_inconsistent_clover_is_rejected(self):
        path = self.root / 'example.xml'
        path.write_text(f'''<coverage><project><file name="{self.root}/lib/example.php">
            <line type="stmt" num="1" count="1"/>
            <metrics statements="1" coveredstatements="1"/></file>
            <metrics statements="2" coveredstatements="1"/></project></coverage>''')
        with self.assertRaisesRegex(ValueError, 'inconsistent'):
            REPORT.clover(path, self.root)

    @staticmethod
    def sha(text):
        return hashlib.sha256(text.encode()).hexdigest()

    def child_evidence(self):
        """Write one management and one bound child report that child_hits accepts."""
        files = {'tests/tools/normalize_request_coverage.php': 'normalizer', 'composer.lock': 'lock',
                 'lib/api_device.php': 'device', 'lib/database.php': 'database',
                 'tests/Fixtures/Core/ManagementSave.php': 'save',
                 'tests/Fixtures/BindSqlValues.php': 'bind'}
        for name, text in files.items():
            (self.root / name).parent.mkdir(parents=True, exist_ok=True)
            (self.root / name).write_text(text)
        for name in ('normalized', 'raw'):
            shutil.rmtree(self.root / name, ignore_errors=True)
            (self.root / name).mkdir()
        for child, covered in (('management.json', ('tests/Fixtures/Core/ManagementSave.php', 'lib/api_device.php')),
                               ('bound.json', ('tests/Fixtures/BindSqlValues.php', 'lib/database.php'))):
            absolute = [str(self.root / name) for name in covered]
            (self.root / 'raw' / child).write_text(child)
            (self.root / 'normalized' / child).write_text(json.dumps({
                'normalization': {'normalizer_sha256': self.sha('normalizer'), 'composer_lock_sha256': self.sha('lock'),
                                  'input_sha256': self.sha(child)},
                'root': str(self.root), 'coverage': {name: {'1': 1} for name in absolute},
                'hashes': {name: self.sha(files[Path(name).relative_to(self.root).as_posix()]) for name in absolute}}))
        return {'lib/api_device.php': {1}, 'lib/database.php': {1}}

    def edit_child(self, child, change):
        path = self.root / 'normalized' / child
        data = json.loads(path.read_text())
        change(data)
        path.write_text(json.dumps(data))

    def test_complete_child_evidence_is_accepted(self):
        scope = self.child_evidence()
        hits = REPORT.child_hits(self.root, self.root, scope, 1)
        self.assertEqual(hits, {('lib/api_device.php', 1), ('lib/database.php', 1)})

    def test_wrong_child_hashes_are_rejected(self):
        proofs = (('composer_lock_sha256', 'stale native report'), ('input_sha256', 'stale native report'),
                  ('normalizer_sha256', 'stale native report'))
        for key, message in proofs:
            with self.subTest(key):
                scope = self.child_evidence()
                self.edit_child('management.json', lambda data: data['normalization'].update({key: 'wrong'}))
                with self.assertRaisesRegex(ValueError, message):
                    REPORT.child_hits(self.root, self.root, scope, 1)
        with self.subTest('source'):
            scope = self.child_evidence()
            self.edit_child('bound.json', lambda data: data['hashes'].update(
                {str(self.root / 'lib/database.php'): 'wrong'}))
            with self.assertRaisesRegex(ValueError, 'source mismatch for lib/database.php'):
                REPORT.child_hits(self.root, self.root, scope, 1)

    def test_child_evidence_must_cover_the_expected_cases(self):
        scope = self.child_evidence()
        message = 'Missing management or bound SQL coverage'
        with self.subTest('no api_device hit'):
            self.edit_child('management.json', lambda data: data['coverage'].update(
                {str(self.root / 'lib/api_device.php'): {'1': 0}}))
            with self.assertRaisesRegex(ValueError, message):
                REPORT.child_hits(self.root, self.root, scope, 1)
        with self.subTest('management count differs'):
            self.child_evidence()
            with self.assertRaisesRegex(ValueError, message):
                REPORT.child_hits(self.root, self.root, scope, 2)
        with self.subTest('no bound report'):
            self.child_evidence()
            (self.root / 'normalized/bound.json').unlink()
            with self.assertRaisesRegex(ValueError, message):
                REPORT.child_hits(self.root, self.root, scope, 1)
        with self.subTest('two bound reports'):
            self.child_evidence()
            (self.root / 'raw/bound2.json').write_text('bound.json')
            (self.root / 'normalized/bound2.json').write_text((self.root / 'normalized/bound.json').read_text())
            with self.assertRaisesRegex(ValueError, message):
                REPORT.child_hits(self.root, self.root, scope, 1)
        with self.subTest('empty child report'):
            self.child_evidence()
            self.edit_child('bound.json', lambda data: data['coverage'].update(
                {name: {'1': 0} for name in data['coverage']}))
            with self.assertRaisesRegex(ValueError, 'unrecognized or empty'):
                REPORT.child_hits(self.root, self.root, scope, 1)

    def clover_file(self, lines, statements, covered, methods=1):
        stmts = ''.join(f'<line type="stmt" num="{n}" count="{c}"/>' for n, c in lines)
        meths = ''.join(f'<line type="method" num="{n}" count="1"/>' for n in range(100, 100 + methods))
        path = self.root / 'example.xml'
        path.write_text(f'''<coverage><project><file name="{self.root}/lib/example.php">{stmts}{meths}
            <metrics statements="{statements}" coveredstatements="{covered}"/></file>
            <metrics statements="{statements}" coveredstatements="{covered}"/></project></coverage>''')
        return path

    def test_consistent_clover_is_accepted(self):
        path = self.clover_file([(1, 1)], 2, 2)
        scope, hits, hidden = REPORT.clover(path, self.root)
        self.assertEqual((scope, hits, hidden), ({'lib/example.php': {1}}, {('lib/example.php', 1)},
                                                 {'lib/example.php': (1, 1)}))

    def test_clover_counts_must_satisfy_covered_count_methods(self):
        cases = {'covered above count': self.clover_file([(1, 1)], 2, 3, methods=2),
                 'count above methods': self.clover_file([(1, 1)], 4, 2, methods=1)}
        for name, path in cases.items():
            with self.subTest(name), self.assertRaisesRegex(ValueError, 'inconsistent statement counts for'):
                REPORT.clover(path, self.root)

    def test_clover_without_hits_is_rejected(self):
        path = self.clover_file([(1, 0)], 1, 0)
        with self.assertRaisesRegex(ValueError, 'empty or inconsistent'):
            REPORT.clover(path, self.root)

    def test_missing_or_stale_child_evidence_cannot_raise_the_score(self):
        tools = self.root / 'tests/tools'
        tools.mkdir(parents=True)
        (tools / 'normalize_request_coverage.php').write_text('normalizer')
        (self.root / 'composer.lock').write_text('lock')
        (self.root / 'normalized').mkdir()
        with self.assertRaisesRegex(ValueError, 'Missing management'):
            REPORT.child_hits(self.root, self.root, {}, 1)
        report = {'normalization': {'normalizer_sha256': 'obsolete'}}
        (self.root / 'normalized/test.json').write_text(json.dumps(report))
        with self.assertRaisesRegex(ValueError, 'stale native report'):
            REPORT.child_hits(self.root, self.root, {}, 1)


if __name__ == '__main__':
    unittest.main()
