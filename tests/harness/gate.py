#!/usr/bin/env python3
"""Run the release gate suites named in a manifest and report one verdict."""

from __future__ import annotations

import argparse
import html
import json
import os
import re
import signal
import subprocess
import sys
import time
from datetime import datetime, timezone
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]
MANIFEST = Path(__file__).resolve().with_name("manifest.json")
RESULTS = Path(__file__).resolve().with_name("results")

PROFILES = ("nightly", "release")
TIERS = (
    "static", "unit", "bdd", "integration", "mutation",
    "configuration", "ui", "upgrade", "load", "scale",
)
# Hosts beyond the machine running the gate. A suite that needs one is opt-in,
# so the gate stays complete on a GitHub runner or a laptop alone.
EXTRA_HOSTS = ("droplet",)
ID_RE = re.compile(r"[a-z0-9][a-z0-9-]*")

PASS, FAIL, INCOMPLETE = "pass", "fail", "incomplete"
# argparse exits 2 on bad arguments, so an incomplete run needs a code of its own.
EXIT_CODES = {PASS: 0, FAIL: 1, INCOMPLETE: 3}
USAGE_ERROR = 2
FAIL_EXIT = EXIT_CODES[FAIL]
# How long a stopped suite gets to remove what it started, such as containers.
STOP_GRACE_SECONDS = 60
NOT_RUN = "not_run"
BROKEN = {"failed", "timeout", "error"}


class ManifestError(ValueError):
    """The manifest cannot be trusted to describe the gate."""


def suite_problems(index: int, suite: object, seen: set[str]) -> list[str]:
    if not isinstance(suite, dict):
        return [f"suite {index}: must be an object"]

    name = suite.get("id")
    where = f"suite {name!r}" if isinstance(name, str) else f"suite {index}"
    problems = []

    # The id names the log file, so it must not carry a path.
    if not isinstance(name, str) or not ID_RE.fullmatch(name):
        problems.append(f"{where}: id must match {ID_RE.pattern}")
    elif name in seen:
        problems.append(f"{where}: duplicate id {name!r}")
    else:
        seen.add(name)

    if suite.get("tier") not in TIERS:
        problems.append(f"{where}: unknown tier {suite.get('tier')!r}")

    if not isinstance(suite.get("title"), str) or not suite.get("title"):
        problems.append(f"{where}: title must be a non-empty string")

    # An argument list keeps the manifest from depending on a shell's quoting.
    command = suite.get("command")
    if not isinstance(command, list) or not command or not all(isinstance(a, str) and a for a in command):
        problems.append(f"{where}: command must be a non-empty list of strings")

    profiles = suite.get("profiles")
    if not isinstance(profiles, list) or not profiles:
        problems.append(f"{where}: profiles must be a non-empty list")
    else:
        problems.extend(
            f"{where}: unknown profile {profile!r}" for profile in profiles if profile not in PROFILES
        )

    requires = suite.get("requires", [])
    if not isinstance(requires, list):
        problems.append(f"{where}: requires must be a list")
    else:
        problems.extend(
            f"{where}: unknown requirement {need!r}" for need in requires if need not in EXTRA_HOSTS
        )

    if not isinstance(suite.get("blocking"), bool):
        problems.append(f"{where}: blocking must be true or false")

    timeout = suite.get("timeout_minutes")
    if isinstance(timeout, bool) or not isinstance(timeout, (int, float)) or timeout <= 0:
        problems.append(f"{where}: timeout_minutes must be a positive number")

    return problems


def load_manifest(path: Path) -> list[dict]:
    try:
        document = json.loads(path.read_text(encoding="utf-8"))
    except (OSError, ValueError) as exc:
        raise ManifestError(f"{path}: {exc}") from exc

    suites = document.get("suites") if isinstance(document, dict) else None
    if not isinstance(suites, list) or not suites:
        raise ManifestError(f"{path}: suites must be a non-empty list")

    seen: set[str] = set()
    problems = [p for index, suite in enumerate(suites) for p in suite_problems(index, suite, seen)]
    if problems:
        raise ManifestError("\n".join(problems))

    return suites


def git_ref(root: Path) -> dict:
    def git(*args: str) -> str | None:
        try:
            done = subprocess.run(["git", *args], cwd=root, capture_output=True, text=True, check=False)
        except OSError:
            return None
        return done.stdout if done.returncode == 0 else None

    sha = git("rev-parse", "--verify", "HEAD")
    status = git("status", "--porcelain")

    # An unreadable status counts as dirty: the tree cannot be shown to match the commit.
    return {"sha": sha.strip() if sha else None, "dirty": status is None or bool(status.strip())}


