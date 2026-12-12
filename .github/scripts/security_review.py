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
review. A truncated or undecided review is posted as REVIEW REQUIRED.
Infrastructure failures exit 0 so they do not block PRs, but leave a
warning and a step summary saying the review did not run.
"""

import json
import os
from pathlib import Path
import re
import sys
import urllib.error
import urllib.request

# ---------------------------------------------------------------------------
# Configuration from environment
# ---------------------------------------------------------------------------

ANTHROPIC_API_KEY = os.environ.get("ANTHROPIC_API_KEY", "")
GITHUB_TOKEN      = os.environ.get("GITHUB_TOKEN", "")
GITHUB_REPO       = os.environ.get("GITHUB_REPOSITORY", "")   # "owner/repo"
PR_NUMBER         = os.environ.get("GITHUB_PR_NUMBER", "")

REVIEW_DIR = Path(os.environ.get("RUNNER_TEMP", str(Path(__file__).resolve().parent))) / "cacti-security-review"

PROMPT_FILE  = os.environ.get("SECURITY_PROMPT_FILE", ".github/prompts/security-review.md")
DIFF_FILE    = os.environ.get("PR_DIFF_FILE",    str(REVIEW_DIR / "pr.diff"))
GREP_FILE    = os.environ.get("GREP_HITS_FILE",  str(REVIEW_DIR / "grep_hits.txt"))
HOTSPOT_FILE = os.environ.get("HOTSPOT_FILE",    str(REVIEW_DIR / "hotspot_contents.txt"))

MODEL          = os.environ.get("SECURITY_REVIEW_MODEL", "").strip() or "claude-opus-5-5"
# Large enough that a full review fits; a reply cut off at this limit is
# treated as incomplete rather than trusted.
MAX_TOKENS     = 16_000
MAX_DIFF       = 40_000
MAX_GREP       = 20_000
MAX_HOTSPOT    = 20_000
API_TIMEOUT    = 300   # seconds
GITHUB_TIMEOUT = 30


# ---------------------------------------------------------------------------
# Helpers
# ---------------------------------------------------------------------------

class EmptyReviewError(RuntimeError):
    """API responded but carried no usable review text; gate must fail closed."""


def read_truncated(path: str, max_chars: int) -> str:
    """Return up to max_chars of a file, appending a truncation notice."""
    try:
        with open(path, encoding="utf-8", errors="replace") as fh:
            content = fh.read(max_chars)
        if os.path.getsize(path) > max_chars:
            content += "\n[... truncated ...]"
        return content
    except FileNotFoundError:
        return "(not available)"


# Any opening or closing untrusted_* tag, in any case or spacing.
# One character class rather than \s*/?\s*, which backtracks.
_FENCE_TAG = re.compile(r"<[\s/]*untrusted_", re.IGNORECASE)


def fence(tag: str, content: str) -> str:
    """Wrap PR-controlled content in a named block the prompt treats as data.

    A closing tag inside the content would end the block early, and an opening
    one could fake a new block, so both are defused before wrapping.
    """
    content = _FENCE_TAG.sub(lambda m: m.group(0).replace("<", "&lt;", 1), content)
    return f"<{tag}>\n{content}\n</{tag}>"


def report_skipped(reason: str) -> None:
    """Say visibly that the review did not run, without failing the job."""
    print(f"::warning::Security review did not run: {reason}", file=sys.stderr)
    summary = os.environ.get("GITHUB_STEP_SUMMARY", "")
    if summary:
        with open(summary, "a", encoding="utf-8") as fh:
            fh.write(f"## Security review did not run\n\n{reason}\n")


def call_claude(system_prompt: str, user_message: str) -> "tuple[str, str | None]":
    """Call the Anthropic Messages API; return the assistant text and stop reason."""
    if not ANTHROPIC_API_KEY:
        raise RuntimeError("ANTHROPIC_API_KEY is not set")

    payload = json.dumps({
        "model": MODEL,
        "max_tokens": MAX_TOKENS,
        "system": system_prompt,
        "messages": [{"role": "user", "content": user_message}],
    }).encode()

    req = urllib.request.Request(
        "https://api.anthropic.com/v1/messages",
        data=payload,
        headers={
            "x-api-key": ANTHROPIC_API_KEY,
            "anthropic-version": "2023-06-01",
            "content-type": "application/json",
        },
    )
    with urllib.request.urlopen(req, timeout=API_TIMEOUT) as resp:
        body = json.loads(resp.read())

    # The Messages API returns a list of content blocks; only some are text
    # (e.g. tool_use blocks have no "text"). Concatenate every text block.
    blocks = body.get("content", [])
    text = "".join(
        block.get("text", "")
        for block in blocks
        if isinstance(block, dict) and block.get("type") == "text"
    )
    if not text.strip():
        raise EmptyReviewError(f"no text content in API response (stop_reason={body.get('stop_reason')})")
    return text, body.get("stop_reason")


def post_pr_comment(body: str) -> None:
    """Post a comment on the PR via the GitHub REST API."""
    if not GITHUB_TOKEN or not GITHUB_REPO or not PR_NUMBER:
        raise RuntimeError("Missing GITHUB_TOKEN / GITHUB_REPOSITORY / GITHUB_PR_NUMBER")

    url = f"https://api.github.com/repos/{GITHUB_REPO}/issues/{PR_NUMBER}/comments"
    payload = json.dumps({"body": body}).encode()
    req = urllib.request.Request(
        url,
        data=payload,
        headers={
            "Authorization": f"Bearer {GITHUB_TOKEN}",
            "Accept": "application/vnd.github+json",
            "X-GitHub-Api-Version": "2022-11-28",
            "Content-Type": "application/json",
        },
    )
    with urllib.request.urlopen(req, timeout=GITHUB_TIMEOUT) as resp:
        status = resp.status
    if status not in (200, 201):
        raise RuntimeError(f"GitHub API returned HTTP {status}")


# ---------------------------------------------------------------------------
# Decision parsing
# ---------------------------------------------------------------------------

# The review prompt requires the first line to read "DECISION: <marker>".
DECISION_BLOCK  = "BLOCK PR"
DECISION_REVIEW = "REVIEW REQUIRED"
DECISION_PASS   = "NO BLOCKING SECURITY ISSUES FOUND"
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
        if not stripped or stripped.startswith("```") or (stripped.startswith("#") and "DECISION" not in stripped.upper()):
            continue
        first = _marker(stripped.lstrip("-*> "))
        if first.startswith("DECISION"):
            return _decision_in(_marker(first[len("DECISION"):].lstrip(" :")))
        break

    for raw in reversed(lines):
        if not raw.strip() or raw.strip().startswith("```"):
            continue
        line = _marker(raw)
        return line if line in DECISIONS else None

    return None


def review_decision(review: str, stop_reason: "str | None") -> "tuple[str, str | None]":
    """Return the decision to act on and, when incomplete, why.

    A reply cut off at max_tokens may have lost findings, and a reply without
    a decision line cannot be trusted either way, so both become REVIEW
    REQUIRED with a visible note.
    """
    decision = final_decision(review)
    if stop_reason == "max_tokens":
        # The decision comes first, so it survives the cut-off. A block
        # stands; anything weaker may have lost findings after the limit.
        if decision == DECISION_BLOCK:
            return decision, "the reply reached the output token limit and may be cut off"
        return DECISION_REVIEW, "the reply reached the output token limit and may be cut off"
    if decision is None:
        return DECISION_REVIEW, "the reply did not include a recognizable decision line"
    return decision, None


# Lines the prompt no longer asks for and that must not be published.
_EXPLOIT_LINE = re.compile(r"exploit path ?:")


def _is_exploit_line(line: str) -> bool:
    """True for "Exploit path:" lines, with any bullet, bold or spacing."""
    # Collapse emphasis and whitespace first so the match needs no
    # backtracking quantifiers.
    flat = re.sub(r"[*\s]+", " ", line).strip().lstrip("- ").lower()
    return _EXPLOIT_LINE.match(flat) is not None


def build_comment(review: str, decision: str, incomplete: "str | None") -> str:
    """Build the PR comment from the review, dropping exploit-path lines."""
    kept = [line for line in review.splitlines() if not _is_exploit_line(line)]
    parts = ["## Security Review", ""]
    if incomplete:
        parts += [
            f"**Review incomplete:** {incomplete}. Treat this as `{decision}`.",
            "",
        ]
    parts += kept
    workflow = ".github/workflows/security-review.yml"
    if GITHUB_REPO:
        link = f"https://github.com/{GITHUB_REPO}/blob/develop/{workflow}"
    else:
        link = workflow
    parts += ["", "---", f"*[security-review.yml]({link})*"]
    return "\n".join(parts)


def build_user_message(diff: str, grep_out: str, hotspots: str) -> str:
    """Assemble the user message with every input in its own data block."""
    return "\n\n".join([
        fence("untrusted_diff", diff),
        fence("untrusted_grep_hits", grep_out),
        fence("untrusted_hotspots", hotspots),
        "Perform your review now. Follow the output format in your instructions exactly.",
    ])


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

    diff     = read_truncated(DIFF_FILE,    MAX_DIFF)
    grep_out = read_truncated(GREP_FILE,    MAX_GREP)
    hotspots = read_truncated(HOTSPOT_FILE, MAX_HOTSPOT)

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

    decision, incomplete = review_decision(review, stop_reason)
    if incomplete:
        print(f"::warning::Security review incomplete: {incomplete}; treating it as {decision}.", file=sys.stderr)

    comment = build_comment(review, decision, incomplete)
    try:
        post_pr_comment(comment)
        print("Security review comment posted.")
    except Exception as exc:  # noqa: BLE001
        print(f"::warning::Failed to post review comment: {exc}", file=sys.stderr)
        # Print the filtered comment so the review is visible in the workflow
        # log regardless; the log is as public as the comment would be.
        print("\n--- REVIEW OUTPUT ---\n")
        print(comment)

    # Gate the merge on the model's decision line, not a substring match.
    if decision == DECISION_BLOCK:
        print("::error::Security review recommends blocking this PR.", file=sys.stderr)
        sys.exit(1)


if __name__ == "__main__":
    main()
