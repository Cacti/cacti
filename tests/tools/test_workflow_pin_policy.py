"""Pin version comments, tag verification, concurrency and timeouts in the workflow policy.

Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.
"""
from __future__ import annotations

import contextlib
import importlib.util
import io
import sys
import tempfile
import unittest
from pathlib import Path
from unittest import mock

ROOT = Path(__file__).resolve().parents[2]
SCRIPT = ROOT / ".github/scripts/check-workflow-policy.py"
SHA = "3d3c42e5aac5ba805825da76410c181273ba90b1"
OTHER = "8fccf151e3ba8038c300f83b40c8fd1e94f9c5ce"

sys.dont_write_bytecode = True
SPEC = importlib.util.spec_from_file_location("check_workflow_policy_pins", SCRIPT)
assert SPEC and SPEC.loader
POLICY = importlib.util.module_from_spec(SPEC)
SPEC.loader.exec_module(POLICY)

WORKFLOW = """name: fixture
on:
  pull_request:
concurrency:
  group: fixture-${{{{ github.ref }}}}
  cancel-in-progress: true
permissions:
  contents: read
jobs:
  job:
    runs-on: ubuntu-24.04
    timeout-minutes: 5
    steps:
{steps}
"""


def checkout(comment: str = " # v7.0.1", sha: str = SHA) -> str:
    return (f"      - uses: actions/checkout@{sha}{comment}\n"
            "        with:\n"
            "          persist-credentials: false\n")