def run_suite(suite: dict, root: Path, log_path: Path) -> dict:
    started = time.monotonic()
    exit_code = None

    with log_path.open("wb") as log:
        try:
            # A session of its own lets a timeout kill the tools the suite started as well.
            process = subprocess.Popen(
                suite["command"], cwd=root, stdin=subprocess.DEVNULL,
                stdout=log, stderr=subprocess.STDOUT, start_new_session=True,
            )
        except (OSError, ValueError) as exc:
            log.write(f"could not start {suite['command'][0]!r}: {exc}\n".encode())
            status = "error"
        else:
            try:
                exit_code = process.wait(timeout=suite["timeout_minutes"] * 60)
                status = "passed" if exit_code == 0 else "failed"
            except subprocess.TimeoutExpired:
                status = "timeout"
            finally:
                # Also reached when the gate itself is interrupted. The group id is
                # only safe to signal while its leader has not been reaped.
                if process.poll() is None:
                    stop(process)

    return {
        "status": status,
        "exit_code": exit_code,
        "duration_seconds": round(time.monotonic() - started, 1),
        "log": log_path.name,
    }


def stop(process: subprocess.Popen) -> None:
    # Ask first: a suite's cleanup handler cannot run once it is killed outright.
    # A second request to stop the gate must not cut the grace period short and
    # leave the suite running.
    previous = signal.signal(signal.SIGTERM, signal.SIG_IGN)
    try:
        os.killpg(process.pid, signal.SIGTERM)
        try:
            process.wait(timeout=STOP_GRACE_SECONDS)
        except subprocess.TimeoutExpired:
            os.killpg(process.pid, signal.SIGKILL)
            process.wait()
    finally:
        signal.signal(signal.SIGTERM, previous)


def uncovered_tiers(results: list[dict]) -> list[str]:
    covered = {r["tier"] for r in results if r["blocking"] and r["status"] != NOT_RUN}
    return [tier for tier in TIERS if tier not in covered]


def decide(profile: str, results: list[dict], filtered: bool) -> str:
    if any(r["blocking"] and r["status"] in BROKEN for r in results):
        return FAIL

    # A suite that did not run proves nothing, so it can never add up to a pass.
    # A hand-picked run is a spot check even when it happens to name every suite.
    if filtered or any(r["status"] == NOT_RUN for r in results):
        return INCOMPLETE

    if profile == "release" and uncovered_tiers(results):
        return INCOMPLETE

    return PASS


def render_html(report: dict) -> str:
    def cell(value: object) -> str:
        return f"<td>{html.escape('' if value is None else str(value))}</td>"

    rows = []
    for suite in report["suites"]:
        log = suite.get("log")
        link = f'<td><a href="{html.escape(log, quote=True)}">log</a></td>' if log else "<td></td>"
        rows.append(
            f'<tr class="{html.escape(suite["status"])}">'
            + cell(suite["tier"]) + cell(suite["id"]) + cell(suite["title"])
            + cell("blocking" if suite["blocking"] else "advisory")
            + cell(suite["status"]) + cell(suite.get("duration_seconds")) + link + "</tr>"
        )

    ref = report["ref"]
    uncovered = ", ".join(report["uncovered_tiers"]) or "none"
    head = "".join(f"<th>{name}</th>" for name in ("Tier", "Suite", "Checks", "Kind", "Status", "Seconds", "Log"))

    return f"""<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<title>Release gate: {html.escape(report["verdict"])}</title>
<style>
body {{ font: 14px/1.4 sans-serif; margin: 2em; }}
table {{ border-collapse: collapse; }}
th, td {{ border: 1px solid #999; padding: 4px 8px; text-align: left; }}
tr.failed td, tr.timeout td, tr.error td {{ background: #fdd; }}
tr.not_run td {{ background: #eee; }}
</style>
</head>
<body>
<h1>Release gate: {html.escape(report["verdict"])}</h1>
<p>Profile {html.escape(report["profile"])}, commit {html.escape(str(ref["sha"]))}{" with uncommitted changes" if ref["dirty"] else ""}, finished {html.escape(report["finished"])}.</p>
<p>Tiers with no blocking suite in this run: {html.escape(uncovered)}.</p>
<p>Extra hosts enabled: {html.escape(", ".join(report["with"]) or "none")}. Suites left out for needing one: {html.escape(", ".join(report["left_out"]) or "none")}.</p>
<table>
<tr>{head}</tr>
{chr(10).join(rows)}
</table>
</body>
</html>
"""


def clear_report(results_dir: Path) -> None:
    # A report left by an earlier run must not be read as this run's verdict.
    for name in ("report.json", "report.html"):
        (results_dir / name).unlink(missing_ok=True)


