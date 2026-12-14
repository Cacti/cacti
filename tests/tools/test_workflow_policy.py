"""Exercise the workflow policy's credentialed checkout rule."""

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
PUBLISHER = ".github/workflows/released-dependency-audit.yml"
CONTRIBUTORS = ".github/workflows/update-contributors.yml"
BASELINES = ".github/workflows/security-baseline-refresh.yml"

sys.dont_write_bytecode = True
SPEC = importlib.util.spec_from_file_location("check_workflow_policy", SCRIPT)
assert SPEC and SPEC.loader
POLICY = importlib.util.module_from_spec(SPEC)
sys.modules[SPEC.name] = POLICY
SPEC.loader.exec_module(POLICY)


def run_policy(*workflows: str) -> tuple[int, str]:
    output = io.StringIO()
    argv = ["check-workflow-policy.py", "--workflows", *workflows]
    with mock.patch.object(sys, "argv", argv), contextlib.redirect_stdout(output):
        status = POLICY.main()
    return status, output.getvalue()


class WorkflowPolicyTest(unittest.TestCase):
    def test_native_windows_contracts_use_a_fixed_read_only_runner(self) -> None:
        status, output = run_policy(".github/workflows/pr-changed-coverage.yml")

        self.assertEqual(0, status, output)
        self.assertNotIn("windows-latest", POLICY.ALLOWED_RUNNERS)

    def test_publisher_passes_without_a_credentialed_checkout_allowance(self) -> None:
        # The publisher scopes its git credentials to the push step, so its
        # checkouts no longer need an entry in CHECKOUT_WRITE_WORKFLOWS.
        self.assertNotIn(PUBLISHER, POLICY.CHECKOUT_WRITE_WORKFLOWS)

        status, output = run_policy(PUBLISHER)

        self.assertEqual(0, status, output)

    def test_branch_pushing_automation_passes_without_a_credentialed_checkout_allowance(self) -> None:
        # These workflows scope their git credentials to the push step.
        self.assertEqual(set(), POLICY.CHECKOUT_WRITE_WORKFLOWS)

        status, output = run_policy(CONTRIBUTORS, BASELINES)

        self.assertEqual(0, status, output)

    def test_workflow_with_a_credentialed_checkout_is_rejected(self) -> None:
        source = (ROOT / CONTRIBUTORS).read_text(encoding="utf-8")
        credentialed = source.replace("persist-credentials: false", "persist-credentials: true")
        self.assertNotEqual(source, credentialed)

        with tempfile.TemporaryDirectory(dir=ROOT) as scratch:
            workflow = Path(scratch) / "credentialed.yml"
            workflow.write_text(credentialed, encoding="utf-8")
            relative = str(workflow.relative_to(ROOT))
            status, output = run_policy(relative)

        self.assertEqual(1, status)
        self.assertIn("read-only checkout must set persist-credentials: false", output)
        self.assertIn(f"{relative}:", output)


if __name__ == "__main__":
    unittest.main()
