#!/usr/bin/env python3
# Copyright (C) 2004-2026 The Cacti Group
# GPL-2.0-or-later
"""Read PR Git objects as data without checking out or executing head files."""

import json
import os
from pathlib import Path
import re
import subprocess

MAX_BYTES = 20_000_000
# Regexes backtrack quadratically on a long line, so only the head of a line is matched.
MAX_LINE = 4_096
TRUNCATED = b"\n[... truncated ...]\n"
# What the review could not see, for security_review.py to fail closed on.
STATUS = "collection.json"
# Image, font and archive types. A changed file of one of these types is left
# out of the diff only when git also reports it binary; its blob is still
# scanned for a PHP open tag. Any other binary file is a binary source: its
# diff is forced to text and the review is marked incomplete.
BINARY_ASSETS = (
    ".png",
    ".jpg",
    ".jpeg",
    ".gif",
    ".ico",
    ".webp",
    ".bmp",
    ".woff",
    ".woff2",
    ".ttf",
    ".otf",
    ".eot",
    ".mo",
    ".gz",
    ".zip",
    ".pdf",
)
# Archives can carry code the review cannot see, so any change to one is a gap.
ARCHIVES = (".gz", ".zip")
PHP_OPEN_TAG = re.compile(rb"<\?(?:php|=)", re.IGNORECASE)
# --text stops git hiding content behind "Binary files differ"; fixed prefixes
# and no color keep the output stable whatever the runner's git config says.
DIFF_OPTIONS = ("--text", "--no-ext-diff", "--no-textconv", "--no-color", "--src-prefix=a/", "--dst-prefix=b/")
PATTERNS = {
    "SQL sinks": r"db_(query|execute|fetch_assoc|fetch_row|fetch_cell)\s*\(",
    "SQL concatenation": r'"(?:SELECT|INSERT|UPDATE|DELETE|WHERE|FROM|ORDER BY|LIMIT).*\.\s*\$',
    "Direct superglobal access": r"\$_(GET|POST|REQUEST|COOKIE|FILES)\s*\[",
    "Unfiltered request variables": r"get_nfilter_request_var\s*\(",
    "Variable output": r"(echo|print)\s+\$",
    "Command execution": r"\b(exec|system|shell_exec|passthru|proc_open|popen)\s*\(",
    "Dynamic includes": r"\b(include|require)(_once)?\s+\$",
    "File writes": r"\b(file_put_contents|move_uploaded_file|fopen|rename|copy)\s*\(",
    "Archive extraction": r"\b(extractTo|ZipArchive|PharData)\b",
    "Variable file paths": r"(include|require|fopen|file_get_contents)\s*\(\s*\$(?!real_path|resolved)",
}
HOTSPOTS = (
    "auth_login.php",
    "auth_changepassword.php",
    "lib/import.php",
    "lib/package.php",
    "lib/plugins.php",
    "lib/auth.php",
    "managers.php",
    "help.php",
    "install/index.php",
)


def git_output(*arguments):
    """Run git and return its whole output and how many bytes past MAX_BYTES were dropped."""
    result = subprocess.run(
        ["git", "--no-pager", *arguments],
        check=True,
        stdout=subprocess.PIPE,
        stderr=subprocess.PIPE,
        timeout=120,
    )
    # The reviewer sees a bounded excerpt either way; truncating keeps the
    # review running on a very large PR instead of failing the job.
    if len(result.stdout) > MAX_BYTES:
        return result.stdout[:MAX_BYTES] + TRUNCATED, len(result.stdout) - MAX_BYTES
    return result.stdout, 0


def git(*arguments):
    """Run git and return its output, cut to MAX_BYTES with a marker."""
    return git_output(*arguments)[0]


def is_binary_asset(name):
    """True for a file type whose content is binary by design, such as an image."""
    return name.lower().endswith(BINARY_ASSETS)


def numstat_entries(numstat):
    """(path, binary) for each record of git diff --numstat -z; binary when git prints "-<TAB>-"."""
    entries = []
    fields = numstat.split(b"\0")
    index = 0
    while index < len(fields):
        entry = fields[index]
        index += 1
        if not entry:
            continue
        added, _, rest = entry.partition(b"\t")
        deleted, _, path = rest.partition(b"\t")
        if not path:
            # A rename or copy: the source and destination paths follow.
            path = fields[index + 1] if index + 1 < len(fields) else b""
            index += 2
        entries.append((os.fsdecode(path), added == b"-" and deleted == b"-"))
    return entries


def classify_binary(changed):
    """Split binary changed files into excludable assets and binary sources.

    An excluded path also hides every path below it, so a name that is also
    the directory of another changed path is never excluded.
    """
    paths = {name for name, _ in changed}
    assets, sources = [], []
    for name, binary in changed:
        if not binary:
            continue
        if is_binary_asset(name) and not any(other.startswith(name + "/") for other in paths):
            assets.append(name)
        else:
            sources.append(name)
    return assets, sources


