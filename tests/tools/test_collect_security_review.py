#!/usr/bin/env python3
"""Regression coverage for reading hostile PR content without executing it."""

import importlib.util
import io
import json
import os
from pathlib import Path
import subprocess
import sys
import tempfile
import time
import unittest
from unittest import mock
from unittest.mock import patch

SCRIPT = Path(__file__).resolve().parents[2] / ".github/scripts/collect_security_review.py"
SPEC = importlib.util.spec_from_file_location("collector", SCRIPT)
collector = importlib.util.module_from_spec(SPEC)
SPEC.loader.exec_module(collector)
COLLECT = collector


class CollectionTests(unittest.TestCase):
    def test_head_scripts_and_symlinks_are_data(self):
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            def git(*args):
                return subprocess.check_output(["git", *args], cwd=root).decode().strip()
            git("init", "-q")
            git("config", "user.email", "test@example.invalid")
            git("config", "user.name", "Test")
            git("config", "commit.gpgsign", "false")
            (root / "lib").mkdir()
            (root / "lib/auth.php").write_text("<?php // trusted base\n")
            (root / ".gitattributes").write_text("*.php diff=unsafe\n")
            git("config", "diff.unsafe.command", f"touch {root / 'executed'}")
            git("config", "diff.unsafe.textconv", f"touch {root / 'executed'}")
            git("add", ".")
            git("-c", "commit.gpgsign=false", "commit", "-qm", "base")
            base = git("rev-parse", "HEAD")
            marker = root / "executed"
            (root / "head.py").write_text(f"open({str(marker)!r}, 'w').write('unsafe')\n")
            (root / "lib/auth.php").write_text("<?php system($_GET['command']);\n")
            (root / "-option\nname.php").write_text("<?php exec($_POST['input']);\n")
            (root / "linked.php").symlink_to("/nonexistent/private/secret")
            git("add", ".")
            git("-c", "commit.gpgsign=false", "commit", "-qm", "head")
            head = git("rev-parse", "HEAD")
            git("checkout", "-q", base)
            previous = Path.cwd()
            try:
                os.chdir(root)
                collector.collect(base, head, root / "output")
            finally:
                os.chdir(previous)
            self.assertFalse(marker.exists())
            self.assertFalse((root / "head.py").exists())
            self.assertIn("system($_GET", (root / "output/pr.diff").read_text())
            self.assertIn("-option\\nname.php", (root / "output/grep_hits.txt").read_text())
            hotspots = (root / "output/hotspot_contents.txt").read_text()
            self.assertIn("trusted base", hotspots)
            self.assertNotIn("system($_GET", hotspots)

    def test_every_hotspot_exists_on_this_branch(self):
        repository = SCRIPT.parents[2]
        missing = [name for name in collector.HOTSPOTS if not (repository / name).is_file()]
        self.assertEqual(missing, [])

    def test_missing_hotspot_is_reported(self):
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            base = "a" * 40
            with patch.object(collector, "git", return_value=b""), \
                    patch.object(collector, "git_output", return_value=(b"", 0)), \
                    patch.object(collector, "HOTSPOTS", ("absent.php",)), \
                    patch("builtins.print") as printed:
                previous = Path.cwd()
                try:
                    os.chdir(root)
                    collector.collect(base, base, root / "output")
                finally:
                    os.chdir(previous)
            messages = " ".join(str(call.args[0]) for call in printed.call_args_list)
            self.assertIn("::warning::Security review hotspot absent.php is missing", messages)

    def test_rejects_revision_option_injection(self):
        with patch.object(collector, "git") as git:
            with self.assertRaises(ValueError):
                collector.collect("--output=/tmp/executed", "a" * 40, Path("/tmp"))
            git.assert_not_called()

    def test_excessive_input_is_truncated_with_a_marker(self):
        result = subprocess.CompletedProcess([], 0, stdout=b"x" * 11, stderr=b"")
        with patch.object(collector, "MAX_BYTES", 10), patch.object(collector.subprocess, "run", return_value=result):
            output = collector.git("show", "a" * 40)
        self.assertTrue(output.startswith(b"x" * 10))
        self.assertIn(b"[... truncated ...]", output)

    def test_over_limit_output_is_counted(self):
        result = subprocess.CompletedProcess([], 0, stdout=b"x" * 15, stderr=b"")
        with patch.object(collector, "MAX_BYTES", 10), patch.object(collector.subprocess, "run", return_value=result):
            output, omitted = collector.git_output("diff")
        self.assertEqual(omitted, 5)
        self.assertTrue(output.startswith(b"x" * 10))

    def test_numstat_entries(self):
        numstat = b"1\t0\ta.php\0-\t-\tb.php\0-\t-\t\0old.txt\0new.php\0"
        self.assertEqual(collector.numstat_entries(numstat), [("a.php", False), ("b.php", True), ("new.php", True)])

    def test_assets_are_excluded_only_when_binary_and_never_cover_other_paths(self):
        with tempfile.TemporaryDirectory() as tmp:
            repo, out = Path(tmp) / "repo", Path(tmp) / "out"
            repo.mkdir()
            git = ["git", "-C", str(repo), "-c", "user.name=t", "-c", "user.email=t@example.invalid",
                   "-c", "commit.gpgsign=false", "-c", "core.hooksPath=/dev/null"]
            subprocess.run([*git, "init", "-q"], check=True)
            (repo / "logo.png").write_bytes(b"\x89PNG\x00base")
            (repo / "icon.png").write_bytes(b"\x89PNG\x00base")
            subprocess.run([*git, "add", "."], check=True)
            subprocess.run([*git, "commit", "-qm", "base"], check=True)
            base = subprocess.run([*git, "rev-parse", "HEAD"], check=True, capture_output=True, text=True).stdout.strip()
            # logo.png becomes a directory: excluding it would hide logo.png/evil.js.
            (repo / "logo.png").unlink()
            (repo / "logo.png").mkdir()
            (repo / "logo.png" / "evil.js").write_text("fetch('/steal')\n")
            (repo / "icon.png").write_bytes(b"\x89PNG\x00changed")
            (repo / "notes.png").write_text("plain text named like an image\n")
            (repo / "link.png").symlink_to("target-of-link")
            (repo / "shell.gif").write_bytes(b"GIF89a\x00<?php system($_GET['c']);")
            (repo / "bundle.zip").write_bytes(b"PK\x03\x04\x00\x00")
            subprocess.run([*git, "add", "-A"], check=True)
            subprocess.run([*git, "commit", "-qm", "head"], check=True)
            head = subprocess.run([*git, "rev-parse", "HEAD"], check=True, capture_output=True, text=True).stdout.strip()
            subprocess.run([*git, "checkout", "-q", base], check=True)
            previous = os.getcwd()
            os.chdir(repo)
            try:
                with mock.patch.dict(os.environ, {"SECURITY_REVIEW_HOTSPOTS": ""}), \
                        mock.patch("sys.stdout", new_callable=io.StringIO):
                    COLLECT.collect(base, head, out)
            finally:
                os.chdir(previous)
            diff = (out / "pr.diff").read_bytes()
            for shown in (b"+++ b/logo.png/evil.js", b"+fetch('/steal')", b"+plain text named like an image",
                          b"+++ b/link.png", b"+target-of-link"):
                with self.subTest(shown=shown):
                    self.assertIn(shown, diff)
            self.assertNotIn(b"+++ b/icon.png", diff)
            self.assertNotIn(b"+++ b/shell.gif", diff)
            self.assertEqual({"omitted_bytes": 0, "unscanned_files": 0, "binary_sources": ["logo.png"],
                              "hidden_paths": [], "suspicious_assets": ["shell.gif"], "archives": ["bundle.zip"]},
                             json.loads((out / "collection.json").read_text()))

    def test_classify_binary(self):
        changed = [("logo.png", True), ("logo.png/evil.js", False), ("a.png", True), ("b.php", True), ("c.png", False)]
        self.assertEqual((["a.png"], ["logo.png", "b.php"]), COLLECT.classify_binary(changed))

    def test_source_with_a_nul_byte_is_shown_and_flagged(self):
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)

            def git(*args):
                return subprocess.check_output(["git", "-c", "core.hooksPath=/dev/null", *args], cwd=root).decode().strip()
            git("init", "-q")
            git("config", "user.email", "test@example.invalid")
            git("config", "user.name", "Test")
            git("config", "commit.gpgsign", "false")
            git("commit", "-q", "--allow-empty", "-m", "base")
            base = git("rev-parse", "HEAD")
            (root / "page.php").write_bytes(b"<?php\x00\nsystem($_GET['c']);\n")
            (root / "logo.png").write_bytes(b"\x89PNG\x00\x01hidden")
            git("add", ".")
            git("commit", "-qm", "head")
            head = git("rev-parse", "HEAD")
            git("checkout", "-q", base)
            previous = Path.cwd()
            try:
                os.chdir(root)
                with patch.object(collector, "HOTSPOTS", ()), patch("builtins.print") as printed:
                    collector.collect(base, head, root / "output")
            finally:
                os.chdir(previous)
            diff = (root / "output/pr.diff").read_bytes()
            self.assertIn(b"+system($_GET['c']);", diff)
            self.assertIn(b"--- /dev/null\n+++ b/page.php", diff)
            self.assertNotIn(b"Binary files", diff)
            self.assertNotIn(b"hidden", diff)
            self.assertIn(b"not shown: 'logo.png'", diff)
            status = json.loads((root / "output/collection.json").read_text())
            self.assertEqual(status["binary_sources"], ["page.php"])
            self.assertEqual(status["suspicious_assets"], [])
            messages = " ".join(str(call.args[0]) for call in printed.call_args_list)
            self.assertIn("binary_sources=1", messages)

    def test_sources_over_the_limit_are_counted_as_unscanned(self):
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            names = b"a.php\0b.php\0c.php\0"

            def fake_git(*args):
                if args[0] == "show":
                    return b"<?php echo $x;\n" * 2
                return names if "--diff-filter=ACMRT" in args else b""
            with patch.object(collector, "git", side_effect=fake_git), \
                    patch.object(collector, "git_output", return_value=(b"", 0)), \
                    patch.object(collector, "MAX_BYTES", 40), \
                    patch.object(collector, "HOTSPOTS", ()), patch("builtins.print"):
                collector.collect("a" * 40, "b" * 40, root / "output")
            status = json.loads((root / "output/collection.json").read_text())
            self.assertEqual(status["unscanned_files"], 2)
            self.assertIn("remaining files not scanned", (root / "output/grep_hits.txt").read_text())

    def test_pathological_line_is_bounded(self):
        # Repeated opening tokens made the SQL concatenation regex quadratic.
        source = (b'"SELECT ' * 200_000) + b"\n"
        started = time.monotonic()
        hits = collector.match_lines("lib/hostile.php", source)
        self.assertLess(time.monotonic() - started, 5)
        self.assertTrue(all(len(hit) < collector.MAX_LINE + 200 for hit in hits))

    def test_policy_rejects_privileged_head_checkout(self):
        repository = SCRIPT.parents[2]
        workflow = (repository / ".github/workflows/security-review.yml").read_text()
        policy = (repository / ".github/scripts/check-workflow-policy.py").read_text()
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            scripts = root / ".github/scripts"
            scripts.mkdir(parents=True)
            (scripts / "check-workflow-policy.py").write_text(policy)
            workflows = root / ".github/workflows"
            workflows.mkdir()
            path = workflows / "security-review.yml"
            command = [sys.executable, str(scripts / "check-workflow-policy.py"),
                       "--workflows", ".github/workflows/security-review.yml"]
            path.write_text(workflow)
            self.assertEqual(subprocess.run(command, capture_output=True).returncode, 0)
            path.write_text(workflow.replace(
                "ref: ${{ github.sha }}",
                "ref: ${{ github.event.pull_request.head.sha }}",
            ))
            result = subprocess.run(command, capture_output=True, text=True)
            self.assertEqual(result.returncode, 1)
            self.assertIn("trusted base SHA", result.stdout)


if __name__ == "__main__":
    unittest.main()
