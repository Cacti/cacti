#!/usr/bin/env python3
"""Enforce workflow hygiene policy for selected GitHub Actions workflows."""

from __future__ import annotations

import argparse
import re
import subprocess
import tempfile
from pathlib import Path

import yaml


PINNED_REF_RE = re.compile(r"^[0-9a-f]{40}$")
CURL_PIPE_RE = re.compile(r"curl\b[^\n|]*\|\s*(?:sudo\s+)?(?:/(?:usr/)?bin/)?(?:sh|bash)\b")
STRICT_LINE = "set -euo pipefail"
DEFAULT_WORKFLOW_GLOB = ".github/workflows/*"
DEFAULT_ACTION_GLOB = ".github/actions/**/action.y*ml"
ALLOWED_RUNNERS = {"ubuntu-24.04", "ubuntu-slim", "windows-2022"}
# Workflows allowed to keep checkout credentials. Empty: the automation that
# pushes a branch scopes its git credentials to the push step instead.
CHECKOUT_WRITE_WORKFLOWS: set[str] = set()
# A SHA-pinned action with its release tag as a trailing comment:
#   uses: owner/repo[/path]@<40 hex> # v1.2.3
USES_LINE_RE = re.compile(
    r"^\s*(?:-\s*)?uses:\s*['\"]?(?P<action>[A-Za-z0-9_.-]+/[A-Za-z0-9_./-]+)@(?P<sha>[0-9a-f]{40})['\"]?"
    r"(?:\s+#\s*(?P<comment>\S.*?))?\s*$"
)
VERSION_COMMENT_RE = re.compile(r"^v?\d+(?:\.\d+){0,2}$")


def parse_args() -> argparse.Namespace:
    parser = argparse.ArgumentParser()
    parser.add_argument(
        "--workflows",
        nargs="*",
        default=[],
        help="Explicit workflow file paths to validate (relative to repo root).",
    )
    parser.add_argument(
        "--verify-tags",
        action="store_true",
        help="Also resolve each pin's version comment with git ls-remote (needs network).",
    )
    return parser.parse_args()


def collect_pins(rel: str, text: str, pins: dict, violations: list[str]) -> None:
    """Record every SHA pin and require a version comment on each."""
    for number, line in enumerate(text.splitlines(), start=1):
        match = USES_LINE_RE.match(line)
        if not match:
            continue
        comment = (match["comment"] or "").strip()
        where = f"{rel}:{number}"
        if not VERSION_COMMENT_RE.fullmatch(comment):
            violations.append(f"{where}: SHA-pinned action needs a '# vX[.Y[.Z]]' version comment: {match['action']}")
            continue
        pins.setdefault((match["action"], match["sha"]), []).append((comment, where))


def check_pin_consistency(pins: dict, violations: list[str]) -> None:
    """Pins of the same action at the same SHA must name the same version."""
    for (action, sha), uses in sorted(pins.items()):
        comments = sorted({comment for comment, _ in uses})
        if len(comments) > 1:
            where = ", ".join(f"{loc} ({comment})" for comment, loc in uses)
            violations.append(f"{action}@{sha}: version comments disagree: {where}")


def repository_of(action: str) -> str:
    return "/".join(action.split("/")[:2])


def ls_remote_tag(repository: str, tag: str) -> set[str]:
    """Return the commits refs/tags/<tag> names, peeled and unpeeled."""
    result = subprocess.run(
        ["git", "ls-remote", f"https://github.com/{repository}.git", f"refs/tags/{tag}", f"refs/tags/{tag}^{{}}"],
        capture_output=True,
        text=True,
        timeout=60,
        check=False,
        # Outside any checkout, so a worktree or missing .git cannot interfere.
        cwd=tempfile.gettempdir(),
    )
    if result.returncode != 0:
        raise RuntimeError(result.stderr.strip() or f"git ls-remote exited {result.returncode}")
    return {line.split()[0] for line in result.stdout.splitlines() if line.strip()}


def verify_pin_tags(pins: dict, violations: list[str], resolve=None) -> None:
    """Check that each version comment's tag points at the pinned SHA."""
    resolve = resolve or ls_remote_tag
    resolved: dict = {}
    for (action, sha), uses in sorted(pins.items()):
        comment, where = uses[0]
        repository = repository_of(action)
        key = (repository, comment)
        if key not in resolved:
            try:
                resolved[key] = resolve(repository, comment)
            except Exception as exc:  # network or missing repository
                resolved[key] = exc
        commits = resolved[key]
        if isinstance(commits, Exception):
            violations.append(f"{where}: could not resolve {repository} tag {comment}: {commits}")
            continue
        if sha not in commits:
            found = ", ".join(sorted(commits)) or "no such tag"
            violations.append(f"{where}: {repository} tag {comment} is {found}, not the pinned {sha}")


