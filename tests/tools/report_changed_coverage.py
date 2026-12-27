#!/usr/bin/env python3
"""Gate committed executable added lines using Xdebug and Chromium evidence.

Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.
Run in the PR checkout, with --base set to the PR base commit. This reports
changed-line coverage, not whole-project, branch or path coverage.
"""
import argparse
import hashlib
import json
import posixpath
from pathlib import Path
import re
import subprocess
import sys
from urllib.parse import urlsplit
import xml.etree.ElementTree as ET


def added_lines(base):
    base = subprocess.check_output(['git', 'merge-base', base, 'HEAD'], text=True).strip()
    diff = subprocess.check_output(
        ['git', 'diff', '--no-ext-diff', '--no-textconv', '--unified=0', base, 'HEAD', '--', '*.php', '*.js', '*.css',
         ':(exclude)tests/**', ':(exclude)include/vendor/**'], text=True)
    files = {}
    name = None
    line = 0
    for record in diff.splitlines():
        if record.startswith('diff --git '):
            name = None
        elif record.startswith('+++ b/'):
            name = record[6:]
            files[name] = set()
        elif record.startswith('@@'):
            line = int(re.search(r'\+(\d+)', record).group(1))
        elif record.startswith('+') and name is not None:
            files[name].add(line)
            line += 1
        elif not record.startswith(('-', '\\')):
            line += 1
    return {name: lines for name, lines in files.items() if lines}


def new_theme_stylesheets(base, names):
    """Return the changed stylesheets of themes that do not exist at the base.

    A new theme adds thousands of rules at once, most of them for markup or
    states that no fixture renders, so rule-match coverage cannot gate it.
    Changes to an existing theme's stylesheets stay gated.
    """
    themes = {}
    for name in names:
        parts = Path(name).parts
        if name.endswith('.css') and len(parts) > 3 and parts[:2] == ('include', 'themes'):
            themes.setdefault(parts[2], set()).add(name)
    if not themes:
        return set()
    base = subprocess.check_output(['git', 'merge-base', base, 'HEAD'], text=True).strip()
    listing = subprocess.check_output(['git', 'ls-tree', '--name-only', base, 'include/themes/'], text=True)
    existing = {Path(entry).name for entry in listing.split()}
    return {name for theme, files in themes.items() if theme not in existing for name in files}


def php_string_lines(source):
    """Return the line numbers that begin inside a PHP string literal.

    Such a line continues a string, such as the SQL text of a query, so it holds
    no statement even when it reads like a call (COUNT(...)).
    """
    inside = set()
    length = len(source)
    index = 0
    line = 1
    php = False

    def advance(end):
        nonlocal index, line
        line += source.count('\n', index, end)
        index = end

    def string_to(end):
        start = line
        advance(end)
        inside.update(range(start + 1, line + 1))

    while index < length:
        if not php:
            found = re.compile(r'<\?(?:php\b|=)?', re.I).search(source, index)
            if not found:
                break
            advance(found.end())
            php = True
            continue
        char = source[index]
        if source.startswith('?>', index):
            advance(index + 2)
            php = False
        elif (char == '#' and not source.startswith('#[', index)) or source.startswith('//', index):
            found = re.compile(r'\n|\?>').search(source, index)
            advance(found.start() if found else length)
        elif source.startswith('/*', index):
            end = source.find('*/', index + 2)
            advance(end + 2 if end >= 0 else length)
        elif source.startswith('<<<', index):
            heredoc = re.compile(r'<<<[ \t]*(["\']?)([A-Za-z_]\w*)\1\r?\n').match(source, index)
            if not heredoc:
                advance(index + 3)
                continue
            opener = line
            closing = re.compile(r'^[ \t]*' + heredoc.group(2) + r'\b', re.M).search(source, heredoc.end())
            advance(closing.end() if closing else length)
            # The closing label line may carry the rest of the statement.
            inside.update(range(opener + 1, line if closing else line + 1))
        elif char in '\'"`':
            end = index + 1
            while end < length and source[end] != char:
                end += 2 if source[end] == '\\' else 1
            string_to(min(end + 1, length))
        else:
            advance(index + 1)
    return inside


def request_coverage(request):
    """Return the line hits of a RequestCoverage report for the sources it measured.

    RequestCoverage already maps source-sliced fixtures back to the real files.
    A report taken from a different revision of a file cannot credit it.
    """
    lines = {}
    for file, hits in (request['coverage'] or {}).items():
        path = Path(file)
        if not path.is_file() or hashlib.sha256(path.read_bytes()).hexdigest() != request['hashes'].get(file):
            raise ValueError(f'Request coverage source does not match {file}')
        lines[file] = hits or {}
    return lines