def command_run(args: argparse.Namespace, suites: list[dict]) -> int:
    in_profile = [s for s in suites if args.profile in s["profiles"]]
    selected = [s for s in in_profile if set(s.get("requires", [])) <= set(args.hosts)]
    left_out = [s for s in in_profile if s not in selected]

    for suite in left_out:
        if suite["id"] in args.only:
            missing = sorted(set(suite["requires"]) - set(args.hosts))
            print(f"{suite['id']} needs --with {' '.join(missing)}", file=sys.stderr)
            return USAGE_ERROR

    unknown = sorted(set(args.only) - {s["id"] for s in selected})
    if unknown:
        print(f"Not in the {args.profile} profile: {', '.join(unknown)}", file=sys.stderr)
        return USAGE_ERROR

    results_dir = Path(args.results).resolve()
    ref = git_ref(ROOT)
    if args.profile == "release" and (ref["sha"] is None or ref["dirty"]):
        print(
            "A release verdict names one commit; this tree has no commit or has uncommitted changes.",
            file=sys.stderr,
        )
        return USAGE_ERROR

    started = datetime.now(timezone.utc)
    results = []
    for suite in selected:
        result = {key: suite[key] for key in ("id", "tier", "title", "blocking")}
        if args.only and suite["id"] not in args.only:
            result.update(status=NOT_RUN, exit_code=None, duration_seconds=None, log=None)
        else:
            print(f"[{suite['tier']}] {suite['id']} ...", flush=True)
            result.update(run_suite(suite, ROOT, results_dir / f"{suite['id']}.log"))
            print(f"[{suite['tier']}] {suite['id']}: {result['status']} ({result['duration_seconds']}s)", flush=True)
        results.append(result)

    report = {
        "schema": 1,
        "profile": args.profile,
        "ref": ref,
        "with": sorted(set(args.hosts)),
        "left_out": [s["id"] for s in left_out],
        "started": started.isoformat(timespec="seconds"),
        "finished": datetime.now(timezone.utc).isoformat(timespec="seconds"),
        "verdict": decide(args.profile, results, bool(args.only)),
        "uncovered_tiers": uncovered_tiers(results),
        "suites": results,
    }
    (results_dir / "report.json").write_text(json.dumps(report, indent=2) + "\n", encoding="utf-8")
    (results_dir / "report.html").write_text(render_html(report), encoding="utf-8")

    for result in results:
        if result["status"] != "passed":
            kind = "blocking" if result["blocking"] else "advisory"
            print(f"  {result['status']}: {result['id']} ({kind})")
    print(f"Verdict for {ref['sha']}: {report['verdict']}. Report: {results_dir / 'report.html'}")

    return EXIT_CODES[report["verdict"]]


def command_list(args: argparse.Namespace, suites: list[dict]) -> int:
    for suite in suites:
        if args.profile is None or args.profile in suite["profiles"]:
            kind = "blocking" if suite["blocking"] else "advisory"
            needs = f"  needs {','.join(suite['requires'])}" if suite.get("requires") else ""
            print(f"{suite['tier']:<14} {suite['id']:<28} {kind:<9} {','.join(suite['profiles'])}{needs}")
    return 0


def parse_args(argv: list[str] | None) -> argparse.Namespace:
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--manifest", default=str(MANIFEST), help=argparse.SUPPRESS)
    commands = parser.add_subparsers(dest="command", required=True)

    run = commands.add_parser("run", help="Run a profile and write the report.")
    run.add_argument("--profile", choices=PROFILES, required=True)
    run.add_argument("--only", nargs="+", default=[], metavar="ID", help="Run only these suites; the verdict is then incomplete.")
    run.add_argument(
        "--with", dest="hosts", nargs="+", default=[], choices=EXTRA_HOSTS, metavar="HOST",
        help=f"Also run suites that need one of: {', '.join(EXTRA_HOSTS)}.",
    )
    run.add_argument("--results", default=str(RESULTS), help="Directory for logs and the report.")
    run.add_argument("--manifest", default=argparse.SUPPRESS, help="Manifest to read instead of the shipped one.")

    listing = commands.add_parser("list", help="List the suites in the manifest.")
    listing.add_argument("--profile", choices=PROFILES)
    listing.add_argument("--manifest", default=argparse.SUPPRESS, help="Manifest to read instead of the shipped one.")

    return parser.parse_args(argv)


def main(argv: list[str] | None = None) -> int:
    args = parse_args(argv)

    if args.command == "run":
        # Before anything can refuse the run, so a refusal never leaves an older verdict behind.
        results_dir = Path(args.results).resolve()
        results_dir.mkdir(parents=True, exist_ok=True)
        clear_report(results_dir)

    try:
        suites = load_manifest(Path(args.manifest))
    except ManifestError as exc:
        print(exc, file=sys.stderr)
        return USAGE_ERROR

    return command_run(args, suites) if args.command == "run" else command_list(args, suites)


if __name__ == "__main__":
    # Turn a runner's stop request into an exit that unwinds through run_suite's cleanup.
    signal.signal(signal.SIGTERM, lambda *_: sys.exit(FAIL_EXIT))
    raise SystemExit(main())