def check_concurrency(rel: str, doc: dict, events: object, violations: list[str]) -> None:
    """Every triggered workflow needs a concurrency group, at the top or on each job."""
    names = set(events) if isinstance(events, (dict, list)) else {events}
    if names <= {"workflow_call"}:
        return  # the caller's group applies
    if "concurrency" in doc:
        return
    jobs = doc.get("jobs", {})
    if isinstance(jobs, dict) and jobs and all(isinstance(job, dict) and "concurrency" in job for job in jobs.values()):
        return
    violations.append(f"{rel}: workflow must define a concurrency group")


def normalize_steps(job: dict) -> list[dict]:
    steps = job.get("steps")
    return steps if isinstance(steps, list) else []


def check_uses(path: str, step_name: str, uses_value: str, violations: list[str]) -> None:
    # Local composite actions (./...) ship in-repo and need no pin.
    if uses_value.startswith("./"):
        return

    # Container actions must be pinned to an immutable @sha256: digest, not a tag.
    if uses_value.startswith("docker://"):
        if "@sha256:" not in uses_value:
            violations.append(f"{path}:{step_name}: docker:// reference must be pinned by @sha256 digest: {uses_value}")
        return

    if "@" not in uses_value:
        violations.append(f"{path}:{step_name}: uses reference is missing @ref: {uses_value}")
        return

    ref = uses_value.split("@", 1)[1]
    if not PINNED_REF_RE.fullmatch(ref):
        violations.append(f"{path}:{step_name}: action ref must be a pinned SHA: {uses_value}")


def check_run(path: str, step_name: str, run_value: str, violations: list[str]) -> None:
    lines = [ln.strip() for ln in run_value.splitlines() if ln.strip()]
    if not lines:
        return

    if len(run_value.splitlines()) > 1 and lines[0] != STRICT_LINE:
        violations.append(f"{path}:{step_name}: multiline run must start with '{STRICT_LINE}'")

    if CURL_PIPE_RE.search(run_value):
        violations.append(f"{path}:{step_name}: curl|sh is disallowed")


def check_container_image(path: str, location: str, image: object, violations: list[str]) -> None:
    if not isinstance(image, str):
        return
    if "@sha256:" not in image:
        violations.append(f"{path}:{location}: container image must be pinned by digest: {image}")


def resolve_workflow_files(root: Path, explicit_paths: list[str]) -> list[Path]:
    if explicit_paths:
        files: list[Path] = []
        for rel in explicit_paths:
            path = (root / rel).resolve()
            if not path.is_file():
                print(f"Error: Workflow file not found: {rel}")
                raise SystemExit(1)
            files.append(path)
        return sorted(files)
    candidates = [
        *root.glob(DEFAULT_WORKFLOW_GLOB),
        *root.glob(DEFAULT_ACTION_GLOB),
    ]
    return sorted(path for path in candidates if path.suffix in (".yml", ".yaml"))


def check_step(
    rel: str, step_name: str, step: dict, violations: list[str], checkout: bool = False, privileged_pr: bool = False
) -> None:
    uses_value = step.get("uses")
    if isinstance(uses_value, str):
        check_uses(rel, step_name, uses_value.strip(), violations)
        if checkout:
            check_checkout(rel, step_name, step, uses_value, violations, privileged_pr)
    run_value = step.get("run")
    if isinstance(run_value, str):
        check_run(rel, step_name, run_value, violations)


