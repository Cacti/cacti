"""Exercise .github/scripts/perf-regression.sh with local repositories and fake tools.

Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.
"""
import json
import os
from pathlib import Path
import shutil
import subprocess
import tempfile
import unittest

ROOT = Path(__file__).resolve().parents[2]
SCRIPT = ROOT / '.github/scripts/perf-regression.sh'

FAKE_HYPERFINE = """#!/usr/bin/env bash
printf '%s\\n' "$@" > hyperfine-args.txt
out=''
while [[ $# -gt 0 ]]; do
    case $1 in
        --export-json) out=$2; shift 2 ;;
        --warmup|--runs) shift 2 ;;
        *) cmds+=("$1"); shift ;;
    esac
done
python3 - "$out" "${cmds[@]}" <<'PY'
import json, sys
json.dump({'results': [{'command': c, 'median': 0.5} for c in sys.argv[2:]]}, open(sys.argv[1], 'w'))
PY
"""

FAKE_TIME = """#!/usr/bin/env bash
shift
"$@"
echo 'Maximum resident set size (kbytes): 2048' >&2
"""


def baseline(command='true', median=1.0, rss=4096):
    return json.dumps({'sample_size': 2, 'commands': {
        command: {'median_seconds': median, 'allowed_regression_factor': 1.5, 'max_rss_kb': rss}}})


@unittest.skipUnless(shutil.which('bash') and shutil.which('git'), 'bash and git required')
class PerfRegressionTest(unittest.TestCase):
    def setUp(self):
        temp = tempfile.TemporaryDirectory(prefix='cacti-perf-')
        self.addCleanup(temp.cleanup)
        self.tmp = Path(temp.name)
        self.env = {
            'PATH': os.environ['PATH'], 'HOME': str(self.tmp), 'GIT_CONFIG_NOSYSTEM': '1',
            'GIT_AUTHOR_NAME': 'Fixture', 'GIT_AUTHOR_EMAIL': 'fixture@example.invalid',
            'GIT_COMMITTER_NAME': 'Fixture', 'GIT_COMMITTER_EMAIL': 'fixture@example.invalid',
        }
        self.origin = self.tmp / 'origin.git'
        self.work = self.tmp / 'work'
        self.git('init', '--quiet', '--bare', '--initial-branch=develop', str(self.origin), cwd=self.tmp)
        self.git('clone', '--quiet', str(self.origin), str(self.work), cwd=self.tmp)
        self.git('checkout', '--quiet', '-b', 'develop')
        (self.work / '.github').mkdir()
        (self.work / 'README').write_text('fixture\n')
        self.git('add', 'README')
        self.git('commit', '--quiet', '-m', 'base')
        self.git('push', '--quiet', 'origin', 'develop')

    def git(self, *args, cwd=None):
        subprocess.run(['git', *args], cwd=cwd or self.work, env=self.env, check=True, capture_output=True)

    def run_script(self, step, **env):
        return subprocess.run(['bash', str(SCRIPT), step], cwd=self.work, env=dict(self.env, **env),
                              capture_output=True, text=True)

    def commit_baseline(self, content):
        (self.work / '.github/perf-baseline.json').write_text(content)
        self.git('add', '.github/perf-baseline.json')
        self.git('commit', '--quiet', '-m', 'baseline')
        self.git('push', '--quiet', 'origin', 'develop')

    def trusted(self):
        return (self.work / '.github/trusted-perf-baseline.json').read_text()

    def test_pull_request_uses_the_target_branch_baseline(self):
        self.commit_baseline(baseline('echo trusted'))
        (self.work / '.github/perf-baseline.json').write_text(baseline('echo from-the-pr'))
        result = self.run_script('prepare', GITHUB_EVENT_NAME='pull_request', GITHUB_BASE_REF='develop')
        self.assertEqual(result.returncode, 0, result.stderr)
        self.assertIn('echo trusted', self.trusted())

    def test_pull_request_without_target_baseline_fails(self):
        (self.work / '.github/perf-baseline.json').write_text(baseline('echo from-the-pr'))
        result = self.run_script('prepare', GITHUB_EVENT_NAME='pull_request', GITHUB_BASE_REF='develop')
        self.assertEqual(result.returncode, 1)
        self.assertIn("refusing to use the pull request's copy", result.stderr)
        self.assertFalse((self.work / '.github/trusted-perf-baseline.json').exists())

    def test_pull_request_without_base_ref_fails(self):
        result = self.run_script('prepare', GITHUB_EVENT_NAME='pull_request')
        self.assertEqual(result.returncode, 1)

    def test_push_uses_the_checked_out_baseline(self):
        (self.work / '.github/perf-baseline.json').write_text(baseline('echo local'))
        result = self.run_script('prepare', GITHUB_EVENT_NAME='push')
        self.assertEqual(result.returncode, 0, result.stderr)
        self.assertIn('echo local', self.trusted())

    def write_tools(self):
        bin_dir = self.tmp / 'bin'
        bin_dir.mkdir()
        for name, body in (('hyperfine', FAKE_HYPERFINE), ('time', FAKE_TIME)):
            (bin_dir / name).write_text(body)
            (bin_dir / name).chmod(0o755)
        return {'HYPERFINE': str(bin_dir / 'hyperfine'), 'TIME_BIN': str(bin_dir / 'time')}

    def test_full_run_passes_within_thresholds(self):
        (self.work / '.github/perf-baseline.json').write_text(baseline('true'))
        result = self.run_script('all', GITHUB_EVENT_NAME='push', **self.write_tools())
        self.assertEqual(result.returncode, 0, result.stderr)
        summary = json.loads((self.work / 'perf-summary.json').read_text())
        self.assertEqual(summary['true']['rss_kb'], 2048)
        self.assertIn('--runs\n2\n', (self.work / 'hyperfine-args.txt').read_text())

    def test_enforce_reports_regressions(self):
        (self.work / '.github/perf-baseline.json').write_text(baseline('true', median=0.1, rss=1024))
        result = self.run_script('all', GITHUB_EVENT_NAME='push', **self.write_tools())
        self.assertEqual(result.returncode, 1)
        self.assertIn('median 0.500000s > 0.150000s', result.stdout)
        self.assertIn('rss 2048KB > 1024KB', result.stdout)

    def test_enforce_fails_without_an_rss_result(self):
        (self.work / '.github/perf-baseline.json').write_text(baseline('true'))
        tools = self.write_tools()
        Path(tools['TIME_BIN']).write_text('#!/usr/bin/env bash\nshift\n"$@"\n')
        result = self.run_script('all', GITHUB_EVENT_NAME='push', **tools)
        self.assertEqual(result.returncode, 1)
        self.assertIn('true: missing RSS result', result.stdout)

    def test_empty_command_list_fails(self):
        (self.work / '.github/perf-baseline.json').write_text(json.dumps({'sample_size': 1, 'commands': {}}))
        self.assertEqual(self.run_script('prepare', GITHUB_EVENT_NAME='push').returncode, 0)
        result = self.run_script('benchmark', **self.write_tools())
        self.assertEqual(result.returncode, 1)
        self.assertIn('No benchmark commands', result.stderr)

    def test_unknown_step_prints_usage(self):
        result = self.run_script('nonsense')
        self.assertEqual(result.returncode, 2)
        self.assertIn('Usage', result.stderr)


if __name__ == '__main__':
    unittest.main()
