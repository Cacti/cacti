#!/usr/bin/env python3
# Copyright (C) 2004-2026 The Cacti Group
# GPL-2.0-or-later
"""
Security review runner.

Reads the PR diff, grep hits, and hotspot excerpts from disk, calls the
review API with the security review prompt, then posts the result as a
PR issue comment via the GitHub REST API.

Exits 1 when the review recommends blocking the PR so the workflow step
fails and gates the merge, or when the API answered without a usable
review. A truncated or undecided review, or one whose input was cut short or
hid a source file as binary, is posted as REVIEW REQUIRED.
Infrastructure failures exit 0 so they do not block PRs, but leave a
warning and a step summary saying the review did not run.
"""

import json
import os
from pathlib import Path
import re
import secrets
import sys
import urllib.error
import urllib.request

sys.path.insert(0, str(Path(__file__).resolve().parent))
import ai_review  # noqa: E402  # pyright: ignore[reportMissingImports]  (sibling module, found via sys.path above)

# ---------------------------------------------------------------------------
# Configuration from environment
# ---------------------------------------------------------------------------

ANTHROPIC_API_KEY = os.environ.get("ANTHROPIC_API_KEY", "")
GITHUB_TOKEN = os.environ.get("GITHUB_TOKEN", "")
GITHUB_REPO = os.environ.get("GITHUB_REPOSITORY", "")  # "owner/repo"
PR_NUMBER = os.environ.get("GITHUB_PR_NUMBER", "")

REVIEW_DIR = Path(os.environ.get("RUNNER_TEMP", str(Path(__file__).resolve().parent))) / "cacti-security-review"

PROMPT_FILE = os.environ.get("SECURITY_PROMPT_FILE", ".github/prompts/security-review.md")
DIFF_FILE = os.environ.get("PR_DIFF_FILE", str(REVIEW_DIR / "pr.diff"))
GREP_FILE = os.environ.get("GREP_HITS_FILE", str(REVIEW_DIR / "grep_hits.txt"))
HOTSPOT_FILE = os.environ.get("HOTSPOT_FILE", str(REVIEW_DIR / "hotspot_contents.txt"))
STATUS_FILE = os.environ.get("COLLECTION_STATUS_FILE", str(REVIEW_DIR / "collection.json"))

MODEL = ai_review.model_from_env("SECURITY_REVIEW_MODEL")
# Large enough that a full review fits; a reply cut off at this limit is
# treated as incomplete rather than trusted.
MAX_TOKENS = 16_000
MAX_DIFF = 40_000
MAX_GREP = 20_000
MAX_HOTSPOT = 20_000
# GitHub rejects comments over 65,536 characters; the whole comment stays under this.
MAX_COMMENT = 60_000
# Each listed file name is cut to this many characters, and the list to MAX_LIST_CHARS.
MAX_NAME = 200
MAX_LIST_CHARS = 10_000
# Unreviewed file names listed in the comment before the rest is summarized.
MAX_LISTED = 50
# The collector's lists of files the model cannot review, and how to count them.
UNREVIEWED = {
    "binary_files": "binary files not reviewed",
    "special_files": "symlinks, submodules or type changes not reviewed",
    "archives": "archives not reviewed",
    "hidden_paths": "changed paths missing from the diff",
}


# ---------------------------------------------------------------------------
# Helpers
# ---------------------------------------------------------------------------

# An empty reply means the gate did not run; main() fails closed on it.
EmptyReviewError = ai_review.EmptyReplyError
read_truncated = ai_review.read_truncated
fence = ai_review.fence


def read_limited(path: str, max_bytes: int) -> "tuple[str, int]":
    """Return up to max_bytes of a file and how many bytes were left out.

    A missing file counts as entirely unread, so the review cannot pass on it.
    """
    try:
        data = Path(path).read_bytes()
    except FileNotFoundError:
        return "(not available)", -1
    text = data[:max_bytes].decode("utf-8", errors="replace")
    if len(data) > max_bytes:
        text += "\n[... truncated ...]"
    return text, max(len(data) - max_bytes, 0)


