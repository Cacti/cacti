"""Exercise the PO validator against catalogs on disk with real msgfmt."""
import importlib.util
import os
from pathlib import Path
import shutil
import sys
import tempfile
import unittest

ROOT = Path(__file__).resolve().parents[2]
SPEC = importlib.util.spec_from_file_location('validate_cacti_po', ROOT / 'tests' / 'tools' / 'validate_cacti_po.py')
validator = importlib.util.module_from_spec(SPEC)
# dataclasses resolves the script's string annotations through sys.modules.
sys.modules[SPEC.name] = validator
SPEC.loader.exec_module(validator)

HEADER = 'msgid ""\nmsgstr ""\n"Content-Type: text/plain; charset=UTF-8\\n"\n\n'


@unittest.skipUnless(shutil.which('msgfmt'), 'GNU gettext msgfmt required')
class ValidateCactiPoTest(unittest.TestCase):
    def setUp(self):
        temp = tempfile.TemporaryDirectory(prefix='cacti po ')
        self.addCleanup(temp.cleanup)
        self.addCleanup(os.chdir, os.getcwd())
        os.chdir(temp.name)

    def test_file_name_starting_with_dash_is_checked_as_a_file(self):
        Path('-lang.po').write_text(HEADER + 'msgid "Hello %s"\nmsgstr "Hallo %s"\n')
        self.assertEqual(validator.validate_file(Path('-lang.po')), [])

    def test_msgfmt_reads_the_dash_named_catalog(self):
        Path('-lang.po').write_text(HEADER + '#, php-format\nmsgid "Hello %s"\nmsgstr "Hallo %d"\n')
        errors = validator.validate_file(Path('-lang.po'))
        self.assertTrue(any('msgfmt failed' in error and '-lang.po:' in error for error in errors), errors)

    def test_option_like_file_names_are_inputs_to_msgfmt(self):
        for name in ['--output-file=unexpected.po', '-catalog.po', 'catalog with spaces.po', 'ordinary.po']:
            with self.subTest(filename=name):
                Path(name).write_text(HEADER, encoding='utf-8')
                self.assertEqual(validator.validate_file(Path(name)), [])
                self.assertEqual(validator.main(['validator', name]), 0)
        self.assertEqual(validator.validate_file(Path('ordinary.po').resolve()), [])
        self.assertFalse(Path('unexpected.po').exists())

    def test_invalid_catalog_fails_msgfmt(self):
        Path('invalid.po').write_text(HEADER + 'msgid "broken"\nmsgstr "unterminated\n', encoding='utf-8')
        errors = validator.validate_file(Path('invalid.po'))
        self.assertTrue(any('msgfmt failed:' in error for error in errors), errors)

    # The parser once reset the entry it had just stored instead of starting a
    # new one, which emptied every parsed entry; these two cases catch that.
    def test_placeholder_mismatch_without_format_flag_fails(self):
        Path('mismatch.po').write_text(HEADER + 'msgid "Value: %s"\nmsgstr "Value: %d"\n', encoding='utf-8')
        errors = validator.validate_file(Path('mismatch.po'))
        self.assertTrue(any('format mismatch' in error for error in errors), errors)

    def test_entries_keep_their_strings_flags_and_plural_forms(self):
        Path('plural.po').write_text(HEADER + '#, python-format\nmsgid "One %s"\nmsgid_plural "Many %s"\nmsgstr[0] "Un %s"\nmsgstr[1] "Plusieurs %s"\n', encoding='utf-8')
        entries = validator.parse_po(Path('plural.po'))
        self.assertEqual(len(entries), 2)
        self.assertEqual(entries[0].msgid, '')
        self.assertEqual(entries[1].msgid, 'One %s')
        self.assertEqual(entries[1].msgid_plural, 'Many %s')
        self.assertEqual(entries[1].flags, {'python-format'})
        self.assertEqual(entries[1].msgstr, {0: 'Un %s', 1: 'Plusieurs %s'})


if __name__ == '__main__':
    unittest.main()