def inline_script_lines(source):
    """Select static script lines outside PHP; never credit PHP via Chromium."""
    result = set()
    in_php = False
    in_script = False
    for number, line in enumerate(source.splitlines(), 1):
        static_script = in_script and not in_php and '<?' not in line and '?>' not in line
        for token in re.finditer(r'<\?(?:php|=)?|\?>|<script\b|</script\s*>', line, re.I):
            value = token.group().lower()
            if value.startswith('<?'):
                in_php = True
            elif value == '?>':
                in_php = False
            elif not in_php:
                in_script = value.startswith('<script')
        if static_script and '</script' not in line.lower():
            result.add(number)
    return result


def inline_browser_coverage(name, lines, added, browser):
    executable = set()
    covered = set()
    instrumented = False
    in_comment = False
    for number, line in enumerate(lines, 1):
        stripped = line.strip()
        if stripped.startswith('/*'):
            in_comment = True
        comment = in_comment
        if '*/' in stripped:
            in_comment = False
        if number in added and stripped and not comment and not stripped.startswith('//') and stripped not in ['}', '});', '];', '};']:
            executable.add(number)
    for session in browser:
        for entry in session.get('js', []):
            if not entry.get('url', '').endswith('/' + name):
                continue
            content = entry.get('text', entry.get('source', ''))
            content_lines = content.splitlines(keepends=True)
            offsets = [0]
            for line in content_lines:
                offsets.append(offsets[-1] + len(line))
            ranges = [r for function in entry['functions'] for r in function['ranges']]
            for number in executable:
                if number > len(content_lines) or content_lines[number - 1].strip() != lines[number - 1].strip():
                    continue
                instrumented = True
                line = content_lines[number - 1]
                offset = offsets[number - 1] + len(line) - len(line.lstrip())
                enclosing = [r for r in ranges if r['startOffset'] <= offset < r['endOffset']]
                if enclosing and min(enclosing, key=lambda r: r['endOffset'] - r['startOffset'])['count'] > 0:
                    covered.add(number)
    return executable, covered, instrumented


def css_imports_loaded(name, lines, added, entries):
    """Return the added @import lines whose stylesheet the same session loaded.

    Chromium reports no used range for an @import rule itself, so the only
    evidence that the rule ran is the imported sheet appearing in the session
    that also loaded the importing file.
    """
    loaded = {re.sub(r'[?#].*$', '', entry.get('url', '')) for entry in entries}
    covered = set()
    for number in added:
        match = re.match(r'\s*@import\s+(?:url\(\s*)?[\'"]([^\'"?#]+)', lines[number - 1])
        if not match:
            continue
        target = posixpath.normpath(posixpath.join(posixpath.dirname(name), match.group(1)))
        if any(url.endswith('/' + target) for url in loaded):
            covered.add(number)
    return covered


def css_media_block(source, offset):
    """Return the start and end of the block an @media header at offset opens.

    Chromium reports no used range for the header itself, so the only evidence
    that the query matched is a used rule inside its block.
    """
    header = re.compile(r'@media\b[^{;]*\{').match(source, offset)
    if not header:
        return None
    depth = 1
    for token in re.compile(r'/\*.*?\*/|"[^"]*"|\'[^\']*\'|[{}]', re.S).finditer(source, header.end()):
        depth += {'{': 1, '}': -1}.get(token.group(), 0)
        if depth == 0:
            return header.end(), token.start()
    return None


PHP_DECLARATION = re.compile(
    r'(?:<\?php|[{}]|namespace\s+[\w\\]+\s*;|use\s+[\w\\]+(?:\s+as\s+\w+)?\s*;'
    r'|(?:(?:abstract|final|readonly)\s+)*(?:class|interface|trait|enum)\s+\w+[^{;]*(?:\{\s*\}|\{)?'
    r'|(?:(?:public|protected|private|static|readonly|abstract|final)\s+)+(?:function\s+\w+\s*\([^{;]*\)[^{;]*|[?\w\\|]+\s+\$\w+(?:\s*=\s*(?:\[\]|null|true|false|-?\d+|\'[^\']*\'))?)\s*;'
    r'|(?:(?:public|protected|private)\s+)?const\s+\w+\s*=\s*[^;()]+;'
    r'|declare\s*\(\s*strict_types\s*=\s*[01]\s*\)\s*;'
    r"|case\s+\w+(?:\s*=\s*(?:'[^']*'|-?\d+))?\s*;)"
)


def php_block_comment_lines(lines):
    """Return the numbers of lines that hold nothing but block comment text.

    A line that closes the comment and then carries code is left out, so
    the code on it still needs evidence.
    """
    inside = set()
    open_comment = False
    for number, text in enumerate(lines, 1):
        stripped = text.strip()
        if not open_comment and stripped.startswith('/*'):
            open_comment = True
            stripped = stripped[2:]
        if open_comment:
            end = stripped.find('*/')
            if end < 0:
                inside.add(number)
            else:
                open_comment = False
                if stripped[end + 2:].strip() == '':
                    inside.add(number)
    return inside


