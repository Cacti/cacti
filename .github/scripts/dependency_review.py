#!/usr/bin/env python3
# Copyright (C) 2004-2026 The Cacti Group
# GPL-2.0-or-later
"""
Advisory review of a Dependabot pull request.

The workflow passes Dependabot's metadata in the environment. This script
reads the pull request title and body from the event payload, looks the
package up on endoflife.date, runs the dependency review prompt, and posts
or updates one comment that starts with a VERDICT line.

It never fails the job: the review is advice, so every error is reported as
a warning and the script exits 0.
"""

from __future__ import annotations

import json
import os
from pathlib import Path
import re
import sys
import urllib.error
import urllib.request

sys.path.insert(0, str(Path(__file__).resolve().parent))
import ai_review  # noqa: E402  # pyright: ignore[reportMissingImports]  (sibling module, found via sys.path above)

PROMPT_FILE = ".github/prompts/dependency-review.md"
CONFIG_FILE = ".github/dependabot.yml"
COMPOSER_FILE = "composer.json"
MAX_TOKENS = 2_000
MAX_NOTES = 30_000
MAX_EOL = 6_000
MAX_CONFIG = 12_000
MAX_COMMENT = 6_000
EOL_URL = "https://endoflife.date/api/v1/products/{}/"
EOL_TIMEOUT = 20
MARKER = "<!-- cacti-ai-dependency-review -->"
BOT_LOGIN = "github-actions[bot]"
TITLE = "Dependency review"

VERDICTS = ("OK", "CHECK", "RISKY")
_VERDICT_LINE = re.compile(r"^VERDICT:\s*(OK|CHECK|RISKY)\b", re.IGNORECASE)
_TITLE_BUMP = re.compile(r"\bbump (?P<name>\S+) from (?P<old>\S+) to (?P<new>\S+)", re.IGNORECASE)
_PRODUCT = re.compile(r"^[a-z0-9][a-z0-9._-]*$")
# Package or image names whose endoflife.date product differs.
EOL_ALIASES = {"node": "nodejs", "mysql": "mysql", "postgres": "postgresql"}


def parse_verdict(reply: str) -> "str | None":
    """Return the verdict from the first non-empty line, or None."""
    for raw in reply.splitlines():
        line = raw.strip().strip("`*_ ")
        if not line:
            continue
        match = _VERDICT_LINE.match(line)
        return match.group(1).upper() if match else None
    return None


def metadata_from(env: "dict[str, str]", title: str) -> "dict[str, str]":
    """Collect the update's metadata, filling gaps from the PR title."""
    meta = {
        "dependency_names": env.get("DEP_NAMES", ""),
        "dependency_type": env.get("DEP_TYPE", ""),
        "update_type": env.get("UPDATE_TYPE", ""),
        "package_ecosystem": env.get("ECOSYSTEM", ""),
        "directory": env.get("DEP_DIRECTORY", ""),
        "previous_version": env.get("PREVIOUS_VERSION", ""),
        "new_version": env.get("NEW_VERSION", ""),
        "target_branch": env.get("TARGET_BRANCH", ""),
    }
    match = _TITLE_BUMP.search(title)
    if match:
        meta["dependency_names"] = meta["dependency_names"] or match["name"]
        meta["previous_version"] = meta["previous_version"] or match["old"]
        meta["new_version"] = meta["new_version"] or match["new"]
    return meta


def eol_candidates(names: str) -> "list[str]":
    """endoflife.date product slugs worth trying for the updated packages."""
    candidates: list[str] = []
    for name in (n.strip().lower() for n in names.split(",")):
        if not name:
            continue
        parts = [p for p in re.split(r"[/:]", name.lstrip("@")) if p]
        for part in [parts[-1], parts[0]] if parts else []:
            slug = EOL_ALIASES.get(part, part)
            if _PRODUCT.fullmatch(slug) and slug not in candidates:
                candidates.append(slug)
    return candidates


def summarize_eol(body: dict) -> str:
    """Keep only the release-line fields the prompt uses."""
    result = body.get("result", {}) if isinstance(body, dict) else {}
    lines = []
    for release in result.get("releases", []) or []:
        if not isinstance(release, dict):
            continue
        latest = release.get("latest") or {}
        lines.append(
            json.dumps(
                {
                    "name": release.get("name"),
                    "releaseDate": release.get("releaseDate"),
                    "isMaintained": release.get("isMaintained"),
                    "isEol": release.get("isEol"),
                    "eolFrom": release.get("eolFrom"),
                    "latest": latest.get("name") if isinstance(latest, dict) else None,
                }
            )
        )
    return f"product: {result.get('name', '?')}\n" + "\n".join(lines)


