#!/usr/bin/env python3
# Copyright (C) 2004-2026 The Cacti Group
# GPL-2.0-or-later
"""
Shared runner for the prompt-driven CI reviews.

Each review is a prompt file plus named inputs. Every input is wrapped in
an <untrusted_NAME> block, which the prompts treat as data and never as
instructions. The model is read from an environment variable so a
repository variable can change it without a code change.
"""

from __future__ import annotations

import json
import os
import re
import sys
import urllib.request

DEFAULT_MODEL = "claude-opus-5-5"
API_URL = "https://api.anthropic.com/v1/messages"
API_TIMEOUT = 300  # seconds
GITHUB_TIMEOUT = 30
GITHUB_API = "https://api.github.com/repos/"
_REPOSITORY = re.compile(r"^[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+$")

# Any opening or closing untrusted_* tag, in any case or spacing.
# One character class rather than \s*/?\s*, which backtracks.
_FENCE_TAG = re.compile(r"<[\s/]*untrusted_", re.IGNORECASE)
_INPUT_NAME = re.compile(r"^[a-z][a-z0-9_]*$")


class EmptyReplyError(RuntimeError):
    """The API answered without any text."""


def model_from_env(variable: str) -> str:
    """Return the model named by an environment variable, or the default."""
    return os.environ.get(variable, "").strip() or DEFAULT_MODEL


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


def truncate(text: str, max_chars: int) -> str:
    """Cut text to max_chars with a visible notice."""
    if len(text) <= max_chars:
        return text
    return text[:max_chars] + "\n[... truncated ...]"


def fence(tag: str, content: str) -> str:
    """Wrap untrusted content in a named block the prompt treats as data.

    A closing tag inside the content would end the block early, and an opening
    one could fake a new block, so both are defused before wrapping.
    """
    content = _FENCE_TAG.sub(lambda m: m.group(0).replace("<", "&lt;", 1), content)
    return f"<{tag}>\n{content}\n</{tag}>"


def build_user_message(inputs: "list[tuple[str, str]]", instruction: str) -> str:
    """Fence each named input as <untrusted_NAME> and append the instruction."""
    blocks = []
    for name, content in inputs:
        if not _INPUT_NAME.fullmatch(name):
            raise ValueError(f"invalid input name: {name!r}")
        blocks.append(fence(f"untrusted_{name}", content))
    return "\n\n".join([*blocks, instruction])


def call_model(
    api_key: str, model: str, max_tokens: int, system_prompt: str, user_message: str
) -> "tuple[str, str | None]":
    """Call the Anthropic Messages API; return the reply text and stop reason."""
    if not api_key:
        raise RuntimeError("ANTHROPIC_API_KEY is not set")

    payload = json.dumps(
        {
            "model": model,
            "max_tokens": max_tokens,
            "system": system_prompt,
            "messages": [{"role": "user", "content": user_message}],
        }
    ).encode()

    req = urllib.request.Request(
        API_URL,
        data=payload,
        headers={
            "x-api-key": api_key,
            "anthropic-version": "2023-06-01",
            "content-type": "application/json",
        },
    )
    with urllib.request.urlopen(req, timeout=API_TIMEOUT) as resp:
        body = json.loads(resp.read())

    # Only text blocks carry the reply; concatenate them.
    blocks = body.get("content", [])
    text = "".join(block.get("text", "") for block in blocks if isinstance(block, dict) and block.get("type") == "text")
    if not text.strip():
        raise EmptyReplyError(f"no text content in API response (stop_reason={body.get('stop_reason')})")
    return text, body.get("stop_reason")


def review(
    prompt_file: str, inputs: "list[tuple[str, str]]", *, api_key: str, model: str, max_tokens: int, instruction: str
) -> "tuple[str, str | None]":
    """Run one review: the prompt file as system prompt, inputs fenced."""
    with open(prompt_file, encoding="utf-8") as fh:
        system_prompt = fh.read()
    return call_model(api_key, model, max_tokens, system_prompt, build_user_message(inputs, instruction))


def report_skipped(title: str, reason: str) -> None:
    """Say visibly that a review did not run, without failing the job."""
    print(f"::warning::{title} did not run: {reason}", file=sys.stderr)
    summary = os.environ.get("GITHUB_STEP_SUMMARY", "")
    if summary:
        with open(summary, "a", encoding="utf-8") as fh:
            fh.write(f"## {title} did not run\n\n{reason}\n")


def repo_api(repository: str) -> str:
    """Return the REST base URL for owner/repo, rejecting anything else."""
    if not _REPOSITORY.fullmatch(repository or ""):
        raise ValueError(f"invalid repository: {repository!r}")
    return GITHUB_API + repository


def github_request(method: str, url: str, token: str, payload: "dict | list | None" = None):
    """Send one GitHub REST request and return the decoded JSON (or None)."""
    if not url.startswith(GITHUB_API):
        raise ValueError(f"refusing a request outside the GitHub repository API: {url!r}")
    data = json.dumps(payload).encode() if payload is not None else None
    req = urllib.request.Request(
        url,
        data=data,
        method=method,
        headers={
            "Authorization": f"Bearer {token}",
            "Accept": "application/vnd.github+json",
            "X-GitHub-Api-Version": "2022-11-28",
            "Content-Type": "application/json",
        },
    )
    with urllib.request.urlopen(req, timeout=GITHUB_TIMEOUT) as resp:
        raw = resp.read()
    return json.loads(raw) if raw else None


def github_list(url: str, token: str, pages: int = 10) -> list:
    """Fetch up to `pages` pages of 100 items from a GitHub list endpoint."""
    items: list = []
    joiner = "&" if "?" in url else "?"
    for page in range(1, pages + 1):
        batch = github_request("GET", f"{url}{joiner}per_page=100&page={page}", token) or []
        items.extend(batch)
        if len(batch) < 100:
            break
    return items


def literal_block(text: str) -> str:
    """Render text as a fenced block, so no Markdown, HTML, link or mention in it is live."""
    longest = max((len(run) for run in re.findall(r"`+", text)), default=0)
    fence_marks = "`" * max(3, longest + 1)
    return f"{fence_marks}text\n{text}\n{fence_marks}"