def input_gaps(status_file: str, omitted: "dict[str, int]") -> "tuple[list[str], list[str]]":
    """Describe every part of the pull request the model did not see.

    omitted maps an input name to the bytes read_limited left out of it (-1
    when the file was missing). The collector's status file adds what it cut
    before writing those files and the files a text model cannot review.
    Returns the gap descriptions (counts only) and the unreviewed file names.
    """
    gaps = []
    for name, count in omitted.items():
        if count < 0:
            gaps.append(f"the {name} input is missing")
        elif count:
            gaps.append(f"{count} bytes of the {name} not reviewed")
    try:
        status = json.loads(Path(status_file).read_text(encoding="utf-8"))
        collector_omitted = int(status.get("omitted_bytes", 0))
        unscanned = int(status.get("unscanned_files", 0))
        listed = {}
        for key in UNREVIEWED:
            value = status.get(key, [])
            if not isinstance(value, list) or not all(isinstance(item, str) for item in value):
                raise TypeError(f"{key} is not a list of names")
            listed[key] = value
    except (OSError, ValueError, TypeError, AttributeError):
        return [*gaps, "the collector's status file is missing or unreadable"], []
    if collector_omitted:
        gaps.append(f"{collector_omitted} bytes of the diff over the collection limit not reviewed")
    if unscanned:
        gaps.append(f"{unscanned} changed PHP files not pattern-scanned")
    gaps += [f"{len(listed[key])} {text}" for key, text in UNREVIEWED.items() if listed[key]]
    names = sorted({name for value in listed.values() for name in value})
    return gaps, names


def report_skipped(reason: str) -> None:
    """Say visibly that the review did not run, without failing the job."""
    ai_review.report_skipped("Security review", reason)


def call_claude(system_prompt: str, user_message: str) -> "tuple[str, str | None]":
    """Call the review API; return the assistant text and stop reason."""
    return ai_review.call_model(ANTHROPIC_API_KEY, MODEL, MAX_TOKENS, system_prompt, user_message)


def post_pr_comment(body: str) -> None:
    """Post a comment on the PR via the GitHub REST API."""
    if not GITHUB_TOKEN or not GITHUB_REPO or not PR_NUMBER:
        raise RuntimeError("Missing GITHUB_TOKEN / GITHUB_REPOSITORY / GITHUB_PR_NUMBER")
    url = f"https://api.github.com/repos/{GITHUB_REPO}/issues/{PR_NUMBER}/comments"
    ai_review.github_request("POST", url, GITHUB_TOKEN, {"body": body})


# ---------------------------------------------------------------------------
# Decision parsing
# ---------------------------------------------------------------------------

# The review prompt requires the first line to read "DECISION: <marker>".
DECISION_BLOCK = "BLOCK PR"
DECISION_REVIEW = "REVIEW REQUIRED"
DECISION_PASS = "NO BLOCKING SECURITY ISSUES FOUND"
DECISIONS = (DECISION_BLOCK, DECISION_REVIEW, DECISION_PASS)


def _marker(raw: str) -> str:
    return raw.strip().strip("`*_# ").strip().rstrip(".:").strip().upper()


def _decision_in(text: str) -> "str | None":
    """Return the marker that text starts with, ignoring trailing words."""
    for marker in DECISIONS:
        if text == marker or re.match(re.escape(marker) + r"[^A-Z0-9]", text):
            return marker
    return None


def final_decision(review: str) -> "str | None":
    """Return the review's decision marker, or None when absent.

    The decision is the first line of content, "DECISION: <marker>". Blank
    lines, code fence lines and a leading heading are skipped. We gate on
    that line rather than substring-matching "BLOCK PR": a substring match
    misfires on prose ("I would not BLOCK PR") and on the attacker-controlled
    diff echoing the instruction text back into the review body. Reviews in
    the earlier format ended with a bare marker line; the last non-empty line
    is still accepted for them.
    """
    lines = review.splitlines()
    for raw in lines:
        stripped = raw.strip()
        if (
            not stripped
            or stripped.startswith("```")
            or (stripped.startswith("#") and "DECISION" not in stripped.upper())
        ):
            continue
        first = _marker(stripped.lstrip("-*> "))
        if first.startswith("DECISION"):
            return _decision_in(_marker(first[len("DECISION") :].lstrip(" :")))
        break

    for raw in reversed(lines):
        if not raw.strip() or raw.strip().startswith("```"):
            continue
        line = _marker(raw)
        return line if line in DECISIONS else None

    return None


