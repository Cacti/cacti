#!/usr/bin/env python3
# Copyright (C) 2004-2026 The Cacti Group
# GPL-2.0-or-later
"""
Label a newly opened issue from a model classification.

The model returns JSON with type, area, branch and possible_security. Only
labels from the allowlists below that already exist in the repository are
applied. When possible_security is true, a maintainer-attention label is
added if the repository has one, and one fixed comment points the reporter
to private vulnerability reporting.

The workflow never closes or assigns the issue and never posts model text.
Every failure is reported as a warning; the script always exits 0.
"""

from __future__ import annotations

import json
import os
from pathlib import Path
import sys

sys.path.insert(0, str(Path(__file__).resolve().parent))
import ai_review  # noqa: E402  # pyright: ignore[reportMissingImports]  (sibling module, found via sys.path above)

PROMPT_FILE = ".github/prompts/issue-triage.md"
TEMPLATE_DIR = ".github/ISSUE_TEMPLATE"
MAX_TOKENS = 300
MAX_BODY = 20_000
MAX_TEMPLATES = 12_000
TITLE = "Issue triage"

# Model value -> repository label. "security" is deliberately not a type:
# a public security label would point at an undisclosed report.
TYPE_LABELS = {
    "bug": "type:bug",
    "enhancement": "type:enhancement",
    "documentation": "type:documentation",
    "question": "type:question",
}
AREA_LABELS = {
    "aggregate": "aggregate",
    "api": "api",
    "authentication": "authentication",
    "automation": "automation",
    "boost": "boost",
    "cli": "CLI",
    "data query": "data query",
    "database": "database",
    "dsstats": "dsstats",
    "gui": "gui",
    "import/export": "import/export",
    "installer": "installer",
    "ldap": "ldap",
    "logging": "logging",
    "notification": "notification",
    "performance": "performance",
    "permissions": "permissions",
    "plugins": "plugins",
    "poller": "poller",
    "realtime": "realtime",
    "remote data collection": "remote data collection",
    "reports": "reports",
    "snmp": "snmp",
    "spikekill": "spikekill",
    "templates": "templates",
    "themes": "themes",
    "translation": "translation",
    "tree": "tree",
    "upgrade": "upgrade",
}
BRANCH_LABELS = {"1.2.x": "1.2.x", "develop": "develop"}
# Applied to possible security reports, first one that exists.
MAINTAINER_ATTENTION_LABELS = ("maintainer-attention", "needs-maintainer")

BOT_LOGIN = "github-actions[bot]"
SECURITY_MARKER = "<!-- cacti-issue-triage-security -->"
SECURITY_COMMENT = (
    SECURITY_MARKER
    + """
Thank you for the report. If this issue describes a security vulnerability, \
please do not add further technical details here. Report it privately at \
https://github.com/Cacti/cacti/security/advisories/new instead. \
[SECURITY.md](https://github.com/Cacti/cacti/blob/develop/SECURITY.md) \
explains the process. A maintainer will review this issue."""
)


def allowed_values() -> str:
    """The choices offered to the model, one `field: value` per line."""
    lines = [f"type: {v}" for v in TYPE_LABELS]
    lines += [f"area: {v}" for v in AREA_LABELS]
    lines += [f"branch: {v}" for v in BRANCH_LABELS]
    return "\n".join(lines)


def parse_classification(reply: str) -> "dict | None":
    """Return the classification object, or None when the reply is malformed."""
    # Taking the outermost braces also drops any code fence around the object.
    text = reply.strip()
    start, end = text.find("{"), text.rfind("}")
    if start < 0 or end < start:
        return None
    try:
        data = json.loads(text[start : end + 1])
    except ValueError:
        return None
    if not isinstance(data, dict):
        return None
    security = data.get("possible_security")
    return {
        "type": data.get("type") if isinstance(data.get("type"), str) else "unknown",
        "area": data.get("area") if isinstance(data.get("area"), str) else "unknown",
        "branch": data.get("branch") if isinstance(data.get("branch"), str) else "unknown",
        "possible_security": security is True,
    }


