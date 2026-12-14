#!/usr/bin/env bash
# Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.
#
# Prints the commit a change should be compared against, for the current event.
#
# Usage: pr-base.sh
#
# Environment:
#   GITHUB_EVENT_NAME     set by Actions
#   PR_BASE_SHA           github.event.pull_request.base.sha
#   PUSH_BEFORE           github.event.before
#   MERGE_GROUP_BASE_SHA  github.event.merge_group.base_sha
#
# - pull_request: actions/checkout checks out a merge commit of the head into
#   the current base. Its first parent is the base the diff should start
#   from; pull_request.base.sha is recorded when the event fires and goes
#   stale as the base branch moves, which would pull other merged changes
#   into the comparison. When HEAD is not a merge commit (a head checkout),
#   PR_BASE_SHA is used.
# - pull_request_target: PR_BASE_SHA. That checkout is the base branch tip,
#   not a merge of the pull request, and the tip may itself be a merge
#   commit whose first parent is unrelated to the pull request.
# - merge_group: MERGE_GROUP_BASE_SHA.
# - push and anything else: PUSH_BEFORE. A new branch reports the zero SHA,
#   and then HEAD's parent is used, or HEAD itself for a root commit.
#
# The chosen commit is fetched when a shallow checkout lacks it. The script
# exits non-zero when no usable commit can be found.
set -euo pipefail

have() {
	git cat-file -e "$1^{commit}" 2>/dev/null
}

ensure() {
	local commit=$1
	if ! have "$commit"; then
		git fetch --no-tags --quiet --depth=1 origin "$commit" >&2 || true
	fi
	if ! have "$commit"; then
		echo "pr-base: commit $commit is not available" >&2
		exit 1
	fi
	git rev-parse --verify "$commit^{commit}"
}

# Parents from the raw commit object, which a shallow clone still records
# even though it does not have the parent commits themselves.
parents() {
	git cat-file -p HEAD | sed -n 's/^parent //p'
}

# Bash 3.2 (macOS) has no mapfile.
read_lines() {
	local line
	lines=()
	while IFS= read -r line; do
		lines+=("$line")
	done
}

is_sha() {
	[[ $1 =~ ^[0-9a-f]{40}$ ]]
}

case ${GITHUB_EVENT_NAME:-} in
	pull_request)
		read_lines < <(parents)
		parent_list=(${lines[@]+"${lines[@]}"})
		if [[ ${#parent_list[@]} -ge 2 ]]; then
			ensure "${parent_list[0]}"
		elif is_sha "${PR_BASE_SHA:-}"; then
			ensure "$PR_BASE_SHA"
		else
			echo 'pr-base: PR_BASE_SHA is not a commit SHA' >&2
			exit 1
		fi
		;;
	pull_request_target)
		if ! is_sha "${PR_BASE_SHA:-}"; then
			echo 'pr-base: PR_BASE_SHA is not a commit SHA' >&2
			exit 1
		fi
		ensure "$PR_BASE_SHA"
		;;
	merge_group)
		if ! is_sha "${MERGE_GROUP_BASE_SHA:-}"; then
			echo 'pr-base: MERGE_GROUP_BASE_SHA is not a commit SHA' >&2
			exit 1
		fi
		ensure "$MERGE_GROUP_BASE_SHA"
		;;
	*)
		before=${PUSH_BEFORE:-}
		if is_sha "$before" && [[ ! $before =~ ^0+$ ]]; then
			ensure "$before"
		else
			read_lines < <(parents)
			parent_list=(${lines[@]+"${lines[@]}"})
			if [[ ${#parent_list[@]} -ge 1 ]]; then
				ensure "${parent_list[0]}"
			else
				git rev-parse --verify HEAD
			fi
		fi
		;;
esac