def review_decision(
    review: str, stop_reason: "str | None", gaps: "list[str] | None" = None
) -> "tuple[str, str | None]":
    """Return the decision to act on and, when incomplete, why.

    A review of input that was cut short or hidden (gaps) did not see the
    whole change, a reply cut off at max_tokens may have lost findings, and a
    reply without a decision line cannot be trusted either way. Each becomes
    REVIEW REQUIRED with a visible note; a block stands, since the decision
    line comes first and survives any cut-off.
    """
    decision = final_decision(review)
    reasons = []
    if gaps:
        reasons.append("input incomplete: " + "; ".join(gaps))
    if stop_reason == "max_tokens":
        reasons.append("the reply reached the output token limit and may be cut off")
    elif decision is None:
        reasons.append("the reply did not include a recognizable decision line")
    if not reasons:
        return decision or DECISION_REVIEW, None
    return (DECISION_BLOCK if decision == DECISION_BLOCK else DECISION_REVIEW), "; ".join(reasons)


# Lines the prompt no longer asks for and that must not be published.
_EXPLOIT_LINE = re.compile(r"exploit path ?:")


def _is_exploit_line(line: str) -> bool:
    """True for "Exploit path:" lines, with any bullet, bold or spacing."""
    # Collapse emphasis and whitespace first so the match needs no
    # backtracking quantifiers.
    flat = re.sub(r"[*\s]+", " ", line).strip().lstrip("- ").lower()
    return _EXPLOIT_LINE.match(flat) is not None


def _without_decision_line(lines: "list[str]") -> "list[str]":
    """Drop the leading DECISION line; the comment states the decision itself."""
    for index, raw in enumerate(lines):
        stripped = raw.strip()
        if (
            not stripped
            or stripped.startswith("```")
            or (stripped.startswith("#") and "DECISION" not in stripped.upper())
        ):
            continue
        if _marker(stripped.lstrip("-*> ")).startswith("DECISION"):
            return lines[:index] + lines[index + 1 :]
        break
    return lines


def literal_within(text: str, room: int) -> str:
    """A literal block of text at most room characters long, cutting text to fit.

    The fence grows with the longest backtick run in the text, so the cut is
    repeated until the whole block fits.
    """
    limit = room
    while True:
        block = ai_review.literal_block(ai_review.truncate(text, max(limit, 0)))
        if len(block) <= room or limit <= 0:
            return block
        limit -= len(block) - room


def _comment_head(decision: str, incomplete: "str | None") -> "list[str]":
    # Only these lines are Markdown: decision is one of DECISIONS, and
    # incomplete is built here from counts and fixed text, never model text.
    parts = ["## Security Review", "", f"**DECISION: {decision}**", ""]
    if incomplete:
        parts += [f"**Review incomplete:** {incomplete}. Treat this as `{decision}`.", ""]
    return parts


def _comment_footer() -> "list[str]":
    # A reusable workflow names itself and its pinned source in the environment.
    workflow = os.environ.get("REVIEW_WORKFLOW", ".github/workflows/security-review.yml")
    link = os.environ.get("REVIEW_WORKFLOW_URL", "")
    if not link:
        link = f"https://github.com/{GITHUB_REPO}/blob/develop/{workflow}" if GITHUB_REPO else workflow
    return ["", "---", f"*[{Path(workflow).name}]({link})*"]


def build_comment(review: str, decision: str, incomplete: "str | None", unreviewed: "list[str] | None" = None) -> str:
    """Build the PR comment: the parsed decision, then the review as literal text.

    The diff can steer the model, so none of its words render as Markdown:
    no links, images, HTML, mentions or issue references reach the comment
    live. Exploit-path lines are dropped as well. File names in unreviewed
    come from the pull request, so they are listed in a literal block too.
    The decision, notes and file list are placed first; the review is cut to
    whatever room remains under MAX_COMMENT.
    """
    parts = _comment_head(decision, incomplete)
    if unreviewed:
        listed = [ai_review.truncate(repr(name), MAX_NAME) for name in unreviewed[:MAX_LISTED]]
        if len(unreviewed) > MAX_LISTED:
            listed.append(f"... and {len(unreviewed) - MAX_LISTED} more")
        parts += [
            "**Binary files need human review.** The model reads text only and did not review these files:",
            "",
            literal_within("\n".join(listed), MAX_LIST_CHARS),
            "",
        ]
    footer = _comment_footer()
    kept = [line for line in review.splitlines() if not _is_exploit_line(line)]
    body = "\n".join(_without_decision_line(kept)).strip() or "(no details given)"
    room = MAX_COMMENT - len("\n".join([*parts, "", *footer]))
    return "\n".join([*parts, literal_within(body, room), *footer])