def labels_to_apply(classification: dict, existing: "set[str]") -> "list[str]":
    """Map the classification onto allowlisted labels the repository has."""
    wanted = [
        TYPE_LABELS.get(classification["type"].strip().lower()),
        AREA_LABELS.get(classification["area"].strip().lower()),
        BRANCH_LABELS.get(classification["branch"].strip().lower()),
    ]
    if classification["possible_security"]:
        wanted.append(next((label for label in MAINTAINER_ATTENTION_LABELS if label in existing), None))
    return [label for label in wanted if label and label in existing]


def read_templates(directory: str = TEMPLATE_DIR) -> str:
    parts = []
    for path in sorted(Path(directory).glob("*")):
        if path.suffix in (".md", ".yml", ".yaml") and path.is_file():
            parts.append(f"--- {path.name}\n{path.read_text(encoding='utf-8', errors='replace')}")
    return ai_review.truncate("\n".join(parts), MAX_TEMPLATES) if parts else "(not available)"


class GitHub:
    """The few REST calls the triage needs."""

    def __init__(self, repo: str, token: str):
        self.base = ai_review.repo_api(repo)
        self.token = token

    def labels(self) -> "set[str]":
        items = ai_review.github_list(f"{self.base}/labels", self.token)
        return {item["name"] for item in items if isinstance(item, dict) and "name" in item}

    def add_labels(self, number: str, labels: "list[str]") -> None:
        ai_review.github_request("POST", f"{self.base}/issues/{number}/labels", self.token, {"labels": labels})

    def has_marker_comment(self, number: str, marker: str) -> bool:
        """True when this workflow already posted the marked comment."""
        comments = ai_review.github_list(f"{self.base}/issues/{number}/comments", self.token)
        return any(
            (c.get("user") or {}).get("login") == BOT_LOGIN and marker in (c.get("body") or "")
            for c in comments
            if isinstance(c, dict)
        )

    def comment(self, number: str, body: str) -> None:
        ai_review.github_request("POST", f"{self.base}/issues/{number}/comments", self.token, {"body": body})


def triage(classification: dict, number: str, github: GitHub) -> "list[str]":
    """Apply labels and, for possible security reports, the fixed comment."""
    labels = labels_to_apply(classification, github.labels())
    if labels:
        github.add_labels(number, labels)
    if classification["possible_security"] and not github.has_marker_comment(number, SECURITY_MARKER):
        github.comment(number, SECURITY_COMMENT)
    return labels


def main() -> None:
    env = os.environ
    api_key = env.get("ANTHROPIC_API_KEY", "")
    if not api_key:
        ai_review.report_skipped(TITLE, "ANTHROPIC_API_KEY is not set")
        return
    try:
        event = json.loads(Path(env["GITHUB_EVENT_PATH"]).read_text(encoding="utf-8"))
        issue = event["issue"]
        number = str(int(issue["number"]))
        inputs = [
            ("title", issue.get("title") or ""),
            ("body", ai_review.truncate(issue.get("body") or "", MAX_BODY)),
            ("labels", allowed_values()),
            ("templates", read_templates()),
        ]
        reply, _ = ai_review.review(
            PROMPT_FILE,
            inputs,
            api_key=api_key,
            model=ai_review.model_from_env("ISSUE_TRIAGE_MODEL"),
            max_tokens=MAX_TOKENS,
            instruction="Classify this issue now. Reply with the JSON object only.",
        )
        classification = parse_classification(reply)
        if classification is None:
            ai_review.report_skipped(TITLE, "the model reply was not a JSON classification")
            return
        repo = env.get("GITHUB_REPOSITORY", "")
        labels = triage(classification, number, GitHub(repo, env.get("GITHUB_TOKEN", "")))
        print(f"Issue #{number}: labels {labels or 'none'}; possible_security={classification['possible_security']}")
    except Exception as exc:  # noqa: BLE001  triage is best effort
        ai_review.report_skipped(TITLE, f"{type(exc).__name__}: {exc}")


if __name__ == "__main__":
    main()
