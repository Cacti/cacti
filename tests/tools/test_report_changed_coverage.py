"""Regression tests for false green results in the changed-code coverage gate.

Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.
"""
from contextlib import redirect_stderr, redirect_stdout
import importlib.util
import io
import json
from pathlib import Path
import tempfile
import unittest
import sys
from unittest.mock import patch

sys.dont_write_bytecode = True
SPEC = importlib.util.spec_from_file_location('coverage_gate', Path(__file__).with_name('report_changed_coverage.py'))
GATE = importlib.util.module_from_spec(SPEC)
SPEC.loader.exec_module(GATE)


class CoverageEvidenceTest(unittest.TestCase):
    def test_deletion_only_files_do_not_require_added_line_coverage(self):
        diff = '--- a/lib/old.php\n+++ b/lib/old.php\n@@ -3 +2,0 @@\n-return true;\n'
        with patch.object(GATE.subprocess, 'check_output', side_effect=['base', diff]):
            self.assertEqual(GATE.added_lines('HEAD^'), {})

    def test_deleted_file_headers_do_not_become_added_source_lines(self):
        diff = ('diff --git a/old.css b/old.css\n--- a/old.css\n+++ /dev/null\n'
                '@@ -1 +0,0 @@\n-body { color: red; }\n'
                'diff --git a/current.css b/current.css\n--- a/current.css\n'
                '+++ b/current.css\n@@ -0,0 +1 @@\n+body { color: blue; }\n'
                'diff --git a/last.css b/last.css\n--- a/last.css\n'
                '+++ /dev/null\n@@ -1 +0,0 @@\n-body { color: red; }\n')
        with patch.object(GATE.subprocess, 'check_output', side_effect=['base', diff]):
            self.assertEqual(GATE.added_lines('HEAD^'), {'current.css': {1}})

    def test_only_stylesheets_of_a_theme_missing_at_the_base_are_exempt(self):
        names = {'include/themes/emerald/main.css', 'include/themes/emerald/default/style.css',
                 'include/themes/emerald/main.js', 'include/themes/deepness/main.css', 'include/css/main.css'}
        with patch.object(GATE.subprocess, 'check_output', side_effect=['base', 'include/themes/deepness\ninclude/themes/index.php\n']):
            self.assertEqual(GATE.new_theme_stylesheets('HEAD^', names),
                             {'include/themes/emerald/main.css', 'include/themes/emerald/default/style.css'})

    def theme_evaluate(self, theme):
        # No browser evidence at all: only an exempt stylesheet can pass.
        with tempfile.TemporaryDirectory() as temporary:
            root = Path(temporary)
            name = f'include/themes/{theme}/main.css'
            (root / name).parent.mkdir(parents=True)
            (root / name).write_text('.x { color: red; }\n')
            listing = 'include/themes/deepness\n'
            with patch.object(GATE.Path, 'cwd', return_value=root), patch.object(GATE, 'added_lines', return_value={name: {1}}), \
                    patch.object(GATE.subprocess, 'check_output', side_effect=['base', listing]), \
                    patch('sys.argv', ['gate', '--base', 'HEAD', '--language', 'css']), redirect_stdout(io.StringIO()), redirect_stderr(io.StringIO()):
                return GATE.main()

    def test_a_new_theme_stylesheet_needs_no_rule_coverage(self):
        self.assertEqual(self.theme_evaluate('emerald'), 0)

    def test_an_existing_theme_stylesheet_still_needs_rule_coverage(self):
        self.assertEqual(self.theme_evaluate('deepness'), 1)

    def evaluate(self, evidence, added=(3,), minimum=None, clover=None,
                 text='<?php\nfunction example() {\nreturn true;\n}\n', source_text=None):
        with tempfile.TemporaryDirectory() as temporary:
            root = Path(temporary)
            (root / 'lib').mkdir()
            source = root / 'lib/example.php'
            source.write_text(source_text if source_text is not None else text)
            coverage = root / 'coverage.json'
            coverage.write_text(json.dumps({str(source): {'lines': evidence}} if evidence is not None else {}))
            arguments = ['gate', '--base', 'HEAD', '--php-coverage', str(coverage)]
            if clover is not None:
                lines = ''.join(f'<line num="{number}" type="stmt" count="{count}"/>' for number, count in clover.items())
                (root / 'clover.xml').write_text(f'<coverage><project><file name="{source}">{lines}</file></project></coverage>')
                arguments += ['--clover', str(root / 'clover.xml')]
            if minimum is not None:
                arguments += ['--minimum', str(minimum)]
            with patch.object(GATE.Path, 'cwd', return_value=root), patch.object(GATE, 'added_lines', return_value={'lib/example.php': set(added)}), patch('sys.argv', arguments), redirect_stdout(io.StringIO()):
                return GATE.main()

    def evaluate_request(self, hits, stale=False):
        with tempfile.TemporaryDirectory() as temporary:
            root = Path(temporary)
            (root / 'lib').mkdir()
            source = root / 'lib/example.php'
            source.write_text('<?php\nfunction example() {\nreturn true;\n}\n')
            digest = GATE.hashlib.sha256(b'stale' if stale else source.read_bytes()).hexdigest()
            coverage = root / 'request.json'
            coverage.write_text(json.dumps({'root': str(root), 'coverage': {str(source): hits},
                                            'hashes': {str(source): digest}, 'html_spans': {}, 'contract': None}))
            arguments = ['gate', '--base', 'HEAD', '--php-coverage', str(coverage)]
            with patch.object(GATE.Path, 'cwd', return_value=root), patch.object(GATE, 'added_lines', return_value={'lib/example.php': {3}}), patch('sys.argv', arguments), redirect_stdout(io.StringIO()):
                return GATE.main()

    def test_a_cli_shebang_and_its_opening_tag_need_no_evidence(self):
        source = '#!/usr/bin/env php\n<?php\nexample();\n'
        self.assertEqual(self.evaluate({'1': -1, '2': -1, '3': 1}, (1, 2, 3), source_text=source), 0)
        self.assertEqual(self.evaluate({'1': -1, '2': -1, '3': -1}, (1, 2, 3), source_text=source), 1)

    def test_an_opening_tag_without_a_shebang_still_needs_evidence(self):
        self.assertEqual(self.evaluate({'1': -1, '3': 1}, (1, 3)), 1)

    def test_request_coverage_report_credits_the_measured_source(self):
        self.assertEqual(self.evaluate_request({'3': 1}), 0)
        self.assertEqual(self.evaluate_request({'3': -1}), 1)

    def test_request_coverage_from_another_revision_is_rejected(self):
        with self.assertRaises(ValueError):
            self.evaluate_request({'3': 1}, stale=True)

    def evaluate_without_clover(self, changed):
        with tempfile.TemporaryDirectory() as temporary:
            root = Path(temporary)
            (root / 'lib').mkdir()
            (root / 'lib/example.php').write_text('<?php\nfunction example() {\nreturn true;\n}\n')
            arguments = ['gate', '--base', 'HEAD', '--clover', str(root / 'missing.xml')]
            with patch.object(GATE.Path, 'cwd', return_value=root), patch.object(GATE, 'added_lines', return_value=changed), patch('sys.argv', arguments), redirect_stdout(io.StringIO()):
                return GATE.main()

    def test_a_change_that_only_removes_php_lines_needs_no_clover_report(self):
        self.assertEqual(self.evaluate_without_clover({}), 0)

    def test_added_php_lines_still_need_their_clover_report(self):
        with self.assertRaises(FileNotFoundError):
            self.evaluate_without_clover({'lib/example.php': {3}})

    def test_covered_statement_passes(self):
        self.assertEqual(self.evaluate({3: 1}), 0)

    def test_clover_statement_passes(self):
        with tempfile.TemporaryDirectory() as temporary:
            root = Path(temporary)
            (root / 'lib').mkdir()
            source = root / 'lib/example.php'
            source.write_text('<?php\nfunction example() {\nreturn true;\n}\n')
            clover = root / 'coverage.xml'
            clover.write_text(
                '<?xml version="1.0"?><coverage><project><file name="'
                + str(source) + '"><line num="3" type="stmt" count="1"/></file></project></coverage>')
            with patch.object(GATE.Path, 'cwd', return_value=root), patch.object(
                    GATE, 'added_lines', return_value={'lib/example.php': {3}}), patch(
                    'sys.argv', ['gate', '--base', 'HEAD', '--php-coverage', str(clover)]), redirect_stdout(io.StringIO()):
                self.assertEqual(GATE.main(), 0)

    def test_declare_directive_is_not_an_executable_statement(self):
        with tempfile.TemporaryDirectory() as temporary:
            root = Path(temporary)
            (root / 'lib').mkdir()
            source = root / 'lib/example.php'
            source.write_text('<?php\ndeclare(strict_types = 1);\nfunction example() {\nreturn true;\n}\n')
            coverage = root / 'coverage.json'
            coverage.write_text(json.dumps({str(source): {'lines': {4: 1}}}))
            with patch.object(GATE.Path, 'cwd', return_value=root), patch.object(
                    GATE, 'added_lines', return_value={'lib/example.php': {2, 4}}), patch(
                    'sys.argv', ['gate', '--base', 'HEAD', '--php-coverage', str(coverage)]), redirect_stdout(io.StringIO()):
                self.assertEqual(GATE.main(), 0)

    def test_unexecuted_statement_fails(self):
        self.assertEqual(self.evaluate({3: -1}), 1)

    def test_missing_file_evidence_fails(self):
        self.assertEqual(self.evaluate(None), 1)

    def test_analysed_file_without_statements_passes(self):
        # An interface has no statements, so neither Xdebug nor the Clover
        # report gives it a line; being listed by the analyser is the evidence.
        interface = '<?php\ninterface Example {\npublic function now() : float;\n}\n'
        self.assertEqual(self.evaluate(None, (2, 3), clover={}, source_text=interface), 0)
        # A declaration-only file needs no evidence even when the report does not list it.
        self.assertEqual(self.evaluate(None, (2, 3), source_text=interface), 0)
        # A listed file without evidence whose added lines hold a statement
        # still fails, so a Clover report from an older revision cannot pass it.
        self.assertEqual(self.evaluate(None, (3,), clover={}), 1)

    def test_partial_file_instrumentation_fails(self):
        self.assertEqual(self.evaluate({2: 1}), 1)

    def test_dead_opcode_is_excluded(self):
        self.assertEqual(self.evaluate({3: -2}), 0)

    WRAPPED = '<?php\nfunction example($a, $b) {\nreturn check($a,\n$b);\n}\n'

    def test_unanalysed_wrapped_argument_fails_closed(self):
        # Without the analyser a missing statement-like line may belong to an
        # uninstrumented slice of the file, so it cannot be skipped.
        self.assertEqual(self.evaluate({3: 1}, (3, 4), source_text=self.WRAPPED), 1)

    def test_analysed_wrapped_argument_follows_the_clover_line_set(self):
        self.assertEqual(self.evaluate({3: 1}, (3, 4), clover={3: 0}, source_text=self.WRAPPED), 0)
        self.assertEqual(self.evaluate({3: 1}, (3, 4), clover={3: 0, 4: 0}, source_text=self.WRAPPED), 1)
        self.assertEqual(self.evaluate({3: 1, 4: 1}, (3, 4), clover={3: 0, 4: 0}, source_text=self.WRAPPED), 0)

    def test_clover_hits_cover_lines_without_other_evidence(self):
        self.assertEqual(self.evaluate({}, (3, 4), clover={3: 2, 4: 2}, source_text=self.WRAPPED), 0)
        self.assertEqual(self.evaluate(None, (3, 4), clover={3: 0, 4: 0}, source_text=self.WRAPPED), 1)

    def test_compile_time_strict_types_directive_needs_no_opcode(self):
        for directive in ['declare(strict_types = 1);', 'declare ( strict_types = 0 ) ;']:
            with self.subTest(directive=directive):
                source = '<?php\n' + directive + '\nreturn true;\n'
                self.assertEqual(self.evaluate({3: 1}, (2, 3), source_text=source), 0)

    def test_strict_types_does_not_hide_an_uncovered_statement(self):
        source = '<?php\ndeclare(strict_types = 1);\nreturn true;\n'
        self.assertEqual(self.evaluate({3: -1}, (2, 3), source_text=source), 1)
        self.assertEqual(self.evaluate(None, (2, 3), source_text=source), 1)

    def test_runtime_declarations_and_same_line_statements_still_need_coverage(self):
        for directive in ['declare(ticks=1);', 'declare(strict_types=1); example();']:
            with self.subTest(directive=directive):
                source = '<?php\n' + directive + '\nreturn true;\n'
                self.assertEqual(self.evaluate({3: 1}, (2, 3), source_text=source), 1)

    INTERFACE = ('<?php\n/*\n | licence\n*/\nnamespace Cacti\\Example;\n\ninterface Example {\n'
                 '\t/** @return array */\n\tpublic function items(int $id) : array|false;\n}\n')
    STATE = '<?php\nfinal class State {\n\t/** @var array */\n\tpublic array $seen = [];\n\tpublic int $count = 0;\n}\n'

    ENUM = "<?php\ndeclare(strict_types = 1);\n\nenum Mode : string {\n\tcase Shared    = 'shared';\n\tcase Exclusive = 'exclusive';\n}\n"
    EXCEPTION = '<?php\ndeclare(strict_types = 1);\nnamespace Cacti\\Lock;\nfinal class LockLapsed extends \\RuntimeException implements LockError {}\n'

    def test_declaration_only_files_need_no_evidence(self):
        self.assertEqual(self.evaluate(None, range(1, 8), source_text=self.ENUM), 0)
        self.assertEqual(self.evaluate(None, range(1, 5), source_text=self.EXCEPTION), 0)
        # An interface or a property-only class compiles to no opcodes, so no
        # analyser lists it; there is nothing to execute.
        self.assertEqual(self.evaluate(None, range(1, 11), source_text=self.INTERFACE), 0)
        self.assertEqual(self.evaluate(None, range(1, 7), source_text=self.STATE), 0)

    def test_a_statement_keeps_an_unmeasured_file_failing(self):
        for line in ["\techo 'x';", '\tcase Bad = compute();', '\tpublic array $seen = load();', '\tpublic function items() { return []; }',
                     '\t/** x */ run();', '\t/* a */ run(); /* b */', '\t* run();', '\t*/ run();',
                     "\tabstract public function f() : int; system('x');", '\tconst X = run();']:
            with self.subTest(line=line):
                source = '<?php\nfinal class State {\n' + line + '\n}\n'
                self.assertEqual(self.evaluate(None, (1, 2, 3, 4), source_text=source), 1)

    def test_code_after_a_closing_comment_keeps_an_unmeasured_file_failing(self):
        source = '<?php\nfinal class State {\n\t/**\n\t * Doc.\n\t */ run();\n}\n'
        self.assertEqual(self.evaluate(None, (1, 2, 3, 4, 5, 6), source_text=source), 1)

    def test_string_continuation_lines_need_no_opcode(self):
        for opener, closer in [("'", "'"), ('"', '"'), ('<<<SQL\n', '\nSQL'), ("<<<'SQL'\n", '\nSQL')]:
            with self.subTest(opener=opener):
                source = '<?php\n$rows = db_fetch_assoc(' + opener + 'SELECT id,\n\tCOUNT(DISTINCT name) AS names\n\tFROM t' + closer + ');\n'
                self.assertEqual(self.evaluate({2: 1}, (2, 3, 4), source_text=source), 0)

    def test_calls_after_strings_and_comments_still_need_coverage(self):
        for prefix in ["$a = 'x\ny';\n", "// it's\n", "/* it's */\n", "# it's\n", "$s = <<<SQL\nSQL;\n"]:
            with self.subTest(prefix=prefix):
                source = '<?php\n' + prefix + 'example();\n'
                call = source.count('\n')
                self.assertEqual(self.evaluate({2: 1}, (2, call), source_text=source), 1)

    def inline_evaluate(self, hit=1, stale=False, php_statement=False):
        with tempfile.TemporaryDirectory() as temporary:
            root = Path(temporary)
            (root / 'lib').mkdir()
            source = '<?php\nreturn true;\n?>\n<script>\nreturn true;\n</script>\n'
            (root / 'lib/example.php').write_text(source)
            content = '\n' * 4 + ('return false;' if stale else 'return true;') + '\n'
            coverage = {'js': [{'url': 'http://fixture/lib/example.php', 'source': content,
                         'functions': [{'ranges': [{'startOffset': 0, 'endOffset': len(content), 'count': hit}]}]}]}
            (root / 'changed-coverage.json').write_text(json.dumps(coverage))
            added = {2} if php_statement else {5}
            with patch.object(GATE.Path, 'cwd', return_value=root), patch.object(GATE, 'added_lines', return_value={'lib/example.php': added}), patch('sys.argv', ['gate', '--base', 'HEAD', '--browser-root', str(root)]), redirect_stdout(io.StringIO()):
                return GATE.main()

    def import_evaluate(self, line, loaded):
        # Chromium never marks an @import rule as used; the imported sheet's own entry shows it was loaded.
        with tempfile.TemporaryDirectory() as temporary:
            root = Path(temporary)
            (root / 'theme/css').mkdir(parents=True)
            source = line + '\n.x { color: red; }\n'
            (root / 'theme/main.css').write_text(source)
            (root / 'theme/css/a.css').write_text('.y { color: blue; }\n')
            entries = [{'url': 'http://fixture/theme/main.css', 'text': source, 'ranges': []}]
            if loaded:
                entries.append({'url': 'http://fixture/theme/css/a.css?abc', 'text': '.y { color: blue; }\n', 'ranges': []})
            (root / 'changed-coverage.json').write_text(json.dumps({'js': [], 'css': entries}))
            with patch.object(GATE.Path, 'cwd', return_value=root), patch.object(GATE, 'added_lines', return_value={'theme/main.css': {1}}), patch('sys.argv', ['gate', '--base', 'HEAD', '--browser-root', str(root)]), redirect_stdout(io.StringIO()):
                return GATE.main()

    def test_import_url_of_a_loaded_stylesheet_is_covered(self):
        self.assertEqual(self.import_evaluate("@import url('css/a.css?abc');", loaded=True), 0)

    def test_import_url_of_an_unloaded_stylesheet_fails(self):
        self.assertEqual(self.import_evaluate("@import url('css/a.css?abc');", loaded=False), 1)

    def test_import_string_of_a_loaded_stylesheet_is_covered(self):
        self.assertEqual(self.import_evaluate("@import 'css/a.css?abc' screen;", loaded=True), 0)

    def test_import_string_of_an_unloaded_stylesheet_fails(self):
        self.assertEqual(self.import_evaluate("@import 'css/a.css?abc' screen;", loaded=False), 1)

    def test_measured_inline_script_passes(self):
        self.assertEqual(self.inline_evaluate(), 0)

    def test_unexecuted_inline_script_fails(self):
        self.assertEqual(self.inline_evaluate(hit=0), 1)

    def test_stale_inline_script_fails(self):
        self.assertEqual(self.inline_evaluate(stale=True), 1)

    def test_browser_cannot_cover_php_statements(self):
        self.assertEqual(self.inline_evaluate(php_statement=True), 1)

    def test_embedded_php_is_excluded_from_script_lines(self):
        self.assertEqual(GATE.inline_script_lines('<?php\n?>\n<script <?php nonce(); ?>>\naction();\n<?php return true; ?>\n</script>'), {4})

    def test_explicit_threshold_preserves_the_default_security_gate(self):
        self.assertEqual(self.evaluate({2: 1, 3: -1}, (2, 3)), 1)
        self.assertEqual(self.evaluate({2: 1, 3: -1}, (2, 3), 50), 0)
        self.assertEqual(self.evaluate({2: 1, 3: -1}, (2, 3), 80), 1)

    def test_lower_threshold_does_not_allow_missing_evidence(self):
        self.assertEqual(self.evaluate(None, minimum=80), 1)

    def child_import_evaluate(self, loaded):
        with tempfile.TemporaryDirectory() as temporary:
            root = Path(temporary)
            (root / 'themes/child').mkdir(parents=True)
            source = "@import '../parent/main.css?abc';\nbody { color: red; }\n"
            (root / 'themes/child/main.css').write_text(source)
            entries = [{'url': 'http://fixture/themes/child/main.css', 'text': source,
                        'ranges': [{'start': source.index('body'), 'end': len(source)}]}]
            if loaded:
                entries.append({'url': 'http://fixture/themes/parent/main.css?abc', 'text': 'p {}', 'ranges': []})
            (root / 'changed-coverage.json').write_text(json.dumps({'js': [], 'css': entries}))
            arguments = ['gate', '--base', 'HEAD', '--browser-root', str(root), '--language', 'css']
            with patch.object(GATE.Path, 'cwd', return_value=root), patch.object(GATE, 'added_lines', return_value={'themes/child/main.css': {1, 2}}), patch('sys.argv', arguments), redirect_stdout(io.StringIO()):
                return GATE.main()

    def test_css_import_is_covered_when_its_sheet_loaded(self):
        self.assertEqual(self.child_import_evaluate(loaded=True), 0)

    def test_css_import_fails_when_its_sheet_never_loaded(self):
        self.assertEqual(self.child_import_evaluate(loaded=False), 1)

    def media_evaluate(self, used):
        # Chromium never marks an @media header as used; the rules inside it show whether the query matched.
        with tempfile.TemporaryDirectory() as temporary:
            root = Path(temporary)
            source = '.b { color: red; }\n@media (max-width: 9px) {\n\t.a { color: red; }\n}\n.c { color: red; }\n'
            (root / 'a.css').write_text(source)
            ranges = [{'start': source.index(rule), 'end': source.index(rule) + len('.a { color: red; }')} for rule in used]
            (root / 'changed-coverage.json').write_text(json.dumps({'js': [], 'css': [{'url': 'http://fixture/a.css', 'text': source, 'ranges': ranges}]}))
            arguments = ['gate', '--base', 'HEAD', '--language', 'css', '--minimum', '100', '--browser-root', str(root)]
            with patch.object(GATE.Path, 'cwd', return_value=root), patch.object(GATE, 'added_lines', return_value={'a.css': {2}}), patch('sys.argv', arguments), redirect_stdout(io.StringIO()):
                return GATE.main()

    def test_media_query_is_covered_when_a_rule_inside_it_was_used(self):
        self.assertEqual(self.media_evaluate(['.b', '.a']), 0)

    def test_media_query_fails_when_only_rules_outside_it_were_used(self):
        self.assertEqual(self.media_evaluate(['.b', '.c']), 1)

    def test_no_changed_lines_of_the_language_passes(self):
        # A PR that changes nothing in the gated language has nothing to cover,
        # so the gate must pass rather than fail closed on an empty report.
        with tempfile.TemporaryDirectory() as temporary:
            root = Path(temporary)
            arguments = ['gate', '--base', 'HEAD']
            with patch.object(GATE.Path, 'cwd', return_value=root), patch.object(GATE, 'added_lines', return_value={}), patch('sys.argv', arguments), redirect_stdout(io.StringIO()):
                self.assertEqual(GATE.main(), 0)


if __name__ == '__main__':
    unittest.main()