class PinPolicyTest(unittest.TestCase):
    def run_files(self, *contents: str, verify: bool = False) -> tuple[int, str]:
        with tempfile.TemporaryDirectory(dir=ROOT) as scratch:
            names = []
            for index, content in enumerate(contents):
                path = Path(scratch) / f"wf{index}.yml"
                path.write_text(content, encoding="utf-8")
                names.append(str(path.relative_to(ROOT)))
            argv = ["check-workflow-policy.py", "--workflows", *names]
            if verify:
                argv.append("--verify-tags")
            output = io.StringIO()
            with mock.patch.object(sys, "argv", argv), contextlib.redirect_stdout(output):
                status = POLICY.main()
        return status, output.getvalue()

    def test_commented_pin_passes(self) -> None:
        status, output = self.run_files(WORKFLOW.format(steps=checkout()))
        self.assertEqual(0, status, output)

    def test_missing_comment_fails(self) -> None:
        status, output = self.run_files(WORKFLOW.format(steps=checkout("")))
        self.assertEqual(1, status)
        self.assertIn("needs a '# vX[.Y[.Z]]' version comment: actions/checkout", output)

    def test_non_version_comment_fails(self) -> None:
        status, output = self.run_files(WORKFLOW.format(steps=checkout(" # latest")))
        self.assertEqual(1, status)
        self.assertIn("version comment", output)

    def test_tag_without_v_prefix_passes(self) -> None:
        status, output = self.run_files(WORKFLOW.format(steps=checkout(" # 2.40.0")))
        self.assertEqual(0, status, output)

    def test_disagreeing_comments_fail(self) -> None:
        status, output = self.run_files(WORKFLOW.format(steps=checkout(" # v7.0.1")),
                                        WORKFLOW.format(steps=checkout(" # v7.0.0")))
        self.assertEqual(1, status)
        self.assertIn(f"actions/checkout@{SHA}: version comments disagree", output)

    def test_same_tag_at_different_shas_is_not_a_disagreement(self) -> None:
        status, output = self.run_files(WORKFLOW.format(steps=checkout(" # v7.0.1") + checkout(" # v7.2.0", OTHER)))
        self.assertEqual(0, status, output)

    def test_verify_tags_accepts_the_pinned_commit(self) -> None:
        with mock.patch.object(POLICY, "ls_remote_tag", return_value={SHA}) as resolve:
            pins = {("actions/checkout", SHA): [("v7.0.1", "wf:1")], ("actions/checkout/sub", SHA): [("v7.0.1", "wf:2")]}
            violations: list[str] = []
            POLICY.verify_pin_tags(pins, violations, resolve=POLICY.ls_remote_tag)
        self.assertEqual([], violations)
        resolve.assert_called_once_with("actions/checkout", "v7.0.1")

    def test_verify_tags_rejects_a_moved_tag(self) -> None:
        violations: list[str] = []
        POLICY.verify_pin_tags({("actions/checkout", SHA): [("v7.0.1", "wf:1")]}, violations, resolve=lambda r, t: {OTHER})
        self.assertEqual(1, len(violations))
        self.assertIn(f"tag v7.0.1 is {OTHER}, not the pinned {SHA}", violations[0])

    def test_verify_tags_reports_a_missing_tag_and_errors(self) -> None:
        violations: list[str] = []
        POLICY.verify_pin_tags({("actions/checkout", SHA): [("v9.9.9", "wf:1")]}, violations, resolve=lambda r, t: set())
        self.assertIn("no such tag", violations[0])

        def broken(repository: str, tag: str) -> set[str]:
            raise RuntimeError("network down")
        violations = []
        POLICY.verify_pin_tags({("actions/checkout", SHA): [("v7.0.1", "wf:1")]}, violations, resolve=broken)
        self.assertIn("could not resolve actions/checkout tag v7.0.1: network down", violations[0])

    def test_verify_flag_runs_tag_resolution(self) -> None:
        with mock.patch.object(POLICY, "ls_remote_tag", return_value={OTHER}):
            status, output = self.run_files(WORKFLOW.format(steps=checkout()), verify=True)
        self.assertEqual(1, status)
        self.assertIn("not the pinned", output)

    def test_ls_remote_parses_peeled_and_unpeeled_tags(self) -> None:
        completed = mock.Mock(returncode=0, stdout=f"{OTHER}\trefs/tags/v1\n{SHA}\trefs/tags/v1^{{}}\n", stderr="")
        with mock.patch.object(POLICY.subprocess, "run", return_value=completed) as run:
            self.assertEqual({SHA, OTHER}, POLICY.ls_remote_tag("actions/checkout", "v1"))
        self.assertIn("https://github.com/actions/checkout.git", run.call_args.args[0])
        failed = mock.Mock(returncode=128, stdout="", stderr="fatal: repository not found")
        with mock.patch.object(POLICY.subprocess, "run", return_value=failed):
            with self.assertRaisesRegex(RuntimeError, "repository not found"):
                POLICY.ls_remote_tag("actions/missing", "v1")

    def test_missing_concurrency_fails(self) -> None:
        content = WORKFLOW.format(steps=checkout()).replace(
            "concurrency:\n  group: fixture-${{ github.ref }}\n  cancel-in-progress: true\n", "")
        status, output = self.run_files(content)
        self.assertEqual(1, status)
        self.assertIn("workflow must define a concurrency group", output)

    def test_job_level_concurrency_and_reusable_workflows_pass(self) -> None:
        job_level = WORKFLOW.format(steps=checkout()).replace(
            "concurrency:\n  group: fixture-${{ github.ref }}\n  cancel-in-progress: true\n", "").replace(
            "    timeout-minutes: 5\n", "    timeout-minutes: 5\n    concurrency: job-${{ github.ref }}\n")
        reusable = WORKFLOW.format(steps=checkout()).replace("on:\n  pull_request:\n", "on:\n  workflow_call:\n").replace(
            "concurrency:\n  group: fixture-${{ github.ref }}\n  cancel-in-progress: true\n", "")
        status, output = self.run_files(job_level, reusable)
        self.assertEqual(0, status, output)

    def test_missing_timeout_fails(self) -> None:
        content = WORKFLOW.format(steps=checkout()).replace("    timeout-minutes: 5\n", "")
        status, output = self.run_files(content)
        self.assertEqual(1, status)
        self.assertIn("job: job must define timeout-minutes", output)

    def test_repository_workflows_pass(self) -> None:
        output = io.StringIO()
        with mock.patch.object(sys, "argv", ["check-workflow-policy.py"]), contextlib.redirect_stdout(output):
            self.assertEqual(0, POLICY.main(), output.getvalue())


if __name__ == "__main__":
    unittest.main()
