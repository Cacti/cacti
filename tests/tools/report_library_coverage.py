#!/usr/bin/env python3
"""Measure a single clean-source library run. Mutated copies never supply hits.

Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.
"""
import argparse
import hashlib
import json
import math
import subprocess
from pathlib import Path
import xml.etree.ElementTree as ET


ROOT = Path(__file__).resolve().parents[2]
TARGET = 85
DATABASE_TESTS = {'DbLockRetryMariaDbTest.php', 'DbPluginHelpersMariaDbTest.php',
                  'BindSqlValuesMariaDbTest.php'}


def executed(path, *, allow_skips=False):
    cases = ET.parse(path).findall('.//testcase')
    if any(case.find('failure') is not None or case.find('error') is not None for case in cases):
        raise ValueError(f'{path.name}: failed tests')
    ran = [case for case in cases if case.find('skipped') is None]
    if not ran or (not allow_skips and len(ran) != len(cases)):
        raise ValueError(f'{path.name}: required tests skipped or absent')
    files = {Path(case.get('file', '').split('::')[0]).name for case in ran}
    if path.name == 'database.junit.xml' and not DATABASE_TESTS <= files:
        raise ValueError('Missing required MariaDB test file')
    return {'ran': len(ran), 'skipped': len(cases) - len(ran)}


def clover(path, root):
    tree = ET.parse(path)
    scope = {}
    hits = set()
    hidden = {}
    for file in tree.iter('file'):
        name = Path(file.attrib['name']).resolve().relative_to(root).as_posix()
        if not name.startswith('lib/') or name in scope:
            raise ValueError(f'{path.name}: unexpected source {name}')
        scope[name] = set()
        for line in file.findall("line[@type='stmt']"):
            number = int(line.attrib['num'])
            scope[name].add(number)
            if int(line.attrib['count']) > 0:
                hits.add((name, number))
        # Clover reserves a method's declaration line for its method record.
        # Retain any unaddressable statements in the baseline totals. A method
        # hit alone does not prove that the statement on that line ran.
        metrics = file.find('metrics')
        count = int(metrics.attrib['statements']) - len(scope[name])
        covered = int(metrics.attrib['coveredstatements']) - sum(
            (name, number) in hits for number in scope[name])
        if not 0 <= covered <= count <= len(file.findall("line[@type='method']")):
            raise ValueError(f'{path.name}: inconsistent statement counts for {name}')
        hidden[name] = (count, covered)
    metrics = tree.find('project/metrics')
    if (not hits or metrics is None
            or len(hits) + sum(h[1] for h in hidden.values()) != int(metrics.attrib['coveredstatements'])
            or sum(map(len, scope.values())) + sum(h[0] for h in hidden.values()) != int(metrics.attrib['statements'])):
        raise ValueError(f'{path.name}: empty or inconsistent statement counts')
    return scope, hits, hidden


def summarize(scope, producers, hidden):
    combined = set().union(*producers.values())
    total = sum(map(len, scope.values())) + sum(h[0] for h in hidden.values())
    reached = len(combined) + sum(h[1] for h in hidden.values())
    counts = {}
    for name, hits in producers.items():
        others = set().union(*(value for key, value in producers.items() if key != name))
        counts[name] = {'hits': len(hits), 'unique': len(hits - others)}
    files = {name: {'covered': sum((name, line) in combined for line in lines) + hidden[name][1],
                    'statements': len(lines) + hidden[name][0]} for name, lines in scope.items()}
    return {'covered': reached, 'statements': total, 'percent': 100 * reached / total,
            'target': TARGET, 'remaining': max(0, math.ceil(total * TARGET / 100) - reached),
            'producers': counts, 'files': files}


