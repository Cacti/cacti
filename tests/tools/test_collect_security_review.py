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


PNG = b"\x89PNG\r\n\x1a\n\x00\x00\x00\rIHDR" + bytes(range(32))
NO_GAPS = {"omitted_bytes": 0, "unscanned_files": 0, "binary_sources": [], "hidden_paths": [], "archives": []}


def collect_change(tmp: str, base, change):
    """Commit base(repo) then change(repo), collect from the base checkout and
    return the diff bytes and the parsed collection.json."""
    repo, out = Path(tmp) / "repo", Path(tmp) / "out"
    repo.mkdir()
    git = ["git", "-C", str(repo), "-c", "user.name=t", "-c", "user.email=t@example.invalid",
           "-c", "commit.gpgsign=false", "-c", "core.hooksPath=/dev/null"]

    def commit(message: str) -> str:
        subprocess.run([*git, "add", "-A"], check=True)
        subprocess.run([*git, "commit", "-q", "--allow-empty", "-m", message], check=True)
        return subprocess.run([*git, "rev-parse", "HEAD"], check=True, capture_output=True, text=True).stdout.strip()

    subprocess.run([*git, "init", "-q"], check=True)
    base(repo)
    first = commit("base")
    change(repo)
    second = commit("head")
    subprocess.run([*git, "checkout", "-q", first], check=True)
    previous = os.getcwd()
    os.chdir(repo)
    try:
        with mock.patch.dict(os.environ, {"SECURITY_REVIEW_HOTSPOTS": ""}), \
                mock.patch("sys.stdout", new_callable=io.StringIO):
            COLLECT.collect(first, second, out)
    finally:
        os.chdir(previous)
    return (out / "pr.diff").read_bytes(), json.loads((out / "collection.json").read_text())


def nothing(repo: Path) -> None:
    """A commit that changes no files."""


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

    def test_source_with_a_nul_byte_is_shown_and_flagged(self) -> None:
        def change(repo):
            (repo / "page.php").write_bytes(b"<?php\x00\nsystem($_GET['c']);\n")
        with tempfile.TemporaryDirectory() as tmp:
            diff, status = collect_change(tmp, nothing, change)
        self.assertIn(b"+system($_GET['c']);", diff)
        self.assertIn(b"--- /dev/null\n+++ b/page.php", diff)
        self.assertNotIn(b"Binary files", diff)
        self.assertEqual({**NO_GAPS, "binary_sources": ["page.php"]}, status)

    def test_php_marked_binary_by_gitattributes_is_shown(self) -> None:
        def base(repo):
            (repo / ".gitattributes").write_text("*.php binary\n")
        def change(repo):
            (repo / "page.php").write_text("<?php\nsystem($_GET['c']);\n")
        with tempfile.TemporaryDirectory() as tmp:
            diff, status = collect_change(tmp, base, change)
        self.assertIn(b"+system($_GET['c']);", diff)
        self.assertNotIn(b"Binary files", diff)
        self.assertEqual(["page.php"], status["binary_sources"])

    def test_real_assets_are_excluded_and_archives_recorded(self) -> None:
        def change(repo):
            (repo / "logo.png").write_bytes(PNG)
            (repo / "bundle.zip").write_bytes(b"PK\x03\x04\x00\x00compressed")
        with tempfile.TemporaryDirectory() as tmp:
            diff, status = collect_change(tmp, nothing, change)
        self.assertNotIn(b"+++ b/logo.png", diff)
        self.assertNotIn(b"IHDR", diff)
        self.assertIn(b"not shown: 'bundle.zip', 'logo.png'", diff)
        self.assertEqual({**NO_GAPS, "archives": ["bundle.zip"]}, status)

    def test_png_replaced_by_a_symlink_or_text_is_shown(self) -> None:
        def base(repo):
            (repo / "a.png").write_bytes(PNG)
            (repo / "b.png").write_bytes(PNG)
        def change(repo):
            (repo / "a.png").unlink()
            (repo / "a.png").symlink_to("target-of-link")
            (repo / "b.png").write_text("plain text named like an image\n")
        with tempfile.TemporaryDirectory() as tmp:
            diff, status = collect_change(tmp, base, change)
        self.assertIn(b"+target-of-link", diff)
        self.assertIn(b"+plain text named like an image", diff)
        self.assertNotIn(b"not shown", diff)
        self.assertEqual([], status["hidden_paths"])

    def test_gif_with_a_short_open_tag_is_shown(self) -> None:
        def change(repo):
            (repo / "x.gif").write_bytes(b"GIF89a\x00\x00<? system($_GET['c']); ?>")
        with tempfile.TemporaryDirectory() as tmp:
            diff, status = collect_change(tmp, nothing, change)
        self.assertIn(b"+++ b/x.gif", diff)
        self.assertIn(b"<? system($_GET['c']);", diff)
        self.assertEqual(["x.gif"], status["binary_sources"])

    def test_excluded_name_never_covers_a_descendant(self) -> None:
        def base(repo):
            (repo / "logo.png").write_bytes(PNG)
        def change(repo):
            (repo / "logo.png").unlink()
            (repo / "logo.png").mkdir()
            (repo / "logo.png" / "evil.js").write_text("fetch('/steal')\n")
        with tempfile.TemporaryDirectory() as tmp:
            diff, status = collect_change(tmp, base, change)
        self.assertIn(b"+++ b/logo.png/evil.js", diff)
        self.assertIn(b"+fetch('/steal')", diff)
        self.assertEqual([], status["hidden_paths"])

    def test_asset_rule(self) -> None:
        self.assertTrue(COLLECT.is_asset_blob("a.PNG", PNG))
        self.assertTrue(COLLECT.is_asset_blob("a.png", PNG + b'<?xpacket begin="" ?><?XML version="1.0"?>'))
        for name, blob in (("a.png", PNG.replace(b"\x00", b"\x01")), ("a.png", b"GIF89a\x00"),
                           ("a.webp", b"RIFF\x00\x00\x00\x00WEBP"), ("a.png", PNG + b"<?xmlfoo"),
                           ("a.png", PNG + b"<?= $x ?>"), ("a.png", PNG + b"<?PHP")):
            with self.subTest(name=name, blob=blob[-12:]):
                self.assertFalse(COLLECT.is_asset_blob(name, blob))
        entries = [("logo.png", "100644", "1", "A"), ("logo.png/x.js", "100644", "2", "A"),
                   ("link.png", "120000", "3", "A"), ("kind.png", "100644", "4", "T"),
                   ("gone.png", "000000", "5", "D"), ("ok.png", "100755", "6", "M"), ("big.png", "100644", "7", "A")]
        blobs = {"6": (PNG, 0), "7": (PNG, 1)}
        self.assertEqual(["ok.png"], COLLECT.excluded_assets(entries, lambda blob: blobs.get(blob, (PNG, 0))))

    def test_raw_and_numstat_entries(self) -> None:
        raw = (b":000000 100644 " + b"0" * 40 + b" " + b"a" * 40 + b" A\0new.png\0"
               b":100644 120000 " + b"b" * 40 + b" " + b"c" * 40 + b" T\0link.png\0")
        self.assertEqual([("new.png", "100644", "a" * 40, "A"), ("link.png", "120000", "c" * 40, "T")],
                         COLLECT.raw_entries(raw))
        numstat = b"1\t0\ta.php\0-\t-\tb.php\0-\t-\t\0old.txt\0new.php\0"
        self.assertEqual([("a.php", False), ("b.php", True), ("new.php", True)], COLLECT.numstat_entries(numstat))


if __name__ == "__main__":
    unittest.main()