def php_declaration_line(text):
    """Return whether a PHP source line declares structure without running code.

    Block comment continuation lines are recognised by php_block_comment_lines,
    which sees where the comment opens; here only a comment that starts and
    ends on the line counts.
    """
    stripped = text.strip()
    if stripped == '' or stripped.startswith(('//', '#')):
        return True
    if re.fullmatch(r'/\*(?:(?!\*/).)*\*/', stripped):
        return True
    return PHP_DECLARATION.fullmatch(stripped) is not None


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--base', required=True)
    parser.add_argument('--php-coverage', nargs='*', default=[])
    parser.add_argument('--clover', nargs='*', default=[], type=Path)
    parser.add_argument('--browser-root', type=Path)
    parser.add_argument('--minimum', type=float, default=100)
    parser.add_argument('--language', choices=['php', 'js', 'css'])
    args = parser.parse_args()
    if not 0 <= args.minimum <= 100:
        parser.error('--minimum must be between 0 and 100')
    root = Path.cwd().resolve()
    changed = added_lines(args.base)
    if args.language:
        changed = {name: lines for name, lines in changed.items()
                   if Path(name).suffix == '.' + args.language}
    exempt = new_theme_stylesheets(args.base, changed)
    for name in sorted(exempt):
        print(f'Exempt: {name} belongs to a theme added by this change', file=sys.stderr)
    changed = {name: lines for name, lines in changed.items() if name not in exempt}
    php = {}
    browser = []
    for name in args.php_coverage:
        payload = Path(name).read_text()
        if payload.lstrip().startswith('<'):
            for file_el in ET.fromstring(payload).iter('file'):
                file = file_el.get('name') or file_el.get('path')
                if not file:
                    continue
                target = php.setdefault(str(Path(file).resolve()), {})
                for line_el in file_el.iter('line'):
                    if line_el.get('type') not in (None, 'stmt'):
                        continue
                    number = int(line_el.get('num'))
                    hits = int(line_el.get('count', 0))
                    target[number] = max(hits, target.get(number, -2))
            continue
        evidence = json.loads(payload)
        if isinstance(evidence, dict) and {'root', 'coverage', 'hashes'} <= evidence.keys():
            evidence = request_coverage(evidence)
        for file, data in evidence.items():
            lines = data.get('lines', data)
            target = php.setdefault(str(Path(file).resolve()), {})
            for number, hits in lines.items():
                target[int(number)] = max(hits, target.get(int(number), -2))
    # PHPUnit's analyser lists every executable line of each file in its scope
    # and credits a wrapped statement's continuation lines when the statement
    # runs. Raw Xdebug evidence reported with it must come from the same
    # analyser (normalize_request_coverage.php) so both use one line model.
    analysed = set()
    # PHPUnit writes no Clover report when a change only removes PHP lines, as
    # then no file is in its scope. With PHP lines to measure it must exist.
    measures_php = any(Path(name).suffix == '.php' for name in changed)
    for name in args.clover:
        if not measures_php and not name.exists():
            continue
        for file in ET.parse(name).iter('file'):
            path = str(Path(file.attrib['name']).resolve())
            analysed.add(path)
            target = php.setdefault(path, {})
            for item in file.iter('line'):
                if item.attrib.get('type') == 'stmt':
                    number = int(item.attrib['num'])
                    hits = int(item.attrib['count']) or -1
                    target[number] = max(hits, target.get(number, -2))
    if args.browser_root:
        for file in args.browser_root.rglob('changed-coverage.json'):
            browser.append(json.loads(file.read_text()))
    report = {}
    for name, added in changed.items():
        file = root / name
        source = file.read_text()
        lines = source.splitlines(keepends=True)
        covered = set()
        executable = set()
        instrumented = False
        if file.suffix == '.php':
            evidence = php.get(str(file.resolve()), {})
            # The analyser that wrote the Clover report lists every file it
            # parsed, so a file it lists without statements (an interface, an
            # empty exception class) is measured even though no line has a hit.
            instrumented = bool(evidence) or str(file.resolve()) in analysed
            executable = {n for n in added if n in evidence and evidence[n] != -2}
            strings = php_string_lines(source)
            # Source slices may instrument only one function in an entry point.
            # Missing statements elsewhere in that same file must fail closed.
            # An analysed file already lists its executable lines, so a missing
            # line there is a continuation or declaration, not a gap. A listed
            # file with no evidence at all still gets the check below, so a
            # stale Clover report cannot wave through statements added since.
            unlisted = set() if evidence and str(file.resolve()) in analysed else added
            for number in unlisted:
                # strict_types is a compile-time directive with no Xdebug opcode.
                # Match the whole line so a following runtime statement still counts.
                if re.fullmatch(r'\s*declare\s*\(\s*strict_types\s*=\s*[01]\s*\)\s*;\s*', lines[number - 1]):
                    continue
                if number not in evidence and number not in strings and re.match(r'^\s*(?:\$|return\b|throw\b|if\b|elseif\b|foreach\b|while\b|for\b|[A-Za-z_\\][\w\\]*\()', lines[number - 1]):
                    executable.add(number)
            # PHPUnit's analyser counts a CLI script's shebang and the opening
            # tag after it as inline HTML, but the CLI skips the shebang and
            # neither line compiles to an opcode Xdebug could report.
            if lines and lines[0].startswith('#!'):
                executable.discard(1)
                if len(lines) > 1 and lines[1].strip() == '<?php':
                    executable.discard(2)
            # An interface, or a class that only declares typed properties,
            # compiles to no opcodes, so no analyser reports it. Treat it as
            # measured only when every added line is a declaration; any
            # statement keeps the file failing closed.
            comments = php_block_comment_lines(lines)
            if not instrumented and all(n in comments or php_declaration_line(lines[n - 1]) for n in added if n <= len(lines)):
                instrumented = True
            covered = {n for n in executable if evidence.get(n, -1) > 0}
            script = inline_script_lines(source) & added
            script_executable, script_covered, script_instrumented = inline_browser_coverage(name, lines, script, browser)
            executable |= script_executable
            covered |= script_covered
            instrumented = instrumented or script_instrumented
        else:
            offsets = []
            offset = 0
            in_comment = False
            for number, text in enumerate(lines, 1):
                stripped = text.strip()
                if stripped.startswith('/*'):
                    in_comment = True
                comment = in_comment
                if '*/' in stripped:
                    in_comment = False
                if number in added and stripped and not comment and not stripped.startswith('//') and stripped not in ['}', '});', '];', '};']:
                    executable.add(number)
                    offsets.append((number, offset + len(text) - len(text.lstrip())))
                offset += len(text)
            for session in browser:
                entries = session['js' if file.suffix == '.js' else 'css']
                for entry in entries:
                    content = entry.get('text', entry.get('source', ''))
                    if file.suffix == '.js':
                        if not entry.get('url', '').endswith('/' + name):
                            continue
                        ranges = [r for fn in entry['functions'] for r in fn['ranges']]
                    else:
                        if not content.startswith(source):
                            continue
                        ranges = [dict(startOffset=r['start'], endOffset=r['end'], count=1) for r in entry['ranges']]
                    instrumented = True
                    if file.suffix == '.css':
                        covered |= css_imports_loaded(name, lines, added, entries)
                    content_lines = content.splitlines(keepends=True)
                    content_offsets = [0]
                    for text in content_lines:
                        content_offsets.append(content_offsets[-1] + len(text))
                    for number, original_offset in offsets:
                        if number > len(content_lines):
                            continue
                        text = content_lines[number - 1]
                        if file.suffix == '.js' and text.strip() != lines[number - 1].strip():
                            continue
                        offset = content_offsets[number - 1] + len(text) - len(text.lstrip())
                        enclosing = [r for r in ranges if r['startOffset'] <= offset < r['endOffset']]
                        if enclosing and min(enclosing, key=lambda r: r['endOffset'] - r['startOffset'])['count'] > 0:
                            covered.add(number)
                    if file.suffix == '.css':
                        for number, offset in offsets:
                            block = css_media_block(source, offset)
                            if block and any(block[0] < r['startOffset'] < block[1] for r in ranges):
                                covered.add(number)
        if file.suffix == '.css':
            # Chromium never marks an @import rule as used. The import ran when the
            # browser loaded the sheet it names, which has a coverage entry of its own.
            loaded = {urlsplit(entry.get('url', '')).path for session in browser for entry in session['css']}
            for number in executable - covered:
                target = re.match(r'''\s*@import\s+(?:url\(\s*)?(['"])([^'"?]+)''', lines[number - 1])
                if target:
                    path = posixpath.normpath(posixpath.join(posixpath.dirname(name), target.group(2)))
                    if any(url.endswith('/' + path) for url in loaded):
                        covered.add(number)
        report[name] = {
            'instrumented': instrumented,
            'covered': len(covered), 'executable': len(executable),
            'uncovered': sorted(executable - covered),
        }
    print(json.dumps(report, indent=2))
    covered = sum(row['covered'] for row in report.values())
    total = sum(row['executable'] for row in report.values())
    # An empty report means the PR changed no files of this language, so there
    # is nothing to gate; all() over no rows is already True, so only the
    # redundant "report and" guard turned that into a failure.
    complete = all(row['instrumented'] for row in report.values())
    return 0 if complete and (total == 0 or covered * 100 >= args.minimum * total) else 1


if __name__ == '__main__':
    raise SystemExit(main())
