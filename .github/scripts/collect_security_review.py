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
# Leading bytes of each image, font, catalog and archive type that may be left
# out of the diff. A type with no fixed signature is never left out.
ASSET_MAGIC = {
    ".png": (b"\x89PNG\r\n\x1a\n",),
    ".gif": (b"GIF87a", b"GIF89a"),
    ".jpg": (b"\xff\xd8\xff",),
    ".jpeg": (b"\xff\xd8\xff",),
    ".ico": (b"\x00\x00\x01\x00",),
    ".bmp": (b"BM",),
    ".woff": (b"wOFF",),
    ".woff2": (b"wOF2",),
    ".ttf": (b"\x00\x01\x00\x00", b"true"),
    ".otf": (b"OTTO",),
    ".mo": (b"\xde\x12\x04\x95", b"\x95\x04\x12\xde"),
    ".pdf": (b"%PDF-",),
    ".gz": (b"\x1f\x8b",),
    ".zip": (b"PK\x03\x04", b"PK\x05\x06"),
}
# Archives can carry code the review cannot see, so any change to one is a gap.
ARCHIVES = (".gz", ".zip")
# git's own binary check also looks for a NUL in the first 8000 bytes.
SNIFF_BYTES = 8_000
# "<?" opens PHP code, short tags included. Only an XML declaration or an XMP
# packet header, both followed by whitespace, is allowed in an asset.
OPEN_TAG = re.compile(rb"<\?(?!(?:xml|xpacket)\s)", re.IGNORECASE)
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


def is_asset_blob(name, blob):
    """True when blob is binary, starts with its type's signature and holds no "<?"."""
    magic = ASSET_MAGIC.get(Path(name).suffix.lower())
    return (
        magic is not None and b"\0" in blob[:SNIFF_BYTES] and blob.startswith(magic) and OPEN_TAG.search(blob) is None
    )


def excluded_assets(entries, read_blob):
    """The changed paths that may be left out of the text diff.

    A path qualifies only when it is a regular file added or modified by the
    change, its extension has a signature, its head blob (read_blob returns
    the bytes and how many were cut) passes is_asset_blob in full, and no
    other changed path lies below it: an excluded path also hides those.
    git's attribute-driven binary detection is not consulted.
    """
    paths = {name for name, *_ in entries}
    assets = []
    for name, mode, blob_id, status in entries:
        if status not in ("A", "M") or mode not in ("100644", "100755"):
            continue
        if Path(name).suffix.lower() not in ASSET_MAGIC or any(other.startswith(name + "/") for other in paths):
            continue
        blob, cut = read_blob(blob_id)
        if not cut and is_asset_blob(name, blob):
            assets.append(name)
    return assets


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
    paths = {name for name, *_ in entries}
    deleted = {name for name, _, _, status in entries if status == "D"}
    assets = excluded_assets(entries, lambda blob_id: git_output("cat-file", "blob", blob_id))
    # Literal pathspecs: a changed file name must never act as a glob or magic.
    excluded = [f":(exclude,literal){name}" for name in assets]
    diff, omitted = git_output("diff", *DIFF_OPTIONS, span, "--", ".", *excluded)
    if assets:
        diff += ("\n[Binary assets changed, not shown: " + ", ".join(repr(n) for n in assets) + "]\n").encode()
    # Fail closed if the exclusions hid anything besides the assets themselves.
    shown = {name for name, _ in numstat_entries(git("diff", "--numstat", "-z", *plain, span, "--", ".", *excluded))}
    hidden_paths = sorted(paths - set(assets) - shown)
    # Files git would have hidden as binary are shown as text above, but the
    # reviewer may still miss what they hold.
    binary_sources = [
        name
        for name, binary in numstat_entries(git("diff", "--numstat", "-z", *plain, span, "--"))
        if binary and name not in assets and name not in deleted
    ]
    archives = sorted(name for name in paths - deleted if name.lower().endswith(ARCHIVES))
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