def check_checkout(
    rel: str, step_name: str, step: dict, uses_value: str, violations: list[str], privileged_pr: bool = False
) -> None:
    if not uses_value.startswith("actions/checkout@"):
        return
    checkout_with = step.get("with")
    persisted = checkout_with.get("persist-credentials") if isinstance(checkout_with, dict) else None
    if rel not in CHECKOUT_WRITE_WORKFLOWS and persisted is not False:
        violations.append(f"{rel}:{step_name}: read-only checkout must set persist-credentials: false")
    # A narrow lint: it checks only actions/checkout refs. A run: step that
    # checks out or executes head content (git checkout of the head SHA,
    # gh pr checkout, a fetched script) still passes, so review those steps
    # by hand.
    if privileged_pr:
        checkout_with = step.get("with", {})
        ref = str(checkout_with.get("ref", "")).replace(" ", "")
        repository = checkout_with.get("repository")
        trusted_refs = {"${{github.sha}}", "${{github.event.pull_request.base.sha}}"}
        if repository is not None or ref not in trusted_refs:
            violations.append(
                f"{rel}:{step_name}: privileged PR checkout must use the current repository's trusted base SHA"
            )


def check_job_images(rel: str, job_name: str, job: dict, violations: list[str]) -> None:
    container = job.get("container")
    if isinstance(container, str):
        check_container_image(rel, f"{job_name}.container", container, violations)
    elif isinstance(container, dict):
        check_container_image(rel, f"{job_name}.container", container.get("image"), violations)
    services = job.get("services")
    if isinstance(services, dict):
        for service_name, service in services.items():
            if isinstance(service, dict):
                check_container_image(rel, f"{job_name}.services.{service_name}", service.get("image"), violations)


def check_job(rel: str, job_name: str, job: dict, violations: list[str], privileged_pr: bool = False) -> None:
    if "uses" not in job:
        runner = job.get("runs-on")
        if runner not in ALLOWED_RUNNERS:
            violations.append(f"{rel}:{job_name}: runs-on must use a fixed approved image: {runner}")
        if "timeout-minutes" not in job:
            violations.append(f"{rel}:{job_name}: job must define timeout-minutes")
    check_job_images(rel, job_name, job, violations)
    # Reusable-workflow calls live at the job level (jobs.<id>.uses) and
    # must be pinned just like step actions.
    job_uses = job.get("uses")
    if isinstance(job_uses, str):
        check_uses(rel, f"{job_name} (job)", job_uses.strip(), violations)
    for idx, step in enumerate(normalize_steps(job), start=1):
        if isinstance(step, dict):
            step_name = str(step.get("name", f"{job_name}.step{idx}"))
            check_step(rel, step_name, step, violations, checkout=True, privileged_pr=privileged_pr)


def check_composite(rel: str, doc: object, violations: list[str]) -> None:
    runs = doc.get("runs", {}) if isinstance(doc, dict) else {}
    action_steps = runs.get("steps", []) if isinstance(runs, dict) else []
    for idx, step in enumerate(action_steps, start=1):
        if isinstance(step, dict):
            step_name = str(step.get("name", f"action.step{idx}"))
            check_step(rel, step_name, step, violations)


def check_document(rel: str, doc: object, violations: list[str]) -> None:
    if rel.startswith(".github/actions/"):
        check_composite(rel, doc, violations)
        return
    jobs = doc.get("jobs", {}) if isinstance(doc, dict) else {}
    # PyYAML's YAML 1.1 loader reads the unquoted `on` key as True.
    events = doc.get("on", doc.get(True, {})) if isinstance(doc, dict) else {}
    privileged_pr = (
        events == "pull_request_target" or isinstance(events, (dict, list)) and "pull_request_target" in events
    )
    if isinstance(doc, dict):
        check_concurrency(rel, doc, events, violations)
    if isinstance(jobs, dict):
        for job_name, job in jobs.items():
            if isinstance(job, dict):
                check_job(rel, job_name, job, violations, privileged_pr)


def main() -> int:
    args = parse_args()
    root = Path(__file__).resolve().parents[2]
    workflow_files = resolve_workflow_files(root, args.workflows)
    violations: list[str] = []
    if not workflow_files:
        print("No workflow files found to validate.")
        return 0
    pins: dict = {}
    for wf in workflow_files:
        rel = str(wf.relative_to(root))
        text = wf.read_text(encoding="utf-8")
        try:
            doc = yaml.safe_load(text)
        except Exception as exc:  # pragma: no cover
            violations.append(f"{rel}: failed to parse YAML: {exc}")
            continue
        check_document(rel, doc, violations)
        collect_pins(rel, text, pins, violations)
    check_pin_consistency(pins, violations)
    if args.verify_tags:
        verify_pin_tags(pins, violations)

    if violations:
        print("Workflow policy violations:")
        for violation in violations:
            print(f"- {violation}")
        return 1

    print("Workflow policy checks passed.")
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