def build_minimal_comment(decision: str, incomplete: "str | None") -> str:
    """A comment with only the decision and the gap counts, for when the full one is refused."""
    parts = _comment_head(decision, incomplete)
    parts.append("The full review could not be posted; the workflow log has it.")
    return "\n".join([*parts, *_comment_footer()])


def build_user_message(diff: str, grep_out: str, hotspots: str) -> str:
    """Assemble the user message with every input in its own data block."""
    return ai_review.build_user_message(
        [("diff", diff), ("grep_hits", grep_out), ("hotspots", hotspots)],
        "Perform your review now. Follow the output format in your instructions exactly.",
    )


# ---------------------------------------------------------------------------
# Main
# ---------------------------------------------------------------------------


def main() -> None:
    # Load system prompt
    try:
        with open(PROMPT_FILE, encoding="utf-8") as fh:
            system_prompt = fh.read()
    except FileNotFoundError:
        print(f"::error::Prompt file not found: {PROMPT_FILE}", file=sys.stderr)
        report_skipped(f"prompt file {PROMPT_FILE} not found")
        sys.exit(0)  # infrastructure failure; do not block PR

    diff, diff_omitted = read_limited(DIFF_FILE, MAX_DIFF)
    grep_out, grep_omitted = read_limited(GREP_FILE, MAX_GREP)
    # Hotspots are trusted base excerpts, not part of the change; cutting
    # them short does not hide anything the pull request adds.
    hotspots = read_truncated(HOTSPOT_FILE, MAX_HOTSPOT)
    gaps, unreviewed = input_gaps(STATUS_FILE, {"diff": diff_omitted, "grep hits": grep_omitted})

    try:
        review, stop_reason = call_claude(system_prompt, build_user_message(diff, grep_out, hotspots))
    except urllib.error.HTTPError as exc:
        body = exc.read().decode(errors="replace")
        print(f"::warning::Anthropic API error {exc.code}: {body[:500]}", file=sys.stderr)
        report_skipped(f"the review API returned HTTP {exc.code}")
        sys.exit(0)
    except EmptyReviewError as exc:
        # A malformed/empty response means the gate did not actually run; fail
        # closed rather than letting the PR pass without a review.
        print(f"::error::Security review failed: {exc}", file=sys.stderr)
        sys.exit(1)
    except Exception as exc:  # noqa: BLE001
        report_skipped(str(exc))
        sys.exit(0)

    decision, incomplete = review_decision(review, stop_reason, gaps)
    if incomplete:
        print(f"::warning::Security review incomplete: {incomplete}; treating it as {decision}.", file=sys.stderr)

    comment = build_comment(review, decision, incomplete, unreviewed)
    posted = False
    for attempt in (comment, build_minimal_comment(decision, incomplete)):
        try:
            post_pr_comment(attempt)
            posted = True
            print(
                "Security review comment posted." if attempt is comment else "Minimal security review comment posted."
            )
            break
        except Exception as exc:  # noqa: BLE001
            print(f"::warning::Failed to post review comment: {exc}", file=sys.stderr)
    if not posted or attempt is not comment:
        # Print the filtered comment so the review is visible in the workflow
        # log regardless; the log is as public as the comment would be.
        # Model text must not be read as workflow commands ("::error::...").
        token = secrets.token_hex(16)
        print("\n--- REVIEW OUTPUT ---\n")
        print(f"::stop-commands::{token}")
        print(comment)
        print(f"::{token}::")
    if not posted and decision != DECISION_PASS:
        # Nobody would see a decision that needs a human; fail the check instead.
        print(f"::error::Security review decided {decision} but could not post it.", file=sys.stderr)
        sys.exit(1)

    # Gate the merge on the model's decision line, not a substring match.
    if decision == DECISION_BLOCK:
        print("::error::Security review recommends blocking this PR.", file=sys.stderr)
        sys.exit(1)


if __name__ == "__main__":
    main()
