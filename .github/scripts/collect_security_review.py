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
# Archives can carry code the review cannot see, whatever their bytes are.
ARCHIVES = (".zip", ".gz", ".tgz", ".tar", ".bz2", ".xz", ".7z", ".rar", ".jar", ".phar")
# git's binary check looks for a NUL in the first 8000 bytes; so does this one,
# which .gitattributes cannot switch off.
SNIFF_BYTES = 8_000
REGULAR_MODES = ("100644", "100755")
# Source and script types, plus extensionless files, are diffed as text even
# when classified binary, so a reviewer can still read them; they stay gaps.
SOURCE_SUFFIXES = (
    ".php",
    ".inc",
    ".js",
    ".mjs",
    ".sh",
    ".py",
    ".sql",
    ".pl",
    ".rb",
    ".html",
    ".htm",
    ".xml",
    ".svg",
    ".json",
    ".yml",
    ".yaml",
)
# Paths per git diff call, well under any command-line length limit.
PATHS_PER_CALL = 500
# --text stops git hiding content behind "Binary files differ"; fixed prefixes
# and no color keep the output stable whatever the runner's git config says.
# --no-renames shows a moved file in full: a pure rename would otherwise show
# only its old and new names, never the content now at the new path.
DIFF_OPTIONS = (
    "--text",
    "--no-renames",
    "--no-ext-diff",
    "--no-textconv",
    "--no-color",
    "--src-prefix=a/",
    "--dst-prefix=b/",
)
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


def run_git(*arguments):
    """Run git and return its whole output."""
    return subprocess.run(
        ["git", "--no-pager", *arguments],
        check=True,
        stdout=subprocess.PIPE,
        stderr=subprocess.PIPE,
        timeout=120,
    ).stdout


def cap(data):
    """Cut data to MAX_BYTES with a marker; return it and how many bytes were dropped."""
    # The reviewer sees a bounded excerpt either way; truncating keeps the
    # review running on a very large PR instead of failing the job.
    if len(data) > MAX_BYTES:
        return data[:MAX_BYTES] + TRUNCATED, len(data) - MAX_BYTES
    return data, 0


def git(*arguments):
    """Run git and return its output, cut to MAX_BYTES with a marker."""
    return cap(run_git(*arguments))[0]


def raw_entries(raw):
    """(path, head mode, head blob, status letter) for each record of
    git diff --raw -z --no-abbrev --no-renames."""
    entries = []
    fields = raw.split(b"\0")
    for index in range(0, len(fields) - 1, 2):
        _, head_mode, _, head_blob, status = fields[index].decode().lstrip(":").split(" ")
        entries.append((os.fsdecode(fields[index + 1]), head_mode, head_blob, status[:1]))
    return entries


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


def is_source(name):
    """True for a source or script file, or a file with no extension."""
    suffix = Path(name).suffix.lower()
    return not suffix or suffix in SOURCE_SUFFIXES


def classify(entries, binary_paths, read_blob):
    """Split changed paths into the text the model reviews and the gaps it cannot.

    entries come from raw_entries, binary_paths are the paths git reports
    binary, and read_blob returns a head blob's bytes. A model reads text
    only, so every binary file, symlink, submodule, type change and archive
    is a gap. A binary source or script file is still diffed as text.
    Returns the paths to diff as text and the gaps by kind.
    """
    text = []
    gaps = {"binary_files": [], "special_files": [], "archives": []}
    for name, mode, blob_id, status in entries:
        if mode in ("120000", "160000") or status == "T":
            gaps["special_files"].append(name)
        if name.lower().endswith(ARCHIVES):
            gaps["archives"].append(name)
        regular_at_head = mode in REGULAR_MODES and status != "D"
        if name in binary_paths or (regular_at_head and b"\0" in read_blob(blob_id)[:SNIFF_BYTES]):
            gaps["binary_files"].append(name)
            if is_source(name):
                text.append(name)
        else:
            text.append(name)
    return text, gaps


def diff_paths(span, paths, *options):
    """git diff output for exactly these paths, in chunks of literal pathspecs."""
    output = b""
    for start in range(0, len(paths), PATHS_PER_CALL):
        # Literal pathspecs: a changed file name must never act as a glob or magic.
        specs = [f":(literal){name}" for name in paths[start : start + PATHS_PER_CALL]]
        output += run_git("diff", *options, span, "--", *specs)
    return output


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
    entries = raw_entries(git("diff", "--raw", "-z", "--no-abbrev", *plain, span, "--"))
    binary_paths = {
        name for name, binary in numstat_entries(git("diff", "--numstat", "-z", *plain, span, "--")) if binary
    }
    text_paths, gaps = classify(entries, binary_paths, lambda blob_id: git("cat-file", "blob", blob_id))
    diff, omitted = cap(diff_paths(span, text_paths, *DIFF_OPTIONS))
    hidden_binary = [name for name in gaps["binary_files"] if name not in text_paths]
    if hidden_binary:
        diff += ("\n[Binary files not shown: " + ", ".join(repr(n) for n in hidden_binary) + "]\n").encode()
    # Fail closed if any text path is missing from what git diffed.
    shown = {name for name, _ in numstat_entries(diff_paths(span, text_paths, "--numstat", "-z", *plain))}
    gaps["hidden_paths"] = sorted(set(text_paths) - shown)
    hits = []
    unscanned = 0
    total = len(diff)
    for name, mode, _, status in entries:
        # A gitlink has no blob to read; a deleted file has nothing at head.
        if status == "D" or mode == "160000":
            continue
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
    status = {"omitted_bytes": omitted, "unscanned_files": unscanned, **gaps}
    write_private(output / STATUS, json.dumps(status))
    print(f"Collected {len(diff)} diff bytes and {len(hits)} static pattern matches.")
    incomplete = {key: value for key, value in status.items() if value}
    if incomplete:
        counts = ", ".join(
            f"{key}={value if isinstance(value, int) else len(value)}" for key, value in incomplete.items()
        )
        print(f"::warning::Security review input is incomplete: {counts}")


if __name__ == "__main__":
    collect(
        os.environ["PR_BASE_SHA"],
        os.environ["PR_HEAD_SHA"],
        Path(os.environ["RUNNER_TEMP"]) / "cacti-security-review",
    )
