"""Check the collector replication fixture against behavioral mutations in a disposable copy.

Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.
"""
import os
from pathlib import Path
import shutil
import subprocess
import tempfile
import unittest


ROOT = Path(__file__).resolve().parents[2]
PHP = os.environ.get("CACTI_TEST_PHP", "php")
FIXTURE = Path("tests/fixtures/Core/ReplicateUserPermissions.php")


@unittest.skipUnless(shutil.which(PHP), "PHP CLI required")
class ReplicationMutationsTest(unittest.TestCase):
    def test_replication_fixture_rejects_behavior_changes(self):
        cases = [
            ("failed read clears rows", "failed",
             "db_fetch_assoc('SELECT * FROM ' . $table);", "db_fetch_assoc('SELECT * FROM ' . $table) ?: [];",
             "Wrong collector writes or write order"),
            ("empty read skips replacement", "empty",
             "if (!is_array($data))", "if (empty($data))", "Wrong collector writes or write order"),
            ("failed read stops replication", "failed",
             "\n\t\t\t\tcontinue;", "\n\t\t\t\treturn;", "Wrong tables or read order"),
            ("all groups run for a selected class", "populated",
             "$class !== 'all' && $class !== $group", "false", "Wrong tables or read order"),
            ("table order reversed", "populated",
             "'plugin_hooks',\n\t\t\t'plugin_realms'", "'plugin_realms',\n\t\t\t'plugin_hooks'",
             "Wrong tables or read order"),
        ]
        # Mutant code must never contribute evidence to an enclosing coverage run.
        env = {name: value for name, value in os.environ.items()
               if name not in ("CACTI_COVERAGE_FILE", "CACTI_PR_RAW_COVERAGE", "CACTI_LIBRARY_COVERAGE")}
        with tempfile.TemporaryDirectory(prefix="cacti-replication-mutations-") as directory:
            root = Path(directory)
            for path in (FIXTURE, Path("tests/Helpers/SourceSlice.php"), Path("tests/Helpers/PhpSource.php"),
                         Path("tests/Helpers/FixtureCoverage.php")):
                (root / path).parent.mkdir(parents=True, exist_ok=True)
                shutil.copyfile(ROOT / path, root / path)
            target = root / "lib/poller.php"
            target.parent.mkdir()
            source = (ROOT / "lib/poller.php").read_text()
            target.write_text(source)

            def run(*args):
                return subprocess.run([PHP, str(root / FIXTURE), *args], env=env, capture_output=True,
                                      text=True, timeout=30)

            control = run()
            self.assertEqual(control.returncode, 0, control.stdout + control.stderr)
            start = source.index("function replicate_out_full_tables(")
            end = source.index("\n}", start)
            helper = source[start:end]
            for name, scenario, old, new, diagnostic in cases:
                with self.subTest(mutation=name):
                    self.assertEqual(helper.count(old), 1, "Mutation anchor must match once")
                    target.write_text(source[:start] + helper.replace(old, new) + source[end:])
                    result = run(scenario)
                    self.assertNotEqual(result.returncode, 0, "Mutation survived")
                    self.assertIn("RuntimeException: " + diagnostic, result.stdout + result.stderr)


if __name__ == "__main__":
    unittest.main()