def match_lines(name, source):
    hits = []
    lines = source.decode(errors="replace").splitlines()
    for label, pattern in PATTERNS.items():
        for number, line in enumerate(lines, 1):
            if re.search(pattern, line[:MAX_LINE]):
                hits.append(f"{label}: {name!r}:{number}: {line[:MAX_LINE]}")
    return hits


def write_private(path, content):
    data = content if isinstance(content, bytes) else content.encode()
    # Review input can contain secrets from the diff; keep it owner-only.
    descriptor = os.open(path, os.O_WRONLY | os.O_CREAT | os.O_TRUNC, 0o600)
    with os.fdopen(descriptor, "wb") as handle:
        handle.write(data)


def collect(base, head, output):
    if not all(re.fullmatch(r"[0-9a-f]{40}", value) for value in (base, head)):
        raise ValueError("Review revisions must be full commit SHAs")
    merge_base = git("merge-base", base, head).decode().strip()
    span = f"{merge_base}..{head}"
    plain = ("--no-renames", "--no-ext-diff", "--no-textconv")
    # Without --text, git says which changed files it would hide as binary.
    changed = numstat_entries(git("diff", "--numstat", "-z", *plain, span, "--"))
    deleted = {
        os.fsdecode(raw)
        for raw in git("diff", "--name-only", "-z", "--diff-filter=D", *plain, span, "--").split(b"\0")
        if raw
    }
    assets, binary_sources = classify_binary(changed)
    # Literal pathspecs: a changed file name must never act as a glob or magic.
    excluded = [f":(exclude,literal){name}" for name in assets]
    diff, omitted = git_output("diff", *DIFF_OPTIONS, span, "--", ".", *excluded)
    if assets:
        diff += ("\n[Binary assets changed, not shown: " + ", ".join(repr(n) for n in assets) + "]\n").encode()
    # Fail closed if the exclusions hid anything besides the assets themselves.
    shown = {name for name, _ in numstat_entries(git("diff", "--numstat", "-z", *plain, span, "--", ".", *excluded))}
    hidden_paths = sorted({name for name, _ in changed} - set(assets) - shown)
    suspicious_assets = []
    for name in assets:
        if name in deleted:
            continue
        blob, cut = git_output("cat-file", "blob", f"{head}:{name}")
        # A PHP open tag can be included as code; a blob too large to scan is unknown.
        if cut or PHP_OPEN_TAG.search(blob):
            suspicious_assets.append(name)
    archives = sorted(name for name, _ in changed if name.lower().endswith(ARCHIVES) and name not in deleted)
    names = git("diff", "--name-only", "-z", "--diff-filter=ACMRT", merge_base, head, "--")
    hits = []
    unscanned = 0
    total = len(diff)
    for raw in names.split(b"\0"):
        if not raw:
            continue
        name = os.fsdecode(raw)
        if not name.endswith(".php") or name.startswith(("include/vendor/", "locales/")):
            continue
        if unscanned:
            unscanned += 1
            continue
        # git show returns a blob. Symlinks remain link text, never file reads.
        source = git("show", f"{head}:{name}")
        total += len(source)
        if total > MAX_BYTES:
            hits.append("(changed PHP sources exceed the collection limit; remaining files not scanned)")
            unscanned += 1
            continue
        hits.extend(match_lines(name, source))
    hotspots = []
    for name in HOTSPOTS:
        path = Path(name)
        if path.is_file() and not path.is_symlink():
            lines = path.read_text(errors="replace").splitlines()[:120]
            hotspots.append(f"=== Trusted base: {name} ===\n" + "\n".join(lines))
        else:
            # A renamed hotspot silently drops out of every review otherwise.
            print(f"::warning::Security review hotspot {name} is missing from the base checkout")
    output.mkdir(mode=0o700, parents=True, exist_ok=True)
    write_private(output / "pr.diff", diff)
    write_private(output / "grep_hits.txt", "\n".join(hits) or "(no PHP pattern matches)")
    write_private(output / "hotspot_contents.txt", "\n\n".join(hotspots))
    status = {
        "omitted_bytes": omitted,
        "unscanned_files": unscanned,
        "binary_sources": binary_sources,
        "hidden_paths": hidden_paths,
        "suspicious_assets": suspicious_assets,
        "archives": archives,
    }
    write_private(output / STATUS, json.dumps(status))
    print(f"Collected {len(diff)} diff bytes and {len(hits)} static pattern matches.")
    gaps = {key: value for key, value in status.items() if value}
    if gaps:
        counts = ", ".join(f"{key}={value if isinstance(value, int) else len(value)}" for key, value in gaps.items())
        print(f"::warning::Security review input is incomplete: {counts}")


if __name__ == "__main__":
    collect(
        os.environ["PR_BASE_SHA"],
        os.environ["PR_HEAD_SHA"],
        Path(os.environ["RUNNER_TEMP"]) / "cacti-security-review",
    )
