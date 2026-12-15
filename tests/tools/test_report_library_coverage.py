"""Checks for the combined library coverage report.

Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.
"""
import importlib.util
import json
from pathlib import Path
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
        self.root = Path(directory.name)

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
