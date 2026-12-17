#!/usr/bin/env bash
# Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.
#
# Runs the PHP CLI CPU and RSS benchmark that perf-regression.yml gates on.
#
# Usage: perf-regression.sh [prepare|benchmark|rss|enforce|all]
#
#   prepare    write .github/trusted-perf-baseline.json
#   benchmark  run hyperfine over the trusted baseline's commands
#   rss        record each command's maximum RSS with time -v
#   enforce    compare the results with the baseline thresholds
#   all        every step in order (the default)
#
# The baseline lists shell commands to benchmark. On pull_request it is read
# from the target branch, never from the pull request, and the run fails when
# the target branch has none. Other events use the checked-out copy.
#
# Environment: GITHUB_EVENT_NAME and GITHUB_BASE_REF as set by Actions;
# HYPERFINE and TIME_BIN override the tools (defaults: hyperfine,
# /usr/bin/time).
set -euo pipefail

baseline=.github/perf-baseline.json
trusted=.github/trusted-perf-baseline.json
hyperfine_bin=${HYPERFINE:-hyperfine}
time_bin=${TIME_BIN:-/usr/bin/time}

baseline_commands() {
	python3 - "$trusted" <<'PY'
import json
import sys
from pathlib import Path
for command in json.loads(Path(sys.argv[1]).read_text())['commands'].keys():
    print(command)
PY
}

prepare() {
	if [[ ${GITHUB_EVENT_NAME:-} == pull_request ]]; then
		if [[ -z ${GITHUB_BASE_REF:-} ]]; then
			echo 'perf-regression: GITHUB_BASE_REF is not set for a pull_request run' >&2
			exit 1
		fi
		# checkout does not create origin/<base>, so fetch it explicitly.
		git fetch --no-tags --depth=1 origin \
			"+refs/heads/${GITHUB_BASE_REF}:refs/remotes/origin/${GITHUB_BASE_REF}"
		if ! git cat-file -e "origin/${GITHUB_BASE_REF}:${baseline}" 2>/dev/null; then
			echo "perf-regression: origin/${GITHUB_BASE_REF} has no ${baseline}; refusing to use the pull request's copy" >&2
			exit 1
		fi
		echo "Sourcing trusted baseline from origin/${GITHUB_BASE_REF}..."
		git show "origin/${GITHUB_BASE_REF}:${baseline}" > "$trusted"
	else
		cp "$baseline" "$trusted"
	fi
}

benchmark() {
	local samples
	samples=$(python3 - "$trusted" <<'PY'
import json
import sys
from pathlib import Path
print(json.loads(Path(sys.argv[1]).read_text())['sample_size'])
PY
)
	local commands=() command
	while IFS= read -r command; do commands+=("$command"); done < <(baseline_commands)
	if [[ ${#commands[@]} -eq 0 ]]; then
		echo "No benchmark commands configured in ${baseline}" >&2
		exit 1
	fi
	"$hyperfine_bin" \
		--warmup 3 \
		--runs "$samples" \
		--export-json hyperfine-results.json \
		"${commands[@]}"
}

rss() {
	local commands=() command idx=0
	mkdir -p time-logs
	while IFS= read -r command; do commands+=("$command"); done < <(baseline_commands)
	for command in "${commands[@]}"; do
		"$time_bin" -v bash -lc "$command" >/dev/null 2> "time-logs/${idx}.txt"
		printf '%s\n' "$command" > "time-logs/${idx}.command"
		idx=$((idx + 1))
	done
}

enforce() {
	python3 - "$trusted" <<'PY'
import json
import re
import sys
from pathlib import Path

baseline = json.loads(Path(sys.argv[1]).read_text())["commands"]
hyperfine = json.loads(Path("hyperfine-results.json").read_text())
medians = {entry["command"]: float(entry["median"]) for entry in hyperfine["results"]}

rss = {}
for cmd_file in Path("time-logs").glob("*.command"):
    idx = cmd_file.stem
    command = cmd_file.read_text().strip()
    time_file = Path(f"time-logs/{idx}.txt")
    text = time_file.read_text() if time_file.exists() else ""
    m = re.search(r"Maximum resident set size \(kbytes\):\s*(\d+)", text)
    if m:
        rss[command] = int(m.group(1))

summary = {}
failures = []
for command, cfg in baseline.items():
    median = float(medians.get(command, 0.0))
    median_limit = float(cfg["median_seconds"]) * float(cfg["allowed_regression_factor"])
    max_rss = int(cfg["max_rss_kb"])
    rss_kb = int(rss.get(command, 0))

    summary[command] = {
        "median_seconds": median,
        "median_limit_seconds": median_limit,
        "rss_kb": rss_kb,
        "rss_limit_kb": max_rss,
    }

    if command not in medians:
        failures.append(f"{command}: missing hyperfine result")
    if median > median_limit:
        failures.append(f"{command}: median {median:.6f}s > {median_limit:.6f}s")
    if command not in rss:
        failures.append(f"{command}: missing RSS result")
    if rss_kb > max_rss:
        failures.append(f"{command}: rss {rss_kb}KB > {max_rss}KB")

Path("perf-summary.json").write_text(json.dumps(summary, indent=2) + "\n")

if failures:
    print("Performance threshold failures:")
    for failure in failures:
        print("-", failure)
    raise SystemExit(1)

print(json.dumps(summary, indent=2))
PY
}

case ${1:-all} in
	prepare) prepare ;;
	benchmark) benchmark ;;
	rss) rss ;;
	enforce) enforce ;;
	all) prepare; benchmark; rss; enforce ;;
	*) sed -n 6,13p "$0" | sed 's/^# \{0,1\}//' >&2; exit 2 ;;
esac