def child_hits(directory, root, scope, management_cases):
    """Only accept native reports bound to this run and their actual source."""
    hits = set()
    management = 0
    bound = 0
    normalizer = hashlib.sha256((root / 'tests/tools/normalize_request_coverage.php').read_bytes()).hexdigest()
    lock = hashlib.sha256((root / 'composer.lock').read_bytes()).hexdigest()
    for path in (directory / 'normalized').glob('*.json'):
        data = json.loads(path.read_text())
        proof = data.get('normalization', {})
        raw = directory / 'raw' / path.name
        if (proof.get('normalizer_sha256') != normalizer or proof.get('composer_lock_sha256') != lock
                or proof.get('input_sha256') != hashlib.sha256(raw.read_bytes()).hexdigest()):
            raise ValueError(f'{path.name}: stale native report')
        sources = set()
        for absolute, lines in data['coverage'].items():
            name = Path(absolute).relative_to(data['root']).as_posix()
            if name not in scope and name not in ('tests/Fixtures/Core/ManagementSave.php',
                                                   'tests/Fixtures/BindSqlValues.php'):
                continue
            if hashlib.sha256((root / name).read_bytes()).hexdigest() != data['hashes'].get(absolute):
                raise ValueError(f'{path.name}: source mismatch for {name}')
            for line, count in (lines or {}).items():
                if count > 0:
                    sources.add(name)
                    if name in scope and int(line) in scope[name]:
                        hits.add((name, int(line)))
        if 'tests/Fixtures/Core/ManagementSave.php' in sources:
            management += 1
        elif {'tests/Fixtures/BindSqlValues.php', 'lib/database.php'} <= sources:
            bound += 1
        else:
            raise ValueError(f'{path.name}: unrecognized or empty child report')
    if management != management_cases or bound != 1 or not any(f == 'lib/api_device.php' for f, _ in hits):
        raise ValueError('Missing management or bound SQL coverage')
    return hits


def report(directory, root):
    revision = subprocess.check_output(['git', 'rev-parse', 'HEAD'], cwd=root, text=True).strip()
    if (directory / 'revision').read_text().strip() != revision:
        raise ValueError('Coverage was collected on another commit')
    subprocess.run(['git', 'diff', '--quiet', 'HEAD', '--', 'lib', 'composer.lock'], cwd=root, check=True)
    tests = {name: executed(directory / f'{name}.junit.xml', allow_skips=name == 'baseline')
             for name in ('baseline', 'database', 'management', 'security', 'clock')}
    baseline = directory / 'baseline.xml'
    scope, hits, hidden = clover(baseline, root)
    expected = {path.relative_to(root).as_posix() for path in (root / 'lib').rglob('*.php')}
    if expected != scope.keys():
        raise ValueError(f'Incomplete library scope: {sorted(expected ^ scope.keys())}')
    producers = {'unit_integration': hits}
    for name in ('database', 'security', 'clock'):
        subset, hits, _ = clover(directory / f'{name}.xml', root)
        if not subset.keys() <= scope.keys():
            raise ValueError(f'{name}: unexpected source file')
        # Xdebug and static analysis disagree on some lines when a file was
        # never loaded. Keep the broad run's denominator and line identities.
        producers[name] = {(file, line) for file, line in hits if line in scope[file]}
        if not producers[name]:
            raise ValueError(f'{name}: no hits in the baseline map')
        tests[name]['outside_map'] = len(hits - producers[name])

    producers['children'] = child_hits(directory, root, scope, tests['management']['ran'])
    result = summarize(scope, producers, hidden)
    result['tests'] = tests
    result['revision'] = revision
    return result


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('directory', type=Path)
    parser.add_argument('--minimum', type=float, default=0)
    args = parser.parse_args()
    if not 0 <= args.minimum <= 100:
        parser.error('minimum must be between 0 and 100')
    result = report(args.directory, ROOT)
    (args.directory / 'combined.json').write_text(json.dumps(result, indent=2) + '\n')
    print(f"Library statements: {result['covered']}/{result['statements']} "
          f"({result['percent']:.2f}%), {result['remaining']} more to reach {TARGET}%")
    return int(result['percent'] < args.minimum)


if __name__ == '__main__':
    raise SystemExit(main())