def fetch_eol(names: str, opener=None) -> str:
    """Return end-of-life data for the first matching product."""
    opener = opener or urllib.request.urlopen
    for slug in eol_candidates(names):
        try:
            with opener(EOL_URL.format(slug), timeout=EOL_TIMEOUT) as resp:
                return ai_review.truncate(summarize_eol(json.loads(resp.read())), MAX_EOL)
        except (urllib.error.URLError, ValueError, OSError):
            continue
    return "(not available)"


def php_constraint(path: str = COMPOSER_FILE) -> str:
    try:
        with open(path, encoding="utf-8") as fh:
            return str(json.load(fh).get("require", {}).get("php", "(not set)"))
    except (OSError, ValueError):
        return "(not available)"


def build_comment(reply: str, verdict: "str | None") -> str:
    """Build the comment: the parsed verdict, then the reasons as literal text.

    Release notes are arbitrary upstream text that can steer the model, so its
    words never render as Markdown: no links, images, HTML, mentions or issue
    references reach the comment live.
    """
    lines = reply.strip().splitlines()
    if verdict is not None:
        lines = lines[1:] if lines and parse_verdict(lines[0]) else lines
        heading = f"**VERDICT: {verdict}**"
    else:
        heading = "**VERDICT: CHECK**: the review did not start with a recognizable verdict line."
    reasons = ai_review.truncate("\n".join(lines).strip(), MAX_COMMENT) or "(no reasons given)"
    return "\n".join(
        [
            MARKER,
            f"## {TITLE}",
            "",
            heading,
            "",
            ai_review.literal_block(reasons),
            "",
            "---",
            "*Advisory only; this check never blocks the pull request. "
            "Generated from `.github/prompts/dependency-review.md`.*",
        ]
    )


def upsert_comment(repo: str, number: str, token: str, body: str) -> None:
    """Update this review's earlier comment, or post a new one."""
    base = f"{ai_review.repo_api(repo)}/issues"
    number = int(number)
    for comment in ai_review.github_list(f"{base}/{number}/comments", token):
        user = comment.get("user") or {}
        if user.get("login") == BOT_LOGIN and MARKER in (comment.get("body") or ""):
            ai_review.github_request("PATCH", f"{base}/comments/{int(comment['id'])}", token, {"body": body})
            return
    ai_review.github_request("POST", f"{base}/{number}/comments", token, {"body": body})


def main() -> None:
    env = dict(os.environ)
    api_key = env.get("ANTHROPIC_API_KEY", "")
    if not api_key:
        ai_review.report_skipped(TITLE, "ANTHROPIC_API_KEY is not available to Dependabot pull requests")
        return
    try:
        event = json.loads(Path(env["GITHUB_EVENT_PATH"]).read_text(encoding="utf-8"))
        pr = event["pull_request"]
        title, notes, number = pr.get("title") or "", pr.get("body") or "", str(int(pr["number"]))
        meta = metadata_from(env, title)
        meta["target_branch_php_constraint"] = php_constraint()
        inputs = [
            ("metadata", "\n".join(f"{k}: {v}" for k, v in meta.items()) + f"\ntitle: {title}"),
            ("release_notes", ai_review.truncate(notes, MAX_NOTES)),
            ("eol", fetch_eol(meta["dependency_names"])),
            ("dependabot_config", ai_review.read_truncated(CONFIG_FILE, MAX_CONFIG)),
        ]
        reply, _ = ai_review.review(
            PROMPT_FILE,
            inputs,
            api_key=api_key,
            model=ai_review.model_from_env("DEPENDENCY_REVIEW_MODEL"),
            max_tokens=MAX_TOKENS,
            instruction="Review this dependency update now. Start with the VERDICT line.",
        )
        verdict = parse_verdict(reply)
        upsert_comment(
            env.get("GITHUB_REPOSITORY", ""), number, env.get("GITHUB_TOKEN", ""), build_comment(reply, verdict)
        )
        print(f"Dependency review posted: {verdict or 'CHECK (no verdict line)'}")
    except Exception as exc:  # noqa: BLE001  advisory: never fail the job
        ai_review.report_skipped(TITLE, f"{type(exc).__name__}: {exc}")


if __name__ == "__main__":
    main()
